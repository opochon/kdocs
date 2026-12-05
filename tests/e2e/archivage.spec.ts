import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';

const RACINE = process.cwd(); const FONDS = path.join(RACINE, 'var', 'oracles', 'archivage', 'documents');
type Preparation = { document: number; titre: string; absolu: string; admin: string; lecteur: string; mot_de_passe: string };
let serveur: ChildProcess | undefined; let base = ''; let prep: Preparation;
async function portLibre(): Promise<number> { return new Promise((ok, ko) => { const s = createServer(); s.once('error', ko); s.listen(0, '127.0.0.1', () => { const a = s.address(); const p = typeof a === 'object' && a ? a.port : 0; s.close(() => ok(p)); }); }); }
async function attente(url: string): Promise<void> { for (let i=0;i<100;i++) { try { if ((await fetch(`${url}/sante`)).ok) return; } catch {} await new Promise(r => setTimeout(r, 100)); } throw new Error('serveur archivage indisponible'); }
function preparer(): Preparation { return JSON.parse(execFileSync('php', ['tests/e2e/preparer-archivage.php'], { cwd: RACINE, env: { ...process.env, DB_NAME:'gedv2_test', APP_ENV:'test', STORAGE_ROOT:FONDS } }).toString()) as Preparation; }
function fichierRange(): string { const meta = fs.readdirSync(FONDS, { recursive: true }).map(String).find((f) => f.endsWith('.meta.json') && JSON.parse(fs.readFileSync(path.join(FONDS, f), 'utf8')).titre === prep.titre); if (!meta) throw new Error('document validé introuvable dans le fonds'); return path.join(FONDS, meta.slice(0, -'.meta.json'.length)); }
async function connecter(page: Page, identifiant: string): Promise<void> { await page.goto('/connexion'); await page.getByTestId('identifiant-connexion').fill(identifiant); await page.getByTestId('mot-de-passe-connexion').fill(prep.mot_de_passe); await page.getByTestId('action-connexion').click(); await expect(page).toHaveURL(/\/a-traiter$/); }
test.describe.configure({ mode: 'serial' });
test.beforeAll(async () => { const port = await portLibre(); base=`http://127.0.0.1:${port}`; serveur=spawn('php',['-d','opcache.enable=0','-S',`127.0.0.1:${port}`,'-t','public','public/index.php'],{cwd:RACINE,env:{...process.env,DB_NAME:'gedv2_test',APP_ENV:'test',STORAGE_ROOT:FONDS},stdio:'ignore'}); await attente(base); prep=preparer(); });
test.afterAll(() => serveur?.kill());
test('une archive vide garde la structure de la liste et du volet', async ({ browser }) => {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  try {
    await connecter(page, prep.admin);
    await page.goto('/archives?classique=1');
    await expect(page.getByTestId('archives-liste')).toBeVisible();
    await expect(page.getByTestId('archives-liste')).toContainText('N° d’archive');
    await expect(page.getByTestId('archives-vide')).toBeVisible();
    await expect(page.getByTestId('archives-vide')).toContainText('Aucun document scellé');
  } finally { await contexte.close(); }
});
test('un compte réel valide, scelle, vérifie puis voit l’octet altéré', async ({ browser }) => { const contexte=await browser.newContext({baseURL:base,viewport:{width:1440,height:900},locale:'fr-CH'}); const page=await contexte.newPage(); try { await connecter(page, prep.admin); await page.goto(`/a-traiter?doc=${prep.document}`); await expect(page.getByTestId(`file-item-${prep.document}`)).toBeVisible(); await page.keyboard.press('Enter'); await expect(page.getByTestId(`file-item-${prep.document}`)).toHaveCount(0); await page.goto(`/documents/${prep.document}?vue=classique`); await expect(page.getByTestId('archivage-etat')).toContainText('Non scellé'); await page.getByTestId('document-menu-plus').click(); await page.getByTestId('document-confirmer-scellement').check(); await page.getByTestId('document-sceller').click(); await expect(page.getByTestId('archivage-etat')).toContainText('Scellé le'); await page.goto('/archives?classique=1'); await expect(page.getByTestId('archives-liste')).toContainText(prep.titre); await page.getByTestId('archives-verifier').click(); await expect(page.getByTestId('archives-verification-ok')).toContainText('0 écart'); fs.appendFileSync(fichierRange(), 'X'); await page.goto('/archives?classique=1'); await page.getByTestId('archives-verifier').click(); await expect(page.getByTestId('archives-verification-ecarts')).toContainText('empreinte du fichier différente'); } finally { await contexte.close(); } });
test('iPhone 13 : fiche et archives restent sans débordement horizontal et les cibles sont tactiles', async ({ browser }) => { const contexte=await browser.newContext({baseURL:base,viewport:{width:390,height:844},isMobile:true,locale:'fr-CH'}); const page=await contexte.newPage(); try { await connecter(page, prep.admin); await page.goto(`/documents/${prep.document}?vue=classique`); await expect(page.getByTestId('archivage-etat')).toBeVisible(); await page.goto('/archives?classique=1'); await expect(page.getByTestId('ecran-archives')).toBeVisible(); expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true); const boite=await page.getByTestId('archives-verifier').boundingBox(); expect(boite?.height).toBeGreaterThanOrEqual(44); } finally { await contexte.close(); } });
test('un compte réel sans droit d’archivage ne voit pas Sceller et la route répond 403', async ({ browser }) => { const contexte=await browser.newContext({baseURL:base}); const page=await contexte.newPage(); try { await connecter(page, prep.lecteur); await page.goto(`/documents/${prep.document}?vue=classique`); await expect(page.getByTestId('document-sceller')).toHaveCount(0); const reponse=await page.request.post(`${base}/documents/${prep.document}/sceller`); expect(reponse.status()).toBe(403); } finally { await contexte.close(); } });
