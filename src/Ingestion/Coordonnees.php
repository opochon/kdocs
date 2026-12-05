<?php

declare(strict_types=1);

namespace Ged\Ingestion;

use Ged\Config;

/**
 * COORDONNÉES DE LECTURE — localise le passage qui justifie un champ proposé.
 *
 * Le Classeur écrit déjà, pour chaque champ, le passage réel de la pièce (« Total CHF 1 254.00 »).
 * Ce service y ajoute la ZONE : page et rectangle relatifs (0..1) calculés à partir des mots rendus
 * par `pdftotext -bbox` (poppler) ou, pour une image scannée, par `tesseract … tsv`. L'écran peut
 * alors amener l'aperçu sur la page et surligner le passage, sans deviner une position.
 *
 * Aucune zone n'est inventée : un outil absent, un PDF image sans mot ou un passage introuvable
 * laissent la justification intacte, sans coordonnées.
 */
final class Coordonnees
{
    /**
     * Complète les justifications d'une pièce par `zone` quand le passage est localisable.
     *
     * @param array<string, array<string, mixed>> $justifications
     * @return array<string, array<string, mixed>>
     */
    public static function zones(string $fichier, array $justifications): array
    {
        if ($justifications === [] || !is_file($fichier)) {
            return $justifications;
        }
        $extension = strtolower(pathinfo($fichier, PATHINFO_EXTENSION));
        if ($extension === 'pdf') {
            $html = self::bboxPdf($fichier);

            return $html === null ? $justifications : self::zonesDepuisBbox($html, $justifications);
        }
        if (in_array($extension, ['png', 'jpg', 'jpeg', 'tif', 'tiff', 'webp'], true)) {
            $tsv = self::tsvImage($fichier);

            return $tsv === null ? $justifications : self::zonesDepuisTsv($tsv, $justifications);
        }

        return $justifications;
    }

    /**
     * Parse la sortie `pdftotext -bbox` (HTML XHTML de poppler). Les positions sont normalisées par la
     * taille de la page : le rendu PDF.js peut changer d'échelle sans que la zone bouge.
     *
     * @param array<string, mixed> $justifications
     * @return array<string, mixed>
     */
    public static function zonesDepuisBbox(string $html, array $justifications): array
    {
        if ($justifications === [] || !str_contains($html, '<page')) {
            return $justifications;
        }
        $pages = [];
        if (preg_match_all('/<page\b([^>]*)>(.*?)<\/page>/s', $html, $blocs, PREG_SET_ORDER) !== false) {
            foreach ($blocs as $bloc) {
                $attributs = self::attributs($bloc[1]);
                $largeur = (float) ($attributs['width'] ?? 0);
                $hauteur = (float) ($attributs['height'] ?? 0);
                $mots = [];
                if (preg_match_all('/<word\b([^>]*)>(.*?)<\/word>/s', $bloc[2], $motsBruts, PREG_SET_ORDER) !== false) {
                    foreach ($motsBruts as $motBrut) {
                        $a = self::attributs($motBrut[1]);
                        $texte = html_entity_decode(strip_tags($motBrut[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        $mots[] = [
                            'texte' => trim($texte),
                            'x0' => (float) ($a['xmin'] ?? 0),
                            'y0' => (float) ($a['ymin'] ?? 0),
                            'x1' => (float) ($a['xmax'] ?? 0),
                            'y1' => (float) ($a['ymax'] ?? 0),
                        ];
                    }
                }
                $pages[] = ['largeur' => $largeur, 'hauteur' => $hauteur, 'mots' => $mots];
            }
        }

        return self::localiser($pages, $justifications);
    }

    /**
     * Parse la sortie TSV de Tesseract (niveau 5 : un mot par ligne, colonnes left/top/width/height).
     * Les dimensions de page sont déduites du plus grand bord observé, faute de mieux dans ce format.
     *
     * @param array<string, mixed> $justifications
     * @return array<string, mixed>
     */
    public static function zonesDepuisTsv(string $tsv, array $justifications): array
    {
        $lignes = preg_split('/\R/', trim($tsv)) ?: [];
        if (count($lignes) < 2) {
            return $justifications;
        }
        $mots = [];
        $droite = 1.0;
        $bas = 1.0;
        foreach ($lignes as $index => $ligne) {
            if ($index === 0) {
                continue;
            }
            $colonnes = explode("\t", $ligne);
            if (count($colonnes) < 12 || $colonnes[0] !== '5') {
                continue;
            }
            $texte = trim((string) ($colonnes[11] ?? ''));
            if ($texte === '') {
                continue;
            }
            $x = (float) $colonnes[6];
            $y = (float) $colonnes[7];
            $l = (float) $colonnes[8];
            $h = (float) $colonnes[9];
            $droite = max($droite, $x + $l);
            $bas = max($bas, $y + $h);
            $mots[] = ['texte' => $texte, 'x0' => $x, 'y0' => $y, 'x1' => $x + $l, 'y1' => $y + $h];
        }

        return self::localiser([['largeur' => $droite, 'hauteur' => $bas, 'mots' => $mots]], $justifications);
    }

    /** Sortie HTML de `pdftotext -bbox`, ou null si l'outil ne sait pas produire de coordonnées. */
    private static function bboxPdf(string $fichier): ?string
    {
        $binaire = self::binaire('PDFTOTEXT_BINAIRE', 'pdftotext');
        $resultat = ProcessusBorne::executer([$binaire, '-bbox', '-enc', 'UTF-8', $fichier, '-'], 30);
        if (!$resultat['interrompu'] && str_contains($resultat['sortie'], '<word')) {
            return $resultat['sortie'];
        }
        // Certains binaires n'exposent que `-bbox-layout` : même contenu, même parseur.
        $resultat = ProcessusBorne::executer([$binaire, '-bbox-layout', '-enc', 'UTF-8', $fichier, '-'], 30);
        if (!$resultat['interrompu'] && str_contains($resultat['sortie'], '<word')) {
            return $resultat['sortie'];
        }
        if (!$resultat['interrompu'] && !str_contains($resultat['sortie'], 'Usage:')) {
            error_log('coordonnées : pdftotext -bbox sans mot exploitable pour ' . basename($fichier));
        }

        return null;
    }

    /** Sortie TSV de Tesseract, ou null si l'OCR local est absent. */
    private static function tsvImage(string $fichier): ?string
    {
        $binaire = self::binaire('TESSERACT_BINAIRE', 'tesseract');
        $langues = (new Config(dirname(__DIR__, 2)))->get('TESSERACT_LANGUES', 'fra+deu+ita+eng');
        $resultat = ProcessusBorne::executer([$binaire, $fichier, 'stdout', '-l', $langues, 'tsv'], 120);
        if ($resultat['interrompu'] || $resultat['code'] !== 0 || !str_contains($resultat['sortie'], "\t")) {
            return null;
        }

        return $resultat['sortie'];
    }

    private static function binaire(string $cle, string $defaut): string
    {
        $valeur = trim((string) getenv($cle));

        return $valeur !== '' ? $valeur : $defaut;
    }

    /**
     * @param list<array{largeur:float, hauteur:float, mots:list<array{texte:string,x0:float,y0:float,x1:float,y1:float}>}> $pages
     * @param array<string, mixed> $justifications
     * @return array<string, mixed>
     */
    private static function localiser(array $pages, array $justifications): array
    {
        foreach ($justifications as $champ => $justification) {
            if (!is_array($justification) || !is_string($justification['passage'] ?? null)) {
                continue;
            }
            $passage = trim((string) $justification['passage']);
            if ($passage === '') {
                continue;
            }
            $zone = self::trouver($passage, $pages);
            if ($zone !== null) {
                $justifications[$champ]['zone'] = $zone;
            }
        }

        return $justifications;
    }

    /**
     * @param list<array{largeur:float, hauteur:float, mots:list<array{texte:string,x0:float,y0:float,x1:float,y1:float}>}> $pages
     * @return array{page:int, x:float, y:float, largeur:float, hauteur:float}|null
     */
    private static function trouver(string $passage, array $pages): ?array
    {
        $cible = self::mots($passage);
        if ($cible === []) {
            return null;
        }
        foreach ($pages as $index => $page) {
            if ($page['largeur'] <= 0 || $page['hauteur'] <= 0) {
                continue;
            }
            // Un « mot » de pdftotext peut porter sa ponctuation (« 254.00 ») : on le découpe en jetons,
            // chacun gardant le rectangle du mot. Le passage et la page se comparent alors mot à mot.
            $jetons = [];
            foreach ($page['mots'] as $mot) {
                foreach (self::mots($mot['texte']) as $texte) {
                    $jetons[] = $mot + ['mot' => $texte];
                }
            }
            $motsPage = array_column($jetons, 'mot');
            $taille = count($cible);
            for ($debut = 0; $debut < count($motsPage); $debut++) {
                foreach ([$taille, $taille + 1, max(1, $taille - 1)] as $longueur) {
                    if ($debut + $longueur > count($motsPage)) {
                        continue;
                    }
                    $fenetre = array_slice($motsPage, $debut, $longueur);
                    if ($fenetre !== $cible) {
                        continue;
                    }
                    $mots = array_slice($jetons, $debut, $longueur);
                    $x0 = min(array_column($mots, 'x0'));
                    $y0 = min(array_column($mots, 'y0'));
                    $x1 = max(array_column($mots, 'x1'));
                    $y1 = max(array_column($mots, 'y1'));

                    return [
                        'page' => $index + 1,
                        'x' => round($x0 / $page['largeur'], 6),
                        'y' => round($y0 / $page['hauteur'], 6),
                        'largeur' => round(($x1 - $x0) / $page['largeur'], 6),
                        'hauteur' => round(($y1 - $y0) / $page['hauteur'], 6),
                    ];
                }
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function mots(string $texte): array
    {
        $normalise = self::normaliser($texte);

        return $normalise === '' ? [] : explode(' ', $normalise);
    }

    /** Même pliage que le Classeur : accents, ligatures et ponctuation ne changent pas le mot. */
    private static function normaliser(string $texte): string
    {
        $texte = mb_strtolower($texte, 'UTF-8');
        $texte = strtr($texte, [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a',
            'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y',
            'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss',
        ]);
        $texte = preg_replace('/[^a-z0-9]+/', ' ', $texte) ?? '';

        return trim((string) preg_replace('/\s+/', ' ', $texte));
    }

    /** @return array<string, string> attributs XML en minuscules */
    private static function attributs(string $source): array
    {
        $attributs = [];
        if (preg_match_all('/([A-Za-z][A-Za-z0-9_-]*)\s*=\s*"([^"]*)"/', $source, $trouves, PREG_SET_ORDER) !== false) {
            foreach ($trouves as $trouve) {
                $attributs[strtolower($trouve[1])] = $trouve[2];
            }
        }

        return $attributs;
    }
}
