<?php

declare(strict_types=1);

namespace Ged\Tests\Regles;

use Ged\Explorateur\Mutations;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ReglesDepotTest extends TestCase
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

    private function chemin(int $id): string
    {
        $ligne = $this->depot->fiche($id);
        self::assertNotNull($ligne);
        self::assertNull($ligne['supprime_le']);

        return $ligne['chemin_relatif'];
    }

    private function verifier(int $id, string $contenu): void
    {
        $rel = $this->chemin($id);
        $fichier = $this->racine . '/fonds/' . $rel;
        self::assertStringEqualsFile($fichier, $contenu);
        self::assertSame(hash('sha256', $contenu), $this->depot->fiche($id)['empreinte']);
        self::assertSame('Rapport', $this->meta($rel)['titre']);
        self::assertSame($contenu, $this->meta($rel)['reference']);
        $versions = $this->versions($rel);
        self::assertCount(1, $versions);
        self::assertStringEqualsFile(dirname($fichier) . '/.versions/' . basename($rel) . '/' . $versions[0], $contenu);
    }

    public function testD1_DepotSurDisqueAvecMetadonneesEtEmpreinteIndexee(): void
    {
        $this->verifier($this->deposer('original'), 'original');
    }

    /** D1 : la métadonnée « dossier » range la pièce dans ce dossier du fonds (un chemin absolu est refusé, R6). */
    #[TestWith(['Clients', 'Clients/Rapport.pdf'])]
    #[TestWith(['Clients/Lot/', 'Clients/Lot/Rapport.pdf'])]
    public function testD1_DossierMetadonneeRangeDansLeFonds(string $dossier, string $attendu): void
    {
        $id = $this->depot->deposer($this->pieceADeposer('d.pdf', 'contenu'), ['titre' => 'Rapport', 'dossier' => $dossier]);
        self::assertSame($attendu, $this->chemin($id));
        self::assertStringEqualsFile($this->racine . '/fonds/' . $attendu, 'contenu');
    }

    /** D1 : un « dossier » qui sort du fonds est refusé et ne laisse aucun fichier ni aucune fiche. */
    #[TestWith(['../dehors'])]
    #[TestWith(['Clients/../../dehors'])]
    public function testD1_DossierHorsDuFondsRefuse(string $dossier): void
    {
        try {
            $this->depot->deposer($this->pieceADeposer('d.pdf', 'contenu'), ['titre' => 'Rapport', 'dossier' => $dossier]);
            self::fail('dépôt hors du fonds accepté');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('hors du fonds', $e->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->racine . '/dehors');
    }

    public function testD2_DeplacementCompletEtIndexMisAJour(): void
    {
        $id = $this->deposer('original');
        $avant = $this->racine . '/fonds/' . $this->chemin($id);
        mkdir($this->racine . '/fonds/Arrivee');
        $this->explorateur->deplacer([$id], 'Arrivee');
        self::assertSame('Arrivee/Rapport.pdf', $this->chemin($id));
        $this->verifier($id, 'original');
        self::assertFileDoesNotExist($avant);
        self::assertFileDoesNotExist("$avant.meta.json");
        self::assertDirectoryDoesNotExist(dirname($avant) . '/.versions/Rapport.pdf');
    }

    #[TestWith(['.meta.json'])]
    #[TestWith(['journal'])]
    public function testD2_EchecDuDeuxiemeDocumentAnnuleToutLeLot(string $etape): void
    {
        $premier = $this->deposer('premier');
        $second = $this->deposer('second');
        $origines = [$premier => $this->chemin($premier), $second => $this->chemin($second)];
        $cible = $this->racine . '/fonds/Arrivee';
        mkdir($cible);
        $obstacle = $cible . '/' . basename($origines[$second]) . '.meta.json';
        if ($etape === 'journal') {
            // Le second enregistrement échoue uniquement si le premier a déjà été écrit.
            $this->pdo->exec(<<<'SQL'
                CREATE TRIGGER refus_second_deplacement BEFORE INSERT ON document_deplacements
                FOR EACH ROW BEGIN
                    IF NEW.cause = 'deplacement' AND EXISTS (
                        SELECT 1 FROM document_deplacements WHERE cause = NEW.cause
                    ) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'second déplacement refusé';
                    END IF;
                END
                SQL);
        } else {
            mkdir($obstacle);
        }

        try {
            $this->explorateur->deplacer([$premier, $second], 'Arrivee');
            self::fail('Le deuxième déplacement devait échouer');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($etape, $e->getMessage());
            if ($etape === 'journal') {
                self::assertStringContainsString($origines[$second], $e->getMessage());
            }
        }
        if ($etape === 'journal') {
            self::assertFileDoesNotExist($obstacle);
        } else {
            self::assertDirectoryExists($obstacle);
        }
        foreach ($origines as $id => $origine) {
            self::assertSame($origine, $this->chemin($id));
            $this->verifier($id, $id === $premier ? 'premier' : 'second');
            self::assertFileDoesNotExist($cible . '/' . basename($origine));
            self::assertDirectoryDoesNotExist($cible . '/.versions/' . basename($origine));
        }
        self::assertFileDoesNotExist("$cible/Rapport.pdf.meta.json");
        $journal = $this->pdo->prepare('SELECT COUNT(*) FROM document_deplacements WHERE document_id IN (?, ?) AND cause = ?');
        $journal->execute([$premier, $second, 'deplacement']);
        self::assertSame(0, (int) $journal->fetchColumn());
    }

    #[TestWith(['.meta.json'])]
    #[TestWith(['.versions'])]
    public function testD2_EchecNommeEtRetourIntegralALOrigine(string $etape): void
    {
        $id = $this->deposer('original');
        $avant = $this->chemin($id);
        $cible = $this->racine . '/fonds/Arrivee';
        mkdir($cible);
        if ($etape === '.meta.json') {
            mkdir("$cible/Rapport.pdf.meta.json");
        } else {
            file_put_contents("$cible/.versions", 'obstacle');
        }
        try {
            $this->explorateur->deplacer([$id], 'Arrivee');
            self::fail('Le déplacement devait échouer');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($etape, $e->getMessage());
        }
        self::assertSame($avant, $this->chemin($id));
        $this->verifier($id, 'original');
        self::assertFileDoesNotExist("$cible/Rapport.pdf");
        if ($etape === '.versions') {
            self::assertFileDoesNotExist("$cible/Rapport.pdf.meta.json");
            self::assertStringEqualsFile("$cible/.versions", 'obstacle');
        } else {
            self::assertDirectoryExists("$cible/Rapport.pdf.meta.json");
        }
    }

    #[TestWith(['depot'])]
    #[TestWith(['deplacement'])]
    #[TestWith(['restauration'])]
    public function testD3_HomonymesConserventContenusMetadonneesEtVersions(string $geste): void
    {
        $a = $this->deposer('premier');
        $occupe = $this->chemin($a);
        if ($geste === 'restauration') {
            $this->depot->miseALaCorbeille($a, 'test');
        } elseif ($geste === 'deplacement') {
            mkdir($this->racine . '/fonds/Arrivee');
            $this->explorateur->deplacer([$a], 'Arrivee');
        }
        if ($geste === 'deplacement') {
            $occupe = $this->chemin($a);
        }
        $b = $this->deposer('second');
        if ($geste === 'restauration') {
            self::assertSame($occupe, $this->chemin($b));
            self::assertSame('Rapport.pdf', basename($occupe));
            $this->depot->restaurer($a);
        } elseif ($geste === 'deplacement') {
            self::assertSame(basename($occupe), basename($this->chemin($b)));
            $this->explorateur->deplacer([$b], 'Arrivee');
        }
        self::assertSame($occupe, $this->chemin($geste === 'restauration' ? $b : $a));
        self::assertNotSame($this->chemin($a), $this->chemin($b));
        self::assertSame(dirname($this->chemin($a)), dirname($this->chemin($b)));
        $this->verifier($a, 'premier');
        $this->verifier($b, 'second');
    }

    public function testD3_DeplacementPreserveLesMetadonneesDejaPresentes(): void
    {
        $id = $this->deposer('original');
        $cible = $this->racine . '/fonds/Arrivee';
        mkdir($cible);
        file_put_contents("$cible/Rapport.pdf.meta.json", '{"titre":"Existant"}');
        $this->explorateur->deplacer([$id], 'Arrivee');
        self::assertStringEqualsFile("$cible/Rapport.pdf.meta.json", '{"titre":"Existant"}');
        $this->verifier($id, 'original');
    }

    public function testD1_EmpreinteDuContenuBinaireSurDisque(): void
    {
        $octets = "PDF\0\xff\r\n";
        $id = $this->depot->deposer($this->pieceADeposer('piece.pdf', $octets), ['titre' => 'Pièce']);
        $rel = $this->chemin($id);
        $fichier = $this->racine . '/fonds/' . $rel;
        self::assertStringEqualsFile($fichier, $octets);
        self::assertSame('Pièce', $this->meta($rel)['titre']);
        self::assertSame(hash_file('sha256', $fichier), $this->depot->fiche($id)['empreinte']);
    }

    public function testD2_JournalIndisponibleAnnuleLeDeplacementEtLIndex(): void
    {
        $id = $this->deposer('original');
        $avant = $this->chemin($id);
        $cible = $this->racine . '/fonds/Arrivee';
        mkdir($cible);
        $this->pdo->exec("ALTER TABLE document_deplacements ADD CHECK (cause <> 'deplacement')");
        try {
            $this->explorateur->deplacer([$id], 'Arrivee');
            self::fail('Le journal devait refuser le déplacement');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('journal', $e->getMessage());
        }
        self::assertSame($avant, $this->chemin($id));
        $this->verifier($id, 'original');
        self::assertFileDoesNotExist("$cible/Rapport.pdf");
        self::assertFileDoesNotExist("$cible/Rapport.pdf.meta.json");
        self::assertDirectoryDoesNotExist("$cible/.versions/Rapport.pdf");
    }

    public function testD3_DepotNeReutilisePasUnHistoriqueOrphelin(): void
    {
        $a = $this->deposer('premier');
        $rel = $this->chemin($a);
        $this->depot->miseALaCorbeille($a, 'test');
        $archives = $this->racine . '/fonds/' . dirname($rel) . '/.versions/' . basename($rel);
        mkdir($archives, 0775, true);
        file_put_contents("$archives/ancienne.pdf", 'historique');
        $b = $this->deposer('second');
        self::assertNotSame($rel, $this->chemin($b));
        self::assertStringEqualsFile("$archives/ancienne.pdf", 'historique');
        self::assertCount(1, $this->versions($rel));
        $this->verifier($b, 'second');
    }

    public function testD1_DepotVideConserveUneEmpreinteValide(): void
    {
        $id = $this->depot->deposer($this->pieceADeposer('vide.txt', ''), ['titre' => 'Vide']);
        $rel = $this->chemin($id);
        self::assertStringEqualsFile($this->racine . '/fonds/' . $rel, '');
        self::assertSame('Vide', $this->meta($rel)['titre']);
        self::assertSame(hash('sha256', ''), $this->depot->fiche($id)['empreinte']);
    }

    public function testD2_DeplacementConserveChaqueVersionEtPermetSaLecture(): void
    {
        $id = $this->deposer('original');
        $this->depot->remplacerContenu($id, $this->pieceADeposer('suite.pdf', 'suite'), 'test');
        $avant = $this->chemin($id);
        $archives = $this->versions($avant);
        self::assertCount(2, $archives);
        mkdir($this->racine . '/fonds/Arrivee');
        $this->explorateur->deplacer([$id], 'Arrivee');

        $rel = $this->chemin($id);
        self::assertSame('Arrivee/Rapport.pdf', $rel);
        self::assertSame('original', $this->meta($rel)['reference']);
        self::assertSame([], $this->versions($avant));
        self::assertSame($archives, $this->versions($rel));
        $fichier = $this->racine . '/fonds/' . $rel;
        self::assertStringEqualsFile($fichier, 'suite');
        $this->depot->restaurerVersion($id, 1, 'test');
        self::assertStringEqualsFile($fichier, 'original');
        $this->depot->restaurerVersion($id, 2, 'test');
        self::assertStringEqualsFile($fichier, 'suite');
    }

    public function testD3_RestaurationPreserveUnFichierNonIndexe(): void
    {
        $id = $this->deposer('original');
        $rel = $this->chemin($id);
        $this->depot->miseALaCorbeille($id, 'test');
        $occupe = $this->racine . '/fonds/' . $rel;
        file_put_contents($occupe, 'hors index');
        $this->depot->restaurer($id);

        self::assertStringEqualsFile($occupe, 'hors index');
        self::assertFileDoesNotExist("$occupe.meta.json");
        self::assertNotSame($rel, $this->chemin($id));
        self::assertSame(dirname($rel), dirname($this->chemin($id)));
        $this->verifier($id, 'original');
    }
}
