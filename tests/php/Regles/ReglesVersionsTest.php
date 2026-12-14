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
        $externe = $fonds . 'Lot_A/Suite/hors-index.txt';
        self::assertSame(6, file_put_contents($externe, 'manuel'));
        self::assertSame(2, $this->explorateur->supprimerDossier('Lot_A', 'test'));
        self::assertStringEqualsFile($externe, 'manuel');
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

    public function testD5_RemplacerConserveLaModificationSurDisqueEncoreAbsenteDeLIndex(): void
    {
        $id = $this->deposer('original');
        $fichier = $this->racine . '/fonds/' . $this->depot->fiche($id)['chemin_relatif'];
        $externe = 'modification hors GED';
        self::assertSame(strlen($externe), file_put_contents($fichier, $externe));

        $suite = $this->pieceADeposer('suite.pdf', 'nouveau contenu');
        self::assertSame(3, $this->depot->remplacerContenu($id, $suite, 'test'));
        self::assertStringEqualsFile($fichier, 'nouveau contenu');
        $this->depot->restaurerVersion($id, 2, 'test');
        self::assertStringEqualsFile($fichier, $externe);
        self::assertSame(hash('sha256', $externe), $this->depot->fiche($id)['empreinte']);
    }

    public function testD6_RestaurerApresSuppressionDuDossierRendLesAnciennesVersionsAccessibles(): void
    {
        $id = $this->deposer('original');
        $fonds = $this->racine . '/fonds/';
        self::assertTrue(mkdir($fonds . 'Rapports'));
        $this->explorateur->deplacer([$id], 'Rapports');
        $fichier = $fonds . $this->depot->fiche($id)['chemin_relatif'];
        $suite = $this->pieceADeposer('suite.pdf', 'rapport revise');
        $this->depot->remplacerContenu($id, $suite, 'test');

        self::assertSame(1, $this->explorateur->supprimerDossier('Rapports', 'test'));
        self::assertSame(0, $this->explorateur->supprimerDossier('Rapports', 'test'));
        self::assertNotNull($this->depot->fiche($id)['supprime_le']);
        $this->depot->restaurer($id);
        self::assertStringEqualsFile($fichier, 'rapport revise');
        $this->depot->restaurerVersion($id, 1, 'test');
        self::assertStringEqualsFile($fichier, 'original');
        $this->depot->restaurerVersion($id, 2, 'test');
        self::assertStringEqualsFile($fichier, 'rapport revise');
    }

    public function testD6_RefusDuDeuxiemeDocumentConserveLeSousArbreEtLesFichiersHorsIndex(): void
    {
        $fonds = $this->racine . '/fonds/';
        self::assertTrue(mkdir($fonds . 'Lot/Suite', 0775, true));
        $externe = $fonds . 'Lot/Suite/manuel.txt';
        self::assertSame(6, file_put_contents($externe, 'manuel'));
        $ids = [];
        foreach (['premier', 'milieu', 'dernier'] as $contenu) {
            $id = $this->deposer($contenu);
            $this->explorateur->deplacer([$id], $contenu === 'premier' ? 'Lot' : 'Lot/Suite');
            $ids[$contenu] = $id;
        }
        $this->pdo->exec(<<<'SQL'
            CREATE TRIGGER refus_corbeille BEFORE UPDATE ON documents FOR EACH ROW
            BEGIN
                IF NEW.supprime_le IS NOT NULL AND JSON_VALUE(OLD.meta, '$.reference') = 'milieu' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refus au milieu';
                END IF;
            END
            SQL);
        try {
            $this->explorateur->supprimerDossier('Lot', 'test');
            self::fail('Le refus de la mise en corbeille doit être signalé');
        } catch (\Exception $e) {
            self::assertStringContainsString('refus au milieu', $e->getMessage());
        }
        self::assertStringEqualsFile($externe, 'manuel');
        foreach ($ids as $contenu => $id) {
            $ligne = $this->depot->fiche($id);
            self::assertNotNull($ligne);
            if ($contenu !== 'premier') {
                self::assertNull($ligne['supprime_le']);
            }
            $chemin = $ligne['supprime_le'] === null ? $ligne['chemin_relatif'] : '.corbeille/' . $ligne['chemin_corbeille'];
            self::assertStringEqualsFile($fonds . $chemin, $contenu);
            self::assertSame($contenu, $this->meta($chemin)['reference']);
            $archives = $this->versions($chemin);
            self::assertCount(1, $archives);
            self::assertStringEqualsFile(\Ged\Socle\Fichiers::dossierVersions($fonds . $chemin) . '/' . $archives[0], $contenu);
        }
    }
}
