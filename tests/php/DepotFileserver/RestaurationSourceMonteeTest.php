<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\Base;
use Ged\Config;
use Ged\DepotFileserver\Module;
use Ged\DepotFileserver\Restauration;
use Ged\DepotFileserver\Veille;
use Ged\Sources\Schema as SchemaSources;
use Ged\Sources\Sources;
use Ged\Ui\Maquette\FournisseurInstantanes;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;
use PDO;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Un changement fait hors GED sur une source montée (partage existant) doit être inventorié et
 * restaurable depuis l'écran Instantanés, avec la source choisie ; la restauration vise la racine
 * de cette source et non le fonds par défaut.
 */
final class RestaurationSourceMonteeTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $tmp;
    private int $sourceId;
    private string|false $depotAvant;
    private string|false $volumeAvant;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'));
        $this->pdo = Base::pdo($this->config);
        \Ged\Socle\Schema::installer($this->pdo);
        SchemaSources::installer($this->pdo);
        $this->depotAvant = getenv('DEPOT_SEPARE');
        $this->volumeAvant = getenv('EXIGER_VOLUME_SEPARE');
        $this->tmp = sys_get_temp_dir() . '/gedv2-source-restau-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/partage', 0775, true);
        putenv('DEPOT_SEPARE=' . $this->tmp . '/depot');
        putenv('EXIGER_VOLUME_SEPARE=0');
        $this->sourceId = 980000 + random_int(1, 8000);
        $this->pdo->prepare('INSERT INTO sources_dossiers (id, nom, chemin, lecture_seule, groupes, est_defaut, ordre)'
            . ' VALUES (?, ?, ?, 1, NULL, 0, 100)')
            ->execute([$this->sourceId, 'source-restau-' . $this->sourceId, $this->tmp . '/partage']);
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM sources_dossiers WHERE id = ?')->execute([$this->sourceId]);
        $this->depotAvant === false ? putenv('DEPOT_SEPARE') : putenv('DEPOT_SEPARE=' . $this->depotAvant);
        $this->volumeAvant === false ? putenv('EXIGER_VOLUME_SEPARE') : putenv('EXIGER_VOLUME_SEPARE=' . $this->volumeAvant);
        $this->supprimer($this->tmp);
    }

    private function veille(): Veille
    {
        $source = (new Sources($this->config))->parId($this->sourceId);
        self::assertNotNull($source);

        return Veille::depuisConfig($this->config, $this->sourceId, $this->tmp . '/etat', false, $source);
    }

    public function testUnFichierSupprimeSurLaSourceMonteeEstInventorieEtRestaureParLEcran(): void
    {
        $fichier = $this->tmp . '/partage/facture.txt';
        file_put_contents($fichier, 'contenu original');
        $empreinte = hash('sha256', 'contenu original');
        $this->veille()->passer();
        unlink($fichier);
        $stats = $this->veille()->passer();
        self::assertGreaterThanOrEqual(1, $stats['supprimes']);

        // L'écran Instantanés, source montée choisie, inventorie le fichier disparu.
        $requete = (new ServerRequestFactory())
            ->createServerRequest('GET', '/instantanes')
            ->withQueryParams(['onglet' => 'restaurer', 'source' => (string) $this->sourceId, 'chemin' => 'facture.txt']);
        $valeurs = (new FournisseurInstantanes($this->config->racine()))->valeurs($requete);
        self::assertSame($this->sourceId, $valeurs['_meta']['depot_separe_source']);
        $entrees = $valeurs['_meta']['depot_separe']['entrees'];
        self::assertNotEmpty($entrees);
        self::assertSame('facture.txt', $entrees[0]['chemin']);
        self::assertSame($empreinte, $entrees[0]['empreinte']);
        self::assertTrue($entrees[0]['restaurable']);

        // Le POST de restauration transmet la source et remet le fichier dans la source montée.
        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        $app->add(static function ($requete, $handler) {
            return $handler->handle($requete->withAttribute('ged.session', [
                'utilisateur' => 'admin@gedv2.test', 'compte' => null, 'permissions' => ['*'],
            ]));
        });
        Module::enregistrer($app, $this->config, new Vue($this->config->racine() . '/templates'));
        $reponse = $app->handle((new ServerRequestFactory())
            ->createServerRequest('POST', '/depot-fileserver/restaurer')
            ->withParsedBody([
                'confirmation' => '1',
                'source' => (string) $this->sourceId,
                'empreinte' => $empreinte,
                'chemin' => 'facture.txt',
                'dossier' => '',
            ]));
        self::assertSame(303, $reponse->getStatusCode());
        self::assertStringContainsString('source=' . $this->sourceId, $reponse->getHeaderLine('Location'));
        self::assertFileExists($fichier);
        self::assertSame($empreinte, hash_file('sha256', $fichier));
    }

    private function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $fichier) {
            $chemin = (string) $fichier->getPathname();
            $fichier->isDir() ? @rmdir($chemin) : @unlink($chemin);
        }
        @rmdir($dossier);
    }
}
