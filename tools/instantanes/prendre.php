<?php

declare(strict_types=1);

/** Prend un instantané par le même service que le bouton de l'écran (tâche planifiée). */
$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

try {
    $config = new Ged\Config($racine);
    $entree = (new Ged\Instantanes\DepotInstantanes($config))->creer('planificateur');
    fwrite(STDOUT, 'Instantané ' . (string) ($entree['type'] ?? '') . ' créé : ' . (string) ($entree['id'] ?? '')
        . ' (' . (int) ($entree['fichiers'] ?? 0) . ' fichier(s))' . PHP_EOL);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'instantané impossible : ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
