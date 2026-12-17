<?php

declare(strict_types=1);

namespace Ged\Tests\Distribution;

use PHPUnit\Framework\TestCase;

/** Parc : inventaire reçu et affiché, retard à 48 h, cible poussée (signée) ou retirée. */
final class ParcTest extends TestCase
{
    private string $tmp;
    /** @var resource|null */
    private $serveur = null;
    private int $port;
    private string $cle = 'kged_0123456789abcdef0123456789abcdef0123456789abcdef';
    private string $cleB = 'kged_fedcba9876543210fedcba9876543210fedcba9876543210';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/parc-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/donnees/archives', 0755, true);
        $paire = sodium_crypto_sign_keypair();
        $secrete = sodium_crypto_sign_secretkey($paire);
        file_put_contents($this->tmp . '/pub.pub', "kged-ed25519-v1\n" . base64_encode(sodium_crypto_sign_publickey($paire)) . "\n");
        $versions = [];
        foreach (['1.0.0', '1.1.0', '1.2.0'] as $v) {
            $h = hash('sha256', $v);
            $versions[] = ['version' => $v, 'date' => '2026-12-01', 'empreinte' => $h,
                'signature' => base64_encode(sodium_crypto_sign_detached("kged-ed25519-v1\n$v\n$h\n", $secrete)),
                'archive' => "archives/kged-$v.tar.gz", 'migrations' => [], 'notes' => '', 'version_minimale' => '0.0.0'];
        }
        // 1.3.0 : signature bien formée mais fausse (non signée par la clé de diffusion).
        $h = hash('sha256', '1.3.0');
        $versions[] = ['version' => '1.3.0', 'date' => '2026-12-02', 'empreinte' => $h,
            'signature' => base64_encode(random_bytes(64)), 'archive' => 'archives/kged-1.3.0.tar.gz',
            'migrations' => [], 'notes' => '', 'version_minimale' => '0.0.0'];
        file_put_contents($this->tmp . '/donnees/versions.json', json_encode(['versions' => $versions]));
        $config = [
            'donnees' => $this->tmp . '/donnees', 'journal' => $this->tmp . '/journal/diffusion.jsonl',
            'admin_mot_de_passe_hash' => password_hash('secret-admin', PASSWORD_DEFAULT),
            'cle_publique' => $this->tmp . '/pub.pub',
            'cles' => ['acme' => password_hash($this->cle, PASSWORD_DEFAULT), 'beta' => password_hash($this->cleB, PASSWORD_DEFAULT)],
        ];
        file_put_contents($this->tmp . '/config.php', '<?php return ' . var_export($config, true) . ';');
        $racine = getenv('KARBONIC_DIR') ?: dirname(__DIR__, 3) . '/distribution/karbonic';
        $this->port = random_int(20000, 40000);
        $this->serveur = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', $racine, $racine . '/index.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['KGED_KARBONIC_CONFIG' => $this->tmp . '/config.php'],
        );
        for ($i = 0; $i < 50; ++$i) {
            $s = @fsockopen('127.0.0.1', $this->port);
            if ($s !== false) {
                fclose($s);
                break;
            }
            usleep(100000);
        }
    }

    protected function tearDown(): void
    {
        if (is_resource($this->serveur)) {
            proc_terminate($this->serveur);
            proc_close($this->serveur);
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->tmp);
    }

    /** @return array{0:int,1:string} */
    private function http(string $chemin, ?string $cle = null, ?array $post = null, ?string $jar = null): array
    {
        $c = curl_init('http://127.0.0.1:' . $this->port . $chemin);
        curl_setopt($c, CURLOPT_RETURNTRANSFER, true);
        if ($cle !== null) {
            curl_setopt($c, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $cle]);
        }
        if ($post !== null) {
            curl_setopt($c, CURLOPT_POST, true);
            curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        if ($jar !== null) {
            curl_setopt($c, CURLOPT_COOKIEJAR, $jar);
            curl_setopt($c, CURLOPT_COOKIEFILE, $jar);
        }
        $corps = (string) curl_exec($c);

        return [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), $corps];
    }

    /** @param array<string,string> $inv */
    private function verifier(string $instance, array $inv = [], ?string $cle = null): array
    {
        $q = http_build_query(['instance' => $instance] + $inv + ['version' => '1.0.0']);
        [$code, $corps] = $this->http('/versions.json?' . $q, $cle ?? $this->cle);
        self::assertSame(200, $code);

        return json_decode($corps, true);
    }

    private function jar(): string
    {
        $jar = $this->tmp . '/cookies';
        $this->http('/admin.php', null, ['mot_de_passe' => 'secret-admin'], $jar);

        return $jar;
    }

    private function csrf(string $jar): string
    {
        [, $page] = $this->http('/admin.php', null, null, $jar);
        self::assertSame(1, preg_match('/name="csrf" value="([0-9a-f]{32})"/', $page, $m), 'jeton CSRF dans la page');

        return $m[1];
    }

    private function pousser(string $jar, string $portee, string $cle, string $version, string $mode = 'nuit'): array
    {
        return $this->http('/admin.php', null, ['action' => 'cible', 'csrf' => $this->csrf($jar), 'portee' => $portee,
            'cle' => $cle, 'version' => $version, 'mode' => $mode], $jar);
    }

    public function testInventaireRecuEtAffiche(): void
    {
        $this->verifier('inst-a1', ['libelle' => 'Acme SA', 'hote' => 'srv-acme', 'precedente' => '0.9.0',
            'resultat' => 'echec', 'etape' => 'migration', 'resultat_le' => '2026-12-16T22:00:00Z']);
        $parc = json_decode((string) file_get_contents($this->tmp . '/journal/parc.json'), true);
        self::assertSame('srv-acme', $parc['instances']['inst-a1']['hote']);
        self::assertSame('acme', $parc['instances']['inst-a1']['client']);
        self::assertSame('echec', $parc['instances']['inst-a1']['resultat']);

        [, $page] = $this->http('/admin.php', null, null, $this->jar());
        self::assertStringContainsString('srv-acme', $page);
        self::assertStringContainsString('inst-a1', $page);
        self::assertStringContainsString('migration', $page);
        self::assertStringContainsString('échec', $page);
        self::assertStringNotContainsString('en retard', $page, 'vue à l’instant : pas en retard');
        // Aucune donnée documentaire ni clé dans l'état du parc.
        self::assertStringNotContainsString($this->cle, (string) file_get_contents($this->tmp . '/journal/parc.json'));
    }

    public function testInstanceNonVueDepuis48hMarqueeEnRetard(): void
    {
        require_once dirname(__DIR__, 3) . '/distribution/karbonic/lib.php';
        $now = 1_800_000_000;
        self::assertTrue(\karbonic_en_retard(gmdate('Y-m-d\TH:i:s\Z', $now - 48 * 3600 - 60), $now));
        self::assertFalse(\karbonic_en_retard(gmdate('Y-m-d\TH:i:s\Z', $now - 47 * 3600), $now));
        self::assertTrue(\karbonic_en_retard('', $now));

        $this->verifier('inst-vieille');
        $fichier = $this->tmp . '/journal/parc.json';
        $parc = json_decode((string) file_get_contents($fichier), true);
        $parc['instances']['inst-vieille']['vue_le'] = gmdate('Y-m-d\TH:i:s\Z', time() - 72 * 3600);
        file_put_contents($fichier, json_encode($parc));
        $this->verifier('inst-fraiche');
        [, $page] = $this->http('/admin.php', null, null, $this->jar());
        self::assertSame(1, substr_count($page, 'en retard</span>'));
        self::assertMatchesRegularExpression('/inst-vieille.*?en retard/s', $page);
    }

    public function testFiltreParClientEtHistoriqueDesVersions(): void
    {
        $this->verifier('inst-a1');
        $this->verifier('inst-b1', [], $this->cleB);
        $q = http_build_query(['instance' => 'inst-a1', 'version' => '1.1.0']);
        $this->http('/versions.json?' . $q, $this->cle);
        $jar = $this->jar();
        [, $page] = $this->http('/admin.php?client=beta', null, null, $jar);
        self::assertStringContainsString('inst-b1', $page);
        self::assertStringNotContainsString('inst-a1', $page);
        [, $page] = $this->http('/admin.php?instance=inst-a1', null, null, $jar);
        self::assertStringContainsString('Historique des versions', $page);
        self::assertMatchesRegularExpression('/id="historique".*1\.1\.0.*1\.0\.0/s', $page);
    }

    public function testCiblePousseeServieEtRetiree(): void
    {
        $this->verifier('inst-a1');
        $jar = $this->jar();
        [$code] = $this->pousser($jar, 'instances', 'inst-a1', '1.2.0', 'immediat');
        self::assertSame(200, $code);
        $rep = $this->verifier('inst-a1');
        self::assertSame(['version' => '1.2.0', 'mode' => 'immediat'], $rep['poussee']);
        self::assertArrayNotHasKey('poussee', $this->verifier('inst-autre'), 'une autre instance n’est pas visée');

        // Cible au niveau du client : toutes ses instances, pas celles d'un autre client.
        $this->pousser($jar, 'clients', 'beta', '1.1.0');
        self::assertSame('1.1.0', $this->verifier('inst-b1', [], $this->cleB)['poussee']['version']);
        self::assertArrayNotHasKey('poussee', $this->verifier('inst-a2'));

        // Retrait : plus rien n'est poussé.
        [$code] = $this->pousser($jar, 'instances', 'inst-a1', '');
        self::assertSame(200, $code);
        self::assertArrayNotHasKey('poussee', $this->verifier('inst-a1'));
    }

    public function testCibleNonSigneeOuAbsenteRefusee(): void
    {
        $jar = $this->jar();
        foreach (['1.3.0' => 'non signée|invalide', '9.9.9' => 'absente du catalogue'] as $version => $raison) {
            [$code, $page] = $this->pousser($jar, 'instances', 'inst-a1', (string) $version);
            self::assertSame(422, $code, (string) $version);
            self::assertMatchesRegularExpression('/Cible refusée.*(' . $raison . ')/', $page);
            self::assertArrayNotHasKey('poussee', $this->verifier('inst-a1'));
        }
        self::assertFileDoesNotExist($this->tmp . '/journal/cibles.json');

        // Défense en profondeur : une cible non signée écrite à la main n'est jamais servie.
        file_put_contents($this->tmp . '/journal/cibles.json', json_encode(['instances' => ['inst-a1' => ['version' => '1.3.0', 'mode' => 'nuit']]]));
        self::assertArrayNotHasKey('poussee', $this->verifier('inst-a1'));
    }

    public function testPousserExigeLaSessionEtLeJetonCsrf(): void
    {
        [, $page] = $this->http('/admin.php', null, ['action' => 'cible', 'portee' => 'instances', 'cle' => 'x', 'version' => '1.2.0']);
        self::assertStringContainsString('Mot de passe', $page, 'sans session : page de connexion');
        self::assertFileDoesNotExist($this->tmp . '/journal/cibles.json');
        $jar = $this->jar();
        [$code] = $this->http('/admin.php', null, ['action' => 'cible', 'csrf' => 'faux', 'portee' => 'instances', 'cle' => 'x', 'version' => '1.2.0'], $jar);
        self::assertSame(403, $code);
        self::assertFileDoesNotExist($this->tmp . '/journal/cibles.json');
    }
}
