<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Assets;
use Ged\Ui\Statique;
use PHPUnit\Framework\TestCase;

/**
 * Oracle v3-perf du service statique de développement (`php -S`) : mêmes en-têtes que la configuration
 * Apache de production — cache long pour une URL empreintée, ETag, 304, compression gzip, et AUCUNE
 * sortie du dossier public (un `../` ne lit pas un fichier du dépôt).
 */
final class StatiqueTest extends TestCase
{
    private string $racine;

    protected function setUp(): void
    {
        $this->racine = sys_get_temp_dir() . '/gedv2-statique-' . bin2hex(random_bytes(4));
        mkdir($this->racine . '/assets/css', 0775, true);
        file_put_contents($this->racine . '/assets/css/ged.css', str_repeat('body{color:#123456}', 200));
        file_put_contents($this->racine . '/secret.txt', 'jamais servi');
    }

    protected function tearDown(): void
    {
        @unlink($this->racine . '/assets/css/ged.css');
        @unlink($this->racine . '/secret.txt');
        @rmdir($this->racine . '/assets/css');
        @rmdir($this->racine . '/assets');
        @rmdir($this->racine);
    }

    public function testUneUrlEmpreinteeRepondAvecUnCacheLongEtCompresse(): void
    {
        $empreinte = Assets::empreinte($this->racine . '/assets/css/ged.css');
        $reponse = (new Statique($this->racine))->reponse('/assets/css/ged.css', 'gzip, deflate', '', $empreinte);

        self::assertNotNull($reponse);
        self::assertSame(200, $reponse['statut']);
        self::assertSame('public, max-age=31536000, immutable', $reponse['entetes']['Cache-Control']);
        self::assertSame('gzip', $reponse['entetes']['Content-Encoding']);
        self::assertStringContainsString('Accept-Encoding', $reponse['entetes']['Vary']);
        self::assertSame(str_repeat('body{color:#123456}', 200), gzdecode($reponse['corps']));
        self::assertArrayHasKey('ETag', $reponse['entetes']);
    }

    public function testUnEtagConnuRepond304SansCorps(): void
    {
        $statique = new Statique($this->racine);
        $premiere = $statique->reponse('/assets/css/ged.css');

        self::assertNotNull($premiere);
        $seconde = $statique->reponse('/assets/css/ged.css', '', (string) $premiere['entetes']['ETag']);

        self::assertNotNull($seconde);
        self::assertSame(304, $seconde['statut']);
        self::assertSame('', $seconde['corps']);
        self::assertSame('Accept-Encoding', $seconde['entetes']['Vary'] ?? null,
            'un 304 garde le Vary de la représentation qu’il revalide');
    }

    public function testSansVersionLeCacheEstCourtEtRevalidable(): void
    {
        $reponse = (new Statique($this->racine))->reponse('/assets/css/ged.css');

        self::assertNotNull($reponse);
        self::assertSame('public, max-age=300, must-revalidate', $reponse['entetes']['Cache-Control']);
        self::assertArrayNotHasKey('Content-Encoding', $reponse['entetes']);
    }

    public function testUneRessourceCompressibleNonCompresseeVarieSurAcceptEncoding(): void
    {
        // Le serveur peut choisir gzip ou identité pour la MÊME URL : même quand cette réponse-ci
        // part en clair, un cache partagé doit savoir qu'elle dépend de Accept-Encoding.
        $reponse = (new Statique($this->racine))->reponse('/assets/css/ged.css');

        self::assertNotNull($reponse);
        self::assertSame('Accept-Encoding', $reponse['entetes']['Vary'] ?? null);
        self::assertArrayNotHasKey('Content-Encoding', $reponse['entetes']);
    }

    public function testUneVersionQuiNeCorrespondPasAuContenuNestPasImmutable(): void
    {
        $reponse = (new Statique($this->racine))->reponse('/assets/css/ged.css', '', '', 'deadbeefdead');

        self::assertNotNull($reponse);
        self::assertSame('public, max-age=300, must-revalidate', $reponse['entetes']['Cache-Control'],
            'un ?v= forgé ne doit pas rendre l’URL immuable pour un an');
    }

    public function testUnCheminHorsDesRessourcesPubliquesNestJamaisServi(): void
    {
        $statique = new Statique($this->racine);

        self::assertNull($statique->reponse('/secret.txt'));
        self::assertNull($statique->reponse('/assets/../secret.txt'));
        self::assertNull($statique->reponse('/assets/css/absente.css'));
    }
}
