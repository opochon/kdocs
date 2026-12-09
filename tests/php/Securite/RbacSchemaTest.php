<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Config;
use Ged\Socle\BaseYii;
use Ged\Securite\RbacSchema;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Oracle du point 2 du lot socle-Yii3 : les trois tables rbac sont posées par les migrations OFFICIELLES
 * de yiisoft/rbac-db (via yiisoft/db-migration), de façon idempotente, et l'historique des migrations est
 * tenu. Aucune de ces tables n'est créée par un chemin HTTP.
 */
#[Group('lent')]
final class RbacSchemaTest extends TestCase
{
    private ConnectionInterface $db;

    protected function setUp(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $config->get('DB_NAME'), 'base de test uniquement');
        $this->db = BaseYii::connexion($config);
        $this->supprimerTablesRbac();
    }

    protected function tearDown(): void
    {
        BaseYii::oublier();
    }

    public function testLesMigrationsOfficiellesPosentLesTroisTablesEtSontIdempotentes(): void
    {
        RbacSchema::installer($this->db);

        foreach (RbacSchema::TABLES as $table) {
            self::assertTrue($this->tableExiste($table), "table rbac attendue : $table");
        }
        self::assertTrue($this->tableExiste('migration'), 'l’historique officiel des migrations est posé');

        $colonnes = $this->db->getSchema()->getTableSchema('yii_rbac_item', true);
        self::assertNotNull($colonnes);
        self::assertSame(['name', 'type', 'description', 'rule_name', 'created_at', 'updated_at'], array_keys($colonnes->getColumns()));
        $affectations = $this->db->getSchema()->getTableSchema('yii_rbac_assignment', true);
        self::assertNotNull($affectations);
        self::assertSame(['item_name', 'user_id', 'created_at'], array_keys($affectations->getColumns()));

        RbacSchema::installer($this->db);   // rejouer ne lève rien et n’empile pas l’historique
        $historique = $this->db->createCommand('SELECT name FROM {{%migration}} ORDER BY id')->queryColumn();
        self::assertSame(['M240118192500CreateItemsTables', 'M240118192500CreateAssignmentsTable'], array_values($historique));
    }

    public function testUneTablePoseeSansHistoriqueEstAdopteeSansEtreRecreee(): void
    {
        RbacSchema::installer($this->db);
        $this->db->createCommand('DELETE FROM {{%migration}}')->execute();

        RbacSchema::installer($this->db);

        self::assertTrue($this->tableExiste('yii_rbac_item'));
        self::assertCount(2, $this->db->createCommand('SELECT name FROM {{%migration}}')->queryColumn());
    }

    private function tableExiste(string $table): bool
    {
        return $this->db->getSchema()->getTableSchema($table, true) !== null;
    }

    private function supprimerTablesRbac(): void
    {
        foreach (['yii_rbac_item_child', 'yii_rbac_item', 'yii_rbac_assignment', 'migration'] as $table) {
            $this->db->createCommand('DROP TABLE IF EXISTS ' . $table)->execute();
        }
    }
}
