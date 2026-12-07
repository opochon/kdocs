<?php

declare(strict_types=1);

/**
 * Rend un gabarit transposé avec les VALEURS DE LA MAQUETTE (JSON produit par
 * tools/ui/maquette-valeurs.mjs). Sert à la mesure `tools/ui/ecart-maquette.mjs` :
 * on compare le gabarit généré à `maquettes-kged/reference-1600/<Ecran>.png`.
 *
 * Usage : php tools/ui/rendre-maquette.php <Ecran> [fichier.html]
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

$nom = (string) ($argv[1] ?? '');
if ($nom === '') {
    fwrite(STDERR, "Usage : rendre-maquette.php <Ecran> [fichier.html]\n");
    exit(2);
}
$fichier = $racine . '/templates/maquette/valeurs/' . $nom . '.json';
if (!is_file($fichier)) {
    fwrite(STDERR, "Valeurs absentes : $fichier\n");
    exit(2);
}
$valeurs = json_decode((string) file_get_contents($fichier), true);
if (!is_array($valeurs)) {
    fwrite(STDERR, "Valeurs illisibles : $fichier\n");
    exit(2);
}
$ecran = \Ged\Ui\Maquette\Ecran::depuisRacine($racine);
// `true` = rendu de MESURE : il garde la pièce de référence des captures
// (la route applicative, elle, ne la montre jamais). Sans cela, le gabarit
// mesuré ne serait plus comparable à `maquettes-kged/reference-1600`.
$corps = $ecran->html($nom, $valeurs, null, [], true);
// Lot v5-ecran-appareils : le discriminateur est le bloc <style> que le
// transposeur écrit EN TÊTE du corps (`<style>…</style>` puis le HTML). Une page
// TRANSPOSÉE — ou un alias qui l'inclut (MatricePermissions) — commence ainsi et
// reste rendue à l'identique ; une page COMPOSÉE (AppareilsRelies) commence par son
// balisage et reçoit les feuilles de la route, sinon elle serait mesurée sans mise
// en page et l'écart ne voudrait rien dire. (Les composants partagés Entete/Rail
// peuvent contenir un <style> plus loin : seul le DÉBUT fait foi.)
$feuilles = '';
if (!str_starts_with(ltrim($corps), '<style>')) {
    foreach ([
        '/public/assets/vendor/bootstrap/bootstrap.min.css',
        '/public/assets/css/ged.css',
        '/public/assets/css/bootstrap-ged.css',
        '/public/assets/vendor/fluentui/fluent-clair.css',
        '/public/assets/css/fluent-ged.css',
    ] as $feuille) {
        if (is_file($racine . $feuille)) {
            $feuilles .= '<link rel="stylesheet" href="file://' . htmlspecialchars($racine . $feuille, ENT_QUOTES, 'UTF-8') . '">';
        }
    }
}
$html = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><title>' . htmlspecialchars($nom, ENT_QUOTES, 'UTF-8')
    . '</title>' . $feuilles . '</head><body style="margin:0">' . $corps . '</body></html>';

if (isset($argv[2])) {
    file_put_contents($argv[2], $html);
} else {
    echo $html;
}
