<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * File d'amélioration OCR différée : une ligne par page d'un document, reprise après un tour
 * interrompu. Aucune donnée n'est supprimée ; une page finie garde son texte et son moteur.
 */
final class M261203001000IngestionOcrAmelioration extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return ['ingestion_ocr_amelioration'];
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    public static function installer(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS ingestion_ocr_amelioration (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              document_id INT UNSIGNED NOT NULL,
              chemin_relatif VARCHAR(1024) NOT NULL,
              page INT UNSIGNED NOT NULL,
              etat VARCHAR(16) NOT NULL DEFAULT 'attente' COMMENT 'attente | fait | erreur',
              texte_page MEDIUMTEXT NULL,
              moteur VARCHAR(32) NULL,
              essais TINYINT UNSIGNED NOT NULL DEFAULT 0,
              derniere_erreur VARCHAR(1000) NULL,
              reserve_jusqua DATETIME NULL,
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_ocr_document_page (document_id, page),
              KEY k_ocr_etat (etat, reserve_jusqua)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }
}
