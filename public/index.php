<?php

declare(strict_types=1);

// Serveur de dev (php -S) : les fichiers statiques sont servis ICI avec les en-têtes de cache de la
// production (`public/.htaccess`). Le serveur intégré ne pose aucun `Cache-Control` ; sans ce relais,
// une ressource versionnée serait revalidée à chaque page et la mesure « à froid » ne prouverait rien.
// Seuls les fichiers réels sous `public/` sont servis ; aucun `.php` ni fichier caché.
if (PHP_SAPI === 'cli-server') {
    $cheminDemande = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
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
        // Une URL porte l'empreinte (`?v=…`) : cache long et immuable. Sans empreinte (module importé
        // par un autre module ES), on revalide : un déploiement ne laisse jamais un script périmé.
        header('Cache-Control: ' . (isset($_GET['v']) ? 'public, max-age=31536000, immutable' : 'no-cache'));
        if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);

            return true;
        }
        header('Content-Length: ' . (string) filesize($fichier));
        readfile($fichier);

        return true;
    }
}

require dirname(__DIR__) . '/vendor/autoload.php';

Ged\Kernel::creer(dirname(__DIR__))->run();

// Secours sans démon : la réponse est partie, un tour court d'ingestion si personne n'est passé (RelaisWeb).
Ged\Ingestion\RelaisWeb::apresReponse(new Ged\Config(dirname(__DIR__)));
