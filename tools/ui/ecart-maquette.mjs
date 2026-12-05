#!/usr/bin/env node
/** v5-calque : comparaison des pixels, sans réduction des captures ni normalisation du DOM. */
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { resolve, join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { chromium } from '@playwright/test';

export const PARAMETRES = Object.freeze({ bloc: 16, cellule: 4, moyenne: 8, contours: 6 });

/** Chaque bloc 16 px porte 4 × 4 moyennes et leurs contours : structure, sans dépendre du hinting des glyphes. */
export function comparerZone(a, b, zone, parametres = PARAMETRES) {
  const [x, y, w, h] = zone;
  if (a.width !== b.width || a.height !== b.height || !zone.every(Number.isInteger)
      || x < 0 || y < 0 || w <= 0 || h <= 0 || x + w > a.width || y + h > a.height
      || a.gris.length !== a.width * a.height || b.gris.length !== b.width * b.height) {
    throw new Error('Mesure : dimensions ou zone invalides');
  }
  let concordants = 0, total = 0, somme = 0, aretes = 0;
  const blocs = [];
  for (let by = y; by < y + h; by += parametres.bloc) {
    for (let bx = x; bx < x + w; bx += parametres.bloc) {
      let diff = 0, contours = 0, n = 0, ng = 0;
      const droite = Math.min(bx + parametres.bloc, x + w), bas = Math.min(by + parametres.bloc, y + h);
      const ca = [], cb = [], colonnes = Math.ceil((droite - bx) / parametres.cellule);
      for (let cy = by; cy < bas; cy += parametres.cellule) for (let cx = bx; cx < droite; cx += parametres.cellule) {
        let sa = 0, sb = 0, nombre = 0;
        for (let py = cy; py < Math.min(cy + parametres.cellule, bas); py++) for (let px = cx; px < Math.min(cx + parametres.cellule, droite); px++) {
          const i = py * a.width + px; sa += a.gris[i]; sb += b.gris[i]; nombre++;
        }
        ca.push(sa / nombre); cb.push(sb / nombre);
      }
      for (let i = 0; i < ca.length; i++) {
        diff += Math.abs(ca[i] - cb[i]); n++;
        for (const j of [(i + 1) % colonnes !== 0 ? i + 1 : -1, i + colonnes < ca.length ? i + colonnes : -1]) {
          if (j >= 0) { contours += Math.abs(Math.abs(ca[i] - ca[j]) - Math.abs(cb[i] - cb[j])); ng++; }
        }
      }
      diff /= n; contours /= Math.max(1, ng);
      const ok = diff <= parametres.moyenne && contours <= parametres.contours;
      total++; if (ok) concordants++;
      somme += diff; aretes += contours;
      blocs.push({ x: bx, y: by, w: droite - bx, h: bas - by, ok });
    }
  }
  return { score: Math.round(10000 * concordants / total) / 100, concordants, total,
    luminance: somme / total, contours: aretes / total, blocs };
}

export function argumentsCli(argv) {
  const options = {};
  for (let i = 0; i < argv.length; i++) {
    if (!argv[i].startsWith('--') || !argv[i + 1] || argv[i + 1].startsWith('--')) throw new Error(`Argument invalide : ${argv[i]}`);
    options[argv[i++].slice(2)] = argv[i];
  }
  return options;
}

async function lirePng(page, path) {
  const pixels = await page.evaluate(async (base64) => {
    const image = new Image(); image.src = 'data:image/png;base64,' + base64; await image.decode();
    const canvas = document.createElement('canvas'); canvas.width = image.width; canvas.height = image.height;
    const contexte = canvas.getContext('2d'); contexte.drawImage(image, 0, 0);
    const rgba = contexte.getImageData(0, 0, image.width, image.height).data;
    const gris = new Uint8Array(image.width * image.height);
    for (let i = 0; i < gris.length; i++) gris[i] = Math.round(.2126 * rgba[i * 4] + .7152 * rgba[i * 4 + 1] + .0722 * rgba[i * 4 + 2]);
    let chaine = '';
    for (let i = 0; i < gris.length; i += 16384) chaine += String.fromCharCode(...gris.subarray(i, i + 16384));
    return { width: image.width, height: image.height, donnees: btoa(chaine) };
  }, readFileSync(path).toString('base64'));
  return { width: pixels.width, height: pixels.height, gris: Buffer.from(pixels.donnees, 'base64') };
}

async function superposer(page, reference, capture, blocs, sortie) {
  const png = await page.evaluate(async ({ a, b, blocs }) => {
    const images = await Promise.all([a, b].map(async (src) => { const i = new Image(); i.src = 'data:image/png;base64,' + src; await i.decode(); return i; }));
    const c = document.createElement('canvas'); c.width = images[0].width; c.height = images[0].height;
    const ctx = c.getContext('2d'); ctx.drawImage(images[0], 0, 0); ctx.globalAlpha = .5; ctx.drawImage(images[1], 0, 0); ctx.globalAlpha = 1;
    ctx.strokeStyle = '#e3000070';
    for (const r of blocs) if (!r.ok) ctx.strokeRect(r.x + .5, r.y + .5, r.w - 1, r.h - 1);
    return c.toDataURL('image/png').split(',')[1];
  }, { a: readFileSync(reference).toString('base64'), b: readFileSync(capture).toString('base64'), blocs });
  writeFileSync(sortie, Buffer.from(png, 'base64'));
}

export async function executer(options) {
  const racine = resolve(import.meta.dirname, '../..');
  const registre = JSON.parse(readFileSync(join(racine, 'tools/ui/maquettes.json'), 'utf8'));
  const zonage = JSON.parse(readFileSync(join(racine, 'tools/ui/zones-maquettes.json'), 'utf8')).ecrans;
  const sources = options.maquettes || process.env.GED_MAQUETTES;
  if (!sources) throw new Error('Mesure : --maquettes <dossier maquettes-kged> ou GED_MAQUETTES requis');
  // Une référence manquante ne retire jamais silencieusement un écran du dénominateur.
  const noms = options.ecrans ? options.ecrans.split(',').map((n) => n.trim()) : Object.keys(zonage);
  if (!noms.length || noms.some((n) => !Object.hasOwn(registre, n))) throw new Error('Mesure : liste d’écrans vide ou inconnue');
  const seuil = Number(options.seuil ?? 85);
  if (!Number.isFinite(seuil) || seuil < 0 || seuil > 100) throw new Error('Mesure : seuil hors de 0..100');
  const exigees = (options.zones || 'entete,rail').split(',');
  const sortie = resolve(options.sortie || 'var/ui/maquette'); mkdirSync(sortie, { recursive: true });
  const base = new URL(options.base || 'http://127.0.0.1:8871');
  // Empêche une mesure de référence accidentelle sur l'instance d'usage.
  if (!['localhost', '127.0.0.1', '[::1]'].includes(base.hostname) || base.port !== '8871') throw new Error('Mesure : instance dédiée attendue sur localhost:8871');
  const rapport = { viewport: { width: 1600, height: 892 }, seuil, parametres: PARAMETRES, zones_exigees: exigees, base: base.href, ecrans: {} };
  // Chromium headless masque sinon les barres de défilement (--hide-scrollbars).
  // Les références viennent du navigateur visible : leur gouttière de 15 px fait partie du rendu.
  const navigateur = await chromium.launch({ ignoreDefaultArgs: ['--hide-scrollbars'] });
  try {
    const contexte = await navigateur.newContext({ viewport: rapport.viewport, deviceScaleFactor: 1, locale: 'fr-CH', timezoneId: 'Europe/Zurich', colorScheme: 'light' });
    const page = await contexte.newPage(); const analyse = await contexte.newPage();
    if (!options.captures) {
      const connexion = await page.goto(new URL('/connexion', base).href);
      if (!/^kged_maquette_/.test(connexion?.headers()['x-ged-maquette'] || '')) {
        throw new Error('Instance non dédiée : en-tête X-GED-Maquette absent ; aucune connexion effectuée');
      }
      await page.getByTestId('identifiant-connexion').fill(process.env.GED_UI_COMPTE || 'olivier.p@exemple.test');
      await page.getByTestId('mot-de-passe-connexion').fill(process.env.GED_UI_MOT_DE_PASSE || 'MotDePasse-Test-2026!');
      await Promise.all([page.waitForURL('**/a-traiter'), page.getByTestId('action-connexion').click()]);
    }
    for (const nom of noms) {
      const resultat = { route: registre[nom], zones: {}, accepte: false };
      try {
        const capture = options.captures ? resolve(options.captures, nom + '.png') : join(sortie, nom + '.png');
        const reference = join(sources, 'reference-1600', nom + '.png');
        if (!options.captures) {
          const reponse = await page.goto(new URL(registre[nom], base).href);
          if (!reponse?.ok() || new URL(page.url()).pathname === '/connexion') throw new Error(`Navigation HTTP ${reponse?.status()} : ${page.url()}`);
          if (new URL(page.url()).pathname !== new URL(registre[nom], base).pathname) throw new Error(`État non atteint : redirection vers ${page.url()}`);
          await page.waitForLoadState('networkidle');
          await page.waitForFunction(() => [...document.querySelectorAll('.widget[data-widget]')].every((w) => ['1', '2'].includes(w.dataset.widgetCharge)));
          await page.waitForFunction(() => [...document.images].every((i) => i.complete));
          await page.evaluate(() => document.fonts.ready);
          await page.waitForTimeout(1500);
          const erreurEtat = await page.evaluate(() => document.documentElement.dataset.etatUrlErreur);
          if (erreurEtat) resultat.erreur = `État non atteint : ${erreurEtat}`;
          await page.screenshot({ path: capture });
        }
        const a = await lirePng(analyse, reference), b = await lirePng(analyse, capture);
        if (a.width !== 1600 || a.height !== 892) throw new Error('Référence attendue en 1600 × 892');
        if (!zonage[nom]) throw new Error(`Zonage de référence absent : ${nom}`);
        const { note, ...rectangles } = zonage[nom];
        const zones = { entete: [0, 0, 1600, 48], rail: [0, 48, 240, 844], ...rectangles };
        if (note) resultat.note = note;
        const blocs = [];
        for (const [zone, rectangle] of Object.entries(zones)) {
          const mesure = comparerZone(a, b, rectangle); blocs.push(...mesure.blocs);
          const { blocs: ignores, ...chiffres } = mesure; resultat.zones[zone] = { rectangle, ...chiffres };
        }
        if (exigees.some((z) => !Object.hasOwn(zones, z))) throw new Error('Zone exigée inconnue');
        resultat.accepte = !resultat.erreur && exigees.every((z) => resultat.zones[z].score >= seuil);
        resultat.difference = join(sortie, nom + '.difference.png');
        await superposer(analyse, reference, capture, blocs, resultat.difference);
      } catch (e) { resultat.erreur = e.message; }
      rapport.ecrans[nom] = resultat;
      writeFileSync(join(sortie, nom + '.json'), JSON.stringify(resultat, null, 2) + '\n');
      console.log(`${resultat.accepte ? 'ACCEPTE' : 'REFUS'} ${nom} ${Object.entries(resultat.zones).map(([z, m]) => `${z}=${m.score}%`).join(' ')} ${resultat.erreur || ''} ${resultat.difference || ''}`);
    }
  } finally { await navigateur.close(); }
  rapport.accepte = Object.values(rapport.ecrans).every((e) => e.accepte);
  writeFileSync(join(sortie, 'rapport.json'), JSON.stringify(rapport, null, 2) + '\n');
  return rapport.accepte ? 0 : 1;
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  executer(argumentsCli(process.argv.slice(2))).then((code) => { process.exitCode = code; })
    .catch((e) => { console.error(`REFUS : ${e.message}`); process.exitCode = 1; });
}
