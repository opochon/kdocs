<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\DepotFichiers;
use Ged\Socle\Export;
use Ged\Socle\Fonds;
use Ged\Socle\Indexeur;
use Ged\Socle\MultiFichiers;
use Ged\Socle\PiecesObjet;
use Ged\Socle\Reconstructeur;
use PHPUnit\Framework\TestCase;

/**
 * Objets MULTI-FICHIERS branchés (docs/MULTI-FICHIERS.md, décision du 10.12.2026) — oracles des
 * slices 1 à 3 : un dossier `multi.<principal>/` est UN document (jamais N), la pièce principale est
 * celle qui porte le nom de l'objet, les annexes restent intactes et ne sont jamais indexées à part,
 * l'index se reconstruit depuis le seul dossier, une annexe s'ajoute (versionnée) et se retire vers
 * la corbeille de l'objet, la corbeille et la restauration manipulent le dossier entier.
 *
 * Fonds jetable sous le dossier temporaire de PHPUnit, base `gedv2_test` remise à neuf : aucune
 * donnée réelle, aucun nom de client.
 */
final class MultiFichiersObjetTest extends TestCase
{
    use SupportCorpus;

    private DepotFichiers $depot;
    private Indexeur $indexeur;
    private Fonds $fonds;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        $this->depot = new DepotFichiers($this->config);
        $this->indexeur = new Indexeur($this->config);
        $this->fonds = new Fonds($this->config);
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    /** Pose un objet réaliste dans le fonds et le fait indexer (deux relevés, comme la veille). */
    private function semerObjet(): array
    {
        $objet = $this->racine . '/fonds/2026/Contrat/multi.contrat-2027.pdf';
        mkdir($objet, 0775, true);
        file_put_contents($objet . '/contrat-2027.pdf', 'contrat principal v1');
        file_put_contents($objet . '/annexe-tarifs.pdf', 'tarifs');
        file_put_contents($objet . '/annexe-signature.png', 'signature');
        file_put_contents($objet . '/.meta.json', json_encode([
            'titre' => 'Contrat 2027', 'type' => 'contrat', 'emetteur' => 'Atelier X', 'date' => '2026-11-20',
        ], JSON_UNESCAPED_UNICODE));

        $this->indexeur->passer();
        $this->indexeur->passer();

        $id = (int) $this->pdo->query("SELECT id FROM documents WHERE chemin_relatif = '2026/Contrat/multi.contrat-2027.pdf'")->fetchColumn();
        self::assertGreaterThan(0, $id, 'l’objet multi-fichiers est indexé');

        return ['id' => $id, 'relatif' => '2026/Contrat/multi.contrat-2027.pdf', 'absolu' => $objet];
    }

    public function testUnDossierMultiComptePourUnSeulDocumentEtSesPiecesNeSontJamaisIndexees(): void
    {
        $objet = $this->semerObjet();

        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn(),
            'le dossier multi est UN document, ses trois pièces n’en font pas trois de plus');
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM documents WHERE chemin_relatif LIKE '2026/Contrat/multi.contrat-2027.pdf/%'")->fetchColumn(),
            'aucune pièce n’a de ligne d’index à elle');

        $ligne = $this->pdo->query('SELECT nom, mime, empreinte, meta FROM documents WHERE id = ' . $objet['id'])->fetch();
        self::assertSame('contrat-2027.pdf', $ligne['nom'], 'l’index porte le nom de la pièce PRINCIPALE');
        self::assertSame('application/pdf', $ligne['mime']);
        self::assertSame(hash('sha256', 'contrat principal v1'), $ligne['empreinte'], 'l’empreinte est celle de la principale');
        $meta = json_decode((string) $ligne['meta'], true);
        self::assertSame('contrat-2027.pdf', $meta['fichier']);
        self::assertSame(['contrat-2027.pdf', 'annexe-signature.png', 'annexe-tarifs.pdf'], $meta['pieces']);

        // Les deux lectures du fonds (dossier et index) ne montrent qu'UNE entrée, de même forme.
        $parDossier = $this->fonds->tous($this->pdo);
        $parIndex = $this->fonds->indexes($this->pdo);
        self::assertCount(1, $parDossier);
        self::assertCount(1, $parIndex);
        self::assertSame($objet['relatif'], $parDossier[0]['chemin']);
        self::assertTrue($parDossier[0]['multi']);
        self::assertSame('contrat-2027.pdf', $parDossier[0]['fichier']);
        self::assertSame(['contrat-2027.pdf', 'annexe-signature.png', 'annexe-tarifs.pdf'], $parDossier[0]['pieces']);
        self::assertSame('Contrat 2027', $parDossier[0]['titre'], 'le .meta.json du dossier fait foi');
        self::assertSame('2026/Contrat/multi.contrat-2027.pdf', $this->fonds->parId($objet['id'], $this->pdo)['chemin'] ?? null);
    }

    public function testLaPrincipaleEstCelleQuiPorteLeNomDeLObjetMemeSiUneAnnexeTrieAvant(): void
    {
        $objet = $this->racine . '/fonds/2026/multi.zz-contrat.pdf';
        mkdir($objet, 0775, true);
        file_put_contents($objet . '/aaa-annexe.pdf', 'annexe qui trie avant');
        file_put_contents($objet . '/zz-contrat.pdf', 'le vrai contenu');

        // Objet sans pièce au nom de l'objet : la première pièce triée devient principale, et le dit.
        $sansPrincipal = $this->racine . '/fonds/2026/multi.sans-principal';
        mkdir($sansPrincipal, 0775, true);
        file_put_contents($sansPrincipal . '/z.pdf', 'z');
        file_put_contents($sansPrincipal . '/a.pdf', 'a');

        self::assertSame('zz-contrat.pdf', MultiFichiers::principal($objet), 'la pièce qui porte le nom de l’objet passe avant le tri');
        self::assertSame('a.pdf', MultiFichiers::principal($sansPrincipal));

        $this->indexeur->passer();
        $this->indexeur->passer();

        $ligne = $this->pdo->query("SELECT nom, empreinte FROM documents WHERE chemin_relatif = '2026/multi.zz-contrat.pdf'")->fetch();
        self::assertSame('zz-contrat.pdf', $ligne['nom']);
        self::assertSame(hash('sha256', 'le vrai contenu'), $ligne['empreinte']);
        self::assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn(),
            'deux objets, un document chacun');
    }

    public function testReconstruireLIndexDepuisLeSeulDossierRendLeMemeDocumentEtLaisseLesPiecesIntactes(): void
    {
        $objet = $this->semerObjet();
        $avant = Export::hacher($this->pdo);
        $pieces = MultiFichiers::fichiers($objet['absolu']);

        $stats = (new Reconstructeur($this->config))->reconstruire();

        self::assertSame(1, $stats['documents'], 'le dossier multi est UN document reconstruit');
        self::assertSame($avant, Export::hacher($this->pdo), 'l’index reconstruit depuis le dossier est identique, hash pour hash');
        self::assertSame($pieces, MultiFichiers::fichiers($objet['absolu']), 'aucune pièce n’a bougé');
        self::assertSame('tarifs', file_get_contents($objet['absolu'] . '/annexe-tarifs.pdf'), 'les annexes sont intactes');
        self::assertSame('contrat principal v1', file_get_contents($objet['absolu'] . '/contrat-2027.pdf'));
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn());
    }

    public function testAjouterUneAnnexeNeCreePasDeDocumentEtLaVersionne(): void
    {
        $objet = $this->semerObjet();
        $service = new PiecesObjet($this->config);

        $resultat = $service->ajouter($objet['id'], $this->pieceADeposer('devis.pdf', 'devis annexe'), 'devis.pdf', 'olivia');

        self::assertSame('devis.pdf', $resultat['nom']);
        self::assertSame('devis annexe', file_get_contents($objet['absolu'] . '/devis.pdf'));
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn(),
            'une annexe de plus ne crée pas un second document');
        self::assertSame(
            ['v001_' . substr(hash('sha256', 'devis annexe'), 0, 8) . '.pdf'],
            array_map('basename', MultiFichiers::versionsPiece($objet['absolu'] . '/devis.pdf')),
            'la version 1 de l’annexe est archivée à côté d’elle',
        );

        // Deuxième dépôt du même nom : jamais d'écrasement, le nom devient « devis-2.pdf ».
        $bis = $service->ajouter($objet['id'], $this->pieceADeposer('devis-bis.pdf', 'autre devis'), 'devis.pdf', 'olivia');
        self::assertSame('devis-2.pdf', $bis['nom']);
        self::assertSame('devis annexe', file_get_contents($objet['absolu'] . '/devis.pdf'), 'la première annexe reste intacte');

        $meta = json_decode((string) $this->pdo->query('SELECT meta FROM documents WHERE id = ' . $objet['id'])->fetchColumn(), true);
        self::assertContains('devis.pdf', $meta['pieces']);
        self::assertContains('devis-2.pdf', $meta['pieces']);
        self::assertSame('contrat-2027.pdf', $meta['fichier'], 'la principale ne change jamais');
    }

    public function testRetirerUneAnnexeLaDeplaceDansLaCorbeilleDeLObjetSansRienEffacer(): void
    {
        $objet = $this->semerObjet();
        $service = new PiecesObjet($this->config);
        $service->ajouter($objet['id'], $this->pieceADeposer('devis.pdf', 'devis annexe'), 'devis.pdf', 'olivia');

        $service->retirer($objet['id'], 'devis.pdf', 'olivia');

        self::assertFileDoesNotExist($objet['absolu'] . '/devis.pdf');
        self::assertFileExists($objet['absolu'] . '/.corbeille/devis.pdf', 'rien n’est effacé : l’annexe est dans la corbeille de l’objet');
        self::assertSame('devis annexe', file_get_contents($objet['absolu'] . '/.corbeille/devis.pdf'));
        self::assertDirectoryExists($objet['absolu'] . '/.corbeille/.versions/devis.pdf', 'ses versions suivent');
        self::assertSame(['contrat-2027.pdf', 'annexe-signature.png', 'annexe-tarifs.pdf'], MultiFichiers::fichiers($objet['absolu']),
            'la corbeille interne et les versions ne sont jamais des pièces');
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn());

        // La pièce principale ne se retire pas : c'est le contenu du document.
        $refus = null;
        try {
            $service->retirer($objet['id'], 'contrat-2027.pdf', 'olivia');
        } catch (\RuntimeException $e) {
            $refus = $e->getMessage();
        }
        self::assertNotNull($refus);
        self::assertStringContainsString('principale', $refus);
        self::assertFileExists($objet['absolu'] . '/contrat-2027.pdf');
    }

    public function testLaCorbeilleEtLaRestaurationManipulentLeDossierEntier(): void
    {
        $objet = $this->semerObjet();
        $before = MultiFichiers::fichiers($objet['absolu']);

        $this->depot->miseALaCorbeille($objet['id'], 'olivia');

        $enCorbeille = $this->racine . '/fonds/.corbeille/' . $objet['relatif'];
        self::assertDirectoryExists($enCorbeille, 'le dossier entier est à la corbeille, pas un fichier seul');
        self::assertSame($before, MultiFichiers::fichiers($enCorbeille), 'toutes les pièces suivent');
        self::assertFileExists($enCorbeille . '/.meta.json');
        self::assertFileExists($enCorbeille . '/.versions/contrat-2027.pdf/v001_'
            . substr(hash('sha256', 'contrat principal v1'), 0, 8) . '.pdf', 'les versions par pièce suivent');
        self::assertNull($this->fonds->parId($objet['id'], $this->pdo), 'le document n’est plus vivant dans le fonds');

        $this->depot->restaurer($objet['id']);

        self::assertDirectoryDoesNotExist($enCorbeille);
        self::assertSame($before, MultiFichiers::fichiers($objet['absolu']), 'le dossier entier revient, pièces intactes');
        self::assertNotNull($this->fonds->parId($objet['id'], $this->pdo));
        self::assertSame('contrat-2027.pdf', $this->pdo->query('SELECT nom FROM documents WHERE id = ' . $objet['id'])->fetchColumn(),
            'la ligne garde le nom de la pièce principale');
    }

    public function testReecrireLaPiecePrincipaleArchiveUneVersionParPieceEtPasUnDocumentDePlus(): void
    {
        $objet = $this->semerObjet();
        $ancienneAnnexe = (string) file_get_contents($objet['absolu'] . '/annexe-tarifs.pdf');

        file_put_contents($objet['absolu'] . '/contrat-2027.pdf', 'contrat principal v2');
        // La veille fait des passages courts et reprenables : on accumule deux relevés (le premier
        // peut n'être que la constatation de stabilité selon la seconde de modification).
        $versions = 0;
        for ($passe = 0; $passe < 3; $passe++) {
            $versions += $this->indexeur->passer()['versions'];
        }

        self::assertGreaterThanOrEqual(1, $versions);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn());
        self::assertSame('contrat principal v2', file_get_contents($objet['absolu'] . '/contrat-2027.pdf'));
        self::assertSame($ancienneAnnexe, (string) file_get_contents($objet['absolu'] . '/annexe-tarifs.pdf'), 'les annexes restent intactes');

        $archives = array_map('basename', MultiFichiers::versionsPiece($objet['absolu'] . '/contrat-2027.pdf'));
        self::assertContains('v002_' . substr(hash('sha256', 'contrat principal v2'), 0, 8) . '.pdf', $archives,
            'la nouvelle version de la PRINCIPALE est archivée à sa place');
        self::assertContains('v001_' . substr(hash('sha256', 'contrat principal v1'), 0, 8) . '.pdf', $archives,
            'la version précédente reste intacte');
        self::assertSame(hash('sha256', 'contrat principal v2'),
            $this->pdo->query('SELECT empreinte FROM documents WHERE id = ' . $objet['id'])->fetchColumn(),
            'l’index suit le contenu de la principale');
    }

    public function testUnFichierOrdinaireGardeSonComportementUnDocumentParFichier(): void
    {
        // Garde-fou de non-régression : le parcours partagé ne transforme pas un dossier ordinaire
        // en objet, et les fichiers ordinaires restent des documents séparés.
        mkdir($this->racine . '/fonds/2026/Contrat', 0775, true);
        file_put_contents($this->racine . '/fonds/2026/Contrat/a.pdf', 'a');
        file_put_contents($this->racine . '/fonds/2026/Contrat/b.pdf', 'b');

        self::assertSame(['2026/Contrat/a.pdf', '2026/Contrat/b.pdf'], array_keys(MultiFichiers::parcourir($this->racine . '/fonds')));
        $this->indexeur->passer();
        $this->indexeur->passer();
        self::assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn());
    }

    public function testUnObjetSansMetaJsonSIndexeEtAccepteUneAnnexeSansPerdreSonTitre(): void
    {
        $objet = $this->racine . '/fonds/2026/multi.sans-meta.pdf';
        mkdir($objet, 0775, true);
        file_put_contents($objet . '/sans-meta.pdf', 'principal sans meta');
        $this->indexeur->passer();
        $this->indexeur->passer();

        $id = (int) $this->pdo->query("SELECT id FROM documents WHERE chemin_relatif = '2026/multi.sans-meta.pdf'")->fetchColumn();
        self::assertGreaterThan(0, $id);
        self::assertSame('sans-meta', $this->pdo->query('SELECT titre FROM documents WHERE id = ' . $id)->fetchColumn(),
            'sans .meta.json, le titre vient du nom de la pièce principale');

        (new PiecesObjet($this->config))->ajouter($id, $this->pieceADeposer('note.txt', 'note'), 'note.txt', 'olivia');

        $meta = json_decode((string) $this->pdo->query('SELECT meta FROM documents WHERE id = ' . $id)->fetchColumn(), true);
        self::assertSame('sans-meta', $meta['titre'], 'l’ajout d’une annexe ne perd pas le titre de l’index');
        self::assertSame(['sans-meta.pdf', 'note.txt'], $meta['pieces']);
    }

    public function testLeNomDeFichierDUnObjetNeSeRenommePasDepuisLaFiche(): void
    {
        $objet = $this->semerObjet();

        $refus = null;
        try {
            (new \Ged\Fiche\Nom($this->config))->renommer($objet['id'], 'autre-nom.pdf', 'olivia');
        } catch (\RuntimeException $e) {
            $refus = $e->getMessage();
        }

        self::assertNotNull($refus, 'renommer le dossier ferait perdre le préfixe multi. : le geste est refusé');
        self::assertStringContainsString('multi-fichiers', $refus);
        self::assertDirectoryExists($objet['absolu'], 'le dossier de l’objet n’a pas bougé');
        self::assertFileExists($objet['absolu'] . '/contrat-2027.pdf');
        self::assertSame('tarifs', file_get_contents($objet['absolu'] . '/annexe-tarifs.pdf'));
    }
}
