// Mesure d'écart entre un gabarit de la maquette rendu avec les valeurs de la maquette
// et la référence `maquettes-kged/reference-1600/<Ecran>.png`.
//
// Usage :
//   node tools/ui/ecart-maquette.mjs --ecrans Journaux,Corbeille --captures var/ui
//
// Le pourcentage est calculé PAR ZONE (en-tête, rail, corps, volet) sur les
// pixels identiques (tolérance de quantification 8/255). Seuil de porte : 85 %
// sur CHAQUE zone. Sortie : var/ui/ecart-maquette.json + tableau lisible.
import { chromium } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

const args = Object.fromEntries(process.argv.slice(2).reduce((acc, cur, i, tab) => {
  if (cur.startsWith('--')) acc.push([cur.slice(2), tab[i + 1] && !tab[i + 1].startsWith('--') ? tab[i + 1] : '1']);
  return acc;
}, []));
const ecrans = String(args.ecrans || 'Journaux,Corbeille').split(',').map((e) => e.trim()).filter(Boolean);
const captures = resolve(String(args.captures || 'var/ui/ecart'));
const reference = resolve(String(args.reference || 'C:/maquettes-kged/reference-1600'));
const racine = resolve('.');
const seuil = Number(args.seuil || 85);
mkdirSync(captures, { recursive: true });

const zones = {
  entete: { x: 0, y: 0, w: 1600, h: 48 },
  rail: { x: 0, y: 48, w: 240, h: 844 },
  corps: { x: 240, y: 48, w: 1360, h: 844 },
  volet: { x: 1280, y: 48, w: 320, h: 844 },
};

const navigateur = await chromium.launch({ ignoreDefaultArgs: ['--hide-scrollbars'] });
const resultats = {};
try {
  const page = await navigateur.newPage({ viewport: { width: 1600, height: 892 }, deviceScaleFactor: 1, locale: 'fr-CH' });
  for (const ecran of ecrans) {
    const html = resolve(captures, `${ecran}.html`);
    execFileSync('php', [resolve('tools/ui/rendre-maquette.php'), ecran, html], { cwd: racine, stdio: 'inherit' });
    await page.goto('file:///' + html.replace(/\\/g, '/'));
    await page.waitForTimeout(400);
    const png = resolve(captures, `${ecran}.png`);
    await page.screenshot({ path: png, clip: { x: 0, y: 0, width: 1600, height: 892 } });
    const rendu = readFileSync(png).toString('base64');
    const attendu = readFileSync(resolve(reference, `${ecran}.png`)).toString('base64');
    const mesures = await page.evaluate(async ({ rendu, attendu, zones }) => {
      const charger = (b64) => new Promise((ok, ko) => {
        const img = new Image();
        img.onload = () => ok(img);
        img.onerror = ko;
        img.src = 'data:image/png;base64,' + b64;
      });
      const [a, b] = await Promise.all([charger(rendu), charger(attendu)]);
      const lire = (img) => {
        const c = document.createElement('canvas');
        c.width = img.naturalWidth;
        c.height = img.naturalHeight;
        const ctx = c.getContext('2d');
        ctx.drawImage(img, 0, 0);
        return ctx.getImageData(0, 0, c.width, c.height);
      };
      const da = lire(a);
      const db = lire(b);
      const sortie = {};
      for (const [nom, z] of Object.entries(zones)) {
        let identiques = 0;
        let total = 0;
        for (let y = z.y; y < Math.min(z.y + z.h, da.height, db.height); y++) {
          for (let x = z.x; x < Math.min(z.x + z.w, da.width, db.width); x++) {
            const i = (y * da.width + x) * 4;
            total++;
            if (Math.abs(da.data[i] - db.data[i]) <= 8
              && Math.abs(da.data[i + 1] - db.data[i + 1]) <= 8
              && Math.abs(da.data[i + 2] - db.data[i + 2]) <= 8) {
              identiques++;
            }
          }
        }
        sortie[nom] = total === 0 ? 0 : Math.round((identiques / total) * 1000) / 10;
      }
      return sortie;
    }, { rendu, attendu, zones });
    resultats[ecran] = mesures;
    console.log(`${ecran} : ` + Object.entries(mesures).map(([z, v]) => `${z} ${v} %`).join(' · '));
  }
} finally {
  await navigateur.close();
}

writeFileSync(resolve(captures, 'ecart-maquette.json'), JSON.stringify({ zones, resultats }, null, 1), 'utf8');
const insuffisants = [];
for (const [ecran, mesures] of Object.entries(resultats)) {
  for (const [zone, valeur] of Object.entries(mesures)) {
    if (valeur < seuil) insuffisants.push(`${ecran}/${zone} ${valeur} % < ${seuil} %`);
  }
}
if (insuffisants.length) {
  console.error('ÉCART :\n - ' + insuffisants.join('\n - '));
  process.exitCode = 1;
} else {
  console.log(`OK : toutes les zones ≥ ${seuil} %`);
}
