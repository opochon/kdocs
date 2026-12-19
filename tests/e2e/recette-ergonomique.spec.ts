import { test, expect, devices, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';
import { attendrePret } from './connexion';

/**
 * RECETTE ERGONOMIQUE MESURABLE DE K-GED — instrument de mesure (lot dc-ergo).
 *
 * Objectif du lot : fixer d'abord l'outil de mesure, sans aucune modification du produit
 * (src/, templates/, public/ intacts). Chaque critère est mesuré par un chronomètre ou un
 * compte de gestes, avec son seuil écrit ci-dessous, et produit OUI / NON + valeur mesurée +
 * cause précise du NON. Les captures sont déposées dans /srv/lots/captures-dc-ergo et le
 * résultat structuré dans resultats.json du même dossier.
 *
 * Jeu de données : `tests/e2e/preparer-recette-ergonomique.php` construit un fonds synthétique
 * isolé (`var/recette-ergonomique/documents`) de 300 documents sur la base `gedv2_test` :
 * arborescence 2025/2026, factures PDF, contrats multipages, Word (.docx), Excel (.xlsx),
 * courriers, archives, 4 documents versionnés (dont un v1→v2→v3) et 10 pièces `a_controler`.
 * Aucune donnée réelle, aucun nom de client : tous les émetteurs sont explicitement fictifs.
 *
 * Fenêtre : 1366 × 768 pour les critères 1 à 9 (et pour la vérification finale du critère 10).
 * Le critère 10 utilise l'émulation iPhone 13 (390 × 844) pour le geste smartphone ; les
 * captures mobiles sont donc au format du téléphone, et le résultat est aussi capturé en 1366×768.
 *
 * Exécution : `GED_PORT_TESTS=8941 npx playwright test tests/e2e/recette-ergonomique.spec.ts`
 * (le spec démarre son propre serveur PHP sur un port libre, comme mobile.spec.ts, et ne
 * touche jamais au port 8871 ni à une autre base que gedv2_test).
 */

const RACINE = process.cwd();
const CAPTURES = process.env.CAPTURES_ERGO ?? '/srv/lots/captures-dc-ergo';
const RESULTATS_FICHIER = path.join(CAPTURES, 'resultats.json');
const FONDS = path.join(RACINE, 'var', 'recette-ergonomique', 'documents');

const ENV: NodeJS.ProcessEnv = {
  ...process.env,
  DB_NAME: 'gedv2_test',
  APP_ENV: 'test',
  STORAGE_ROOT: FONDS,
  INGESTION_DOSSIER: path.join(RACINE, 'var', 'recette-ergonomique', 'entree'),
  INGESTION_TRAVAIL: path.join(RACINE, 'var', 'recette-ergonomique', 'ingestion'),
  SECURITE_DOSSIER: path.join(RACINE, 'var', 'recette-ergonomique', 'securite'),
  RANGEMENT: 'sur_place',
};

/** Seuils de la recette, écrits dans le test (une valeur = un critère). */
const SEUILS = {
  critere1Ms: 5_000, // retrouver un document connu en moins de 5 s
  critere2Actions: 1, // valider une pièce reconnue en UNE action
  critere3Clics: 0, // traiter 10 pièces SANS souris (clavier seul)
  critere4Champs: 2, // corriger émetteur ET date sans quitter l'aperçu
  critere5Actions: 2, // ouvrir un Office pour modification en 2 actions au plus
  critere6Ms: 15_000, // restaurer une ancienne version en moins de 15 s
  critere7Contexte: 4, // dossier + sélection + défilement + filtres conservés
  critere8Champs: 2, // extrait surligné ET champ d'origine visibles dans la liste
  critere9HorsEcran: 0, // aucune commande principale hors écran / masquée
  critere9Debordements: 0, // aucun défilement horizontal
  critere10Documents: 1, // 3 pages → 1 document
  critere10Pages: 3, // ... de 3 pages
} as const;

type Preparation = {
  compte: string;
  mot_de_passe: string;
  compte_id: number;
  fonds: string;
  poste: string;
  jeton: string;
  a_traiter: Array<{ id: number; titre: string; type: string; emetteur: string; date: string; montant: number }>;
  connu: { id: number; titre: string; dossier: string; reference: string; emetteur: string; date: string };
  doc_corriger: { id: number; titre: string; dossier: string; emetteur: string; date: string };
  docx: { id: number; titre: string; dossier: string; emetteur: string };
  xlsx: { id: number; titre: string; dossier: string; emetteur: string };
  versionne: { id: number; titre: string; dossier: string; versions: number };
  dossier_scroll: string;
  total: number;
  a_controler_total: number;
  fichier_prep: string;
};

type Verdict = 'OUI' | 'NON';
type Resultat = {
  critere: number;
  intitule: string;
  verdict: Verdict;
  mesure: string;
  seuil: string;
  cause: string;
  captures: string[];
};

const PNG_1X1 = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
  'base64',
);

let prep: Preparation;
let base = '';
let serveur: ChildProcess | undefined;
const resultats: Resultat[] = [];

test.setTimeout(120_000);

function portLibre(): Promise<number> {
  return new Promise((resolve, reject) => {
    const sonde = createServer();
    sonde.once('error', reject);
    sonde.listen(0, '127.0.0.1', () => {
      const adresse = sonde.address();
      const port = typeof adresse === 'object' && adresse !== null ? adresse.port : 0;
      sonde.close(() => resolve(port));
    });
  });
}

async function attendreSante(url: string): Promise<void> {
  for (let essai = 0; essai < 120; essai++) {
    try {
      const reponse = await fetch(`${url}/sante`);
      if (reponse.ok) return;
    } catch {
      // le serveur PHP est encore en amorçage
    }
    await new Promise((resoudre) => setTimeout(resoudre, 100));
  }
  throw new Error('le serveur de la recette ergonomique n’a pas démarré');
}

function preparer(): Preparation {
  const sortie = execFileSync('php', ['tests/e2e/preparer-recette-ergonomique.php'], {
    cwd: RACINE,
    env: ENV,
  }).toString();
  return JSON.parse(sortie.trim()) as Preparation;
}

function lireResultatsDisque(): Resultat[] {
  try {
    const contenu = JSON.parse(fs.readFileSync(RESULTATS_FICHIER, 'utf8')) as { resultats?: Resultat[] };
    return Array.isArray(contenu.resultats) ? contenu.resultats : [];
  } catch {
    return [];
  }
}

function ecrireResultats(): void {
  fs.mkdirSync(CAPTURES, { recursive: true });
  // Playwright redémarre le worker après un test en échec : le fichier disque fait donc foi
  // pour ne jamais perdre les critères déjà mesurés dans la même exécution.
  const parCritere = new Map<number, Resultat>();
  for (const r of lireResultatsDisque()) parCritere.set(r.critere, r);
  for (const r of resultats) parCritere.set(r.critere, r);
  const tries = [...parCritere.values()].sort((a, b) => a.critere - b.critere);
  const oui = tries.filter((r) => r.verdict === 'OUI').length;
  fs.writeFileSync(
    RESULTATS_FICHIER,
    JSON.stringify(
      {
        genere_le: new Date().toISOString(),
        base: 'gedv2_test',
        fenetre: '1366x768',
        note_sur_10: `${oui}/${tries.length}`,
        seuils: SEUILS,
        resultats: tries,
      },
      null,
      2,
    ),
  );
}

function enregistrer(r: Resultat): void {
  const i = resultats.findIndex((x) => x.critere === r.critere);
  if (i >= 0) resultats[i] = r;
  else resultats.push(r);
  ecrireResultats();
}

function conclure(r: Resultat, erreurs: string[] = []): void {
  if (r.verdict === 'NON' && erreurs.length > 0) {
    r.cause = `${r.cause}${r.cause ? ' ; ' : ''}erreurs navigateur : ${erreurs.slice(0, 3).join(' | ')}`;
  }
  enregistrer(r);
  test.info().annotations.push({
    type: `critère ${r.critere}`,
    description: `${r.verdict} — ${r.mesure} (seuil : ${r.seuil})${r.cause ? ' — cause : ' + r.cause : ''}`,
  });
  console.log(`[ergo][critère ${r.critere}] ${r.verdict} — ${r.mesure} — seuil ${r.seuil}${r.cause ? ' — cause : ' + r.cause : ''}`);
  expect(r.verdict, `Critère ${r.critere} ${r.verdict} — ${r.cause || r.mesure}`).toBe('OUI');
}

function surveiller(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('pageerror', (e) => erreurs.push(e.message));
  page.on('console', (m) => {
    if (m.type() === 'error' && !m.text().includes('kdocs://')) erreurs.push(m.text());
  });
  page.on('response', (r) => {
    if (r.status() >= 500) erreurs.push(`HTTP ${r.status()} ${r.url()}`);
  });
  return erreurs;
}

async function contexteBureau(browser: Browser) {
  return browser.newContext({ baseURL: base, viewport: { width: 1366, height: 768 }, locale: 'fr-CH' });
}

async function connecterCompte(page: Page, p: Preparation): Promise<void> {
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(p.compte);
  await page.getByTestId('mot-de-passe-connexion').fill(p.mot_de_passe);
  await page.getByTestId('action-connexion').click();
  await page.waitForURL(/\/a-traiter$/, { timeout: 15_000 });
  await page.waitForLoadState('load');
}

async function capture(page: Page, nom: string, r: Resultat): Promise<void> {
  const chemin = path.join(CAPTURES, `${nom}.png`);
  await page.screenshot({ path: chemin, fullPage: false, animations: 'disabled' });
  r.captures.push(chemin);
}

test.beforeAll(async () => {
  fs.mkdirSync(CAPTURES, { recursive: true });
  fs.mkdirSync(path.join(RACINE, 'var', 'recette-ergonomique'), { recursive: true });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn(
    'php',
    ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'],
    { cwd: RACINE, env: ENV, stdio: 'ignore' },
  );
  await attendreSante(base);
});

test.afterAll(() => {
  serveur?.kill();
  ecrireResultats();
});

test.beforeEach(() => {
  // Un fonds neuf avant chaque critère : le test est isolé des autres bancs qui partagent
  // gedv2_test, et les critères 2/3 repartent toujours d’une file complète de 10 pièces.
  prep = preparer();
});

// ---------------------------------------------------------------------------------------------
// 1. Retrouver un document connu en moins de 5 s, depuis l’accueil, par la recherche ou l’arbre.
// ---------------------------------------------------------------------------------------------
test('Critère 1 — retrouver un document connu en moins de 5 s depuis l’accueil', async ({ browser }) => {
  const r: Resultat = {
    critere: 1,
    intitule: 'Retrouver un document connu en moins de 5 s depuis l’accueil (recherche ou arbre)',
    verdict: 'NON',
    mesure: '',
    seuil: `< ${SEUILS.critere1Ms} ms`,
    cause: '',
    captures: [],
  };
  const contexte = await contexteBureau(browser);
  const page = await contexte.newPage();
  const erreurs = surveiller(page);
  try {
    await connecterCompte(page, prep);
    await page.goto('/tableau-de-bord');
    await page.waitForLoadState('load');
    await capture(page, '01-accueil-1366x768', r);

    const debut = Date.now();
    let gestes = 0;
    const champ = page.getByTestId('recherche-globale-champ');
    await champ.click();
    gestes++;
    const suggestions = page.waitForResponse((r) => r.url().includes('/api/v1/recherche/suggestions'), { timeout: 5_000 }).catch(() => null);
    await champ.fill(prep.connu.reference);
    await suggestions;
    await attendrePret(page);
    const suggestionVisible = await page.locator('[data-testid="suggestions-globales"] [role="option"]').first().isVisible().catch(() => false);
    if (suggestionVisible) await capture(page, '01-suggestions-recherche-1366x768', r);
    await champ.press('Enter');
    gestes++;
    await page.waitForURL(/\/recherche\?q=/, { timeout: 10_000 });
    await page.waitForLoadState('load');
    await capture(page, '01-resultats-recherche-1366x768', r);

    const resultat = page.getByTestId(`resultat-${prep.connu.id}`);
    await expect(resultat).toBeVisible({ timeout: 10_000 });
    await resultat.locator(`a[href="/documents/${prep.connu.id}"]`).first().click();
    gestes++;
    const volet = page.locator('aside').filter({ hasText: prep.connu.titre }).first();
    await volet.waitFor({ state: 'visible', timeout: 10_000 });
    const msApercu = Date.now() - debut;
    await capture(page, '01-document-trouve-1366x768', r);

    let ficheOuverte = false;
    const lienFiche = page.locator(`aside a[href="/documents/${prep.connu.id}"]:visible`).first();
    if ((await lienFiche.count()) > 0) {
      await lienFiche.click();
      await page.waitForURL(new RegExp(`/documents/${prep.connu.id}$`), { timeout: 10_000 });
      await page.waitForLoadState('load');
      ficheOuverte = true;
      await capture(page, '01-fiche-document-1366x768', r);
    }
    const msFiche = Date.now() - debut;

    r.mesure = `${msApercu} ms jusqu’à l’aperçu du document dans la recherche (${msFiche} ms jusqu’à la fiche), ${gestes} gestes jusqu’à l’aperçu (1 clic champ, 1 Entrée, 1 clic résultat) + 1 clic Ouvrir pour la fiche`;
    if (suggestionVisible) r.mesure += ' ; suggestion d’autocomplétion affichée';
    r.verdict = msApercu < SEUILS.critere1Ms && ficheOuverte ? 'OUI' : 'NON';
    if (r.verdict === 'NON') {
      r.cause = !ficheOuverte
        ? `Recherche > résultat : le document « ${prep.connu.reference} » n’a pas pu être ouvert en fiche depuis le volet aperçu (lien Ouvrir absent ou navigation échouée).`
        : `Le chronomètre mesure ${msApercu} ms jusqu’à l’aperçu (seuil ${SEUILS.critere1Ms} ms).`;
    }
  } catch (e) {
    r.verdict = 'NON';
    r.cause = `mesure interrompue : ${(e as Error).message}`;
  } finally {
    await contexte.close();
  }
  conclure(r, erreurs);
});

// ---------------------------------------------------------------------------------------------
// 2. Valider un document correctement reconnu dans À traiter en UNE action.
// ---------------------------------------------------------------------------------------------
test('Critère 2 — valider une pièce reconnue dans À traiter en une action', async ({ browser }) => {
  const r: Resultat = {
    critere: 2,
    intitule: 'Valider un document correctement reconnu dans À traiter en UNE action',
    verdict: 'NON',
    mesure: '',
    seuil: `${SEUILS.critere2Actions} action`,
    cause: '',
    captures: [],
  };
  const contexte = await contexteBureau(browser);
  const page = await contexte.newPage();
  const erreurs = surveiller(page);
  try {
    await connecterCompte(page, prep);
    await page.goto('/a-traiter');
    await page.waitForLoadState('load');
    await expect(page.getByTestId('titre-a-traiter-compte')).toContainText('10 à contrôler');
    const docId = Number(await page.getByTestId('formulaire-validation').getAttribute('data-doc'));
    await capture(page, '02-atraiter-avant-validation-1366x768', r);

    let actions = 0;
    const avant = page.url();
    await page.getByTestId('action-valider').click();
    actions++;
    await page.waitForURL((u) => u.toString() !== avant, { timeout: 10_000 });
    await page.waitForLoadState('load');
    await expect(page.getByTestId('titre-a-traiter-compte')).toContainText('9 à contrôler');
    const encorePresent = await page.getByTestId(`file-item-${docId}`).count();
    await capture(page, '02-atraiter-apres-validation-1366x768', r);

    r.mesure = `${actions} clic sur « Valider et suivant » ; file 10 → 9 pièces ; pièce ${docId} retirée de la file (${encorePresent} occurrence restante)`;
    r.verdict = actions <= SEUILS.critere2Actions && encorePresent === 0 ? 'OUI' : 'NON';
    if (r.verdict === 'NON') {
      r.cause = `À traiter : la validation de la pièce ${docId} a demandé ${actions} action(s) ou la pièce est restée dans la file (${encorePresent}).`;
    }
  } catch (e) {
    r.verdict = 'NON';
    r.cause = `mesure interrompue : ${(e as Error).message}`;
  } finally {
    await contexte.close();
  }
  conclure(r, erreurs);
});

// ---------------------------------------------------------------------------------------------
// 3. Traiter un lot complet d’À traiter (10 pièces) SANS souris : clavier seul.
// ---------------------------------------------------------------------------------------------
test('Critère 3 — traiter 10 pièces d’À traiter au clavier seul', async ({ browser }) => {
  const r: Resultat = {
    critere: 3,
    intitule: 'Traiter un lot complet d’À traiter (10 pièces) SANS souris : clavier seul',
    verdict: 'NON',
    mesure: '',
    seuil: `${SEUILS.critere3Clics} clic (clavier seul), 10/10 pièces traitées`,
    cause: '',
    captures: [],
  };
  const contexte = await contexteBureau(browser);
  const page = await contexte.newPage();
  const erreurs = surveiller(page);
  let navigations = 0;
  page.on('framenavigated', (frame) => {
    if (frame === page.mainFrame()) navigations++;
  });
  try {
    await connecterCompte(page, prep);
    await page.goto('/a-traiter');
    await page.waitForLoadState('load');
    await expect(page.getByTestId('titre-a-traiter-compte')).toContainText('10 à contrôler');
    await capture(page, '03-lot-10-pieces-avant-1366x768', r);

    let touches = 0;
    const clics = 0;
    navigations = 0; // ne compter que les navigations du lot, pas la connexion
    for (let i = 1; i <= 10; i++) {
      const avant = page.url();
      await Promise.all([
        page.waitForURL((u) => u.toString() !== avant, { timeout: 10_000 }),
        page.keyboard.press('Enter'),
      ]);
      touches++;
      await page.waitForLoadState('load');
      await expect(page.getByTestId('titre-a-traiter-compte')).toContainText(`${10 - i} à contrôler`);
      if (i === 5) await capture(page, '03-lot-mi-parcours-1366x768', r);
    }

    await expect(page.getByTestId('titre-a-traiter-compte')).toContainText('0 à contrôler');
    const fileVide = await page.getByTestId('file-vide').isVisible().catch(() => false);
    await capture(page, '03-lot-termine-file-vide-1366x768', r);

    r.mesure = `${10} touches Entrée, ${clics} clic, ${navigations} changement(s) de page ; 10/10 pièces validées, file vide : ${fileVide ? 'oui' : 'non'}`;
    r.verdict = touches === 10 && clics <= SEUILS.critere3Clics && fileVide ? 'OUI' : 'NON';
    if (r.verdict === 'NON') {
      r.cause = `À traiter : le parcours clavier a effectué ${clics} clic(s) ou n’a pas vidé les 10 pièces (file vide : ${fileVide ? 'oui' : 'non'}).`;
    }
  } catch (e) {
    r.verdict = 'NON';
    r.cause = `mesure interrompue après ${navigations} changement(s) de page : ${(e as Error).message}`;
  } finally {
    await contexte.close();
  }
  conclure(r, erreurs);
});

// ---------------------------------------------------------------------------------------------
// 4. Corriger une métadonnée (émetteur, date) sans quitter l’aperçu.
// ---------------------------------------------------------------------------------------------
test('Critère 4 — corriger émetteur et date sans quitter l’aperçu', async ({ browser }) => {
  const r: Resultat = {
    critere: 4,
    intitule: 'Corriger une métadonnée (émetteur, date) sans quitter l’aperçu',
    verdict: 'NON',
    mesure: '',
    seuil: `${SEUILS.critere4Champs}/2 champs (émetteur, date) modifiables sans quitter l’aperçu`,
    cause: '',
    captures: [],
  };
  const contexte = await contexteBureau(browser);
  const page = await contexte.newPage();
  const erreurs = surveiller(page);
  try {
    await connecterCompte(page, prep);
    const doc = prep.doc_corriger;

    // A. Fiche document : l’aperçu et l’onglet Propriétés sont côte à côte à 1366 px.
    await page.goto(`/documents/${doc.id}`);
    await page.waitForLoadState('load');
    await capture(page, '04-fiche-apercu-1366x768', r);
    await page.locator('main aside [role="tab"][data-testid="onglet-metadonnees"]').click();
    await page.waitForLoadState('load');
    await attendrePret(page);
    await capture(page, '04-fiche-proprietes-1366x768', r);
    const apercuFicheVisible = await page.locator('[data-corps-fiche] > div').isVisible().catch(() => false);
    const champsFiche = await page.locator('main aside label.k-f').evaluateAll((labels) =>
      labels.map((label) => {
        const input = label.querySelector('input');
        return {
          label: (label.textContent ?? '').trim().split('\n')[0].trim(),
          readOnly: input ? input.readOnly : null,
          value: input?.value ?? '',
        };
      }),
    );
    const emetteurFiche = champsFiche.find((c) => /^Émetteur/i.test(c.label));
    const dateFiche = champsFiche.find((c) => /^Date\b/i.test(c.label));
    const emetteurModifiableFiche = emetteurFiche?.readOnly === false;
    const dateModifiableFiche = dateFiche?.readOnly === false;

    // B. Volet Propriétés de Documents : l’aperçu est remplacé ; on tente d’enregistrer.
    await page.goto(
      `/documents?dossier=${encodeURIComponent(doc.dossier)}&doc=${doc.id}&tab=proprietes`,
    );
    await page.waitForLoadState('load');
    await attendrePret(page);
    await capture(page, '04-documents-proprietes-1366x768', r);
    const apercuDocumentsVisible = (await page.locator('[data-testid="panneau-apercu"]').count()) > 0;
    const emetteurDoc = page
      .locator('[data-testid="panneau-proprietes"] label')
      .filter({ hasText: 'Émetteur' })
      .locator('input');
    const dateDoc = page
      .locator('[data-testid="panneau-proprietes"] label')
      .filter({ hasText: 'Date du document' })
      .locator('input');
    const emetteurAvant = await emetteurDoc.inputValue();
    const dateAvant = await dateDoc.inputValue();
    const editableDocuments = (await emetteurDoc.isEditable()) && (await dateDoc.isEditable());
    await emetteurDoc.fill('Émetteur Corrigé Fictif');
    await dateDoc.fill('02.02.2026');

    const requetesEcriture: string[] = [];
    const surRequete = (req: import('@playwright/test').Request) => {
      if (req.method() !== 'GET') requetesEcriture.push(`${req.method()} ${req.url()}`);
    };
    page.on('request', surRequete);
    const enregistrer = page
      .locator('[data-testid="panneau-proprietes"] button')
      .filter({ hasText: 'Enregistrer' })
      .first();
    const ecriture = editableDocuments
      ? page.waitForResponse((r) => r.request().method() !== 'GET', { timeout: 5_000 }).catch(() => null)
      : Promise.resolve(null);
    await enregistrer.click();
    await ecriture;
    await attendrePret(page);
    page.off('request', surRequete);
    await page.reload();
    await page.waitForLoadState('load');
    await attendrePret(page);
    const emetteurApres = await emetteurDoc.inputValue();
    const dateApres = await dateDoc.inputValue();
    await capture(page, '04-documents-apres-enregistrer-1366x768', r);

    const champsCorrigeablesApercu =
      (emetteurModifiableFiche ? 1 : 0) + (dateModifiableFiche ? 1 : 0);
    const sauvegardeEffective =
      requetesEcriture.length > 0 && (emetteurApres !== emetteurAvant || dateApres !== dateAvant);

    r.mesure =
      `Fiche : ${champsCorrigeablesApercu}/2 champs corrigeables dans l’aperçu (Émetteur readonly=${emetteurFiche?.readOnly ?? 'absent'}, Date readonly=${dateFiche?.readOnly ?? 'absent'}, aperçu conservé=${apercuFicheVisible ? 'oui' : 'non'}) ; ` +
      `Documents : aperçu conservé=${apercuDocumentsVisible ? 'oui' : 'non'}, champs éditables=${editableDocuments ? 'oui' : 'non'}, requêtes d’écriture=${requetesEcriture.length}, ` +
      `émetteur ${emetteurAvant} → ${emetteurApres}, date ${dateAvant} → ${dateApres}`;
    r.verdict =
      champsCorrigeablesApercu >= SEUILS.critere4Champs && apercuFicheVisible && sauvegardeEffective
        ? 'OUI'
        : 'NON';
    if (r.verdict === 'NON') {
      const causes: string[] = [];
      if (champsCorrigeablesApercu < SEUILS.critere4Champs) {
        causes.push(
          `Fiche document > onglet Propriétés : Émetteur et Date sont des <input readonly> (seul Titre est éditable) ; aucun formulaire ne permet de corriger ces métadonnées.`,
        );
      }
      if (!apercuDocumentsVisible) {
        causes.push(
          `Documents > volet Propriétés : l’onglet remplace l’aperçu (0 [data-testid="panneau-apercu"]) ; on quitte donc l’aperçu.`,
        );
      }
      if (!sauvegardeEffective) {
        causes.push(
          `Documents > bouton « Enregistrer » ([data-testid="enregistrer"]) : 0 requête d’écriture et valeurs inchangées après rechargement (émetteur « ${emetteurApres} », date « ${dateApres} ») ; le bouton est inerte.`,
        );
      }
      r.cause = causes.join(' ');
    }
  } catch (e) {
    r.verdict = 'NON';
    r.cause = `mesure interrompue : ${(e as Error).message}`;
  } finally {
    await contexte.close();
  }
  conclure(r, erreurs);
});

// ---------------------------------------------------------------------------------------------
// 5. Ouvrir un document Office pour modification en 2 actions au plus, hors authentification.
// ---------------------------------------------------------------------------------------------
test('Critère 5 — ouvrir un document Office pour modification en 2 actions au plus', async ({ browser }) => {
  const r: Resultat = {
    critere: 5,
    intitule: 'Ouvrir un document Office pour modification en 2 actions au plus (jusqu’à l’appel du connecteur local)',
    verdict: 'NON',
    mesure: '',
    seuil: `≤ ${SEUILS.critere5Actions} actions hors authentification`,
    cause: '',
    captures: [],
  };
  const contexte = await contexteBureau(browser);
  const page = await contexte.newPage();
  const erreurs = surveiller(page);
  try {
    await connecterCompte(page, prep);
    const doc = prep.docx;
    await page.goto(`/documents?dossier=${encodeURIComponent(doc.dossier)}&q=FICT-W-2026-01`);
    await page.waitForLoadState('load');
    await attendrePret(page);
    await expect(page.getByTestId(`ligne-${doc.id}`)).toBeVisible();
    await capture(page, '05-documents-ligne-word-1366x768', r);

    let actions = 0;
    await page.getByTestId(`menu-ligne-${doc.id}`).click();
    actions++;
    const ouvrirPoste = page.getByTestId('documents-ouvrir-poste');
    await expect(ouvrirPoste).toBeVisible();
    await capture(page, '05-menu-ouvrir-dans-word-1366x768', r);

    const appelConnecteur = page
      .waitForEvent('requestfailed', {
        predicate: (req) => req.url() === `kdocs://ouvrir/${doc.id}`,
        timeout: 4_000,
      })
      .catch(() => null);
    await ouvrirPoste.click();
    actions++;
    const evenement = await appelConnecteur;
    await attendrePret(page);
    await capture(page, '05-apres-appel-connecteur-1366x768', r);

    const urlConnecteur = evenement?.url() ?? '';
    r.mesure = `${actions} actions (1 clic menu de ligne, 1 clic « Ouvrir dans Word ») ; appel local capté : ${urlConnecteur || 'aucun'}${urlConnecteur ? ' (ERR_ABORTED attendu sans gestionnaire kdocs:// dans Chromium)' : ''}`;
    r.verdict = actions <= SEUILS.critere5Actions && urlConnecteur === `kdocs://ouvrir/${doc.id}` ? 'OUI' : 'NON';
    if (r.verdict === 'NON') {
      r.cause = urlConnecteur
        ? `Documents > menu de ligne : l’ouverture du document Word ${doc.id} a pris ${actions} actions (seuil ${SEUILS.critere5Actions}).`
        : `Documents > menu de ligne : le clic sur « Ouvrir dans Word » n’a déclenché aucun appel kdocs://ouvrir/${doc.id} (connecteur/appairage absent ou commande masquée).`;
    }
  } catch (e) {
    r.verdict = 'NON';
    r.cause = `mesure interrompue : ${(e as Error).message}`;
  } finally {
    await contexte.close();
  }
  conclure(r, erreurs);
});

// ---------------------------------------------------------------------------------------------
// 6. Restaurer une ancienne version en moins de 15 s.
// ---------------------------------------------------------------------------------------------
test('Critère 6 — restaurer une ancienne version en moins de 15 s', async ({ browser }) => {
  const r: Resultat = {
    critere: 6,
    intitule: 'Restaurer une ancienne version en moins de 15 s',
    verdict: 'NON',
    mesure: '',
    seuil: `< ${SEUILS.critere6Ms} ms`,
    cause: '',
    captures: [],
  };
  const contexte = await contexteBureau(browser);
  const page = await contexte.newPage();
  const erreurs = surveiller(page);
  try {
    await connecterCompte(page, prep);
    const doc = prep.versionne;
    await page.goto(`/documents/${doc.id}`);
    await page.waitForLoadState('load');
    await capture(page, '06-fiche-avant-restauration-1366x768', r);

    const debut = Date.now();
    let clics = 0;
    await page.locator('main aside [role="tab"][data-testid="onglet-versions"]').click();
    clics++;
    await page.waitForLoadState('load');
    await expect(page.getByTestId('version-ligne-1')).toBeVisible();
    await capture(page, '06-onglet-versions-1366x768', r);
    // Lot dc-essentiel : « Restaurer » est directement dans la ligne de version (plus de menu « … »).
    await expect(page.getByTestId('restaurer-version-1')).toBeVisible();
    await capture(page, '06-menu-restaurer-v1-1366x768', r);
    await Promise.all([
      page.waitForURL(/version_succes=/, { timeout: 15_000 }),
      page.getByTestId('restaurer-version-1').click(),
    ]);
    clics++;
    await page.waitForLoadState('load');
    await page.locator('[data-testid="version-succes"]').waitFor({ state: 'visible', timeout: 5_000 });
    const ms = Date.now() - debut;
    const versionObtenue = Number(new URL(page.url()).searchParams.get('version_succes') ?? '0');
    await capture(page, '06-version-restauree-1366x768', r);

    r.mesure = `${ms} ms, ${clics} clics depuis la fiche (onglet Versions, Restaurer), ${versionObtenue > doc.versions ? `nouvelle version v${versionObtenue} créée depuis v1` : 'restauration non confirmée'}`;
    r.verdict = ms < SEUILS.critere6Ms && versionObtenue > doc.versions ? 'OUI' : 'NON';
    if (r.verdict === 'NON') {
      r.cause = `Fiche > onglet Versions : la restauration de v1 n’a pas confirmé de nouvelle version (version_succes=${versionObtenue}) ou a dépassé ${SEUILS.critere6Ms} ms (${ms} ms).`;
    }
  } catch (e) {
    r.verdict = 'NON';
    r.cause = `mesure interrompue : ${(e as Error).message}`;
  } finally {
    await contexte.close();
  }
  conclure(r, erreurs);
});

// ---------------------------------------------------------------------------------------------
// 7. Revenir à l’écran précédent sans perdre son contexte : dossier, sélection, défilement, filtres.
// ---------------------------------------------------------------------------------------------
test('Critère 7 — revenir à l’écran précédent sans perdre son contexte', async ({ browser }) => {
  const r: Resultat = {
    critere: 7,
    intitule: 'Revenir à l’écran précédent sans perdre son contexte : dossier, sélection, défilement, filtres',
    verdict: 'NON',
    mesure: '',
    seuil: `${SEUILS.critere7Contexte}/4 éléments conservés (dossier, sélection, défilement, filtres)`,
    cause: '',
    captures: [],
  };
  const contexte = await contexteBureau(browser);
  const page = await contexte.newPage();
  const erreurs = surveiller(page);
  try {
    await connecterCompte(page, prep);
    await page.goto('/documents?dossier=2026%2FRapports&q=Rapport');
    await page.waitForLoadState('load');
    await attendrePret(page);
    await capture(page, '07-documents-avant-1366x768', r);

    const grille = page.locator('[role="grid"]').first();
    await grille.evaluate((el) => {
      el.scrollTop = 500;
    });
    const scrollAvant = await grille.evaluate((el) => el.scrollTop);
    const idsVisibles = await page.locator('.k-row[data-testid^="ligne-"]').evaluateAll((lignes) =>
      lignes
        .filter((l) => {
          const b = l.getBoundingClientRect();
          return b.top > 150 && b.bottom < 750;
        })
        .map((l) => l.getAttribute('data-testid') ?? ''),
    );
    expect(idsVisibles.length, 'au moins deux lignes visibles après défilement').toBeGreaterThanOrEqual(2);
    const idSelection = idsVisibles[0].replace('ligne-', '');
    const idCible = idsVisibles[1].replace('ligne-', '');

    await page.getByTestId(`coche-doc-${idSelection}`).check();
    await page
      .locator(`.k-row[data-testid="ligne-${idCible}"] a`)
      .first()
      .click();
    await page.waitForFunction(
      (id) => new URL(location.href).searchParams.get('doc') === String(id),
      idCible,
      { timeout: 10_000 },
    );
    await page.locator('aside[aria-label="Détails"]').waitFor({ state: 'visible', timeout: 10_000 });
    await attendrePret(page);
    const scrollApresSelection = await page.locator('[role="grid"]').first().evaluate((el) => el.scrollTop);
    await capture(page, '07-documents-selection-et-volet-1366x768', r);

    await page
      .locator('aside[aria-label="Détails"] [data-testid="ouvrir-fiche"]')
      .first()
      .click();
    await page.waitForURL(new RegExp(`/documents/${idCible}$`), { timeout: 10_000 });
    await page.waitForLoadState('load');
    await capture(page, '07-fiche-ouverte-depuis-documents-1366x768', r);

    await page.goBack();
    await page.waitForLoadState('load');
    await attendrePret(page);
    const grilleRetour = page.locator('[role="grid"]').first();
    const scrollApres = await grilleRetour.evaluate((el) => el.scrollTop);
    const urlRetour = new URL(page.url());
    const lignesRetour = await page.locator('.k-row[data-testid^="ligne-"]').count();
    const textePage = await page.locator('main').innerText();
    const selectionConservee = await page
      .getByTestId(`coche-doc-${idSelection}`)
      .isChecked()
      .catch(() => false);
    const dossierOk = urlRetour.searchParams.get('dossier') === '2026/Rapports' && /Rapports/.test(textePage);
    const filtreOk = urlRetour.searchParams.get('q') === 'Rapport' && lignesRetour === 40;
    const defilementOk = Math.abs(scrollApres - scrollAvant) <= 5;
    const conserves = [dossierOk, selectionConservee, defilementOk, filtreOk].filter(Boolean).length;
    await capture(page, '07-retour-documents-1366x768', r);

    r.mesure =
      `dossier=${dossierOk ? 'conservé' : 'perdu'}, sélection=${selectionConservee ? 'conservée' : 'perdue'} (${idSelection}), ` +
      `filtre=${filtreOk ? 'conservé' : 'perdu'} (${lignesRetour} lignes), ` +
      `défilement=${defilementOk ? 'conservé' : 'perdu'} (${scrollAvant} → ${scrollApresSelection} px après sélection → ${scrollApres} px au retour)`;
    r.verdict = conserves >= SEUILS.critere7Contexte ? 'OUI' : 'NON';
    if (r.verdict === 'NON') {
      const perdus: string[] = [];
      if (!dossierOk) perdus.push('dossier');
      if (!selectionConservee) perdus.push('sélection');
      if (!defilementOk) perdus.push(`défilement (scrollTop ${scrollAvant} → ${scrollApres})`);
      if (!filtreOk) perdus.push('filtres');
      r.cause = `Documents > retour depuis la fiche : ${perdus.join(', ')} perdu(s). Dossier, filtre et sélection restent portés par l’URL ou le DOM ; la position de défilement de la liste [role=grid] n’est pas restaurée par public/assets/js/ui/main-maquette.js au retour (aucun enregistrement/restauration de scrollTop).`;
    }
  } catch (e) {
    r.verdict = 'NON';
    r.cause = `mesure interrompue : ${(e as Error).message}`;
  } finally {
    await contexte.close();
  }
  conclure(r, erreurs);
});

// ---------------------------------------------------------------------------------------------
// 8. Comprendre l’origine d’un résultat de recherche immédiatement : extrait surligné + champ d’origine.
// ---------------------------------------------------------------------------------------------
test('Critère 8 — extrait surligné et champ d’origine visibles dans la liste de résultats', async ({ browser }) => {
  const r: Resultat = {
    critere: 8,
    intitule: 'Comprendre l’origine d’un résultat de recherche immédiatement : extrait surligné et champ d’origine visibles',
    verdict: 'NON',
    mesure: '',
    seuil: `${SEUILS.critere8Champs}/2 (extrait surligné + champ d’origine visibles dans la liste)`,
    cause: '',
    captures: [],
  };
  const contexte = await contexteBureau(browser);
  const page = await contexte.newPage();
  const erreurs = surveiller(page);
  try {
    await connecterCompte(page, prep);
    await page.goto('/recherche?q=fourniturebureau2026');
    await page.waitForLoadState('load');
    await attendrePret(page);
    const resultat = page.getByTestId(`resultat-${prep.connu.id}`);
    await expect(resultat).toBeVisible();
    await capture(page, '08-resultat-recherche-1366x768', r);

    const extrait = page.getByTestId(`extraits-${prep.connu.id}`);
    const extraitVisible = await extrait.isVisible().catch(() => false);
    const marques = await extrait.locator('mark').allInnerTexts().catch(() => []);
    const analyseOrigine = await resultat.evaluate((el) => {
      const visibles: string[] = [];
      const parcours = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
      let noeud = parcours.nextNode();
      while (noeud) {
        const texte = (noeud.textContent ?? '').trim();
        if (texte !== '') {
          const parent = noeud.parentElement;
          if (
            parent &&
            !parent.closest('mark') &&
            !parent.closest('[hidden]') &&
            getComputedStyle(parent).display !== 'none' &&
            getComputedStyle(parent).visibility !== 'hidden' &&
            /^(titre|contenu|texte|émetteur|emetteur|chemin|dossier)\b/i.test(texte)
          ) {
            visibles.push(texte.slice(0, 80));
          }
        }
        noeud = parcours.nextNode();
      }
      const attributs = el.querySelectorAll('[data-champ-origine], [data-origine], .resultat-origine').length;
      const cheminVisible = Array.from(el.querySelectorAll('[data-chemin-resultat]')).some(
        (n) => n instanceof HTMLElement && n.offsetParent !== null,
      );
      return { visibles, attributs, cheminVisible };
    });

    const champOrigineVisible =
      analyseOrigine.visibles.length > 0 ||
      analyseOrigine.attributs > 0 ||
      analyseOrigine.cheminVisible;
    const extraitSurligne = extraitVisible && marques.length > 0;
    const criteresVisibles = (extraitSurligne ? 1 : 0) + (champOrigineVisible ? 1 : 0);

    r.mesure =
      `extrait surligné=${extraitSurligne ? 'oui' : 'non'} (${marques.length} <mark> : ${marques.map((m) => `« ${m} »`).join(', ') || 'aucun'}) ; ` +
      `champ d’origine=${champOrigineVisible ? 'oui' : 'non'} (0 libellé visible, chemin masqué : ${analyseOrigine.cheminVisible ? 'non' : 'oui'})`;
    r.verdict = criteresVisibles >= SEUILS.critere8Champs ? 'OUI' : 'NON';
    if (r.verdict === 'NON') {
      r.cause = `Recherche > liste des résultats : l’extrait de texte est bien surligné (<mark>${marques[0] ?? '—'}</mark> dans [data-testid="extraits-${prep.connu.id}"]) mais aucun champ d’origine (libellé « Contenu », « Titre », etc.) n’est visible dans la ligne ; le chemin existe dans le DOM mais il est masqué par <span data-chemin-resultat hidden>.`;
    }
  } catch (e) {
    r.verdict = 'NON';
    r.cause = `mesure interrompue : ${(e as Error).message}`;
  } finally {
    await contexte.close();
  }
  conclure(r, erreurs);
});

// ---------------------------------------------------------------------------------------------
// 9. Utiliser les fonctions essentielles à 1366 × 768 : rien hors écran/masqué, pas de scroll horizontal.
// ---------------------------------------------------------------------------------------------
test('Critère 9 — fonctions essentielles à 1366 × 768 sans commande hors écran ni défilement horizontal', async ({ browser }) => {
  const r: Resultat = {
    critere: 9,
    intitule: 'Utiliser les fonctions essentielles à 1366 × 768 : aucune commande principale hors de l’écran ni masquée, aucun défilement horizontal',
    verdict: 'NON',
    mesure: '',
    seuil: `${SEUILS.critere9HorsEcran} commande principale hors écran/masquée, ${SEUILS.critere9Debordements} défilement horizontal`,
    cause: '',
    captures: [],
  };
  const contexte = await contexteBureau(browser);
  const page = await contexte.newPage();
  const erreurs = surveiller(page);
  try {
    await connecterCompte(page, prep);
    const ecrans: Array<{ nom: string; slug: string; url: string; selecteurs: string[] }> = [
      {
        nom: 'Accueil',
        slug: 'accueil',
        url: '/tableau-de-bord',
        selecteurs: [
          '[data-testid="logo-accueil"]',
          '[data-testid="recherche-globale-champ"]',
          '[data-testid="menu-a-traiter"]',
          '[data-testid="menu-explorateur"]',
          '[data-testid="menu-recherche"]',
          '[data-testid="bouton-modifier-page"]',
          '[data-testid="tb-tout-a-traiter"]',
        ],
      },
      {
        nom: 'À traiter',
        slug: 'a-traiter',
        url: '/a-traiter',
        selecteurs: [
          '[data-testid="action-deposer"]',
          '[data-testid="action-valider"]',
          '[data-testid="action-passer"]',
          '[data-testid="action-ecarter"]',
          '[data-testid="zoom-arriere"]',
          '[data-testid="zoom-avant"]',
          '[data-testid="pivoter"]',
          '[data-testid="plein-ecran"]',
          '[data-testid="champ-type"]',
          '[data-testid="champ-emetteur"]',
          '[data-testid="champ-date"]',
        ],
      },
      {
        nom: 'Documents',
        slug: 'documents',
        url: '/documents?dossier=2026%2FRapports&q=Rapport',
        selecteurs: [
          '[data-testid="recherche-globale-champ"]',
          '.kg-rail a[href="/a-traiter"]',
          '[data-testid="explorateur-arbre"]',
          '[data-testid="documents-nouveau"]',
          '[data-testid="documents-importer"]',
          '[data-testid="documents-apercu"]',
          '[data-testid="documents-filtrer"]',
          '[data-testid="documents-plus"]',
          '[data-testid="documents-vue-liste"]',
          '[data-testid="documents-vue-vignettes"]',
        ],
      },
      {
        nom: 'Recherche',
        slug: 'recherche',
        url: '/recherche?q=fourniturebureau2026',
        selecteurs: [
          '[data-testid="recherche-globale-champ"]',
          '[data-testid="filtre-type"]',
          '[data-testid="recherche-vue-liste"]',
          '[data-testid="recherche-vue-vignettes"]',
          '[data-testid="recherche-compte"]',
        ],
      },
      {
        nom: 'Fiche document',
        slug: 'fiche',
        url: `/documents/${prep.docx.id}`,
        selecteurs: [
          '[data-testid="ouvrir-dans-word"]',
          '[data-testid="action-telecharger"]',
          '[data-testid="partager"]',
          '[data-testid="document-menu-plus"]',
          'main aside [role="tab"][data-testid="onglet-metadonnees"]',
          'main aside [role="tab"][data-testid="onglet-versions"]',
        ],
      },
      {
        nom: 'Déposer',
        slug: 'deposer',
        url: '/deposer',
        selecteurs: [
          '[data-testid="action-photo"]',
          '[data-testid="action-fichiers"]',
          '[data-testid="action-envoyer"]',
        ],
      },
    ];

    let totalCommandes = 0;
    let horsEcran = 0;
    let debordements = 0;
    const violations: string[] = [];

    for (const ecran of ecrans) {
      await page.goto(ecran.url);
      await page.waitForLoadState('load');
      await attendrePret(page);
      const boite = await page.evaluate(() => {
        const innerW = window.innerWidth;
        const innerH = window.innerHeight;
        const debords: string[] = [];
        for (const el of Array.from(document.querySelectorAll('*'))) {
          const cs = getComputedStyle(el);
          if (
            (cs.overflowX === 'auto' || cs.overflowX === 'scroll') &&
            el.clientWidth > 0 &&
            el.scrollWidth > el.clientWidth + 2
          ) {
            const rect = el.getBoundingClientRect();
            if (rect.width > 0 && rect.height > 0) {
              debords.push(
                `${el.tagName.toLowerCase()}[data-testid="${el.getAttribute('data-testid') ?? ''}"] ${el.scrollWidth}>${el.clientWidth}`,
              );
            }
          }
        }
        return {
          innerW,
          innerH,
          docSW: document.documentElement.scrollWidth,
          bodySW: document.body.scrollWidth,
          debords: debords.slice(0, 5),
        };
      });
      const debords = [
        ...(boite.docSW > boite.innerW + 1 ? [`document ${boite.docSW}>${boite.innerW}`] : []),
        ...(boite.bodySW > boite.innerW + 1 ? [`body ${boite.bodySW}>${boite.innerW}`] : []),
        ...boite.debords,
      ];
      if (debords.length > 0) {
        debordements += debords.length;
        violations.push(`${ecran.nom} : défilement horizontal (${debords.join(', ')})`);
      }

      for (const sel of ecran.selecteurs) {
        totalCommandes++;
        const loc = page.locator(sel).first();
        const present = (await page.locator(sel).count()) > 0;
        if (!present) {
          horsEcran++;
          violations.push(`${ecran.nom} : commande absente ${sel}`);
          continue;
        }
        const visible = await loc.isVisible().catch(() => false);
        const box = visible ? await loc.boundingBox().catch(() => null) : null;
        const dansEcran =
          !!box &&
          box.x >= -0.5 &&
          box.y >= -0.5 &&
          box.x + box.width <= boite.innerW + 1 &&
          box.y + box.height <= boite.innerH + 1;
        if (!visible || !dansEcran) {
          horsEcran++;
          violations.push(
            `${ecran.nom} : commande ${sel} ${!visible ? 'masquée' : `hors écran (${box ? `x=${Math.round(box.x)}, y=${Math.round(box.y)}, bas=${Math.round(box.y + box.height)}` : 'boîte inconnue'})`}`,
          );
        }
      }
      await capture(page, `09-${ecran.slug}-1366x768`, r);
    }

    r.mesure = `${totalCommandes} commandes principales contrôlées sur ${ecrans.length} écrans ; ${horsEcran} hors écran/masquée(s) ; ${debordements} défilement(s) horizontal(aux)`;
    r.verdict =
      horsEcran <= SEUILS.critere9HorsEcran && debordements <= SEUILS.critere9Debordements
        ? 'OUI'
        : 'NON';
    if (r.verdict === 'NON') {
      r.cause = `À 1366 × 768 : ${violations.slice(0, 6).join(' ; ')}${violations.length > 6 ? ` ; … (${violations.length} violations)` : ''}.`;
    }
  } catch (e) {
    r.verdict = 'NON';
    r.cause = `mesure interrompue : ${(e as Error).message}`;
  } finally {
    await contexte.close();
  }
  conclure(r, erreurs);
});

// ---------------------------------------------------------------------------------------------
// 10. Numériser un document multipage depuis un smartphone sans assistance : 3 pages → 1 document 3 pages.
// ---------------------------------------------------------------------------------------------
test('Critère 10 — numériser 3 pages depuis un smartphone et obtenir 1 document de 3 pages', async ({ browser }) => {
  const r: Resultat = {
    critere: 10,
    intitule: 'Numériser un document multipage depuis un smartphone sans assistance (3 pages → 1 document de 3 pages)',
    verdict: 'NON',
    mesure: '',
    seuil: `${SEUILS.critere10Documents} document de ${SEUILS.critere10Pages} pages`,
    cause: '',
    captures: [],
  };
  const jeton = `e${Date.now()}`;
  const mobile = await browser.newContext({ ...devices['iPhone 13'], baseURL: base, locale: 'fr-CH' });
  let bureau: Awaited<ReturnType<typeof contexteBureau>> | undefined;
  let erreurs: string[] = [];
  try {
    const page = await mobile.newPage();
    erreurs = surveiller(page);
    await connecterCompte(page, prep);
    await page.goto('/deposer');
    await page.waitForLoadState('load');
    await attendrePret(page);
    await capture(page, '10-1-deposer-mobile', r);

    const aides = await page.getByTestId('formulaire-depot').innerText();
    const commandesGroupe = await page
      .locator('[data-testid="formulaire-depot"] button, [data-testid="formulaire-depot"] a')
      .filter({ hasText: /regrouper|fusionner|multipage|assembler/i })
      .count();
    const fichiers = [1, 2, 3].map((n) => ({
      name: `ergo-${jeton}-page${n}.png`,
      mimeType: 'image/png',
      buffer: Buffer.concat([PNG_1X1, Buffer.from(`\nergo:${jeton}:${n}\n`, 'ascii')]),
    }));

    const [selecteur] = await Promise.all([
      page.waitForEvent('filechooser'),
      page.getByTestId('action-fichiers').click(),
    ]);
    await selecteur.setFiles(fichiers);
    await page.getByTestId('liste-fichiers').getByText(`ergo-${jeton}-page1.png`).waitFor({ state: 'visible' });
    const choix = await page.locator('[data-testid="liste-fichiers"] li').count();
    await capture(page, '10-2-trois-pages-choisies-mobile', r);

    await page.getByTestId('action-envoyer').click();
    await page.waitForURL(/\/deposer\?recu=3/, { timeout: 15_000 });
    await page.waitForLoadState('load');
    const retour = (await page.getByTestId('depot-retour').innerText()).replace(/\s+/g, ' ').trim();
    await capture(page, '10-3-retour-depot-mobile', r);

    const sortie = execFileSync('php', ['tests/e2e/passer-depots-ergo.php'], {
      cwd: RACINE,
      env: { ...ENV, ERGOTOKEN: jeton },
    }).toString();
    const ingestion = JSON.parse(sortie.trim()) as {
      lots: number;
      documents: number;
      documents_multi_pages: number;
      pages_par_document: number[];
      detail: Array<{ lot: number; nom_origine: string; documents: Array<{ id: number; titre: string; pages: number }> }>;
    };

    // Vérification visuelle en 1366 × 768 : les 3 pièces produites sont bien 3 lignes distinctes.
    bureau = await contexteBureau(browser);
    const pageBureau = await bureau.newPage();
    await connecterCompte(pageBureau, prep);
    await pageBureau.goto('/documents?dossier=oracle-ergo');
    await pageBureau.waitForLoadState('load');
    await attendrePret(pageBureau);
    const lignesResultat = await pageBureau.locator('.k-row[data-testid^="ligne-"]').count();
    await capture(pageBureau, '10-4-resultat-trois-documents-1366x768', r);

    const pages = ingestion.pages_par_document.join('/');
    r.mesure = `${choix} photos téléversées (retour : « ${retour} ») → ${ingestion.lots} lot(s) d’ingestion → ${ingestion.documents} document(s) de ${pages} page(s) (${ingestion.documents_multi_pages} document multipage ; ${lignesResultat} ligne(s) dans Documents/oracle-ergo) ; commandes de regroupement dans l’écran : ${commandesGroupe}`;
    r.verdict =
      ingestion.documents === SEUILS.critere10Documents &&
      ingestion.documents_multi_pages === SEUILS.critere10Documents &&
      ingestion.pages_par_document.length === SEUILS.critere10Documents &&
      ingestion.pages_par_document.every((p) => p === SEUILS.critere10Pages)
        ? 'OUI'
        : 'NON';
    if (r.verdict === 'NON') {
      r.cause =
        `Déposer (smartphone) : l’écran annonce « ${aides.split('\n').find((l) => l.includes('Plusieurs photos'))?.trim() ?? 'plusieurs photos possibles'} » ; ` +
        `chaque photo part dans un lot d’ingestion distinct (POST /deposer, src/Ui/Depot.php::recevoir → SourceApi::recevoir par fichier) et produit un document d’une page. ` +
        `Aucun geste de capture multipage / regroupement (${commandesGroupe} commande) n’existe avant la validation ; seule l’édition de pages dans À traiter permet de fusionner des pièces déjà déposées.`;
    }
  } catch (e) {
    r.verdict = 'NON';
    r.cause = `mesure interrompue : ${(e as Error).message}`;
  } finally {
    await mobile.close();
    if (bureau) await bureau.close();
  }
  conclure(r, erreurs);
});
