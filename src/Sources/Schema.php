<?php

declare(strict_types=1);

namespace Ged\Sources;

use Ged\Migrations\M261215000200SourcesDossiers;
use PDO;

/** Schéma du domaine Sources : délègue à la migration unique (aucun DDL propre). */
final class Schema
{
    public static function installer(PDO $pdo): void
    {
        M261215000200SourcesDossiers::installer($pdo);
    }
}
