<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * Dossiers sources : plusieurs fonds montés servis par une même GED, avec des droits par groupes.
 *
 * - table `sources_dossiers` : nom affiché, chemin monté (NULL pour la source par défaut, qui suit
 *   `STORAGE_ROOT`), lecture seule, groupes AD/GED autorisés ;
 * - `documents.source_id` : chaque document appartient à UNE source (défaut 1 = « Documents »),
 *   l'unicité d'un chemin devient `(source_id, chemin_relatif, hors_corbeille)`.
 *
 * Idempotente et non destructive : un chemin existant garde sa valeur, la source « Documents » est
 * créée une seule fois et les documents déjà indexés prennent `source_id = 1`.
 */
final class M261215000200SourcesDossiers extends MigrationGed
{
    public const TABLE = 'sources_dossiers';

    /** @return list<string> */
    public function tables(): array
    {
        return [self::TABLE, 'documents'];
    }

    /** @return list<string> */
    protected function manques(ConnectionInterface $db): array
    {
        return array_values(array_filter([
            $this->colonneManquante($db, 'documents', 'source_id'),
            $this->indexManquant($db, 'documents', 'uq_source_chemin'),
            $this->indexManquant($db, 'documents', 'k_source'),
        ]));
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    /** DDL unique et idempotent (migration, installation neuve et schémas de test). */
    public static function installer(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS sources_dossiers (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              nom VARCHAR(128) NOT NULL,
              chemin VARCHAR(1024) NULL COMMENT 'racine montée ; NULL = STORAGE_ROOT (source par défaut)',
              lecture_seule TINYINT(1) NOT NULL DEFAULT 0,
              groupes JSON NULL COMMENT 'noms de groupes AD/GED autorisés ; NULL ou vide = tous',
              est_defaut TINYINT(1) NOT NULL DEFAULT 0,
              ordre SMALLINT NOT NULL DEFAULT 100,
              cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              maj_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_sources_dossiers_nom (nom),
              KEY k_sources_dossiers_defaut (est_defaut)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        if (!self::colonneExiste($pdo, 'documents', 'source_id')) {
            $pdo->exec("ALTER TABLE documents ADD COLUMN source_id INT UNSIGNED NOT NULL DEFAULT 1"
                . " COMMENT 'source documentaire (sources_dossiers.id)' AFTER id");
        }
        if (!self::indexExiste($pdo, 'documents', 'k_source')) {
            $pdo->exec('ALTER TABLE documents ADD KEY k_source (source_id, supprime_le, absent_depuis)');
        }
        if (!self::indexExiste($pdo, 'documents', 'uq_source_chemin')) {
            if (self::indexExiste($pdo, 'documents', 'uq_chemin')) {
                $pdo->exec('ALTER TABLE documents DROP INDEX uq_chemin');
            }
            // `hors_corbeille` est la colonne virtuelle posée par la migration du chemin de corbeille :
            // NULL en corbeille autorise les homonymes, tout en gardant un chemin unique par source.
            $pdo->exec('ALTER TABLE documents ADD UNIQUE KEY uq_source_chemin'
                . ' (source_id, chemin_relatif(700), hors_corbeille)');
        }

        // Source par défaut « Documents » : id 1, chemin NULL = STORAGE_ROOT. Idempotent : une base
        // qui l'a déjà ne change rien, et un nom déjà pris n'est jamais écrasé.
        $existe = (int) $pdo->query('SELECT COUNT(*) FROM sources_dossiers')->fetchColumn();
        $defaut = $pdo->query('SELECT id FROM sources_dossiers WHERE est_defaut = 1 ORDER BY id LIMIT 1')->fetchColumn();
        if ($defaut === false || $defaut === null) {
            $deja = $pdo->prepare('SELECT id FROM sources_dossiers WHERE id = 1 OR LOWER(nom) = LOWER(?) LIMIT 1');
            $deja->execute(['Documents']);
            $id = $deja->fetchColumn();
            if ($id === false || $id === null) {
                $pdo->prepare('INSERT INTO sources_dossiers (id, nom, chemin, lecture_seule, groupes, est_defaut, ordre)'
                    . ' VALUES (1, ?, NULL, 0, NULL, 1, 1)')->execute(['Documents']);
            } else {
                // Le nom « Documents » existe déjà (import) : il devient la source par défaut sans
                // changer son chemin ni ses groupes.
                $pdo->prepare('UPDATE sources_dossiers SET est_defaut = 1 WHERE id = ?')->execute([(int) $id]);
            }
        } elseif ($existe > 1) {
            // Une seule source par défaut : les autres restent des sources nommées, sans suppression.
            $pdo->exec('UPDATE sources_dossiers SET est_defaut = 0 WHERE id <> ' . (int) $defaut);
        }
        // Les documents hérités (ou importés) appartiennent à la source par défaut.
        $pdo->exec('UPDATE documents SET source_id = 1 WHERE source_id = 0');
    }
}
