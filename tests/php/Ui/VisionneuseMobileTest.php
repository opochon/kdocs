<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use PHPUnit\Framework\TestCase;

final class VisionneuseMobileTest extends TestCase
{
    public function testLaPageResteDansLeCadrePendantLeRetourEnPortrait(): void
    {
        // Mesurer avant le prochain rendu PDF, qui peut être long sur téléphone.
        $script = <<<'JS'
        (async () => {
          const navigateur = await require('playwright').chromium.launch();
          try {
            const page = await navigateur.newPage({viewport: {width: 390, height: 844}, deviceScaleFactor: 3});
            await page.setContent(`<!doctype html><div data-corps-fiche style="width:600px"><div class="visionneuse doc apercu-doc" style="width:600px">
              <div class="visionneuse-pages apercu-doc-pages"><section class="visionneuse-feuille">
                <canvas></canvas></section></div></div></div>`);
            await page.addStyleTag({path: 'public/assets/css/kg.css'});
            await page.addScriptTag({path: 'public/assets/js/visionneuse.js'});
            console.log(await page.evaluate(async () => {
              const racine = document.querySelector('.visionneuse');
              const zone = racine.firstElementChild;
              const canvas = zone.querySelector('canvas');
              const pdf = {
                getViewport: ({scale}) => ({width: 600 * scale, height: 800 * scale}),
                render: () => ({promise: Promise.resolve()}),
              };
              await Visionneuse.prototype.dessinerPage.call({
                racine, zone, echelle: 1, rotation: 0, documentPdf: {getPage: () => pdf},
              }, 1, canvas);
              racine.parentElement.style.width = racine.style.width = '374px';
              return JSON.stringify([canvas.parentElement.offsetWidth, canvas.offsetWidth, canvas.offsetHeight, zone.scrollWidth - zone.clientWidth]);
            }));
          } finally {
            await navigateur.close();
          }
        })();
        JS;
        exec('cd ' . escapeshellarg(dirname(__DIR__, 3)) . ' && node -e ' . escapeshellarg($script), $sortie, $code);
        self::assertSame(0, $code);
        self::assertSame(['[362,362,483,0]'], $sortie, "Page 3:4 ajustée aux 374 px moins deux marges de 6 px, sans débordement");
    }
}
