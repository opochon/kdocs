<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Instantanes\DepotInstantanes;
use Ged\Instantanes\ErreurInstantane;
use Ged\Securite\JournalAudit;
use PHPUnit\Framework\TestCase;

/** Instantané applicatif : manifeste, empreintes, déduplication des contenus, restauration et journal. */
final class InstantaneApplicatifTest extends TestCase
{
    use SupportInstantanes;

    protected function setUp(): void
    {
        $this->setUpInstantanes();
    }

    protected function tearDown(): void
    {
        $this->tearDownInstantanes();
    }

    private function depot(): DepotInstantanes
    {
        return new DepotInstantanes($this->config(), new ExecuteurFactice('Linux'), new HorlogeFigee(),
            new JournalAudit($this->depotRoot() . '/audit.ndjson'));
    }

    public function testManifesteEtDeduplicationParEmpreinte(): void
    {
        $this->ecrire('2026/Facture/a.txt', 'même contenu');
        $this->ecrire('2026/Facture/b.txt', 'même contenu');
        $this->ecrire('2026/Contrat/c.txt', 'autre contenu');

        $entree = $this->depot()->creer('olivia', 'applicatif');

        self::assertSame('applicatif', $entree['type']);
        self::assertSame(3, $entree['fichiers']);
        self::assertFileExists($this->depotRoot() . '/' . $entree['dossier'] . '/manifeste.json');
        $blobs = glob($this->depotRoot() . '/blobs/*/*');
        self::assertIsArray($blobs);
        self::assertCount(2, $blobs, 'deux contenus identiques ne sont copiés qu’une fois');

        $manifeste = json_decode((string) file_get_contents($this->depotRoot() . '/' . $entree['dossier'] . '/manifeste.json'), true);
        self::assertIsArray($manifeste);
        self::assertCount(3, $manifeste['fichiers']);
        self::assertArrayHasKey('empreinte', $manifeste['fichiers'][0]);
    }

    public function testUnSecondInstantaneNeCopieQueLeContenuModifieEtRestaureLOctetPourOctet(): void
    {
        $this->ecrire('2026/Facture/a.txt', 'version un');
        $depot = $this->depot();
        $premier = $depot->creer('olivia', 'applicatif');
        $blobsAvant = count((array) glob($this->depotRoot() . '/blobs/*/*'));

        $this->ecrire('2026/Facture/a.txt', 'version deux');
        $second = $depot->creer('olivia', 'applicatif');
        $blobsApres = count((array) glob($this->depotRoot() . '/blobs/*/*'));
        self::assertSame($blobsAvant + 1, $blobsApres, 'seul le contenu modifié est recopié');

        $fichiers = $depot->parcourir($premier['id']);
        $trouve = array_values(array_filter($fichiers, static fn (array $f): bool => $f['chemin'] === '2026/Facture/a.txt'));
        self::assertCount(1, $trouve);
        self::assertSame('version un', (string) $depot->contenu($premier['id'], '2026/Facture/a.txt'));

        $bilan = $depot->restaurer($premier['id'], ['2026/Facture/a.txt'], 'olivia');
        self::assertSame(1, $bilan['restaures']);
        self::assertSame('version un', (string) file_get_contents($this->racine() . '/2026/Facture/a.txt'));
        self::assertNotEmpty(glob($this->depotRoot() . '/restaurations/*/2026/Facture/a.txt'), 'le fichier vivant est sauvegardé avant écriture');
        self::assertStringContainsString('restauration_instantane', (string) file_get_contents($this->depotRoot() . '/audit.ndjson'));

        // Le second instantané reste intact : on ne réécrit jamais un instantané.
        self::assertSame('version deux', (string) $depot->contenu($second['id'], '2026/Facture/a.txt'));
    }

    public function testRestaurationDUnDossierEntier(): void
    {
        $this->ecrire('Atelier/Plans/rez.pdf', 'plan rez');
        $this->ecrire('Atelier/Plans/etage.pdf', 'plan etage');
        $this->ecrire('Atelier/Notes.txt', 'notes');
        $depot = $this->depot();
        $entree = $depot->creer('olivia', 'applicatif');
        unlink($this->racine() . '/Atelier/Plans/rez.pdf');
        unlink($this->racine() . '/Atelier/Plans/etage.pdf');

        $bilan = $depot->restaurer($entree['id'], [], 'olivia', 'Atelier/Plans');

        self::assertSame(2, $bilan['restaures']);
        self::assertFileExists($this->racine() . '/Atelier/Plans/rez.pdf');
        self::assertSame('plan etage', (string) file_get_contents($this->racine() . '/Atelier/Plans/etage.pdf'));
    }

    public function testCheminHorsRacineRefuseEtNomme(): void
    {
        $this->ecrire('a.txt', 'a');
        $depot = $this->depot();
        $entree = $depot->creer('olivia', 'applicatif');

        $this->expectException(ErreurInstantane::class);
        $this->expectExceptionMessage('chemin');
        $depot->restaurer($entree['id'], ['../secret.txt'], 'olivia');
    }

    public function testRetentionReglableSansEffacement(): void
    {
        $this->ecrire('a.txt', 'a');
        $depot = $this->depot();
        $depot->enregistrerConfig(['nombre_max' => 2, 'jours' => 30, 'planification' => 'horaire']);

        $config = $depot->config();
        self::assertSame(2, $config['nombre_max']);
        self::assertSame('horaire', $config['planification']);

        $this->expectException(ErreurInstantane::class);
        $depot->enregistrerConfig(['nombre_max' => 0, 'jours' => 0, 'planification' => 'inconnue']);
    }
}
