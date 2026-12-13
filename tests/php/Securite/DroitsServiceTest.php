<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Config;
use Ged\Securite\Authentification;
use Ged\Securite\Droits;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\GardeCentrale;
use Ged\Securite\JournalAudit;
use Ged\Securite\MigrationDroits;
use Ged\Securite\RbacSchema;
use Ged\Securite\RegistreSessions;
use Ged\Securite\Schema;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use Ged\Ui\Vue;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du point 5 du lot socle-Yii3 : la décision centrale (GardeCentrale et liste de session)
 * interroge `Ged\Securite\Droits`, qui s'appuie sur `Yiisoft\Rbac\Manager::userHasPermission` ; le
 * drapeau `DROITS_MOTEUR=ancien` rend le comportement historique sans redéploiement.
 */
#[Group('lent')]
final class DroitsServiceTest extends TestCase
{
    private \PDO $pdo;
    private Config $config;
    private string $suffixe;
    /** @var array<string, int> */
    private array $comptes = [];

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'base de test uniquement');
        \Ged\Base::assurerBase($this->config);
        $this->pdo = \Ged\Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        Schema::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        $this->pdo->exec('DELETE FROM yii_rbac_assignment');
        $this->pdo->exec('DELETE FROM yii_rbac_item_child');
        $this->pdo->exec('DELETE FROM yii_rbac_item');
        $this->pdo->exec('DELETE FROM securite_groupes_comptes');
        $this->pdo->exec('DELETE FROM securite_groupes');
        $this->pdo->exec('DELETE FROM comptes');
        $this->suffixe = bin2hex(random_bytes(5));
        $this->poserJeuSynthetique();
        (new MigrationDroits($this->config, $this->pdo))->migrer('test-droits');
    }

    protected function tearDown(): void
    {
        putenv('DROITS_MOTEUR');
        $this->pdo->exec('DELETE FROM yii_rbac_assignment');
        $this->pdo->exec('DELETE FROM yii_rbac_item_child');
        $this->pdo->exec('DELETE FROM yii_rbac_item');
        $this->pdo->exec('DELETE FROM securite_groupes_comptes');
        $this->pdo->exec('DELETE FROM securite_groupes');
        $this->pdo->exec("DELETE FROM comptes WHERE identifiant LIKE '%" . $this->suffixe . "%'");
        Schema::installer($this->pdo);
        BaseYii::oublier();
    }

    public function testLaDecisionParDefautVientDeRbacEtRefuseUnCompteDesactive(): void
    {
        $droits = new Droits($this->config, $this->pdo);

        self::assertSame(Droits::MOTEUR_RBAC, $droits->moteur());
        self::assertTrue($droits->autoriseCompte($this->comptes['admin'], 'application:administrer'));
        self::assertTrue($droits->autoriseCompte($this->comptes['simple'], 'documents:lire'));
        self::assertFalse($droits->autoriseCompte($this->comptes['simple'], 'application:administrer'));
        self::assertTrue($droits->autoriseCompte($this->comptes['simple'], 'publique:sante'));
        self::assertFalse($droits->autoriseCompte($this->comptes['desactive'], 'documents:lire'),
            'un compte désactivé ne passe pas, même avec le rôle');
    }

    public function testLeDrapeauAncienRendLeComportementHistoriqueSansRbac(): void
    {
        $this->pdo->exec('DELETE FROM yii_rbac_assignment');
        $this->pdo->exec('DELETE FROM yii_rbac_item_child');
        $this->pdo->exec('DELETE FROM yii_rbac_item');
        putenv('DROITS_MOTEUR=ancien');
        $droits = new Droits($this->config, $this->pdo);

        self::assertSame(Droits::MOTEUR_ANCIEN, $droits->moteur());
        self::assertTrue($droits->autoriseCompte($this->comptes['simple'], 'documents:lire'));
        self::assertFalse($droits->autoriseCompte($this->comptes['simple'], 'application:administrer'));
        self::assertTrue($droits->autoriseCompte($this->comptes['admin'], 'application:administrer'),
            'l’ancien joker reste actif dans l’ancien moteur seulement');
        self::assertContains('*', $droits->permissionsPourCompte($this->comptes['admin']));
        self::assertNotContains('*', $droits->permissionsPourCompte($this->comptes['simple']));
    }

    public function testLaListeDeSessionVientDuManagerEtGardeLeMarqueurAdministrateur(): void
    {
        $droits = new Droits($this->config, $this->pdo);

        $admin = $droits->permissionsPourCompte($this->comptes['admin']);
        self::assertContains('*', $admin);
        self::assertContains('application:administrer', $admin);

        $simple = $droits->permissionsPourCompte($this->comptes['simple']);
        self::assertContains('documents:lire', $simple);
        self::assertNotContains('application:administrer', $simple);
        self::assertNotContains('*', $simple);
    }

    public function testLaGardeCentraleInterrogeLeServiceDeDroits(): void
    {
        $sessions = new RegistreSessions(sys_get_temp_dir() . '/gedv2-droits-' . $this->suffixe . '/sessions');
        $audit = new JournalAudit(sys_get_temp_dir() . '/gedv2-droits-' . $this->suffixe . '/audit.ndjson');
        $droits = new Droits($this->config, $this->pdo);
        $garde = new GardeCentrale($sessions, $audit, new Vue(dirname(__DIR__, 3) . '/templates'),
            new DroitsDossiers($this->pdo), null, $droits);

        $sessionAdmin = $sessions->ouvrir('admin-' . $this->suffixe, $droits->permissionsPourCompte($this->comptes['admin']),
            null, $this->comptes['admin']);
        $sessionSimple = $sessions->ouvrir('simple-' . $this->suffixe, $droits->permissionsPourCompte($this->comptes['simple']),
            null, $this->comptes['simple']);

        self::assertSame(200, $garde->process($this->requete($sessionAdmin['id']), $this->gestionnaire())->getStatusCode());
        self::assertSame(403, $garde->process($this->requete($sessionSimple['id']), $this->gestionnaire())->getStatusCode(),
            'le rôle simple n’administre pas, même si sa session ne porte pas la permission');
    }

    /**
     * Constat du juge : un administrateur rétrogradé gardait ses droits jusqu'à sa reconnexion, car
     * la garde lisait le `*` de la SESSION. La décision relit maintenant le rôle courant : la même
     * session, sans reconnexion, est refusée dès la requête suivante.
     */
    public function testUnAdministrateurRetrogradePerdLAccesSansReconnexion(): void
    {
        $chemin = 'secret-' . $this->suffixe . '/piece.pdf';
        $this->pdo->prepare('INSERT INTO documents (chemin_relatif, nom, titre, empreinte, taille, mime, meta)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$chemin, 'piece.pdf', 'Pièce synthétique', str_repeat('a', 64), 1, 'application/pdf', '{}']);
        $document = (int) $this->pdo->lastInsertId();

        $sessions = new RegistreSessions(sys_get_temp_dir() . '/gedv2-droits-' . $this->suffixe . '/sessions');
        $audit = new JournalAudit(sys_get_temp_dir() . '/gedv2-droits-' . $this->suffixe . '/audit.ndjson');
        $droits = new Droits($this->config, $this->pdo);
        $garde = new GardeCentrale($sessions, $audit, new Vue(dirname(__DIR__, 3) . '/templates'),
            new DroitsDossiers($this->pdo), null, $droits);
        $session = $sessions->ouvrir('retrograde-' . $this->suffixe,
            $droits->permissionsPourCompte($this->comptes['admin']), null, $this->comptes['admin']);
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/documents/' . $document . '/apercu')
            ->withCookieParams(['gedv2_session' => $session['id']])
            ->withHeader('X-GED-Teste-Garde', '1');

        self::assertContains('*', $sessions->lire($session['id'])['permissions'] ?? [],
            'la session connectée porte encore la copie administrateur');
        self::assertSame(200, $garde->process($requete, $this->gestionnaire())->getStatusCode(),
            'administrateur courant : l’aperçu d’une pièce sans ACL reste ouvert');

        // Même chemin que l'écran « Personnes et groupes » : retirer les affectations puis poser le
        // rôle utilisateur. Aucune reconnexion, le cookie et le jeton de session ne changent pas.
        foreach (array_keys($droits->manager()->getRolesByUserId((string) $this->comptes['admin'])) as $role) {
            $droits->manager()->revoke((string) $role, (string) $this->comptes['admin']);
        }
        $droits->affecterRole('utilisateur', $this->comptes['admin']);

        self::assertSame(403, $garde->process($requete, $this->gestionnaire())->getStatusCode(),
            'rétrogradé : la même session ne garde aucun droit d’administrateur');
    }

    public function testLAuthentificationReelleLitLesPermissionsRbac(): void
    {
        $identifiant = 'rbac-' . $this->suffixe . '@gedv2.test';
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash('Synthétique-' . $this->suffixe, PASSWORD_DEFAULT), 'utilisateur']);
        $compte = (int) $this->pdo->lastInsertId();
        (new MigrationDroits($this->config, $this->pdo))->migrer('test-droits');
        $authentifie = (new Authentification($this->config, $this->pdo, new Droits($this->config, $this->pdo)))
            ->verifier($identifiant, 'Synthétique-' . $this->suffixe);

        self::assertIsArray($authentifie);
        self::assertSame($compte, $authentifie['id']);
        self::assertContains('documents:lire', $authentifie['permissions']);
        self::assertNotContains('application:administrer', $authentifie['permissions']);
    }

    public function testLesRolesDesEcransViennentDesItemsRbac(): void
    {
        $roles = (new Droits($this->config, $this->pdo))->roles();
        $codes = array_column($roles, 'code');

        self::assertContains(MigrationDroits::ROLE_ADMIN, $codes);
        self::assertContains('utilisateur', $codes);
        self::assertNotContains('admin', $codes, 'l’alias historique inactif ne revient pas dans l’écran');
    }

    private function poserJeuSynthetique(): void
    {
        $this->pdo->exec('DELETE FROM securite_roles_permissions');
        $this->pdo->exec('DELETE FROM securite_permissions');
        $this->pdo->exec('DELETE FROM securite_roles');
        foreach (['administrateur' => 'Administrateur', 'utilisateur' => 'Utilisateur', 'aucun' => 'Aucun droit',
            'admin' => 'Admin (historique)'] as $code => $libelle) {
            $this->pdo->prepare('INSERT INTO securite_roles (code, libelle, actif) VALUES (?, ?, ?)')
                ->execute([$code, $libelle, $code === 'admin' ? 0 : 1]);
        }
        foreach (['*', 'documents:lire', 'application:administrer'] as $code) {
            $this->pdo->prepare('INSERT INTO securite_permissions (code, libelle) VALUES (?, ?)')->execute([$code, $code]);
        }
        foreach ([['administrateur', '*'], ['utilisateur', 'documents:lire']] as [$role, $permission]) {
            $this->pdo->prepare('INSERT INTO securite_roles_permissions (role_code, permission_code) VALUES (?, ?)')
                ->execute([$role, $permission]);
        }
        $this->comptes = [
            'admin' => $this->compte('admin', 'admin'),
            'simple' => $this->compte('simple', 'utilisateur'),
            'desactive' => $this->compte('desactive', 'utilisateur', false),
        ];
    }

    private function compte(string $nom, string $role, bool $actif = true): int
    {
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role, actif) VALUES (?, ?, ?, ?)')
            ->execute([$nom . '-' . $this->suffixe . '@gedv2.test', password_hash('Synthétique-' . $this->suffixe, PASSWORD_DEFAULT),
                $role, $actif ? 1 : 0]);

        return (int) $this->pdo->lastInsertId();
    }

    private function requete(string $session): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/application')
            ->withCookieParams(['gedv2_session' => $session])
            ->withHeader('X-GED-Teste-Garde', '1');
    }

    private function gestionnaire(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new \Slim\Psr7\Response(200);
            }
        };
    }
}
