<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * Disposition des widgets de l'accueil et de Mon espace, PAR UTILISATEUR et PAR ÉCRAN (lot v3-accueil).
 *
 * Une ligne par couple (utilisateur, écran) ; « Rétablir par défaut » RÉÉCRIT la ligne avec la
 * disposition par défaut, sans jamais supprimer la ligne (aucune donnée utilisateur n'est effacée).
 * Le contenu des widgets n'est pas stocké : il reste lu à la source (fonds, index, services), borné.
 */
final class M261204000100UiAccueilWidgets extends MigrationGed
{
    public const TABLE = 'ui_dispositions';

    /** @return list<string> */
    public function tables(): array
    {
        return [self::TABLE];
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    public static function installer(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS ui_dispositions (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              utilisateur VARCHAR(191) NOT NULL COMMENT 'identifiant du compte (adresse de courriel)',
              ecran VARCHAR(64) NOT NULL COMMENT 'tableau-de-bord | favoris',
              widgets JSON NOT NULL COMMENT 'liste ordonnée {id, taille, reduit}',
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_disposition (utilisateur, ecran)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }
}
