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
        $separateurs = [];
        for ($page = 2; $page <= $pages; $page++) {
            if (self::estSeparateur($textes[$page])) {
                $separateurs[] = $page;
            }
        }
        if ($separateurs === []) {
            return [$this->pieceUnique($fichier, $dossierSortie, range(1, $pages), implode("\n", $textes),
                'aucun séparateur explicite : lot conservé entier')];
        }
        if (!$this->outilsDisponibles()) {
            return [$this->pieceUnique($fichier, $dossierSortie, range(1, $pages), implode("\n", $textes),
                'outils PDF absents : lot conservé entier, aucune page perdue')];
        }

        $ranges = [];
        $debut = 1;
        foreach ($separateurs as $page) {
            if ($page > $debut) {
                $ranges[] = [$debut, $page - 1];
            }
            $debut = $page;
        }
        $ranges[] = [$debut, $pages];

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
                'analyse' => ['decoupe' => 'interne', 'separateur' => 'explicite'],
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
