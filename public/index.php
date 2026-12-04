<?php

declare(strict_types=1);

// Serveur de dev (php -S) : les autres fichiers statiques sont servis tels quels. Les ressources de
// `public/assets/` et le favicon passent par `Ged\Ui\Statique`, qui pose les mêmes en-têtes que la
// configuration Apache (cache long sur URL empreintée, ETag, gzip) — sinon la mesure navigateur
// porterait sur un serveur qui ne cache rien.
$cheminDev = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$racineDev = (string) realpath(__DIR__);
$fichierDev = realpath(__DIR__ . $cheminDev);
if (PHP_SAPI === 'cli-server'
    && $fichierDev !== false
    && is_file($fichierDev)
    && str_starts_with(str_replace('\\', '/', $fichierDev), str_replace('\\', '/', $racineDev) . '/')
    && preg_match('#^/(?:assets/|favicon\.svg$)#', $cheminDev) !== 1) {
    return false;
}

require dirname(__DIR__) . '/vendor/autoload.php';

// Mode mesure (`GED_PERF_TRACE=1`) : temps par étape dans var/perf/requetes.ndjson. Hors mesure, aucun coût.
Ged\Perf\Chrono::demarrer();

if (PHP_SAPI === 'cli-server' && (new Ged\Ui\Statique(__DIR__))->servir()) {
    Ged\Perf\Chrono::terminer();

    return;
}

Ged\Kernel::creer(dirname(__DIR__))->run();

// Secours sans démon : la réponse est partie, un tour court d'ingestion si personne n'est passé (RelaisWeb).
Ged\Ingestion\RelaisWeb::apresReponse(new Ged\Config(dirname(__DIR__)));

Ged\Perf\Chrono::terminer();
