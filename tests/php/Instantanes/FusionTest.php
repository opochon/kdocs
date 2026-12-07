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

    /**
     * Dépôt réel : `depot_document` + `classement_document` initial + `version_creee` v1, même
     * auteur, même seconde. Le journal brut garde ses trois entrées ; la lecture n'en montre qu'une.
     */
    public function testUnDepotSimpleDonneUneSeuleLigneAjouteDansLeDossier(): void
    {
        $this->journal($this->entreesDepot());

        $evenements = (new Fusion($this->config(), null, null))->evenements();

        self::assertCount(1, $evenements);
        $ligne = $evenements[0];
        self::assertSame('Ajouté', $ligne['action']);
        self::assertSame('Ajouté dans 2026/Factures', $ligne['libelle']);
        self::assertSame('marie.b', $ligne['qui']);
        self::assertArrayHasKey('details', $ligne);
        self::assertCount(3, $ligne['details']);
        self::assertSame(['depot_document', 'classement_document', 'version_creee'],
            array_column($ligne['details'], 'action_source'));
        self::assertCount(3, $this->lignesBrutes(), 'le journal d’audit brut reste intact');
    }

    /**
     * Une vraie modification (v2, nouvelle empreinte) reste une ligne séparée, même si elle suit le
     * dépôt de quelques secondes et avec le même auteur : c'est l'opération qui décide, pas la seule fenêtre.
     */
    public function testUneVraieModificationUlterieureResteUneLigneSeparee(): void
    {
        $entrees = $this->entreesDepot();
        $entrees[] = ['horodatage' => '2026-12-05T08:05:30+00:00', 'action' => 'version_creee', 'utilisateur' => 'marie.b',
            'contexte' => ['objet' => 'document:7', 'document' => 7, 'numero' => 2,
                'archive' => 'facture-4471.v2.pdf', 'empreinte' => 'empreinte-v2', 'taille' => 2048]];
        $this->journal($entrees);

        $evenements = (new Fusion($this->config(), null, null))->evenements();

        self::assertCount(2, $evenements);
        $parAction = array_column($evenements, null, 'action');
        self::assertArrayHasKey('Ajouté', $parAction);
        self::assertArrayHasKey('Modifié', $parAction);
        self::assertSame('empreinte-v2', $parAction['Modifié']['empreinte']);
        self::assertCount(3, $parAction['Ajouté']['details']);
        self::assertCount(1, $parAction['Modifié']['details']);
    }

    /** Un renommage seul (même dossier) est une ligne « Renommé », pas « Déplacé ». */
    public function testUnRenommageSeulDonneUneLigneRenomme(): void
    {
        $this->journal([[
            'horodatage' => '2026-12-05T09:00:00+00:00', 'action' => 'classement_document', 'utilisateur' => 'luc.r',
            'contexte' => ['objet' => 'document:8', 'document' => 8,
                'ancien_chemin' => '2026/Factures/facture.pdf', 'nouveau_chemin' => '2026/Factures/facture-2026.pdf',
                'deplace' => true, 'initial' => false],
        ]]);

        $evenements = (new Fusion($this->config(), null, null))->evenements();

        self::assertCount(1, $evenements);
        self::assertSame('Renommé', $evenements[0]['action']);
        self::assertSame('2026/Factures/facture-2026.pdf', $evenements[0]['chemin']);
        self::assertSame('2026/Factures/facture.pdf', $evenements[0]['ancien']);
    }

    /** Un déplacement change de dossier : ligne « Déplacé » et un seul événement. */
    public function testUnDeplacementChangeDeDossierResteDeplace(): void
    {
        $this->journal([[
            'horodatage' => '2026-12-05T09:10:00+00:00', 'action' => 'classement_document', 'utilisateur' => 'luc.r',
            'contexte' => ['objet' => 'document:9', 'document' => 9,
                'ancien_chemin' => '2026/Factures/facture.pdf', 'nouveau_chemin' => '2027/Factures/facture.pdf',
                'deplace' => true, 'initial' => false],
        ]]);

        $evenements = (new Fusion($this->config(), null, null))->evenements();

        self::assertCount(1, $evenements);
        self::assertSame('Déplacé', $evenements[0]['action']);
    }

    /** @return list<array<string,mixed>> */
    private function entreesDepot(): array
    {
        return [
            ['horodatage' => '2026-12-05T08:05:00+00:00', 'action' => 'depot_document', 'utilisateur' => 'marie.b',
                'contexte' => ['objet' => 'document:7', 'document' => 7, 'chemin' => '2026/Factures/facture-4471.pdf',
                    'titre' => 'Facture 4471', 'type' => 'Facture', 'source' => 'application', 'version' => 1]],
            ['horodatage' => '2026-12-05T08:05:00+00:00', 'action' => 'classement_document', 'utilisateur' => 'marie.b',
                'contexte' => ['objet' => 'document:7', 'document' => 7, 'ancien_chemin' => null,
                    'nouveau_chemin' => '2026/Factures/facture-4471.pdf', 'deplace' => false, 'initial' => true]],
            ['horodatage' => '2026-12-05T08:05:00+00:00', 'action' => 'version_creee', 'utilisateur' => 'marie.b',
                'contexte' => ['objet' => 'document:7', 'document' => 7, 'numero' => 1,
                    'archive' => 'facture-4471.v1.pdf', 'empreinte' => 'empreinte-v1', 'taille' => 1024]],
        ];
    }

    /** @return list<string> */
    private function lignesBrutes(): array
    {
        $lignes = file($this->bac . '/securite/audit.ndjson', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return $lignes === false ? [] : $lignes;
    }

    /**
     * Un journal de production volumineux est lu par la fin, borné à 5000 lignes : le début du
     * fichier n'est pas chargé, et le comportement (fenêtre des 5000 dernières traces) ne change pas.
     */
    public function testLeJournalVolumineuxEstLuParLaFinEtBorne(): void
    {
        $entrees = [];
        for ($i = 0; $i < 5000; ++$i) {
            $entrees[] = ['horodatage' => '2026-12-04T08:00:00+00:00', 'action' => 'depot_document', 'utilisateur' => 'marie.b',
                'contexte' => ['chemin' => '2026/archive-' . $i . '.pdf', 'source' => 'application']];
        }
        $entrees[] = ['horodatage' => '2026-12-05T09:00:00+00:00', 'action' => 'depot_document', 'utilisateur' => 'marie.b',
            'contexte' => ['chemin' => '2026/dernier.pdf', 'source' => 'application']];
        $this->journal($entrees);

        $evenements = (new Fusion($this->config(), null, null))->evenements([], 10_000);

        self::assertCount(5000, $evenements);
        self::assertSame('2026/dernier.pdf', $evenements[0]['chemin']);
        $chemins = array_column($evenements, 'chemin');
        self::assertNotContains('2026/archive-0.pdf', $chemins, 'la première ligne est hors de la fenêtre bornée');
    }

    public function testUnJournalDontLaDerniereLigneDepasseLaBorneNEstJamaisChargeEntier(): void
    {
        mkdir($this->bac . '/securite', 0775, true);
        $fichier = $this->bac . '/securite/audit.ndjson';
        $poignee = fopen($fichier, 'wb');
        self::assertIsResource($poignee);
        fwrite($poignee, "{\"horodatage\":\"2026-12-05T08:05:00+00:00\",\"action\":\"depot_document\","
            . "\"utilisateur\":\"marie.b\",\"contexte\":{\"chemin\":\"2026/ok.pdf\"}}\n");
        for ($bloc = 0; $bloc < 20; ++$bloc) {
            fwrite($poignee, str_repeat('X', 1_048_576));   // une seule ligne de 20 Mo, sans fin
        }
        fclose($poignee);

        gc_collect_cycles();
        gc_mem_caches();
        $avant = memory_get_usage(true);
        $evenements = (new Fusion($this->config(), null, null))->journalApplications();
        $apres = memory_get_usage(true);

        self::assertSame([], $evenements, 'une ligne hors borne n’est jamais découpée en faux événement');
        self::assertLessThan(12 * 1024 * 1024, $apres - $avant,
            'la lecture par la fin est bornée en octets (4 Mo), pas seulement en nombre de lignes');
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
