<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * Recherches personnelles de l'utilisateur : les requêtes récentes (rejouables) et les recherches
 * enregistrées (nom + requête + filtres, par utilisateur). Les recherches retirées de la liste ne
 * sont JAMAIS effacées : elles passent au statut `archivee`, avec l'auteur et la date d'archivage.
 *
 * Migration idempotente : `CREATE TABLE IF NOT EXISTS` uniquement. Le SQL des lectures et écritures
 * est paramétré dans `Ged\Recherche\RecherchesUtilisateur`.
 */
final class M261215000100RecherchesUtilisateur extends MigrationGed
{
    public const TABLE_RECENTES = 'recherches_recentes';
    public const TABLE_ENREGISTREES = 'recherches_enregistrees';

    /** @return list<string> */
    public function tables(): array
    {
        return [self::TABLE_RECENTES, self::TABLE_ENREGISTREES];
    }

    /** @return list<string> */
    protected function manques(ConnectionInterface $db): array
    {
        return array_values(array_filter([
            $this->colonneManquante($db, self::TABLE_RECENTES, 'filtres'),
            $this->colonneManquante($db, self::TABLE_ENREGISTREES, 'statut'),
            $this->colonneManquante($db, self::TABLE_ENREGISTREES, 'archive_le'),
            $this->colonneManquante($db, self::TABLE_ENREGISTREES, 'archive_par'),
        ]));
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    /** DDL unique et idempotent des deux tables (migration, installation et tests). */
    public static function installer(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS recherches_recentes (
              id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              utilisateur VARCHAR(190) NOT NULL COMMENT 'identifiant du compte propriétaire',
              q VARCHAR(500) NOT NULL COMMENT 'requête saisie, telle quelle',
              filtres JSON NULL COMMENT 'filtres actifs au moment de la requête',
              cree_le DATETIME NOT NULL,
              PRIMARY KEY (id),
              KEY k_recentes_utilisateur (utilisateur, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS recherches_enregistrees (
              id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              utilisateur VARCHAR(190) NOT NULL COMMENT 'identifiant du compte propriétaire',
              nom VARCHAR(150) NOT NULL,
              q VARCHAR(500) NOT NULL DEFAULT '',
              filtres JSON NULL,
              statut VARCHAR(16) NOT NULL DEFAULT 'active' COMMENT 'active ou archivee (jamais supprimée)',
              cree_le DATETIME NOT NULL,
              archive_le DATETIME NULL,
              archive_par VARCHAR(190) NULL,
              PRIMARY KEY (id),
              KEY k_enregistrees_utilisateur (utilisateur, statut)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }
}
