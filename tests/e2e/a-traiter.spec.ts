import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';
import { connecter } from './connexion';

/**
 * Oracle du lot V2-03-écran — l'écran « À traiter » branché sur les VRAIES données.
 *
 * Le fonds de test est déposé par `tests/oracles/interface/preparer-a-traiter.php` via `DepotFichiers`
 * dans un dossier d'essai (`var/oracles/interface/documents`), JAMAIS dans `tests/corpus`. Pour que
 * l'application lise ce fonds sans dépendre de la racine du serveur Playwright, le parcours démarre son
 * propre serveur PHP avec ce `STORAGE_ROOT` — et se connecte avec `tests/e2e/connexion.ts`.
 *
 * Preuve : trois pièces validées au clavier (Entrée), sans souris, puis la quatrième pièce du même
 * émetteur arrive avec la source « habitude » (l'écran n'a jamais classé seul : seuls les choix humains
 * enseignent).
 */

const RACINE = process.cwd();
const DOSSIER_ORACLE = path.join(RACINE, 'var', 'oracles', 'interface');
const FONDS = path.join(DOSSIER_ORACLE, 'documents');

type Preparation = { emetteur: string; ids: number[] };

let serveur: ChildProcess | undefined;
let base = '';
let prep: Preparation;

async function portLibre(): Promise<number> {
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
  for (let essai = 0; essai < 100; essai++) {
    try {
      const reponse = await fetch(`${url}/sante`);
      if (reponse.ok) return;
    } catch {
      // le serveur PHP est encore en amorçage
    }
    await new Promise((resoudre) => setTimeout(resoudre, 100));
  }
  throw new Error('le serveur de l’oracle « À traiter » n’a pas démarré');
}

function preparer(): Preparation {
  const sortie = execFileSync('php', ['tests/oracles/interface/preparer-a-traiter.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS },
  }).toString();
  return JSON.parse(sortie) as Preparation;
}

function classerPiece4(): { source: string; type: string; valide: boolean; emetteur: string } {
  const sortie = execFileSync('php', ['tests/oracles/interface/classer-piece-4.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS },
  }).toString();
  return JSON.parse(sortie);
}

async function pageConnectee(browser: Browser): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  await connecter(page);

  return { page, fermer: () => contexte.close() };
}

test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  fs.mkdirSync(DOSSIER_ORACLE, { recursive: true });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS },
    stdio: 'ignore',
  });
  await attendreSante(base);
});

test.afterAll(() => {
  serveur?.kill();
});

test.beforeEach(() => {
  prep = preparer();
});

test('l’écran montre le fonds réel, la proposition du Classeur et l’aperçu', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/a-traiter');

    await expect(page.getByTestId('ecran-a-traiter')).toBeVisible();
    await expect(page.getByTestId('bilan-a-controler').locator('.valeur')).toHaveText(String(prep.ids.length));
    await expect(page.getByTestId('file-a-traiter')).toContainText('Facture oracle 1');
    await expect(page.getByTestId(`file-item-${prep.ids[0]}`)).toHaveAttribute('aria-current', 'true');

    // « Classement proposé » pré-rempli par ce que le Classeur a proposé : source (règle) et raison.
    await expect(page.getByTestId('formulaire-validation').locator('.source').first()).toContainText('Règle');
    await expect(page.getByTestId('raison-controle')).toContainText('confiance IA insuffisante');
    await expect(page.getByTestId('champ-emetteur')).toHaveValue(prep.emetteur);
    await expect(page.getByTestId('champ-type')).toHaveValue('Facture');

    // Aperçu réel : la visionneuse du secteur Aperçu, pas la page de papier.
    await expect(page.getByTestId('apercu')).toHaveAttribute('data-src', /\/documents\/\d+\/apercu\/fichier/);
    await expect(page.getByTestId('apercu')).toHaveAttribute('data-categorie', 'pdf');
    // Le PDF est réellement rendu par PDF.js : une page, un canevas, pas un cadre d'erreur.
    await expect(page.getByTestId('apercu').locator('canvas')).toBeVisible();
    await expect(page.getByTestId('visionneuse-page')).toContainText('page 1 / 1');
  } finally {
    await fermer();
  }
});

test('le dossier proposé suit les champs éditables du classement', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    const premier = prep.ids[0];
    await page.goto(`/a-traiter?doc=${premier}`);
    const rangement = page.getByTestId('chemin-rangement');
    await expect(rangement).toContainText('2026/Facture/Emetteur_Oracle_');

    // Le dossier n'est pas une saisie libre (la validation garde sa nomenclature), mais il se
    // recalcule à l'instant où l'humain corrige le type, l'émetteur ou la date.
    await page.getByTestId('champ-type').selectOption('Contrat');
    await expect(rangement).toContainText('2026/Contrat/Emetteur_Oracle_');

    await page.getByTestId('champ-emetteur').fill('Atelier Fictif SA');
    await expect(rangement).toContainText('2026/Contrat/Atelier_Fictif_SA/');

    await page.getByTestId('champ-date').fill('2025-03-02');
    await expect(rangement).toContainText('2025/Contrat/Atelier_Fictif_SA/');
  } finally {
    await fermer();
  }
});

test('la sélection et les flèches changent de pièce sans recharger la page', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/a-traiter');
    await page.evaluate(() => { (window as unknown as { __sansRechargement: number }).__sansRechargement = 1; });

    // Le clic sur le TITRE (le geste naturel de la liste) sélectionne lui aussi : URL par pushState,
    // aperçu et formulaire suivent, sans navigation pleine page. C'est le lien qui portait jusqu'ici
    // `href="/a-traiter?doc=…"` et rechargeait l'écran.
    const deuxieme = prep.ids[1];
    await page.getByTestId(`file-item-${deuxieme}`).click();
    await expect(page).toHaveURL(new RegExp(`doc=${deuxieme}$`));
    await expect(page.getByTestId('champ-titre')).toHaveValue(new RegExp(`Facture oracle 2`));
    await expect(page.getByTestId('apercu')).toHaveAttribute('data-src', new RegExp(`/documents/${deuxieme}/apercu/fichier`));
    // L'aperçu du nouveau document est rendu sans quitter la liste (PDF.js, pas une page de papier).
    await expect(page.getByTestId('apercu').locator('canvas')).toBeVisible();
    expect(await page.evaluate(() => (window as unknown as { __sansRechargement?: number }).__sansRechargement)).toBe(1);

    // Flèche bas : pièce suivante, toujours sans rechargement.
    await page.keyboard.press('ArrowDown');
    const troisieme = prep.ids[2];
    await expect(page).toHaveURL(new RegExp(`doc=${troisieme}$`));
    await expect(page.getByTestId('champ-titre')).toHaveValue(new RegExp(`Facture oracle 3`));
    await expect(page.getByTestId('apercu').locator('canvas')).toBeVisible();
    expect(await page.evaluate(() => (window as unknown as { __sansRechargement?: number }).__sansRechargement)).toBe(1);

    // Flèche haut : retour à la pièce précédente.
    await page.keyboard.press('ArrowUp');
    await expect(page).toHaveURL(new RegExp(`doc=${deuxieme}$`));
  } finally {
    await fermer();
  }
});

test('le suivant est préchargé et l’aperçu s’affiche en moins de 400 ms', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    const premier = prep.ids[0];
    const suivant = prep.ids[1];
    await page.goto(`/a-traiter?doc=${premier}`);
    await expect(page.getByTestId('apercu').locator('canvas')).toBeVisible();
    await page.evaluate(() => { (window as unknown as { __sansRechargement: number }).__sansRechargement = 1; });

    // Préchargement : le fragment du voisin suivant a été demandé dès l'ouverture (le HTML du volet
    // est en cache client), donc la flèche n'attend pas un aller-retour serveur.
    await expect.poll(
      () => page.evaluate((id) => performance.getEntriesByType('resource').some((entree) =>
        entree.name.includes(`doc=${id}`) && entree.name.includes('volet=1')), String(suivant)),
      { message: 'le fragment du document suivant est préchargé', timeout: 5_000 },
    ).toBe(true);

    // Et le PDF du voisin est déjà lu par PDF.js (pas seulement téléchargé) au moment de la mesure.
    await expect.poll(
      () => page.evaluate(async () => {
        const api = (window as unknown as { gedListeApercu?: { apercuPret?: () => Promise<boolean> } }).gedListeApercu;
        return api?.apercuPret ? await api.apercuPret() : false;
      }),
      { message: 'le PDF du document suivant est préchargé', timeout: 5_000 },
    ).toBe(true);

    // Mesure DANS la page : départ à la frappe (capture keydown), arrivée quand le canevas du nouvel
    // aperçu est réellement peint. Date.now() autour des appels Playwright compterait les allers-retours
    // du protocole, pas le rendu.
    await page.evaluate((id) => {
      const w = window as unknown as { __debut?: number; __affiche?: number };
      w.__debut = 0;
      w.__affiche = 0;
      document.addEventListener('keydown', () => { w.__debut = performance.now(); }, { capture: true, once: true });
      const cible = document.querySelector('[data-liste-apercu]');
      if (!cible) return;
      const observateur = new MutationObserver(() => {
        // Le canevas doit appartenir au document SUIVANT : un ancien aperçu encore monté ne compte pas.
        const canevas = document.querySelector(`[data-testid="apercu"][data-src*="/documents/${id}/"] canvas`);
        if (canevas && canevas.getBoundingClientRect().width > 0 && !w.__affiche) {
          w.__affiche = performance.now();
          observateur.disconnect();
        }
      });
      observateur.observe(cible, { childList: true, subtree: true });
    }, String(suivant));
    await page.keyboard.press('ArrowDown');
    await page.waitForFunction(
      () => ((window as unknown as { __affiche?: number }).__affiche ?? 0) > 0,
      undefined,
      { timeout: 5_000 },
    );
    const mesure = await page.evaluate(() => {
      const w = window as unknown as { __debut?: number; __affiche?: number };
      return Math.round((w.__affiche ?? 0) - (w.__debut ?? 0));
    });

    await expect(page.getByTestId('champ-titre')).toHaveValue(/Facture oracle 2/);
    await expect(page.getByTestId('apercu')).toHaveAttribute('data-src', new RegExp(`/documents/${suivant}/apercu/fichier`));

    test.info().annotations.push({
      type: 'budget',
      description: `document suivant (fragment préchargé) : ${mesure} ms (< 400)`,
    });
    expect(mesure, 'le suivant s’affiche en moins de 400 ms').toBeLessThan(400);
    expect(await page.evaluate(() => (window as unknown as { __sansRechargement?: number }).__sansRechargement)).toBe(1);
  } finally {
    await fermer();
  }
});

test('valider trois pièces au clavier enseigne l’habitude à la quatrième', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    // Les trois pièces sont dans la file, du plus ancien au plus récent.
    for (const id of prep.ids) {
      await expect(page.getByTestId(`file-item-${id}`)).toBeVisible();
    }

    // Trois validations au clavier, sans souris : Entrée sur chacune, dans l'ordre de la file.
    for (const id of prep.ids) {
      await page.goto(`/a-traiter?doc=${id}`);
      await expect(page.getByTestId(`file-item-${id}`)).toHaveAttribute('aria-current', 'true');
      await page.keyboard.press('Enter');
      // La pièce validée quitte la file (POST suivi du rendu de la suivante).
      await expect(page.getByTestId(`file-item-${id}`)).toHaveCount(0);
    }
    await expect(page.getByTestId('file-a-traiter').locator('a')).toHaveCount(0);

    // La quatrième pièce du même émetteur est classée par l'habitude formée par les choix humains.
    const quatrieme = classerPiece4();
    expect(quatrieme.emetteur).toBe(prep.emetteur);
    expect(quatrieme.source).toBe('habitude');
    expect(quatrieme.type).toBe('Facture');
    expect(quatrieme.valide).toBe(true);
  } finally {
    await fermer();
  }
});

test('« Passer » (→) va au suivant sans rien écrire', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto(`/a-traiter?doc=${prep.ids[0]}`);
    await expect(page.getByTestId(`file-item-${prep.ids[0]}`)).toHaveAttribute('aria-current', 'true');

    await page.keyboard.press('ArrowRight');

    await expect(page).toHaveURL(new RegExp(`doc=${prep.ids[1]}$`));
    // Passer ne valide pas : la première pièce est toujours dans la file, le bilan inchangé.
    await expect(page.getByTestId(`file-item-${prep.ids[0]}`)).toBeVisible();
    await expect(page.getByTestId('bilan-a-controler').locator('.valeur')).toHaveText(String(prep.ids.length));
  } finally {
    await fermer();
  }
});
