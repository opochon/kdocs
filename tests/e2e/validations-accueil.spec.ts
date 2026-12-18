import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Accueil à 1366×768 avec 60 validations : « Mes validations » défile dans sa carte (l'accueil ne s'allonge
 * pas), Valider et Refuser (motif obligatoire) marchent depuis la ligne ; « À traiter » porte l'icône de type
 * et un compte égal à celui de /a-traiter. Serveur PHP propre, base gedv2_test, fonds d'essai hors tests/corpus.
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

async function ouvrir(browser: Browser): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1366, height: 768 }, locale: 'fr-CH' });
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

test('60 validations : la liste défile dans la carte, l’accueil ne s’allonge pas', async ({ browser }) => {
  const { page, fermer } = await ouvrir(browser);
  try {
    const carte = page.getByTestId('accueil-validations');
    const liste = page.getByTestId('accueil-validations-liste');
    await expect(page.getByTestId('accueil-validations-compte')).toHaveText(String(prep.validations));
    await expect(liste.locator('.kg-validation')).toHaveCount(prep.validations);
    await expect(page.getByTestId('accueil-validations-aide')).toBeVisible();
    const mesure = await liste.evaluate((el) => ({ h: el.clientHeight, total: el.scrollHeight }));
    expect(mesure.h).toBeLessThanOrEqual(300);
    expect(mesure.total).toBeGreaterThan(mesure.h * 3);
    const boite = await carte.boundingBox();
    expect((boite?.y ?? 0) + (boite?.height ?? 0), 'la carte tient dans l’écran 1366×768').toBeLessThanOrEqual(768);
    // La page n'est pas plus haute que la carte bornée ne le permet : 60 lignes n'ajoutent pas 60 × 70 px.
    const pageH = await page.evaluate(() => document.documentElement.scrollHeight);
    expect(pageH).toBeLessThan(768 + 600);
    await liste.evaluate((el) => { el.scrollTop = el.scrollHeight; });
    expect(await liste.evaluate((el) => el.scrollTop)).toBeGreaterThan(0);
    await liste.evaluate((el) => { el.scrollTop = 0; });
    // Une ligne complète : icône de type, titre, étape et demandeur, boutons.
    const ligne = liste.locator('.kg-validation').first();
    await expect(ligne.locator('svg.kg-ico-type')).toBeVisible();
    await expect(ligne).toContainText('En validation');
    await expect(ligne).toContainText('demandé par');
    await expect(ligne.getByRole('button', { name: 'Valider' })).toBeVisible();
    await expect(ligne.getByRole('button', { name: 'Refuser' })).toBeVisible();
    await page.screenshot({ path: path.join(CAPTURES, 'accueil-60-validations-1366x768.png') });
  } finally { await fermer(); }
});

test('Valider et Refuser depuis la ligne changent l’étape ; le refus exige un motif', async ({ browser }) => {
  const { page, fermer } = await ouvrir(browser);
  try {
    const liste = page.getByTestId('accueil-validations-liste');
    const lignes = liste.locator('.kg-validation');
    const premiere = await lignes.nth(0).getAttribute('data-document');
    const seconde = await lignes.nth(1).getAttribute('data-document');

    await page.getByTestId(`workflow-approuver-${premiere}`).click();
    await expect(page.getByTestId('accueil-validations-compte')).toHaveText(String(prep.validations - 1));
    await expect(page.getByTestId(`widget-workflow-${premiere}`)).toHaveCount(0);

    await page.getByTestId(`workflow-refuser-${seconde}`).click();
    await expect(page.getByTestId(`workflow-refus-form-${seconde}`)).toBeVisible();
    await page.getByTestId(`workflow-refus-confirmer-${seconde}`).click(); // motif vide : refusé côté navigateur
    await expect(page.getByTestId(`widget-workflow-${seconde}`)).toHaveCount(1);
    await page.getByTestId(`workflow-refus-motif-${seconde}`).fill('Montant incohérent');
    await page.screenshot({ path: path.join(CAPTURES, 'refus-motif.png') });
    await page.getByTestId(`workflow-refus-confirmer-${seconde}`).click();
    await expect(page.getByTestId('accueil-validations-compte')).toHaveText(String(prep.validations - 2));
    await expect(page.getByTestId(`widget-workflow-${seconde}`)).toHaveCount(0);

    // Clic sur la ligne : la pièce s'ouvre avec son aperçu.
    const suivante = await lignes.nth(0).getAttribute('data-document');
    await lignes.nth(0).locator('a.kg-validation-corps').click();
    await expect(page).toHaveURL(new RegExp(`/documents/${suivante}`));
  } finally { await fermer(); }
});

test('À traiter : icônes de type, compte annoncé = lignes, pièce en double montrée une fois', async ({ browser }) => {
  const { page, fermer } = await ouvrir(browser);
  try {
    const bloc = page.getByTestId('accueil-a-traiter');
    const portion = (await page.getByTestId('accueil-a-traiter-portion').innerText()).trim();
    const nombre = Number((await bloc.locator('span').first().innerText()).trim());
    expect(portion).toMatch(new RegExp(`^5 sur ${nombre} · dont 1 dans Mes validations$`));
    await expect(bloc.locator('[data-testid^="accueil-document-"]')).toHaveCount(5);
    await expect(bloc.locator('[data-testid^="accueil-document-"] svg.kg-ico-type')).toHaveCount(5);
    await expect(bloc.getByTestId(`accueil-document-${prep.doublon}`)).toHaveCount(0);
    await expect(page.getByTestId(`widget-workflow-${prep.doublon}`)).toHaveCount(1);
    await expect(page.getByTestId(`validation-statut-${prep.doublon}`)).toBeVisible();
    await page.screenshot({ path: path.join(CAPTURES, 'accueil-a-traiter-compte.png') });

    await page.goto('/a-traiter');
    const items = page.locator('[data-testid^="file-item-"]');
    await expect(items).toHaveCount(nombre);
    await expect(page.getByTestId('bilan-a-controler').locator('.valeur')).toHaveText(String(nombre));
    await expect(page.locator('[data-testid^="file-ligne-"] svg.kg-ico-type')).toHaveCount(nombre);
    const genres = await page.locator('[data-testid^="file-ligne-"] svg.kg-ico-type').evaluateAll((l) => [...new Set(l.map((s) => s.getAttribute('data-genre')))].sort());
    expect(genres).toEqual(expect.arrayContaining(['autre', 'excel', 'image', 'pdf', 'word']));
    await page.screenshot({ path: path.join(CAPTURES, 'a-traiter-icones.png') });
  } finally { await fermer(); }
});
