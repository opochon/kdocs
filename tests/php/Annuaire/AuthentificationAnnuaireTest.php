<?php

declare(strict_types=1);

namespace Ged\Tests\Annuaire;

use Ged\Annuaire\Annuaire;
use Ged\Annuaire\Configuration;
use Ged\Base;
use Ged\Config;
use Ged\Securite\Authentification;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * R7 : la connexion AD crée un compte MIROIR sans mot de passe, resynchronise les groupes à chaque
 * connexion, et le compte administrateur LOCAL reste la porte de secours si l'annuaire est injoignable.
 */
final class AuthentificationAnnuaireTest extends TestCase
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
        $this->dossier = sys_get_temp_dir() . '/gedv2-annuaire-auth-' . bin2hex(random_bytes(6));
        mkdir($this->dossier, 0700, true);
        putenv('SECURITE_DOSSIER=' . $this->dossier);
        putenv('ANNUAIRE_CLE=' . base64_encode(str_repeat('b', 32)));
        $this->suffixe = bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $comptes = $this->pdo->prepare("SELECT id FROM comptes WHERE identifiant LIKE ? OR identifiant LIKE ?");
        $comptes->execute(['alice@gedtest.lan', 'local-%']);
        $ids = array_map('intval', $comptes->fetchAll(PDO::FETCH_COLUMN));
        foreach ($ids as $id) {
            $this->pdo->prepare('DELETE FROM securite_groupes_comptes WHERE compte_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM comptes WHERE id = ?')->execute([$id]);
        }
        $this->pdo->prepare('DELETE FROM securite_groupes WHERE nom LIKE ?')->execute(['ged-' . $this->suffixe . '%']);
        $this->pdo->prepare('DELETE FROM yii_rbac_assignment WHERE user_id IN (SELECT CAST(id AS CHAR) FROM comptes WHERE identifiant LIKE ?)')
            ->execute(['local-%']);
        putenv('SECURITE_DOSSIER');
        putenv('ANNUAIRE_CLE');
        foreach (glob($this->dossier . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->dossier);
        BaseYii::oublier();
    }

    public function testUneConnexionAdCreeUnCompteMiroirSansMotDePasseEtSynchroniseLesGroupes(): void
    {
        $client = $this->client();
        $authentification = $this->authentification($client);

        $utilisateur = $authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!');

        self::assertNotNull($utilisateur);
        self::assertSame('alice@gedtest.lan', $utilisateur['identifiant']);
        self::assertSame('annuaire', $utilisateur['source']);
        $empreinte = (string) $this->pdo->query("SELECT empreinte FROM comptes WHERE identifiant = 'alice@gedtest.lan'")->fetchColumn();
        self::assertFalse(password_verify('Alice-2026!', $empreinte), 'le mot de passe AD n’est jamais stocké');

        $membres = $this->pdo->query("SELECT g.nom, gc.source, gc.actif FROM securite_groupes_comptes gc"
            . ' INNER JOIN securite_groupes g ON g.id = gc.groupe_id'
            . " WHERE gc.compte_id = (SELECT id FROM comptes WHERE identifiant = 'alice@gedtest.lan')")
            ->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(2, $membres);
        foreach ($membres as $membre) {
            self::assertSame('annuaire', $membre['source']);
            self::assertSame('1', (string) $membre['actif']);
        }
    }

    public function testUneAppartenanceRetireeEstMarqueeInactiveSansEtreSupprimee(): void
    {
        $client = $this->client();
        $authentification = $this->authentification($client);
        $authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!');
        $id = (int) $this->pdo->query("SELECT id FROM comptes WHERE identifiant = 'alice@gedtest.lan'")->fetchColumn();

        // Alice quitte le groupe Direction : la ligne reste, `actif` passe à 0.
        $client->setGroupes([
            'CN=alice,CN=Users,DC=GEDTEST,DC=LAN' => ['GG-GED-Comptabilite'],
        ]);
        $authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!');

        $lignes = $this->pdo->query('SELECT g.nom, gc.actif FROM securite_groupes_comptes gc'
            . ' INNER JOIN securite_groupes g ON g.id = gc.groupe_id WHERE gc.compte_id = ' . $id)
            ->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(2, $lignes, 'aucune ligne d’appartenance n’est supprimée par la synchronisation');
        $etats = [];
        foreach ($lignes as $ligne) {
            $etats[(string) $ligne['nom']] = (string) $ligne['actif'];
        }
        self::assertSame('1', $etats['ged-' . $this->suffixe . '-comptabilite']);
        self::assertSame('0', $etats['ged-' . $this->suffixe . '-direction'], 'appartenance retirée = marquée inactive');
    }

    public function testLeCompteAdministrateurLocalResteUtilisableQuandLAnnuaireEstInjoignable(): void
    {
        $client = $this->client();
        $authentification = $this->authentification($client);
        $local = 'local-' . $this->suffixe . '@gedv2.test';
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$local, password_hash('Admin-Local-2026!', PASSWORD_DEFAULT), 'admin']);

        $client->injoignable = true;
        self::assertNull($authentification->verifier('alice@GEDTEST.LAN', 'Alice-2026!'));
        self::assertSame('annuaire_indisponible', $authentification->derniereCause());

        $admin = $authentification->verifier($local, 'Admin-Local-2026!');
        self::assertNotNull($admin, 'le repli local fonctionne malgré l’annuaire en panne');
        self::assertSame('local', $admin['source']);
    }

    private function authentification(ClientLdapFactice $client): Authentification
    {
        $configuration = new Configuration($this->config);
        $configuration->enregistrer([
            'actif' => true,
            'serveur' => 'ldaps://dc.gedtest.lan:636',
            'base_dn' => 'DC=GEDTEST,DC=LAN',
            'compte_service' => 'svc-ged@GEDTEST.LAN',
            'secret' => 'Svc-Ged-2026!',
            'verifier_certificat' => false,
            'correspondances' => [
                ['ad' => 'GG-GED-Comptabilite', 'ged' => 'ged-' . $this->suffixe . '-comptabilite'],
                ['ad' => 'GG-GED-Direction', 'ged' => 'ged-' . $this->suffixe . '-direction'],
            ],
        ]);

        return new Authentification($this->config, $this->pdo, null, new Annuaire($configuration, $client));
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
}
