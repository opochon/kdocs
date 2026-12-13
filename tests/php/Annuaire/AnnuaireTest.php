<?php

declare(strict_types=1);

namespace Ged\Tests\Annuaire;

use Ged\Annuaire\Annuaire;
use Ged\Annuaire\AnnuaireIndisponible;
use Ged\Annuaire\Configuration;
use Ged\Config;
use PHPUnit\Framework\TestCase;

/** R7 : bind LDAPS, refus d'un compte désactivé, une seule requête de groupes, aucune trace du mot de passe. */
final class AnnuaireTest extends TestCase
{
    private string $dossier;
    private ?ClientLdapFactice $client = null;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/gedv2-annuaire-ldap-' . bin2hex(random_bytes(6));
        mkdir($this->dossier, 0700, true);
        putenv('SECURITE_DOSSIER=' . $this->dossier);
        putenv('ANNUAIRE_CLE=' . base64_encode(str_repeat('a', 32)));
    }

    protected function tearDown(): void
    {
        putenv('SECURITE_DOSSIER');
        putenv('ANNUAIRE_CLE');
        foreach (glob($this->dossier . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->dossier);
    }

    public function testAliceEstAuthentifieeEtSesGroupesImbriquesSontLusEnUneRequete(): void
    {
        $annuaire = $this->annuaire();

        $profil = $annuaire->authentifier('alice@GEDTEST.LAN', 'Alice-2026!');

        self::assertNotNull($profil);
        self::assertSame('alice@gedtest.lan', $profil['identifiant']);
        self::assertContains('GG-GED-Comptabilite', $profil['groupes']);
        self::assertContains('GG-GED-Direction', $profil['groupes'], 'le groupe imbriqué est présent');
        self::assertSame(1, $this->client?->recherchesGroupes, 'une seule requête de groupes par connexion');
        self::assertStringNotContainsString('Alice-2026!', json_encode($profil, JSON_THROW_ON_ERROR));
    }

    public function testUnCompteDesactiveEstRefuseMemeAvecLeBonMotDePasse(): void
    {
        self::assertNull($this->annuaire()->authentifier('carol@GEDTEST.LAN', 'Carol-2026!'));
    }

    public function testUnMotDePasseFauxEstRefuseSansRequeteDeGroupes(): void
    {
        self::assertNull($this->annuaire()->authentifier('alice@GEDTEST.LAN', 'faux'));
        self::assertSame(0, $this->client?->recherchesGroupes);
    }

    public function testUnAnnuaireInjoignableLeveUneErreurNommeePasUneTraceTechnique(): void
    {
        $annuaire = $this->annuaire();
        if ($this->client !== null) {
            $this->client->injoignable = true;
        }

        $this->expectException(AnnuaireIndisponible::class);
        $annuaire->authentifier('alice@GEDTEST.LAN', 'Alice-2026!');
    }

    public function testLeCompteDeServiceRefuseEstNomme(): void
    {
        $annuaire = $this->annuaire();
        if ($this->client !== null) {
            $this->client->serviceRefuse = true;
        }

        $this->expectException(AnnuaireIndisponible::class);
        $annuaire->authentifier('alice@GEDTEST.LAN', 'Alice-2026!');
    }

    public function testLeTestDeConnexionRendUnResultatLisible(): void
    {
        $resultat = $this->annuaire()->testerConnexion();

        self::assertTrue($resultat['ok']);
        self::assertStringContainsString('Connexion réussie', $resultat['message']);
        self::assertContains('alice', $resultat['utilisateurs']);
        self::assertContains('GG-GED-Direction', $resultat['groupes']);
    }

    private function annuaire(): Annuaire
    {
        $config = new Config(dirname(__DIR__, 3));
        $configuration = new Configuration($config);
        $configuration->enregistrer([
            'actif' => true,
            'serveur' => 'ldaps://dc.gedtest.lan:636',
            'base_dn' => 'DC=GEDTEST,DC=LAN',
            'compte_service' => 'svc-ged@GEDTEST.LAN',
            'secret' => 'Svc-Ged-2026!',
            'verifier_certificat' => false,
            'correspondances' => [['ad' => 'GG-GED-Comptabilite', 'ged' => 'Comptabilité']],
        ]);
        $this->client ??= new ClientLdapFactice(
            [
                'alice' => ['mdp' => 'Alice-2026!', 'dn' => 'CN=alice,CN=Users,DC=GEDTEST,DC=LAN', 'sam' => 'alice', 'uac' => 512, 'groupes' => []],
                'bob' => ['mdp' => 'Bob-2026!', 'dn' => 'CN=bob,CN=Users,DC=GEDTEST,DC=LAN', 'sam' => 'bob', 'uac' => 512, 'groupes' => []],
                'carol' => ['mdp' => 'Carol-2026!', 'dn' => 'CN=carol,CN=Users,DC=GEDTEST,DC=LAN', 'sam' => 'carol', 'uac' => 514, 'groupes' => []],
            ],
            [
                'CN=alice,CN=Users,DC=GEDTEST,DC=LAN' => ['GG-GED-Comptabilite', 'GG-GED-Direction'],
                'CN=bob,CN=Users,DC=GEDTEST,DC=LAN' => ['GG-GED-Direction'],
                'CN=carol,CN=Users,DC=GEDTEST,DC=LAN' => [],
            ],
        );

        return new Annuaire($configuration, $this->client);
    }
}
