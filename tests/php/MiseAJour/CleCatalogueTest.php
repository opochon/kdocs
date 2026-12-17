<?php

declare(strict_types=1);

namespace Ged\Tests\MiseAJour;

use Ged\Config;
use Ged\MiseAJour\ClientCatalogue;
use Ged\MiseAJour\ErreurMiseAJour;
use Ged\MiseAJour\Reglages;
use PHPUnit\Framework\TestCase;

/** Le client envoie la clé du catalogue en Bearer, la lit d'un fichier et ne la divulgue pas. */
final class CleCatalogueTest extends TestCase
{
    public function testLeClientEnvoieLaCleEtNeLaDivulguePasEnCasDeRefus(): void
    {
        $tmp = sys_get_temp_dir() . '/cle-cat-' . bin2hex(random_bytes(4));
        mkdir($tmp);
        $cle = 'kged_abcdef0123456789abcdef0123456789';
        file_put_contents($tmp . '/cle', $cle . "\n");
        file_put_contents($tmp . '/r.php', '<?php if (($_SERVER["HTTP_AUTHORIZATION"] ?? "") === "Bearer ' . $cle . '") { echo json_encode(["versions"=>[]]); } else { http_response_code(401); }');
        $port = random_int(40001, 50000);
        $p = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $tmp . '/r.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 50; ++$i) {
                $s = @fsockopen('127.0.0.1', $port);
                if ($s !== false) {
                    fclose($s);
                    break;
                }
                usleep(100000);
            }
            $url = 'http://127.0.0.1:' . $port . '/versions.json';
            putenv('MAJ_CATALOGUE_CLE_FICHIER=' . $tmp . '/cle');
            $reglages = new Reglages(new Config(dirname(__DIR__, 3)));
            self::assertSame($cle, $reglages->catalogueCle());
            (new ClientCatalogue($reglages))->catalogue($url, 'inst', '1.0.0');

            file_put_contents($tmp . '/cle', 'kged_fausse0123456789abcdef');
            try {
                (new ClientCatalogue($reglages))->catalogue($url, 'inst', '1.0.0');
                self::fail('HTTP 401 attendu');
            } catch (ErreurMiseAJour $e) {
                self::assertStringContainsString('401', $e->getMessage());
                self::assertStringNotContainsString('kged_fausse', $e->getMessage());
            }
        } finally {
            putenv('MAJ_CATALOGUE_CLE_FICHIER');
            proc_terminate($p);
            proc_close($p);
            array_map('unlink', glob($tmp . '/*') ?: []);
            rmdir($tmp);
        }
    }
}
