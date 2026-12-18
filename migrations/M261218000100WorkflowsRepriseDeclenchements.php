<?php

declare(strict_types=1);

namespace Ged\Migrations;

use Ged\Workflows\RepriseDeclenchements;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Driver\Pdo\AbstractPdoConnection;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * REPRISE ADDITIVE des instances de workflow héritées (18.12.2026) : aucune table ni colonne
 * nouvelle, aucune suppression. Les instances ouvertes sur une pièce `a_controler` passent en
 * `attente_classement`, celles dont le type ne correspond pas au déclencheur passent en
 * `annulee_declenchement` avec une ligne lisible au journal ; les autres restent inchangées.
 *
 * Idempotente : `RepriseDeclenchements::appliquer()` ne retraite jamais un état déjà migré. La
 * migration est adoptée sans écriture sur une base qui n'a rien à reprendre.
 */
final class M261218000100WorkflowsRepriseDeclenchements extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return ['workflow_definitions', 'workflow_instances', 'documents'];
    }

    /** @return list<string> */
    protected function manques(ConnectionInterface $db): array
    {
        $pdo = $db instanceof AbstractPdoConnection ? $db->getActivePdo() : null;
        if ($pdo === null) {
            return ['workflow_instances:reprise'];
        }

        return RepriseDeclenchements::aReprendre($pdo) ? ['workflow_instances:reprise'] : [];
    }

    public function up(MigrationBuilder $b): void
    {
        RepriseDeclenchements::appliquer(self::pdo($b));
    }

    /** Applique la reprise sur un PDO nu (outils, tests) ; idempotente. */
    public static function reprendre(PDO $pdo): void
    {
        RepriseDeclenchements::appliquer($pdo);
    }
}
