<?php

declare(strict_types=1);

/**
 * GEDv2 — fabrication HORS requête des artefacts d'aperçu (secteur Recherche & aperçu).
 *
 *   php tools/miniatures.php
 *
 * Aucun artefact n'est produit pendant une requête HTTP : la route `/documents/{id}/miniature` et la
 * visionneuse servent seulement ce qui est déjà présent dans `.apercu/`, à côté des documents. Le même
 * préchauffage tourne à l'indexation (`Ingestion\Pilote`). Une absence d'outil (LibreOffice, pdftoppm,
 * convertisseur .msg…) n'est pas une erreur du produit : c'est un message nommé.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Ged\Apercu\ConvertisseurMsg;
use Ged\Apercu\Miniature;
use Ged\Apercu\Outils;
use Ged\Apercu\Source;
use Ged\Config;

$config = new Config(dirname(__DIR__));
Outils::depuisConfig($config);
ConvertisseurMsg::depuisConfig($config);
$source = Source::depuis($config);
$dossier = Miniature::dossier($source);
if (!is_dir($dossier) && !mkdir($dossier, 0777, true) && !is_dir($dossier)) {
    fwrite(STDERR, "Impossible de créer le dossier d'aperçus : $dossier\n");
    exit(1);
}

$miniature = new Miniature();
$faits = 0;
$avecCause = 0;

echo "Aperçus — {$source->racine()}\n";
foreach ($source->toutes() as $piece) {
    $bilan = $miniature->prechauffer($piece, $dossier);
    if ($bilan['raisons'] === []) {
        $faits++;
        echo sprintf("  ok   %5d  %s  (%s)\n", $piece->id, $piece->nom(), implode(', ', $bilan['genere']));
    } else {
        $avecCause++;
        echo sprintf("  --   %5d  %s  (%s)\n", $piece->id, $piece->nom(), implode(' ; ', $bilan['raisons']));
    }
}

echo "Bilan : $faits pièce(s) préchauffée(s), $avecCause pièce(s) avec une cause nommée.\n";
