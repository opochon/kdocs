<?php

declare(strict_types=1);

namespace Ged\Tests\Annuaire;

use Ged\Annuaire\CoffreSecrets;
use Ged\Annuaire\Configuration;
use Ged\Annuaire\DetecteurDomaine;
use Ged\Config;
use PHPUnit\Framework\TestCase;

/** R7 : l'annuaire est facultatif par défaut, et son secret n'est jamais écrit en clair. */
final class ConfigurationTest extends TestCase
{
    private string $dossier;
    private string $ancienDossier;
    private string $ancienneCle;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/gedv2-annuaire-' . bin2hex(random_bytes(6));
        mkdir($this->dossier, 0700, true);
        $this->ancienDossier = (string) (getenv('SECURITE_DOSSIER') ?: '');
        $this->ancienneCle = (string) (getenv('ANNUAIRE_CLE') ?: '');
        putenv('SECURITE_DOSSIER=' . $this->dossier);
        putenv('ANNUAIRE_CLE=' . base64_encode(str_repeat('k', 32)));
    }

    protected function tearDown(): void
    {
        putenv('SECURITE_DOSSIER' . ($this->ancienDossier !== '' ? '=' . $this->ancienDossier : ''));
        putenv('ANNUAIRE_CLE' . ($this->ancienneCle !== '' ? '=' . $this->ancienneCle : ''));
        foreach (glob($this->dossier . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->dossier);
    }

    public function testParDefautAucunAnnuaireEtAucunFichierNeSontCrees(): void
    {
        $configuration = new Configuration(new Config(dirname(__DIR__, 3)));

        self::assertFalse($configuration->actif(), 'une installation neuve reste blanche');
        self::assertFalse($configuration->lire()['actif']);
        self::assertFileDoesNotExist($configuration->fichier());
    }

    public function testLeSecretEstChiffreAuReposEtReluParLeService(): void
    {
        $configuration = new Configuration(new Config(dirname(__DIR__, 3)));
        $configuration->enregistrer([
            'actif' => true,
            'serveur' => 'ldaps://dc.gedtest.lan:636',
            'base_dn' => 'DC=GEDTEST,DC=LAN',
            'compte_service' => 'svc-ged@GEDTEST.LAN',
            'secret' => 'Secret-Service-2026!',
            'verifier_certificat' => true,
            'correspondances' => [['ad' => 'GG-GED-Comptabilite', 'ged' => 'Comptabilité']],
        ]);

        $brut = (string) file_get_contents($configuration->fichier());
        self::assertStringNotContainsString('Secret-Service-2026!', $brut, 'le secret ne doit jamais être en clair');
        self::assertStringContainsString('ad1:', $brut);
        self::assertSame('Secret-Service-2026!', $configuration->secret());
        self::assertSame(['GG-GED-Comptabilite' => 'Comptabilité'], $configuration->correspondances());
        self::assertTrue($configuration->actif());
    }

    public function testUneCleDifferenteNommeLechecSansDivulguerLeSecret(): void
    {
        $configuration = new Configuration(new Config(dirname(__DIR__, 3)));
        $configuration->enregistrer(['secret' => 'Secret-Service-2026!']);
        $coffre = new CoffreSecrets($this->dossier . '/autre.key', base64_encode(str_repeat('x', 32)));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('illisible');
        $coffre->dechiffrer($configuration->lire()['secret_chiffre']);
    }

    public function testLaDetectionDuDomaineEstUneInformationSansBind(): void
    {
        $krb5 = $this->dossier . '/krb5.conf';
        file_put_contents($krb5, "[libdefaults]\n default_realm = GEDTEST.LAN\n");
        $detecteur = new DetecteurDomaine($krb5, $this->dossier . '/absent.conf', '', '', 'Linux');

        $resultat = $detecteur->detecter();
        self::assertTrue($resultat['membre']);
        self::assertSame('GEDTEST.LAN', $resultat['domaine']);
        self::assertStringContainsString('information', $resultat['message']);

        $aucun = (new DetecteurDomaine($this->dossier . '/absent.conf', $this->dossier . '/absent.conf', '', '', 'Linux'))->detecter();
        self::assertFalse($aucun['membre']);
        self::assertStringContainsString('n’est pas membre', $aucun['message']);
    }
}
