<?php

declare(strict_types=1);

namespace Ged\Fiche;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Lecture et comparaison des documents Word (.docx) de la fiche.
 *
 * Aucune bibliothèque externe : un .docx est une archive ZIP dont `word/document.xml` porte le texte
 * des paragraphes. Le service rend donc les paragraphes dans l'ordre et calcule les changements entre
 * deux versions :
 *   - LCS sur les paragraphes (un article ajouté ne décale pas la comparaison des suivants) ;
 *   - diffusion MOT À MOT dans un paragraphe modifié (`del` / `ins`), pour que l'écran de conflit
 *     montre « quatre → deux » au lieu de deux blocs entiers ;
 *   - un titre lisible tiré de l'article (« Art. 4 Délais d'intervention »).
 *
 * Un fichier qui n'est pas un .docx n'empêche jamais la fiche de vivre : `paragraphes()` rend une liste
 * vide et l'écran dit que la comparaison textuelle n'est pas disponible pour ce format.
 */
final class Docx
{
    /**
     * Paragraphes non vides du document, dans l'ordre.
     *
     * @return list<string>
     */
    public static function paragraphes(string $chemin): array
    {
        if (!is_file($chemin)) {
            return [];
        }
        $archive = new ZipArchive();
        if ($archive->open($chemin) !== true) {
            return [];
        }
        $xml = $archive->getFromName('word/document.xml');
        $archive->close();
        if (!is_string($xml) || $xml === '') {
            return [];
        }

        $document = self::xml($xml);
        if ($document === null) {
            return [];
        }
        $paragraphes = [];
        foreach ($document->xpath('//w:p') ?: [] as $paragraphe) {
            $texte = '';
            foreach ($paragraphe->xpath('.//w:t | .//w:tab | .//w:br') ?: [] as $noeud) {
                $nom = $noeud->getName();
                $texte .= $nom === 'tab' ? "\t" : ($nom === 'br' ? "\n" : (string) $noeud);
            }
            $texte = trim(str_replace("\u{00A0}", ' ', $texte));
            if ($texte !== '') {
                $paragraphes[] = $texte;
            }
        }

        return $paragraphes;
    }

    /** Texte complet (paragraphes joints par un saut de ligne), ou chaîne vide si le format n'est pas lu. */
    public static function texte(string $chemin): string
    {
        return implode("\n", self::paragraphes($chemin));
    }

    /**
     * Changements de `$cible` par rapport à `$base`, dans l'ordre du document cible.
     *
     * Chaque changement :
     *   genre   : modifie | ajoute | supprime
     *   titre   : libellé de l'article (« Art. 4 Délais d'intervention ») ou début du texte
     *   avant   : texte de la version de départ ('' pour un ajout)
     *   apres   : texte de la version cible   ('' pour une suppression)
     *   mots    : liste de {op: = | del | ins, texte}, dans l'ordre de lecture
     *
     * @param list<string> $base
     * @param list<string> $cible
     *
     * @return list<array{genre:string, titre:string, avant:string, apres:string, mots:list<array{op:string, texte:string}>}>
     */
    public static function changements(array $base, array $cible): array
    {
        $apparies = self::lcs($base, $cible);
        $changements = [];
        $i = 0;
        $j = 0;
        foreach ($apparies as [$ib, $ic]) {
            $changements = array_merge($changements, self::trou($base, $cible, $i, $ib, $j, $ic));
            $i = $ib + 1;
            $j = $ic + 1;
        }

        return array_merge($changements, self::trou($base, $cible, $i, count($base), $j, count($cible)));
    }

    /**
     * Écrit un .docx minimal (Open XML) à partir de paragraphes : sert à la comparaison Word du conflit.
     * Le fichier est lisible par Word/LibreOffice sans dépendance ni modèle.
     *
     * @param list<string> $paragraphes
     */
    public static function creer(string $cible, array $paragraphes): void
    {
        $corps = '';
        foreach ($paragraphes as $paragraphe) {
            $corps .= '<w:p><w:r><w:t xml:space="preserve">'
                . htmlspecialchars((string) $paragraphe, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                . '</w:t></w:r></w:p>';
        }
        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body>' . $corps . '</w:body></w:document>';
        $types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '</Types>';
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';
        // Partie de styles d'un .docx lisible par Word/LibreOffice : sans elle, la comparaison
        // s'ouvre sans corps de texte. Elle porte aussi les réglages de paragraphe.
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:docDefaults><w:rPrDefault><w:rPr>'
            . '<w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri"/>'
            . '<w:sz w:val="22"/><w:szCs w:val="22"/>'
            . '</w:rPr></w:rPrDefault><w:pPrDefault><w:pPr>'
            . '<w:spacing w:after="120" w:line="276" w:lineRule="auto"/>'
            . '</w:pPr></w:pPrDefault></w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal">'
            . '<w:name w:val="Normal"/><w:qFormat/>'
            . '</w:style></w:styles>';
        $relsDocument = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';

        $dossier = dirname($cible);
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new RuntimeException("comparaison : dossier impossible ($dossier)");
        }
        $archive = new ZipArchive();
        if ($archive->open($cible, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("comparaison : fichier impossible ($cible)");
        }
        $archive->addFromString('[Content_Types].xml', $types);
        $archive->addFromString('_rels/.rels', $rels);
        $archive->addFromString('word/document.xml', $document);
        $archive->addFromString('word/styles.xml', $styles);
        $archive->addFromString('word/_rels/document.xml.rels', $relsDocument);
        $archive->close();
    }

    /**
     * Paires (index base, index cible) de la plus longue sous-séquence commune de paragraphes.
     *
     * @param list<string> $base
     * @param list<string> $cible
     *
     * @return list<array{0:int, 1:int}>
     */
    private static function lcs(array $base, array $cible): array
    {
        $n = count($base);
        $m = count($cible);
        $table = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $table[$i][$j] = $base[$i] === $cible[$j]
                    ? $table[$i + 1][$j + 1] + 1
                    : max($table[$i + 1][$j], $table[$i][$j + 1]);
            }
        }
        $paires = [];
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($base[$i] === $cible[$j]) {
                $paires[] = [$i, $j];
                $i++;
                $j++;
            } elseif ($table[$i + 1][$j] >= $table[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return $paires;
    }

    /**
     * Changements d'un trou entre deux ancres : les paragraphes supprimés et ajoutés sont appariés dans
     * l'ordre (un remplacement est « modifié » ; le surplus est ajouté ou supprimé).
     *
     * @param list<string> $base
     * @param list<string> $cible
     *
     * @return list<array{genre:string, titre:string, avant:string, apres:string, mots:list<array{op:string, texte:string}>}>
     */
    private static function trou(array $base, array $cible, int $debutBase, int $finBase, int $debutCible, int $finCible): array
    {
        $supprimes = array_slice($base, $debutBase, $finBase - $debutBase);
        $ajoutes = array_slice($cible, $debutCible, $finCible - $debutCible);
        $changements = [];
        $i = 0;
        $j = 0;
        while ($i < count($supprimes) || $j < count($ajoutes)) {
            if ($i >= count($supprimes)) {
                $changements[] = self::ajout($ajoutes[$j++]);
                continue;
            }
            if ($j >= count($ajoutes)) {
                $changements[] = self::suppression($supprimes[$i++]);
                continue;
            }
            // Un paragraphe « modifié » garde le MÊME article. Deux articles de numéros différents sont
            // une suppression et un ajout (sinon la comparaison ferait de « Art. 5 » une réécriture
            // d'« Art. 7 », et l'écran mentirait sur la nature du changement).
            if (self::titre($supprimes[$i]) === self::titre($ajoutes[$j])) {
                $changements[] = [
                    'genre' => 'modifie',
                    'titre' => self::titre($ajoutes[$j]),
                    'avant' => $supprimes[$i],
                    'apres' => $ajoutes[$j],
                    'mots' => self::diffMots(self::corps($supprimes[$i]), self::corps($ajoutes[$j])),
                ];
                $i++;
                $j++;
                continue;
            }
            $titresBase = array_map([self::class, 'titre'], array_slice($supprimes, $i));
            $titresCible = array_map([self::class, 'titre'], array_slice($ajoutes, $j));
            if (!in_array(self::titre($supprimes[$i]), $titresCible, true)) {
                $changements[] = self::suppression($supprimes[$i++]);
                continue;
            }
            if (!in_array(self::titre($ajoutes[$j]), $titresBase, true)) {
                $changements[] = self::ajout($ajoutes[$j++]);
                continue;
            }
            // Même titre présent des deux côtés mais pas en tête : on avance l'ajout le plus proche.
            $changements[] = self::ajout($ajoutes[$j++]);
        }

        return $changements;
    }

    /** @return array{genre:string, titre:string, avant:string, apres:string, mots:list<array{op:string, texte:string}>} */
    private static function ajout(string $texte): array
    {
        return [
            'genre' => 'ajoute', 'titre' => self::titre($texte), 'avant' => '', 'apres' => $texte,
            'mots' => array_map(static fn (string $mot): array => ['op' => 'ins', 'texte' => $mot], preg_split('/\s+/u', self::corps($texte), -1, PREG_SPLIT_NO_EMPTY) ?: []),
        ];
    }

    /** @return array{genre:string, titre:string, avant:string, apres:string, mots:list<array{op:string, texte:string}>} */
    private static function suppression(string $texte): array
    {
        return [
            'genre' => 'supprime', 'titre' => self::titre($texte), 'avant' => $texte, 'apres' => '',
            'mots' => array_map(static fn (string $mot): array => ['op' => 'del', 'texte' => $mot], preg_split('/\s+/u', self::corps($texte), -1, PREG_SPLIT_NO_EMPTY) ?: []),
        ];
    }

    /** Corps d'un paragraphe : le texte après le séparateur « — » quand l'article est nommé. */
    public static function corps(string $paragraphe): string
    {
        if (preg_match('/^(?:Art\.\s*\d+[^—.]{0,80}?|[^—.]{3,60})\s*—\s*(.+)$/u', $paragraphe, $m) === 1) {
            return trim($m[1]);
        }

        return trim($paragraphe);
    }

    /** Titre lisible d'un paragraphe : l'article s'il est nommé, sinon son début. */
    public static function titre(string $paragraphe): string
    {
        if (preg_match('/^(Art\.\s*\d+[^—.]{0,80}?)\s*—/u', $paragraphe, $m) === 1) {
            return trim($m[1]);
        }
        if (preg_match('/^([^—.]{3,60})\s*—/u', $paragraphe, $m) === 1) {
            return trim($m[1]);
        }
        $texte = trim($paragraphe);
        if (mb_strlen($texte) <= 60) {
            return $texte;
        }

        return mb_substr($texte, 0, 57) . '…';
    }

    /**
     * Diffusion mot à mot entre deux paragraphes (LCS) : les mots conservés restent en clair, les
     * remplacés portent `del` puis `ins`. Les espaces sont conservés dans l'opération courante pour que
     * l'écran n'ait pas à les recalculer.
     *
     * @return list<array{op:string, texte:string}>
     */
    public static function diffMots(string $avant, string $apres): array
    {
        $motsAvant = preg_split('/\s+/u', trim($avant), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $motsApres = preg_split('/\s+/u', trim($apres), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $n = count($motsAvant);
        $m = count($motsApres);
        $table = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $table[$i][$j] = $motsAvant[$i] === $motsApres[$j]
                    ? $table[$i + 1][$j + 1] + 1
                    : max($table[$i + 1][$j], $table[$i][$j + 1]);
            }
        }
        $operations = [];
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($motsAvant[$i] === $motsApres[$j]) {
                $operations[] = ['op' => '=', 'texte' => $motsApres[$j]];
                $i++;
                $j++;
            } elseif ($table[$i + 1][$j] >= $table[$i][$j + 1]) {
                $operations[] = ['op' => 'del', 'texte' => $motsAvant[$i]];
                $i++;
            } else {
                $operations[] = ['op' => 'ins', 'texte' => $motsApres[$j]];
                $j++;
            }
        }
        while ($i < $n) {
            $operations[] = ['op' => 'del', 'texte' => $motsAvant[$i++]];
        }
        while ($j < $m) {
            $operations[] = ['op' => 'ins', 'texte' => $motsApres[$j++]];
        }

        return $operations;
    }

    private static function xml(string $xml): ?SimpleXMLElement
    {
        $avant = libxml_use_internal_errors(true);
        $document = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($avant);

        return $document === false ? null : $document;
    }
}
