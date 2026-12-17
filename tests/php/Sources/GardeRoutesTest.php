<?php

declare(strict_types=1);

namespace Ged\Tests\Sources;

use Ged\Base;
use Ged\Config;
use Ged\DepotFileserver\Module as ModuleDepot;
use Ged\Ingestion\Module as ModuleIngestion;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use Ged\Sources\Module as ModuleSources;
use Ged\Sources\Schema as SchemaSources;
use Ged\Sources\Sources;
use Ged\Ui\Module as ModuleUi;
use Ged\Ui\Vue;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * RÉSERVE 3 : la garde de montage est consultée au point d'entrée des ROUTES HTTP qui lancent une
 * indexation ou une ingestion, pas seulement dans tache.php et poser-pose.php.
 *
 * Ici une source déclarée en lecture seule pointe sur un dossier local monté en écriture (rw dans
 * /proc/mounts) : les trois routes doivent refuser avec une cause nommée, jamais exécuter.
 */
final class GardeRoutesTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $bac;
    private string $source;
    private string $prefixe;
    private int $sourceId = 0;
    /** @var array<string, string|false> */
    private array $envAvant = [];

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-garde-routes-' . bin2hex(random_bytes(5));
        $this->source = $this->bac . '/partage';
        mkdir($this->source, 0775, true);
        mkdir($this->bac . '/fonds/.ged', 0775, true);
        $this->prefixe = 'GardeRoutesTest-' . bin2hex(random_bytes(5));
        foreach ([
            'STORAGE_ROOT' => $this->bac . '/fonds',
            'INSTANTANES_ROOT' => $this->bac . '/instantanes',
            'INDEX_SOURCES_ROOT' => $this->bac . '/index-sources',
            'DEPOT_SEPARE' => $this->bac . '/depot-separe',
            'SECURITE_DOSSIER' => $this->bac . '/securite',
            'INGESTION_TRAVAIL' => $this->bac . '/travail',
            'EXIGER_VOLUME_SEPARE' => '0',
        ] as $cle => $valeur) {
            $this->envAvant[$cle] = getenv($cle);
            putenv($cle . '=' . $valeur);
        }
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'));
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        SchemaSources::installer($this->pdo);
        SchemaSecurite::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        (new Sources($this->config, $this->pdo))->assurerDefaut();
        $this->sourceId = (new Sources($this->config, $this->pdo))->enregistrer([
            'nom' => $this->prefixe . ' source montée',
            'chemin' => $this->source,
            'lecture_seule' => true,
            'ordre' => 100,
        ]);
    }

    protected function tearDown(): void
    {
        try {
            $this->pdo->prepare('DELETE FROM documents WHERE source_id = ?')->execute([$this->sourceId]);
            $this->pdo->prepare('DELETE FROM sources_dossiers WHERE id = ?')->execute([$this->sourceId]);
        } catch (\Throwable) {
            // Nettoyage best-effort.
        }
        foreach ($this->envAvant as $cle => $avant) {
            $avant === false ? putenv($cle) : putenv($cle . '=' . $avant);
        }
        self::supprimer($this->bac);
    }

    public function testLaRouteDeReconstructionRefuseUneSourceRoMonteeEnEcriture(): void
    {
        $reponse = $this->poster(ModuleUi::class, '/application/reconstruction-index', []);
        self::assertSame(503, $reponse->getStatusCode(), (string) $reponse->getBody());
        $corps = (string) $reponse->getBody();
        self::assertStringContainsString('garde de montage', $corps);
        self::assertStringContainsString('montée en écriture (rw)', $corps);
    }

    public function testLaRouteDeScanDuDepotRefuseUneSourceRoMonteeEnEcriture(): void
    {
        $reponse = $this->poster(ModuleDepot::class, '/depot-fileserver/scanner', ['confirmation' => '1']);
        self::assertSame(503, $reponse->getStatusCode(), (string) $reponse->getBody());
        $corps = (string) $reponse->getBody();
        self::assertStringContainsString('garde de montage', $corps);
        self::assertStringContainsString('montée en écriture (rw)', $corps);
    }

    public function testLaRouteDeTraitementCourrierRefuseUneSourceRoMonteeEnEcriture(): void
    {
        $reponse = $this->poster(ModuleIngestion::class, '/courrier/comptes/1/traiter', []);
        self::assertSame(503, $reponse->getStatusCode(), (string) $reponse->getBody());
        $corps = (string) $reponse->getBody();
        self::assertStringContainsString('garde de montage', $corps);
        self::assertStringContainsString('montée en écriture (rw)', $corps);
    }

    public function testLaRouteDeDeclarationDeSourceRefuseToujoursLeCheminRoNonExplicite(): void
    {
        // Contrôle de cohérence : la route de l'écran Stockage existe dans le même module.
        self::assertTrue(method_exists(ModuleSources::class, 'enregistrer'));
        $reponse = $this->poster(ModuleSources::class, '/application/sources', [
            'nom' => $this->prefixe . ' distante',
            'chemin' => '//nas-ro3.invalid/partage',
        ]);
        self::assertSame(303, $reponse->getStatusCode(), (string) $reponse->getBody());
        $stmt = $this->pdo->prepare('SELECT id, lecture_seule FROM sources_dossiers WHERE nom = ?');
        $stmt->execute([$this->prefixe . ' distante']);
        $ligne = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($ligne);
        self::assertSame(1, (int) $ligne['lecture_seule'], 'source distante déclarée ro par défaut');
        $this->pdo->prepare('DELETE FROM sources_dossiers WHERE id = ?')->execute([(int) $ligne['id']]);
    }

    /**
     * @param class-string $module
     * @param array<string, mixed> $corps
     */
    private function poster(string $module, string $chemin, array $corps): ResponseInterface
    {
        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        $app->add(static function ($requete, RequestHandlerInterface $handler) {
            return $handler->handle($requete->withAttribute('ged.session', [
                'utilisateur' => 'admin@gedv2.test', 'compte' => null, 'permissions' => ['*'],
            ]));
        });
        $vue = new Vue($this->config->racine() . '/templates');
        $module::enregistrer($app, $this->config, $vue);

        return $app->handle((new ServerRequestFactory())
            ->createServerRequest('POST', $chemin)
            ->withParsedBody($corps));
    }

    private static function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $element) {
            /** @var \SplFileInfo $element */
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($dossier);
    }
}
