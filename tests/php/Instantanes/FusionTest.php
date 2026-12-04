<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Instantanes\DepotInstantanes;
use Ged\Instantanes\Fusion;
use Ged\Instantanes\Surveillance;
use Ged\Securite\JournalAudit;
use PHPUnit\Framework\TestCase;

/** Fusion journal applicatif + disque, filtres de la page et export du rapport. */
final class FusionTest extends TestCase
{
    use SupportInstantanes;

    private string|false $securiteAvant;

    protected function setUp(): void
    {
        $this->setUpInstantanes();
        $this->securiteAvant = getenv('SECURITE_DOSSIER');
        putenv('SECURITE_DOSSIER=' . $this->bac . '/securite');
    }

    protected function tearDown(): void
    {
        $this->securiteAvant === false ? putenv('SECURITE_DOSSIER') : putenv('SECURITE_DOSSIER=' . $this->securiteAvant);
        $this->tearDownInstantanes();
    }

    private function journal(array $entrees): void
    {
        mkdir($this->bac . '/securite', 0775, true);
        $lignes = '';
        foreach ($entrees as $e) {
            $lignes .= json_encode($e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        }
        file_put_contents($this->bac . '/securite/audit.ndjson', $lignes);
    }

    public function testLeJournalApplicatifDevientDesEvenementsAvecLaColonnePar(): void
    {
        $this->journal([
            ['horodatage' => '2026-12-05T08:05:00+00:00', 'action' => 'depot_document', 'utilisateur' => 'scanner',
                'contexte' => ['chemin' => '2026/scan.pdf', 'source' => 'scanner']],
            ['horodatage' => '2026-12-05T08:31:00+00:00', 'action' => 'classement_document', 'utilisateur' => 'marie.b',
                'contexte' => ['chemin' => '2026/offre.pdf']],
            ['horodatage' => '2026-12-05T08:52:00+00:00', 'action' => 'mise_a_la_corbeille', 'utilisateur' => 'olivia',
                'contexte' => ['chemin' => '2019/Releves']],
        ]);
        $fusion = new Fusion($this->config(), null, null);

        $evenements = $fusion->evenements();

        self::assertCount(3, $evenements);
        $parChemin = [];
        foreach ($evenements as $e) {
            $parChemin[$e['chemin']] = $e;
        }
        self::assertSame('Ajouté', $parChemin['2026/scan.pdf']['action']);
        self::assertSame('scanner', $parChemin['2026/scan.pdf']['par']);
        self::assertSame('Déplacé', $parChemin['2026/offre.pdf']['action']);
        self::assertSame('application', $parChemin['2026/offre.pdf']['par']);
        self::assertSame('Supprimé', $parChemin['2019/Releves']['action']);
        self::assertSame('application → corbeille', $parChemin['2019/Releves']['par']);
    }

    public function testLesFiltresActionPersonneParEtPeriodeSeComposent(): void
    {
        $this->journal([
            ['horodatage' => '2026-12-05T08:05:00+00:00', 'action' => 'depot_document', 'utilisateur' => 'scanner',
                'contexte' => ['chemin' => '2026/scan.pdf', 'source' => 'scanner']],
            ['horodatage' => '2026-12-05T08:31:00+00:00', 'action' => 'classement_document', 'utilisateur' => 'marie.b',
                'contexte' => ['chemin' => '2026/offre.pdf']],
            ['horodatage' => '2026-12-05T08:52:00+00:00', 'action' => 'mise_a_la_corbeille', 'utilisateur' => 'olivia',
                'contexte' => ['chemin' => '2019/Releves']],
        ]);
        $fusion = new Fusion($this->config(), null, null);

        self::assertCount(1, $fusion->evenements(['actions' => ['Supprimé']]));
        self::assertCount(1, $fusion->evenements(['qui' => 'marie']));
        self::assertCount(1, $fusion->evenements(['par' => 'corbeille']));
        self::assertCount(1, $fusion->evenements(['texte' => 'offre']));
        self::assertCount(3, $fusion->evenements(['debut' => '2026-12-05', 'fin' => '2026-12-05']));
        self::assertCount(0, $fusion->evenements(['debut' => '2026-12-06']));
    }

    public function testLesCopiesDisponiblesCitentLInstantaneQuiContientLeFichier(): void
    {
        $this->ecrire('2026/offre.pdf', 'offre');
        $horloge = new HorlogeFigee(1_765_000_000);
        $depot = new DepotInstantanes($this->config(), new ExecuteurFactice('Linux'), $horloge,
            new JournalAudit($this->depotRoot() . '/audit.ndjson'));
        $entree = $depot->creer('olivia', 'applicatif');
        $surveillance = new Surveillance($this->config(), new ExecuteurFactice('Linux'), $horloge);
        $surveillance->relever();
        $horloge->avancer(60);
        unlink($this->racine() . '/2026/offre.pdf');
        $surveillance->relever();
        $evenement = $surveillance->evenements()[0];

        $copies = (new Fusion($this->config(), $surveillance, $depot))->copies($evenement);

        self::assertNotEmpty($copies);
        self::assertSame('instantane', $copies[0]['type']);
        self::assertSame($entree['id'], $copies[0]['instantane']);
        self::assertTrue($copies[0]['derniere_avant_suppression']);
    }

    public function testExportCsvEnteteEtLignes(): void
    {
        $this->journal([
            ['horodatage' => '2026-12-05T08:05:00+00:00', 'action' => 'depot_document', 'utilisateur' => 'scanner',
                'contexte' => ['chemin' => '2026/scan.pdf', 'source' => 'scanner']],
        ]);
        $fusion = new Fusion($this->config(), null, null);
        $csv = $fusion->exportCsv($fusion->evenements());

        self::assertStringContainsString('Quand;Quoi;Dossier;Action;Qui;Par', $csv);
        self::assertStringContainsString('2026/scan.pdf', $csv);
        self::assertStringContainsString('scanner', $csv);
    }
}
