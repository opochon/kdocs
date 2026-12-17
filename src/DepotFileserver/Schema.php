<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Migrations\M261217000100DepotEvenements;
use PDO;

/** Schéma du domaine DepotFileserver : délègue à la migration unique (aucun DDL propre). */
final class Schema
{
    public static function installer(PDO $pdo): void
    {
        M261217000100DepotEvenements::installer($pdo);
    }
}
