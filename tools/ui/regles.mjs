import { createRequire } from 'node:module';
import { pathToFileURL } from 'node:url';
import { writeFile } from 'node:fs/promises';
const require = createRequire(import.meta.url);

import mesures from './mesures.cjs';
const {mesurerRegles,controler,ecrans} = mesures;

async function main() {
  const { chromium } = require('playwright');
  const base = process.env.GED_UI_URL || 'http://k-ged-coque.localhost';
  const output = process.env.GED_UI_OUTPUT || 'C:/ged-local/run/coque';
  const state = process.env.GED_UI_SESSION || `${output}/session-bootstrap.json`;
  const browser = await chromium.launch({headless:true});
  const results = [];
  try {
    const context = await browser.newContext({storageState: state});
    const page = await context.newPage();
    const only = process.argv.find(a => a.startsWith('--ecran='))?.split('=')[1];
    const selection = process.argv.find(a=>a.startsWith('--ecrans='))?.split('=')[1].split(',');
    if (only && !ecrans.some(([n])=>n===only)) throw Error('Ecran inconnu : '+only);
    if (selection?.some(n=>!ecrans.some(([name])=>name===n))) throw Error('Selection avec un ecran inconnu');
    for (const [name, route] of ecrans.filter(([n]) => (!only || n === only) && (!selection || selection.includes(n)))) {
      let url = route;
      const requete = process.argv.find(a=>a.startsWith('--requete='))?.slice(10);
      if (name === 'recherche' && requete) url += '?q=' + encodeURIComponent(requete);
      if (!url) {
        await page.goto(`${base}/bibliotheque`);
        url = await page.locator('[data-testid="liste-documents"] tbody a[href*="documents/"], [data-testid="liste-documents"] tbody a[href*="doc="]').first().getAttribute('href');
        const match = url?.match(/(?:documents\/|doc=)(\d+)/);
        if (!match) throw Error('Fiche document : aucune piece accessible pour mesurer le rendu');
        url = `/documents/${match[1]}`;
      }
      if (name === 'connexion') await context.clearCookies();
      for (const [width,height] of [[1920,1080],[1366,768]]) for (const theme of ['light','dark']) {
        await page.setViewportSize({width,height});
        const response = await page.goto(`${base}${url}`);
        if (!response?.ok() || (name !== 'connexion' && page.url().includes('/connexion'))) throw Error(`${name}: HTTP ${response?.status()} ou session absente`);
        await page.evaluate(t => {localStorage.setItem('ged-theme',t);document.documentElement.dataset.theme=t}, theme);
        const issues = await controler(page);
        const tabs = page.locator('[data-bs-toggle="tab"],[data-onglets] [role="tab"]');
        for (let tabIndex = 1; tabIndex < await tabs.count(); tabIndex++) {
          await tabs.nth(tabIndex).click();
          const variantIssues = await controler(page);
          issues.push(...variantIssues.map(i => ({...i, variant: 'onglet-' + tabIndex})));
        }
        if (await tabs.count()) await tabs.first().click();
        results.push({ecran:name,width,height,theme,issues});
        if (process.argv.includes('--captures') && issues.length === 0) await page.screenshot({animations:'disabled',path:`${output}/${name}-apres-${width}x${height}-${theme==='light'?'clair':'sombre'}.png`});
        console.log(`${name} ${width}x${height} ${theme}: ${issues.length ? 'ROUGE' : 'VERT'} (${issues.length})`);
        for (const i of issues) console.log(`  ${i.rule} ${i.element}: ${i.detail}`);
      }
    }
    await writeFile(`${output}/regles-${only || (selection ? 'selection' : 'tous')}.json`, JSON.stringify(results,null,2));
    for (const name of new Set(results.map(r=>r.ecran))) await writeFile(`${output}/regles-${name}.json`, JSON.stringify(results.filter(r=>r.ecran===name),null,2));
    process.exitCode = results.some(r => r.issues.length) ? 1 : 0;
  } finally { await browser.close(); }
}
if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) main().catch(e=>{console.error(e.message);process.exitCode=1});
