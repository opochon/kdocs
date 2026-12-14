<?php

declare(strict_types=1);

namespace Ged\Ingestion;

/**
 * Lecture du texte des fichiers bureautiques, sans dépendance lourde : `ZipArchive` (extension standard
 * de PHP) ouvre le conteneur, `DOM`/`XPath` lit les parties XML. Aucun moteur externe, aucun démon.
 *
 * Sources normatives (lues au lot v5-texte-office) :
 * - WordprocessingML : le texte utile est dans `word/document.xml`, élément `w:t` des runs `w:r` ;
 *   tabulations `w:tab`, sauts de ligne `w:br` / `w:cr` (ECMA-376 / ISO 29500, partie 1) ;
 * - SpreadsheetML : `xl/sharedStrings.xml` + cellules `t="s"` (index ZÉRO-based), `t="inlineStr"`,
 *   `t="str"` (résultat de formule) ; les feuilles sont ordonnées par `xl/workbook.xml` et ses relations ;
 * - PresentationML : l'ordre des diapositives est celui de `p:sldIdLst` de `ppt/presentation.xml` (jamais
 *   le nom des parties), le texte est dans les runs `a:t` (DrawingML) ;
 * - OpenDocument : `content.xml`, `text:p` / `text:h`, avec `text:tab`, `text:line-break`, `text:s` ;
 *   un classeur ODF porte `office:spreadsheet` et ses `table:table-row` / `table:table-cell`.
 *
 * Le lecteur est DÉFENSIF : archive illisible, partie absente ou format hors périmètre rendent `null`
 * (jamais une exception qui arrêterait l'ingestion), les entités externes ne sont jamais résolues
 * (`LIBXML_NONET`, pas de substitution d'entité), et le texte rendu est borné.
 */
final class TexteBureautique
{
    /** Extensions réellement lisibles par ce lecteur (les formats binaires .doc/.xls/.ppt restent hors périmètre). */
    public const EXTENSIONS = ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'];

    private const NS_RELATIONS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** Taille maximale d'une partie XML lue (garde-fou contre une archive décompressée abusive). */
    private const MAX_PARTIE = 32 * 1024 * 1024;

    /** Nombre maximal de feuilles / diapositives lues. */
    private const MAX_PARTIES = 200;

    /** Texte rendu maximal (le `.meta.json` reste lisible ; le classement n'a pas besoin de plus). */
    private const MAX_CARACTERES = 1_000_000;

    /** Remplacements WordprocessingML : le texte brut garde les frontières utiles au classement. */
    private const WORD = ['tab' => "\t", 'br' => "\n", 'cr' => "\n", 'noBreakHyphen' => '-', 'softHyphen' => ''];

    /** Remplacements DrawingML. */
    private const DRAWING = ['br' => "\n"];

    /** Remplacements OpenDocument. */
    private const ODF = ['tab' => "\t", 'line-break' => "\n", 's' => null];

    /**
     * Texte du fichier, ou `null` si le format n'est pas pris en charge / si le conteneur est illisible.
     * Une chaîne vide est un résultat valide (document réellement vide).
     */
    public function extraire(string $fichier): ?string
    {
        if (!is_file($fichier) || !class_exists(\ZipArchive::class)) {
            return null;
        }
        $extension = strtolower(pathinfo($fichier, PATHINFO_EXTENSION));
        if (!in_array($extension, self::EXTENSIONS, true)) {
            return null;
        }

        $zip = new \ZipArchive();
        if ($zip->open($fichier, \ZipArchive::RDONLY) !== true) {
            return null;
        }
        try {
            $texte = match ($extension) {
                'docx' => $this->word($zip),
                'xlsx' => $this->excel($zip),
                'pptx' => $this->presentation($zip),
                default => $this->odf($zip),
            };
        } finally {
            $zip->close();
        }

        return $texte === null ? null : $this->nettoyer($texte);
    }

    /**
     * `word/document.xml` : paragraphes dans l'ordre du document, encadrés par les en-têtes et pieds
     * de page Word (`word/header*.xml`, `word/footer*.xml`). L'en-tête porte souvent la raison sociale
     * et le pied la date : sans eux, un .docx perdait l'émetteur et la date que le même contenu
     * donnerait dans un PDF.
     */
    private function word(\ZipArchive $zip): ?string
    {
        $dom = $this->dom($this->partie($zip, 'word/document.xml'));
        if ($dom === null) {
            return null;
        }
        $corps = $this->paragraphesWord($dom);

        $relations = $this->relationsWord($zip);
        $entetes = [];
        $pieds = [];
        foreach ($this->noeuds($dom, '//*[local-name()="headerReference" or local-name()="footerReference"]') as $reference) {
            if (!$reference instanceof \DOMElement) {
                continue;
            }
            $id = $reference->getAttributeNS(self::NS_RELATIONS, 'id');
            $cible = $id !== '' ? ($relations[$id]['target'] ?? null) : null;
            if ($cible === null) {
                continue;
            }
            $chemin = $this->cheminRelatif('word', $cible);
            if ($reference->localName === 'headerReference') {
                $entetes[] = $chemin;
            } else {
                $pieds[] = $chemin;
            }
        }
        // Parties liées mais non référencées par un sectPr, ou conteneur minimal sans relations :
        // elles restent utiles au classement (nom de l'organisme, date de pied de page).
        foreach ($relations as $relation) {
            if (str_ends_with(strtolower($relation['type']), '/header')) {
                $entetes[] = $this->cheminRelatif('word', $relation['target']);
            } elseif (str_ends_with(strtolower($relation['type']), '/footer')) {
                $pieds[] = $this->cheminRelatif('word', $relation['target']);
            }
        }
        if ($entetes === [] && $pieds === []) {
            $entetes = $this->partiesTriees($zip, 'word/header');
            $pieds = $this->partiesTriees($zip, 'word/footer');
        }

        $lignes = array_merge(
            $this->textesPartiesWord($zip, $this->uniques($entetes)),
            $corps,
            $this->textesPartiesWord($zip, $this->uniques($pieds)),
        );

        return implode("\n", $lignes);
    }

    /**
     * Paragraphes de premier niveau d'une partie Word (document, en-tête ou pied de page).
     *
     * @return list<string>
     */
    private function paragraphesWord(\DOMDocument $dom): array
    {
        $lignes = [];
        foreach ($this->noeuds($dom, '//*[local-name()="p" and not(ancestor::*[local-name()="p"])]') as $paragraphe) {
            $lignes[] = self::contenu($paragraphe, self::WORD);
        }

        return $lignes;
    }

    /**
     * @param list<string> $parties
     * @return list<string>
     */
    private function textesPartiesWord(\ZipArchive $zip, array $parties): array
    {
        $lignes = [];
        foreach (array_slice($parties, 0, self::MAX_PARTIES) as $partie) {
            $dom = $this->dom($this->partie($zip, $partie));
            if ($dom === null) {
                continue;
            }
            foreach ($this->paragraphesWord($dom) as $ligne) {
                if (trim($ligne) !== '') {
                    $lignes[] = $ligne;
                }
            }
        }

        return $lignes;
    }

    /** @return array<string, array{target:string, type:string}> */
    private function relationsWord(\ZipArchive $zip): array
    {
        $dom = $this->dom($this->partie($zip, 'word/_rels/document.xml.rels'));
        if ($dom === null) {
            return [];
        }
        $relations = [];
        foreach ($this->noeuds($dom, '//*[local-name()="Relationship"]') as $relation) {
            if (!$relation instanceof \DOMElement) {
                continue;
            }
            $id = $relation->getAttribute('Id');
            $cible = $relation->getAttribute('Target');
            $type = $relation->getAttribute('Type');
            if ($id !== '' && $cible !== '') {
                $relations[$id] = ['target' => $cible, 'type' => $type];
            }
        }

        return $relations;
    }

    /** Feuilles dans l'ordre du classeur ; cellules séparées par une tabulation, lignes par un saut. */
    private function excel(\ZipArchive $zip): ?string
    {
        $partagees = $this->chainesPartagees($zip);
        $feuilles = $this->partiesFeuilles($zip);
        if ($feuilles === []) {
            return null;
        }
        $blocs = [];
        foreach (array_slice($feuilles, 0, self::MAX_PARTIES) as $feuille) {
            $dom = $this->dom($this->partie($zip, $feuille));
            if ($dom === null) {
                continue;
            }
            $lignes = [];
            foreach ($this->noeuds($dom, '//*[local-name()="row"]') as $ligne) {
                $cellules = [];
                foreach ($ligne->childNodes as $cellule) {
                    if ($cellule instanceof \DOMElement && $cellule->localName === 'c') {
                        $cellules[] = $this->valeurCellule($cellule, $partagees);
                    }
                }
                $ligneTexte = rtrim(implode("\t", $cellules), "\t");
                if (trim($ligneTexte) !== '') {
                    $lignes[] = $ligneTexte;
                }
            }
            if ($lignes !== []) {
                $blocs[] = implode("\n", $lignes);
            }
        }

        return $blocs === [] ? '' : implode("\n", $blocs);
    }

    /** Diapositives dans l'ordre de `p:sldIdLst`, texte des runs `a:t`. */
    private function presentation(\ZipArchive $zip): ?string
    {
        $diapositives = $this->partiesDiapositives($zip);
        if ($diapositives === []) {
            return null;
        }
        $blocs = [];
        foreach (array_slice($diapositives, 0, self::MAX_PARTIES) as $diapositive) {
            $dom = $this->dom($this->partie($zip, $diapositive));
            if ($dom === null) {
                continue;
            }
            $lignes = [];
            foreach ($this->noeuds($dom, '//*[local-name()="p" and not(ancestor::*[local-name()="p"])]') as $paragraphe) {
                $ligne = self::contenu($paragraphe, self::DRAWING);
                if (trim($ligne) !== '') {
                    $lignes[] = $ligne;
                }
            }
            if ($lignes !== []) {
                $blocs[] = implode("\n", $lignes);
            }
        }

        return $blocs === [] ? '' : implode("\n", $blocs);
    }

    /** OpenDocument : texte suivi (`text:p`/`text:h`) ou classeur (`table:table-row`). */
    private function odf(\ZipArchive $zip): ?string
    {
        $dom = $this->dom($this->partie($zip, 'content.xml'));
        if ($dom === null) {
            return null;
        }
        if ($this->noeuds($dom, '//*[local-name()="spreadsheet"]') !== []) {
            return $this->ods($dom);
        }
        $lignes = [];
        foreach ($this->noeuds($dom, '//*[local-name()="p" or local-name()="h"]') as $paragraphe) {
            $lignes[] = self::contenu($paragraphe, self::ODF);
        }

        return implode("\n", $lignes);
    }

    /** @param \DOMDocument $dom content.xml d'un classeur ODF */
    private function ods(\DOMDocument $dom): string
    {
        $lignes = [];
        foreach ($this->noeuds($dom, '//*[local-name()="table-row"]') as $ligne) {
            $cellules = [];
            foreach ($ligne->childNodes as $cellule) {
                if ($cellule instanceof \DOMElement
                    && in_array($cellule->localName, ['table-cell', 'covered-table-cell'], true)) {
                    $textes = [];
                    foreach ($this->noeuds($cellule, './/*[local-name()="p" or local-name()="h"]') as $paragraphe) {
                        $textes[] = self::contenu($paragraphe, self::ODF);
                    }
                    $cellules[] = implode(' ', array_filter($textes, static fn (string $t): bool => trim($t) !== ''));
                }
            }
            $ligneTexte = rtrim(implode("\t", $cellules), "\t");
            if (trim($ligneTexte) !== '') {
                $lignes[] = $ligneTexte;
            }
        }

        return implode("\n", $lignes);
    }

    /** @return list<string> */
    private function chainesPartagees(\ZipArchive $zip): array
    {
        $dom = $this->dom($this->partie($zip, 'xl/sharedStrings.xml'));
        if ($dom === null) {
            return [];
        }
        $chaines = [];
        foreach ($this->noeuds($dom, '//*[local-name()="si"]') as $item) {
            // `rPh` porte la prononciation phonétique (japonais) : jamais le texte visible.
            $chaines[] = self::contenu($item, ['rPh' => '']);
        }

        return $chaines;
    }

    /** @param list<string> $partagees */
    private function valeurCellule(\DOMElement $cellule, array $partagees): string
    {
        $type = $cellule->getAttribute('t');
        if ($type === 's') {
            $index = (int) $this->valeurEnfant($cellule, 'v');

            return $partagees[$index] ?? '';
        }
        if ($type === 'inlineStr') {
            foreach ($cellule->childNodes as $enfant) {
                if ($enfant instanceof \DOMElement && $enfant->localName === 'is') {
                    return self::contenu($enfant, ['rPh' => '']);
                }
            }

            return '';
        }

        return $this->valeurEnfant($cellule, 'v');
    }

    /** Texte du premier enfant de ce nom local (`v`, `t`…). */
    private function valeurEnfant(\DOMElement $element, string $nom): string
    {
        foreach ($element->childNodes as $enfant) {
            if ($enfant instanceof \DOMElement && $enfant->localName === $nom) {
                return $enfant->textContent;
            }
        }

        return '';
    }

    /**
     * Parties de feuilles dans l'ordre du classeur. Le nom des parties ne fait pas foi : la relation
     * `r:id` de `xl/workbook.xml` est résolue par `xl/_rels/workbook.xml.rels`.
     *
     * @return list<string>
     */
    private function partiesFeuilles(\ZipArchive $zip): array
    {
        $dom = $this->dom($this->partie($zip, 'xl/workbook.xml'));
        if ($dom !== null) {
            $relations = $this->relations($zip, 'xl/_rels/workbook.xml.rels');
            $parties = [];
            foreach ($this->noeuds($dom, '//*[local-name()="sheet"]') as $feuille) {
                if (!$feuille instanceof \DOMElement) {
                    continue;
                }
                $id = $feuille->getAttributeNS(self::NS_RELATIONS, 'id');
                $cible = $id !== '' ? ($relations[$id] ?? null) : null;
                if ($cible !== null) {
                    $parties[] = $this->cheminRelatif('xl', $cible);
                }
            }
            if ($parties !== []) {
                return $this->uniques($parties);
            }
        }

        return $this->partiesTriees($zip, 'xl/worksheets/');
    }

    /**
     * Diapositives dans l'ordre de `p:sldIdLst` (la relation `r:id` est résolue par
     * `ppt/_rels/presentation.xml.rels`).
     *
     * @return list<string>
     */
    private function partiesDiapositives(\ZipArchive $zip): array
    {
        $dom = $this->dom($this->partie($zip, 'ppt/presentation.xml'));
        if ($dom !== null) {
            $relations = $this->relations($zip, 'ppt/_rels/presentation.xml.rels');
            $parties = [];
            foreach ($this->noeuds($dom, '//*[local-name()="sldId"]') as $diapositive) {
                if (!$diapositive instanceof \DOMElement) {
                    continue;
                }
                $id = $diapositive->getAttributeNS(self::NS_RELATIONS, 'id');
                $cible = $id !== '' ? ($relations[$id] ?? null) : null;
                if ($cible !== null) {
                    $parties[] = $this->cheminRelatif('ppt', $cible);
                }
            }
            if ($parties !== []) {
                return $this->uniques($parties);
            }
        }

        return $this->partiesTriees($zip, 'ppt/slides/');
    }

    /**
     * Table `Id` → cible d'un fichier de relations OPC.
     *
     * @return array<string, string>
     */
    private function relations(\ZipArchive $zip, string $partie): array
    {
        $dom = $this->dom($this->partie($zip, $partie));
        if ($dom === null) {
            return [];
        }
        $relations = [];
        foreach ($this->noeuds($dom, '//*[local-name()="Relationship"]') as $relation) {
            if (!$relation instanceof \DOMElement) {
                continue;
            }
            $id = $relation->getAttribute('Id');
            $cible = $relation->getAttribute('Target');
            if ($id !== '' && $cible !== '') {
                $relations[$id] = $cible;
            }
        }

        return $relations;
    }

    /** Cible OPC (« worksheets/sheet1.xml », « /xl/… ») ramenée à un chemin du conteneur. */
    private function cheminRelatif(string $base, string $cible): string
    {
        $cible = str_replace('\\', '/', $cible);
        if (str_starts_with($cible, '/')) {
            return ltrim($cible, '/');
        }
        $morceaux = [];
        foreach (explode('/', $base . '/' . $cible) as $morceau) {
            if ($morceau === '' || $morceau === '.') {
                continue;
            }
            if ($morceau === '..') {
                array_pop($morceaux);
                continue;
            }
            $morceaux[] = $morceau;
        }

        return implode('/', $morceaux);
    }

    /**
     * Repli déterministe quand les relations manquent (fichier bricolé à la main) : les parties du
     * dossier demandé, triées naturellement (`sheet2` avant `sheet10`).
     *
     * @return list<string>
     */
    private function partiesTriees(\ZipArchive $zip, string $prefixe): array
    {
        $parties = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nom = $zip->getNameIndex($i);
            if (is_string($nom) && str_starts_with($nom, $prefixe) && str_ends_with(strtolower($nom), '.xml')
                && !str_contains(substr($nom, strlen($prefixe)), '/')) {
                $parties[] = $nom;
            }
        }
        sort($parties, SORT_NATURAL);

        return $parties;
    }

    /**
     * @param list<string> $valeurs
     * @return list<string>
     */
    private function uniques(array $valeurs): array
    {
        $vues = [];
        $resultat = [];
        foreach ($valeurs as $valeur) {
            if ($valeur !== '' && !isset($vues[$valeur])) {
                $vues[$valeur] = true;
                $resultat[] = $valeur;
            }
        }

        return $resultat;
    }

    /** Contenu d'une partie du conteneur, ou `null` (absente, trop grosse). */
    private function partie(\ZipArchive $zip, string $nom): ?string
    {
        $index = $zip->locateName($nom, \ZipArchive::FL_NOCASE);
        if ($index === false) {
            return null;
        }
        $stat = $zip->statIndex($index);
        if (!is_array($stat) || (int) $stat['size'] > self::MAX_PARTIE) {
            return null;
        }
        $contenu = $zip->getFromIndex($index);

        return is_string($contenu) ? $contenu : null;
    }

    /** Charge un XML sans jamais résoudre une entité externe. */
    private function dom(?string $xml): ?\DOMDocument
    {
        if ($xml === null || trim($xml) === '') {
            return null;
        }
        $ancien = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        try {
            $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($ancien);
        }

        return $ok ? $dom : null;
    }

    /**
     * @return list<\DOMNode>
     */
    private function noeuds(\DOMDocument|\DOMNode $contexte, string $requete): array
    {
        $xpath = new \DOMXPath($contexte instanceof \DOMDocument ? $contexte : $contexte->ownerDocument);
        $resultat = $xpath->query($requete, $contexte instanceof \DOMDocument ? null : $contexte);
        if ($resultat === false) {
            return [];
        }
        $noeuds = [];
        foreach ($resultat as $noeud) {
            $noeuds[] = $noeud;
        }

        return $noeuds;
    }

    /**
     * Texte inline d'un nœud : les éléments listés dans `$remplacements` sont des frontières
     * (tabulation, saut de ligne, espace ODF), le reste est parcouru. Les nœuds texte de mise en forme
     * (indentation XML entre deux éléments) sont ignorés, jamais ceux qui portent un vrai espace.
     *
     * @param array<string, string|\Closure(\DOMElement):string|null> $remplacements
     */
    private static function contenu(\DOMNode $noeud, array $remplacements): string
    {
        $texte = '';
        foreach ($noeud->childNodes as $enfant) {
            if ($enfant instanceof \DOMText) {
                $valeur = (string) $enfant->nodeValue;
                if ($valeur !== '' && (trim($valeur) !== '' || preg_match('/\R/u', $valeur) !== 1)) {
                    $texte .= $valeur;
                }
                continue;
            }
            if (!$enfant instanceof \DOMElement) {
                continue;   // entité non résolue, commentaire, instruction…
            }
            $nom = (string) $enfant->localName;
            if (array_key_exists($nom, $remplacements)) {
                $remplacement = $remplacements[$nom];
                if (is_string($remplacement)) {
                    $texte .= $remplacement;
                } elseif ($remplacement instanceof \Closure) {
                    $texte .= $remplacement($enfant);
                } elseif ($nom === 's') {
                    // `text:s` : un espace, ou `text:c` espaces.
                    $texte .= str_repeat(' ', max(1, (int) $enfant->getAttributeNS(
                        'urn:oasis:names:tc:opendocument:xmlns:text:1.0',
                        'c'
                    )));
                }
                continue;
            }
            if ($nom === 't') {
                // `w:t` / `a:t` : le texte est déjà assemblé par le DOM, espace compris.
                $texte .= $enfant->textContent;
                continue;
            }
            $texte .= self::contenu($enfant, $remplacements);
        }

        return $texte;
    }

    private function nettoyer(string $texte): string
    {
        $texte = str_replace(["\r\n", "\r"], "\n", $texte);
        $texte = preg_replace('/[ \t]+\n/u', "\n", $texte) ?? $texte;
        $texte = preg_replace('/\n{3,}/u', "\n\n", $texte) ?? $texte;
        $texte = trim($texte);
        if (mb_strlen($texte) > self::MAX_CARACTERES) {
            $texte = mb_substr($texte, 0, self::MAX_CARACTERES);
        }

        return $texte;
    }
}
