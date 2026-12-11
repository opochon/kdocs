<?php

declare(strict_types=1);

/**
 * Lecture SEULE des droits NTFS/AD d'un partage (préalable au mapping vers GEDv2).
 *
 *   php tools/lire-droits-partage.php --chemin="C:\ged-local\fonds" [--json]
 *
 * Sortie : pour chaque dossier, les comptes/groupes, leurs droits Windows, l'héritage et le niveau
 * GEDv2 proposé (`lire`, `modifier`, `gerer`, `refus`). Aucun droit n'est écrit, aucune base touchée.
 * Le développement des groupes AD en membres est explicitement laissé à l'exploitant : le rapport
 * nomme les groupes, il ne prétend pas connaître leurs membres.
 */

$racine = dirname(__DIR__);
require $racine . '/vendor/autoload.php';

use Ged\Securite\AclNtfs;

$chemin = '';
$json = false;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--json') {
        $json = true;
    } elseif (str_starts_with($argument, '--chemin=')) {
        $chemin = substr($argument, 9);
    }
}
if ($chemin === '' || !is_dir($chemin)) {
    fwrite(STDERR, "Usage : php tools/lire-droits-partage.php --chemin=\"C:\\partage\" [--json]\n");
    exit(1);
}

$dossiers = AclNtfs::lire($chemin);
if ($json) {
    echo json_encode(['racine' => $chemin, 'dossiers' => $dossiers], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), PHP_EOL;
    exit(0);
}

echo 'Racine : ' . $chemin . PHP_EOL;
echo count($dossiers) . ' dossier(s) lu(s)' . PHP_EOL;
foreach ($dossiers as $dossier) {
    echo PHP_EOL . $dossier['chemin'] . PHP_EOL;
    foreach ($dossier['entrees'] as $entree) {
        printf(
            "  %-48s %-28s %-8s%s\n",
            $entree['compte'],
            $entree['droits'],
            $entree['niveau'],
            $entree['herite'] ? ' (hérité)' : '',
        );
    }
}
