<?php

declare(strict_types=1);

// Serveur de dev (php -S) : les autres fichiers statiques sont servis tels quels. Les ressources de
// `public/assets/` et le favicon passent par `Ged\Ui\Statique`, qui pose les en-têtes du contrat
// (cache long sur URL empreintée, ETag, gzip). Sous Apache, les URLs `?v=` sont réécrites vers ce
// même point d'entrée : Apache ne peut pas hacher le fichier, et un `?v=` forgé ne doit pas devenir
// immuable un an. Sans `?v=`, Apache sert le fichier directement avec une revalidation courte.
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

// `Statique` ne répond qu'aux chemins `public/assets/` et au favicon ; sinon il rend false et Slim
// prend la main. Il est actif sur `php -S` ET sur Apache (réécriture des URLs `?v=`), pour que le
// cache immuable soit posé au même endroit et après la même vérification du contenu.
if ((new Ged\Ui\Statique(__DIR__))->servir()) {
    Ged\Perf\Chrono::terminer();

    return;
}

Ged\Kernel::creer(dirname(__DIR__))->run();

// Secours sans démon : la réponse est partie, un tour court d'ingestion si personne n'est passé (RelaisWeb).
Ged\Ingestion\RelaisWeb::apresReponse(new Ged\Config(dirname(__DIR__)));

Ged\Perf\Chrono::terminer();
