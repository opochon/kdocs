<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use Ged\Config;

/**
 * Frontière avec le rejeu du dump : le client officiel MariaDB en production, un double dans les
 * oracles de restauration.
 */
interface RestaurateurBase
{
    /** Rejoue le dump SQL sur la base de `$config`. Toute panne lève `ErreurSauvegarde`. */
    public function rejouer(string $fichierSql, Config $config): void;
}
