<?php

declare(strict_types=1);

namespace Ged\Tests\Sauvegarde;

use PHPUnit\Framework\TestCase;

/**
 * Régression du 12.12.2026 : la sauvegarde de k-ged2 (fonds de 116 Mo) mourait sur « Allowed memory
 * size exhausted » dans PharData::compress(). L'archive doit se faire à mémoire constante : un fonds
 * de 48 Mo incompressible s'archive, se relit et se restitue octet pour octet sous memory_limit=32M.
 */
final class ArchiveMemoireTest extends TestCase
{
    private string $racine;

    protected function setUp(): void
    {
        $this->racine = sys_get_temp_dir() . '/kged-archive-memoire-' . bin2hex(random_bytes(4));
        mkdir($this->racine . '/source/sous dossier', 0775, true);
        mkdir($this->racine . '/sortie', 0775, true);
        for ($i = 0; $i < 3; $i++) {
            $f = fopen($this->racine . '/source/sous dossier/piece-' . $i . '.bin', 'wb');
            for ($j = 0; $j < 16; $j++) {
                fwrite($f, random_bytes(1_048_576));
            }
            fclose($f);
        }
    }

    protected function tearDown(): void
    {
        // Suppression en PHP (et non `rm -rf`) : le test doit aussi passer sous Windows.
        if (!is_dir($this->racine)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->racine, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->racine);
    }

    public function testUnFondsPlusGrosQueLaLimiteMemoireSArchiveEtSeRestitueALIdentique(): void
    {
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $archive = $this->racine . '/sortie/kged-test.tar.gz';
        $restitue = $this->racine . '/restitue';
        $script = sprintf(
            '<?php require %s; \Ged\Sauvegarde\Archive::creer(%s, %s); echo \Ged\Sauvegarde\Archive::lisible(%s) ? "lisible" : "illisible"; \Ged\Sauvegarde\Archive::extraire(%s, %s);',
            var_export($autoload, true),
            var_export($this->racine . '/source', true),
            var_export($archive, true),
            var_export($archive, true),
            var_export($archive, true),
            var_export($restitue, true),
        );
        // Script dans un fichier (et non `php -r`) : la ligne de commande reste valable sous Windows.
        $fichierScript = $this->racine . '/archiver.php';
        file_put_contents($fichierScript, $script);
        exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=32M ' . escapeshellarg($fichierScript) . ' 2>&1', $sortie, $code);

        self::assertSame(0, $code, 'archive sous 32 Mo de mémoire : ' . implode("\n", $sortie));
        self::assertSame('lisible', trim(implode('', $sortie)));
        for ($i = 0; $i < 3; $i++) {
            $relatif = '/sous dossier/piece-' . $i . '.bin';
            self::assertSame(
                hash_file('sha256', $this->racine . '/source' . $relatif),
                hash_file('sha256', $restitue . $relatif),
                'contenu restitué différent : ' . $relatif,
            );
        }
        self::assertSame([], glob($this->racine . '/sortie/.kged-tmp-*') ?: [], 'aucun fichier temporaire ne doit rester');
    }
}
