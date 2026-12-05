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
        self::installer(self::pdo($b));
    }

    /**
     * DDL de la migration : la SEULE définition de la table. Les tests et les outils l'appellent pour
     * préparer une base isolée ; aucun chemin HTTP ne l'appelle.
     */
    public static function installer(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS ingestion_imports (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              auteur VARCHAR(190) NOT NULL,
              origine VARCHAR(40) NOT NULL DEFAULT 'interface',
              contexte VARCHAR(255) NOT NULL DEFAULT '',
              recu_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              detail JSON NULL,
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }
}
