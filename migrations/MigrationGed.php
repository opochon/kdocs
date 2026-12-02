<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use RuntimeException;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Driver\Pdo\AbstractPdoConnection;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\MigrationInterface;

/**
 * Base commune des migrations GEDv2 (yiisoft/db-migration).
 *
 * Une migration « état initial » est ADOPTÉE quand toutes ses tables existent ET que les colonnes et index
 * apparus depuis sont présents : une base déjà à ce schéma est marquée appliquée sans qu'aucun DDL ne soit
 * rejoué. Une base plus ancienne (une table ou une évolution manquante) passe par `up()`, dont les
 * instructions sont idempotentes : elle converge vers le schéma courant sans rien détruire.
 *
 * Le SQL est joué sur le PDO natif de la connexion Yii (mêmes réglages de session, même transaction) :
 * les chaînes sont recopiées des anciens `Schema::installer`, donc le schéma produit est identique.
 */
abstract class MigrationGed implements MigrationInterface
{
    /** @return list<string> tables dont la présence est nécessaire à l'adoption */
    abstract public function tables(): array;

    /** La migration est-elle déjà en vigueur (adoption sans DDL) ? */
    final public function dejaAppliquee(ConnectionInterface $db): bool
    {
        foreach ($this->tables() as $table) {
            if ($db->getSchema()->getTableSchema($table, true) === null) {
                return false;
            }
        }

        return $this->manques($db) === [];
    }

    /**
     * Colonnes et index qu'une base d'une version antérieure peut ne pas avoir. Vide = les tables suffisent.
     * Une migration qui trouve un manque n'est pas adoptée : `up()` (idempotent) fait converger la base.
     *
     * @return list<string>
     */
    protected function manques(ConnectionInterface $db): array
    {
        return [];
    }

    final protected function colonneManquante(ConnectionInterface $db, string $table, string $colonne): ?string
    {
        $schema = $db->getSchema()->getTableSchema($table, true);
        if ($schema !== null && array_key_exists($colonne, $schema->getColumns())) {
            return null;
        }

        return "$table.$colonne";
    }

    final protected function indexManquant(ConnectionInterface $db, string $table, string $index): ?string
    {
        $schema = $db->getSchema()->getTableSchema($table, true);
        if ($schema !== null && array_key_exists($index, $schema->getIndexes())) {
            return null;
        }

        return "$table.$index";
    }

    /** Le PDO natif de la connexion Yii (mêmes session et transaction que l'historique des migrations). */
    final protected static function pdo(MigrationBuilder $b): PDO
    {
        $db = $b->getDb();
        if (!$db instanceof AbstractPdoConnection) {
            throw new RuntimeException(sprintf(
                'migration %s : la connexion Yii ne fournit pas de PDO natif (%s)',
                static::class,
                $db::class,
            ));
        }

        return $db->getActivePdo();
    }

    protected static function tableExiste(PDO $pdo, string $table): bool
    {
        $requete = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables'
            . ' WHERE table_schema = DATABASE() AND table_name = ?');
        $requete->execute([$table]);

        return (int) $requete->fetchColumn() > 0;
    }

    protected static function colonneExiste(PDO $pdo, string $table, string $colonne): bool
    {
        $requete = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns'
            . ' WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $requete->execute([$table, $colonne]);

        return (int) $requete->fetchColumn() > 0;
    }

    protected static function indexExiste(PDO $pdo, string $table, string $index): bool
    {
        $requete = $pdo->prepare('SELECT COUNT(*) FROM information_schema.statistics'
            . ' WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?');
        $requete->execute([$table, $index]);

        return (int) $requete->fetchColumn() > 0;
    }
}
