<?php

declare(strict_types=1);

/**
 * Mesure OCR du lot « moteur à niveaux » : sur un dossier de pièces, rend par fichier le moteur
 * utilisé, les pages, la durée et les caractères extraits ; puis le total (part des documents
 * cherchables, temps moyen par page et par niveau).
 *
 *   php tools/mesure-ocr.php --dossier=chemin/du/pack [--niveau=0|1|auto] [--limite=200] [--json]
 *
 * Niveau 0 : texte natif, puis Tesseract s'il est installé. Niveau 1 : moteur de vision configuré,
 * page par page. Aucun réseau n'est appelé si `OCR_VISION_URL` n'est pas configuré.
 */

use Ged\Config;
use Ged\Ingestion\Ocr\Chaine;
use Ged\Ingestion\Ocr\RenduPage;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(\w+)(?:=(.*))?$/', $argument, $m) === 1) {
        $options[$m[1]] = $m[2] ?? '1';
    }
}
$config = new Config(dirname(__DIR__));
$dossier = (string) ($options['dossier'] ?? $config->get('MESURE_OCR_DOSSIER', ''));
if ($dossier === '' || !is_dir($dossier)) {
    fwrite(STDERR, "Usage : php tools/mesure-ocr.php --dossier=chemin/du/pack [--niveau=0|1|auto] [--limite=200] [--json]\n");
    exit(64);
}
$niveau = (string) ($options['niveau'] ?? 'auto');
if (!in_array($niveau, ['0', '1', 'auto'], true)) {
    fwrite(STDERR, "Niveau invalide : 0, 1 ou auto attendu.\n");
    exit(64);
}
$limite = max(1, (int) ($options['limite'] ?? 200));
$jsonSeul = isset($options['json']);

$chaine = Chaine::depuisConfig($config);
$vision = $chaine->vision();
$visionPrete = $vision !== null && $vision->configure() && $vision->disponible();

$extensions = ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'tif', 'tiff'];
$fichiers = [];
foreach (scandir($dossier) ?: [] as $nom) {
    $chemin = rtrim($dossier, '/\\') . '/' . $nom;
    if (is_file($chemin) && in_array(strtolower(pathinfo($nom, PATHINFO_EXTENSION)), $extensions, true)) {
        $fichiers[] = $chemin;
    }
}
sort($fichiers);
$fichiers = array_slice($fichiers, 0, $limite);

$resultats = [];
$totaux = [
    'documents' => 0, 'cherchables' => 0, 'pages' => 0, 'caracteres' => 0,
    'duree_s' => 0.0, 'duree_niveau_0_s' => 0.0, 'pages_niveau_0' => 0,
    'duree_niveau_1_s' => 0.0, 'pages_niveau_1' => 0,
];
foreach ($fichiers as $fichier) {
    $pages = RenduPage::pages($fichier);
    $resultat = ['fichier' => basename($fichier), 'moteur' => 'aucun', 'pages' => $pages ?? 0,
        'duree_s' => 0.0, 'caracteres' => 0, 'cherchable' => false, 'note' => null];

    if ($niveau === '0' || $niveau === 'auto') {
        $debut = microtime(true);
        $lecture = $chaine->niveau0($fichier);
        $duree = microtime(true) - $debut;
        $resultat['moteur'] = $lecture['moteur'];
        $resultat['pages'] = $lecture['pages'] > 0 ? $lecture['pages'] : ($pages ?? 0);
        $resultat['duree_s'] = round($duree, 3);
        $resultat['caracteres'] = mb_strlen($lecture['texte']);
        $resultat['cherchable'] = trim($lecture['texte']) !== '';
        $totaux['duree_niveau_0_s'] += $duree;
        $totaux['pages_niveau_0'] += max(1, $resultat['pages']);
    }

    if ($niveau === '1' || ($niveau === 'auto' && $visionPrete)) {
        if (!$visionPrete) {
            $resultat['note'] = 'moteur local non configuré ou indisponible : niveau 0 conservé';
        } else {
            $debut = microtime(true);
            $textes = [];
            $pagesLues = 0;
            for ($page = 1; $page <= max(1, $pages ?? 1); $page++) {
                $texte = $vision->lirePageBornee($fichier, $page, 120);
                if ($texte !== null) {
                    $textes[] = $texte;
                    $pagesLues++;
                }
            }
            $duree = microtime(true) - $debut;
            if ($textes !== []) {
                $resultat['moteur'] = 'moteur local';
                $resultat['duree_s'] = round($duree, 3);
                $resultat['caracteres'] = mb_strlen(implode("\n\n", $textes));
                $resultat['cherchable'] = true;
                $resultat['pages'] = $pagesLues;
                $totaux['duree_niveau_1_s'] += $duree;
                $totaux['pages_niveau_1'] += $pagesLues;
            } else {
                $resultat['note'] = 'moteur local sans réponse : niveau 0 conservé';
            }
        }
    }

    $totaux['documents']++;
    $totaux['cherchables'] += $resultat['cherchable'] ? 1 : 0;
    $totaux['pages'] += $resultat['pages'];
    $totaux['caracteres'] += $resultat['caracteres'];
    $totaux['duree_s'] += $resultat['duree_s'];
    $resultats[] = $resultat;
}

$total = [
    'documents' => $totaux['documents'],
    'cherchables' => $totaux['cherchables'],
    'part_cherchable' => $totaux['documents'] > 0 ? round($totaux['cherchables'] / $totaux['documents'], 4) : 0.0,
    'pages' => $totaux['pages'],
    'caracteres' => $totaux['caracteres'],
    'duree_s' => round($totaux['duree_s'], 3),
    'temps_moyen_page_s' => $totaux['pages'] > 0 ? round($totaux['duree_s'] / $totaux['pages'], 3) : 0.0,
    'niveau_0' => [
        'pages' => $totaux['pages_niveau_0'],
        'duree_s' => round($totaux['duree_niveau_0_s'], 3),
        'temps_moyen_page_s' => $totaux['pages_niveau_0'] > 0 ? round($totaux['duree_niveau_0_s'] / $totaux['pages_niveau_0'], 3) : 0.0,
    ],
    'niveau_1' => [
        'pages' => $totaux['pages_niveau_1'],
        'duree_s' => round($totaux['duree_niveau_1_s'], 3),
        'temps_moyen_page_s' => $totaux['pages_niveau_1'] > 0 ? round($totaux['duree_niveau_1_s'] / $totaux['pages_niveau_1'], 3) : 0.0,
    ],
];

if (!$jsonSeul) {
    printf("%-40s %-14s %5s %9s %10s\n", 'Fichier', 'Moteur', 'Pages', 'Durée (s)', 'Caractères');
    foreach ($resultats as $r) {
        printf("%-40s %-14s %5d %9.3f %10d%s\n", mb_substr($r['fichier'], 0, 40), $r['moteur'], $r['pages'],
            $r['duree_s'], $r['caracteres'], $r['note'] !== null ? '  (' . $r['note'] . ')' : '');
    }
    printf("\nDocuments : %d · cherchables : %d (%.1f %%) · pages : %d · temps moyen/page : %.3f s\n",
        $total['documents'], $total['cherchables'], $total['part_cherchable'] * 100, $total['pages'], $total['temps_moyen_page_s']);
    printf("Niveau 0 : %d pages en %.3f s (%.3f s/page) · Niveau 1 : %d pages en %.3f s (%.3f s/page)\n",
        $total['niveau_0']['pages'], $total['niveau_0']['duree_s'], $total['niveau_0']['temps_moyen_page_s'],
        $total['niveau_1']['pages'], $total['niveau_1']['duree_s'], $total['niveau_1']['temps_moyen_page_s']);
}
echo (string) json_encode(['fichiers' => $resultats, 'total' => $total], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
