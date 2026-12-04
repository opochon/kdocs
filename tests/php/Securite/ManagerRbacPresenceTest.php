<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Config;
use Ged\Securite\MigrationDroits;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yiisoft\Rbac\ManagerInterface;

/**
 * Oracle de la garde de présence des tables RBAC (passe 3 du lot v4-coherence).
 *
 * `MigrationDroits::managerRbac()` doit refuser une table RBAC absente en la NOMMANT, sans jamais
 * déguiser une panne de base en « table absente ». La vérification est une sonde de présence
 * (`information_schema`), pas un chargement de schéma : `getTableSchema()` coûtait ~0,7 s par table
 * à froid (~2,1 s par page), ce qui faisait échouer le seuil C de temps sur un compte RBAC.
 */
final class ManagerRbacPresenceTest extends TestCase
{
    private Config $config;
    private string $suffixe;
    private ?string $tableRenommee = null;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'base de test uniquement');
        \Ged\Base::assurerBase($this->config);
        $pdo = \Ged\Base::pdo($this->config);
        SchemaSocle::installer($pdo);
        Schema::installer($pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        BaseYii::oublier();
        $this->suffixe = bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        if ($this->tableRenommee !== null) {
            $pdo = \Ged\Base::pdo($this->config);
            try {
                $pdo->exec("RENAME TABLE `{$this->tableRenommee}` TO `yii_rbac_item`");
            } catch (\Throwable) {
                // La table d'origine a déjà été restaurée : rien à faire.
            }
            $this->tableRenommee = null;
        }
        BaseYii::oublier();
    }

    public function testLesTroisTablesPresentesRendentUnManager(): void
    {
        $manager = (new MigrationDroits($this->config))->managerRbac();

        self::assertInstanceOf(ManagerInterface::class, $manager);
    }

    public function testUneTableAbsenteEstRefuseeEnLaNommant(): void
    {
        $this->tableRenommee = 'yii_rbac_item_absente_' . $this->suffixe;
        \Ged\Base::pdo($this->config)->exec("RENAME TABLE `yii_rbac_item` TO `{$this->tableRenommee}`");
        BaseYii::oublier();

        try {
            (new MigrationDroits($this->config))->managerRbac();
            self::fail('une table RBAC absente doit être refusée');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('yii_rbac_item', $e->getMessage(),
                'le refus nomme la table manquante');
            self::assertStringContainsString('migration des droits', $e->getMessage(),
                'le refus nomme l’étape');
            self::assertStringContainsString('tools/mettre-a-niveau.php', $e->getMessage(),
                'le refus donne le geste de réparation');
        }
    }
}
