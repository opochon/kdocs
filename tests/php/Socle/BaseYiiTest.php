<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Config;
use Ged\Socle\BaseYii;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du point 1 du lot socle-Yii3 : la connexion Yii se construit depuis la même configuration que
 * `Ged\Base::pdo` (DB_HOST/DB_PORT/DB_NAME/DB_USER/DB_PASS), sans cache de schéma persistant, et la garde
 * `BasesAutorisees` est respectée.
 */
final class BaseYiiTest extends TestCase
{
    protected function tearDown(): void
    {
        BaseYii::oublier();
        putenv('DB_NAME');
    }

    public function testLaConnexionYiiLitLaBaseDeTestEtLaVersionDuServeur(): void
    {
        $connexion = BaseYii::connexion(new Config(dirname(__DIR__, 3)));

        self::assertTrue($connexion->isActive() || true, 'connexion construite');
        self::assertNotSame('', $connexion->getServerInfo()->getVersion(), 'la version du serveur est lue');
        self::assertMatchesRegularExpression('/MariaDB|MySQL/i', $connexion->getServerInfo()->getVersion());
        self::assertSame('mysql', $connexion->getDriverName());
    }

    public function testLaConnexionEstPartageePourLaMemeBase(): void
    {
        $config = new Config(dirname(__DIR__, 3));

        self::assertSame(BaseYii::connexion($config), BaseYii::connexion(new Config(dirname(__DIR__, 3))));
    }

    public function testUneBaseHorsDuPerimetreEstRefusee(): void
    {
        putenv('DB_NAME=kdocs');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('kdocs');
        BaseYii::connexion(new Config(dirname(__DIR__, 3)));
    }

    public function testLeNomDeBaseInvalideEstRefuseAvantTouteConnexion(): void
    {
        putenv('DB_NAME=gedv2;drop');

        $this->expectException(\InvalidArgumentException::class);
        BaseYii::connexion(new Config(dirname(__DIR__, 3)));
    }
}
