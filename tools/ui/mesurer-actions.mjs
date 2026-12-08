#!/usr/bin/env node
/**
 * Contrat d'actions — mesure DOM web + mobile et génération de `docs/maquette/ACTIONS.json`.
 *
 *   node tools/ui/mesurer-actions.mjs
 *
 * La commande est autonome : elle prépare le fonds synthétique (`preparer-double-ui.php`), démarre
 * un `php -S` de test si aucun serveur ne répond sur `--base`, mesure les 24 écrans du Registre dans
 * DEUX contextes (web 1600x900 et mobile 390x844 avec un User-Agent mobile), puis écrit :
 *
 *   - `docs/maquette/actions.mesure.json` : mesure brute versionnée (source de vérité) ;
 *   - `docs/maquette/ACTIONS.json` : contrat dérivé, enrichi de la permission lue dans
 *     `Ged\Securite\DroitsRoutes` par `tools/ui/contrat-actions.php`.
 *
 * Aucune action n'est recopiée à la main : chaque entrée vient du DOM rendu. Le mobile est le rendu
 * CLASSIQUE (à ce commit `Bascule::clientMobile()` rend `null`), donc les actions absentes de la
 * maquette web apparaissent « mobile seulement ».
 *
 * Base `gedv2_test`, compte `mesure-ecrans@gedv2.test`, aucun nom de client, aucune donnée réelle.
 */
import { createRequire } from 'node:module';
import { spawn, execFileSync } from 'node:child_process';
import { copyFileSync, existsSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
  ecrans,
  instantane,
  actionsParUi,
  destinationAction,
  identifiantAction,
  normaliser,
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
const sortieMesure = resolve(RACINE, args.sortie || 'docs/maquette/actions.mesure.json');
const sortieContrat = resolve(RACINE, args.contrat || 'docs/maquette/ACTIONS.json');
const compte = process.env.GED_UI_COMPTE || 'mesure-ecrans@gedv2.test';
const motDePasse = process.env.GED_UI_MOT_DE_PASSE || 'MotDePasse-Test-2026!';

const USER_AGENT_MOBILE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) '
  + 'AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

// Espace personnel du compte de mesure : remis à zéro avant CHAQUE contexte, puis restauré.
// Sans cela, un récent posé par le contexte web change les actions du contexte mobile (le lien
// « Tout voir » de l'accueil est réétiqueté par le JS quand un récent existe) et deux mesures
// successives ne rendent pas le même DOM.
const DOSSIER_ESPACE = resolve(RACINE, 'tests/corpus/apercu/documents/.ged');
const FICHIERS_ESPACE = ['recents.json', 'favoris.json'];

function viderEspaceMesure() {
  execFileSync(process.env.PHP_BINARY || 'php', [resolve(RACINE, 'tools/ui/vider-espace-mesure.php')], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test',
      STORAGE_ROOT: 'tests/corpus/apercu/documents' },
    stdio: 'ignore',
  });
}

/** Sauvegarde les registres d'espace personnel avant la mesure (fichiers ignorés par git). */
function sauvegarderEspace() {
  const dossier = join(tmpdir(), `gedv2-actions-${process.pid}`);
  mkdirSync(dossier, { recursive: true });
  return FICHIERS_ESPACE.map((nom) => {
    const source = join(DOSSIER_ESPACE, nom);
    const cible = join(dossier, nom);
    const existe = existsSync(source);
    if (existe) copyFileSync(source, cible);

    return { nom, existe, cible };
  });
}

function restaurerEspace(sauvegardes) {
  for (const sauvegarde of sauvegardes) {
    const cible = join(DOSSIER_ESPACE, sauvegarde.nom);
    if (sauvegarde.existe) copyFileSync(sauvegarde.cible, cible);
    else rmSync(cible, { force: true });
  }
  if (sauvegardes.length > 0) rmSync(dirname(sauvegardes[0].cible), { recursive: true, force: true });
}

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

/** Démarre un serveur de test si `--base` ne répond pas ; rend le processus à couper (ou null). */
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

/** Navigue une URL et rend le snapshot DOM + l'état HTTP ; refuse un écran muet. */
async function lire(page, url, ecran) {
  const reponse = await page.goto(`${base}${url}`, { waitUntil: 'load', timeout: 20_000 });
  await page.waitForLoadState('networkidle').catch(() => {});
  await page.waitForTimeout(150);
  const statut = reponse ? reponse.status() : null;
  if (statut === null || statut >= 400) {
    throw new Error(`${ecran} : ${url} répond ${statut}`);
  }
  return {
    demande: url,
    url_finale: new URL(page.url()).pathname + new URL(page.url()).search,
    statut,
    ...(await page.evaluate(instantane)),
  };
}

/** Mesure les 24 écrans dans un contexte (desktop ou mobile) et rend une Map écran → snapshot. */
async function mesurerContexte(navigateur, options, definitions) {
  const contexte = await navigateur.newContext(options);
  const page = await contexte.newPage();
  const mesures = new Map();
  try {
    await connexion(page);
    for (const definition of definitions) {
      mesures.set(definition.ecran, await lire(page, definition.defaut, definition.ecran));
    }
  } finally {
    await contexte.close();
  }
  return mesures;
}

/** Construit la mesure d'un écran à partir de ses deux snapshot (union, sans invention). */
function mesurerEcran(definition, web, mobile) {
  const vues = [];
  const ids = new Set();
  for (const paire of actionsParUi(web, mobile)) {
    const snapshot = paire.web ? web : mobile;
    const destination = destinationAction(paire.element, snapshot.url_finale || definition.defaut);
    let id = identifiantAction(definition.ecran, paire.cle);
    if (ids.has(id)) {
      // Deux clés différentes peuvent slugifier à l'identique : suffixe court et déterministe
      // (l'ordre des clés est trié), sans casser le format `écran--clé`.
      let n = 2;
      while (ids.has(`${id}-${n}`)) n++;
      id = `${id}-${n}`;
    }
    ids.add(id);
    vues.push({
      id,
      ecran: definition.ecran,
      cle: paire.cle,
      // Le libellé peut porter un horodatage, un compteur ou un jeton : on le normalise pour que
      // rejouer la mesure rende EXACTEMENT le même fichier (les ids/méthodes/urls sont déjà stables).
      libelle: normaliser(paire.element.texte || paire.cle).slice(0, 120),
      // Un testid peut porter l'identifiant du fonds (`instantanes-deplier-3`) : même normalisation
      // que la clé, sinon le fichier changerait à chaque préparation.
      testid: paire.element.testid === null || paire.element.testid === undefined
        ? null
        : normaliser(paire.element.testid),
      tag: paire.element.tag ?? null,
      methode: destination.methode,
      url: destination.url,
      porte: destination.porte,
      web: paire.web ? 'oui' : 'non',
      mobile: paire.mobile ? 'oui' : 'non',
      etat: paire.etat,
    });
  }
  vues.sort((a, b) => a.id.localeCompare(b.id));
  // Les URL d'écran portent l'identifiant du fonds du jour (circuit, jeton de conflit) : on les
  // normalise aussi, sinon le fichier versionné change à chaque préparation.
  const url = (valeur) => (valeur === null || valeur === undefined ? null : normaliser(valeur));
  return {
    ecran: definition.ecran,
    url_defaut: url(definition.defaut),
    web: { url_finale: url(web.url_finale), statut: web.statut },
    mobile: { url_finale: url(mobile.url_finale), statut: mobile.statut },
    nombre: vues.length,
    actions: vues,
  };
}

const prep = preparer();
const sauvegardesEspace = sauvegarderEspace();
const serveur = await assurerServeur();
const definitions = ecrans(prep);
const navigateur = await chromium.launch();

try {
  viderEspaceMesure();
  const web = await mesurerContexte(navigateur, {
    viewport: { width: 1600, height: 900 }, locale: 'fr-CH',
  }, definitions);
  viderEspaceMesure();
  const mobile = await mesurerContexte(navigateur, {
    viewport: { width: 390, height: 844 }, locale: 'fr-CH',
    userAgent: USER_AGENT_MOBILE, isMobile: true, hasTouch: true, deviceScaleFactor: 3,
  }, definitions);

  const ecransMesures = definitions.map((definition) => mesurerEcran(
    definition,
    web.get(definition.ecran),
    mobile.get(definition.ecran),
  ));
  const actions = ecransMesures.flatMap((ecran) => ecran.actions);
  const compteParEtat = { partagee: 0, 'web seulement': 0, 'mobile seulement': 0, absente: 0 };
  for (const action of actions) compteParEtat[action.etat] += 1;

  const mesure = {
    lot: 'v5-actions-contrat',
    version: 1,
    source: 'DOM rendu des 24 écrans du Registre',
    viewports: { web: '1600x900', mobile: '390x844' },
    bascule_mobile: 'Bascule::clientMobile() rend null : le mobile est le rendu classique',
    espace_personnel: 'recents et favoris du compte de mesure vidés avant chaque contexte, '
      + 'restaurés après (état fixe, rejouable)',
    regle: 'Union des actions vues dans le DOM web et dans le DOM mobile. Aucune action non vue '
      + "n'entre dans la mesure ; les clés sont normalisées ({n}, {jeton}) et les identifiants "
      + 'dérivés de l’écran et de la clé, jamais d’un compteur.',
    total: actions.length,
    compte_par_etat: compteParEtat,
    ecrans: ecransMesures,
  };

  mkdirSync(dirname(sortieMesure), { recursive: true });
  writeFileSync(sortieMesure, `${JSON.stringify(mesure, null, 2)}\n`);
  console.log(`Mesure écrite : ${sortieMesure} — ${actions.length} action(s), ${ecransMesures.length} écran(s).`);
  console.log(`  partagée ${compteParEtat.partagee} · web seulement ${compteParEtat['web seulement']} `
    + `· mobile seulement ${compteParEtat['mobile seulement']} · absente ${compteParEtat.absente}`);

  execFileSync(process.env.PHP_BINARY || 'php', [
    resolve(RACINE, 'tools/ui/contrat-actions.php'),
    '--mesure', sortieMesure,
    '--sortie', sortieContrat,
  ], { cwd: RACINE, stdio: 'inherit' });
} finally {
  await navigateur.close();
  serveur?.kill();
  restaurerEspace(sauvegardesEspace);
}
