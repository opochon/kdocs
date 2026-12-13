<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Base;
use Ged\Config;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\EcranBibliotheque;
use Ged\Socle\Schema as SchemaSocle;
use PHPUnit\Framework\TestCase;

/**
 * F10 — « 0 fuite » : un compte UTILISATEUR réel ne voit un document que dans les dossiers de droits
 * où une règle lui accorde au moins la lecture. Chaque liste est jugée séparément : le filtrage vit
 * DANS la requête (V2-13, point B3), jamais après coup.
 *
 * Jeu synthétique : un compte réel (rôle utilisateur, groupe propre), deux dossiers A et B, une règle
 * de lecture sur A seulement, un document par dossier (fichiers temporaires hors du dépôt). Rien de
 * réel, aucun nom de client.
 */
final class FuiteListesTest extends TestCase
{
    private \PDO $pdo;
    private Config $config;
    private DroitsDossiers $droits;
    private string $suffixe;
    private int $compte;
    private int $groupe;
    private string $cheminA;
    private string $cheminB;
    private int $documentA;
    private int $documentB;
    private int $dossierA;
    private int $dossierB;
    private string $bac;
    private string|false $storageAvant;

    protected function setUp(): void
    {
        $this->suffixe = bin2hex(random_bytes(5));
        $this->config = new Config(dirname(__DIR__, 3));
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        SchemaSecurite::installer($this->pdo);
        SchemaRecherche::installer($this->pdo);
        $this->droits = new DroitsDossiers($this->pdo);

        // Fonds documentaire de test isolé : les preuves « fichier présent » lisent ICI, jamais le dépôt.
        $this->bac = sys_get_temp_dir() . '/gedv2-fuite-' . $this->suffixe;
        if (!is_dir($this->bac . '/fonds') && !mkdir($this->bac . '/fonds', 0775, true) && !is_dir($this->bac . '/fonds')) {
            self::fail('fonds de test : création impossible');
        }
        $this->storageAvant = getenv('STORAGE_ROOT');
        putenv('STORAGE_ROOT=' . $this->bac . '/fonds');

        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute(["fuite-{$this->suffixe}@gedv2.test", password_hash('Synthétique-' . $this->suffixe, PASSWORD_DEFAULT), 'utilisateur']);
        $this->compte = (int) $this->pdo->lastInsertId();
        $this->groupe = $this->droits->creerGroupe('fuite-' . $this->suffixe, 'utilisateur');
        $this->droits->ajouterCompteAuGroupe($this->compte, $this->groupe);

        [$this->documentA, $this->cheminA] = $this->creerDocument('A');
        [$this->documentB, $this->cheminB] = $this->creerDocument('B');
        $this->dossierA = (int) $this->droits->assurerDossierPourChemin($this->cheminA);
        $this->dossierB = (int) $this->droits->assurerDossierPourChemin($this->cheminB);
        $this->droits->poserRegle($this->dossierA, $this->groupe, 'lire', true);
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM securite_dossiers_droits WHERE dossier_id IN (SELECT id FROM securite_dossiers WHERE chemin_relatif LIKE ?)')
            ->execute(['fuite-' . $this->suffixe . '%']);
        $this->pdo->prepare('DELETE FROM securite_dossiers WHERE chemin_relatif LIKE ?')->execute(['fuite-' . $this->suffixe . '%']);
        $this->pdo->prepare('DELETE FROM document_collaboration WHERE document_id IN (SELECT id FROM documents WHERE chemin_relatif LIKE ?)')
            ->execute(['fuite-' . $this->suffixe . '%']);
        $this->pdo->prepare('DELETE FROM documents WHERE chemin_relatif LIKE ?')->execute(['fuite-' . $this->suffixe . '%']);
        $this->pdo->prepare('DELETE FROM recherche_textes WHERE chemin LIKE ?')->execute(['fuite-' . $this->suffixe . '%']);
        $this->pdo->prepare('DELETE FROM securite_groupes_comptes WHERE compte_id = ?')->execute([$this->compte]);
        $this->pdo->prepare('DELETE FROM securite_groupes WHERE nom LIKE ?')->execute(['fuite-%' . $this->suffixe]);
        $this->pdo->prepare('DELETE FROM comptes WHERE id = ?')->execute([$this->compte]);
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        $this->supprimerRecursif($this->bac);
    }

    public function testLaListeDeLaBibliothequeNeMontreQueLesDocumentsDuDossierAutorise(): void
    {
        $donnees = (new EcranBibliotheque($this->config, $this->compte))->donnees([], 'jeton');
        $ids = array_map('intval', array_column($donnees['docs'], 'id'));

        self::assertSame([$this->documentA], $ids, 'seul le document du dossier A (règle de lecture) est visible');
        self::assertNotContains($this->documentB, $ids, 'le document du dossier B (aucun droit) ne doit jamais apparaître');
    }

    public function testLesCompteursLesVuesEtLArborescenceNeFuitentPasHorsDroits(): void
    {
        $donnees = (new EcranBibliotheque($this->config, $this->compte))->donnees([], 'jeton');

        self::assertSame(1, $donnees['total'], 'le compteur du fonds ne compte que les documents lisibles');
        self::assertCount(1, $donnees['vuesVolet']);
        self::assertSame(1, $donnees['vuesVolet'][0]['compte'], 'la vue « Tous les documents » ne compte que les documents lisibles');
        self::assertSame(['fuite-' . $this->suffixe, 'fuite-' . $this->suffixe . '/A'], array_column($donnees['arbre'], 'chemin'),
            'l’arborescence ne montre que les dossiers qui portent un document lisible');
    }

    public function testLePanneauDApercuNeMontrePasUnDocumentHorsDroits(): void
    {
        $donnees = (new EcranBibliotheque($this->config, $this->compte))->donnees(['doc' => $this->documentB], 'jeton');

        self::assertIsArray($donnees['apercu']);
        self::assertNotSame($this->documentB, $donnees['apercu']['id'],
            'demander ?doc=<hors droits> ne doit jamais afficher ce document dans l’aperçu');
    }

    public function testATraiterNeListePasUnDocumentHorsDroits(): void
    {
        $donnees = \Ged\Ui\ATraiter::depuisRacine($this->config->racine(), $this->compte)->donnees([], 'jeton');
        $ids = array_map('intval', array_column($donnees['file'], 'id'));

        self::assertSame([$this->documentA], $ids, 'la file « À traiter » ne contient que le document du dossier autorisé');
        self::assertSame(1, $donnees['bilan']['a_controler'], 'le compteur de la file ne compte que les documents lisibles');
    }

    public function testLeCompteurDuRailNeComptePasLesDocumentsHorsDroits(): void
    {
        $donnees = \Ged\Ui\Rail::depuisRacine($this->config->racine(), $this->compte)->donnees();

        self::assertSame(1, $donnees['compte_a_traiter'], 'le badge « À traiter » du menu ne compte que les documents lisibles');
    }

    public function testPartagesAvecMoiNeMontrePasUnDocumentHorsDroits(): void
    {
        $this->insererPartageInterne($this->documentA);
        $this->insererPartageInterne($this->documentB);
        $partages = (new \Ged\Socle\Collaboration($this->config))->partagesAvecMoi($this->compte);
        $documents = array_map('intval', array_column($partages, 'document'));

        self::assertContains($this->documentA, $documents, 'un partage interne d’un document lisible reste visible');
        self::assertNotContains($this->documentB, $documents,
            '« Partagés avec moi » ne doit pas révéler un document dont le compte n’a pas la lecture');
    }

    public function testLApiDesDossiersNeListePasUnDossierSansDroit(): void
    {
        $gestion = $this->droits->creerGroupe('fuite-gestion-' . $this->suffixe, 'manager');
        $this->droits->ajouterCompteAuGroupe($this->compte, $gestion);
        $this->droits->poserRegle($this->dossierA, $gestion, 'modifier', true);
        $dossiers = new \Ged\Jonctions\Dossiers($this->pdo, $this->droits);

        $chemins = array_column($dossiers->lister($this->compte, 'fuite-' . $this->suffixe), 'chemin');
        self::assertContains('fuite-' . $this->suffixe . '/A', $chemins, 'un dossier où le compte peut écrire reste listé par l’API');
        self::assertNotContains('fuite-' . $this->suffixe . '/B', $chemins,
            'l’API des dossiers ne doit pas révéler un dossier où le compte n’a aucun droit');
        self::assertSame(1, $dossiers->compterEcriture($this->compte), 'le compteur d’écriture ne compte pas un dossier sans droit');
    }

    public function testLesSuggestionsDeTypeDeLaRechercheNeFuitentPasHorsDroits(): void
    {
        $donnees = \Ged\Recherche\Ecran::depuisRacine($this->config->racine(), $this->compte)->donnees([], 'jeton');

        self::assertContains('Type-A-' . $this->suffixe, $donnees['types_filtre'], 'un type lisible reste proposé');
        self::assertNotContains('Type-B-' . $this->suffixe, $donnees['types_filtre'],
            'le filtre Type de la Recherche ne doit pas révéler un type porté par un document hors droits');
    }

    /**
     * L'explorateur et la recherche appliquent la MÊME règle de lecture (une seule écriture dans
     * DroitsDossiers). Cas qui les faisait diverger : un refus d'une AUTRE action que « lire » sur un
     * sous-dossier plus proche. La lecture héritée de A reste accordée : le document doit être visible
     * dans la liste ET retrouvé par la recherche.
     */
    public function testLExplorateurEtLaRechercheAppliquentLaMemeRegleDeLecture(): void
    {
        [$document, $chemin] = $this->creerDocument('A/sous');
        $sousDossier = (int) $this->droits->assurerDossierPourChemin($chemin);
        $this->droits->poserRegle($sousDossier, $this->groupe, 'deposer', false);

        self::assertTrue($this->droits->autorise($this->compte, $sousDossier, 'lire'),
            'un refus de dépôt ne retire pas la lecture héritée du dossier parent');
        $liste = array_map('intval', array_column((new EcranBibliotheque($this->config, $this->compte))->donnees([], 'jeton')['docs'], 'id'));
        self::assertContains($document, $liste, 'l’explorateur montre le document');

        $resultat = (new \Ged\Recherche\Service($this->pdo, $this->compte, false, $this->config))
            ->rechercher(\Ged\Recherche\Requete::depuisParametres(['q' => 'Fuite']));
        self::assertNull($resultat->erreur, 'la recherche répond sans erreur SQL');
        $trouves = array_map(static fn (\Ged\Recherche\Trouvaille $t): int => $t->id, $resultat->trouvailles);
        self::assertContains($document, $trouves, 'la recherche retrouve le même document que l’explorateur');
        self::assertNotContains($this->documentB, $trouves, 'et ne révèle toujours pas le document hors droits');
    }

    public function testUnJokerDeLikeDansUnNomDeDossierNOuvrePasLeDossierVoisin(): void
    {
        // « _ » et « % » sont des jokers de LIKE : un droit sur « P_Q » ne doit jamais ouvrir le voisin « PZQ ».
        [, $cheminJoker] = $this->creerDocument('P_Q');
        [$documentVoisin, $cheminVoisin] = $this->creerDocument('PZQ');
        $dossierJoker = (int) $this->droits->assurerDossierPourChemin($cheminJoker);
        $this->droits->assurerDossierPourChemin($cheminVoisin);
        $this->droits->poserRegle($dossierJoker, $this->groupe, 'lire', true);

        $donnees = (new EcranBibliotheque($this->config, $this->compte))->donnees([], 'jeton');
        $ids = array_map('intval', array_column($donnees['docs'], 'id'));
        self::assertNotContains($documentVoisin, $ids, 'le droit sur « P_Q » ne doit pas ouvrir « PZQ » dans la liste de la Bibliothèque');

        $types = \Ged\Recherche\Ecran::depuisRacine($this->config->racine(), $this->compte)->donnees([], 'jeton')['types_filtre'];
        self::assertNotContains('Type-PZQ-' . $this->suffixe, $types, 'le droit sur « P_Q » ne doit pas révéler un type de « PZQ » dans la Recherche');

        $dossierVoisin = $this->droits->dossierPourChemin($cheminVoisin);
        self::assertNotSame($dossierJoker, $dossierVoisin, 'le dossier ACL du document voisin est le sien, jamais « P_Q »');
        self::assertFalse($this->droits->autorise($this->compte, (int) $dossierVoisin, 'lire'), 'le contrôle unitaire refuse la lecture sur « PZQ »');
    }
    /**
     * La fiche complète (`?doc=<id>` de l'écran Documents, `/documents/{id}`) ne doit jamais livrer le
     * titre, l'émetteur, le montant ni les versions d'un document hors droits : elle rend `null`, comme
     * un document introuvable. Le rôle administrateur garde la vue complète.
     */
    public function testLaFicheNeLivrePasLesMetadonneesDUnePieceHorsDroits(): void
    {
        $document = \Ged\Ui\Document::depuisRacine($this->config->racine());

        self::assertNull($document->donnees($this->documentB, $this->compte, false),
            'la fiche d’un document hors droits ne rend rien (ni titre, ni émetteur, ni montant)');
        self::assertNull((new \Ged\Ui\Document($this->config))->donnees($this->documentB, $this->compte),
            'appel direct par la classe : même refus, le contrôle ne dépend pas de l’écran');

        $autorise = $document->donnees($this->documentA, $this->compte, false);
        self::assertIsArray($autorise, 'un document du dossier autorisé reste lisible');
        self::assertSame($this->documentA, $autorise['id']);

        $admin = $document->donnees($this->documentB, $this->compte, true);
        self::assertIsArray($admin, 'le rôle administrateur garde la vue complète');
        self::assertSame($this->documentB, $admin['id']);
    }

    /**
     * L'onglet « Accès » d'un document hors droits répond 404 nommé : ni chemin complet, ni titre, ni
     * noms des groupes. Le document autorisé du même compte reste consultable.
     */
    public function testLOngletAccesNeLivrePasUnDocumentHorsDroits(): void
    {
        $acces = new \Ged\Explorateur\Acces($this->config, $this->compte, false, false);

        try {
            $acces->donnees(null, $this->documentB);
            self::fail('l’accès d’un document hors droits doit être refusé');
        } catch (\Ged\Explorateur\ErreurExplorateur $e) {
            self::assertSame(404, $e->statut, 'un document hors droits est introuvable, jamais 403 (ne pas confirmer son existence)');
        }

        $autorise = $acces->donnees(null, $this->documentA);
        self::assertSame($this->documentA, $autorise['cible']['document']);
        self::assertNotSame('', $autorise['cible']['chemin'], 'le document autorisé livre son chemin');
    }

    /** @return array{0:int, 1:string} */
    private function creerDocument(string $dossier): array
    {
        $chemin = "fuite-{$this->suffixe}/$dossier/document-$dossier.pdf";
        $this->pdo->prepare('INSERT INTO documents (chemin_relatif, nom, titre, type, empreinte, taille, mime, meta, statut)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$chemin, "document-$dossier.pdf", "Fuite $dossier {$this->suffixe}", "Type-$dossier-{$this->suffixe}",
                hash('sha256', $chemin), 1, 'application/pdf', '{}', 'a_controler']);
        $document = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO recherche_textes (cle, chemin, document_id, titre, type, contenu, signature)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([hash('sha256', $chemin), $chemin, $document, "Fuite $dossier {$this->suffixe}",
                "Type-$dossier-{$this->suffixe}", 'contenu synthetique', hash('sha256', $chemin)]);
        $absolu = $this->bac . '/fonds/' . $chemin;
        if (!is_dir(dirname($absolu)) && !mkdir(dirname($absolu), 0775, true) && !is_dir(dirname($absolu))) {
            self::fail('fonds de test : création du rangement impossible');
        }
        file_put_contents($absolu, "%PDF-1.4\n% fuite synthetique\n");
        file_put_contents($absolu . '.meta.json', '{"titre":"Fuite ' . $dossier . '","type":"Type-' . $dossier . '-' . $this->suffixe . '"}');

        return [$document, $chemin];
    }

    /** Partage interne direct vers le compte de test : le service de partage refuserait un document non lisible. */
    private function insererPartageInterne(int $document): void
    {
        $this->pdo->prepare("INSERT INTO document_collaboration (document_id, type, type_partage, cible_type, cible_id, auteur)"
            . " VALUES (?, 'partage', 'interne', 'compte', ?, 'test')")
            ->execute([$document, $this->compte]);
    }

    private function supprimerRecursif(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($chemin);
    }
}
