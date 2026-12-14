<?php

declare(strict_types=1);

/**
 * Rotation du journal de sécurité à la logrotate(8) :
 *
 *   php tools/rotation-journal-audit.php [--taille=10M] [--archives=5] [--fichier=<chemin>] [--force] [--json]
 *
 * Taille OU changement de jour, toutes les archives gzip sont conservées. L'écriture concurrente reste protégée par le même
 * verrou que JournalAudit : aucune ligne n'est perdue ni coupée. Le journal est aussi mis en rotation
 * automatiquement après une écriture quand l'un des critères est atteint ; cet outil sert à la
 * vérification manuelle et aux tâches planifiées.
 */

$racine = dirname(__DIR__);
require $racine . '/vendor/autoload.php';

use Ged\Config;
use Ged\Securite\RotationJournal;

$fichier = null;
$taille = null;
$archives = null;
$force = false;
$json = false;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--fichier=')) {
        $fichier = substr($argument, 10);
    } elseif (preg_match('/^--taille=(.+)$/', $argument, $trouve) === 1) {
        $taille = $trouve[1];
    } elseif (preg_match('/^--archives=(\d+)$/', $argument, $trouve) === 1) {
        $archives = (int) $trouve[1];
    } elseif ($argument === '--force') {
        $force = true;
    } elseif ($argument === '--json') {
        $json = true;
    }
}

$config = new Config($racine);
$fichier ??= $config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson';

try {
    $rotation = new RotationJournal(
        $fichier,
        $taille !== null ? octetsLogrotate($taille) : RotationJournal::TAILLE_DEFAUT,
        $archives ?? RotationJournal::ARCHIVES_DEFAUT,
    );
    $bilan = $rotation->tourner(null, $force);
} catch (Throwable $e) {
    fwrite(STDERR, 'rotation du journal refusée : ' . $e->getMessage() . PHP_EOL);
    exit(2);
}

if ($json) {
    echo json_encode($bilan + ['fichier' => $fichier], JSON_UNESCAPED_SLASHES), PHP_EOL;
} elseif ($bilan['archive'] === null) {
    echo "Journal d'audit : aucune rotation nécessaire (" . $bilan['taille'] . " octets)." . PHP_EOL;
} else {
    printf(
        "Journal d'audit : rotation %s, %d octet(s) archivés et compressés, %d archive(s) conservée(s) : %s" . PHP_EOL,
        (string) $bilan['raison'],
        $bilan['taille'],
        $bilan['archives'],
        (string) $bilan['archive'],
    );
}

exit(0);

/** Taille logrotate (10, 10k, 10M, 1G), base 1024. */
function octetsLogrotate(string $valeur): int
{
    if (preg_match('/^(\d+)\s*([kKmMgG]?)$/', trim($valeur), $trouve) !== 1) {
        throw new InvalidArgumentException('taille invalide : ' . $valeur);
    }

    return (int) $trouve[1] * match (strtolower($trouve[2])) {
        'k' => 1024,
        'm' => 1024 * 1024,
        'g' => 1024 * 1024 * 1024,
        default => 1,
    };
}
