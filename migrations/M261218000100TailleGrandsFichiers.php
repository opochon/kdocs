<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * GRANDS FICHIERS : `taille` était un INT UNSIGNED (4 294 967 295 octets au plus). Un fichier de 4,9 Go
 * d'un partage indexé (cas réel Waelti, archive .7z) faisait échouer l'insertion (SQLSTATE 22003, erreur
 * 1264) et arrêtait l'indexation entière à ce fichier, à chaque passage. La colonne passe en BIGINT UNSIGNED
 * dans `documents` et `document_versions`. Idempotente : une base déjà en BIGINT est adoptée sans DDL.
 */
final class M261218000100TailleGrandsFichiers extends MigrationGed
{
    private const TABLES = ['documents', 'document_versions'];

    /** @return list<string> */
    public function tables(): array
    {
        return self::TABLES;
    }

    /** @return list<string> */
    protected function manques(ConnectionInterface $db): array
    {
        $manques = [];
        foreach (self::TABLES as $table) {
            $type = (string) $db->createCommand(
                'SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
                [':t' => $table, ':c' => 'taille'],
            )->queryScalar();
            if ($type !== '' && strtolower($type) !== 'bigint') {
                $manques[] = "$table.taille";
            }
        }

        return $manques;
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    /** DDL de la migration : la SEULE définition du changement de type. */
    public static function installer(PDO $pdo): void
    {
        foreach (self::TABLES as $table) {
            if (!self::colonneExiste($pdo, $table, 'taille')) {
                continue;
            }
            $requete = $pdo->prepare('SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $requete->execute([$table, 'taille']);
            if (strtolower((string) $requete->fetchColumn()) === 'bigint') {
                continue;
            }
            $pdo->exec("ALTER TABLE `$table` MODIFY COLUMN taille BIGINT UNSIGNED NOT NULL");
        }
    }
}
