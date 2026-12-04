<?php

declare(strict_types=1);

/**
 * Écrit le numéro de build de l'en-tête dans `var/build.txt`, depuis la version de `produit.json`
 * et l'instant du commit déployé (`git log -1`), en heure locale Europe/Zurich.
 *
 *   php tools/build.php
 *
 * À appeler au DÉPLOIEMENT (crochet de mise en ligne) ou par l'installateur. La requête HTTP ne
 * calcule jamais ce numéro : elle lit le fichier.
 */

$racine = dirname(__DIR__);
require $racine . '/vendor/autoload.php';

use Ged\Ui\Build;
use Ged\Ui\Produit;

try {
    $version = Produit::depuisRacine($racine)->version;
    $fichier = Build::enregistrer($racine, $version, Build::horodatageDeploiement($racine));
    echo 'Build ' . basename($fichier) . ' : ' . Build::depuisRacine($racine)->libelle() . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'build : ' . $e->getMessage() . "\n");
    exit(1);
}
