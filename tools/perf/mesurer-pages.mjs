#!/usr/bin/env node
/**
 * tools/perf/mesurer-pages.mjs — vérificateur de temps d'affichage réel (lot v3-perf).
 *
 * Usage :
 *   node tools/perf/mesurer-pages.mjs [--base http://127.0.0.1:8872] [--runs 5]
 *        [--json var/perf/pages.json] [--enforce]
 *
 * Pour chaque écran : 5 chargements complets, médiane ET max du temps serveur, du DOMContentLoaded
 * et de networkidle, nombre et poids des requêtes. `--enforce` sort en code 1 dès qu'un budget du lot
 * est dépassé (réponse hors 2xx, serveur max >= 250 ms, networkidle médian >= 800 ms).
 */
import { chromium } from '@playwright/test';
import { mkdirSync, writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { ECRANS, BUDGETS, connecter, mesurerChargement, resumer, verifierBudgets } from './mesure.mjs';

function argument(nom, defaut) {
  const i = process.argv.indexOf(nom);
  return i >= 0 && process.argv[i + 1] ? process.argv[i + 1] : defaut;
}

const base = argument('--base', process.env.GED_PERF_URL || 'http://127.0.0.1:8870');
const runs = Math.max(1, Number(argument('--runs', '5')));
const sortie = resolve(argument('--json', 'var/perf/pages.json'));
const enforce = process.argv.includes('--enforce');

const navigateur = await chromium.launch({ headless: true });
try {
  const contexte = await navigateur.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  await connecter(page);

  const resultats = [];
  for (const ecran of ECRANS) {
    const chargements = [];
    for (let i = 0; i < runs; i += 1) {
      chargements.push(await mesurerChargement(page, ecran.chemin));
    }
    resultats.push({ id: ecran.id, chemin: ecran.chemin, ...resumer(chargements) });
  }

  const rapport = {
    genere_le: new Date().toISOString(),
    base,
    chargements_par_ecran: runs,
    budgets: BUDGETS,
    ecrans: resultats,
    depassements: verifierBudgets(resultats),
  };
  mkdirSync(dirname(sortie), { recursive: true });
  writeFileSync(sortie, `${JSON.stringify(rapport, null, 2)}\n`, 'utf8');

  const ligne = (cellules, largeurs) => cellules.map((c, i) => String(c).padEnd(largeurs[i])).join(' | ');
  const largeurs = [16, 6, 9, 9, 10, 10, 10, 10, 6, 7, 10];
  console.log(ligne(['écran', 'n', 'srv méd', 'srv max', 'DCL méd', 'DCL max', 'NID méd', 'NID max', 'statut', 'req.', 'poids'], largeurs));
  console.log(largeurs.map((l) => '-'.repeat(l)).join('-+-'));
  for (const r of resultats) {
    console.log(ligne([
      r.id,
      runs,
      `${r.serveurMedianMs} ms`,
      `${r.serveurMaxMs} ms`,
      `${r.domMedianMs} ms`,
      `${r.domMaxMs} ms`,
      `${r.networkidleMedianMs} ms`,
      `${r.networkidleMaxMs} ms`,
      (r.statuts ?? []).join(','),
      r.requetes,
      `${Math.round(r.poidsOctets / 1024)} Ko`,
    ], largeurs));
  }
  console.log(`\nJSON : ${sortie}`);
  if (rapport.depassements.length > 0) {
    console.error('\nBUDGET DÉPASSÉ :');
    for (const d of rapport.depassements) console.error(`  - ${d}`);
    if (enforce) process.exitCode = 1;
  } else {
    console.log('Budgets tenus (réponses 2xx, serveur max < 250 ms, networkidle médian < 800 ms).');
  }
} finally {
  await navigateur.close();
}
