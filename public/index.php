<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// Mode mesure (`GED_PERF_TRACE=1`) : temps par étape dans var/perf/requetes.ndjson. Hors mesure, aucun coût.
Ged\Perf\Chrono::demarrer();

// 1. Ressources `public/assets/` et favicon : `Ged\Ui\Statique` seul compare le `?v=` au CONTENU du
//    fichier, puis pose cache long/ETag/gzip. Actif sur `php -S` ET sur Apache (réécriture des URLs
//    `?v=` vers ce point d'entrée) : un `?v=` forgé ne devient jamais immuable un an.
if ((new Ged\Ui\Statique(__DIR__))->servir()) {
    Ged\Perf\Chrono::terminer();

    return;
}

// 2. Serveur de dev (php -S) : les autres fichiers réels sous `public/` sont servis ICI avec les
//    en-têtes de production (`public/.htaccess`). Le serveur intégré ne pose aucun `Cache-Control`.
//    Seuls les fichiers réels sous `public/` sont servis ; aucun `.php` ni fichier caché.
if (PHP_SAPI === 'cli-server') {
    $cheminDemande = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $fichier = realpath(__DIR__ . $cheminDemande);
    $public = realpath(__DIR__);
    if ($fichier !== false && $public !== false && str_starts_with($fichier, $public . DIRECTORY_SEPARATOR)
        && is_file($fichier) && !str_ends_with(strtolower($fichier), '.php')
        && !str_starts_with(basename($fichier), '.')) {
        $mimes = ['css' => 'text/css; charset=UTF-8', 'js' => 'text/javascript; charset=UTF-8',
            'mjs' => 'text/javascript; charset=UTF-8', 'json' => 'application/json',
            'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif', 'webp' => 'image/webp', 'tif' => 'image/tiff', 'tiff' => 'image/tiff',
            'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
            'pdf' => 'application/pdf', 'map' => 'application/json', 'txt' => 'text/plain; charset=UTF-8'];
        $extension = strtolower(pathinfo($fichier, PATHINFO_EXTENSION));
        $etag = '"' . md5($cheminDemande . '|' . filemtime($fichier) . '|' . filesize($fichier)) . '"';
        header('Content-Type: ' . ($mimes[$extension] ?? 'application/octet-stream'));
        header('ETag: ' . $etag);
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int) filemtime($fichier)) . ' GMT');
        // Hors `assets/` (déjà traité par Statique) aucune empreinte n'est vérifiée ici : on revalide
        // toujours, plutôt que de figer un an une URL dont le `?v=` serait forgé.
        header('Cache-Control: no-cache');
        if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            Ged\Perf\Chrono::terminer();

            return true;
        }
        header('Content-Length: ' . (string) filesize($fichier));
        readfile($fichier);
        Ged\Perf\Chrono::terminer();

        return true;
    }
}

Ged\Kernel::creer(dirname(__DIR__))->run();

// Secours sans démon : la réponse est partie, un tour court d'ingestion si personne n'est passé (RelaisWeb).
Ged\Ingestion\RelaisWeb::apresReponse(new Ged\Config(dirname(__DIR__)));

Ged\Perf\Chrono::terminer();
