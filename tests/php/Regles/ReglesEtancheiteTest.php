<?php

declare(strict_types=1);

namespace Ged\Tests\Regles;

use Ged\Kernel;
use Ged\Securite\Droits;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\JournalAudit;
use Ged\Securite\RbacSchema;
use Ged\Securite\RegistreSessions;
use Ged\Securite\Schema;
use Ged\Socle\BaseYii;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

final class ReglesEtancheiteTest extends TestCase
{
    use SupportCorpus;

    private string|false $ancienDossier;
    private RequestHandlerInterface $app;
    private string $session;
    private int $compte;
    private int $partageVisible;
    private int $visible;
    private int $secret;

    protected function setUp(): void
    {
        $this->ancienDossier = getenv('SECURITE_DOSSIER');
        $this->setUpCorpus();
        putenv('SECURITE_DOSSIER=' . $this->racine);
        Schema::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        $droits = new DroitsDossiers($this->pdo);
        $code = bin2hex(random_bytes(6));
        $nom = "lecteur-$code@gedv2.test";
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$nom, password_hash($code, PASSWORD_DEFAULT), 'utilisateur']);
        $this->compte = $compte = (int) $this->pdo->lastInsertId();
        (new Droits($this->config, $this->pdo))->affecterRole('utilisateur', $compte);
        $groupe = $droits->creerGroupe("lecture-$code", 'utilisateur');
        $droits->ajouterCompteAuGroupe($compte, $groupe);
        mkdir($this->racine . '/fonds/.apercu', 0700, true);
        $journal = new JournalAudit($this->racine . '/audit.ndjson');
        foreach (['Public', 'Secret'] as $marque) {
            $dossier = "Dossier$marque$code";
            $chemin = "$dossier/Fichier$marque.pdf";
            $titre = "Inventaire Titre$marque";
            $texte = "Le rapport de la serre Orchidee contient Extrait$marque avec la liste des plantes du jardin.";
            $pdf = "%PDF-1.4\n% $texte\n";
            mkdir($this->racine . "/fonds/$dossier");
            file_put_contents($this->racine . "/fonds/$chemin", $pdf);
            file_put_contents($this->racine . "/fonds/$chemin.meta.json", json_encode(['titre' => $titre], JSON_THROW_ON_ERROR));
            $this->pdo->prepare('INSERT INTO documents (chemin_relatif, nom, titre, type, empreinte, taille, mime, meta, statut)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$chemin, basename($chemin), $titre, 'Rapport', hash('sha256', $pdf), strlen($pdf), 'application/pdf', '{}', 'a_controler']);
            $id = (int) $this->pdo->lastInsertId();
            file_put_contents($this->racine . "/fonds/.apercu/$id.vignette.png", "Vignette$marque");
            $this->pdo->prepare('INSERT INTO recherche_textes (cle, chemin, document_id, titre, type, contenu, signature)
                VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([hash('sha256', $chemin), $chemin, $id, $titre, 'Rapport', $texte, hash('sha256', $pdf)]);
            // Traces et partages antérieurs à la restriction de lecture.
            $this->pdo->prepare('INSERT INTO document_collaboration (document_id, type, type_partage, cible_type, cible_id, auteur)
                VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$id, 'partage', 'interne', 'compte', $compte, 'test']);
            if ($marque === 'Public') {
                $this->partageVisible = (int) $this->pdo->lastInsertId();
            }
            $journal->ajouter('document_depose', $nom, ['objet' => "document:$id", 'document' => $id, 'titre' => $titre, 'apres' => $titre]);
            $acl = $droits->assurerDossierPourChemin($chemin);
            self::assertNotNull($acl);
            if ($marque === 'Public') {
                $this->visible = $id;
                $droits->poserRegle($acl, $groupe, 'lire', true);
            } else {
                $this->secret = $id;
                self::assertFalse($droits->autorise($compte, $acl, 'lire'));
            }
        }
        $this->session = (new RegistreSessions($this->racine . '/sessions'))
            ->ouvrir($nom, $droits->permissionsPourCompte($compte), compte: $compte)['id'];
        $this->app = Kernel::creer(dirname(__DIR__, 3));
    }

    protected function tearDown(): void
    {
        putenv($this->ancienDossier === false ? 'SECURITE_DOSSIER' : 'SECURITE_DOSSIER=' . $this->ancienDossier);
        $this->tearDownCorpus();
    }

    private function verifier(string $url, string $temoin, int $statut = 200): string
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $url)
            ->withHeader('X-GED-Teste-Garde', '1')
            ->withCookieParams(['gedv2_session' => $this->session]);
        $reponse = $this->app->handle($requete);
        self::assertSame($statut, $reponse->getStatusCode(), $url . substr(strip_tags((string) $reponse->getBody()), -500));
        $corps = (string) $reponse->getBody();
        if ($temoin !== '') {
            self::assertStringContainsString($temoin, $corps, $url);
        }
        if (str_starts_with($url, '/tableau-de-bord')) {
            self::assertDoesNotMatchRegularExpression("~/(?:documents|document)/$this->secret\\b~", str_replace('\/', '/', $corps), $url);
        }
        self::assertDoesNotMatchRegularExpression("/document:$this->secret\\b/", $corps, $url);
        self::assertDoesNotMatchRegularExpression('/(?:Titre|Fichier|Extrait|Dossier|Vignette)Secret/i', $corps, $url);

        return $corps;
    }

    public function testR5_RevocationInterneVisibleDesLaRequeteSuivante(): void
    {
        $url = '/partages-avec-moi';
        $this->verifier($url, 'TitrePublic');
        (new \Ged\Socle\Collaboration($this->config))->revoquerPartageInterne($this->partageVisible, 'test');
        $page = $this->verifier($url, 'Partagés avec moi');
        self::assertStringNotContainsString('TitrePublic', $page);
        $this->verifier("/documents/$this->visible", 'TitrePublic');
    }

    public function testR1_ListeArbreEtPartages(): void
    {
        $this->verifier('/explorateur/liste?tri=date_desc', 'TitrePublic');
        $this->verifier('/explorateur/arbre', 'DossierPublic');
        $this->verifier('/explorateur/arbre-complet', 'DossierPublic');
        $this->verifier('/partages-avec-moi', 'TitrePublic');
    }

    public function testR1_FicheApercuMiniatureEtTelechargement(): void
    {
        foreach (['' => 'TitrePublic', '/apercu' => 'TitrePublic', '/apercu/fichier' => 'ExtraitPublic',
            '/miniature' => 'VignettePublic', '/fichier' => 'ExtraitPublic'] as $suffixe => $temoin) {
            $this->verifier("/documents/$this->visible$suffixe", $temoin);
            $this->verifier("/documents/$this->secret$suffixe", '', 403);
        }
    }

    public function testR1_RechercheTitreEtExtrait(): void
    {
        $this->verifier('/recherche?q=Inventaire', 'TitrePublic');
        $this->verifier('/recherche?q=Orchidee', 'ExtraitPublic');
    }

    public function testR1_AccueilEtJournaux(): void
    {
        $this->verifier("/documents/$this->secret/fichier", '', 403);
        $this->verifier('/journaux', '', 403);
        $this->verifier('/journaux/export.csv', '', 403);
        $this->verifier('/tableau-de-bord', 'tableau-de-bord');
        $this->verifier('/tableau-de-bord/widget/partages', 'TitrePublic');
        $this->verifier('/tableau-de-bord/widget/a-classer', 'TitrePublic');
        $this->verifier('/tableau-de-bord/widget/activite', "document:$this->visible");
    }

    public function testR1_JournauxAvecLectureRestreinte(): void
    {
        $droits = new Droits($this->config, $this->pdo);
        $role = 'audit-' . bin2hex(random_bytes(6));
        $droits->creerRole($role, 'Lecture du journal', ['application:administrer']);
        $droits->affecterRole($role, $this->compte);
        self::assertFalse($droits->estAdministrateur($this->compte));
        $journal = new JournalAudit($this->racine . '/audit.ndjson');
        $journal->ajouter('acces_refuse', 'test', ['objet' => "route:/documents/$this->secret/fichier"]);
        $journal->ajouter('document_modifie', 'test', ['document_id' => $this->secret, 'objet' => 'TitreSecret']);
        foreach (['/journaux', '/journaux/export.csv'] as $url) {
            $corps = $this->verifier($url, "document:$this->visible");
            self::assertStringContainsString('TitrePublic', $corps);
            self::assertDoesNotMatchRegularExpression("~/(?:documents|document)/$this->secret\\b~", $corps);
            if ($url === '/journaux') {
                self::assertStringContainsString('1 événement ·', $corps);
            } else {
                self::assertCount(2, explode("\n", trim($corps)));
            }
        }
    }
}
