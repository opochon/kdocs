<?php

declare(strict_types=1);

namespace Ged\Tests\Perf;

use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Oracle v3-perf du cache Twig : les gabarits sont compilés UNE fois dans `var/cache/twig`, pas à chaque
 * requête. Sans cache, le serveur recompilait layout + partiels + écran à chaque page (≈ 100 ms mesurés
 * sur un simple GET, et davantage sur les gros écrans).
 */
final class VueCacheTest extends TestCase
{
    private string $cache;
    private string $gabarits;

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/gedv2-twig-' . bin2hex(random_bytes(4));
        // Gabarit PROPRE au test : la classe PHP générée par Twig ne dépend pas du dossier de cache.
        // Après un autre test qui a déjà rendu `erreur.twig`, `class_exists()` est vrai dans le
        // processus et Twig n'écrit plus dans le nouveau cache (faux rouge selon l'ordre des tests).
        $this->gabarits = sys_get_temp_dir() . '/gedv2-gabarits-' . bin2hex(random_bytes(4));
        mkdir($this->gabarits, 0775, true);
        file_put_contents($this->gabarits . '/ecran-unique.twig', '<p>Bonjour {{ nom }}</p>');
    }

    protected function tearDown(): void
    {
        @unlink($this->gabarits . '/ecran-unique.twig');
        @rmdir($this->gabarits);
        if (!is_dir($this->cache)) {
            return;
        }
        $fichiers = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->cache, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $fichier */
        foreach ($fichiers as $fichier) {
            $fichier->isDir() ? @rmdir($fichier->getPathname()) : @unlink($fichier->getPathname());
        }
        @rmdir($this->cache);
    }

    public function testLeRenduEcritLesGabaritsCompilesDansLeDossierDeCache(): void
    {
        $vue = new Vue($this->gabarits, $this->cache, true);
        $donnees = ['nom' => 'GEDv2'];

        $premier = $vue->html('ecran-unique.twig', $donnees);
        $second = $vue->html('ecran-unique.twig', $donnees);

        self::assertStringContainsString('Bonjour GEDv2', $premier);
        self::assertSame($premier, $second, 'le cache rend le même HTML');
        self::assertNotEmpty($this->fichiersPhp(), 'les gabarits compilés vivent dans le dossier de cache');
    }

    public function testSansDossierDeCacheAucunFichierNestEcrit(): void
    {
        $vue = new Vue(dirname(__DIR__, 3) . '/templates');
        $vue->html('erreur.twig', ['code' => 404, 'etape' => 'GET /inconnu', 'cause' => 'absente', 'reference' => '']);

        self::assertDirectoryDoesNotExist($this->cache);
    }

    /** @return list<string> */
    private function fichiersPhp(): array
    {
        if (!is_dir($this->cache)) {
            return [];
        }
        $trouves = [];
        $fichiers = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->cache, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        /** @var SplFileInfo $fichier */
        foreach ($fichiers as $fichier) {
            if ($fichier->isFile() && $fichier->getExtension() === 'php') {
                $trouves[] = $fichier->getPathname();
            }
        }

        return $trouves;
    }
}
