import { test, expect, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Parcours « Revenir sur un changement fait hors GED » (lot restauration-depot).
 *
 * La chaîne complète est jouée avec les gestes réels : passe de veille par l'écran du dépôt
 * surveillé, suppression d'un fichier hors application, seconde passe, puis restauration depuis
 * l'onglet « Revenir à un instant » de l'écran Instantanés. L'oracle final est l'empreinte : le
 * fichier revenu doit porter exactement le sha256 d'avant la suppression. Fonds synthétique sous
 * var/, serveur isolé, aucune donnée réelle.
 */
const RACINE = process.cwd();
const FONDS = path.join(RACINE, 'var', 'oracles', 'restauration-depot', 'documents');
const GARANTIE = path.join(RACINE, 'var', 'oracles', 'restauration-depot', 'garantie');
const SECURITE = path.join(RACINE, 'var', 'oracles', 'restauration-depot', 'securite');
const ENV = {
  DB_NAME: 'gedv2_test',
  APP_ENV: 'test',
  STORAGE_ROOT: FONDS,
  DEPOT_SEPARE: GARANTIE,
  // Poste de test mono-disque : dérogation explicite au garde-fou « dépôt séparé sur un autre volume ».
  EXIGER_VOLUME_SEPARE: '0',
  SECURITE_DOSSIER: SECURITE,
};

type Preparation = { fonds: string; garantie: string; fichier: string; empreinte: string; admin: string; mot_de_passe: string };
let serveur: ChildProcess | undefined;
let base = '';
let prep: Preparation;

async function portLibre(): Promise<number> {
  return new Promise((ok, ko) => { const s = createServer(); s.once('error', ko); s.listen(0, '127.0.0.1', () => { const a = s.address(); const p = typeof a === 'object' && a ? a.port : 0; s.close(() => ok(p)); }); });
}
async function attente(url: string): Promise<void> {
  for (let i = 0; i < 100; i++) { try { if ((await fetch(`${url}/sante`)).ok) return; } catch { /* serveur pas encore prêt */ } await new Promise((r) => setTimeout(r, 100)); }
  throw new Error('serveur restauration dépôt indisponible');
}
function preparer(): Preparation {
  return JSON.parse(execFileSync('php', ['tests/e2e/preparer-restauration-depot.php'], { cwd: RACINE, env: { ...process.env, ...ENV } }).toString()) as Preparation;
}
function empreinteFichier(fichier: string): string {
  return createHash('sha256').update(fs.readFileSync(fichier)).digest('hex');
}
async function connecter(page: Page, identifiant: string, motDePasse: string): Promise<void> {
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(identifiant);
  await page.getByTestId('mot-de-passe-connexion').fill(motDePasse);
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 15_000 });
}
async function relever(page: Page): Promise<void> {
  await page.goto('/depot-fileserver');
  await expect(page.getByTestId('ecran-depot')).toBeVisible();
  await page.getByTestId('depot-fileserver-scanner').click();
  await expect(page.getByTestId('depot-fileserver-message')).toContainText('Scan terminé');
}

test.describe.configure({ mode: 'serial' });
test.beforeAll(async () => {
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  // Routeur de la copie de travail : il rend à Composer les chemins de CETTE copie (le `vendor/`
  // est un lien vers le dépôt principal), puis sert `public/index.php` tel quel. Sans lui, le
  // parcours validerait le `src/` du dépôt principal et le nouveau service ne serait jamais chargé.
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], { cwd: RACINE, env: { ...process.env, ...ENV }, stdio: 'ignore' });
  await attente(base);
  prep = preparer();
});
test.afterAll(() => serveur?.kill());

test('un fichier supprimé hors application est restauré depuis l’onglet « Revenir », empreinte égale', async ({ browser }) => {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  const fichier = path.join(FONDS, prep.fichier);
  try {
    await connecter(page, prep.admin, prep.mot_de_passe);

    // 1. Première passe : le dépôt garantit le fichier dans le dépôt séparé.
    await relever(page);
    expect(fs.existsSync(path.join(GARANTIE, 'objets', prep.empreinte.slice(0, 2), prep.empreinte.slice(2, 4), prep.empreinte))).toBe(true);

    // 2. Suppression HORS application, puis seconde passe : la veille la constate.
    fs.unlinkSync(fichier);
    await relever(page);
    await expect(page.getByTestId('depot-fileserver-message')).toContainText('1 supprimé(s)');

    // 3. L'onglet « Revenir » nomme le changement hors GED avec sa date et son empreinte.
    await page.goto('/instantanes?onglet=restaurer');
    await expect(page.getByTestId('instantanes-depot-separe')).toBeVisible();
    const ligne = page.getByTestId('depot-separe-entree-1');
    await expect(ligne).toContainText('Disparu du serveur de fichiers');
    await expect(ligne).toContainText(prep.fichier);
    await expect(ligne).toContainText(prep.empreinte.slice(0, 12));
    const bouton = page.getByTestId('depot-separe-restaurer-1');
    await expect(bouton).toBeEnabled();

    // 4. Restauration depuis l'écran : message rendu par le serveur, fichier revenu, empreinte égale.
    await bouton.click();
    await expect(page).toHaveURL(/\/instantanes\?.*succes=/);
    await expect(page.getByTestId('instantanes-message')).toContainText('restauré à son emplacement d’origine');
    await expect(page.getByTestId('instantanes-message')).toContainText('Empreinte sha256 vérifiée');
    expect(fs.existsSync(fichier)).toBe(true);
    expect(empreinteFichier(fichier)).toBe(prep.empreinte);

    // 5. La restauration est tracée au journal d'audit : qui, quoi, quand.
    const audit = fs.readFileSync(path.join(SECURITE, 'audit.ndjson'), 'utf8').trim().split(/\r?\n/);
    const derniere = JSON.parse(audit[audit.length - 1]) as { action: string; utilisateur: string; horodatage: string; contexte: { chemin: string; empreinte: string } };
    expect(derniere.action).toBe('restauration_depot_separe');
    expect(derniere.utilisateur).toBe(prep.admin);
    expect(derniere.contexte.chemin).toBe(prep.fichier);
    expect(derniere.contexte.empreinte).toBe(prep.empreinte);
    expect(derniere.horodatage).toMatch(/^\d{4}-\d{2}-\d{2}T/);

    expect(erreurs, `erreurs console : ${erreurs.join(' | ')}`).toEqual([]);
  } finally { await contexte.close(); }
});

test('l’inventaire se filtre par dossier et ne restaure que ce que le dépôt garantit', async ({ browser }) => {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  try {
    await connecter(page, prep.admin, prep.mot_de_passe);
    await page.goto('/instantanes?onglet=restaurer&dossier=2026');
    await expect(page.getByTestId('depot-separe-chemin')).toHaveValue('');
    await expect(page.getByTestId('depot-separe-dossier')).toHaveValue('2026');
    await expect(page.getByTestId('depot-separe-entree-1')).toContainText('2026/');

    await page.goto('/instantanes?onglet=restaurer&dossier=inexistant');
    await expect(page.getByTestId('depot-separe-vide')).toBeVisible();
  } finally { await contexte.close(); }
});
