import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';
import { connecter } from './connexion';

const RACINE = process.cwd();
const FONDS = path.join(RACINE, 'var', 'oracles', 'edition-pages', 'documents');
let serveur: ChildProcess | undefined;
let base = '';
let preparation: { id: number; lot: number; original: string };

async function portLibre(): Promise<number> {
  return new Promise((resolve, reject) => {
    const socket = createServer(); socket.once('error', reject);
    socket.listen(0, '127.0.0.1', () => { const a = socket.address(); socket.close(() => resolve(typeof a === 'object' && a ? a.port : 0)); });
  });
}
async function attendre(url: string): Promise<void> {
  for (let essai = 0; essai < 100; essai++) { try { if ((await fetch(`${url}/sante`)).ok) return; } catch {} await new Promise(r => setTimeout(r, 100)); }
  throw new Error('serveur V2-12a indisponible');
}
function preparer() {
  return JSON.parse(execFileSync('php', ['tests/e2e/preparer-edition-pages.php'], { cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS }, timeout: 70_000, killSignal: 'SIGKILL' }).toString()) as typeof preparation;
}
async function connecterPage(browser: Browser, mobile = false): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage(); page.setDefaultTimeout(90_000); page.setDefaultNavigationTimeout(90_000); await connecter(page); return { page, fermer: () => contexte.close() };
}
async function reglerPageForm(page: Page, testidBouton: string, valeur: number): Promise<void> {
  const formulaire = page.getByTestId(testidBouton).locator('xpath=ancestor::form');
  await formulaire.locator('input[name="page"]').fill(String(valeur));
}
/** Le panneau d'édition du cadre unique est révélé par le script quand l'URL porte `edition=1`. */
async function ouvrirEdition(page: Page): Promise<void> {
  await expect(page.getByTestId('edition-pages')).toBeVisible();
}
/** Un geste d'édition = POST CSRF + redirection PRG ; on attend le retour avant la suite. */
async function geste(page: Page, testidBouton: string, succes: string): Promise<void> {
  const [reponse] = await Promise.all([
    page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/pages/'), { timeout: 30_000 }),
    page.getByTestId(testidBouton).click(),
  ]);
  expect(reponse.status(), `POST ${succes} accepté`).toBe(303);
  await page.waitForLoadState('load');
  await expect(page).toHaveURL(new RegExp(`edition_succes=${succes}`), { timeout: 30_000 });
  await ouvrirEdition(page);
}

// La préparation attend le verrou gedv2_test : le budget couvre ce protocole d'isolement, pas les assertions.
test.describe.configure({ mode: 'serial', timeout: 90_000 });
test.beforeAll(async () => { fs.mkdirSync(path.dirname(FONDS), { recursive: true }); const port = await portLibre(); base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], { cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS }, stdio: 'ignore' }); await attendre(base); });
test.afterAll(() => serveur?.kill());
test.beforeEach(() => { preparation = preparer(); });

test('le vrai compte retouche puis valide six pages sans perte ni doublon', async ({ browser }) => {
  const { page, fermer } = await connecterPage(browser);
  try {
    await page.goto(`/a-traiter?doc=${preparation.id}&edition=1`);
    await ouvrirEdition(page);
    // Rotation de la page 1 : le cadre expose un sélecteur de degrés (pas un bouton par angle).
    await page.getByTestId('edition-tourner').locator('xpath=ancestor::form')
      .locator('select[name="degres"]').selectOption('90');
    await geste(page, 'edition-tourner', 'tourner');
    // Scission après la page 3 : le cadre laisse alors choisir la pièce du MÊME LOT (select),
    // sans faire deviner un identifiant que l'utilisateur ne voit nulle part.
    await reglerPageForm(page, 'edition-scinder', 3);
    await geste(page, 'edition-scinder', 'scinder');
    await expect(page.getByTestId('edition-fusion-choix')).toBeVisible();
    await page.getByTestId('edition-fusion-choix').selectOption({ index: 0 });
    await geste(page, 'edition-fusionner', 'fusionner');
    await reglerPageForm(page, 'edition-retirer', 6);
    await geste(page, 'edition-retirer', 'retirer');
    // « Annuler » revient sur le dernier geste : la pièce retrouve ses 6 pages avant validation.
    await geste(page, 'edition-annuler', 'annuler');
    // La page de retour doit toujours porter LA pièce préparée, pas le repli de la file.
    await expect(page.locator('[data-testid=formulaire-validation]')).toHaveAttribute('data-doc', String(preparation.id));
    // Le document synthétique n'a ni émetteur ni date : la validation les exige (refus nommé).
    // Le parcours pose donc les deux valeurs, comme le ferait la personne qui contrôle la pièce.
    await page.getByTestId('champ-emetteur').fill('Émetteur synthétique');
    await page.getByTestId('champ-date').fill('2026-09-01');
    await expect(page.getByTestId('champ-emetteur')).toHaveValue('Émetteur synthétique');
    await expect(page.getByTestId('champ-date')).toHaveValue('2026-09-01');
    // La validation est un POST suivi d'une redirection PRG qui referme la visionneuse d'édition :
    // attendre la réponse garantit que l'écriture est visible avant la vérification.
    const [reponseValidation] = await Promise.all([
      page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/valider'), { timeout: 30_000 }),
      page.getByTestId('action-valider').click(),
    ]);
    expect(reponseValidation.status()).toBe(303);
    await page.waitForLoadState('load');
    const fin = JSON.parse(execFileSync('php', ['tests/e2e/verifier-edition-pages.php', String(preparation.lot)], { cwd: RACINE,
      env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS }, timeout: 70_000, killSignal: 'SIGKILL' }).toString());
    expect(fin.pages).toEqual([1, 2, 3, 4, 5, 6]); expect(fin.statuts).toEqual(['valide']);
  } finally { await fermer(); }
});

test('téléphone : pivoter et scinder restent des cibles tactiles', async ({ browser }) => {
  const { page, fermer } = await connecterPage(browser, true);
  try { await page.goto(`/a-traiter?doc=${preparation.id}&edition=1`); await ouvrirEdition(page);
    for (const id of ['edition-tourner', 'edition-scinder']) { const boite = await page.getByTestId(id).boundingBox(); expect(boite?.height).toBeGreaterThanOrEqual(44); }
  } finally { await fermer(); }
});
