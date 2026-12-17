<?php

declare(strict_types=1);

namespace Ged\Tests\Distribution;

use PHPUnit\Framework\TestCase;

/** Canal de diffusion karbonic : seules les instances munies d'une clé valide téléchargent. */
final class CanalCleTest extends TestCase
{
    private string $tmp;
    private string $journal;
    /** @var resource|null */
    private $serveur = null;
    private int $port;
    private string $cle = 'kged_0123456789abcdef0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/canal-cle-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/donnees/archives', 0755, true);
        file_put_contents($this->tmp . '/donnees/versions.json', json_encode(['versions' => [['version' => '9.9.9']]]));
        file_put_contents($this->tmp . '/donnees/archives/kged-9.9.9.tar.gz', 'ARCHIVE');
        $this->journal = $this->tmp . '/journal/diffusion.jsonl';
        $config = ['donnees' => $this->tmp . '/donnees', 'journal' => $this->journal, 'admin_mot_de_passe_hash' => '',
            'cles' => ['waelti' => password_hash($this->cle, PASSWORD_DEFAULT)]];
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
        foreach (glob($this->tmp . '/{*,*/*,*/*/*}', GLOB_BRACE) ?: [] as $f) {
            is_file($f) && unlink($f);
        }
    }

    /** @return array{0:int,1:string} */
    private function get(string $chemin, ?string $cle): array
    {
        $c = curl_init('http://127.0.0.1:' . $this->port . $chemin);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true]);
        if ($cle !== null) {
            curl_setopt($c, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $cle]);
        }
        $corps = (string) curl_exec($c);
        $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);

        return [$code, $corps];
    }

    public function testSansCleRefuse(): void
    {
        foreach (['/versions.json?instance=a', '/archives/kged-9.9.9.tar.gz?instance=a'] as $u) {
            [$code, $corps] = $this->get($u, null);
            self::assertSame(401, $code, $u);
            self::assertStringNotContainsString('9.9.9', $corps);
        }
        self::assertFileDoesNotExist($this->journal);
    }

    public function testMauvaiseCleRefusee(): void
    {
        foreach (['/versions.json?instance=a', '/archives/kged-9.9.9.tar.gz?instance=a'] as $u) {
            [$code, $corps] = $this->get($u, 'kged_mauvaise0123456789abcdef');
            self::assertSame(401, $code, $u);
            self::assertStringNotContainsString('9.9.9', $corps);
        }
    }

    public function testBonneCleServieEtJournaliseLeLibelleSansLaCle(): void
    {
        [$code, $corps] = $this->get('/versions.json?instance=inst1&version=1.0.0', $this->cle);
        self::assertSame(200, $code);
        self::assertStringContainsString('9.9.9', $corps);
        [$code, $corps] = $this->get('/archives/kged-9.9.9.tar.gz?instance=inst1&version=1.0.0', $this->cle);
        self::assertSame(200, $code);
        self::assertSame('ARCHIVE', $corps);

        $journal = (string) file_get_contents($this->journal);
        $lignes = array_map(static fn (string $l): array => json_decode($l, true), array_filter(explode("\n", $journal)));
        self::assertCount(2, $lignes);
        self::assertSame('telechargement', $lignes[1]['evenement']);
        self::assertSame('waelti', $lignes[1]['client']);
        self::assertSame('inst1', $lignes[1]['instance']);
        self::assertStringNotContainsString($this->cle, $journal);
        self::assertStringNotContainsString('Bearer', $journal);
    }

    public function testOutilNouvelleCleImprimeCleEtLigneVerifiable(): void
    {
        $sortie = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/distribution/karbonic/nouvelle-cle.php') . ' acme');
        self::assertSame(1, preg_match('/^(kged_[0-9a-f]{48})$/m', $sortie, $cle));
        self::assertSame(1, preg_match("/'acme' => '(\\\$[^']+)'/", $sortie, $h));
        self::assertTrue(password_verify($cle[1], $h[1]));
    }
}
