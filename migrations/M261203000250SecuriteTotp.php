<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * Table de double authentification `securite_totp`, auparavant créée à la demande par
 * `Ged\Securite\Totp::assurer()` — donc par une requête HTTP d'activation, ce que le socle interdit.
 *
 * Elle devient une migration à part entière : l'installateur la pose sur une base neuve et
 * `tools/mettre-a-niveau.php` sur une base existante. Shape identique à l'ancien CREATE, recopié.
 */
final class M261203000250SecuriteTotp extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return ['securite_totp'];
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    public static function installer(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS securite_totp (
              compte_id INT UNSIGNED PRIMARY KEY,
              secret VARCHAR(64) NOT NULL,
              codes_secours TEXT NOT NULL,
              actif TINYINT(1) NOT NULL DEFAULT 0,
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              active_le DATETIME NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }
}
