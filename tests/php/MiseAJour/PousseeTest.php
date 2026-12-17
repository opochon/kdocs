<?php

declare(strict_types=1);

namespace Ged\Tests\MiseAJour;

use Ged\Config;
use Ged\MiseAJour\Catalogue;
use Ged\MiseAJour\ErreurMiseAJour;
use Ged\MiseAJour\Installation;
use Ged\MiseAJour\MiseAJour;
use Ged\MiseAJour\Reglages;
use PHPUnit\Framework\TestCase;

/**
 * Inventaire envoyé au portail et version poussée lue puis appliquée par l'instance.
 * Faux serveur : le vrai point d'accès distribution/karbonic (serveur PHP intégré, catalogue signé de test).
 */
final class PousseeTest extends TestCase
{
    private string $bac;
    /** @var array<string, string|false> */
    private array $avant = [];
    /** @var resource|null */
    private $serveur = null;
    /** @var array<string,mixed> */
    private array $configPortail = [];
    private string $cle = 'kged_0123456789abcdef0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/distribution/karbonic/lib.php';
        $this->bac = sys_get_temp_dir() . '/gedv2-pousse-' . bin2hex(random_bytes(5));
        mkdir($this->bac . '/opt/0.7.0-rc2', 0755, true);
        file_put_contents($this->bac . '/opt/0.7.0-rc2/produit.json', "{\"version\":\"0.7.0-rc2\"}\n");
        symlink($this->bac . '/opt/0.7.0-rc2', $this->bac . '/opt/courant');
        mkdir($this->bac . '/maj', 0700, true);
        mkdir($this->bac . '/portail/donnees/archives', 0755, true);

        $paire = sodium_crypto_sign_keypair();
        $secrete = sodium_crypto_sign_secretkey($paire);
        file_put_contents($this->bac . '/pub.pub', "kged-ed25519-v1\n" . base64_encode(sodium_crypto_sign_publickey($paire)) . "\n");
        $versions = [];
        foreach (['0.7.0-rc3', '0.7.0'] as $v) {
            $h = hash('sha256', 'archive-' . $v);
            $versions[] = ['version' => $v, 'date' => '2026-12-01', 'empreinte' => $h,
                'signature' => base64_encode(sodium_crypto_sign_detached("kged-ed25519-v1\n$v\n$h\n", $secrete)),
                'archive' => "archives/kged-$v.tar.gz", 'migrations' => [], 'notes' => '', 'version_minimale' => '0.0.0'];
            file_put_contents($this->bac . "/portail/donnees/archives/kged-$v.tar.gz", 'pas-une-vraie-archive-' . $v);
        }
        file_put_contents($this->bac . '/portail/donnees/versions.json', json_encode(['versions' => $versions]));
        file_put_contents($this->bac . '/cle', $this->cle . "\n");
        $this->configPortail = [
            'donnees' => $this->bac . '/portail/donnees', 'journal' => $this->bac . '/portail/journal/diffusion.jsonl',
            'admin_mot_de_passe_hash' => '', 'cle_publique' => $this->bac . '/pub.pub',
            'cles' => ['acme' => password_hash($this->cle, PASSWORD_DEFAULT)],
        ];
        file_put_contents($this->bac . '/config.php', '<?php return ' . var_export($this->configPortail, true) . ';');
        $racine = dirname(__DIR__, 3) . '/distribution/karbonic';
        $port = random_int(20000, 40000);
        $this->serveur = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $racine, $racine . '/index.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['KGED_KARBONIC_CONFIG' => $this->bac . '/config.php'],
        );
        for ($i = 0; $i < 50; ++$i) {
            $s = @fsockopen('127.0.0.1', $port);
            if ($s !== false) {
                fclose($s);
                break;
            }
            usleep(100000);
        }
        $this->poser('MAJ_OPT', $this->bac . '/opt');
        $this->poser('MAJ_COURANT', $this->bac . '/opt/courant');
        $this->poser('MAJ_DOSSIER', $this->bac . '/maj');
        $this->poser('MAJ_ESPACE_LIBRE_SIMULE', '');
        $this->poser('MAJ_CATALOGUE_CLE_FICHIER', $this->bac . '/cle');
        $this->poser('MAJ_CLE_PUBLIQUE', $this->bac . '/pub.pub');
        $this->poser('MISE_A_JOUR_MODE', 'avertir');
        $this->poser('MISE_A_JOUR_DEBUT', '02:00');
        $this->poser('MISE_A_JOUR_FIN', '05:00');
        $this->poser('INSTANCE_ID', 'inst-pousse-1');
        $this->poser('CLIENT_LIBELLE', 'Acme SA');
        $this->poser('CATALOGUE_URL', 'http://127.0.0.1:' . $port . '/versions.json');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->serveur)) {
            proc_terminate($this->serveur);
            proc_close($this->serveur);
        }
        foreach ($this->avant as $cle => $valeur) {
            $valeur === false ? putenv($cle) : putenv($cle . '=' . $valeur);
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->bac, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->bac);
    }

    private function poser(string $cle, string $valeur): void
    {
        $this->avant[$cle] = getenv($cle);
        $valeur === '' ? putenv($cle) : putenv($cle . '=' . $valeur);
    }

    private function service(): MiseAJour
    {
        $config = new Config(dirname(__DIR__, 3));
        $reglages = new Reglages($config);
        $installation = new Installation($config, $reglages, static fn (string $c): int => 100_000_000, static fn (array $a, ?string $f, int $t): array => ['code' => 0, 'sortie' => '', 'erreur' => '']);

        return new MiseAJour($config, $reglages, $installation);
    }

    /** @return list<array<string,mixed>> événements de diffusion vus par le portail */
    private function evenementsPortail(): array
    {
        $fichier = $this->bac . '/portail/journal/diffusion.jsonl';

        return is_file($fichier) ? array_map(static fn (string $l): array => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($fichier)))) : [];
    }

    private function telechargementsDe(string $version): int
    {
        return count(array_filter($this->evenementsPortail(), static fn (array $e): bool => $e['evenement'] === 'telechargement' && $e['version_demandee'] === $version));
    }

    /** @return array{0:string,1:?string} [etat de auto, erreur] */
    private function auto(string $maintenant): array
    {
        try {
            $r = $this->service()->auto(['maintenant' => $maintenant]);

            return [(string) $r['etat'], null];
        } catch (ErreurMiseAJour $e) {
            return ['erreur', $e->getMessage()];
        }
    }

    private function pousser(string $version, string $mode = 'immediat'): void
    {
        self::assertNull(\karbonic_fixer_cible($this->configPortail, 'instances', 'inst-pousse-1', $version, $mode));
    }

    public function testLInventaireEstEnvoyeAuPortail(): void
    {
        $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
        file_put_contents($reglages->cheminDerniere(), json_encode(['resultat' => 'reussie', 'version_precedente' => '0.6.9', 'date' => '2026-12-10T03:00:00+00:00']));
        $reglages->journaliser(['action' => 'appliquer', 'etape' => 'migration', 'resultat' => 'echec', 'cause' => 'x']);
        $etat = $this->service()->verifier();
        self::assertSame('0.7.0', $etat['version_disponible']);

        $parc = json_decode((string) file_get_contents($this->bac . '/portail/journal/parc.json'), true);
        $fiche = $parc['instances']['inst-pousse-1'];
        self::assertSame('acme', $fiche['client']);
        self::assertSame('Acme SA', $fiche['libelle']);
        self::assertSame(gethostname(), $fiche['hote']);
        self::assertSame('0.7.0-rc2', $fiche['version']);
        self::assertSame('0.6.9', $fiche['precedente']);
        self::assertSame('echec', $fiche['resultat']);
        self::assertSame('migration', $fiche['etape']);
        self::assertSame(['0.7.0-rc2'], array_column($fiche['historique'], 'version'));
        // Rien d'autre que l'identité technique : pas de clé, pas de chemin.
        $brut = (string) file_get_contents($this->bac . '/portail/journal/parc.json');
        self::assertStringNotContainsString($this->cle, $brut);
        self::assertStringNotContainsString($this->bac, $brut);
    }

    public function testVersionPousseeLueEtAppliqueeMemeEnModeAvertirSansAttendreLaNuit(): void
    {
        // Sans cible : mode « avertir » → rien ne se passe.
        self::assertSame('ignore', $this->auto('2026-12-17T12:00:00+01:00')[0]);
        self::assertSame(0, $this->telechargementsDe('0.7.0-rc3'));

        $this->pousser('0.7.0-rc3', 'immediat');
        $etat = $this->service()->verifier();
        self::assertSame(['version' => '0.7.0-rc3', 'mode' => 'immediat'], $etat['cible_poussee']);
        // Midi, hors fenêtre : la poussée « immédiate » est appliquée avec le mécanisme existant — l'archive de
        // la version CIBLE (et non la plus récente, 0.7.0) est demandée, puis contrôlée (ici refusée : fausse archive).
        [$etat, $erreur] = $this->auto('2026-12-17T12:00:00+01:00');
        self::assertSame('erreur', $etat);
        self::assertNotNull($erreur);
        self::assertSame(1, $this->telechargementsDe('0.7.0-rc3'));
        self::assertSame(0, $this->telechargementsDe('0.7.0'));
        $derniere = json_decode((string) file_get_contents($this->bac . '/maj/derniere.json'), true);
        self::assertSame('0.7.0-rc3', $derniere['version_nouvelle']);
    }

    public function testPousseeDeNuitAttendLaFenetre(): void
    {
        $this->pousser('0.7.0-rc3', 'nuit');
        $this->service()->verifier();
        [$etat] = $this->auto('2026-12-17T12:00:00+01:00');
        self::assertSame('differe', $etat);
        self::assertSame(0, $this->telechargementsDe('0.7.0-rc3'));
        [$etat] = $this->auto('2026-12-17T03:00:00+01:00');
        self::assertSame('erreur', $etat);
        self::assertSame(1, $this->telechargementsDe('0.7.0-rc3'));
    }

    public function testCibleRetireeRienNeSePasse(): void
    {
        $this->pousser('0.7.0-rc3', 'immediat');
        $this->service()->verifier();
        $this->pousser('', 'immediat'); // retrait
        $etat = $this->service()->verifier();
        self::assertNull($etat['cible_poussee']);
        self::assertSame('ignore', $this->auto('2026-12-17T12:00:00+01:00')[0]);
        self::assertSame(0, $this->telechargementsDe('0.7.0-rc3'));
        self::assertSame(0, $this->telechargementsDe('0.7.0'));
    }

    public function testUneCiblePerimeeOuInconnueDuCatalogueEstIgnoree(): void
    {
        // Vérification vieille de plus d'une heure : on n'applique pas sur une information périmée.
        $this->pousser('0.7.0-rc3', 'immediat');
        $service = $this->service();
        $service->verifier();
        $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
        $etat = $reglages->lireEtat();
        $etat['verifie_le'] = gmdate(DATE_ATOM, time() - 7200);
        $reglages->ecrireEtat($etat);
        self::assertSame('ignore', $this->auto('2026-12-17T12:00:00+01:00')[0]);
        self::assertSame(0, $this->telechargementsDe('0.7.0-rc3'));

        // Un portail qui désignerait une version absente du catalogue : cible ignorée côté instance.
        $json = (string) file_get_contents($this->bac . '/portail/donnees/versions.json');
        $catalogue = Catalogue::depuisJson((string) json_encode(['versions' => json_decode($json, true)['versions'], 'poussee' => ['version' => '9.9.9', 'mode' => 'immediat']]));
        self::assertNull($catalogue->poussee());
    }

    public function testLaVerificationTourneToutesLes15MinutesEtLesCommandesDeTirageExistent(): void
    {
        $installeur = (string) file_get_contents(dirname(__DIR__, 3) . '/tools/installer/installer-ubuntu.sh');
        self::assertMatchesRegularExpression('#\\*/15 \\* \\* \\* \\* GED_ENV=%s .*mise-a-jour\\.php verifier#', $installeur);
        self::assertStringNotContainsString("'15 6 * * * GED_ENV", $installeur);
        self::assertStringContainsString('verifier|telecharger|appliquer|revenir|auto|reprendre', $installeur, 'kged-maj verifier / appliquer');
    }
}
