import { createRequire } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { writeFile } from 'node:fs/promises';
const require = createRequire(import.meta.url);

// Sonde commune au CLI et aux e2e : aucune correction du DOM pendant la mesure.
export function mesurerRegles() {
  const root = document.querySelector('main') || document.body;
  const visible = e => e.getClientRects().length > 0 && getComputedStyle(e).visibility !== 'hidden';
  const all = (s, r = root) => [...r.querySelectorAll(s)].filter(visible);
  const rect = e => e.getBoundingClientRect();
  const issues = [];
  const id = e => e.dataset.testid || e.id || e.tagName.toLowerCase();
  const fail = (rule, e, detail) => issues.push({ rule, element: id(e), detail });
  for (const f of all('form')) {
    const fields = all('input:not([type=hidden]):not([type=checkbox]):not([type=radio]),select', f);
    const buttons = all('button[type=submit],button:not([type])', f);
    if (fields.length === 1 && buttons.length && !f.querySelector('textarea')) {
      const field = fields[0], button = buttons[0];
      const a = rect(field), b = rect(button);
      // R1 porte sur les gestes directement attaches au champ (renommer, ajouter une valeur,
      // rechercher), pas sur un formulaire de fiche comportant des cases ou des champs multilignes.
      const attached = /renommer|recolorer|rattacher|rechercher|valeur/.test(button.dataset.testid || '') || f.classList.contains('input-group');
      if (attached && (!field.closest('.input-group') || Math.abs(a.right - b.left) > 1 || Math.abs(a.top - b.top) > 1))
        fail('R1', f, 'champ/action : input-group requis et ecart horizontal nul');
    }
  }
  for (const e of all('tbody input:not([type=hidden]),tbody select,tbody textarea,tbody button')) {
    if (e.tagName !== 'BUTTON' || e.textContent.trim()) fail('R2', e, 'controle ou bouton texte dans une ligne');
    else if (!e.title && !e.getAttribute('aria-label')) fail('R2', e, 'icone sans libelle accessible');
  }
  for (const row of all('tbody tr')) {
    const columns = [...row.cells].filter(c => c.querySelector('button,.btn'));
    if (columns.length > 1) fail('R2', row, 'plusieurs colonnes actions');
  }
  for (const card of all('.card')) {
    const primaries = all('.btn-primary', card).filter(b => b.closest('.card') === card);
    if (primaries.length > 1) fail('R3', card, `${primaries.length} boutons primaires`);
    for (const b of primaries) {
      const bar = b.closest('.btn-toolbar,.card-footer,.input-group');
      if (bar && rect(bar).right - rect(b).right > 2) fail('R3', b, 'primaire avant une autre action ou pas a droite');
    }
  }
  const heights = all('.btn').map(e => rect(e).height);
  if (heights.length && Math.max(...heights) - Math.min(...heights) > 1) fail('R3', root, 'hauteurs de boutons differentes');
  const headers = all('.card-header');
  if (headers.length) {
    const h = rect(headers[0]).height, fs = getComputedStyle(headers[0]).fontSize;
    for (const e of headers) if (Math.abs(rect(e).height - h) > 1 || getComputedStyle(e).fontSize !== fs)
      fail('R4', e, 'hauteur ou police differente des autres en-tetes');
  }
  for (const e of all('h2,h3')) if (!e.closest('.card-header,.modal-header,.offcanvas-header')) fail('R4', e, 'titre de section hors en-tete de carte');
  for (const card of all('.card')) if (!card.querySelector('.card-header')) fail('R4', card, 'carte sans en-tete');
  for (const th of all('thead th')) {
    const cs = getComputedStyle(th), line = parseFloat(cs.lineHeight);
    const contentHeight = rect(th).height - parseFloat(cs.paddingTop) - parseFloat(cs.paddingBottom) - parseFloat(cs.borderBottomWidth) - parseFloat(cs.borderTopWidth);
    if (cs.whiteSpace !== 'nowrap' || contentHeight > line + 2 || !th.title) fail('R5', th, 'en-tete : une ligne, title et text-nowrap requis');
  }
  for (const e of all('input:not([type=hidden]),select')) {
    const name = e.name || '', type = e.type || '';
    const max = /^(date|datetime-local|number|color)$/.test(type) || /^(couleur|code|cle|nombre|limite)$/.test(name) ? 180 : /(^|_)nom$|^libelle$/.test(name) ? 340 : Infinity;
    if (rect(e).width > max + 1) fail('R6', e, `largeur ${Math.round(rect(e).width)} > ${max}px`);
  }
  for (const e of all('.card-header p,.page-tete .titre > .text-body-secondary,.card > p:not([role])')) fail('R7', e, 'explication a presenter en aide avec tooltip');
  for (const e of all('input[type=checkbox],input[type=radio]')) {
    const label = e.closest('label') || (e.id && root.querySelector(`label[for="${CSS.escape(e.id)}"]`));
    if (!label || !e.closest('form') || (label !== e.parentElement && Math.abs(rect(label).left - rect(e).right) > 8)) fail('R7', e, 'case hors formulaire ou eloignee de son libelle');
  }
  const bodies = all('.card-body');
  const paddings = bodies.map(e => {const s=getComputedStyle(e);return [s.paddingTop,s.paddingRight,s.paddingBottom,s.paddingLeft].join(' ')});
  if (new Set(paddings).size > 1) fail('R8', root, 'marges internes des cartes differentes');
  for (const label of all('label[for]')) {
    const field = document.getElementById(label.htmlFor);
    if (field && visible(field) && !['checkbox','radio'].includes(field.type) && (rect(label).bottom > rect(field).top + 1 || getComputedStyle(label).textAlign === 'right')) fail('R8', label, 'libelle attendu au-dessus et a gauche');
  }
  if (document.documentElement.scrollWidth > window.innerWidth + 1) fail('R8', root, 'debordement horizontal de la page');
  return issues;
}

export const ecrans = [
  ['metadonnees','/metadonnees'], ['a-traiter','/a-traiter'], ['bibliotheque','/bibliotheque'],
  ['document',null], ['tableau-de-bord','/tableau-de-bord'], ['recherche','/recherche'],
  ['reglages','/reglages'], ['espace-perso','/mon-espace'], ['liens-partages','/liens-partages'],
  ['workflows','/workflows'], ['comptes','/administration/comptes'], ['groupes','/administration/groupes'],
  ['roles','/administration/roles'], ['permissions','/permissions'], ['journaux','/journaux'],
  ['depot-fichier','/depot-fileserver'], ['corbeille','/corbeille'], ['application','/application'], ['connexion','/connexion']
];

export async function controler(page) {
  await page.evaluate(() => document.fonts.ready);
  return page.evaluate(mesurerRegles);
}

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
    for (const [name, route] of ecrans.filter(([n]) => !only || n === only)) {
      let url = route;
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
        results.push({ecran:name,width,height,theme,issues});
        if (process.argv.includes('--captures') && issues.length === 0) await page.screenshot({path:`${output}/${name}-apres-${width}x${height}-${theme==='light'?'clair':'sombre'}.png`});
        console.log(`${name} ${width}x${height} ${theme}: ${issues.length ? 'ROUGE' : 'VERT'} (${issues.length})`);
        for (const i of issues) console.log(`  ${i.rule} ${i.element}: ${i.detail}`);
      }
    }
    await writeFile(`${output}/regles-${only || 'tous'}.json`, JSON.stringify(results,null,2));
    process.exitCode = results.some(r => r.issues.length) ? 1 : 0;
  } finally { await browser.close(); }
}
if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) main().catch(e=>{console.error(e.message);process.exitCode=1});
