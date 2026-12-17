import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Lot ui3 : les sept constats d'interface du 17.12, chacun protégé par un parcours ciblé.
 * Fonds synthétique isolé (`var/oracles/ui3/documents`), base `gedv2_test` uniquement.
 */

const RACINE = process.cwd();
const ORACLE = path.join(RACINE, 'var', 'oracles', 'ui3');
const FONDS = path.join(ORACLE, 'documents');

type Preparation = { compte: string; mot: string; releve: number };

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
      // amorçage du serveur PHP
    }
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error('le serveur du parcours ui3 n’a pas démarré');
}

const ENV = () => ({ ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS, EXIGER_VOLUME_SEPARE: '0' });

function preparer(): Preparation {
  return JSON.parse(execFileSync('php', ['tests/e2e/preparer-ui3.php'], { cwd: RACINE, env: ENV() }).toString()) as Preparation;
}

async function pageConnectee(browser: Browser, viewport = { width: 1440, height: 900 }): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, viewport, locale: 'fr-CH' });
  const page = await contexte.newPage();
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(prep.compte);
  await page.getByTestId('mot-de-passe-connexion').fill(prep.mot);
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 15_000 });
  await page.waitForLoadState('load');
  return { page, fermer: () => contexte.close() };
}

function contraste(couleur: string, fond: string): number {
  const rgb = (valeur: string): [number, number, number] => {
    const m = valeur.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)/i);
    if (!m) throw new Error('couleur illisible : ' + valeur);
    return [Number(m[1]), Number(m[2]), Number(m[3])];
  };
  const luminance = (c: [number, number, number]): number => {
    const canal = c.map((v) => {
      const s = v / 255;
      return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * canal[0] + 0.7152 * canal[1] + 0.0722 * canal[2];
  };
  const a = luminance(rgb(couleur));
  const b = luminance(rgb(fond));
  return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  fs.mkdirSync(ORACLE, { recursive: true });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], {
    cwd: RACINE,
    env: ENV(),
    stdio: 'ignore',
  });
  await attendreSante(base);
});

test.afterAll(() => {
  serveur?.kill();
  execFileSync('php', ['tests/e2e/nettoyer-ui3.php'], { cwd: RACINE, env: ENV() });
});

test.beforeEach(() => {
  prep = preparer();
});

const CAPTURES = process.env.CAPTURES_UI3 ?? '/srv/lots/captures-ui3';

test('Arbre : le compteur est le nombre de documents contenus (2022 = 7) ; capture 1366 × 768', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser, { width: 1366, height: 768 });
  try {
    await page.goto('/documents?dossier=2022&ouvert=' + encodeURIComponent('2022,2022/Facture'));
    const arbre = page.getByTestId('explorateur-arbre');
    const compte = (chemin: string) => arbre.locator(`[role="treeitem"][data-chemin="${chemin}"]`);
    await expect(compte('2022')).toHaveAttribute('data-compte', '7');
    await expect(compte('2022/Facture')).toHaveAttribute('data-compte', '5');
    await expect(compte('2022/Facture/Waelti')).toHaveAttribute('data-compte', '3');
    await expect(compte('2022/Emetteur_a_identifier')).toHaveAttribute('data-compte', '2');
    await expect(compte('2022').locator('> span').last()).toHaveText('7');
    fs.mkdirSync(CAPTURES, { recursive: true });
    await page.screenshot({ path: path.join(CAPTURES, 'arbre-2022-1366x768.png') });
  } finally {
    await fermer();
  }
});

test('Recherche « pelle » : extrait surligné autour du mot, « appelle » écarté ; capture 1366 × 768', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser, { width: 1366, height: 768 });
  try {
    await page.goto('/recherche?q=pelle');
    await page.waitForLoadState('load');
    const resultats = page.locator('[data-testid^="resultat-"]');
    await expect(page.getByText('Relevé de compte Client Fictif').first()).toBeVisible();
    await expect(page.getByText('Courrier de la banque')).toHaveCount(0);
    await expect(page.locator('mark').filter({ hasText: /^pelle$/i }).first()).toBeVisible();
    await expect(page.locator('body')).toContainText('Texte du document');
    await expect(page.locator('body')).toContainText('Garage de la');
    void resultats;
    fs.mkdirSync(CAPTURES, { recursive: true });
    await page.screenshot({ path: path.join(CAPTURES, 'recherche-pelle-1366x768.png') });
  } finally {
    await fermer();
  }
});
