import { test, expect, type Page, type Browser } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { ouvrirAdministration } from './connexion';

/**
 * Atelier de casse RC1 — vu par l'ÉCRAN : « aucun fichier ne doit jamais être perdu, détérioré ou écrasé à cause
 * de la GED ». Les cas fins (concurrence, coupure brutale, disque plein, désinstallation…) sont prouvés sur le vrai
 * code par la suite PHP `tests/php/Casse/` ; ici on rejoue ce qu'un utilisateur peut faire depuis l'écran « Dépôt
 * fichier » : le même fichier deux fois, un nom déjà pris, un fichier supprimé ou écrasé directement sur le
 * serveur. Chaque verdict est lu sur le DISQUE (sha256) en plus de l'écran. Fonds synthétique, serveur isolé,
 * base gedv2_test.
 */
const RACINE = process.cwd();
const FONDS = path.join(RACINE, 'var', 'oracles', 'depot-fileserver', 'documents');
const GARANTIE = path.join(RACINE, 'var', 'oracles', 'depot-fileserver', 'garantie');
const EXPORT = path.join(RACINE, 'var', 'oracles', 'depot-fileserver', 'export');
const ENV = { DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS, DEPOT_SEPARE: GARANTIE, DEPOT_EXPORT: EXPORT, EXIGER_VOLUME_SEPARE: '0' };

type Preparation = { fonds: string; fichier: string; admin: string; lecteur: string; mot_de_passe: string };
let serveur: ChildProcess | undefined;
let base = '';
let prep: Preparation;

const sha = (fichier: string): string => createHash('sha256').update(fs.readFileSync(fichier)).digest('hex');

async function portLibre(): Promise<number> {
  return new Promise((ok, ko) => { const s = createServer(); s.once('error', ko); s.listen(0, '127.0.0.1', () => { const a = s.address(); const p = typeof a === 'object' && a ? a.port : 0; s.close(() => ok(p)); }); });
}
async function attente(url: string): Promise<void> {
  for (let i = 0; i < 100; i++) { try { if ((await fetch(`${url}/sante`)).ok) return; } catch {} await new Promise((r) => setTimeout(r, 100)); }
  throw new Error('serveur de la suite casse indisponible');
}
function preparer(): Preparation {
  return JSON.parse(execFileSync('php', ['tests/e2e/preparer-depot-fileserver.php'], { cwd: RACINE, env: { ...process.env, ...ENV } }).toString()) as Preparation;
}
async function connecter(page: Page): Promise<void> {
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(prep.admin);
  await page.getByTestId('mot-de-passe-connexion').fill(prep.mot_de_passe);
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 15_000 });
}
async function ouvrirEcran(page: Page): Promise<void> {
  await ouvrirAdministration(page);
  await page.getByTestId('menu-depot-fileserver').click();
  await expect(page).toHaveURL(/\/depot-fileserver$/, { timeout: 15_000 });
  await page.goto('/depot-fileserver?classique=1');
  await expect(page.getByTestId('ecran-depot-fileserver')).toBeVisible();
}
async function deposer(page: Page, nom: string, contenu: string): Promise<void> {
  await page.getByTestId('depot-fileserver-fichiers').setInputFiles({ name: nom, mimeType: 'text/plain', buffer: Buffer.from(contenu) });
  await expect(page.getByTestId('depot-fileserver-file')).toContainText(nom);
  await page.getByTestId('depot-fileserver-envoyer').click({ timeout: 20_000 });
}
async function session(browser: Browser): Promise<Page> {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  return contexte.newPage();
}

test.describe.configure({ mode: 'serial' });
test.beforeAll(async () => {
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], { cwd: RACINE, env: { ...process.env, ...ENV }, stdio: 'ignore' });
  await attente(base);
  prep = preparer();
});
test.afterAll(() => serveur?.kill());

test('casse 6 — le même contenu déposé deux fois est refusé comme doublon, l’original reste intact', async ({ browser }) => {
  const page = await session(browser);
  try {
    await connecter(page);
    const original = path.join(FONDS, prep.fichier);
    const avant = sha(original);
    const nombre = fs.readdirSync(path.dirname(original)).length;
    await ouvrirEcran(page);
    await deposer(page, 'facture-synthetique.txt', 'facture synthétique v1\n');   // octet pour octet le même contenu
    await expect(page.getByTestId('depot-fileserver-erreur')).toContainText('doublon', { timeout: 20_000 });
    expect(sha(original)).toBe(avant);
    expect(fs.readdirSync(path.dirname(original)).length).toBe(nombre);
    expect(fs.existsSync(path.join(FONDS, 'facture-synthetique.txt'))).toBe(false);   // rien n’est entré dans le dépôt
  } finally { await page.context().close(); }
});

test('casse 1 — le même nom avec un contenu différent n’écrase jamais le fichier en place', async ({ browser }) => {
  const page = await session(browser);
  try {
    await connecter(page);
    await ouvrirEcran(page);
    await deposer(page, 'contrat.txt', 'contrat — première version\n');
    await expect(page.getByTestId('depot-fileserver-message')).toContainText('1 fichier(s) déposé(s)', { timeout: 20_000 });
    const premier = path.join(FONDS, 'contrat.txt');
    const shaPremier = sha(premier);
    await ouvrirEcran(page);
    await deposer(page, 'contrat.txt', 'contrat — seconde version, plus longue\n');
    await expect(page.getByTestId('depot-fileserver-message')).toContainText('1 fichier(s) déposé(s)', { timeout: 20_000 });
    expect(sha(premier)).toBe(shaPremier);                                                // le premier est intact
    expect(fs.readFileSync(path.join(FONDS, 'contrat (2).txt'), 'utf8')).toBe('contrat — seconde version, plus longue\n');
  } finally { await page.context().close(); }
});

test('casse 4 — un fichier écrasé puis un autre supprimé hors GED sont détectés et leur état précédent est conservé', async ({ browser }) => {
  const page = await session(browser);
  try {
    await connecter(page);
    await ouvrirEcran(page);
    await page.getByTestId('depot-fileserver-scanner').click();                           // état de référence
    await expect(page.getByTestId('depot-fileserver-message')).toContainText('Scan terminé');
    const ecrase = path.join(FONDS, prep.fichier);
    const supprime = path.join(FONDS, 'divers', 'notes-synthetiques.txt');
    const shaAvantEcrase = sha(ecrase);
    const shaAvantSupprime = sha(supprime);
    fs.appendFileSync(ecrase, 'octet ajouté par un tiers hors GED\n');
    fs.unlinkSync(supprime);
    await ouvrirEcran(page);
    await page.getByTestId('depot-fileserver-scanner').click();
    await expect(page.getByTestId('depot-fileserver-message')).toContainText('1 modifié(s) hors application');
    await expect(page.getByTestId('depot-fileserver-message')).toContainText('1 supprimé(s)');
    // « Quand » : le journal liste chaque événement avec sa date.
    await expect(page.getByTestId('depot-fileserver-journal')).toContainText('notes-synthetiques.txt');
    await expect(page.getByTestId('depot-fileserver-journal')).toContainText(/\d{2}[.\/-]\d{2}|\d{4}-\d{2}-\d{2}/);
    // L’état précédent est conservé dans le dépôt séparé (garantie) : les DEUX anciens contenus y sont, octet pour octet.
    const objets: string[] = [];
    const parcourir = (d: string): void => { for (const e of fs.readdirSync(d, { withFileTypes: true })) { const p = path.join(d, e.name); e.isDirectory() ? parcourir(p) : objets.push(sha(p)); } };
    parcourir(GARANTIE);
    expect(objets).toContain(shaAvantEcrase);
    expect(objets).toContain(shaAvantSupprime);
  } finally { await page.context().close(); }
});
