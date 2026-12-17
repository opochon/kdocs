<?php

declare(strict_types=1);

namespace Ged\Tests\MiseAJour;

use Ged\MiseAJour\Archive;
use Ged\MiseAJour\ErreurMiseAJour;
use PHPUnit\Framework\TestCase;

final class ArchiveTest extends TestCase
{
    private string $bac;

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-maj-archive-' . bin2hex(random_bytes(5));
        mkdir($this->bac . '/source/src', 0755, true);
        mkdir($this->bac . '/source/distribution/karbonic', 0755, true);
        file_put_contents($this->bac . '/source/produit.json', "{\"version\":\"0.7.0-rc3\"}\n");
        file_put_contents($this->bac . '/source/src/Exemple.php', "<?php\nreturn 'exemple';\n");
        file_put_contents($this->bac . '/source/distribution/karbonic/cle-publique.pub', "cle\n");
    }

    protected function tearDown(): void
    {
        self::supprimer($this->bac);
    }

    public function testArchiveReproductibleEtExtractionFidele(): void
    {
        $un = $this->bac . '/un.tar.gz';
        $deux = $this->bac . '/deux.tar.gz';
        Archive::empaqueter($this->bac . '/source', $un);
        Archive::empaqueter($this->bac . '/source', $deux);
        self::assertSame(hash_file('sha256', $un), hash_file('sha256', $deux), 'deux empaquetages du même arbre doivent être identiques');
        self::assertSame(0, strpos((string) file_get_contents($un), "\x1f\x8b"));

        $destination = $this->bac . '/extrait';
        $resultat = Archive::extraire($un, $destination);
        self::assertGreaterThan(0, $resultat['octets']);
        self::assertSame("<?php\nreturn 'exemple';\n", file_get_contents($destination . '/src/Exemple.php'));
        self::assertFileExists($destination . '/distribution/karbonic/cle-publique.pub');
        self::assertSame(
            filesize($this->bac . '/source/src/Exemple.php') + filesize($this->bac . '/source/produit.json')
                + filesize($this->bac . '/source/distribution/karbonic/cle-publique.pub'),
            Archive::tailleDecompressee($un),
        );
    }

    public function testRefuseUnCheminQuiSortDuDossierCible(): void
    {
        $archive = $this->bac . '/piege.tar.gz';
        file_put_contents($archive, gzencode($this->tar(['../evasion.txt' => 'danger'])));
        try {
            Archive::extraire($archive, $this->bac . '/cible');
            self::fail('un chemin .. doit être refusé');
        } catch (ErreurMiseAJour $e) {
            self::assertStringContainsString('hors dossier cible', $e->getMessage());
            self::assertTrue($e->refus);
        }
        self::assertFileDoesNotExist($this->bac . '/evasion.txt');
        self::assertFileDoesNotExist($this->bac . '/cible/../evasion.txt');
    }

    public function testRefuseUnLienSymboliqueDansLArchive(): void
    {
        $archive = $this->bac . '/lien.tar.gz';
        $entete = $this->entete('lien', 0, '2', '');
        file_put_contents($archive, gzencode($entete . str_repeat("\0", 1024)));
        $this->expectException(ErreurMiseAJour::class);
        $this->expectExceptionMessage('type d’entrée tar interdit');
        Archive::extraire($archive, $this->bac . '/cible');
    }

    /** @param array<string, string> $fichiers */
    private function tar(array $fichiers): string
    {
        $contenu = '';
        foreach ($fichiers as $nom => $donnees) {
            $contenu .= $this->entete($nom, strlen($donnees), '0', $donnees);
            $bourrage = (512 - (strlen($donnees) % 512)) % 512;
            $contenu .= str_repeat("\0", $bourrage);
        }

        return $contenu . str_repeat("\0", 1024);
    }

    private function entete(string $nom, int $taille, string $type, string $donnees): string
    {
        $entete = str_pad($nom, 100, "\0")
            . sprintf('%07o', 0644) . "\0"
            . "0000000\0"
            . "0000000\0"
            . sprintf('%011o', $taille) . "\0"
            . "00000000000\0"
            . '        '
            . $type
            . str_pad('', 100, "\0")
            . "ustar\0"
            . '00'
            . str_pad('', 32, "\0")
            . str_pad('', 32, "\0")
            . "0000000\0"
            . "0000000\0"
            . str_pad('', 155, "\0")
            . str_pad('', 12, "\0");
        $somme = 0;
        for ($i = 0; $i < 512; ++$i) {
            $somme += ord($entete[$i]);
        }
        $entete = substr_replace($entete, sprintf('%06o', $somme) . "\0 ", 148, 8);

        return $entete . $donnees;
    }

    private static function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        foreach (scandir($dossier) ?: [] as $element) {
            if ($element === '.' || $element === '..') {
                continue;
            }
            $chemin = $dossier . '/' . $element;
            is_dir($chemin) && !is_link($chemin) ? self::supprimer($chemin) : @unlink($chemin);
        }
        @rmdir($dossier);
    }
}
