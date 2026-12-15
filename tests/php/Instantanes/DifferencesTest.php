<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Instantanes\AuditQui;
use Ged\Instantanes\DepotInstantanes;
use Ged\Instantanes\Differences;
use Ged\Instantanes\Fusion;
use Ged\Securite\JournalAudit;
use PHPUnit\Framework\TestCase;

/**
 * Le journal « Qui a fait quoi » ne peut pas rester vide quand des instantanés existent : les
 * manifestes successifs sont comparés (ajout, modification, suppression, renommage/déplacement),
 * avec date, chemin, source et auteur quand il est connu.
 */
final class DifferencesTest extends TestCase
{
    use SupportInstantanes;

    private string|false $securiteAvant;

    protected function setUp(): void
    {
        $this->setUpInstantanes();
        $this->securiteAvant = getenv('SECURITE_DOSSIER');
        putenv('SECURITE_DOSSIER=' . $this->bac . '/securite');
        mkdir($this->bac . '/securite', 0775, true);
    }

    protected function tearDown(): void
    {
        $this->securiteAvant === false ? putenv('SECURITE_DOSSIER') : putenv('SECURITE_DOSSIER=' . $this->securiteAvant);
        $this->tearDownInstantanes();
    }

    private function depot(HorlogeFigee $horloge): DepotInstantanes
    {
        return new DepotInstantanes($this->config(), new ExecuteurFactice('Linux'), $horloge,
            new JournalAudit($this->depotRoot() . '/audit.ndjson'));
    }

    public function testDeuxInstantanesSuccessifsDonnentAjoutModificationSuppressionEtRenommage(): void
    {
        $this->ecrire('2026/Facture/ancien.pdf', 'contenu inchange');
        $this->ecrire('2026/Facture/modifie.pdf', 'version un');
        $this->ecrire('2026/Facture/supprime.pdf', 'a supprimer');
        $horloge = new HorlogeFigee(1_765_000_000);
        $depot = $this->depot($horloge);
        $depot->creer('olivia', 'applicatif');

        $horloge->avancer(3600);
        $this->ecrire('2026/Facture/ajoute.pdf', 'nouveau');
        $this->ecrire('2026/Facture/modifie.pdf', 'version deux');
        unlink($this->racine() . '/2026/Facture/supprime.pdf');
        rename($this->racine() . '/2026/Facture/ancien.pdf', $this->racine() . '/2026/Facture/renomme.pdf');
        $second = $depot->creer('olivia', 'applicatif');

        $evenements = (new Differences($depot))->evenements();
        $parAction = [];
        foreach ($evenements as $evenement) {
            $parAction[$evenement['action']][] = $evenement['chemin'];
        }

        self::assertContains('2026/Facture/ajoute.pdf', $parAction['Ajouté'] ?? []);
        self::assertContains('2026/Facture/modifie.pdf', $parAction['Modifié'] ?? []);
        self::assertContains('2026/Facture/supprime.pdf', $parAction['Supprimé'] ?? []);
        self::assertContains('2026/Facture/renomme.pdf', $parAction['Renommé'] ?? []);
        foreach ($evenements as $evenement) {
            self::assertSame('disque', $evenement['source']);
            self::assertSame(Differences::AUTEUR_INCONNU, $evenement['qui']);
            self::assertSame((string) $second['date'], $evenement['quand_iso']);
        }
        $renomme = array_values(array_filter($evenements, static fn (array $e): bool => $e['action'] === 'Renommé'))[0];
        self::assertSame('2026/Facture/ancien.pdf', $renomme['ancien']);
    }

    public function testUnDeplacementChangeDeDossierEstClasseDeplace(): void
    {
        $this->ecrire('2026/Facture/contrat.pdf', 'meme contenu');
        $horloge = new HorlogeFigee(1_765_000_000);
        $depot = $this->depot($horloge);
        $depot->creer('olivia', 'applicatif');

        $horloge->avancer(600);
        if (!is_dir($this->racine() . '/2027')) {
            mkdir($this->racine() . '/2027', 0775, true);
        }
        rename($this->racine() . '/2026/Facture/contrat.pdf', $this->racine() . '/2027/Contrat.pdf');
        $depot->creer('olivia', 'applicatif');

        $evenements = (new Differences($depot))->evenements();

        self::assertCount(1, $evenements);
        self::assertSame('Déplacé', $evenements[0]['action']);
        self::assertSame('2027/Contrat.pdf', $evenements[0]['chemin']);
        self::assertSame('2026/Facture/contrat.pdf', $evenements[0]['ancien']);
    }

    public function testLeJournalDeFusionListeLesChangementsDesInstantanesSansAuditApplicatif(): void
    {
        $this->ecrire('2026/Facture/a.pdf', 'un');
        $horloge = new HorlogeFigee(1_765_000_000);
        $depot = $this->depot($horloge);
        $depot->creer('olivia', 'applicatif');
        $horloge->avancer(300);
        $this->ecrire('2026/Facture/a.pdf', 'deux');
        $depot->creer('olivia', 'applicatif');

        $fusion = new Fusion($this->config(), null, $depot, new AuditQui($this->config(), new ExecuteurFactice('Linux')));
        $evenements = $fusion->evenements([], 500);

        self::assertCount(1, $evenements, 'les instantanés alimentent le journal même sans journal applicatif');
        self::assertSame('Modifié', $evenements[0]['action']);
        self::assertSame('2026/Facture/a.pdf', $evenements[0]['chemin']);
        self::assertSame(Differences::AUTEUR_INCONNU, $evenements[0]['qui']);
        self::assertSame('disque', $evenements[0]['par']);
    }

    public function testUnChangementDejaTracéParLApplicationNEstPasRépétéParLaDifférence(): void
    {
        $this->ecrire('2026/Facture/a.pdf', 'un');
        $horloge = new HorlogeFigee(1_765_000_000);
        $depot = $this->depot($horloge);
        $depot->creer('olivia', 'applicatif');
        $horloge->avancer(300);
        $this->ecrire('2026/Facture/a.pdf', 'deux');
        $depot->creer('olivia', 'applicatif');
        file_put_contents($this->bac . '/securite/audit.ndjson', json_encode([
            'horodatage' => gmdate('c', 1_765_000_150),
            'action' => 'version_creee',
            'utilisateur' => 'marie.b',
            'contexte' => ['chemin' => '2026/Facture/a.pdf', 'version' => 2],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

        $fusion = new Fusion($this->config(), null, $depot, new AuditQui($this->config(), new ExecuteurFactice('Linux')));
        $evenements = $fusion->evenements([], 500);

        self::assertCount(1, $evenements, 'une seule ligne, pas un doublon disque + application');
        self::assertSame('application', $evenements[0]['source']);
        self::assertSame('marie.b', $evenements[0]['qui']);
    }

    public function testUnInstantaneUniqueNeProduitAucunEvenementInvente(): void
    {
        $this->ecrire('2026/Facture/a.pdf', 'un');
        $depot = $this->depot(new HorlogeFigee(1_765_000_000));
        $depot->creer('olivia', 'applicatif');

        self::assertSame([], (new Differences($depot))->evenements());
    }
}
