<?php

declare(strict_types=1);

/**
 * Prend un instantané par le même service que le bouton de l'écran (tâche planifiée).
 *
 *   php tools/instantanes/prendre.php [--env=<fichier>]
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
    $entree = (new Ged\Instantanes\DepotInstantanes($config))->creer('planificateur');
    fwrite(STDOUT, 'Instantané ' . (string) ($entree['type'] ?? '') . ' créé : ' . (string) ($entree['id'] ?? '')
        . ' (' . (int) ($entree['fichiers'] ?? 0) . ' fichier(s))' . PHP_EOL);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'instantané impossible : ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
