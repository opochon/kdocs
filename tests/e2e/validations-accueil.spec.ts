import { test, expect, devices, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';

/**
 * LISTE UNIQUE « À traiter » à l'accueil (1366×768 et Pixel 7) : UN seul bloc, en haut, qui réunit les pièces
 * à classer ET les étapes à approuver (une ligne par pièce, jamais deux). Compteur = nombre de lignes, filtres
 * en puces exacts, défilement interne (la page ne s'allonge pas), Approuver montre montant + émetteur + raison,
 * Refuser exige un motif. Serveur PHP propre, base gedv2_test, fonds d'essai hors tests/corpus.
 */
const RACINE = process.cwd();
const FONDS = path.join(RACINE, 'var', 'oracles', 'validations-accueil', 'documents');
const CAPTURES = path.join(RACINE, 'var', 'captures-validations');
type Prep = { compte: string; mot_de_passe: string; validations: number; doublon: number; a_traiter_extra: number };

let serveur: ChildProcess | undefined;
let base = '';
let prep: Prep;

async function portLibre(): Promise<number> {
  return new Promise((resolve, reject) => {
    const sonde = createServer();
    sonde.once('error', reject);
    sonde.listen(0, '127.0.0.1', () => {
      const a = sonde.address();
      const port = typeof a === 'object' && a !== null ? a.port : 0;
      sonde.close(() => resolve(port));
    });
  });
}

async function attendreSante(url: string): Promise<void> {
  for (let i = 0; i < 100; i++) {
    try { if ((await fetch(`${url}/sante`)).ok) return; } catch { /* amorçage */ }
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error('serveur de l’oracle indisponible');
}

const env = () => ({ ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS });

function preparer(): Prep {
  fs.mkdirSync(FONDS, { recursive: true });
  execFileSync('php', ['tests/oracles/interface/preparer-a-traiter.php'], { cwd: RACINE, env: env() });
  const sortie = execFileSync('php', ['tests/e2e/preparer-validations-accueil.php'], { cwd: RACINE, env: env(), encoding: 'utf8' });
  return JSON.parse(sortie.trim().split('\n').pop() as string) as Prep;
}

type Profil = { nom: string; options: Record<string, unknown> };
const PROFILS: Profil[] = [
  { nom: '1366x768', options: { viewport: { width: 1366, height: 768 } } },
  { nom: 'pixel7', options: { ...devices['Pixel 7'] } },
];

async function ouvrir(browser: Browser, profil: Profil): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, locale: 'fr-CH', ...profil.options });
  const page = await contexte.newPage();
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(prep.compte);
  await page.getByTestId('mot-de-passe-connexion').fill(prep.mot_de_passe);
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).not.toHaveURL(/\/connexion/, { timeout: 15_000 });
  await page.goto('/tableau-de-bord');
  await page.waitForLoadState('load');
  return { page, fermer: () => contexte.close() };
}

const nombreDe = async (page: Page, testid: string): Promise<number> => Number((await page.getByTestId(testid).innerText()).replace(/\D+/g, ''));

test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  fs.mkdirSync(CAPTURES, { recursive: true });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  prep = preparer();
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], { cwd: RACINE, env: env(), stdio: 'ignore' });
  await attendreSante(base);
});

test.afterAll(() => { serveur?.kill(); });

for (const profil of PROFILS) {
  test(`${profil.nom} : un seul bloc À traiter, compteur = lignes, filtres exacts, défilement interne`, async ({ browser }) => {
    const { page, fermer } = await ouvrir(browser, profil);
    try {
      await expect(page.getByTestId('accueil-a-traiter')).toHaveCount(1);
      await expect(page.getByTestId('accueil-validations')).toHaveCount(0);
      await expect(page.getByRole('heading', { name: 'Mes validations' })).toHaveCount(0);
      const lignes = page.locator('[data-testid="accueil-travail-liste"] .kg-travail-ligne');
      const total = await lignes.count();
      // 60 étapes ouvertes (dont une sur une pièce aussi à classer) + les pièces à classer : une ligne par pièce.
      expect(total).toBeGreaterThanOrEqual(prep.validations + prep.a_traiter_extra - 1);
      expect(await nombreDe(page, 'accueil-a-traiter-compte')).toBe(total);
      await expect(page.getByTestId('accueil-travail-titre')).toHaveText(`${total} documents à traiter`);
      await expect(page.locator(`[data-testid="accueil-document-${prep.doublon}"]`)).toHaveCount(1);

      const aClasser = await lignes.evaluateAll((l) => l.filter((e) => e.getAttribute('data-famille') === 'classer').length);
      const aApprouver = total - aClasser;
      await expect(page.getByTestId('filtre-travail-tout')).toContainText(`Tout ${total}`);
      await expect(page.getByTestId('filtre-travail-a-classer')).toContainText(`À classer ${aClasser}`);
      await expect(page.getByTestId('filtre-travail-a-approuver')).toContainText(`À approuver ${aApprouver}`);
      await page.getByTestId('filtre-travail-a-approuver').click();
      expect(await lignes.evaluateAll((l) => l.filter((e) => !(e as HTMLElement).hidden && getComputedStyle(e).display !== 'none').length)).toBe(aApprouver);
      await page.getByTestId('filtre-travail-a-classer').click();
      expect(await lignes.evaluateAll((l) => l.filter((e) => !(e as HTMLElement).hidden && getComputedStyle(e).display !== 'none').length)).toBe(aClasser);
      await page.getByTestId('filtre-travail-tout').click();

      // Défilement interne : liste bornée, la page ne s'allonge pas avec les lignes.
      const liste = page.getByTestId('accueil-travail-liste');
      const mesure = await liste.evaluate((el) => ({ h: el.clientHeight, total: el.scrollHeight }));
      expect(mesure.total).toBeGreaterThan(mesure.h * 3);
      const pageH = await page.evaluate(() => document.documentElement.scrollHeight);
      expect(pageH, 'la page ne grandit pas avec la liste').toBeLessThan(mesure.h + 1600);
      await liste.evaluate((el) => { el.scrollTop = el.scrollHeight; });
      expect(await liste.evaluate((el) => el.scrollTop)).toBeGreaterThan(0);
      await liste.evaluate((el) => { el.scrollTop = 0; });
      // Le bloc est EN HAUT : il commence dans le premier écran.
      const haut = (await page.getByTestId('accueil-a-traiter').boundingBox())?.y ?? 9999;
      expect(haut).toBeLessThan(400);
      await page.screenshot({ path: path.join(CAPTURES, `accueil-a-traiter-${profil.nom}.png`) });
    } finally { await fermer(); }
  });

  test(`${profil.nom} : Approuver montre montant, émetteur, raison ; Refuser sans motif est refusé`, async ({ browser }) => {
    const { page, fermer } = await ouvrir(browser, profil);
    try {
      await page.getByTestId('filtre-travail-a-approuver').click();
      const ligne = page.locator('[data-testid="accueil-travail-liste"] .kg-travail-ligne[data-famille="approuver"]:visible').first();
      const id = await ligne.getAttribute('data-document');
      await expect(ligne.locator('svg.kg-ico-type')).toBeVisible();
      await expect(ligne.getByTestId(`travail-attente-${id}`)).toContainText('À approuver');
      await expect(ligne.getByTestId(`travail-approuver-montant-${id}`)).toContainText('1');
      await expect(ligne.getByTestId(`travail-emetteur-${id}`)).toContainText('Émetteur Fictif SA');
      await expect(ligne.getByTestId(`travail-raison-${id}`)).not.toBeEmpty();
      await expect(ligne.getByTestId(`travail-etape-${id}`)).not.toBeEmpty();

      // Refuser sans motif : refus nommé, la ligne reste.
      await ligne.getByTestId(`travail-refuser-${id}`).click();
      await expect(page.getByTestId(`travail-refus-form-${id}`)).toBeVisible();
      await page.getByTestId(`travail-refus-confirmer-${id}`).click();
      await expect(page.getByTestId(`travail-erreur-${id}`)).toBeVisible();
      await expect(page.getByTestId(`travail-erreur-${id}`)).toContainText(/motif/i);
      await expect(page.locator(`[data-testid="accueil-document-${id}"]`)).toHaveCount(1);
      await page.screenshot({ path: path.join(CAPTURES, `refus-sans-motif-${profil.nom}.png`) });
    } finally { await fermer(); }
  });
}

test('1366×768 : Approuver puis Refuser (avec motif) retirent la ligne et le compteur suit', async ({ browser }) => {
  const { page, fermer } = await ouvrir(browser, PROFILS[0]);
  try {
    await page.getByTestId('filtre-travail-a-approuver').click();
    const lignes = page.locator('[data-testid="accueil-travail-liste"] .kg-travail-ligne[data-famille="approuver"]:visible');
    const avant = await nombreDe(page, 'accueil-a-traiter-compte');
    const premiere = await lignes.nth(0).getAttribute('data-document');
    const seconde = await lignes.nth(1).getAttribute('data-document');

    await page.getByTestId(`travail-approuver-${premiere}`).click();
    await expect(page.getByTestId('accueil-a-traiter-compte')).toHaveText(String(avant - 1));
    await expect(page.locator(`[data-testid="accueil-document-${premiere}"]`)).toHaveCount(0);

    await page.getByTestId(`travail-refuser-${seconde}`).click();
    await page.getByTestId(`travail-refus-motif-${seconde}`).fill('Montant incohérent');
    await page.getByTestId(`travail-refus-confirmer-${seconde}`).click();
    await expect(page.getByTestId('accueil-a-traiter-compte')).toHaveText(String(avant - 2));
    await expect(page.locator(`[data-testid="accueil-document-${seconde}"]`)).toHaveCount(0);
    await expect(page.getByTestId('accueil-travail-titre')).toHaveText(`${avant - 2} documents à traiter`);
  } finally { await fermer(); }
});

test('1366×768 : clic sur une ligne = aperçu dans le panneau, sans changer de page', async ({ browser }) => {
  const { page, fermer } = await ouvrir(browser, PROFILS[0]);
  try {
    const url = page.url();
    const corps = page.locator('[data-testid^="accueil-document-"]').first();
    const id = (await corps.getAttribute('data-testid'))!.replace('accueil-document-', '');
    await corps.click();
    await expect(page.getByTestId('accueil-apercu-panel')).toBeVisible();
    await expect(page.getByTestId('accueil-apercu-titre')).not.toBeEmpty();
    expect(page.url()).toBe(url);
    await page.screenshot({ path: path.join(CAPTURES, `accueil-apercu-1366x768-${id}.png`) });
  } finally { await fermer(); }
});

test('1366×768 : la page À traiter garde ses icônes de type, et son badge de menu = le titre de l’accueil', async ({ browser }) => {
  const { page, fermer } = await ouvrir(browser, PROFILS[0]);
  try {
    const total = await nombreDe(page, 'accueil-a-traiter-compte');
    const aClasser = Number((await page.getByTestId('filtre-travail-a-classer').innerText()).replace(/\D+/g, ''));
    // Le badge du menu « À traiter » donne le même nombre que le titre de la liste unique.
    await expect(page.locator('a[href="/a-traiter"] .kg-badge, a[href="/a-traiter"] [class*="badge"]').first()).toHaveText(String(total));

    await page.goto('/a-traiter');
    const items = page.locator('[data-testid^="file-item-"]');
    await expect(items).toHaveCount(aClasser);
    await expect(page.getByTestId('bilan-a-controler').locator('.valeur')).toHaveText(String(aClasser));
    await expect(page.locator('[data-testid^="file-ligne-"] svg.kg-ico-type')).toHaveCount(aClasser);
    const genres = await page.locator('[data-testid^="file-ligne-"] svg.kg-ico-type').evaluateAll((l) => [...new Set(l.map((s) => s.getAttribute('data-genre')))].sort());
    expect(genres).toEqual(expect.arrayContaining(['autre', 'excel', 'image', 'pdf', 'word']));
    await page.screenshot({ path: path.join(CAPTURES, 'a-traiter-icones.png') });
  } finally { await fermer(); }
});
