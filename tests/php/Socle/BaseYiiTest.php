<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Base;
use Ged\Config;
use Ged\Socle\ApplicateurMigrations;
use Ged\Socle\BaseYii;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

/**
 * Oracle du point 1 du lot socle-Yii3 : la connexion Yii se construit depuis la même configuration que
 * `Ged\Base::pdo` (DB_HOST/DB_PORT/DB_NAME/DB_USER/DB_PASS), et la garde `BasesAutorisees` est respectée.
 *
 * Depuis le rebase sur origin/v2 (03-12-2026) la connexion porte aussi le cache de schéma persistant venu de
 * la passe « perf » : il est construit sur la version des migrations, et ne doit JAMAIS se lire en rappelant
 * la fabrique de connexion (`Base::pdo()` rend le PDO de la connexion en cours de construction).
 */
#[Group('lent')]
final class BaseYiiTest extends TestCase
{
    private string $baseInitiale;

    protected function setUp(): void
    {
        $base = getenv('DB_NAME');
        $this->baseInitiale = $base === false || $base === '' ? 'gedv2_test' : $base;

        // Oracle autonome sur base neuve : la fabrique et son cache de schéma lisent la table
        // `migration`. Sur une base vide, on la pose par les migrations (le MÊME chemin que
        // l'installateur), puis on oublie la connexion pour que chaque test reparte d'une session
        // propre. Aucune assertion n'est retirée : on ne teste plus « la base d'un autre ».
        $config = new Config(dirname(__DIR__, 3));
        if ($config->get('DB_NAME') === 'gedv2_test') {
            Base::assurerBase($config);
            $connexion = BaseYii::connexion($config);
            if ($connexion->getSchema()->getTableSchema('migration') === null) {
                ApplicateurMigrations::mettreAJour($connexion);
            }
        }
        BaseYii::oublier();
    }

    protected function tearDown(): void
    {
        BaseYii::oublier();
        // Restaurer la valeur de la suite : un putenv('DB_NAME') nu laisserait les tests suivants
        // avec une base vide (constaté en suite complète le 02-12-2026).
        putenv('DB_NAME=' . $this->baseInitiale);
    }

    public function testLaConnexionYiiLitLaBaseDeTestEtLaVersionDuServeur(): void
    {
        $connexion = BaseYii::connexion(new Config(dirname(__DIR__, 3)));

        // Pas de `|| true` : l'oracle doit pouvoir échouer. La lecture de la version ouvre la session ;
        // `isActive()` doit donc être vrai APRÈS, et le rester pour les requêtes du test.
        self::assertNotSame('', $connexion->getServerInfo()->getVersion(), 'la version du serveur est lue');
        self::assertTrue($connexion->isActive(), 'connexion toujours ouverte après lecture de la version');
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

    /**
     * Point 1 du lot : `Base::pdo()` ne doit plus ouvrir sa propre connexion. Tant qu'il en ouvrait une
     * seconde, une transaction commencée sur l'une n'était pas vue par l'autre (double connexion).
     */
    public function testBasePdoRendLePdoDeLaConnexionYii(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        $connexion = BaseYii::connexion($config);
        self::assertInstanceOf(PdoConnectionInterface::class, $connexion);

        self::assertSame(
            $connexion->getActivePdo(),
            Base::pdo($config),
            'Base::pdo doit rendre LE PDO de la connexion Yii, pas en ouvrir un autre',
        );
        self::assertSame(Base::pdo($config), Base::pdo(new Config(dirname(__DIR__, 3))));
    }

    /** Les attributs du PDO restent ceux qu'attendait le code existant (aucun changement de comportement). */
    public function testLePdoPartageGardeLesAttributsHistoriques(): void
    {
        $pdo = Base::pdo(new Config(dirname(__DIR__, 3)));

        self::assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
        self::assertSame(PDO::FETCH_ASSOC, $pdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE));
        self::assertTrue((bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES), 'préparation émulée, exigée par yiisoft/db côté MySQL');
        self::assertFalse((bool) $pdo->getAttribute(PDO::ATTR_STRINGIFY_FETCHES), 'types natifs du serveur');

        $ligne = $pdo->query('SELECT 1 AS un')->fetch();
        self::assertSame(['un' => 1], $ligne, 'lecture associative et entière, comme avant');
    }

    /**
     * Un service qui reçoit encore un `PDO` (contrat historique) retrouve SA connexion Yii : c'est ce qui
     * permet de porter ses requêtes sans changer sa signature publique. Un PDO étranger est refusé.
     */
    public function testLaFabriqueRetrouveLaConnexionDUnePdoRendu(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        $connexion = BaseYii::connexion($config);
        $pdo = Base::pdo($config);

        self::assertSame($connexion, BaseYii::connexionPourPdo($pdo));
    }

    public function testUnPdoEtrangerEstRefuse(): void
    {
        $etranger = new PDO(
            sprintf('mysql:host=%s;port=%s;charset=utf8mb4', getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_PORT') ?: '3307'),
            getenv('DB_USER') ?: 'root',
            getenv('DB_PASS') ?: '',
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('étranger');
        BaseYii::connexionPourPdo($etranger);
    }

    /**
     * `oublier()` ne doit pas tuer la session d'un PDO que le code tient encore : depuis la connexion
     * unique, `Connection::close()` (KILL CONNECTION_ID côté MySQL) couperait le PDO que les oracles de
     * schéma reprennent après l'oubli. Oublier suffit, la connexion suivante est neuve.
     */
    public function testOublierNeTuePasLePdoQueLeCodeTientEncore(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        $pdo = Base::pdo($config);

        BaseYii::oublier();

        self::assertSame(1, (int) $pdo->query('SELECT 1')->fetchColumn(), 'le PDO déjà tenu reste utilisable');
        self::assertNotSame($pdo, Base::pdo($config), 'la demande suivante ouvre une connexion neuve');
    }

    /**
     * La même connexion physique des deux côtés : une écriture faite par le PDO partagé est vue par la
     * connexion Yii DANS une transaction, et le retour arrière de la connexion Yii l'annule.
     */
    public function testUneSeuleConnexionPhysiqueEtUneTransactionCoherente(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        $db = BaseYii::connexion($config);
        $pdo = Base::pdo($config);

        self::assertSame(
            (int) $db->createCommand('SELECT CONNECTION_ID()')->queryScalar(),
            (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),
            'une seule connexion par requête : même identifiant de session',
        );

        $pdo->exec('CREATE TEMPORARY TABLE oracle_connexion_unique (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB');
        try {
            $db->transaction(function () use ($pdo, $db): void {
                $pdo->exec('INSERT INTO oracle_connexion_unique (id) VALUES (1)');
                self::assertSame(
                    1,
                    (int) $db->createCommand('SELECT COUNT(*) FROM oracle_connexion_unique')->queryScalar(),
                    'la connexion Yii voit l’écriture faite par le PDO partagé dans la même transaction',
                );

                throw new \RuntimeException('retour arrière volontaire');
            });
            self::fail('la transaction aurait dû lever');
        } catch (\RuntimeException $e) {
            self::assertSame('retour arrière volontaire', $e->getMessage());
        }

        self::assertSame(
            0,
            (int) $pdo->query('SELECT COUNT(*) FROM oracle_connexion_unique')->fetchColumn(),
            'le retour arrière de la connexion Yii annule l’écriture du PDO partagé',
        );
        $pdo->exec('DROP TEMPORARY TABLE oracle_connexion_unique');
    }

    /**
     * Le cache de schéma persistant d'origin/v2 lit la version des migrations : ce doit être LE PDO de la
     * connexion, jamais un `Base::pdo()` appelé depuis l'ouverture (récursion de la fabrique sur elle-même,
     * mémoire épuisée sur chaque page hors `APP_ENV=test` — constaté au rebase du 03-12-2026).
     */
    public function testHorsTestLaConnexionNeSeRappellePasElleMemeEtUneSeuleConnexionReste(): void
    {
        putenv('APP_ENV=dev');
        BaseYii::oublier();
        try {
            $config = new Config(dirname(__DIR__, 3));
            $db = BaseYii::connexion($config);

            self::assertSame(1, (int) $db->createCommand('SELECT 1')->queryScalar(), 'la connexion hors test se construit');
            self::assertSame($db->getActivePdo(), Base::pdo($config), 'une seule connexion, même hors test');
            self::assertNotNull(
                $db->getSchema()->getTableSchema('migration'),
                'le schéma se lit hors test, cache de schéma compris',
            );
        } finally {
            putenv('APP_ENV=test');
            BaseYii::oublier();
        }
    }

    /**
     * Filet de la récursion : si un jour l'ouverture rappelle la fabrique (ce que faisait le cache de schéma
     * au rebase du 03-12-2026), l'erreur se NOMME au lieu d'épuiser la mémoire du processus.
     */
    public function testRappelerLaFabriquePendantLOuvertureSeNommeAuLieuDEpuiserLaMemoire(): void
    {
        $drapeau = new \ReflectionProperty(BaseYii::class, 'ouvertureEnCours');
        $drapeau->setValue(null, true);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessageMatches('/récursion/');
            BaseYii::oublier();
            BaseYii::connexion(new Config(dirname(__DIR__, 3)));
        } finally {
            $drapeau->setValue(null, false);
            BaseYii::oublier();
        }
    }
}
