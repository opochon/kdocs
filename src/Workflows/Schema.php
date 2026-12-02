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

    public static function assurerTables(PDO $pdo): void
    {
        M261203000600WorkflowsEtatInitial::tablesBase($pdo);
    }

    public static function assurerOrdre(PDO $pdo): void
    {
        M261203000600WorkflowsEtatInitial::ordre($pdo);
    }
}
