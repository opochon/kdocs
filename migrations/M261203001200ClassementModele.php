<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * Modèle d'apprentissage du texte (classifieur naïf) : une seule ligne JSON, reconstruite depuis les
 * `.meta.json` du fonds par `php tools/tache.php apprentissage`. La base n'est qu'un index : le
 * dossier reste la source de vérité.
 */
final class M261203001200ClassementModele extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return ['classement_modele'];
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    public static function installer(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS classement_modele (
              cle VARCHAR(64) NOT NULL PRIMARY KEY,
              valeur MEDIUMTEXT NOT NULL,
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }
}
