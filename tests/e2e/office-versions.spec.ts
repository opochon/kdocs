import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import { createHash } from 'node:crypto';
import path from 'node:path';

const RACINE = process.cwd();
const FONDS = path.join(RACINE, 'var', 'oracles', 'office-versions', 'documents');
const SECOURS = path.join(RACINE, 'var', 'oracles', 'office-versions', 'secours');
const DOSSIER = 'office-versions/Documents';

type Preparation = {
  manager: string;
  mot_de_passe_manager: string;
  lecteur: string;
  mot_de_passe_lecteur: string;
  chef: string;
  mot_de_passe_chef: string;
  docx: number;
  xlsx: number;
  jeton: string;
  poste: string;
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
  throw new Error('le serveur de l’oracle « édition depuis le poste » n’a pas démarré');
}

function preparer(): Preparation {
  const sortie = execFileSync('php', ['tests/e2e/preparer-office-versions.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS, SECOURS_ROOT: SECOURS },
  }).toString();

  return JSON.parse(sortie) as Preparation;
}

async function pageConnectee(browser: Browser, identifiant: string, motDePasse: string): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  await page.goto('/connexion', { timeout: 15_000 });
  await page.getByTestId('identifiant-connexion').fill(identifiant, { timeout: 15_000 });
  await page.getByTestId('mot-de-passe-connexion').fill(motDePasse, { timeout: 15_000 });
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 15_000 });

  return { page, fermer: () => contexte.close() };
}

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}


const CAPTURES = path.join(RACINE, 'recette', 'preuves', 'office-versions');
const AUTH = () => ({ Authorization: `Bearer ${prep.jeton}` });
const sha = (b: Buffer | string) => createHash('sha256').update(b).digest('hex');

test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  fs.mkdirSync(path.dirname(FONDS), { recursive: true });
  fs.mkdirSync(CAPTURES, { recursive: true });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS, SECOURS_ROOT: SECOURS },
    stdio: 'ignore',
  });
  await attendreSante(base);
  prep = preparer();
});

test.afterAll(() => { serveur?.kill(); });

async function versionCourante(page: Page, id: number): Promise<{ version: number; empreinte: string }> {
  const r = await page.request.get(`/api/v1/edition/documents/${id}`, { headers: AUTH() });
  return await r.json() as { version: number; empreinte: string };
}

for (const cas of [
  { type: 'docx', cle: 'docx' as const, mime: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', nom: 'contrat.docx', libelle: 'Word' },
  { type: 'xlsx', cle: 'xlsx' as const, mime: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', nom: 'budget.xlsx', libelle: 'Excel' },
]) {
  test(`critères 5 et 6 en ${cas.type} : modifier dans ${cas.libelle} en ≤ 2 actions, restaurer v1 en ≤ 2 clics`, async ({ browser }) => {
    test.setTimeout(120_000);
    const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1366, height: 768 }, locale: 'fr-CH' });
    const page = await contexte.newPage();
    const erreurs = surveillerConsole(page);
    // Seul 501 admis : l'aperçu d'un .docx synthétique non convertible (cause nommée à l'écran).
    let apercu501 = 0;
    page.on('response', (r) => { if (r.status() === 501 && /\/apercu\/fichier$/.test(r.url())) apercu501++; });
    const id = prep[cas.cle];
    try {
      await page.goto('/connexion');
      await page.getByTestId('identifiant-connexion').fill(prep.manager);
      await page.getByTestId('mot-de-passe-connexion').fill(prep.mot_de_passe_manager);
      await page.getByTestId('action-connexion').click();
      await expect(page).toHaveURL(/\/a-traiter$/);

      // Critère 5 : « Modifier dans Word » depuis Documents, 2 actions au plus (menu de ligne, puis le geste).
      await page.goto('/documents?dossier=' + encodeURIComponent(DOSSIER));
      await expect(page.getByTestId(`ligne-${id}`)).toBeVisible();
      let actions = 0;
      const appel = page.waitForEvent('requestfailed', { predicate: (r) => r.url() === `kdocs://ouvrir/${id}`, timeout: 5_000 }).catch(() => null);
      await page.getByTestId(`menu-ligne-${id}`).click(); actions++;
      const geste = page.getByTestId('documents-ouvrir-poste');
      await expect(geste).toContainText(cas.libelle);
      await page.screenshot({ path: path.join(CAPTURES, `${cas.type}-1-menu-ouvrir-1366x768.png`) });
      await geste.click(); actions++;
      expect(await appel, 'le lien kdocs://ouvrir/<id> part vers le connecteur').not.toBeNull();
      expect(actions).toBeLessThanOrEqual(2);

      // Le connecteur du poste (même voie : jeton) ouvre, télécharge, puis renvoie le fichier modifié.
      const ouv = await page.request.post(`/api/v1/edition/documents/${id}/ouverture`, { headers: AUTH() });
      expect(ouv.status()).toBe(200);
      const v1 = await versionCourante(page, id);
      expect(v1.version).toBe(1);
      const brut = await (await page.request.get(`/api/v1/edition/documents/${id}/fichier`, { headers: AUTH() })).body();
      expect(sha(brut)).toBe(v1.empreinte);
      const modifie = Buffer.from(`modifié sur le poste ${cas.type}`);
      const depot = await page.request.post(`/api/v1/edition/documents/${id}/versions`, {
        headers: AUTH(), multipart: { fichier: { name: cas.nom, mimeType: cas.mime, buffer: modifie }, version_base: '1' },
      });
      expect(depot.status()).toBe(200);
      const v2 = await versionCourante(page, id);
      expect(v2.version).toBe(2);
      expect(v2.empreinte).toBe(sha(modifie));
      // Réservation visible tant que le poste édite, puis levée à la fermeture.
      expect((await (await page.request.get(`/api/v1/edition/documents/${id}`, { headers: AUTH() })).json()).verrou?.verrouille).toBe(true);
      expect((await page.request.post(`/api/v1/edition/documents/${id}/fermeture`, { headers: AUTH() })).status()).toBe(200);
      expect((await (await page.request.get(`/api/v1/edition/documents/${id}`, { headers: AUTH() })).json()).verrou).toBeUndefined();

      // Critère 6 : Restaurer v1 depuis la fiche en 2 clics (onglet Versions, puis Restaurer), moins de 15 s.
      await page.goto(`/documents/${id}`);
      await page.waitForLoadState('load');
      const t0 = Date.now();
      let clics = 0;
      await page.getByTestId('onglet-versions').first().click(); clics++;
      const restaurer = page.getByTestId('restaurer-version-1');
      await expect(restaurer).toBeVisible();
      await page.screenshot({ path: path.join(CAPTURES, `${cas.type}-2-versions-avant-restauration-1366x768.png`) });
      await restaurer.click(); clics++;
      await expect(page.getByTestId('version-ligne-3')).toBeVisible();
      const duree = Date.now() - t0;
      await page.screenshot({ path: path.join(CAPTURES, `${cas.type}-3-apres-restauration-1366x768.png`) });
      expect(clics).toBeLessThanOrEqual(2);
      expect(duree).toBeLessThan(15_000);
      await expect(page.getByTestId('version-ligne-1')).toBeVisible();
      await expect(page.getByTestId('version-ligne-2')).toBeVisible();

      const v3 = await versionCourante(page, id);
      expect(v3.version).toBe(3);
      expect(v3.empreinte).toBe(v1.empreinte);
      const courant = await (await page.request.get(`/api/v1/edition/documents/${id}/fichier`, { headers: AUTH() })).body();
      expect(sha(courant)).toBe(v1.empreinte);
      // v1 et v2 restent téléchargeables, octet pour octet.
      const dl1 = await page.request.get(`/documents/${id}/versions/1/fichier`);
      expect(sha(await dl1.body())).toBe(v1.empreinte);
      const dl2 = await page.request.get(`/documents/${id}/versions/2/fichier`);
      expect(sha(await dl2.body())).toBe(sha(modifie));
      // Le journal dit qui a restauré quoi.
      await page.goto(`/documents/${id}?onglet=Activit%C3%A9`);
      await expect(page.locator('body')).toContainText(/Version 1 restaurée/);
      await expect(page.locator('body')).toContainText(prep.manager);
      expect(erreurs.filter((e) => !(apercu501 > 0 && /status of 501/.test(e))), 'aucune erreur console').toEqual([]);
    } finally {
      await contexte.close();
    }
  });
}
