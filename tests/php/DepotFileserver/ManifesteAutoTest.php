<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\Config;
use Ged\DepotFileserver\DepotSepare;
use Ged\DepotFileserver\EcranDepot;
use Ged\DepotFileserver\HorlogeFigee;
use Ged\DepotFileserver\Manifeste;
use Ged\DepotFileserver\Veille;
use PHPUnit\Framework\TestCase;

/**
 * Oracle rc2-10 : le manifeste d'empreintes est initialisé AUTOMATIQUEMENT (installation et premier
 * passage sur un fonds déjà peuplé). L'écran « Dépôt fichier » ne montre plus « 0 fichier suivi »
 * alors que le fonds contient des documents.
 */
final class ManifesteAutoTest extends TestCase
{
    private string $fonds;
    private string $garantie;

    protected function setUp(): void
    {
        $this->fonds = SupportDepot::dossier('manifeste-fonds');
        $this->garantie = SupportDepot::dossier('manifeste-garantie');
    }

    protected function tearDown(): void
    {
        SupportDepot::supprimer($this->fonds);
        SupportDepot::supprimer($this->garantie);
    }

    public function testLeManifesteAbsentEstInitialiseParLePremierPassageEtNEstPasReecrit(): void
    {
        SupportDepot::ecrire($this->fonds . '/2026/facture.txt', 'v1');
        $veille = new Veille($this->fonds, new DepotSepare($this->garantie), new HorlogeFigee('2026-12-02T10:00:00+01:00'));

        self::assertTrue($veille->assurerManifeste(), 'le premier passage initialise le manifeste');
        self::assertFileExists($this->fonds . '/.depot-fileserver/empreintes.json');
        self::assertCount(1, (new Manifeste($this->fonds))->lire()['fichiers']);
        self::assertFalse($veille->assurerManifeste(), 'un manifeste existant n’est pas réécrit');
    }

    public function testLEcranDepotFichierInitialiseUnFondsPeupleSansManifeste(): void
    {
        SupportDepot::ecrire($this->fonds . '/2026/facture.txt', 'v1');
        SupportDepot::ecrire($this->fonds . '/2026/contrat.txt', 'c1');
        self::assertFileDoesNotExist($this->fonds . '/.depot-fileserver/empreintes.json');

        $storageAvant = getenv('STORAGE_ROOT');
        $separeAvant = getenv('DEPOT_SEPARE');
        putenv('STORAGE_ROOT=' . $this->fonds);
        putenv('DEPOT_SEPARE=' . $this->garantie);
        try {
            $donnees = (new EcranDepot(new Config(dirname(__DIR__, 3))))->donnees([]);
        } finally {
            $storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $storageAvant);
            $separeAvant === false ? putenv('DEPOT_SEPARE') : putenv('DEPOT_SEPARE=' . $separeAvant);
        }

        self::assertNull($donnees['erreur']);
        self::assertSame(2, $donnees['resume']['fichiers'], 'le manifeste est bâti au premier affichage');
        self::assertSame(2, $donnees['resume']['presents'], 'le fonds peuplé ne montre plus 0 fichier suivi');
        self::assertFileExists($this->fonds . '/.depot-fileserver/empreintes.json');
    }
}
