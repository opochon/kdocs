<?php

declare(strict_types=1);

namespace Ged\Tests\Regles;

use Ged\Socle\DepotFichiers;
use Ged\Socle\Export;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;

final class ReglesReconstructionTest extends TestCase
{
    use SupportCorpus;

    protected function setUp(): void
    {
        $this->setUpCorpus();
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    public function testD7_IndexVidePuisReconstruitDepuisLeDisqueRetrouveDocumentsEtMetadonnees(): void
    {
        $depot = new DepotFichiers($this->config);
        // Le parcours du disque ne peut pas recréer les mêmes numéros par hasard.
        $this->pdo->exec('ALTER TABLE documents AUTO_INCREMENT = 41');
        $id = $depot->deposer($this->pieceADeposer('piece.pdf', 'initial'), [
            'titre' => 'Relevé', 'type' => 'facture', 'emetteur' => 'Atelier fictif',
            'date' => '2026-03-12', 'montant' => 42.75, 'etiquettes' => ['énergie', 'mars'],
            'reference' => 'D7-A', 'source' => 'ecran',
        ]);
        $depot->remplacerContenu($id, $this->pieceADeposer('revision.pdf', 'révisé'), 'test');
        $depot->deposer($this->pieceADeposer('autre.pdf', 'autre'), [
            'titre' => 'Relevé', 'type' => 'rapport', 'reference' => 'D7-B',
        ]);
        $brouillon = $depot->deposer($this->pieceADeposer('note.txt', 'note'), [
            'titre' => 'Brouillon', 'reference' => 'D7-C',
        ]);
        $depot->miseALaCorbeille($brouillon, 'test');

        $avant = Export::generer($this->pdo);
        self::assertCount(3, $avant['documents']);
        self::assertCount(4, $avant['versions']);
        self::assertCount(1, array_filter(array_column($avant['documents'], 'corbeille')));
        foreach ($avant['documents'] as $document) {
            self::assertSame($this->meta(($document['corbeille'] ? '.corbeille/' : '') . $document['chemin']), $document['meta']);
        }

        $identifiants = fn (): array => $this->pdo->query(
            'SELECT chemin_relatif, id FROM documents ORDER BY chemin_relatif'
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
        $ids = $identifiants();

        // La commande capture l'export avant de vider les tables et de relire le fonds et la corbeille.
        $script = dirname(__DIR__, 3) . '/tools/reconstruire-index.php';
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' gedv2_test 2>&1', $sortie, $code);

        self::assertSame(0, $code, implode("\n", $sortie));
        self::assertSame($avant, Export::generer($this->pdo));
        $idsCommande = $identifiants();

        foreach (\Ged\Socle\Schema::TABLES_INDEX as $table) {
            $this->pdo->exec("TRUNCATE TABLE $table");
            self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn());
        }
        (new \Ged\Socle\Reconstructeur($this->config))->reconstruire();
        self::assertSame($avant, Export::generer($this->pdo));
        self::assertSame($ids, $identifiants());
        self::assertSame($ids, $idsCommande);
    }

    public function testD7_UnFichierSansMetaNePrendPasLeNumeroReserveEnCorbeille(): void
    {
        $depot = new DepotFichiers($this->config);
        $id = $depot->deposer($this->pieceADeposer('note.txt', 'note'), ['titre' => 'Note']);
        $depot->miseALaCorbeille($id, 'test');
        self::assertSame(6, file_put_contents($this->racine . '/fonds/manuel.txt', 'manuel'));

        (new \Ged\Socle\Reconstructeur($this->config))->reconstruire();

        $ligne = $depot->fiche($id);
        self::assertNotNull($ligne);
        self::assertNotNull($ligne['supprime_le']);
        self::assertSame(hash('sha256', 'note'), $ligne['empreinte']);
        $depot->restaurer($id);
        self::assertStringEqualsFile($this->racine . '/fonds/' . $ligne['chemin_relatif'], 'note');
        $actif = $this->pdo->prepare('SELECT empreinte FROM documents WHERE chemin_relatif = ? AND supprime_le IS NULL');
        $actif->execute(['manuel.txt']);
        self::assertSame(hash('sha256', 'manuel'), $actif->fetchColumn());
    }
}
