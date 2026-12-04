<?php

declare(strict_types=1);

namespace Ged\Workflows;

use Ged\Migrations\M261203000600WorkflowsEtatInitial;
use PDO;

/**
 * Définition du schéma du secteur Workflows : les définitions (règles et circuits dans la même table, un
 * seul moteur), les instances et le journal en ajout seul.
 *
 * Le SQL vit dans la migration `M261203000600WorkflowsEtatInitial` (yiisoft/db-migration). Cette classe
 * garde les constantes et des délégations pour les anciens appelants ; plus aucun DDL ici.
 */
final class Schema
{
    public const TABLES = ['workflow_definitions', 'workflow_instances', 'workflow_journal'];

    public const VERSION = 2;

    public static function installer(PDO $pdo): void
    {
        M261203000600WorkflowsEtatInitial::installer($pdo);
    }

    /**
     * Les tables du secteur existent-elles ? Lecture DIRECTE de `information_schema`, sans charger le
     * schéma complet par yiisoft/db : `getTableSchema(..., true)` relisait colonnes et index des trois
     * tables à CHAQUE appel (~360 ms mesurés sur 130 documents ; ~2,6 s par page sur `/workflows`,
     * 04.12.2026, au-delà du seuil de temps). Une simple existence coûte moins d'une milliseconde et ne
     * dépend d'aucun cache de schéma (les tests créent des tables sans migration).
     *
     * Une erreur de base remonte telle quelle : seule l'ABSENCE est rendue `false`.
     *
     * @param list<string>|null $tables
     */
    public static function tablesPresentes(PDO $pdo, ?array $tables = null): bool
    {
        $tables ??= self::TABLES;
        $requete = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables'
            . ' WHERE table_schema = DATABASE() AND table_name = ?');
        foreach ($tables as $table) {
            $requete->execute([$table]);
            if ((int) $requete->fetchColumn() === 0) {
                return false;
            }
        }

        return true;
    }

    public static function assurerTables(PDO $pdo): void
    {
        M261203000600WorkflowsEtatInitial::tablesBase($pdo);
    }

    public static function assurerOrdre(PDO $pdo): void
    {
        M261203000600WorkflowsEtatInitial::ordre($pdo);
    }
}
