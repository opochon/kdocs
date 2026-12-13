<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\MigrationBuilder;

final class M261213000200CheminCorbeille extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return ['documents'];
    }

    /** @return list<string> */
    protected function manques(ConnectionInterface $db): array
    {
        $manque = $this->colonneManquante($db, 'documents', 'chemin_corbeille');

        return $manque === null ? [] : [$manque];
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    /** DDL de la migration : la SEULE définition de la colonne. */
    public static function installer(PDO $pdo): void
    {
        if (self::colonneExiste($pdo, 'documents', 'chemin_corbeille')) {
            return;
        }
        // NULL autorise plusieurs homonymes en corbeille, tout en gardant le chemin unique dans le fonds.
        $pdo->exec('ALTER TABLE documents
            ADD COLUMN chemin_corbeille VARCHAR(1024) NULL,
            ADD COLUMN hors_corbeille TINYINT AS (IF(supprime_le IS NULL, 1, NULL)) VIRTUAL,
            DROP INDEX uq_chemin,
            ADD UNIQUE KEY uq_chemin (chemin_relatif(700), hors_corbeille)');
    }
}
