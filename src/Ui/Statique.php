<?php

declare(strict_types=1);

namespace Ged\Ui;

/**
 * Service des ressources statiques pour le serveur de développement `php -S`.
 *
 * Apache sert `public/` directement (voir `public/.htaccess`) ; le serveur intégré, lui, ne pose ni
 * cache ni compression. Ce service rend les MÊMES en-têtes pour que la mesure navigateur porte sur le
 * contrat réel : cache long sur une URL empreintée, ETag/304, gzip. Il ne sert QUE `public/assets/` et
 * `favicon.svg` ; un chemin hors de `public/` n'est jamais lu.
 */
final class Statique
{
    /** Types servis par l'application (aucun type deviné à l'exécution). */
    private const MIMES = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'map' => 'application/json; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
    ];

    /** Types qui gagnent à être compressés (le binaire est déjà compressé). */
    private const COMPRESSIBLES = [
        'text/css; charset=utf-8',
        'text/javascript; charset=utf-8',
        'application/json; charset=utf-8',
        'image/svg+xml',
    ];

    public function __construct(private readonly string $racinePublique)
    {
    }

    /**
     * Réponse pour un chemin public, ou null si ce n'est pas une ressource servie ici.
     * `$version` est le `?v=` demandé : le cache immuable n'est ouvert que s'il porte l'empreinte
     * réelle du contenu.
     *
     * @return array{statut:int, entetes:array<string,string>, corps:string}|null
     */
    public function reponse(string $chemin, string $acceptEncoding = '', string $ifNoneMatch = '', ?string $version = null): ?array
    {
        $chemin = rawurldecode($chemin);
        if (preg_match('#^/assets/[^/].*$#', $chemin) !== 1 && $chemin !== '/favicon.svg') {
            return null;
        }
        $absolu = $this->absolu($chemin);
        if ($absolu === null) {
            return null;
        }
        $extension = strtolower(pathinfo($absolu, PATHINFO_EXTENSION));
        $mime = self::MIMES[$extension] ?? null;
        if ($mime === null) {
            return null;
        }
        $contenu = @file_get_contents($absolu);
        if ($contenu === false) {
            return null;
        }
        $empreinte = Assets::empreinte($absolu);
        // Cache long UNIQUEMENT si le `?v=` porte l'empreinte réelle du contenu : un paramètre forgé
        // ne doit pas rendre l'URL immuable pour un an (lot v3-perf, passe 2).
        $versionne = $version !== null && hash_equals($empreinte, $version);
        $etag = '"' . $empreinte . '"';
        $entetes = [
            'Content-Type' => $mime,
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $versionne
                ? 'public, max-age=31536000, immutable'
                : 'public, max-age=300, must-revalidate',
        ];
        $compressible = in_array($mime, self::COMPRESSIBLES, true);
        if ($compressible) {
            // La représentation dépend de Accept-Encoding, même quand CETTE réponse part en clair
            // (contenu court, client sans gzip) : un cache partagé ne doit jamais servir l'identité
            // à un client gzip, ou l'inverse. Le 304 porte le même Vary que le 200 revalidé.
            $entetes['Vary'] = 'Accept-Encoding';
        }
        if ($ifNoneMatch !== '' && trim($ifNoneMatch) === $etag) {
            return ['statut' => 304, 'entetes' => $entetes, 'corps' => ''];
        }
        if ($compressible && strlen($contenu) >= 1024 && stripos($acceptEncoding, 'gzip') !== false) {
            $compresse = gzencode($contenu, 6);
            if (is_string($compresse) && $compresse !== '') {
                $contenu = $compresse;
                $entetes['Content-Encoding'] = 'gzip';
            }
        }
        $entetes['Content-Length'] = (string) strlen($contenu);

        return ['statut' => 200, 'entetes' => $entetes, 'corps' => $contenu];
    }

    /** Sert la requête courante du serveur intégré ; false laisse la main à l'application. */
    public function servir(): bool
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $chemin = parse_url($uri, PHP_URL_PATH);
        if (!is_string($chemin)) {
            return false;
        }
        $version = isset($_GET['v']) && is_string($_GET['v']) && $_GET['v'] !== '' ? $_GET['v'] : null;
        $reponse = $this->reponse(
            $chemin,
            (string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''),
            (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''),
            $version,
        );
        if ($reponse === null) {
            return false;
        }
        http_response_code($reponse['statut']);
        foreach ($reponse['entetes'] as $nom => $valeur) {
            header($nom . ': ' . $valeur);
        }
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
            echo $reponse['corps'];
        }

        return true;
    }

    /** Chemin réel sous `public/`, ou null si le fichier n'existe pas ou sort du dossier public. */
    private function absolu(string $chemin): ?string
    {
        $base = realpath($this->racinePublique);
        $candidat = realpath($this->racinePublique . $chemin);
        if ($base === false || $candidat === false || !is_file($candidat)) {
            return null;
        }
        $base = str_replace('\\', '/', $base);
        $candidat = str_replace('\\', '/', $candidat);

        return str_starts_with($candidat, $base . '/') ? $candidat : null;
    }
}
