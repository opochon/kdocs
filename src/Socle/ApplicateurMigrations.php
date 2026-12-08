<?php

declare(strict_types=1);

namespace Ged\Socle;

use RuntimeException;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationInterface;
use Yiisoft\Db\Migration\Migrator;

/**
 * Applique les migrations Yii3 (yiisoft/db-migration) d'une base GEDv2 : les migrations officielles de
 * yiisoft/rbac-db puis les migrations du dépôt (`migrations/`), dans l'ordre de leur nom.
 *
 * - l'historique officiel est la table `migration` (aucun état parallèle) ;
 * - une migration « état initial » est ADOPTÉE sans DDL quand le schéma qu'elle décrit est déjà en place ;
 * - une base d'une version antérieure passe par `up()`, dont les instructions sont idempotentes : elle
 *   converge vers le schéma courant sans rien détruire ;
 * - `mettreAJour()` est idempotent : un second passage compte 0 migration appliquée.
 *
 * Seuls les outils en ligne de commande (installateur, mise à niveau, tests) appellent cette classe :
 * aucun chemin HTTP ne pose ni ne migre de schéma.
 */
final class ApplicateurMigrations
{
    /** Migrations OFFICIELLES de yiisoft/rbac-db : classe => tables qu'elle pose. */
    public const RBAC = [
        'M240118192500CreateItemsTables' => ['yii_rbac_item', 'yii_rbac_item_child'],
        'M240118192500CreateAssignmentsTable' => ['yii_rbac_assignment'],
    ];

    /**
     * Applique les migrations en attente d'une base.
     *
     * @return array{appliquees: int, adoptees: int, deja: int, noms: list<string>}
     */
    public static function mettreAJour(ConnectionInterface $db): array
    {
        return self::appliquer($db, self::classes());
    }

    /**
     * Applique une liste ordonnée de migrations ; les classes inconnues sont nommées, jamais ignorées.
     *
     * @param list<string> $classes
     * @return array{appliquees: int, adoptees: int, deja: int, noms: list<string>}
     */
    public static function appliquer(ConnectionInterface $db, array $classes): array
    {
        // Le serveur local a MyISAM pour moteur par défaut : la clé primaire composite (parent, child)
        // des tables rbac dépasserait la limite MyISAM de 1 000 octets. Réglage de SESSION.
        $db->createCommand('SET SESSION default_storage_engine = InnoDB')->execute();

        $migrator = new Migrator($db, new NullMigrationInformer());
        $historique = $migrator->getHistory();   // crée la table `migration` au besoin
        $compteurs = ['appliquees' => 0, 'adoptees' => 0, 'deja' => 0, 'noms' => []];

        foreach ($classes as $classe) {
            if (array_key_exists($classe, $historique)) {
                ++$compteurs['deja'];
                continue;
            }
            self::charger($classe);
            $migration = self::instancier($classe);
            if (self::adoptee($db, $classe, $migration)) {
                // Base existante déjà à ce schéma : la migration est marquée appliquée, aucun DDL rejoué.
                $migrator->updateHistory([$classe], []);
                ++$compteurs['adoptees'];
            } else {
                $migrator->up($migration);
                ++$compteurs['appliquees'];
            }
            $compteurs['noms'][] = $classe;
        }

        return $compteurs;
    }

    /**
     * Liste ordonnée : les migrations rbac officielles d'abord, puis `migrations/M*.php` par nom.
     *
     * @return list<string>
     */
    public static function classes(): array
    {
        $classes = array_keys(self::RBAC);
        foreach (self::fichiers() as $fichier) {
            $classes[] = self::classeDuFichier($fichier);
        }

        return $classes;
    }

    /** @return list<string> chemins des migrations du dépôt, triés par nom */
    public static function fichiers(): array
    {
        $fichiers = glob(dirname(__DIR__, 2) . '/migrations/M[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]*.php') ?: [];
        sort($fichiers, SORT_STRING);

        return $fichiers;
    }

    /** Nom de classe d'un fichier de migration : `Ged\Migrations\<nom du fichier sans .php>`. */
    public static function classeDuFichier(string $fichier): string
    {
        return 'Ged\\Migrations\\' . basename($fichier, '.php');
    }

    /** Charge la classe (fichier du dépôt ou migration officielle rbac), sinon nomme l'erreur. */
    public static function charger(string $classe): void
    {
        $courte = self::nomCourt($classe);
        if (!class_exists($classe)) {
            $fichier = dirname(__DIR__, 2) . '/migrations/' . $courte . '.php';
            if (is_file($fichier)) {
                require_once $fichier;
            }
        }
        if (!class_exists($classe)) {
            foreach (['items', 'assignments'] as $dossier) {
                $fichier = dirname(__DIR__, 2) . '/vendor/yiisoft/rbac-db/migrations/' . $dossier . '/' . $courte . '.php';
                if (is_file($fichier)) {
                    require_once $fichier;
                }
            }
        }
        if (!class_exists($classe)) {
            throw new RuntimeException("migration introuvable : $classe (composer install incomplet, ou classe mal nommée)");
        }
    }

    private static function instancier(string $classe): MigrationInterface
    {
        /** @var class-string $nom */
        $nom = $classe;
        $migration = new $nom();
        if (!$migration instanceof MigrationInterface) {
            throw new RuntimeException("migration invalide : $classe n'implémente pas MigrationInterface");
        }

        return $migration;
    }

    private static function adoptee(ConnectionInterface $db, string $classe, MigrationInterface $migration): bool
    {
        if ($migration instanceof \Ged\Migrations\MigrationGed) {
            return $migration->dejaAppliquee($db);
        }
        $tables = self::RBAC[$classe] ?? [];
        if ($tables === []) {
            return false;
        }
        foreach ($tables as $table) {
            // Une seule requête d'existence : `getTableSchema($table, true)` rechargeait tout le schéma
            // Yii (~900 ms par table mesurés), pour la même réponse.
            $existe = (int) $db->createCommand(
                'SELECT COUNT(*) FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_name = :table',
                [':table' => $table],
            )->queryScalar() > 0;
            if (!$existe) {
                return false;
            }
        }

        return true;
    }

    private static function nomCourt(string $classe): string
    {
        $position = strrpos($classe, '\\');

        return $position === false ? $classe : substr($classe, $position + 1);
    }
}
