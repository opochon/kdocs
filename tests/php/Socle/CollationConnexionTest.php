<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Config;
use Ged\Socle\BaseYii;
use PHPUnit\Framework\TestCase;

/**
 * Garde de la collation de SESSION (installation neuve MariaDB 10.11).
 *
 * Le schéma est en `utf8mb4_unicode_ci` (bases créées par `BaseYii::assurerBase` et migrations).
 * MariaDB 10.11 donne `utf8mb4_general_ci` à une session ouverte avec le seul `charset=utf8mb4`.
 * La requête récursive de yiisoft/rbac compare alors une chaîne liée (COERCIBLE, general_ci) à une
 * colonne unicode_ci : « Illegal mix of collations » et l'installation s'arrête après 37 tables.
 *
 * Ce test échoue si la session reprend la collation par défaut du serveur au lieu de celle du schéma.
 */
final class CollationConnexionTest extends TestCase
{
    protected function tearDown(): void
    {
        BaseYii::oublier();
    }

    public function testLaSessionUtiliseLaCollationDuSchema(): void
    {
        $pdo = \Ged\Base::pdo(new Config(dirname(__DIR__, 3)));

        $collation = (string) $pdo->query('SELECT @@collation_connection')->fetchColumn();
        self::assertSame('utf8mb4_unicode_ci', $collation,
            'la session doit comparer les valeurs liées dans la collation du schéma, pas celle du serveur');

        $jeu = (string) $pdo->query('SELECT @@character_set_connection')->fetchColumn();
        self::assertSame('utf8mb4', $jeu);
    }
}
