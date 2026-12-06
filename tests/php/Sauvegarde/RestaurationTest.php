<?php

declare(strict_types=1);

namespace Ged\Tests\Sauvegarde;

use Ged\Sauvegarde\ErreurSauvegarde;
use Ged\Sauvegarde\Restauration;
use Ged\Sauvegarde\Sauvegarde;
use PHPUnit\Framework\TestCase;

/**
 * Oracle F12 (restauration) : une sauvegarde se restaure dans une instance VIDE, manifeste vérifié ;
 * une instance en service n'est JAMAIS écrasée ; un seul document se restore dans un dossier de
 * restauration daté quand le fichier vivant existe déjà (aucun écrasement silencieux).
 */
final class RestaurationTest extends TestCase
{
    use SupportSauvegarde;

    protected function setUp(): void
    {
        $this->setUpSauvegarde();
    }

    protected function tearDown(): void
    {
        $this->tearDownSauvegarde();
    }

    public function testRestaureDansUneInstanceVideEtVerifieLeManifeste(): void
    {
        $this->documentFactice('2026/Facture/Exemple.pdf', 'contenu à restaurer');
        $this->documentFactice('2026/Contrat/Contrat.pdf', 'autre contenu');
        $this->ecrireFonds('.ged/nomenclature.json', '{"types":["Facture"]}');
        file_put_contents($this->bac() . '/.env', 'APP_ENV=test' . "\n");
        $entree = (new Sauvegarde($this->config(), new DumperFactice()))->lancer();
        $archive = $this->destination() . '/' . $entree['fichier'];
        $avant = [
            'documents/2026/Facture/Exemple.pdf' => hash_file('sha256', $this->fonds() . '/2026/Facture/Exemple.pdf'),
            'documents/2026/Facture/Exemple.pdf.meta.json' => hash_file('sha256', $this->fonds() . '/2026/Facture/Exemple.pdf.meta.json'),
        ];

        // Instance neuve : le fonds du bac est vidé et la table `documents` PARAÎT vide. Le vidage
        // se fait dans une TRANSACTION annulée en sortie : l'oracle « 0 document » tient pendant la
        // restauration, mais la base de test PARTAGÉE garde ses lignes pour les classes suivantes.
        // Un DELETE sec laissait les suites suivantes sans index (Apercu\ModuleTest rendait 404 en
        // lot le 06.12, alors qu'il passe seul : dépendance d'ordre imputable à ce test, pas à l'écran).
        $pdo = null;
        try {
            $pdo = \Ged\Base::pdo($this->config());
            $pdo->beginTransaction();
            try {
                $pdo->exec('DELETE FROM documents');
            } catch (\Throwable) {
                // pas de table documents : l'instance est déjà vide côté base.
            }
            $this->supprimer($this->fonds());
            mkdir($this->fonds(), 0775, true);
            $base = new RestaurateurFactice();
            $bilan = (new Restauration($this->config(), $base))->restaurerComplete($archive, true, 'testeur@gedv2.test');

            self::assertTrue($bilan['ok']);
            self::assertSame(2, $bilan['documents']);
            self::assertFileExists($this->fonds() . '/2026/Facture/Exemple.pdf');
            self::assertSame($avant['documents/2026/Facture/Exemple.pdf'],
                hash_file('sha256', $this->fonds() . '/2026/Facture/Exemple.pdf'), 'octet pour octet');
            self::assertSame($avant['documents/2026/Facture/Exemple.pdf.meta.json'],
                hash_file('sha256', $this->fonds() . '/2026/Facture/Exemple.pdf.meta.json'));
            self::assertDirectoryExists($this->fonds() . '/2026/Facture/.versions/Exemple.pdf');
            self::assertCount(1, $base->sql);
            self::assertStringContainsString('dump factice', $base->sql[0]);
            self::assertSame([], $bilan['ecarts']);
        } finally {
            if ($pdo instanceof \PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public function testRefuseDEcraserUneInstanceEnServiceSansConfirmation(): void
    {
        $this->documentFactice('2026/Facture/Exemple.pdf');
        $entree = (new Sauvegarde($this->config(), new DumperFactice()))->lancer();
        $archive = $this->destination() . '/' . $entree['fichier'];

        try {
            (new Restauration($this->config(), new RestaurateurFactice()))->restaurerComplete($archive, false, 'testeur');
            self::fail('sans confirmation explicite, la restauration doit être refusée');
        } catch (ErreurSauvegarde $e) {
            self::assertStringContainsString('confirmation', $e->getMessage());
        }
        self::assertFileExists($this->fonds() . '/2026/Facture/Exemple.pdf', 'le fonds vivant est intact');
    }

    public function testRefuseDEcraserUneInstanceQuiContientDejaDesDocuments(): void
    {
        $this->documentFactice('2026/Facture/Exemple.pdf', 'version sauvegardée');
        $entree = (new Sauvegarde($this->config(), new DumperFactice()))->lancer();
        $archive = $this->destination() . '/' . $entree['fichier'];
        // Un document vivant arrive après la sauvegarde : l'instance n'est plus vide.
        $this->documentFactice('2027/Nouveau/Recent.pdf', 'arrivé après');

        try {
            (new Restauration($this->config(), new RestaurateurFactice()))->restaurerComplete($archive, true, 'testeur');
            self::fail('une instance en service ne doit jamais être écrasée');
        } catch (ErreurSauvegarde $e) {
            self::assertStringContainsString('pas vide', $e->getMessage());
        }
        self::assertFileExists($this->fonds() . '/2027/Nouveau/Recent.pdf', 'le document récent est conservé');
        self::assertStringContainsString('version sauvegardée', (string) file_get_contents($this->fonds() . '/2026/Facture/Exemple.pdf'));
    }

    public function testRestaureUnSeulDocumentSansEcraserLeFichierVivant(): void
    {
        $this->documentFactice('2026/Facture/Exemple.pdf', 'version sauvegardée');
        $entree = (new Sauvegarde($this->config(), new DumperFactice()))->lancer();
        $archive = $this->destination() . '/' . $entree['fichier'];
        // Le fichier vivant a changé depuis la sauvegarde.
        file_put_contents($this->fonds() . '/2026/Facture/Exemple.pdf', 'version vivante plus récente');

        $bilan = (new Restauration($this->config(), new RestaurateurFactice()))
            ->restaurerDocument($archive, '2026/Facture/Exemple.pdf', 'testeur@gedv2.test');

        self::assertTrue($bilan['ecrase']);
        self::assertStringContainsString('.restaurations/', $bilan['chemin']);
        self::assertFileExists($this->fonds() . '/2026/Facture/Exemple.pdf');
        self::assertSame('version vivante plus récente', (string) file_get_contents($this->fonds() . '/2026/Facture/Exemple.pdf'));
        $restaure = $this->fonds() . '/' . $bilan['chemin'];
        self::assertFileExists($restaure);
        self::assertSame('version sauvegardée', (string) file_get_contents($restaure));
        self::assertFileExists($restaure . '.meta.json');
    }

    public function testRestaureUnSeulDocumentAbsentALaPlaceAttendue(): void
    {
        $this->documentFactice('2026/Facture/Exemple.pdf', 'version sauvegardée');
        $entree = (new Sauvegarde($this->config(), new DumperFactice()))->lancer();
        $archive = $this->destination() . '/' . $entree['fichier'];
        unlink($this->fonds() . '/2026/Facture/Exemple.pdf');

        $bilan = (new Restauration($this->config(), new RestaurateurFactice()))
            ->restaurerDocument($archive, '2026/Facture/Exemple.pdf', 'testeur');

        self::assertFalse($bilan['ecrase']);
        self::assertSame('2026/Facture/Exemple.pdf', $bilan['chemin']);
        self::assertFileExists($this->fonds() . '/2026/Facture/Exemple.pdf');
    }

    public function testRefuseUnCheminQuiSortDeLArchive(): void
    {
        $this->documentFactice('2026/Facture/Exemple.pdf');
        $entree = (new Sauvegarde($this->config(), new DumperFactice()))->lancer();
        $archive = $this->destination() . '/' . $entree['fichier'];

        $this->expectException(ErreurSauvegarde::class);
        (new Restauration($this->config(), new RestaurateurFactice()))
            ->restaurerDocument($archive, '../../etc/passwd', 'testeur');
    }

    public function testUneArchiveSansManifesteEstRefusee(): void
    {
        $this->expectException(ErreurSauvegarde::class);
        $this->expectExceptionMessage('manifeste');
        (new Restauration($this->config(), new RestaurateurFactice()))
            ->restaurerComplete($this->bac() . '/inexistant.tar.gz', true, 'testeur');
    }

    public function testUnDocumentAltereDansLArchiveEstRefuse(): void
    {
        $this->documentFactice('2026/Facture/Exemple.pdf', 'contenu intact');
        $entree = (new Sauvegarde($this->config(), new DumperFactice()))->lancer();
        $archive = $this->destination() . '/' . $entree['fichier'];
        // On reconstruit l'archive depuis un dossier extrait et falsifié (le manifeste garde
        // l'empreinte d'origine : la restauration doit refuser).
        $extrait = $this->bac() . '/falsifie';
        $this->extraire($archive, $extrait);
        file_put_contents($extrait . '/documents/2026/Facture/Exemple.pdf', 'contenu falsifié');
        @unlink($archive);
        \Ged\Sauvegarde\Archive::creer($extrait, $archive);

        $this->expectException(ErreurSauvegarde::class);
        $this->expectExceptionMessage('manifeste');
        (new Restauration($this->config(), new RestaurateurFactice()))
            ->restaurerComplete($archive, true, 'testeur');
    }
}
