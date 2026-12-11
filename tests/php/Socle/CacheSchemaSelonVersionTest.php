<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Config;
use Ged\Socle\BaseYii;
use Ged\Socle\CacheSchemaFichier;
use Ged\Socle\CacheSchemaSelonVersion;
use PDO;
use PHPUnit\Framework\TestCase;
use Yiisoft\Cache\ArrayCache;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Le cache de schéma persistant d'origin/v2 doit survivre au passage à la connexion unique : il se choisit à
 * la PREMIÈRE lecture de schéma, avec le PDO de la connexion, et dégrade en mémoire plutôt que d'échouer.
 *
 * Sans cette précaution, un `Base::pdo()` dans la fabrique rappelait la fabrique pendant l'ouverture :
 * récursion, mémoire épuisée sur chaque page hors `APP_ENV=test` (rebase du 03-12-2026).
 */
final class CacheSchemaSelonVersionTest extends TestCase
{
    /** @var list<string> */
    private array $fichiersTemporaires = [];

    private string $appEnvInitiale;

    protected function setUp(): void
    {
        $env = getenv('APP_ENV');
        $this->appEnvInitiale = $env === false || $env === '' ? 'test' : $env;
        putenv('APP_ENV=test');
    }

    protected function tearDown(): void
    {
        putenv('APP_ENV=' . $this->appEnvInitiale);
        BaseYii::oublier();
        foreach ($this->fichiersTemporaires as $fichier) {
            @unlink($fichier);
        }
    }

    private function config(): Config
    {
        return new Config(dirname(__DIR__, 3));
    }

    /**
     * Les tests créent et détruisent des tables SANS migration : la version ne bougerait pas et un cache sur
     * fichiers garderait un schéma faux. En test, mémoire du processus — comme depuis origin/v2.
     */
    public function testEnTestLeSchemaResteEnMemoire(): void
    {
        putenv('APP_ENV=test');
        $pdo = BaseYii::pdo($this->config());

        self::assertInstanceOf(ArrayCache::class, CacheSchemaSelonVersion::choisir($this->config(), 'gedv2_test', $pdo));
    }

    /** Sans PDO (connexion pas encore ouverte, ou base injoignable) : mémoire, jamais un cache sur fichiers faux. */
    public function testSansPdoLeSchemaResteEnMemoire(): void
    {
        putenv('APP_ENV=dev');

        self::assertInstanceOf(ArrayCache::class, CacheSchemaSelonVersion::choisir($this->config(), 'gedv2_test', null));
    }

    /** Hors test, la version des migrations est lisible : le schéma va sur fichiers, donc survit à la requête. */
    public function testHorsTestLeSchemaVaSurFichiers(): void
    {
        putenv('APP_ENV=dev');
        $pdo = BaseYii::pdo($this->config());
        $cache = CacheSchemaSelonVersion::choisir($this->config(), 'gedv2_test', $pdo);

        self::assertInstanceOf(
            CacheSchemaFichier::class,
            $cache,
            'hors test, le cache de schéma est persistant (perf mesurée sur origin/v2 : 1,8 s de moins par page)',
        );
    }

    /** La forme choisie ne change pas les valeurs : écriture, relecture et suppression passent par le cache retenu. */
    public function testLeCacheDiffereRendLesMemeValeurs(): void
    {
        putenv('APP_ENV=dev');
        $config = $this->config();
        $db = BaseYii::connexion($config);
        $cache = new CacheSchemaSelonVersion(static fn(): ConnectionInterface => $db, $config, 'gedv2_test');

        self::assertTrue($cache->set('oracle-schema', ['colonnes' => 3]), 'le cache accepte une écriture');
        self::assertSame(['colonnes' => 3], $cache->get('oracle-schema'), 'et la relit');
        self::assertTrue($cache->has('oracle-schema'));
        self::assertSame(['colonnes' => 3], $cache->getMultiple(['oracle-schema'])['oracle-schema'] ?? null);
        self::assertTrue($cache->delete('oracle-schema'));
        self::assertFalse($cache->has('oracle-schema'));

        $this->fichiersTemporaires = glob($config->racine() . '/var/cache/schema-yii/*/*.cache') ?: [];
    }

    /** La connexion n'est demandée qu'à la première utilisation : construire le cache n'ouvre rien. */
    public function testLaConnexionNestDemandeeQuaLaPremiereUtilisation(): void
    {
        putenv('APP_ENV=test');
        $appels = 0;
        $cache = new CacheSchemaSelonVersion(static function () use (&$appels): ?ConnectionInterface {
            ++$appels;

            return null;
        }, $this->config(), 'gedv2_test');

        self::assertSame(0, $appels, 'construire le cache ne demande pas la connexion');
        $cache->get('inconnu');
        self::assertSame(1, $appels, 'la première utilisation la demande une fois');
        $cache->get('inconnu');
        self::assertSame(1, $appels, 'la forme choisie est mémorisée');
    }

    /** Un PDO hors fabrique ne doit pas permettre de fabriquer un cache persistant par surprise. */
    public function testUnPdoEtrangerNaPasDeVersionLisible(): void
    {
        // Les réglages viennent du PROJET (.env) et non d'un port supposé : la machine de test peut
        // servir MariaDB ailleurs que 3307 (constat M4 : 3306, la connexion refusait).
        $projet = new Config(dirname(__DIR__, 3));
        $motDePasse = getenv('DB_PASS');
        $etranger = new PDO(
            sprintf('mysql:host=%s;port=%s;charset=utf8mb4',
                getenv('DB_HOST') ?: $projet->get('DB_HOST', '127.0.0.1'),
                getenv('DB_PORT') ?: $projet->get('DB_PORT', '3306')),
            getenv('DB_USER') ?: $projet->get('DB_USER', 'root'),
            $motDePasse !== false ? $motDePasse : $projet->get('DB_PASS', ''),
        );
        putenv('APP_ENV=dev');

        // La base n'est pas choisie : la lecture de `migration` échoue et retombe en mémoire, sans lever.
        self::assertInstanceOf(ArrayCache::class, CacheSchemaSelonVersion::choisir($this->config(), 'gedv2_test', $etranger));
    }
}
