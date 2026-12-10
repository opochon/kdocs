#!/usr/bin/env node
/**
 * tools/perf/resumer-trace.mjs — lit var/perf/requetes.ndjson (GED_PERF_TRACE=1) et résume, par route,
 * le temps total (médiane/max) et les étapes qui le composent (session, pdo, twig, relais_ingestion…).
 *
 * Usage : node tools/perf/resumer-trace.mjs [--log var/perf/requetes.ndjson]
 */
import { readFileSync } from 'node:fs';

const i = process.argv.indexOf('--log');
const fichier = i >= 0 && process.argv[i + 1] ? process.argv[i + 1] : 'var/perf/requetes.ndjson';

function mediane(valeurs) {
  if (valeurs.length === 0) return 0;
  const triees = [...valeurs].sort((a, b) => a - b);
  const milieu = Math.floor(triees.length / 2);
  return triees.length % 2 === 0
    ? Math.round(((triees[milieu - 1] + triees[milieu]) / 2) * 100) / 100
    : triees[milieu];
}

let lignes;
try {
  lignes = readFileSync(fichier, 'utf8').split('\n').filter((l) => l.trim() !== '').map((l) => JSON.parse(l));
} catch (erreur) {
  console.error(`Trace illisible (${fichier}) : ${erreur.message}`);
  console.error('Lancer le serveur avec GED_PERF_TRACE=1, puis mesurer : node tools/perf/mesurer-pages.mjs');
  process.exit(1);
}

const routes = new Map();
for (const mesure of lignes) {
  const route = String(mesure.route || '?');
  if (!routes.has(route)) routes.set(route, { totaux: [], etapes: new Map() });
  const entree = routes.get(route);
  entree.totaux.push(Number(mesure.total_ms) || 0);
  for (const etape of mesure.etapes || []) {
    if (!entree.etapes.has(etape.nom)) entree.etapes.set(etape.nom, []);
    entree.etapes.get(etape.nom).push(Number(etape.ms) || 0);
  }
}

const ligne = (c, l) => c.map((v, j) => String(v).padEnd(l[j])).join(' | ');
const largeurs = [28, 5, 10, 10, 60];
console.log(ligne(['route', 'n', 'total méd', 'total max', 'étapes (médiane)'], largeurs));
console.log(largeurs.map((l) => '-'.repeat(l)).join('-+-'));
for (const [route, e] of [...routes.entries()].sort((a, b) => b[1].totaux.length - a[1].totaux.length)) {
  const etapes = [...e.etapes.entries()]
    .map(([nom, valeurs]) => `${nom}=${mediane(valeurs)}ms`)
    .join(' ');
  console.log(ligne([route, e.totaux.length, `${mediane(e.totaux)} ms`, `${Math.max(...e.totaux)} ms`, etapes], largeurs));
}
