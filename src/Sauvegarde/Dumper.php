<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use Ged\Config;

/**
 * Frontière avec le dump de la base : `mariadb-dump --single-transaction` en production, double
 * déterministe dans les oracles. Aucun appelant ne construit une commande shell.
 */
interface Dumper
{
    /** Écrit un dump SQL complet de la base de `$config` dans `$fichier`. */
    public function produire(Config $config, string $fichier): void;
}
