<?php

declare(strict_types=1);

namespace Ged\Tests\Regles;

use Ged\Annuaire\Annuaire;
use Ged\Annuaire\Configuration;
use Ged\Annuaire\SynchronisationGroupes;
use Ged\Explorateur\Arbre;
use Ged\Kernel;
use Ged\Permissions\Regles;
use Ged\Securite\Authentification;
use Ged\Securite\Droits;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\RbacSchema;
use Ged\Securite\DroitsRoutes;
use Ged\Securite\JournalAudit;
use Ged\Securite\RegistreSessions;
use Ged\Securite\Schema;
use Ged\Socle\AccesFichiers;
use Ged\Socle\BaseYii;
use Ged\Socle\Nomenclature;
use Ged\Socle\Registre;
use Ged\Tests\Annuaire\ClientLdapFactice;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

final class ReglesSecuriteTest extends TestCase
{
    use SupportCorpus;

    private string|false $ancien;
    private RegistreSessions $sessions;
    private \Slim\App $app;
    private DroitsDossiers $acl;
    private string $code;

    protected function setUp(): void
    {
        $this->ancien = getenv('SECURITE_DOSSIER');
        $this->setUpCorpus();
        putenv('SECURITE_DOSSIER=' . $this->racine);
        Registre::oublier();
        Schema::installer($this->pdo);
        $this->code = 'rc' . bin2hex(random_bytes(5));
        $this->acl = new DroitsDossiers($this->pdo);
        $this->sessions = new RegistreSessions($this->racine . '/sessions');
        $this->app = Kernel::creer(dirname(__DIR__, 3));
    }

    protected function tearDown(): void
    {
        AccesFichiers::oublier();
        Registre::oublier();
        putenv($this->ancien === false ? 'SECURITE_DOSSIER' : 'SECURITE_DOSSIER=' . $this->ancien);
        $this->tearDownCorpus();
    }

    public function testR7_DossierIllisibleVisibleEtVerrouille(): void
    {
        $chemin = $this->racine . '/fonds';
        mkdir("$chemin/Prive", 0700, true);
        mkdir("$chemin/Public", 0700);
        AccesFichiers::simuler("$chemin/Prive", false);
        $arbre = (new Arbre($this->config, null, true))->enfants('');
        $etat = array_column($arbre['enfants'], 'verrouille', 'chemin');
        self::assertTrue($etat['Prive']);
        self::assertFalse($etat['Public']);
        self::assertStringContainsString('Accès réservé', AccesFichiers::etat("$chemin/Prive")['message']);
    }

    public function testR7_LeRoleDuGroupeAdNeDevientPasUnRolePermanentDuCompte(): void
    {
        RbacSchema::installer(BaseYii::connexion($this->config));
        $config = new Configuration($this->config);
        $config->enregistrer([
            'actif' => true, 'serveur' => 'ldaps://dc.gedtest.lan:636', 'base_dn' => 'DC=GEDTEST,DC=LAN',
            'correspondances' => [['ad' => 'Direction', 'ged' => $this->code]],
        ]);
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role, source) VALUES (?, ?, ?, ?)')
            ->execute([$this->code . '@gedv2.test', '!', 'utilisateur', 'annuaire']);
        $id = (int) $this->pdo->lastInsertId();
        $droits = new Droits($this->config, $this->pdo);
        $droits->affecterRole('utilisateur', $id);
        $this->acl->creerGroupe($this->code, 'administrateur');
        self::assertFalse($droits->estAdministrateur($id));
        (new SynchronisationGroupes($this->pdo, $config, $droits))->synchroniser($id, ['Direction']);
        self::assertTrue($droits->estAdministrateur($id));
        self::assertTrue($droits->autoriseCompte($id, 'application:administrer'));
        self::assertContains('*', $droits->permissionsPourCompte($id));
        $config->enregistrer(['actif' => false]);
        self::assertFalse($droits->estAdministrateur($id));
        self::assertFalse($droits->autoriseCompte($id, 'application:administrer'));
        self::assertNotContains('*', $droits->permissionsPourCompte($id));
        self::assertTrue($droits->autoriseCompte($id, 'documents:lire'));
    }

    public function testR7_UneCorrespondanceAdNeRemplacePasUneAppartenanceLocale(): void
    {
        $config = new Configuration($this->config);
        $config->enregistrer([
            'actif' => true, 'serveur' => 'ldaps://dc.gedtest.lan:636', 'base_dn' => 'DC=GEDTEST,DC=LAN',
            'correspondances' => [['ad' => 'Equipe', 'ged' => $this->code]],
        ]);
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$this->code . '@gedv2.test', '!', 'utilisateur']);
        $id = (int) $this->pdo->lastInsertId();
        $groupe = $this->acl->creerGroupe($this->code, 'utilisateur');
        $this->acl->ajouterCompteAuGroupe($id, $groupe);
        $dossier = $this->acl->assurerDossierPourChemin($this->code . '/a.txt');
        self::assertNotNull($dossier);
        $this->acl->poserRegle($dossier, $groupe, 'lire', true);
        self::assertTrue($this->acl->autorise($id, $dossier, 'lire'));
        (new SynchronisationGroupes($this->pdo, $config))->synchroniser($id, ['Equipe']);
        $config->enregistrer(['actif' => false]);
        self::assertTrue($this->acl->autorise($id, $dossier, 'lire'));
    }

    public function testR7_GroupeImbriquePuisDesactivationConserveSeulementLesDroitsGed(): void
    {
        $config = new Configuration($this->config);
        $config->enregistrer([
            'actif' => true, 'serveur' => 'ldaps://dc.gedtest.lan:636', 'base_dn' => 'DC=GEDTEST,DC=LAN',
            'compte_service' => 'svc-ged@GEDTEST.LAN', 'secret' => 'Svc-Ged-2026!',
            'correspondances' => [['ad' => 'Direction', 'ged' => $this->code]],
        ]);
        $dn = 'CN=alice,CN=Users,DC=GEDTEST,DC=LAN';
        $client = new ClientLdapFactice([
            'alice' => ['mdp' => 'essai', 'dn' => $dn, 'sam' => 'alice', 'uac' => 512, 'groupes' => []],
        ], [$dn => ['Equipe', 'Direction']]);
        $ad = new Annuaire($config, $client);
        $profil = $ad->authentifier('alice@GEDTEST.LAN', 'essai');
        self::assertNotNull($profil);
        self::assertStringContainsString('member:1.2.840.113556.1.4.1941:=', implode(' ', array_column($client->recherches, 'filtre')));

        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$this->code . '@gedv2.test', '!', 'utilisateur']);
        $id = (int) $this->pdo->lastInsertId();
        $groupe = $this->acl->creerGroupe($this->code, 'utilisateur');
        $local = $this->acl->creerGroupe($this->code . 'local', 'utilisateur');
        $this->acl->ajouterCompteAuGroupe($id, $local);
        $adSeul = $this->acl->assurerDossierPourChemin($this->code . '/a.txt');
        $ged = $this->acl->assurerDossierPourChemin($this->code . 'local/b.txt');
        self::assertNotNull($adSeul);
        self::assertNotNull($ged);
        $this->acl->poserRegle($adSeul, $groupe, 'lire', true);
        $this->acl->poserRegle($ged, $local, 'lire', true);
        self::assertFalse($this->acl->autorise($id, $adSeul, 'lire'));
        (new SynchronisationGroupes($this->pdo, $config))->synchroniser($id, $profil['groupes']);
        self::assertTrue($this->acl->autorise($id, $adSeul, 'lire'));
        self::assertTrue($this->acl->lisibles($id)[$this->code]);
        $config->enregistrer(['actif' => false]);
        self::assertNull($ad->authentifier('alice@GEDTEST.LAN', 'essai'));
        self::assertSame(1, $client->recherchesGroupes);
        self::assertFalse($this->acl->autorise($id, $adSeul, 'lire'));
        self::assertFalse($this->acl->lisibles($id)[$this->code] ?? false);
        self::assertTrue($this->acl->autorise($id, $ged, 'lire'));
    }

    public function testR7_LAnnuaireInjoignableNAEmpechePasUnUtilisateurConnuDeTravailler(): void
    {
        RbacSchema::installer(BaseYii::connexion($this->config));
        $sam = $this->code;
        $config = new Configuration($this->config);
        $config->enregistrer([
            'actif' => true, 'serveur' => 'ldaps://dc.gedtest.lan:636', 'base_dn' => 'DC=GEDTEST,DC=LAN',
            'compte_service' => 'svc-ged@GEDTEST.LAN', 'secret' => 'Svc-Ged-2026!',
            'verifier_certificat' => false,
            'correspondances' => [['ad' => 'GG-GED-Direction', 'ged' => $this->code]],
        ]);
        $dn = 'CN=' . $sam . ',CN=Users,DC=GEDTEST,DC=LAN';
        $client = new ClientLdapFactice([
            $sam => ['mdp' => 'Alice-2026!', 'dn' => $dn, 'sam' => $sam, 'uac' => 512, 'groupes' => []],
        ], [$dn => ['GG-GED-Direction']]);
        $this->acl->creerGroupe($this->code, 'manager');
        $authentification = new Authentification(
            $this->config,
            $this->pdo,
            new Droits($this->config, $this->pdo),
            new Annuaire($config, $client),
        );

        $identifiant = $sam . '@GEDTEST.LAN';
        $enLigne = $authentification->verifier($identifiant, 'Alice-2026!');
        try {
            self::assertNotNull($enLigne);
            self::assertContains('sources:consulter', $this->acl->permissionsPourCompte((int) $enLigne['id']));

            // Panne de l'AD : l'utilisateur déjà connu entre par le vérificateur de secours et garde
            // ses droits (rôle du groupe AD et accès aux sources).
            $client->injoignable = true;
            $secours = $authentification->verifier($identifiant, 'Alice-2026!');

            self::assertNotNull($secours, 'l’AD injoignable n’empêche pas un utilisateur connu de travailler');
            self::assertTrue($authentification->enModeSecours());
            self::assertSame((int) $enLigne['id'], (int) $secours['id']);
            self::assertContains('sources:consulter', $this->acl->permissionsPourCompte((int) $secours['id']));
            self::assertContains('documents:traiter', $this->acl->permissionsPourCompte((int) $secours['id']));
        } finally {
            if ($enLigne !== null) {
                $id = (int) $enLigne['id'];
                $this->pdo->prepare('DELETE FROM securite_groupes_comptes WHERE compte_id = ?')->execute([$id]);
                $this->pdo->prepare('DELETE FROM yii_rbac_assignment WHERE user_id = ?')->execute([(string) $id]);
                $this->pdo->prepare('DELETE FROM comptes WHERE id = ?')->execute([$id]);
            }
        }
    }

    public function testR7_UnEnTeteRemoteUserForgeNAuthentifiePersonne(): void
    {
        $forgees = [
            ['REMOTE_USER' => 'alice@GEDTEST.LAN'],
            ['REMOTE_USER' => 'alice@GEDTEST.LAN', 'X-Remote-User' => 'alice@GEDTEST.LAN', 'GED_SSO_MODULE' => 'auth_gssapi'],
        ];
        foreach ($forgees as $enTetes) {
            $requete = (new ServerRequestFactory())->createServerRequest('GET', '/connexion/sso')
                ->withHeader('X-GED-Teste-Garde', '1');
            foreach ($enTetes as $nom => $valeur) {
                $requete = $requete->withHeader($nom, $valeur);
            }
            $reponse = $this->app->handle($requete);
            self::assertSame(204, $reponse->getStatusCode());
            self::assertStringNotContainsString('gedv2_session=', $reponse->getHeaderLine('Set-Cookie'));
            self::assertStringNotContainsString('Set-Cookie', $reponse->getHeaderLine('Set-Cookie'));

            // Aucune session n'a été ouverte : la page protégée renvoie vers la connexion.
            $protegee = $this->app->handle(
                (new ServerRequestFactory())->createServerRequest('GET', '/a-traiter')
                    ->withHeader('X-GED-Teste-Garde', '1')
                    ->withHeader('REMOTE_USER', 'alice@GEDTEST.LAN')
                    ->withHeader('GED_SSO_MODULE', 'auth_gssapi'),
            );
            self::assertSame(303, $protegee->getStatusCode());
            self::assertStringStartsWith('/connexion?', $protegee->getHeaderLine('Location'));
        }
        $audit = (string) @file_get_contents($this->racine . '/audit.ndjson');
        self::assertStringContainsString('sans le module GSSAPI', $audit);
    }

    /** @param array<string,string> $corps */
    private function poster(string $url, string $id, string $csrf = '', array $corps = []): ResponseInterface
    {
        return $this->app->handle((new ServerRequestFactory())->createServerRequest('POST', $url)
            ->withHeader('X-GED-Teste-Garde', '1')->withHeader('X-CSRF-Token', $csrf)
            ->withCookieParams(['gedv2_session' => $id])->withParsedBody($corps));
    }

    public function testR8_RefusEtChangementsDePermissionEnAjoutSeul(): void
    {
        (new Nomenclature($this->config))->assurer();
        $url = '/permissions/regles';
        $fichier = $this->racine . '/audit.ndjson';
        $lecteur = $this->sessions->ouvrir('lecteur', []);
        $admin = $this->sessions->ouvrir('responsable', ['*']);
        self::assertSame(403, $this->poster($url, $lecteur['id'], $lecteur['csrf'])->getStatusCode());
        self::assertSame(403, $this->poster($url, $admin['id'])->getStatusCode());
        $avant = (string) file_get_contents($fichier);
        $groupe = $this->acl->creerGroupe($this->code, 'utilisateur');
        $corps = ['nom' => 'Lecture', 'classe' => 'Facture', 'voir' => '1', 'groupe' => (string) $groupe];
        self::assertSame(303, $this->poster($url, $admin['id'], $admin['csrf'], $corps)->getStatusCode());
        $regles = new Regles($this->config);
        $id = $regles->actives()[0]['id'];
        foreach (['0', '1'] as $actif) {
            $csrf = $this->sessions->lire($admin['id'])['csrf'];
            self::assertSame(303, $this->poster("$url/$id/basculer", $admin['id'], $csrf, ['actif' => $actif])->getStatusCode());
            self::assertSame($actif === '1', $regles->parId($id)['actif']);
        }
        self::assertStringStartsWith($avant, (string) file_get_contents($fichier));
        $lignes = file($fichier, FILE_IGNORE_NEW_LINES);
        self::assertCount(5, $lignes);
        foreach ($lignes as $i => $ligne) {
            $entree = json_decode($ligne, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($i === 0 ? '' : hash('sha256', $lignes[$i - 1]), $entree['precedent']);
            self::assertSame($i === 0 ? 'lecteur' : 'responsable', $entree['utilisateur']);
            if ($i < 2) {
                self::assertSame('refus', $entree['action']);
                self::assertSame($url, $entree['contexte']['chemin']);
                self::assertStringContainsString($i === 0 ? 'permission' : 'CSRF', $entree['contexte']['cause']);
            } else {
                self::assertSame('changement_droit', $entree['action']);
                self::assertSame("regle:$id", $entree['contexte']['cible']);
                self::assertSame($i !== 3, $entree['contexte']['accordee']);
            }
        }
        self::assertEqualsCanonicalizing(['__construct', 'ajouter', 'changementDroit'], get_class_methods(JournalAudit::class));
    }

    /** @return array<string, int|string> */
    private function empreintesTables(): array
    {
        $tables = $this->pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN);
        // Identifiants issus du catalogue MariaDB, non paramétrables.
        $noms = array_map(static fn (string $nom): string => '`' . str_replace('`', '``', $nom) . '`', $tables);
        $etat = $this->pdo->query('CHECKSUM TABLE ' . implode(', ', $noms) . ' EXTENDED')->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertCount(count($tables), $etat);
        self::assertNotContains(null, $etat);

        return $etat;
    }

    public function testR9_AucuneRouteGetNeModifieLesTables(): void
    {
        $session = $this->sessions->ouvrir('responsable', ['*']);
        $depot = new \Ged\Socle\DepotFichiers($this->config);
        $id = $depot->deposer($this->pieceADeposer('Lecture.pdf', '%PDF-lecture'), []);
        $lien = (new \Ged\Socle\Collaboration($this->config))->partagerExterne($id, 'responsable', '2099-01-01');
        $valeurs = ['jeton' => $lien['jeton'], 'widget' => 'favoris',
            'section' => 'general', 'type' => 'google', 'nom' => 'piece.pdf', 'numero' => '1', 'conflit' => 'abc'];
        // Un secret illisible doit produire une erreur sans déconnecter la source en GET.
        \Ged\SourcesDistantes\Schema::installer($this->pdo);
        $this->pdo->prepare('INSERT INTO sources_distantes (type, libelle, compte, drive_id, racine_id, etat, secret_chiffre)
            VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute(['onedrive', $this->code, '', $this->code, 'root', 'connecte', 'illisible']);
        $this->pdo->prepare('INSERT INTO sources_elements (source_id, element_id, nom, chemin, mime, taille, empreinte, lien)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->pdo->lastInsertId(), 'e1', 'Lecture.pdf', 'Lecture.pdf', 'application/pdf', 12, '', '']);
        $element = $this->pdo->lastInsertId();
        $avant = $this->empreintesTables();
        self::assertArrayHasKey('gedv2_test.documents', $avant);
        $ecarts = [];
        $statuts = [];
        foreach ($this->app->getRouteCollector()->getRoutes() as $route) {
            if (!in_array('GET', $route->getMethods(), true)) {
                continue;
            }
            $valeurs['id'] = str_starts_with($route->getPattern(), '/sources-distantes/elements/') ? $element : (string) $id;
            $url = (string) preg_replace_callback('/\{(\w+)[^}]*\}/', static fn ($m) => $valeurs[$m[1]], $route->getPattern());
            $requete = (new ServerRequestFactory())->createServerRequest('GET', $url)
                ->withHeader('X-GED-Teste-Garde', '1')
                ->withCookieParams(['gedv2_session' => $session['id']]);
            $statuts[$url] = $this->app->handle($requete)->getStatusCode();
            $apres = $this->empreintesTables();
            if ($avant != $apres) {
                $ecarts[$url] = array_keys(array_diff_assoc($avant, $apres) + array_diff_assoc($apres, $avant));
            }
            $avant = $apres;
        }
        self::assertSame([], $ecarts);
        self::assertSame(200, $statuts['/partages-avec-moi']);
        self::assertSame(200, $statuts["/documents/$id"]);
        self::assertSame(200, $statuts['/partages/' . $lien['jeton'] . '/fichier']);
        self::assertSame(502, $statuts["/sources-distantes/elements/$element/contenu"]);
    }

    public function testR9_ChaqueMutationSousSessionExigeLeCsrf(): void
    {
        $session = $this->sessions->ouvrir('responsable', ['*']);
        foreach (DroitsRoutes::declarees() as $route => $permission) {
            [$methode, $modele] = explode(' ', $route, 2);
            if (in_array($methode, ['GET', 'HEAD', 'OPTIONS'], true) || str_starts_with($permission, 'publique:api-')) {
                continue;
            }
            if ($modele === '/installation') {
                continue; // Assistant avant installation, sans session GED.
            }
            $url = (string) preg_replace('/\{[^}]+\}/', '1', $modele);
            $requete = (new ServerRequestFactory())->createServerRequest($methode, $url)
                ->withHeader('X-GED-Teste-Garde', '1')
                ->withCookieParams(['gedv2_session' => $session['id']]);
            $reponse = $this->app->handle($requete);
            self::assertSame(403, $reponse->getStatusCode(), $route);
            self::assertStringContainsString('jeton CSRF', (string) $reponse->getBody(), $route);
        }
    }

    public function testR9_SessionExpireeJetonEtrangerEtRejeu(): void
    {
        $url = '/deconnexion';
        $a = $this->sessions->ouvrir('a', ['*']);
        $b = $this->sessions->ouvrir('b', ['*']);
        $expiree = $this->sessions->ouvrir('a', ['*'], 1000);
        $refus = $this->poster($url, $expiree['id'], $expiree['csrf']);
        self::assertStringStartsWith('/connexion?', $refus->getHeaderLine('Location'));
        foreach (['', $b['csrf']] as $jeton) {
            self::assertSame(403, $this->poster($url, $a['id'], $jeton)->getStatusCode());
            self::assertNotNull($this->sessions->lire($a['id']));
        }
        self::assertSame(400, $this->poster('/permissions/regles', $a['id'], $a['csrf'])->getStatusCode());
        self::assertSame(403, $this->poster($url, $a['id'], $a['csrf'])->getStatusCode());
        $nouveau = $this->sessions->lire($a['id'])['csrf'];
        self::assertSame(303, $this->poster($url, $a['id'], $nouveau)->getStatusCode());
        self::assertNull($this->sessions->lire($a['id']));
        self::assertNotNull($this->sessions->lire($b['id']));
    }
}
