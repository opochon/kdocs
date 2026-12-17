<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use RuntimeException;

/**
 * DDL de la restauration d'une mise à jour (outil `tools/mise-a-jour.php`, jamais une requête HTTP).
 *
 * Un dump ne contient de `DROP TABLE` que pour les tables qu'il connaît : une migration interrompue peut
 * avoir créé une table absente du dump. Ces tables SUPPLÉMENTAIRES sont retirées avant de rejouer le
 * dump (le retour arrière rend la base à l'état de la sauvegarde) ; une table présente dans le dump
 * n'est jamais touchée ici. Ce n'est pas une migration versionnée : le nom ne suit pas `M<horodatage>`,
 * l'applicateur ne la voit donc pas.
 */
final class RestaurationTables
{
    /** Marque d'une table dans un dump `mariadb-dump` (lecture du dump : le DDL reste rangé ici). */
    public const MARQUE_TABLE = 'CREATE TABLE';

    /** Ligne de création d'une table dans un dump : capture le nom. */
    public const MOTIF_TABLE = '/^CREATE TABLE `([^`]+)`/';

    /**
     * @param array<string, true> $tablesDuDump tables créées par le dump (conservées)
     * @return list<string> tables supplémentaires retirées
     */
    public static function retirerSupplementaires(PDO $pdo, array $tablesDuDump): array
    {
        $courantes = $pdo->query('SHOW TABLES');
        if ($courantes === false) {
            throw new RuntimeException('restauration : liste des tables illisible');
        }
        $retirees = [];
        foreach ($courantes->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (!is_string($table) || isset($tablesDuDump[$table])) {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9_$]+$/', $table) !== 1) {
                throw new RuntimeException('restauration : table supplémentaire au nom inattendu — ' . $table);
            }
            $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
            $retirees[] = $table;
        }

        return $retirees;
    }
}
