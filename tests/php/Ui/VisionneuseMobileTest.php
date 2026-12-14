<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use PHPUnit\Framework\TestCase;

final class VisionneuseMobileTest extends TestCase
{
    public function testLeVoletMobileAdapteLaFeuilleWordEtGardeLesMargesDuBouton(): void
    {
        $script = <<<'JS'
        (async () => {
          const navigateur = await require('playwright').chromium.launch();
          try {
            const page = await navigateur.newPage({viewport: {width: 390, height: 844}});
            await page.setContent(`<!doctype html><aside class="kg-volet--details" style="width:100%">
              <div data-details-panneau style="padding:16px;overflow:auto">
                <div data-details-apercu style="display:flex;padding:16px">
                  <div class="apercu-aiguilleur" style="width:100%">
                    <div class="docx-wrapper"><section class="docx" style="width:612pt;min-height:792pt;padding:72pt 90pt">
                      <article>Document fictif</article>
                    </section></div>
                  </div>
                </div>
              </div>
              <a data-testid="ouvrir-fiche">Ouvrir la fiche</a>
            </aside>`);
            await page.addStyleTag({path: 'public/assets/css/kg.css'});
            console.log(await page.evaluate(() => {
              const panneau = document.querySelector('[data-details-panneau]');
              const feuille = document.querySelector('.docx');
              const bouton = document.querySelector('a').getBoundingClientRect();
              return JSON.stringify([panneau.scrollWidth - panneau.clientWidth,
                feuille.offsetHeight < innerHeight, bouton.left >= 16 && bouton.right <= innerWidth - 16]);
            }));
          } finally {
            await navigateur.close();
          }
        })();
        JS;
        exec('cd ' . escapeshellarg(dirname(__DIR__, 3)) . ' && node -e ' . escapeshellarg($script), $sortie, $code);
        self::assertSame(0, $code);
        self::assertSame(['[0,true,true]'], $sortie, 'Feuille sans débordement ni hauteur papier et bouton avec marges');
    }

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
