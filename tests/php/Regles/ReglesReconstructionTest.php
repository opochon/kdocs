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

        // La commande capture l'export avant de vider les tables et de relire le fonds et la corbeille.
        $script = dirname(__DIR__, 3) . '/tools/reconstruire-index.php';
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' gedv2_test 2>&1', $sortie, $code);

        self::assertSame(0, $code, implode("\n", $sortie));
        self::assertSame($avant, Export::generer($this->pdo));
    }
}
