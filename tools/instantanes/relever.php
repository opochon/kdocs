<?php

declare(strict_types=1);

/**
 * Relève les changements du disque (surveillance continue courte, à planifier chaque minute).
 *
 *   php tools/instantanes/relever.php [--env=<fichier>]
 *
 * `--env` désigne la configuration de l'instance (même effet que GED_ENV), lue AVANT `Config` : la
 * tâche planifiée Windows appelle php directement, sans shell pour poser la variable.
 */
$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

$environnement = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--env=(.*)$/', $arg, $m) === 1) {
        $environnement = $m[1];
    }
}

try {
    if ($environnement !== null) {
        Ged\Config::declarerInstance($environnement);
    }
    $config = new Ged\Config($racine);
    $executeur = new Ged\Instantanes\ExecuteurSysteme();
    $horloge = new Ged\Instantanes\HorlogeSysteme();
    $surveillance = new Ged\Instantanes\Surveillance($config, $executeur, $horloge,
        new Ged\Instantanes\AuditQui($config, $executeur));
    $bilan = $surveillance->relever();
    fwrite(STDOUT, ($bilan['initialise'] ? 'Surveillance initialisée' : count($bilan['evenements']) . ' changement(s)')
        . ' : ' . (int) $bilan['nombre'] . ' fichier(s)' . PHP_EOL);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'relevé impossible : ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
