#!/usr/bin/env node
/**
 * tools/perf/mesurer-pages.mjs — point d'entrée commun des mesures d'écrans.
 *
 * Deux protocoles coexistent, chacun avec son contrat :
 *   - v3-perf (budget-pages) : `--runs 5 --json … --enforce`, médiane/max de 5 chargements par écran,
 *     serveur max < 250 ms et networkidle médian < 800 ms.
 *   - v4-perf-2 (budget-rail) : `--ecrans … --verifier --sortie …`, un contexte froid par écran, temps
 *     serveur, premier affichage, ressources empreintées et service propre des widgets.
 *
 * Le mode est choisi par les arguments, jamais par une variable d'environnement : le même fichier est
 * appelé par les deux gardes e2e. Chaque implémentation reste dans son fichier pour ne pas mélanger
 * deux protocoles de mesure dans une seule fonction.
 */
const args = process.argv.slice(2);
const rail = args.includes('--ecrans')
  || args.includes('--verifier')
  || args.includes('--sortie')
  || args.includes('--sans-chauffe')
  || args.some((a) => a.startsWith('--seuil-'));

await import(rail ? './mesurer-rail.mjs' : './mesurer-pages-v3.mjs');
