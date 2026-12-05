<?php

declare(strict_types=1);

namespace Ged\Tests\SourcesDistantes;

use Ged\SourcesDistantes\CacheVignettes;
use PHPUnit\Framework\TestCase;

/** Le cache a un plafond global, évince les plus anciennes (LRU) et son occupation reste bornée. */
final class CacheVignettesTest extends TestCase
{
    use SupportSources;

    protected function setUp(): void
    {
        $this->setUpSources();
    }

    protected function tearDown(): void
    {
        putenv('SOURCES_VIGNETTE_MAX_KO');
        $this->tearDownSources();
    }

    public function testLePlafondGlobalEvinceLesPlusAnciennesEtLaLectureRajeunit(): void
    {
        $sourceId = $this->creerSource();
        $cache = new CacheVignettes($this->config, $this->pdo, $this->racine . '/cache', 1100);
        $a = $cache->poser($sourceId, 'a', 'A.txt', 'text/plain');
        // Une vignette pèse ~300 octets : deux tiennent, la troisième doit évincer la plus ancienne.
        $b = $cache->poser($sourceId, 'b', 'B.txt', 'text/plain');
        $cache->lire($a['chemin']);              // A redevient la plus récente
        $c = $cache->poser($sourceId, 'c', 'C.txt', 'text/plain');

        self::assertLessThanOrEqual(1100, $cache->occupation());
        self::assertFileExists($a['chemin'], 'A a été relue : elle reste');
        self::assertFileExists($c['chemin']);
        self::assertFileDoesNotExist($b['chemin'], 'B, la plus ancienne, est évincée');
        self::assertSame(1, $c['evincees']);
    }

    public function testUneVignetteTropGrandeEstRefuseeEtViderNeSupprimeAucuneDonneeUtilisateur(): void
    {
        putenv('SOURCES_VIGNETTE_MAX_KO=1');
        $config = new \Ged\Config(dirname(__DIR__, 3));
        $sourceId = $this->creerSource();
        $cache = new CacheVignettes($config, $this->pdo, $this->racine . '/cache', 10_000);
        $this->expectExceptionMessage('plafond');
        $cache->poser($sourceId, 'x', 'X.txt', 'text/plain', str_repeat('x', 2000));
    }

    public function testViderLeCacheLaisseLesLignesCommeTrace(): void
    {
        $sourceId = $this->creerSource();
        $cache = new CacheVignettes($this->config, $this->pdo, $this->racine . '/cache', 10_000);
        $cache->poser($sourceId, 'a', 'A.txt', 'text/plain');
        $n = $cache->vider();

        self::assertSame(1, $n);
        self::assertSame(0, $cache->occupation());
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM sources_cache')->fetchColumn(),
            'la ligne reste marquée évincée, aucune suppression SQL de donnée');
    }
}
