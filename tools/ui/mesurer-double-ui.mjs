#!/usr/bin/env node
/**
 * Mesure DOM de la double UI — lot v5-double-ui-1.
 *
 *   node tools/ui/mesurer-double-ui.mjs --base http://127.0.0.1:8871 --sortie var/double-ui.json
 *
 * Prérequis : serveur de test déjà lancé sur `--base` avec
 *   DB_NAME=gedv2_test APP_ENV=test STORAGE_ROOT=tests/corpus/apercu/documents
 * Le script prépare lui-même le fonds synthétique (préparateurs E2E existants + circuit de
 * démonstration), puis lit le DOM rendu des 24 écrans du Registre : défaut et classique.
 *
 * Sortie : JSON complet (var/double-ui.json, jamais commité) et résumé lisible sur stdout.
 * Aucune écriture hors de la base de test et du fonds synthétique.
 */
import { createRequire } from 'node:module';
import { spawn, execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
  ecrans,
  instantane,
  actionsSeulementClassiques,
  testidsSeulementClassiques,
  formulairesSeulementClassiques,
  indexerJs,
  couvertureBouton,
} from './double-ui.mesure.mjs';

const require = createRequire(import.meta.url);
let chromium;
try {
  ({ chromium } = require('playwright'));
} catch {
  ({ chromium } = require('@playwright/test'));
}

const RACINE = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const args = Object.fromEntries(process.argv.slice(2).reduce((acc, a, i, t) => (
  a.startsWith('--') ? [...acc, [a.slice(2), t[i + 1] && !t[i + 1].startsWith('--') ? t[i + 1] : '1']] : acc
), []));
const base = (args.base || 'http://127.0.0.1:8871').replace(/\/$/, '');
const sortie = resolve(RACINE, args.sortie || 'var/double-ui.json');
// Compte réel de rôle administrateur préparé pour la mesure (`preparer-ecrans.php`) : le raccourci
// `testeur@` n'a ni `archivage:consulter` ni `sources:consulter`, donc Archives et Sources distantes
// répondraient 403 et la mesure serait aveugle sur deux écrans.
const compte = process.env.GED_UI_COMPTE || 'mesure-ecrans@gedv2.test';
const motDePasse = process.env.GED_UI_MOT_DE_PASSE || 'MotDePasse-Test-2026!';

/** Lance la préparation synthétique et rend les identifiants réels du fonds. */
function preparer() {
  const script = resolve(RACINE, 'tests/e2e/preparer-double-ui.php');
  const sortie = execFileSync(process.env.PHP_BINARY || 'php', [script], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test',
      STORAGE_ROOT: 'tests/corpus/apercu/documents' },
    encoding: 'utf8',
  });
  const lignes = sortie.trim().split(/\r?\n/).filter(Boolean);
  return JSON.parse(lignes[lignes.length - 1]);
}

/**
 * Rend la mesure autonome : si aucun serveur ne répond sur `--base`, le script démarre son propre
 * `php -S` de test (base `gedv2_test`, fonds synthétique) et le coupe à la fin. La commande unique
 * du rapport n'a donc besoin d'aucune préparation manuelle.
 */
async function assurerServeur() {
  const joignable = async () => {
    try {
      const r = await fetch(`${base}/sante`);
      return r.ok;
    } catch {
      return false;
    }
  };
  if (await joignable()) return null;
  const url = new URL(base);
  const port = url.port || '80';
  const serveur = spawn(process.env.PHP_BINARY || 'php',
    ['-d', 'opcache.enable=0', '-S', `${url.hostname}:${port}`, '-t', 'public', 'public/index.php'],
    { cwd: RACINE, stdio: 'ignore',
      env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test',
        STORAGE_ROOT: 'tests/corpus/apercu/documents' } });
  for (let i = 0; i < 75; i++) {
    await new Promise((r) => setTimeout(r, 200));
    if (await joignable()) return serveur;
  }
  serveur.kill();
  throw new Error(`serveur de mesure indisponible sur ${base}`);
}

async function connexion(page) {
  await page.goto(`${base}/connexion`, { waitUntil: 'load' });
  await page.getByTestId('identifiant-connexion').fill(compte);
  await page.getByTestId('mot-de-passe-connexion').fill(motDePasse);
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await page.waitForURL(/\/a-traiter$/, { timeout: 15_000 });
  await page.waitForLoadState('load');
}

/** Navigue une URL et rend le snapshot DOM + l’état HTTP. */
async function lire(page, url) {
  if (url === null) return null;
  const reponse = await page.goto(`${base}${url}`, { waitUntil: 'load', timeout: 20_000 });
  await page.waitForLoadState('networkidle').catch(() => {});
  await page.waitForTimeout(150);
  return {
    demande: url,
    url_finale: new URL(page.url()).pathname + new URL(page.url()).search,
    statut: reponse ? reponse.status() : null,
    ...(await page.evaluate(instantane)),
  };
}

const prep = preparer();
const serveurMesure = await assurerServeur();
const ecranDefs = ecrans(prep);
const indexJs = indexerJs(RACINE);
const navigateur = await chromium.launch();
const contexte = await navigateur.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
const page = await contexte.newPage();
const resultats = [];

try {
  await connexion(page);
  for (const definition of ecranDefs) {
    const defaut = await lire(page, definition.defaut);
    if (defaut === null) {
      resultats.push({ ...definition, defaut: null, classique: null, actions: [], testids: [],
        formulaires: [], boutons_morts: [], erreur: 'route par défaut absente' });
      continue;
    }
    const classique = await lire(page, definition.classique);
    // Seuls les scripts du rendu par défaut peuvent « déjà porter » une action : un fichier de
    // l'ancien écran ne prouve rien sur le rendu par défaut.
    const cheminsDefaut = (defaut.ressources || [])
      .map((u) => new URL(u, base).pathname.replace(/^\//, ''));
    const indexEcran = indexJs.filter((j) => cheminsDefaut.some((c) => c.endsWith(j.fichier.replace(/^public\//, ''))));
    const actions = classique === null ? [] : actionsSeulementClassiques(defaut, classique, indexEcran);
    const testids = classique === null ? [] : testidsSeulementClassiques(defaut, classique);
    const formulaires = classique === null ? [] : formulairesSeulementClassiques(defaut, classique);
    const actionsResiduelles = actions.filter((a) => a.couvert_js === null);
    // Bouton « mort » au sens strict (ni form, ni data-action, ni href) : on dit ensuite s'il est
    // réellement sans handler ou si un script du défaut le porte (testid, data-*, libellé, Bootstrap).
    const boutonsMorts = defaut.boutonsMorts.map((b) => ({ ...b, couvert_js: couvertureBouton(b, indexEcran) }));
    const boutonsSansHandler = boutonsMorts.filter((b) => b.couvert_js === null);
    resultats.push({
      ...definition,
      statut_defaut: defaut.statut,
      statut_classique: classique?.statut ?? null,
      titre: defaut.titre,
      ressources_defaut: defaut.ressources || [],
      compteurs: {
        testids_defaut: defaut.testids.length,
        testids_classique: classique?.testids.length ?? 0,
        testids_seulement_classique: testids.length,
        actions_classiques: actions.length,
        actions_residuelles: actionsResiduelles.length,
        formulaires_classiques: formulaires.length,
        boutons_morts_defaut: boutonsMorts.length,
        boutons_sans_handler: boutonsSansHandler.length,
      },
      testids: testids.map((t) => t.testid),
      testids_detail: testids,
      formulaires,
      actions,
      actions_residuelles: actionsResiduelles,
      boutons_morts: boutonsMorts,
      boutons_sans_handler: boutonsSansHandler,
    });
    const c = resultats[resultats.length - 1].compteurs;
    console.log(`${definition.ecran.padEnd(20)} défaut ${String(defaut.statut).padStart(3)} `
      + `classique ${String(classique?.statut ?? '-').padStart(3)} | testids +${c.testids_seulement_classique} `
      + `actions +${c.actions_classiques} (résiduelles ${c.actions_residuelles}) `
      + `formulaires +${c.formulaires_classiques} boutons-morts ${c.boutons_morts_defaut} `
      + `(sans handler ${c.boutons_sans_handler})`);
  }
} finally {
  await contexte.close();
  await navigateur.close();
  serveurMesure?.kill();
}

mkdirSync(dirname(sortie), { recursive: true });
writeFileSync(sortie, JSON.stringify({
  genere_le: new Date().toISOString(),
  base,
  preparation: prep,
  ecrans: resultats,
}, null, 2));
console.log(`\nÉcrit : ${sortie}`);
