<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Assets;
use PHPUnit\Framework\TestCase;

/**
 * Oracle v3-perf des ressources statiques : l'URL porte une empreinte du contenu. Un fichier modifié
 * change d'URL, donc le navigateur peut garder l'ancienne version un an sans jamais servir du périmé.
 */
final class AssetsTest extends TestCase
{
    private string $racine;

    protected function setUp(): void
    {
        $this->racine = sys_get_temp_dir() . '/gedv2-assets-' . bin2hex(random_bytes(4));
        mkdir($this->racine . '/assets/css', 0775, true);
        file_put_contents($this->racine . '/assets/css/ged.css', 'body{color:#111}');
    }

    protected function tearDown(): void
    {
        @unlink($this->racine . '/assets/css/ged.css');
        @rmdir($this->racine . '/assets/css');
        @rmdir($this->racine . '/assets');
        @rmdir($this->racine);
    }

    public function testLUrlPorteLEmpreinteDuContenuEtChangeAvecLui(): void
    {
        $assets = new Assets($this->racine);
        $avant = $assets->url('/assets/css/ged.css');

        self::assertMatchesRegularExpression('#^/assets/css/ged\.css\?v=[a-f0-9]{12}$#', $avant);
        self::assertSame($avant, $assets->url('/assets/css/ged.css'), 'la même ressource garde la même empreinte');

        file_put_contents($this->racine . '/assets/css/ged.css', 'body{color:#222}');
        $apres = (new Assets($this->racine))->url('/assets/css/ged.css');

        self::assertNotSame($avant, $apres, 'un contenu modifié change l’URL : le cache long est sûr');
    }

    public function testLeHtmlRenduVersionneTousSesLiensDeRessources(): void
    {
        $html = '<link rel="stylesheet" href="/assets/css/ged.css">'
            . '<script src="/assets/css/ged.css" type="module"></script>'
            . '<a href="/autre">lien métier intact</a>';

        $revise = (new Assets($this->racine))->reviser($html);

        self::assertSame(2, preg_match_all('#/assets/css/ged\.css\?v=[a-f0-9]{12}#', $revise));
        self::assertStringContainsString('href="/autre"', $revise, 'un lien métier n’est jamais versionné');
    }

    public function testUneRessourceAbsenteEstNommee(): void
    {
        $assets = new Assets($this->racine);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ressource statique introuvable');
        $assets->url('/assets/css/absente.css');
    }
}
