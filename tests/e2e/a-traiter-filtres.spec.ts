import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';
import { connecter } from './connexion';

/**
 * Oracle des pastilles de filtre de « À traiter ».
 *
 * Le fonds synthétique est déposé par `tests/oracles/interface/preparer-filtres-a-traiter.php` dans
 * un dossier d'essai (`var/oracles/interface/atraiter-filtres/documents`), JAMAIS dans le corpus.
 * Chaque pastille annonce son nombre réel ; un clic filtre côté serveur (URL), met la pastille en
 * état actif, met à jour le compteur du titre et l'aperçu (première pièce filtrée) ; « Tous » rend
 * toute la file ; un filtre vide nomme son état.
 */

const RACINE = process.cwd();
const DOSSIER_ORACLE = path.join(RACINE, 'var', 'oracles', 'interface', 'atraiter-filtres');
const FONDS = path.join(DOSSIER_ORACLE, 'documents');
const CAPTURES = path.join(RACINE, 'var', 'captures');

type Preparation = {
  preparation: string;
  ids: {
    facture_haute: number;
    facture_basse: number;
    releve: number | null;
    courrier: number;
    scan: number;
  };
  index_divergent: string;
  sans_releve: boolean;
};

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
  throw new Error('le serveur de l’oracle des filtres « À traiter » n’a pas démarré');
}

function preparer(sansReleve = false): Preparation {
  const sortie = execFileSync('php', ['tests/oracles/interface/preparer-filtres-a-traiter.php'], {
    cwd: RACINE,
    env: {
      ...process.env,
      DB_NAME: 'gedv2_test',
      APP_ENV: 'test',
      STORAGE_ROOT: FONDS,
      ATRAITER_SANS_RELEVE: sansReleve ? '1' : '0',
    },
  }).toString();
  return JSON.parse(sortie) as Preparation;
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
  fs.mkdirSync(CAPTURES, { recursive: true });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS, EXIGER_VOLUME_SEPARE: '0' },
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

test('les pastilles portent leurs nombres, Factures filtre la liste, le compte et l’aperçu, Tous revient', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/a-traiter');
    await page.waitForLoadState('load');

    const pastille = (index: number) => page.getByTestId(`filtre-a-traiter-${index}`);
    const lignes = page.locator('[data-testid="file-a-traiter"] [data-testid^="file-item-"]');

    await expect(pastille(1)).toHaveText('Tous 5');
    await expect(pastille(2)).toHaveText('Factures 2');
    await expect(pastille(3)).toHaveText('Relevés 1');
    await expect(pastille(4)).toHaveText('Courriers 1');
    await expect(pastille(5)).toHaveText('Confiance faible 2');
    await expect(pastille(6)).toHaveText('Erreurs de lecture 1');
    await expect(pastille(1)).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByTestId('titre-a-traiter-compte')).toContainText('5 à contrôler');
    await expect(page.getByTestId('bilan-a-controler').locator('.valeur')).toHaveText('5');
    await expect(lignes).toHaveCount(5);

    await pastille(2).click();
    await expect(page).toHaveURL(/\/a-traiter\?filtre=Factures$/);
    await page.waitForLoadState('load');
    await expect(pastille(2)).toHaveAttribute('aria-pressed', 'true');
    await expect(pastille(1)).toHaveAttribute('aria-pressed', 'false');
    await expect(lignes).toHaveCount(2);

    // Seules des factures : le type classé (`.meta.json`) fait foi, même si l'index de la
    // première pièce retarde en « Courrier ».
    await expect(page.getByTestId(`file-item-${prep.ids.facture_haute}`)).toContainText('Facture oracle haute');
    await expect(page.getByTestId(`file-item-${prep.ids.facture_basse}`)).toContainText('Facture oracle basse');
    await expect(page.getByTestId('file-a-traiter')).not.toContainText('Relevé oracle');
    await expect(page.getByTestId('file-a-traiter')).not.toContainText('Courrier oracle');
    await expect(page.getByTestId('file-a-traiter')).not.toContainText('Scan oracle illisible');

    await expect(page.getByTestId('titre-a-traiter-compte')).toContainText('2 à contrôler');
    await expect(page.getByTestId('bilan-a-controler').locator('.valeur')).toHaveText('2');
    // Aperçu = premier élément de la liste filtrée.
    await expect(page.getByTestId(`file-item-${prep.ids.facture_haute}`)).toHaveAttribute('aria-current', 'true');
    await expect(page.getByTestId('champ-titre')).toHaveValue(/^Facture oracle haute/);
    await expect(page.getByTestId('apercu')).toHaveAttribute(
      'data-src',
      new RegExp(`/documents/${prep.ids.facture_haute}/apercu/fichier`),
    );
    await expect(page.locator('[data-testid="visionneuse-canvas-1"][data-rendu="1"]')).toBeVisible();
    await page.screenshot({ path: path.join(CAPTURES, 'atraiter-factures.png') });

    // L'URL suffit à revenir au même filtre après rechargement.
    await page.reload();
    await page.waitForLoadState('load');
    await expect(pastille(2)).toHaveAttribute('aria-pressed', 'true');
    await expect(lignes).toHaveCount(2);

    // « Tous » enlève le filtre et rend toute la file.
    await pastille(1).click();
    await expect(page).toHaveURL(/\/a-traiter$/);
    await page.waitForLoadState('load');
    await expect(pastille(1)).toHaveAttribute('aria-pressed', 'true');
    await expect(pastille(2)).toHaveAttribute('aria-pressed', 'false');
    await expect(lignes).toHaveCount(5);
    await expect(page.getByTestId('titre-a-traiter-compte')).toContainText('5 à contrôler');
    await expect(page.getByTestId('bilan-a-controler').locator('.valeur')).toHaveText('5');
    await expect(page.locator('[data-testid="visionneuse-canvas-1"][data-rendu="1"]')).toBeVisible();
    await page.screenshot({ path: path.join(CAPTURES, 'atraiter-tous.png') });
  } finally {
    await fermer();
  }
});

test('chaque pastille ouvre exactement les pièces de son compte', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/a-traiter');
    await page.waitForLoadState('load');
    const pastille = (index: number) => page.getByTestId(`filtre-a-traiter-${index}`);
    const lignes = page.locator('[data-testid="file-a-traiter"] [data-testid^="file-item-"]');

    await pastille(3).click();
    await expect.poll(() => new URL(page.url()).searchParams.get('filtre')).toBe('Relevés');
    await page.waitForLoadState('load');
    await expect(lignes).toHaveCount(1);
    await expect(page.getByTestId('file-a-traiter')).toContainText('Relevé oracle');
    await expect(page.getByTestId('champ-titre')).toHaveValue(/^Relevé oracle/);
    await expect(page.getByTestId('bilan-a-controler').locator('.valeur')).toHaveText('1');
    await expect(pastille(3)).toHaveAttribute('aria-pressed', 'true');

    await pastille(4).click();
    await expect.poll(() => new URL(page.url()).searchParams.get('filtre')).toBe('Courriers');
    await page.waitForLoadState('load');
    await expect(lignes).toHaveCount(1);
    await expect(page.getByTestId('file-a-traiter')).toContainText('Courrier oracle');
    await expect(pastille(4)).toHaveAttribute('aria-pressed', 'true');

    await pastille(5).click();
    await expect.poll(() => new URL(page.url()).searchParams.get('filtre')).toBe('Confiance faible');
    await page.waitForLoadState('load');
    await expect(lignes).toHaveCount(2);
    await expect(page.getByTestId(`file-item-${prep.ids.facture_basse}`)).toBeVisible();
    await expect(page.getByTestId(`file-item-${prep.ids.courrier}`)).toBeVisible();
    await expect(page.getByTestId(`file-item-${prep.ids.facture_haute}`)).toHaveCount(0);
    await expect(page.getByTestId('bilan-a-controler').locator('.valeur')).toHaveText('2');

    await pastille(6).click();
    await expect.poll(() => new URL(page.url()).searchParams.get('filtre')).toBe('Erreurs de lecture');
    await page.waitForLoadState('load');
    await expect(lignes).toHaveCount(1);
    await expect(page.getByTestId(`file-item-${prep.ids.scan}`)).toContainText('Scan oracle illisible');
    await expect(page.getByTestId('bilan-a-controler').locator('.valeur')).toHaveText('1');
    await expect(pastille(6)).toHaveAttribute('aria-pressed', 'true');
  } finally {
    await fermer();
  }
});

test('un filtre sans pièce affiche un message nommé et garde son URL', async ({ browser }) => {
  prep = preparer(true);
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/a-traiter?filtre=Relev%C3%A9s');
    await page.waitForLoadState('load');
    const pastille = (index: number) => page.getByTestId(`filtre-a-traiter-${index}`);
    const lignes = page.locator('[data-testid="file-a-traiter"] [data-testid^="file-item-"]');

    await expect(pastille(3)).toHaveText('Relevés 0');
    await expect(pastille(3)).toHaveAttribute('aria-pressed', 'true');
    await expect(lignes).toHaveCount(0);
    await expect(page.getByTestId('file-vide')).toBeVisible();
    await expect(page.getByTestId('file-vide')).toContainText('Aucun document ne correspond au filtre « Relevés »');
    await expect(page.getByTestId('bilan-a-controler').locator('.valeur')).toHaveText('0');
    await expect(page.getByTestId('apercu-vide')).toContainText('Relevés');
    await page.screenshot({ path: path.join(CAPTURES, 'atraiter-vide.png') });

    // « Tous » reste à un clic et rend le fonds réel (4 pièces, sans le relevé omis).
    await pastille(1).click();
    await expect(page).toHaveURL(/\/a-traiter$/);
    await page.waitForLoadState('load');
    await expect(lignes).toHaveCount(4);
    await expect(pastille(1)).toHaveText('Tous 4');
  } finally {
    await fermer();
  }
});
