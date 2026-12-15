<?php

declare(strict_types=1);

namespace Ged\Tests\Annuaire;

use Ged\Annuaire\Annuaire;
use Ged\Annuaire\Configuration;
use Ged\Annuaire\LdapPhp;
use Ged\Base;
use Ged\Config;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Vérification contre le VRAI contrôleur Samba AD du banc (`tools/banc-ad.sh start`) :
 * - lecture réelle du rootDSE (`defaultNamingContext`, `dnsHostName`, `supportedLDAPVersion`) ;
 * - bind réel du compte de service et message « Échec identifiants » quand le secret est faux.
 */
#[Group('lent')]
final class RootDseReelTest extends TestCase
{
    private Config $config;
    private string $dossier;

    protected function setUp(): void
    {
        if (getenv('BANC_AD_URL') === false || getenv('BANC_AD_URL') === '') {
            self::markTestSkipped('Banc AD absent : lancer tools/banc-ad.sh start puis eval "$(tools/banc-ad.sh env)".');
        }
        $this->config = new Config(dirname(__DIR__, 3));
        Base::assurerBase($this->config);
        $pdo = Base::pdo($this->config);
        SchemaSocle::installer($pdo);
        SchemaSecurite::installer($pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        $this->dossier = sys_get_temp_dir() . '/gedv2-rootdse-reel-' . bin2hex(random_bytes(6));
        mkdir($this->dossier, 0700, true);
        putenv('SECURITE_DOSSIER=' . $this->dossier);
        putenv('ANNUAIRE_CLE=' . base64_encode(str_repeat('r', 32)));
    }

    protected function tearDown(): void
    {
        putenv('SECURITE_DOSSIER');
        putenv('ANNUAIRE_CLE');
        foreach (glob($this->dossier . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->dossier);
        BaseYii::oublier();
    }

    public function testLeRootDseReelExposeLaBaseEtLeNomDuControleur(): void
    {
        $client = new LdapPhp();
        self::assertTrue($client->connecter((string) getenv('BANC_AD_URL'), false));
        self::assertTrue($client->bind((string) getenv('BANC_AD_SERVICE'), (string) getenv('BANC_AD_SERVICE_MDP')));
        $dse = $client->rootDse();
        $client->fermer();

        self::assertStringContainsStringIgnoringCase('DC=GEDTEST,DC=LAN',
            implode(',', $dse['defaultnamingcontext'] ?? []));
        self::assertNotEmpty($dse['dnshostname'] ?? []);
        self::assertContains('3', $dse['supportedldapversion'] ?? []);
    }

    public function testLeTestDeConnexionReelNommeLesIdentifiantsFauxPuisReussit(): void
    {
        $configuration = new Configuration($this->config);
        $base = [
            'actif' => true,
            'serveur' => (string) getenv('BANC_AD_URL'),
            'base_dn' => (string) getenv('BANC_AD_BASE_DN'),
            'compte_service' => (string) getenv('BANC_AD_SERVICE'),
            'tls' => 'ldaps',
            'verifier_certificat' => false,
        ];
        $configuration->enregistrer($base + ['secret' => 'Mauvais-Secret-2026!']);
        $echec = (new Annuaire($configuration))->testerConnexion();
        self::assertFalse($echec['ok']);
        self::assertStringContainsString('Échec identifiants', $echec['message']);

        $configuration->enregistrer($base + ['secret' => (string) getenv('BANC_AD_SERVICE_MDP')]);
        $succes = (new Annuaire($configuration))->testerConnexion();
        self::assertTrue($succes['ok'], $succes['message']);
        self::assertStringContainsString('Connexion réussie', $succes['message']);
        self::assertContains('GG-GED-Comptabilite', $succes['groupes']);
    }
}
