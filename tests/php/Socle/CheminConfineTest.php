<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Config;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;
use PHPUnit\Framework\TestCase;

/**
 * Constat du juge : le chemin RELATIF devenait absolu sans vérifier le chemin résolu. La décision
 * unique `Fichiers::cheminConfine()` suit les liens symboliques et refuse toute sortie du fonds.
 */
final class CheminConfineTest extends TestCase
{
    private string $racine;
    private string|false $storageAvant;

    protected function setUp(): void
    {
        $this->racine = sys_get_temp_dir() . '/gedv2-confinement-' . bin2hex(random_bytes(4));
        mkdir($this->racine . '/dossier', 0777, true);
        file_put_contents($this->racine . '/dossier/piece.pdf', "%PDF-1.4\nfictif\n");
        $this->storageAvant = getenv('STORAGE_ROOT');
        putenv('STORAGE_ROOT=' . $this->racine);
    }

    protected function tearDown(): void
    {
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        $this->supprimer($this->racine);
    }

    public function testUnCheminRelatifInterneResteSousLaRacine(): void
    {
        $chemin = Fichiers::cheminConfine($this->racine, 'dossier/piece.pdf');

        self::assertNotNull($chemin);
        self::assertSame(realpath($this->racine . '/dossier/piece.pdf'), realpath($chemin));
    }

    public function testLesCheminsQuiSortentSontRefuses(): void
    {
        foreach (['../secret.pdf', '/etc/passwd', 'dossier/../../secret.pdf', 'C:/Windows/win.ini'] as $evasion) {
            self::assertNull(Fichiers::cheminConfine($this->racine, $evasion), $evasion);
        }
    }

    public function testUnLienSymboliqueQuiSortDeLaRacineEstRefuse(): void
    {
        if (!@symlink('/etc/passwd', $this->racine . '/evasion.pdf')
            || !@symlink('/etc', $this->racine . '/evasion')) {
            self::markTestSkipped('liens symboliques indisponibles sur ce système de fichiers');
        }

        self::assertNull(Fichiers::cheminConfine($this->racine, 'evasion.pdf'),
            'un fichier symbolique vers /etc ne se sert pas');
        self::assertNull(Fichiers::cheminConfine($this->racine, 'evasion/passwd'),
            'un dossier symbolique vers /etc ne se traverse pas');
    }

    public function testLeCheminAbsoluDuFondsUtiliseLaMemeDecision(): void
    {
        if (!@symlink('/etc', $this->racine . '/evasion')) {
            self::markTestSkipped('liens symboliques indisponibles sur ce système de fichiers');
        }
        $depot = new DepotFichiers(new Config(dirname(__DIR__, 3)));

        $this->expectException(\InvalidArgumentException::class);
        $depot->cheminAbsolu('evasion/passwd');
    }

    private function supprimer(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            if (is_link($f->getPathname()) || $f->isFile()) {
                unlink($f->getPathname());
            } else {
                rmdir($f->getPathname());
            }
        }
        rmdir($chemin);
    }
}
