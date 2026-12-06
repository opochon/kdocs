<?php

declare(strict_types=1);

namespace Ged\Tests\Apercu;

use Ged\Apercu\RattrapageApercus;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Ingestion\OfficeFictif;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;

/**
 * Rattrapage des aperçus PDF du fonds déjà présent : seul le dossier caché `.apercu/` est complété,
 * aucun document n'est modifié ni supprimé, et un cache existant n'est jamais reconverti.
 */
final class RattrapageApercusTest extends TestCase
{
    use SupportCorpus;

    private DepotFichiers $depot;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        $this->depot = new DepotFichiers($this->config);
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    public function testUnCacheDejaPresentNEstJamaisReconverti(): void
    {
        $source = $this->pieceADeposer('contrat.docx', '');
        OfficeFictif::docx($source, '<w:p><w:r><w:t>Contrat fictif</w:t></w:r></w:p>');
        $id = $this->depot->deposer($source, [
            'titre' => 'Contrat fictif', 'type' => 'Contrat', 'statut' => 'a_controler', 'source' => 'test',
        ]);
        $cache = $this->config->chemin('STORAGE_ROOT', 'storage/documents') . '/.apercu';
        if (!is_dir($cache)) {
            mkdir($cache, 0777, true);
        }
        $pdf = $cache . '/' . $id . '.apercu.pdf';
        copy(dirname(__DIR__, 2) . '/corpus/apercu/documents/201-facture-an-5001.pdf', $pdf);
        $avant = (string) file_get_contents($pdf);

        $bilan = (new RattrapageApercus($this->config))->executer(10);

        self::assertSame(1, $bilan['documents']);
        self::assertSame(1, $bilan['deja']);
        self::assertSame(0, $bilan['manquants']);
        self::assertSame(0, $bilan['generes']);
        self::assertSame($avant, (string) file_get_contents($pdf), 'le cache est la référence');
    }

    public function testLaSimulationNeFabriqueRienEtNeTouchePasAuxDocuments(): void
    {
        $source = $this->pieceADeposer('note.docx', '');
        OfficeFictif::docx($source, '<w:p><w:r><w:t>Note fictive</w:t></w:r></w:p>');
        $id = $this->depot->deposer($source, [
            'titre' => 'Note fictive', 'type' => 'Autre', 'statut' => 'a_controler', 'source' => 'test',
        ]);
        $chemin = (string) $this->depot->fiche($id)['chemin_relatif'];
        $cache = $this->config->chemin('STORAGE_ROOT', 'storage/documents') . '/.apercu/' . $id . '.apercu.pdf';

        $bilan = (new RattrapageApercus($this->config))->executer(10, true);

        self::assertTrue($bilan['simulation']);
        self::assertSame(1, $bilan['manquants']);
        self::assertSame(0, $bilan['generes']);
        self::assertFileDoesNotExist($cache);
        self::assertFileExists($this->depot->cheminAbsolu($chemin));
        self::assertFileExists($this->depot->cheminAbsolu($chemin) . '.meta.json');
    }
}
