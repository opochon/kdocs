<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\DroitsRoutes;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\Depot;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;

/**
 * Oracle du lot v3-depot-partout : le dépôt global.
 *
 * Ce qui est prouvé, sans navigateur :
 *   - la destination proposée par un écran (dossier, fiche, file d'ingestion) et son REFUS nommé
 *     quand le compte n'a pas le droit d'écrire dans le dossier visé ;
 *   - un fichier déposé dans un dossier RESTE dans ce dossier quand le classement complète ses
 *     métadonnées (aucun déplacement silencieux) ;
 *   - un doublon est refusé NOMMÉ, puis « Garder les deux » crée un second document sans écraser ;
 *   - les routes `/depot/contexte` et `POST /deposer` (mode JSON) refusent une requête sans session.
 */
final class DepotPartoutTest extends TestCase
{
    use SupportCorpus;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        \Ged\Securite\Schema::installer($this->pdo);
        \Ged\Ingestion\Schema::installer($this->pdo);
        \Ged\Recherche\Schema::installer($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    public function testContexteDossierRefuseSansDroitPuisAutoriseAvecRegle(): void
    {
        $chemin = 'Tests/Depot';
        $this->creerDossierFonds($chemin);
        $depot = new Depot($this->config);

        $refus = $depot->contexte(null, ['documents:deposer'], $chemin, 0);
        self::assertSame('dossier', $refus['type']);
        self::assertFalse($refus['autorise'], 'sans compte, un dossier n’est jamais autorisé');
        self::assertStringContainsString($chemin, $refus['cause']);

        $suffixe = bin2hex(random_bytes(4));
        $compte = $this->creerCompte('depot-partout-' . $suffixe . '@gedv2.test', 'contributeur');
        $droits = new DroitsDossiers($this->pdo);
        $groupe = $droits->creerGroupe('depot-partout-groupe-' . $suffixe, 'contributeur');
        $droits->ajouterCompteAuGroupe($compte, $groupe);
        $dossier = 770001;
        $droits->poserDossier($dossier, null, $chemin);
        foreach (['lire', 'deposer', 'modifier'] as $niveau) {
            $droits->poserRegle($dossier, $groupe, $niveau, true);
        }

        $autorise = $depot->contexte($compte, ['documents:deposer'], $chemin, 0);
        self::assertTrue($autorise['autorise'], 'le droit « modifier » du dossier ouvre le dépôt');
        self::assertSame('', $autorise['cause']);
        self::assertStringContainsString($chemin, $autorise['libelle']);
    }

    public function testContexteFicheProposeUneNouvelleVersionDuBonDocument(): void
    {
        $id = (new DepotFichiers($this->config))->deposer($this->pieceADeposer('fiche.pdf', "%PDF-1.4 fiche\n"), [
            'titre' => 'Fiche à versionner', 'type' => 'Facture', 'statut' => 'valide',
        ]);
        $depot = new Depot($this->config);

        $contexte = $depot->contexte(null, ['documents:modifier'], '', $id);
        self::assertSame('version', $contexte['type']);
        self::assertTrue($contexte['autorise']);
        self::assertSame($id, $contexte['document']['id'] ?? null);
        self::assertStringContainsString('Fiche à versionner', $contexte['libelle']);

        $sansDroit = $depot->contexte(null, ['documents:lire'], '', $id);
        self::assertFalse($sansDroit['autorise'], 'sans « documents:modifier », aucune version');
        self::assertStringContainsString('documents:modifier', $sansDroit['cause']);
    }

    public function testUnFichierDeposeDansUnDossierYRestApresLeClassement(): void
    {
        $chemin = 'Tests/DossierChoisi';
        $this->creerDossierFonds($chemin);
        $depot = new Depot($this->config);
        $source = $this->pieceADeposer('Facture_Fournisseur.pdf', "%PDF-1.4 contenu facture\n");

        $resultats = $depot->recevoirGlobal(
            [new UploadedFile($source, 'Facture_Fournisseur.pdf', 'application/pdf', (int) filesize($source))],
            'test', null, ['*'], 'dossier', $chemin, 'refuser',
        );
        self::assertCount(1, $resultats);
        self::assertSame('recu', $resultats[0]['statut']);
        $id = (int) ($resultats[0]['document']['id'] ?? 0);
        self::assertGreaterThan(0, $id);

        $fonds = new DepotFichiers($this->config);
        $avant = (string) ($fonds->fiche($id)['chemin_relatif'] ?? '');
        self::assertStringStartsWith($chemin . '/', $avant, 'le fichier est DANS le dossier choisi');

        // Le classement remplit les métadonnées ; le dossier choisi ne doit PAS être recalculé.
        $fonds->mettreAJour($id, [
            'type' => 'Facture', 'date' => '2026-01-15', 'emetteur' => 'Fournisseur Fictif SA', 'statut' => 'valide',
        ], 'test');

        $apres = (string) ($fonds->fiche($id)['chemin_relatif'] ?? '');
        self::assertSame($avant, $apres, 'le classement ne déplace pas un fichier déposé dans un dossier choisi');
    }

    public function testUnDoublonEstRefuseNommePuisGarderLesDeuxCreeUnSecondDocument(): void
    {
        $chemin = 'Tests/Doublons';
        $this->creerDossierFonds($chemin);
        $depot = new Depot($this->config);
        $contenu = "%PDF-1.4 doublon\n";

        $premier = $this->envoyer($depot, $chemin, 'Doublon.pdf', $contenu, 'refuser');
        self::assertSame('recu', $premier['statut']);
        $idPremier = (int) ($premier['document']['id'] ?? 0);

        $second = $this->envoyer($depot, $chemin, 'Doublon.pdf', $contenu, 'refuser');
        self::assertSame('doublon', $second['statut'], 'un doublon n’est jamais déposé en silence');
        self::assertSame($idPremier, $second['document']['id'] ?? null, 'le doublon nomme le document existant');

        $garde = $this->envoyer($depot, $chemin, 'Doublon.pdf', $contenu, 'garder');
        self::assertSame('recu', $garde['statut']);
        $idSecond = (int) ($garde['document']['id'] ?? 0);
        self::assertGreaterThan(0, $idSecond);
        self::assertNotSame($idPremier, $idSecond, '« Garder les deux » crée un second document');

        $fonds = new DepotFichiers($this->config);
        self::assertNotNull($fonds->fiche($idPremier), 'l’ancien document reste intact');
        self::assertNotNull($fonds->fiche($idSecond));
        self::assertNotEmpty($this->versions((string) $fonds->fiche($idPremier)['chemin_relatif']));
        self::assertNotEmpty($this->versions((string) $fonds->fiche($idSecond)['chemin_relatif']));
    }

    public function testLaRouteDeContexteEstDeclareeEtRefuseSansSession(): void
    {
        self::assertSame('documents:lire', DroitsRoutes::permissionPour('GET', '/depot/contexte'));

        // La garde est contournée comme dans les oracles CLI : le HANDLER doit refuser lui-même.
        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/depot/contexte?dossier=Tests/Depot'),
        );
        self::assertSame(403, $reponse->getStatusCode());
        $corps = (string) $reponse->getBody();
        self::assertStringContainsString('session requise', $corps, 'le refus est nommé');
        self::assertStringNotContainsString('SQLSTATE', $corps);
    }

    public function testLaRouteDeposerEnJsonRefuseSansSession(): void
    {
        $requete = (new ServerRequestFactory())->createServerRequest('POST', '/deposer')
            ->withHeader('X-Ged-Reponse', 'json')
            ->withHeader('Accept', 'application/json');
        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle($requete);

        self::assertSame(403, $reponse->getStatusCode());
        $corps = (string) $reponse->getBody();
        self::assertStringContainsString('session requise', $corps);
        self::assertStringContainsString('POST /deposer', $corps, 'l’étape est nommée');
    }

    /** @return array<string, mixed> */
    private function envoyer(Depot $depot, string $dossier, string $nom, string $contenu, string $doublon): array
    {
        $source = $this->pieceADeposer(bin2hex(random_bytes(4)) . '-' . $nom, $contenu);

        return $depot->recevoirGlobal(
            [new UploadedFile($source, $nom, 'application/pdf', (int) filesize($source))],
            'test', null, ['*'], 'dossier', $dossier, $doublon,
        )[0] ?? [];
    }

    private function creerDossierFonds(string $chemin): void
    {
        $absolu = rtrim(str_replace('\\', '/', $this->config->chemin('STORAGE_ROOT', 'storage/documents')), '/') . '/' . $chemin;
        if (!is_dir($absolu) && !mkdir($absolu, 0775, true) && !is_dir($absolu)) {
            self::fail('dossier de test non créé : ' . $absolu);
        }
    }

    private function creerCompte(string $identifiant, string $role): int
    {
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash('MotDePasse-Test-2026!', PASSWORD_DEFAULT), $role]);

        return (int) $this->pdo->lastInsertId();
    }
}
