<?php

declare(strict_types=1);

namespace Ged\Ingestion;

use Ged\Apercu\Outils;
use Ged\Ingestion\Ocr\RenduPage;
use Ged\Ingestion\Ocr\TexteNatifPdf;

/**
 * Découpe interne, sans CMD v4 : un fichier n'est scindé QUE sur un séparateur explicite
 * (« --- », « *** », « nouveau document », « séparateur »…). Sans séparateur, le lot reste UN
 * document — jamais une fausse coupe. Les pages de chaque pièce sont extraites avec les outils
 * PDF locaux ; s'ils manquent, le lot entier reste un document (aucune page perdue).
 */
final class DecoupeurInterne implements Decoupeur
{
    private const SEPARATEURS = ['---', '***', '___', 'nouveau document', 'separateur', 'séparateur',
        'séparateur de document', 'separateur de document'];

    public function decouper(string $fichier, string $dossierSortie): array
    {
        if (!is_dir($dossierSortie) && !mkdir($dossierSortie, 0775, true) && !is_dir($dossierSortie)) {
            throw new \RuntimeException('Dossier de sortie impossible à créer : ' . $dossierSortie);
        }
        $extension = strtolower(pathinfo($fichier, PATHINFO_EXTENSION));
        if ($extension !== 'pdf') {
            return [$this->pieceUnique($fichier, $dossierSortie, [1], '', 'document unique, aucun moteur PDF')];
        }

        $pages = RenduPage::pages($fichier) ?? 1;
        $natif = new TexteNatifPdf();
        $textes = [];
        for ($page = 1; $page <= $pages; $page++) {
            $textes[$page] = $natif->lirePage($fichier, $page) ?? '';
        }
        // Déclencheurs de coupe, par page : séparateur explicite, PAGE BLANCHE de séparation, ou
        // EN-TÊTE d'un nouveau document (facture/contrat/courrier avec une référence DIFFÉRENTE de
        // celle de la page précédente). C'est ce dernier cas qui manquait : un scan de 10 pièces
        // restait UN document de 10 pages (constat 6 de la recette).
        $declencheurs = self::declencheurs($textes, $pages);
        if ($declencheurs === []) {
            return [$this->pieceUnique($fichier, $dossierSortie, range(1, $pages), implode("\n", $textes),
                'aucun séparateur explicite : lot conservé entier')];
        }
        if (!$this->outilsDisponibles()) {
            return [$this->pieceUnique($fichier, $dossierSortie, range(1, $pages), implode("\n", $textes),
                'outils PDF absents : lot conservé entier, aucune page perdue')];
        }

        $ranges = [];
        $parDebut = [1 => 'entete'];
        $debut = 1;
        foreach ($declencheurs as $page => $type) {
            if ($page === $debut) {
                // La pièce commence déjà ici (page blanche juste avant) : son en-tête ne crée pas
                // une seconde coupe et ne remplace pas le déclencheur d'origine.
                continue;
            }
            if ($page > $debut) {
                $ranges[] = [$debut, $page - 1];
            }
            // Une page blanche est un SÉPARATEUR : elle n'appartient à aucune pièce. Un séparateur
            // textuel et un en-tête appartiennent à la pièce qui commence (aucune page perdue).
            $debut = $type === 'page blanche' ? $page + 1 : $page;
            if ($debut <= $pages) {
                $parDebut[$debut] = $type;
            }
        }
        if ($debut <= $pages) {
            $ranges[] = [$debut, $pages];
        }

        $pieces = [];
        $numero = 1;
        foreach ($ranges as [$premier, $dernier]) {
            $plages = range($premier, $dernier);
            $cible = $dossierSortie . '/piece-' . $numero . '.pdf';
            if (!$this->extraire($fichier, $plages, $cible)) {
                // Une extraction impossible ne perd aucune page : on rend le lot entier.
                return [$this->pieceUnique($fichier, $dossierSortie, range(1, $pages), implode("\n", $textes),
                    'extraction impossible : lot conservé entier')];
            }
            $pieces[] = [
                'fichier' => $cible,
                'pages' => $plages,
                'texte' => trim(implode("\n", array_map(static fn (int $p): string => $textes[$p], $plages))),
                'analyse' => ['decoupe' => 'interne', 'separateur' => $parDebut[$premier] ?? 'entete'],
            ];
            $numero++;
        }

        return $pieces;
    }

    /**
     * @param list<int> $pages
     * @return array{fichier:string, pages:list<int>, texte:string, analyse:array<string, mixed>}
     */
    private function pieceUnique(string $fichier, string $dossierSortie, array $pages, string $texte, string $raison): array
    {
        $cible = $dossierSortie . '/piece-1.' . (strtolower(pathinfo($fichier, PATHINFO_EXTENSION)) ?: 'bin');
        if (!@copy($fichier, $cible)) {
            throw new \RuntimeException('copie de la pièce impossible : ' . basename($fichier));
        }

        return ['fichier' => $cible, 'pages' => $pages, 'texte' => trim($texte),
            'analyse' => ['decoupe' => 'interne', 'raison' => $raison]];
    }

    /** @param list<int> $pages */
    private function extraire(string $fichier, array $pages, string $cible): bool
    {
        $temporaire = sys_get_temp_dir() . '/gedv2-decoupe-' . bin2hex(random_bytes(4));
        if (!mkdir($temporaire, 0775, true) && !is_dir($temporaire)) {
            return false;
        }
        $parties = [];
        foreach ($pages as $page) {
            $partie = $temporaire . '/p' . $page . '.pdf';
            $r = ProcessusBorne::executer(['pdfseparate', '-f', (string) $page, '-l', (string) $page,
                $fichier, $partie], 60);
            if ($r['code'] !== 0 || $r['interrompu'] || !is_file($partie)) {
                $this->nettoyer($temporaire);

                return false;
            }
            $parties[] = $partie;
        }
        if (count($parties) === 1) {
            $ok = @rename($parties[0], $cible);
        } else {
            $r = ProcessusBorne::executer(array_merge(['pdfunite'], $parties, [$cible]), 120);
            $ok = $r['code'] === 0 && !$r['interrompu'] && is_file($cible);
        }
        $this->nettoyer($temporaire);

        return $ok;
    }

    private function outilsDisponibles(): bool
    {
        return Outils::pdftoppm() !== null && self::binairePresent('pdfseparate') && self::binairePresent('pdfunite');
    }

    private static function binairePresent(string $binaire): bool
    {
        $r = ProcessusBorne::executer([$binaire, '-v'], 10);

        return !$r['interrompu'] && str_contains(mb_strtolower($r['sortie']), mb_strtolower($binaire));
    }

    /**
     * Coupes à opérer et leur déclencheur, par page de début.
     *
     * @param array<int, string> $textes texte par page (1-indexé)
     * @return array<int, string> page → 'explicite' | 'page blanche' | 'entete'
     */
    private static function declencheurs(array $textes, int $pages): array
    {
        $declencheurs = [];
        $derniere = self::signature($textes[1] ?? '');
        for ($page = 2; $page <= $pages; $page++) {
            $texte = $textes[$page] ?? '';
            if (self::estSeparateur($texte)) {
                $declencheurs[$page] = 'explicite';
                $derniere = self::signature($texte) ?? $derniere;

                continue;
            }
            if (trim($texte) === '') {
                // Une page blanche n'est un séparateur que si du contenu suit : une page blanche en
                // fin de lot n'ajoute pas une pièce vide.
                if (self::contenuApres($textes, $page, $pages)) {
                    $declencheurs[$page] = 'page blanche';
                }

                continue;
            }
            $signature = self::signature($texte);
            if ($signature !== null && $derniere !== null && $signature !== $derniere
                && !self::memeDocument($derniere, $signature)) {
                $declencheurs[$page] = 'entete';
            }
            if ($signature !== null) {
                $derniere = $signature;
            }
        }

        return $declencheurs;
    }

    /**
     * Signature d'un début de document : type (facture, contrat, courrier…) et référence lue dans le
     * texte. `null` quand la page ressemble à une suite, pas à un en-tête — on ne coupe jamais sur une
     * page de continuation.
     */
    private static function signature(string $texte): ?string
    {
        $lignes = [];
        foreach (preg_split('/\R/', $texte) ?: [] as $ligne) {
            $ligne = trim($ligne);
            if ($ligne !== '') {
                $lignes[] = $ligne;
            }
            if (count($lignes) >= 6) {
                break;
            }
        }
        foreach ($lignes as $ligne) {
            if (preg_match('/^(facture|invoice|note de d[ée]bit|note de cr[ée]dit|contrat|police|attestation|d[ée]compte|quittance|relev[ée]|courrier)\b/iu',
                $ligne, $trouve) === 1) {
                $reference = self::reference($texte);

                // Sans référence, l'en-tête est normalisé : « … page 2 » ou une ponctuation de fin ne
                // doit pas faire croire à un nouveau document.
                $entete = preg_replace('/\bpage\s+\d+\b/iu', '', $ligne) ?? $ligne;
                $entete = trim((string) preg_replace('/\s+/u', ' ', $entete));

                return mb_strtolower($trouve[1]) . '|' . ($reference ?? mb_substr($entete, 0, 60));
            }
        }

        return null;
    }

    /**
     * Même type et une référence absente d'un côté : c'est la MÊME pièce qui continue (un en-tête
     * répété sans numéro ne doit pas produire une fausse coupe).
     */
    private static function memeDocument(string $a, string $b): bool
    {
        [$typeA, $refA] = array_pad(explode('|', $a, 2), 2, '');
        [$typeB, $refB] = array_pad(explode('|', $b, 2), 2, '');

        return $typeA === $typeB && ($refA === $refB || $refA === '' || $refB === '');
    }

    /** Référence de document (« Facture n° F-2026-118 », « Invoice #A-42 », « Référence : 1234 »). */
    private static function reference(string $texte): ?string
    {
        // L'extraction PDF transforme parfois « n° » en « n´ » ou « nº » : toutes ces formes désignent
        // le numéro de pièce. Sans elles, deux pages du MÊME document étaient vues comme deux pièces.
        if (preg_match('/(?:n[o°´\'’º]|no\.?|num[ée]ro|r[ée]f[ée]rence|#)\s*[:.]?\s*([A-Z0-9][A-Z0-9._\/-]{2,})/iu',
            $texte, $trouve) === 1) {
            return mb_strtoupper($trouve[1]);
        }

        return null;
    }

    /** @param array<int, string> $textes */
    private static function contenuApres(array $textes, int $page, int $pages): bool
    {
        for ($suivante = $page + 1; $suivante <= $pages; $suivante++) {
            if (trim($textes[$suivante] ?? '') !== '') {
                return true;
            }
        }

        return false;
    }

    private static function estSeparateur(string $texte): bool
    {
        foreach (preg_split('/\R/', $texte) ?: [] as $ligne) {
            if (in_array(mb_strtolower(trim($ligne)), self::SEPARATEURS, true)) {
                return true;
            }
        }

        return false;
    }

    private function nettoyer(string $dossier): void
    {
        foreach (glob($dossier . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($dossier);
    }
}
