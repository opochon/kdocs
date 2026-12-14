<?php

declare(strict_types=1);

namespace Ged\Tests\Regles;

use Ged\Explorateur\Acces;
use Ged\Kernel;
use Ged\Securite\Droits;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\RbacSchema;
use Ged\Securite\RegistreSessions;
use Ged\Securite\Schema;
use Ged\Socle\BaseYii;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

final class ReglesDroitsTest extends TestCase
{
    use SupportCorpus;

    private string|false $ancienDossier;
    private RequestHandlerInterface $app;
    private DroitsDossiers $acl;
    private Droits $droits;
    private int $compte;
    private int $groupe;
    private int $parent;
    private int $enfant;
    private string $chemin;
    private string $session;
    private string $url;

    protected function setUp(): void
    {
        $this->ancienDossier = getenv('SECURITE_DOSSIER');
        $this->setUpCorpus();
        putenv('SECURITE_DOSSIER=' . $this->racine);
        Schema::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        $this->acl = new DroitsDossiers($this->pdo);
        $this->droits = new Droits($this->config, $this->pdo);
        $parent = 'Archives' . bin2hex(random_bytes(6));
        $this->chemin = "$parent/Annexe";
        mkdir("$this->racine/fonds/$this->chemin", 0700, true);
        $piece = "$this->chemin/Plan.pdf";
        $pdf = "%PDF-1.4\n% PlanTemoin";
        file_put_contents("$this->racine/fonds/$piece", $pdf);
        file_put_contents("$this->racine/fonds/$piece.meta.json", '{"titre":"PlanTemoin"}');
        $this->pdo->prepare('INSERT INTO documents (chemin_relatif, nom, titre, empreinte, taille, mime, meta)
            VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$piece, 'Plan.pdf', 'PlanTemoin', hash('sha256', $pdf), strlen($pdf), 'application/pdf', '{}']);
        $this->url = '/documents/' . $this->pdo->lastInsertId() . '/fichier';
        $enfant = $this->acl->assurerDossierPourChemin($piece);
        $idParent = $this->acl->dossierPourChemin($parent);
        self::assertNotNull($enfant);
        self::assertNotNull($idParent);
        $this->enfant = $enfant;
        $this->parent = $idParent;
        $this->groupe = $this->acl->creerGroupe($parent, 'utilisateur');
        $this->app = Kernel::creer(dirname(__DIR__, 3));
    }

    protected function tearDown(): void
    {
        putenv($this->ancienDossier === false ? 'SECURITE_DOSSIER' : 'SECURITE_DOSSIER=' . $this->ancienDossier);
        $this->tearDownCorpus();
    }

    private function connecter(string $role = 'utilisateur'): void
    {
        $code = bin2hex(random_bytes(6));
        $nom = "lecture-$code@gedv2.test";
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$nom, password_hash($code, PASSWORD_DEFAULT), $role]);
        $this->compte = (int) $this->pdo->lastInsertId();
        $this->droits->affecterRole($role, $this->compte);
        $this->acl->ajouterCompteAuGroupe($this->compte, $this->groupe);
        $this->session = (new RegistreSessions($this->racine . '/sessions'))
            ->ouvrir($nom, $this->droits->permissionsPourCompte($this->compte), compte: $this->compte)['id'];
    }

    private function lire(string $url, int $statut = 200): string
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $url)
            ->withHeader('X-GED-Teste-Garde', '1')
            ->withCookieParams(['gedv2_session' => $this->session]);
        $reponse = $this->app->handle($requete);
        self::assertSame($statut, $reponse->getStatusCode(), $url);

        return (string) $reponse->getBody();
    }

    private function verifierLecture(bool $visible): void
    {
        $fichier = $this->lire($this->url, $visible ? 200 : 403);
        $liste = $this->lire('/explorateur/liste?tri=date_desc');
        foreach ([$fichier, $liste] as $corps) {
            self::assertSame($visible, str_contains($corps, 'PlanTemoin'));
        }
    }

    public function testR2_RetraitSansReconnexion(): void
    {
        $this->connecter();
        $this->acl->poserRegle($this->enfant, $this->groupe, 'lire', true);
        $this->verifierLecture(true);
        $this->acl->poserRegle($this->enfant, $this->groupe, 'lire', false);
        $this->verifierLecture(false);
    }

    public function testR2_RetraitDuGroupeSansReconnexion(): void
    {
        $this->connecter();
        $this->acl->poserRegle($this->enfant, $this->groupe, 'lire', true);
        $this->verifierLecture(true);
        $this->pdo->prepare('UPDATE securite_groupes_comptes SET actif = ? WHERE compte_id = ? AND groupe_id = ?')
            ->execute([0, $this->compte, $this->groupe]);
        $this->verifierLecture(false);
        $this->lire('/aide');
    }

    public function testR2_SuppressionRegleSansReconnexion(): void
    {
        $this->connecter();
        $autre = $this->acl->creerGroupe('SansMembre' . $this->compte, 'utilisateur');
        $this->acl->poserRegle($this->enfant, $this->groupe, 'lire', true);
        $this->verifierLecture(true);
        // Retirer la règle du groupe sans effacer la ligne ni poser de refus.
        $this->pdo->prepare('UPDATE securite_dossiers_droits SET groupe_id = ? WHERE dossier_id = ? AND groupe_id = ? AND action_code = ?')
            ->execute([$autre, $this->enfant, $this->groupe, 'lire']);
        $this->verifierLecture(false);
        $this->lire('/aide');
    }

    public function testR2_RetrogradationSansReconnexion(): void
    {
        $this->connecter('administrateur');
        $this->verifierLecture(true);
        $this->droits->manager()->revoke('administrateur', (string) $this->compte);
        $this->droits->affecterRole('utilisateur', $this->compte);
        $this->verifierLecture(false);
    }

    public function testR2_DesactivationSansReconnexion(): void
    {
        $this->connecter();
        $this->acl->poserRegle($this->enfant, $this->groupe, 'lire', true);
        $this->lire('/aide');
        $this->verifierLecture(true);
        $this->pdo->prepare('UPDATE comptes SET actif = ? WHERE id = ?')->execute([0, $this->compte]);
        $this->lire($this->url, 403);
        $this->lire('/aide', 403);
    }

    public function testR3_ArretPuisRetablissementConserveLeRefusManuel(): void
    {
        $this->connecter();
        $autre = $this->acl->creerGroupe('Second' . $this->compte, 'utilisateur');
        $this->acl->poserRegle($this->parent, $autre, 'lire', true);
        $acces = new Acces($this->config, administrateur: true);
        $acces->changer(['dossier' => $this->chemin, 'action' => 'arreter']);
        $this->acl->poserRegle($this->parent, $this->groupe, 'lire', true);
        self::assertTrue($this->acl->autorise($this->compte, $this->parent, 'lire'));
        $this->verifierLecture(false);
        $acces->changer(['dossier' => $this->chemin, 'action' => 'poser', 'groupe' => $autre,
            'niveau' => 'lire', 'autorise' => '0']);
        $acces->changer(['dossier' => $this->chemin, 'action' => 'retablir']);
        $this->verifierLecture(true);
        $this->acl->ajouterCompteAuGroupe($this->compte, $autre);
        $this->verifierLecture(false);
    }

    public function testR4_RefusPrioritaireSurHeritageEtAutorisationDeGroupe(): void
    {
        $this->connecter();
        $autre = $this->acl->creerGroupe('Refus' . $this->compte, 'utilisateur');
        $this->acl->ajouterCompteAuGroupe($this->compte, $autre);
        $this->acl->poserRegle($this->parent, $this->groupe, 'lire', true);
        $this->verifierLecture(true);
        $this->acl->poserRegle($this->enfant, $autre, 'lire', false);
        $this->verifierLecture(false);
        $this->acl->poserRegle($this->enfant, $this->groupe, 'lire', true);
        $this->verifierLecture(false);
    }
}
