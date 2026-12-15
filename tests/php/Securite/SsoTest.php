<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Annuaire\Configuration as ConfigurationAnnuaire;
use Ged\Base;
use Ged\Config;
use Ged\Kernel;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Securite\Sso;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * SSO Windows : REMOTE_USER n'ouvre une session que lorsqu'Apache mod_auth_gssapi l'a posé dans la
 * Location protégée (variable serveur GED_SSO_MODULE=auth_gssapi). Un en-tête HTTP REMOTE_USER ou
 * X-Remote-User forgé par le client n'authentifie jamais personne et laisse une trace d'audit.
 */
final class SsoTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $dossier;
    private string $simulation;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/gedv2-sso-' . bin2hex(random_bytes(6));
        mkdir($this->dossier, 0700, true);
        $this->simulation = $this->dossier . '/simulation.json';
        putenv('SECURITE_DOSSIER=' . $this->dossier);
        putenv('ANNUAIRE_CLE=' . base64_encode(str_repeat('s', 32)));
        $this->config = new Config(dirname(__DIR__, 3));
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        SchemaSecurite::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        $this->nettoyerComptes();
    }

    protected function tearDown(): void
    {
        $this->nettoyerComptes();
        $this->pdo->prepare('DELETE FROM securite_groupes WHERE nom LIKE ?')->execute(['ged-sso-%']);
        putenv('SECURITE_DOSSIER');
        putenv('ANNUAIRE_CLE');
        putenv('ANNUAIRE_SIMULATION');
        foreach (glob($this->dossier . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->dossier);
        BaseYii::oublier();
    }

    public function testRemoteUserSansLeModuleEstIgnore(): void
    {
        $requete = (new ServerRequestFactory())
            ->createServerRequest('GET', '/connexion/sso')
            ->withHeader('REMOTE_USER', 'alice@GEDTEST.LAN')
            ->withHeader('X-Remote-User', 'alice@GEDTEST.LAN');

        self::assertNull(Sso::identifiant($requete));
        self::assertTrue(Sso::tentativeForgee($requete));
    }

    public function testUnEnTeteHttpNePoseJamaisLIdentiteMemeAvecUnFauxMarqueur(): void
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/connexion/sso', [
            'HTTP_REMOTE_USER' => 'alice@GEDTEST.LAN',
            'HTTP_GED_SSO_MODULE' => 'auth_gssapi',
            'HTTP_X_REMOTE_USER' => 'alice@GEDTEST.LAN',
        ]);

        self::assertNull(Sso::identifiant($requete));
        self::assertTrue(Sso::tentativeForgee($requete));
    }

    public function testLeModuleGssapiEtRemoteUserOuvrentLaVoie(): void
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/connexion/sso', [
            'GED_SSO_MODULE' => 'auth_gssapi',
            'REMOTE_USER' => 'alice@GEDTEST.LAN',
        ]);

        self::assertSame('alice@GEDTEST.LAN', Sso::identifiant($requete));
        self::assertFalse(Sso::tentativeForgee($requete));
    }

    public function testUnEnTeteRemoteUserForgeNAuthentifiePersonneParHttp(): void
    {
        $this->preparerAnnuaire(true);
        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/connexion/sso')
                ->withHeader('REMOTE_USER', 'alice@GEDTEST.LAN')
                ->withHeader('X-Remote-User', 'alice@GEDTEST.LAN')
                ->withHeader('GED_SSO_MODULE', 'auth_gssapi'),
        );

        self::assertSame(204, $reponse->getStatusCode());
        self::assertStringNotContainsString('gedv2_session=', $reponse->getHeaderLine('Set-Cookie'));
        self::assertNull($this->ligneCompte('alice@gedtest.lan'), 'aucun compte miroir n’est créé');
        $audit = (string) @file_get_contents($this->dossier . '/audit.ndjson');
        self::assertStringContainsString('sans le module GSSAPI', $audit);
        self::assertStringContainsString('"action":"refus"', $audit);
    }

    public function testUnRemoteUserServeurSansMarqueurDuModuleEstIgnore(): void
    {
        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/connexion/sso', [
                'REMOTE_USER' => 'alice@GEDTEST.LAN',
            ]),
        );

        self::assertSame(204, $reponse->getStatusCode());
        self::assertStringNotContainsString('gedv2_session=', $reponse->getHeaderLine('Set-Cookie'));
        self::assertNull($this->ligneCompte('alice@gedtest.lan'));
    }

    public function testLeModuleGssapiOuvreUneSessionSsoSansMotDePasse(): void
    {
        $this->preparerAnnuaire(false);
        putenv('ANNUAIRE_SIMULATION=' . $this->simulation);

        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/connexion/sso', [
                'GED_SSO_MODULE' => 'auth_gssapi',
                'REMOTE_USER' => 'alice@GEDTEST.LAN',
            ]),
        );

        self::assertSame(200, $reponse->getStatusCode(), (string) $reponse->getBody());
        $donnees = json_decode((string) $reponse->getBody(), true, 8, JSON_THROW_ON_ERROR);
        self::assertTrue($donnees['ok']);
        self::assertSame('/a-traiter', $donnees['destination']);
        self::assertStringContainsString('gedv2_session=', $reponse->getHeaderLine('Set-Cookie'));
        $compte = $this->ligneCompte('alice@gedtest.lan');
        self::assertNotNull($compte);
        self::assertSame('annuaire', $compte['source']);
        self::assertNull($compte['repli_empreinte'], 'le SSO ne fournit aucun mot de passe à hacher');
        $audit = (string) @file_get_contents($this->dossier . '/audit.ndjson');
        self::assertStringContainsString('"mode":"sso"', $audit);
    }

    public function testLeSsoRefuseUnCompteDesactiveDansLAd(): void
    {
        $this->preparerAnnuaire(false);
        putenv('ANNUAIRE_SIMULATION=' . $this->simulation);

        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/connexion/sso', [
                'GED_SSO_MODULE' => 'auth_gssapi',
                'REMOTE_USER' => 'carol@GEDTEST.LAN',
            ]),
        );

        self::assertSame(403, $reponse->getStatusCode());
        self::assertStringNotContainsString('gedv2_session=', $reponse->getHeaderLine('Set-Cookie'));
        self::assertNull($this->ligneCompte('carol@gedtest.lan'));
    }

    private function preparerAnnuaire(bool $injoignable): void
    {
        $configuration = new ConfigurationAnnuaire($this->config);
        $configuration->enregistrer([
            'actif' => true,
            'serveur' => 'ldaps://dc.gedtest.lan:636',
            'base_dn' => 'DC=GEDTEST,DC=LAN',
            'compte_service' => 'svc-ged@GEDTEST.LAN',
            'secret' => 'Svc-Ged-2026!',
            'verifier_certificat' => false,
            'correspondances' => [
                ['ad' => 'GG-GED-Comptabilite', 'ged' => 'ged-sso-comptabilite'],
                ['ad' => 'GG-GED-Direction', 'ged' => 'ged-sso-direction'],
            ],
        ]);
        $simulation = [
            'injoignable' => $injoignable,
            'service' => ['compte' => 'svc-ged@GEDTEST.LAN', 'secret' => 'Svc-Ged-2026!'],
            'utilisateurs' => [
                'alice' => [
                    'mdp' => 'Alice-2026!', 'dn' => 'CN=alice,CN=Users,DC=GEDTEST,DC=LAN',
                    'sam' => 'alice', 'uac' => 512,
                    'groupes' => ['GG-GED-Comptabilite', 'GG-GED-Direction'],
                ],
                'carol' => [
                    'mdp' => 'Carol-2026!', 'dn' => 'CN=carol,CN=Users,DC=GEDTEST,DC=LAN',
                    'sam' => 'carol', 'uac' => 514, 'groupes' => [],
                ],
            ],
        ];
        file_put_contents($this->simulation, json_encode($simulation, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed>|null */
    private function ligneCompte(string $identifiant): ?array
    {
        $requete = $this->pdo->prepare('SELECT * FROM comptes WHERE identifiant = ? LIMIT 1');
        $requete->execute([$identifiant]);
        $ligne = $requete->fetch(PDO::FETCH_ASSOC);

        return is_array($ligne) ? $ligne : null;
    }

    private function nettoyerComptes(): void
    {
        $requete = $this->pdo->prepare("SELECT id FROM comptes WHERE identifiant IN ('alice@gedtest.lan', 'carol@gedtest.lan')");
        $requete->execute();
        foreach (array_map('intval', $requete->fetchAll(PDO::FETCH_COLUMN)) as $id) {
            $this->pdo->prepare('DELETE FROM securite_groupes_comptes WHERE compte_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM yii_rbac_assignment WHERE user_id = ?')->execute([(string) $id]);
            $this->pdo->prepare('DELETE FROM comptes WHERE id = ?')->execute([$id]);
        }
    }
}
