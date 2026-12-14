<?php

declare(strict_types=1);

namespace Ged\Tests\Regles;

use Ged\Explorateur\Mutations;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;

final class ReglesVersionsTest extends TestCase
{
    use SupportCorpus;

    private DepotFichiers $depot;
    private Mutations $explorateur;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        $this->depot = new DepotFichiers($this->config);
        $this->explorateur = new Mutations($this->config, null, true);
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    private function deposer(string $contenu): int
    {
        return $this->depot->deposer($this->pieceADeposer("$contenu.pdf", $contenu), [
            'titre' => 'Rapport', 'reference' => $contenu,
        ]);
    }

    public function testD5_RestaurerUneVersionConserveAussiLeRemplacement(): void
    {
        $id = $this->deposer('original');
        $fichier = $this->racine . '/fonds/' . $this->depot->fiche($id)['chemin_relatif'];
        $nouveau = $this->pieceADeposer('suite.pdf', 'contenu suivant');
        self::assertSame(2, $this->depot->remplacerContenu($id, $nouveau, 'test'));
        self::assertStringEqualsFile($fichier, 'contenu suivant');

        foreach ([1 => 'original', 2 => 'contenu suivant'] as $numero => $contenu) {
            self::assertSame($numero + 2, $this->depot->restaurerVersion($id, $numero, 'test'));
            self::assertStringEqualsFile($fichier, $contenu);
            self::assertSame(hash('sha256', $contenu), $this->depot->fiche($id)['empreinte']);
        }
    }

    public function testD5_EchecApresMiseAJourDeLIndexRetablitLeDocument(): void
    {
        $id = $this->deposer('original');
        $avant = $this->depot->fiche($id);
        self::assertNotNull($avant);
        $relatif = $avant['chemin_relatif'];
        $fichier = $this->racine . '/fonds/' . $relatif;
        $historique = $this->pdo->prepare('SELECT * FROM document_versions WHERE document_id = ? ORDER BY numero');
        $historique->execute([$id]);
        $versions = $historique->fetchAll();
        // Bloquer uniquement la publication de v2, après le remplacement et l'UPDATE.
        $suite = 'contenu suivant';
        $archive = \Ged\Socle\Fichiers::dossierVersions($fichier) . '/v002_' . substr(hash('sha256', $suite), 0, 8) . '.pdf';
        self::assertTrue(mkdir($archive));
        try {
            $this->depot->remplacerContenu($id, $this->pieceADeposer('suite.pdf', $suite), 'test');
            self::fail('Publication de v2 acceptée malgré le dossier bloquant');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('publication impossible de ' . $archive, $e->getMessage());
        }

        self::assertStringEqualsFile($fichier, 'original');
        self::assertSame($avant, $this->depot->fiche($id));
        $historique->execute([$id]);
        self::assertSame($versions, $historique->fetchAll());
    }

    public function testD6_SupprimerUnDossierConserveLesDocumentsEtLeursAnnexes(): void
    {
        $fonds = $this->racine . '/fonds/';
        $documents = [];
        foreach (['direct' => 'Lot_A', 'imbrique' => 'Lot_A/Suite', 'voisin' => 'LotXA'] as $contenu => $dossier) {
            $id = $this->deposer($contenu);
            mkdir($fonds . $dossier);
            $this->explorateur->deplacer([$id], $dossier);
            $documents[$contenu] = $id;
        }
        self::assertSame(2, $this->explorateur->supprimerDossier('Lot_A', 'test'));
        foreach ($documents as $contenu => $id) {
            $ligne = $this->depot->fiche($id);
            self::assertNotNull($ligne);
            $origine = $fonds . $ligne['chemin_relatif'];
            if ($contenu !== 'voisin') {
                self::assertNotNull($ligne['supprime_le']);
                self::assertFileDoesNotExist($origine);
                $corbeille = $fonds . '.corbeille/' . $ligne['chemin_corbeille'];
                self::assertStringEqualsFile($corbeille, $contenu);
                self::assertFileExists($corbeille . '.meta.json');
                $this->depot->restaurer($id);
            }
            self::assertNull($this->depot->fiche($id)['supprime_le']);
            self::assertStringEqualsFile($origine, $contenu);
            $archives = $this->versions($ligne['chemin_relatif']);
            self::assertCount(1, $archives);
            self::assertStringEqualsFile(\Ged\Socle\Fichiers::dossierVersions($origine) . '/' . $archives[0], $contenu);
        }
    }
}
