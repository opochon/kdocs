<?php

declare(strict_types=1);

/**
 * Point 6b — remet la page d'ouverture du compte synthétique à sa valeur de repos (`a-traiter`).
 * Appelé avant ET après le parcours `page-ouverture.spec.ts` : aucun autre parcours e2e n'hérite
 * d'une préférence laissée par celui-ci. Base gedv2_test seulement, aucun nom réel.
 */
$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

$config = new Ged\Config($racine);
if ($config->get('DB_NAME') !== 'gedv2_test') {
    fwrite(STDERR, "préparation refusée : base de test attendue\n");
    exit(1);
}
$preferences = new Ged\Socle\Preferences($config);
$utilisateur = 'testeur@gedv2.test';
$reglages = $preferences->lire($utilisateur);
$reglages['page_accueil'] = 'a-traiter';
$preferences->enregistrer($utilisateur, $reglages);
echo "page d'ouverture de $utilisateur : a-traiter\n";
