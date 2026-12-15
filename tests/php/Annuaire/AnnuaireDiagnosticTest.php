<?php

declare(strict_types=1);

namespace Ged\Tests\Annuaire;

use Ged\Annuaire\Annuaire;
use Ged\Annuaire\Configuration;
use Ged\Annuaire\DetecteurDomaine;
use Ged\Annuaire\Ecran;
use Ged\Annuaire\ResolveurDns;
use Ged\Base;
use Ged\Config;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use PHPUnit\Framework\TestCase;

/**
 * Diagnostic nommé du test de connexion (DNS, port, certificat, identifiants, base DN), chiffrement
 * du secret avec clé hors base en 0600, et détection qui préremplit l'écran sans exposer le secret.
 */
final class AnnuaireDiagnosticTest extends TestCase
{
    private string $dossier;
    private string|false $storageAvant;

    protected function setUp(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        Base::assurerBase($config);
        $pdo = Base::pdo($config);
        SchemaSocle::installer($pdo);
        SchemaSecurite::installer($pdo);
        RbacSchema::installer(BaseYii::connexion($config));
        $this->dossier = sys_get_temp_dir() . '/gedv2-annuaire-diagnostic-' . bin2hex(random_bytes(6));
        mkdir($this->dossier, 0700, true);
        $this->storageAvant = getenv('STORAGE_ROOT');
        $stockage = $this->dossier . '/fonds';
        mkdir($stockage, 0700, true);
        putenv('SECURITE_DOSSIER=' . $this->dossier);
        putenv('STORAGE_ROOT=' . $stockage);
        putenv('ANNUAIRE_CLE');
        $_ENV['ANNUAIRE_CLE'] = '';
    }

    protected function tearDown(): void
    {
        putenv('SECURITE_DOSSIER');
        putenv('ANNUAIRE_CLE');
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        foreach (glob($this->dossier . '/fonds/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->dossier . '/fonds');
        foreach (glob($this->dossier . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->dossier);
        BaseYii::oublier();
    }

    private function config(): Config
    {
        return new Config(dirname(__DIR__, 3));
    }

    private function enregistrerReglages(): Configuration
    {
        $configuration = new Configuration($this->config());
        $configuration->enregistrer([
            'actif' => true,
            'domaine' => 'gedtest.lan',
            'controleurs' => ['dc1.gedtest.lan'],
            'serveur' => 'ldaps://dc.gedtest.lan:636',
            'port' => 636,
            'base_dn' => 'DC=GEDTEST,DC=LAN',
            'compte_service' => 'svc-ged@GEDTEST.LAN',
            'secret' => 'Svc-Ged-2026!',
            'tls' => 'ldaps',
            'verifier_certificat' => true,
            'droits_max' => false,
        ]);

        return $configuration;
    }

    public function testLeTestDeConnexionNommeChaqueCause(): void
    {
        $this->enregistrerReglages();

        $dns = new ClientLdapFactice([]);
        $dns->exceptionConnexion = 'DNS introuvable pour le contrôleur dc.gedtest.lan';
        self::assertStringContainsString('Échec DNS', (new Annuaire(new Configuration($this->config()), $dns))->testerConnexion()['message']);

        $port = new ClientLdapFactice([]);
        $port->injoignable = true;
        self::assertStringContainsString('Échec port', (new Annuaire(new Configuration($this->config()), $port))->testerConnexion()['message']);

        $certificat = new ClientLdapFactice([]);
        $certificat->serviceRefuse = true;
        $certificat->diagnostic = 'certificat TLS refusé';
        self::assertStringContainsString('Échec certificat', (new Annuaire(new Configuration($this->config()), $certificat))->testerConnexion()['message']);

        $identifiants = new ClientLdapFactice([]);
        $identifiants->serviceRefuse = true;
        self::assertStringContainsString('Échec identifiants', (new Annuaire(new Configuration($this->config()), $identifiants))->testerConnexion()['message']);

        $base = new ClientLdapFactice([]);
        $base->erreurRecherche = 'No such object';
        self::assertStringContainsString('Échec base DN', (new Annuaire(new Configuration($this->config()), $base))->testerConnexion()['message']);
    }

    public function testLeSecretEstChiffreAvecUneCleHorsBaseEn0600EtJamaisRendu(): void
    {
        $configuration = $this->enregistrerReglages();
        $brut = (string) file_get_contents($configuration->fichier());
        self::assertStringNotContainsString('Svc-Ged-2026!', $brut);
        $lire = $configuration->lire();
        self::assertArrayNotHasKey('secret', $lire);
        self::assertNotSame('', $lire['secret_chiffre']);
        self::assertSame('Svc-Ged-2026!', $configuration->secret());

        $cle = $this->dossier . '/annuaire.key';
        self::assertFileExists($cle);
        self::assertSame(0600, fileperms($cle) & 0777, 'la clé de chiffrement locale est en 0600');
        self::assertSame(0600, fileperms($configuration->fichier()) & 0777);
        self::assertStringNotContainsString('/public/', str_replace('\\', '/', $configuration->fichier()));

        $ecran = (new Ecran($this->config()))->donnees([], [], [['code' => 'administrateur', 'libelle' => 'Administrateur']]);
        self::assertStringNotContainsString('Svc-Ged-2026!', (string) json_encode($ecran, JSON_UNESCAPED_UNICODE));
        self::assertTrue((bool) ($ecran['reglages']['secret_present'] ?? false));
        self::assertSame('gedtest.lan', $ecran['reglages']['domaine']);
        self::assertSame(['dc1.gedtest.lan'], $ecran['reglages']['controleurs']);
    }

    public function testLaDetectionAuPremierAccesPrefillLEcranSansSecret(): void
    {
        $resolveur = new class implements ResolveurDns {
            public function srv(string $nom): array
            {
                return [['cible' => 'dc1.exemple.lan', 'port' => 389, 'priorite' => 0, 'poids' => 0]];
            }
        };
        $client = new ClientLdapFactice([]);
        $client->rootDse = [
            'defaultnamingcontext' => ['DC=EXEMPLE,DC=LAN'],
            'dnshostname' => ['dc1.exemple.lan'],
            'supportedldapversion' => ['3'],
        ];
        $domaine = new DetecteurDomaine('/introuvable/krb5.conf', '/introuvable/smb.conf', 'exemple.lan', '', 'Windows');
        $ecran = new Ecran($this->config(), $resolveur, $client, $domaine)->donnees([], [],
            [['code' => 'administrateur', 'libelle' => 'Administrateur']]);

        self::assertTrue($ecran['detection_automatique']);
        self::assertTrue($ecran['detection']['ok']);
        self::assertSame('exemple.lan', $ecran['reglages']['domaine']);
        self::assertSame(['dc1.exemple.lan'], $ecran['reglages']['controleurs']);
        self::assertSame('ldaps://dc1.exemple.lan:636', $ecran['reglages']['serveur']);
        self::assertSame(636, $ecran['reglages']['port']);
        self::assertSame('DC=EXEMPLE,DC=LAN', $ecran['reglages']['base_dn']);
        self::assertFileExists($this->dossier . '/annuaire-detection.json');
        self::assertSame(0600, fileperms($this->dossier . '/annuaire-detection.json') & 0777);
    }

    public function testUnEchecDeDetectionEstNommeSurLEcran(): void
    {
        $resolveur = new class implements ResolveurDns {
            public function srv(string $nom): array
            {
                return [];
            }
        };
        $domaine = new DetecteurDomaine('/introuvable/krb5.conf', '/introuvable/smb.conf', 'exemple.lan', '', 'Windows');
        $ecran = new Ecran($this->config(), $resolveur, new ClientLdapFactice([]), $domaine)->donnees([], [],
            [['code' => 'administrateur', 'libelle' => 'Administrateur']]);

        self::assertFalse($ecran['detection']['ok']);
        self::assertSame('dns', $ecran['detection']['cause']);
        self::assertStringContainsString('DNS', $ecran['detection']['message']);
    }
}
