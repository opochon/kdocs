#!/usr/bin/env node
// Sources validées hors dépôt -> valeurs de DCLogic et pièces PDF ; aucun gabarit produit n'est substitué.
import { readFileSync, readdirSync, writeFileSync, mkdirSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { createHash } from 'node:crypto';
import vm from 'node:vm';
import { chromium } from '@playwright/test';

const [sources, sortie] = process.argv.slice(2);
if (!sources || !sortie) throw new Error('Usage : exporter-maquette.mjs <maquettes-kged> <sortie>');
mkdirSync(join(sortie, 'pieces'), { recursive: true });
const composants = {}, valeurs = {}, empreintes = {};
for (const nom of readdirSync(join(sources, 'sources')).filter((n) => n.endsWith('.dc.html'))) {
  const html = readFileSync(join(sources, 'sources', nom), 'utf8');
  const script = html.match(/<script\b[^>]*data-dc-script[^>]*>([\s\S]*?)<\/script>/);
  if (!script) throw new Error(`Source sans DCLogic : ${nom}`);
  const props = JSON.parse(script[0].match(/data-props='([^']*)'/)?.[1] || '{}');
  const contexte = vm.createContext({ DCLogic: class { constructor(p) { this.props = p; this.state = {}; } setState(s) { Object.assign(this.state, s); } }, props });
  vm.runInContext(script[1] + '; globalThis.instance = new Component(props)', contexte, { timeout: 2000 });
  const ecran = nom.replace('.dc.html', '');
  composants[ecran] = { html: html.match(/<x-dc>([\s\S]*?)<\/x-dc>/)[1], contexte };
  valeurs[ecran] = JSON.parse(vm.runInContext('JSON.stringify(instance.renderVals())', contexte, { timeout: 2000 }));
  empreintes[ecran] = createHash('sha256').update(html).digest('hex');
}
// Les propriétés de la pièce sélectionnée contiennent les dates, montants et propositions complets.
valeurs.ATraiter.pieces = valeurs.ATraiter.docs.map((_, cur) => {
  composants.ATraiter.contexte.cur = cur;
  return JSON.parse(vm.runInContext('instance.state.cur = cur; JSON.stringify(instance.renderVals().cur)', composants.ATraiter.contexte, { timeout: 2000 }));
});
const pieces = [];
for (const r of valeurs.Main.rows) pieces.push({ ...r, dossier: '2025/Facture', origine: 'Main' });
for (const r of valeurs.ATraiter.pieces) pieces.push({ ...r, dossier: 'A traiter', origine: 'ATraiter' });
const navigateur = await chromium.launch();
try {
  const page = await navigateur.newPage({ viewport: { width: 420, height: 594 }, deviceScaleFactor: 1 });
  for (let i = 0; i < pieces.length; i++) {
    const r = pieces[i]; r.pdf = `pieces/${i + 1}.pdf`; r.miniature = `pieces/${i + 1}.png`;
    const props = { kind: r.kind || 'facture', emetteur: r.emetteur || 'Émetteur non lu', num: r.num || String(4400 + i), date: r.date, montant: r.montantNu || r.montant || '0.00', coul: r.coul, echelle: '1', intitule: r.intitule || '' };
    const composant = composants.Piece; composant.contexte.propsPiece = props;
    const data = JSON.parse(vm.runInContext('instance.props = propsPiece; JSON.stringify(instance.renderVals())', composant.contexte, { timeout: 2000 }));
    const html = await page.evaluate(({ html, data }) => {
      const dom = new DOMParser().parseFromString(html, 'text/html');
      const valeur = (cle, scope) => cle.trim().split('.').reduce((v, k) => v?.[k], scope);
      const substitution = (s, scope) => s.replace(/\{\{(.*?)\}\}/g, (_, cle) => String(valeur(cle, scope) ?? ''));
      function remplir(parent, scope) {
        for (const n of [...parent.childNodes]) {
          if (n.nodeType === 3) { n.textContent = substitution(n.textContent, scope); continue; }
          if (n.nodeType !== 1) continue;
          if (n.tagName === 'SC-IF') {
            const cle = n.getAttribute('value').match(/\{\{(.*?)\}\}/)?.[1];
            if (!valeur(cle, scope)) { n.remove(); continue; }
            remplir(n, scope); n.replaceWith(...n.childNodes); continue;
          }
          if (n.tagName === 'SC-FOR') {
            const cle = n.getAttribute('list').match(/\{\{(.*?)\}\}/)?.[1];
            for (const ligne of valeur(cle, scope)) { const clone = n.cloneNode(true); remplir(clone, { ...scope, [n.getAttribute('as')]: ligne }); n.before(...clone.childNodes); }
            n.remove(); continue;
          }
          for (const a of [...n.attributes]) n.setAttribute(a.name, substitution(a.value, scope));
          remplir(n, scope);
          if (n.tagName === 'HELMET') n.replaceWith(...n.childNodes);
        }
      }
      remplir(dom.body, data);
      return '<!doctype html><html><head><style>body{margin:0}*{-webkit-print-color-adjust:exact;print-color-adjust:exact}</style></head><body>' + dom.body.innerHTML + '</body></html>';
    }, { html: composant.html, data });
    await page.setContent(html); await page.evaluate(() => document.fonts.ready);
    await page.pdf({ path: join(sortie, r.pdf), width: '420px', height: '594px', printBackground: true, pageRanges: '1' });
    await page.screenshot({ path: join(sortie, r.miniature) });
  }
} finally { await navigateur.close(); }
writeFileSync(join(sortie, 'sources.json'), JSON.stringify({ sources: resolve(sources), empreintes, valeurs, pieces,
  ecarts: ['ATraiter : 12 annoncées, 8 pièces dans le tableau source', 'Main : total arbre 143, accueil annonce 131', 'Main : rail propre de 260 px, incompatible avec Rail 240 px'] }, null, 2) + '\n');
console.log(`Sources extraites : ${Object.keys(valeurs).length} composants, ${pieces.length} PDF issus de Piece.dc.html`);
