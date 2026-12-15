<?php

declare(strict_types=1);

namespace Ged\Tests\Annuaire;

use Ged\Annuaire\Annuaire;
use Ged\Annuaire\Configuration;
use Ged\Annuaire\EtatDisponibilite;
use Ged\Base;
use Ged\Config;
use Ged\Securite\Authentification;
use Ged\Securite\Droits;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Authentification AD de production : bind réussi/refusé, vérificateur de secours argon2id
 * (valide/expiré, durée configurable), groupes conservés (rôles et accès aux sources), compte
 * désactivé qui perd l'accès dès que l'annuaire répond, et SSO Kerberos sans mot de passe.
 */
final class AuthAdProductionTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $dossier;
    private string $suffixe;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        SchemaSecurite::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        $this->dossier = sys_get_temp_dir() . '/gedv2-auth-ad-' . bin2hex(random_bytes(6));
        mkdir($this->dossier, 0700, true);
        putenv('SECURITE_DOSSIER=' . $this->dossier);
        putenv('ANNUAIRE_CLE=' . base64_encode(str_repeat('e', 32)));
        $this->suffixe = bin2hex(random_bytes(4));
        $this->nettoyerComptes();
    }

    protected function tearDown(): void
    {
        $this->nettoyerComptes();
        $this->pdo->prepare('DELETE FROM securite_groupes WHERE nom LIKE ?')
            ->execute(['ged-' . $this->suffixe . '%']);
        putenv('SECURITE_DOSSIER');
        putenv('ANNUAIRE_CLE');
        foreach (glob($this->dossier . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->dossier);
        BaseYii::oublier();
    }

    public function testUneConnexionAdReussieMetAJourUnVerificateurArgon2idEtLesDerniersGroupes(): void
    {
        $client = $this->client();
        $this->configuration()->enregistrer(['correspondances' => $this->correspondances()]);
        $authentification = $this->authentification($client);

        $utilisateur = $authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!');

        self::assertNotNull($utilisateur);
        self::assertFalse($authentification->enModeSecours());
        $ligne = $this->ligneCompte('alice@gedtest.lan');
        self::assertNotSame('', (string) $ligne['repli_empreinte']);
        self::assertSame('argon2id', password_get_info((string) $ligne['repli_empreinte'])['algoName']);
        self::assertTrue(password_verify('Alice-2026!', (string) $ligne['repli_empreinte']));
        self::assertStringNotContainsString('Alice-2026!', (string) $ligne['repli_empreinte']);
        self::assertGreaterThanOrEqual(time() - 60, (int) $ligne['repli_maj_le']);
        $groupes = json_decode((string) $ligne['repli_groupes'], true, 8, JSON_THROW_ON_ERROR);
        self::assertContains('GG-GED-Comptabilite', $groupes);
        self::assertContains('GG-GED-Direction', $groupes);
    }

    public function testUnMotDePasseFauxEstRefuseSansCreerDeVerificateur(): void
    {
        $client = $this->client();
        $authentification = $this->authentification($client);

        self::assertNull($authentification->verifier('alice@GEDTEST.LAN', 'Mauvais-2026!'));
        self::assertNull($this->ligneCompte('alice@gedtest.lan'), 'aucun compte miroir n’est créé sur un refus');
    }

    public function testLAnnuaireInjoignableLaisseUnUtilisateurConnuTravaillerEnModeSecours(): void
    {
        $client = $this->client();
        $this->configuration()->enregistrer(['correspondances' => $this->correspondances()]);
        $this->creerGroupeGed('ged-' . $this->suffixe . '-direction', 'manager');
        $droits = new Droits($this->config, $this->pdo);
        $authentification = $this->authentification($client, $droits);

        $enLigne = $authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!');
        self::assertNotNull($enLigne);
        self::assertTrue($droits->autoriseCompte((int) $enLigne['id'], 'sources:consulter'));
        self::assertTrue($droits->autoriseCompte((int) $enLigne['id'], 'documents:traiter'));

        $client->injoignable = true;
        $secours = $authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!');

        self::assertNotNull($secours, 'un utilisateur AD déjà connu doit pouvoir travailler AD injoignable');
        self::assertSame((int) $enLigne['id'], (int) $secours['id']);
        self::assertTrue($authentification->enModeSecours(), 'le mode secours est annoncé à l’écran');
        self::assertSame('annuaire_indisponible', $authentification->derniereCause());
        self::assertSame('annuaire', $secours['source']);
        self::assertTrue($droits->autoriseCompte((int) $secours['id'], 'sources:consulter'),
            'les derniers groupes connus conservent les accès aux sources');
        self::assertTrue($droits->autoriseCompte((int) $secours['id'], 'documents:traiter'),
            'le rôle porté par le groupe AD reste actif');

        $lignes = $this->pdo->query('SELECT g.nom, gc.actif FROM securite_groupes_comptes gc'
            . ' INNER JOIN securite_groupes g ON g.id = gc.groupe_id WHERE gc.compte_id = ' . (int) $enLigne['id'])
            ->fetchAll(PDO::FETCH_ASSOC);
        $etats = [];
        foreach ($lignes as $ligne) {
            $etats[(string) $ligne['nom']] = (string) $ligne['actif'];
        }
        self::assertSame('1', $etats['ged-' . $this->suffixe . '-direction']);
        self::assertSame('1', $etats['ged-' . $this->suffixe . '-comptabilite']);
    }

    public function testLeVerificateurDeSecoursExpireSelonLaDureeConfiguree(): void
    {
        $client = $this->client();
        $configuration = $this->configuration();
        $authentification = $this->authentification($client);
        self::assertNotNull($authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!'));

        // Durée par défaut : 14 jours. À 15 jours, le vérificateur est expiré.
        $configuration->enregistrer(['repli_jours' => 14]);
        self::assertSame(14, $configuration->lire()['repli_jours']);
        $this->pdo->prepare('UPDATE comptes SET repli_maj_le = ? WHERE identifiant = ?')
            ->execute([time() - 15 * 86400, 'alice@gedtest.lan']);
        $client->injoignable = true;
        self::assertNull($authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!'));
        self::assertFalse($authentification->enModeSecours());

        // Durée configurable : 2 jours. À 3 jours expiré, à 1 jour encore valide.
        $configuration->enregistrer(['repli_jours' => 2]);
        self::assertSame(2, $configuration->lire()['repli_jours']);
        $this->pdo->prepare('UPDATE comptes SET repli_maj_le = ? WHERE identifiant = ?')
            ->execute([time() - 3 * 86400, 'alice@gedtest.lan']);
        self::assertNull($authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!'));

        $this->pdo->prepare('UPDATE comptes SET repli_maj_le = ? WHERE identifiant = ?')
            ->execute([time() - 86400, 'alice@gedtest.lan']);
        $valide = $authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!');
        self::assertNotNull($valide);
        self::assertTrue($authentification->enModeSecours());
    }

    public function testUnCompteDesactiveDansLAdPerdLAccesDesQueLAnnuaireRepond(): void
    {
        $client = $this->client();
        $this->configuration();
        $authentification = $this->authentification($client);
        self::assertNotNull($authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!'));
        self::assertNotNull($authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!'));
        $this->pdo->prepare('UPDATE comptes SET repli_maj_le = ? WHERE identifiant = ?')
            ->execute([time(), 'alice@gedtest.lan']);

        // L'AD répond de nouveau et déclare Alice désactivée : aucun repli n'est permis.
        $client->injoignable = false;
        $client->setUac('alice', 514);
        self::assertNull($authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!'));
        self::assertFalse($authentification->enModeSecours());
        self::assertNotSame('annuaire_indisponible', $authentification->derniereCause());
        self::assertNull($authentification->connecterSso('alice@GEDTEST.LAN'),
            'le SSO refuse aussi un compte désactivé');
    }

    public function testLeModeSecoursRefuseUnMauvaisMotDePasseEtLaisseLeCompteLocalAdminVivre(): void
    {
        $client = $this->client();
        $this->configuration();
        $authentification = $this->authentification($client);
        self::assertNotNull($authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!'));
        $local = 'local-' . $this->suffixe . '@gedv2.test';
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$local, password_hash('Admin-Local-2026!', PASSWORD_DEFAULT), 'admin']);

        $client->injoignable = true;
        self::assertNull($authentification->verifier('alice@GEDTEST.LAN', 'Mauvais-2026!'));
        self::assertFalse($authentification->enModeSecours());

        $admin = $authentification->verifier($local, 'Admin-Local-2026!');
        self::assertNotNull($admin, 'le compte local GED continue de vivre en parallèle');
        self::assertSame('local', $admin['source']);
    }

    public function testLeSsoRetrouveLeProfilEtLesGroupesSansMotDePasse(): void
    {
        $client = $this->client();
        $this->configuration()->enregistrer(['correspondances' => $this->correspondances()]);
        $this->creerGroupeGed('ged-' . $this->suffixe . '-direction', 'manager');
        $droits = new Droits($this->config, $this->pdo);
        $authentification = $this->authentification($client, $droits);

        $utilisateur = $authentification->connecterSso('alice@GEDTEST.LAN');

        self::assertNotNull($utilisateur);
        self::assertSame('annuaire', $utilisateur['source']);
        self::assertTrue($droits->autoriseCompte((int) $utilisateur['id'], 'sources:consulter'));
        $ligne = $this->ligneCompte('alice@gedtest.lan');
        self::assertNull($ligne['repli_empreinte'], 'le SSO n’a pas de mot de passe à hacher');
        self::assertNull($authentification->connecterSso('carol@GEDTEST.LAN'),
            'un compte désactivé est refusé par le SSO');

        $client->injoignable = true;
        self::assertNull($authentification->connecterSso('alice@GEDTEST.LAN'));
        self::assertSame('annuaire_indisponible', $authentification->derniereCause());
    }

    public function testLEtatDisponibiliteGardeLeDernierEchecMemeDansLaMemeSeconde(): void
    {
        $etat = new EtatDisponibilite($this->config, $this->dossier . '/annuaire-etat.json');
        $etat->signalerDisponible(1_000.10);
        $etat->signalerIndisponible(1_000.20);
        self::assertTrue($etat->indisponibleRecemment(900, 1_000.20));

        $etat->signalerDisponible(1_000.30);
        self::assertFalse($etat->indisponibleRecemment(900, 1_000.30));
        self::assertFalse($etat->indisponibleRecemment(900, 2_000.00));
    }

    private function configuration(): Configuration
    {
        $configuration = new Configuration($this->config);
        $configuration->enregistrer([
            'actif' => true,
            'serveur' => 'ldaps://dc.gedtest.lan:636',
            'base_dn' => 'DC=GEDTEST,DC=LAN',
            'compte_service' => 'svc-ged@GEDTEST.LAN',
            'secret' => 'Svc-Ged-2026!',
            'verifier_certificat' => false,
            'repli_jours' => 14,
            'correspondances' => $this->correspondances(),
        ]);

        return $configuration;
    }

    /** @return list<array{ad:string,ged:string}> */
    private function correspondances(): array
    {
        return [
            ['ad' => 'GG-GED-Comptabilite', 'ged' => 'ged-' . $this->suffixe . '-comptabilite'],
            ['ad' => 'GG-GED-Direction', 'ged' => 'ged-' . $this->suffixe . '-direction'],
        ];
    }

    private function authentification(ClientLdapFactice $client, ?Droits $droits = null): Authentification
    {
        return new Authentification(
            $this->config,
            $this->pdo,
            $droits,
            new Annuaire(new Configuration($this->config), $client),
        );
    }

    private function client(): ClientLdapFactice
    {
        return new ClientLdapFactice(
            [
                'alice' => ['mdp' => 'Alice-2026!', 'dn' => 'CN=alice,CN=Users,DC=GEDTEST,DC=LAN', 'sam' => 'alice', 'uac' => 512, 'groupes' => []],
                'carol' => ['mdp' => 'Carol-2026!', 'dn' => 'CN=carol,CN=Users,DC=GEDTEST,DC=LAN', 'sam' => 'carol', 'uac' => 514, 'groupes' => []],
            ],
            [
                'CN=alice,CN=Users,DC=GEDTEST,DC=LAN' => ['GG-GED-Comptabilite', 'GG-GED-Direction'],
                'CN=carol,CN=Users,DC=GEDTEST,DC=LAN' => [],
            ],
        );
    }

    private function creerGroupeGed(string $nom, string $role): void
    {
        $this->pdo->prepare('DELETE FROM securite_groupes WHERE nom = ?')->execute([$nom]);
        (new DroitsDossiers($this->pdo))->creerGroupe($nom, $role);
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
        $requete = $this->pdo->prepare("SELECT id FROM comptes WHERE identifiant LIKE ? OR identifiant LIKE ?");
        $requete->execute(['alice@gedtest.lan', 'local-' . $this->suffixe . '%']);
        $ids = array_map('intval', $requete->fetchAll(PDO::FETCH_COLUMN));
        foreach ($ids as $id) {
            $this->pdo->prepare('DELETE FROM securite_groupes_comptes WHERE compte_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM yii_rbac_assignment WHERE user_id = ?')->execute([(string) $id]);
            $this->pdo->prepare('DELETE FROM comptes WHERE id = ?')->execute([$id]);
        }
    }
}
