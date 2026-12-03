<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * File d'expertise en nuage (niveau 2) : les documents restés « à contrôler » y entrent seulement
 * si le niveau 2 est activé. Chaque appel est journalisé (fournisseur, durée, coût estimé) et le
 * résultat reste une PROPOSITION, jamais une validation.
 */
final class M261203001100ClassementExpertise extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return ['classement_expertise'];
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    public static function installer(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS classement_expertise (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              document_id INT UNSIGNED NOT NULL,
              chemin_relatif VARCHAR(1024) NOT NULL,
              etat VARCHAR(16) NOT NULL DEFAULT 'attente' COMMENT 'attente | fait | erreur | refuse',
              fournisseur VARCHAR(32) NULL,
              duree_ms INT UNSIGNED NULL,
              cout_estime DECIMAL(10,4) NOT NULL DEFAULT 0,
              resultat JSON NULL,
              essais TINYINT UNSIGNED NOT NULL DEFAULT 0,
              derniere_erreur VARCHAR(1000) NULL,
              appele_le DATETIME NULL,
              reserve_jusqua DATETIME NULL,
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_expertise_document (document_id),
              KEY k_expertise_etat (etat, reserve_jusqua),
              KEY k_expertise_appel (appele_le)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }
}
