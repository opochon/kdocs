// node tools/ui/capture-page.cjs <route> <png> [base] — capture après chargement complet.
// `playwright` (NODE_PATH de l'atelier) ou `@playwright/test` (installation du dépôt) : même API.
let chromium;
try { ({ chromium } = require('playwright')); } catch { ({ chromium } = require('@playwright/test')); }
const { mkdirSync } = require('node:fs');
const { dirname } = require('node:path');

(async () => {
  const [route, png, base = 'http://127.0.0.1:8871'] = process.argv.slice(2);
  if (!route || !png) throw new Error('Usage : capture-page.cjs <route> <png> [base]');
  const navigateur = await chromium.launch();
  try {
    const page = await navigateur.newPage({ viewport: { width: 1600, height: 1000 }, locale: 'fr-CH' });
    await page.goto(`${base}/connexion`);
    await page.getByTestId('identifiant-connexion').fill(process.env.GED_UI_COMPTE || 'mesure-ecrans@gedv2.test');
    await page.getByTestId('mot-de-passe-connexion').fill(process.env.GED_UI_MOT_DE_PASSE || 'MotDePasse-Test-2026!');
    await page.getByTestId('action-connexion').click();
    await page.waitForURL('**/a-traiter');
    const reponse = await page.goto(base + route);
    if (!reponse || reponse.status() >= 400) throw new Error(`Capture ${route} : HTTP ${reponse?.status()}`);
    await page.waitForLoadState('networkidle', { timeout: 60000 });
    await page.waitForFunction(() => [...document.querySelectorAll('.widget[data-widget]')]
      .every((w) => ['1', '2'].includes(w.dataset.widgetCharge)));
    await page.waitForFunction(() => [...document.images].every((i) => i.complete));
    await page.waitForTimeout(1500);
    mkdirSync(dirname(png), { recursive: true });
    await page.screenshot({ path: png, fullPage: true });
    console.log(`${route} -> ${png}`);
  } finally { await navigateur.close(); }
})().catch((erreur) => { console.error(erreur); process.exitCode = 1; });
