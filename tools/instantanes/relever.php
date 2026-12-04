<?php

declare(strict_types=1);

/** Relève les changements du disque (surveillance continue courte, à planifier chaque minute). */
$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

try {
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
