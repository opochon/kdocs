<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * CHEMINS EXACTS : `documents.chemin_relatif` était comparé en utf8mb4_unicode_ci. Deux fichiers distincts
 * d'un partage, l'un nommé avec « é » composé (NFC), l'autre avec « e » + accent combinant (NFD), ou deux noms
 * ne différant que par la casse, devenaient « le même chemin » : doublon 1062 sur uq_source_chemin, et
 * l'indexation entière s'arrêtait à ce fichier (cas réel Waelti, « M. Lesbira Kévin.pdf » en double).
 * Un système de fichiers distingue ces noms ; l'index aussi désormais : collation utf8mb4_bin.
 * Idempotente : une base déjà en utf8mb4_bin est adoptée sans DDL.
 */
final class M261218000200CheminsExacts extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return ['documents'];
    }

    /** @return list<string> */
    protected function manques(ConnectionInterface $db): array
    {
        $collation = (string) $db->createCommand(
            'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            [':t' => 'documents', ':c' => 'chemin_relatif'],
        )->queryScalar();

        return $collation !== '' && $collation !== 'utf8mb4_bin' ? ['documents.chemin_relatif'] : [];
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    /** DDL de la migration : la SEULE définition du changement de collation. */
    public static function installer(PDO $pdo): void
    {
        if (!self::colonneExiste($pdo, 'documents', 'chemin_relatif')) {
            return;
        }
        $requete = $pdo->prepare('SELECT COLLATION_NAME, COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $requete->execute(['documents', 'chemin_relatif']);
        $ligne = $requete->fetch(PDO::FETCH_NUM) ?: ['', ''];
        if ((string) $ligne[0] === 'utf8mb4_bin') {
            return;
        }
        $pdo->exec("ALTER TABLE documents MODIFY COLUMN chemin_relatif VARCHAR(1024) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL COMMENT "
            . $pdo->quote((string) $ligne[1]));
    }
}
