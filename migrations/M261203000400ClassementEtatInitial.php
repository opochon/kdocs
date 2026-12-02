<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * État initial du secteur CLASSEMENT : le journal des choix humains, exactement comme
 * `Ged\Classement\Schema` (chaînes SQL recopiées).
 */
final class M261203000400ClassementEtatInitial extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return ['classement_choix'];
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    public static function installer(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS classement_choix (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              emetteur_cle VARCHAR(191) NOT NULL COMMENT 'nom d''émetteur normalisé (minuscules, sans accents)',
              champ VARCHAR(32) NOT NULL COMMENT 'type | etiquettes',
              valeur VARCHAR(512) NOT NULL,
              document_ref VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'pièce concernée : un même document ne pèse qu''une fois',
              source VARCHAR(16) NOT NULL DEFAULT 'humain' COMMENT 'humain seul enseigne ; auto n''est jamais écrit',
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_choix_document (document_ref, champ, source),
              KEY k_habitude (emetteur_cle, champ, source, cree_le)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }
}
