<?php

declare(strict_types=1);

namespace Ged\Securite;

use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationInterface;
use Yiisoft\Db\Migration\Migrator;

/**
 * Schéma RBAC de Yii3 : les TROIS tables officielles (`yii_rbac_item`, `yii_rbac_item_child`,
 * `yii_rbac_assignment`) sont posées par les migrations du paquet yiisoft/rbac-db, jouées par
 * yiisoft/db-migration (table d'historique `migration`).
 *
 * Point d'entrée UNIQUE : `tools/installer.php` (et les tests). Aucun écran HTTP, aucun contrôleur,
 * aucun service de requête n'appelle cette classe : un chemin web ne crée jamais de table.
 *
 * Idempotent : une migration déjà appliquée ou adoptée n'est pas rejouée. Une table créée par une
 * version antérieure sans ligne d'historique est ADOPTÉE (l'historique est complété), jamais recréée.
 */
final class RbacSchema
{
    public const TABLES = ['yii_rbac_assignment', 'yii_rbac_item', 'yii_rbac_item_child'];

    /** @var array<string, list<string>> migration officielle => tables qu'elle pose */
    private const MIGRATIONS = [
        'M240118192500CreateItemsTables' => ['yii_rbac_item', 'yii_rbac_item_child'],
        'M240118192500CreateAssignmentsTable' => ['yii_rbac_assignment'],
    ];

    public static function installer(ConnectionInterface $db): void
    {
        foreach (array_keys(self::MIGRATIONS) as $migration) {
            self::charger($migration);
        }

        // Le serveur local a MyISAM pour moteur par défaut ; la clé primaire composite (parent, child)
        // dépasse alors la limite MyISAM de 1000 octets. Les tables rbac vivent en InnoDB, comme tout
        // le schéma GED : le réglage est de SESSION, il ne touche à aucune donnée.
        $db->createCommand('SET SESSION default_storage_engine = InnoDB')->execute();

        $migrator = new Migrator($db, new NullMigrationInformer());
        $migrator->getHistory();   // crée la table d'historique officielle au besoin
        foreach (self::MIGRATIONS as $classe => $tables) {
            $deja = (int) $db->createCommand('SELECT COUNT(*) FROM ' . $migrator->getHistoryTable() . ' WHERE name = :nom', [':nom' => $classe])->queryScalar();
            if ($deja > 0) {
                continue;
            }
            $migration = self::instancier($classe);
            if (self::tablesPresentes($db, $tables)) {
                // Table déjà là (installation antérieure, ou adoption d'un schéma posé à la main) :
                // on ne rejoue pas un CREATE TABLE, on inscrit la migration comme appliquée.
                $migrator->updateHistory([$classe], []);
                continue;
            }
            $migrator->up($migration);
        }
    }

    private static function charger(string $classe): void
    {
        $fichier = dirname(__DIR__, 2) . '/vendor/yiisoft/rbac-db/migrations/'
            . (str_contains($classe, 'Assignments') ? 'assignments' : 'items') . '/' . $classe . '.php';
        if (!is_file($fichier)) {
            throw new \RuntimeException("migration rbac introuvable : $fichier (composer install incomplet)");
        }
        require_once $fichier;
        if (!class_exists($classe, false)) {
            throw new \RuntimeException("classe de migration rbac introuvable : $classe");
        }
    }

    private static function instancier(string $classe): MigrationInterface
    {
        $migration = (new \ReflectionClass($classe))->newInstance();
        if (!$migration instanceof MigrationInterface) {
            throw new \RuntimeException("migration rbac invalide : $classe");
        }

        return $migration;
    }

    /** @param list<string> $tables */
    private static function tablesPresentes(ConnectionInterface $db, array $tables): bool
    {
        foreach ($tables as $table) {
            if ($db->getSchema()->getTableSchema($table, true) === null) {
                return false;
            }
        }

        return true;
    }
}
