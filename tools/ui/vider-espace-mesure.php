<?php

declare(strict_types=1);

/**
 * Vide l'espace personnel du SEUL compte de mesure (`GED_UI_COMPTE`) dans le fonds synthétique,
 * avant chaque contexte de la mesure d'actions.
 *
 *   DB_NAME=gedv2_test APP_ENV=test STORAGE_ROOT=tests/corpus/apercu/documents \
 *     php tools/ui/vider-espace-mesure.php
 *
 * Pourquoi : les widgets « Récents » et « Favoris » changent les actions rendues (par exemple le
 * lien « Tout voir » est réétiqueté par le JS quand un récent existe). Sans état fixe, deux mesures
 * successives ne rendent pas le même DOM. Ce script ne touche AUCUN autre compte : il remplace la
 * liste du compte de mesure par une liste vide dans `.ged/recents.json` et `.ged/favoris.json`.
 * La mesure sauvegarde et restaure ces fichiers autour de son exécution.
 */

use Ged\Config;
use Ged\Socle\Registre;

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';
putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
putenv('STORAGE_ROOT=tests/corpus/apercu/documents');

$compte = trim((string) (getenv('GED_UI_COMPTE') ?: 'mesure-ecrans@gedv2.test'));
if ($compte === '') {
    fwrite(STDERR, "compte de mesure vide\n");
    exit(1);
}

$registre = new Registre(new Config($racine));
foreach (['recents', 'favoris'] as $nom) {
    $registre->modifier($nom, static function (array $etat) use ($compte): array {
        $etat[$compte] = [];

        return $etat;
    });
}

echo "espace de mesure vidé pour {$compte}\n";
