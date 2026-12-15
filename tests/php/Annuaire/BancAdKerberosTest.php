<?php

declare(strict_types=1);

namespace Ged\Tests\Annuaire;

use Ged\Annuaire\Annuaire;
use Ged\Annuaire\Configuration;
use Ged\Config;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Banc Samba AD réel (podman) : bind LDAPS et ticket Kerberos pour le SPN HTTP/<domaine>.
 *
 * Exige `eval "$(tools/banc-ad.sh env)"` (le banc expose le KDC et le keytab exporté). Groupe `lent` :
 * sauté proprement quand le banc ou les outils Kerberos du poste ne sont pas là.
 */
#[Group('lent')]
final class BancAdKerberosTest extends TestCase
{
    private string $dossier;

    protected function setUp(): void
    {
        foreach (['BANC_AD_URL', 'BANC_AD_KRB5_CONFIG', 'BANC_AD_KEYTAB', 'BANC_AD_SPN', 'BANC_AD_ALICE_MDP'] as $variable) {
            if (getenv($variable) === false || getenv($variable) === '') {
                self::markTestSkipped('Banc AD/Kerberos absent : lancer tools/banc-ad.sh start puis eval "$(tools/banc-ad.sh env)".');
            }
        }
        if (trim((string) shell_exec('command -v kinit 2>/dev/null')) === ''
            || trim((string) shell_exec('command -v kvno 2>/dev/null')) === '') {
            self::markTestSkipped('Outils Kerberos (kinit/kvno) absents sur ce poste.');
        }
        $this->dossier = sys_get_temp_dir() . '/gedv2-banc-kerberos-' . bin2hex(random_bytes(6));
        mkdir($this->dossier, 0700, true);
        putenv('SECURITE_DOSSIER=' . $this->dossier);
        putenv('ANNUAIRE_CLE=' . base64_encode(str_repeat('k', 32)));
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

    public function testUnTicketKerberosReelEstObtenuPourLeSpnEtLeProfilSsoEstLuSansMotDePasse(): void
    {
        $krb5 = (string) getenv('BANC_AD_KRB5_CONFIG');
        $keytab = (string) getenv('BANC_AD_KEYTAB');
        $spn = (string) getenv('BANC_AD_SPN');
        self::assertFileExists($krb5);
        self::assertFileExists($keytab);
        self::assertSame('600', substr(sprintf('%o', (int) fileperms($keytab)), -3), 'le keytab du banc est en 0600');

        $klistKeytab = $this->executer(['klist', '-k', $keytab], $krb5, '');
        self::assertSame(0, $klistKeytab['code'], $klistKeytab['sortie']);
        self::assertStringContainsString($spn . '@GEDTEST.LAN', $klistKeytab['sortie']);

        $ccache = $this->dossier . '/alice.ccache';
        $kinit = $this->executer(['kinit', 'alice@GEDTEST.LAN'], $krb5, (string) getenv('BANC_AD_ALICE_MDP') . "\n", $ccache);
        self::assertSame(0, $kinit['code'], $kinit['sortie']);

        $kvno = $this->executer(['kvno', $spn], $krb5, '', $ccache);
        self::assertSame(0, $kvno['code'], $kvno['sortie']);
        self::assertMatchesRegularExpression('/kvno = [0-9]+/', $kvno['sortie']);

        $klist = $this->executer(['klist'], $krb5, '', $ccache);
        self::assertSame(0, $klist['code'], $klist['sortie']);
        self::assertStringContainsString('krbtgt/GEDTEST.LAN@GEDTEST.LAN', $klist['sortie']);
        self::assertStringContainsString($spn . '@GEDTEST.LAN', $klist['sortie'], 'ticket de service réel');

        // Le SSO n'a pas de mot de passe : le profil et ses groupes viennent de l'annuaire réel.
        $configuration = new Configuration(new Config(dirname(__DIR__, 3)));
        $configuration->enregistrer([
            'actif' => true,
            'serveur' => (string) getenv('BANC_AD_URL'),
            'base_dn' => (string) getenv('BANC_AD_BASE_DN'),
            'compte_service' => (string) getenv('BANC_AD_SERVICE'),
            'secret' => (string) getenv('BANC_AD_SERVICE_MDP'),
            'tls' => 'ldaps',
            'verifier_certificat' => false,
        ]);
        $annuaire = new Annuaire($configuration);
        $profil = $annuaire->profilParIdentifiant('alice@GEDTEST.LAN');
        self::assertNotNull($profil);
        self::assertSame('alice@gedtest.lan', $profil['identifiant']);
        self::assertContains('GG-GED-Direction', $profil['groupes']);
        self::assertNull($annuaire->profilParIdentifiant('carol@GEDTEST.LAN'), 'compte désactivé refusé');
    }

    /**
     * @param list<string> $commande
     * @return array{code:int,sortie:string}
     */
    private function executer(array $commande, string $krb5, string $entree, ?string $ccache = null): array
    {
        $environnement = [
            'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
            'KRB5_CONFIG' => $krb5,
            'KRB5CCNAME' => 'FILE:' . ($ccache ?? $this->dossier . '/vide.ccache'),
            'LC_ALL' => 'C',
        ];
        $descripteurs = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $processus = proc_open($commande, $descripteurs, $tuyaux, null, $environnement);
        self::assertIsResource($processus, 'processus Kerberos non démarré');
        fwrite($tuyaux[0], $entree);
        fclose($tuyaux[0]);
        $sortie = (string) stream_get_contents($tuyaux[1]) . (string) stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);

        return ['code' => proc_close($processus), 'sortie' => $sortie];
    }
}
