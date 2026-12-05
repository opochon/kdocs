<?php

declare(strict_types=1);

namespace Ged\Migrations;

use Ged\Ingestion\Imports;
use PDO;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * BILAN D'IMPORT (lot v5-traiter-import) : une table de traces, jamais effacée, qui porte le détail
 * JSON d'un dépôt (fichiers reçus, doublons, décisions). Le statut de chaque pièce n'est pas recopié :
 * le bilan le relit dans `documents` / `ingestion_travaux` à chaque affichage.
 */
final class M261205000100IngestionImports extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return [Imports::TABLE];
    }

    public function up(MigrationBuilder $b): void
    {
        Imports::installer(self::pdo($b));
    }

    public static function installer(PDO $pdo): void
    {
        Imports::installer($pdo);
    }
}
