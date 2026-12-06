import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import path from 'node:path';
import { ouvrirAdministration } from './connexion';

/**
 * Lot ged-parite-modele-2 : l'administration du courrier vue par l'ÉCRAN.
 *
 * Un administrateur ouvre Application → Courrier, crée un compte (le mot de passe affiché est le masque,
 * jamais le clair), TESTE la connexion sur le faux serveur en mémoire, crée une règle de tri (objet
 * « Invoice » → déplacer dans « Factures »), traite la boîte, lit le journal des courriels traités, et
 * constate qu'un second passage ne retraite rien. On agit par des clics et on assène sur ce que l'utilisateur
 * VOIT (data-testid), jamais sur une API interne.
 */

const RACINE = process.cwd();
type Prep = { compte: string; mot_de_passe: string };

async function portLibre(): Promise<number> {
  return new Promise((ok, ko) => {
    const sonde = createServer();
    sonde.once('error', ko);
    sonde.listen(0, '127.0.0.1', () => {
      const adresse = sonde.address();
      sonde.close(() => ok(typeof adresse === 'object' && adresse !== null ? adresse.port : 0));
    });
  });
}

async function attente(base: string): Promise<void> {
  for (let i = 0; i < 100; i++) {
    try {
      if ((await fetch(`${base}/sante`)).ok) return;
    } catch {
      // le serveur PHP est encore en amorçage
    }
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error('serveur courrier indisponible');
}

async function connecter(page: Page, prep: Prep): Promise<void> {
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(prep.compte);
  await page.getByTestId('mot-de-passe-connexion').fill(prep.mot_de_passe);
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 15_000 });
}

async function ouvrirCourrier(page: Page): Promise<void> {
  await ouvrirAdministration(page);
  await page.getByTestId('menu-application').click({ timeout: 20_000 });
  await expect(page.getByTestId('ecran-application')).toBeVisible();
  // Les fonctions de l'écran complet sont remises dans le menu de l'écran.
  await page.getByTestId('application-menu-plus').click();
  await page.getByTestId('lien-courrier').click({ timeout: 20_000 });
  await expect(page.getByTestId('ecran-courrier')).toBeVisible();
}

async function jouer(browser: Browser, corps: (page: Page, prep: Prep) => Promise<void>): Promise<void> {
  const donnees = path.join(RACINE, 'var', 'oracles', 'courrier', 'donnees');
  const fonds = path.join(RACINE, 'var', 'oracles', 'courrier', 'documents');
  const env = {
    ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test',
    STORAGE_ROOT: fonds, COURRIER_DONNEES: donnees,
    GOOGLE_CLIENT_ID: 'client-synthetique', ONEDRIVE_CLIENT_ID: 'client-synthetique',
    APP_URL: 'http://127.0.0.1:8871',
  };
  const prep = JSON.parse(execFileSync('php', ['tests/e2e/preparer-courrier.php'], { cwd: RACINE, env }).toString()) as Prep;

  const port = await portLibre();
  const base = `http://127.0.0.1:${port}`;
  const serveur: ChildProcess = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'],
    { cwd: RACINE, env, stdio: 'ignore' });

  try {
    await attente(base);
    const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
    const page = await contexte.newPage();
    try {
      await connecter(page, prep);
      await corps(page, prep);
    } finally {
      await contexte.close();
    }
  } finally {
    serveur.kill();
  }
}

test.describe.configure({ mode: 'serial', timeout: 60_000 });

test('Administration du courrier : compte, test, règle, traitement et journal', async ({ browser }) => {
  await jouer(browser, async (page) => {
    await ouvrirCourrier(page);
    await expect(page.getByTestId('courrier-faux')).toBeVisible();

    // Création du compte : le mot de passe est chiffré au repos et masqué à l'écran.
    const clair = 'MotDePasse-Imap-2026!';
    await page.getByTestId('nouveau-compte').click();
    await page.getByTestId('compte-nom').fill('Boîte E2E');
    await page.getByTestId('compte-serveur').fill('imap.faux.test');
    await page.getByTestId('compte-port').fill('993');
    await page.getByTestId('compte-utilisateur').fill('boite-e2e@exemple.test');
    await page.getByTestId('compte-mot-de-passe').fill(clair);
    await page.getByTestId('action-creer-compte').click({ timeout: 20_000 });
    await expect(page.getByTestId('compte-1')).toBeVisible();
    expect(await page.content()).not.toContain(clair);

    // Test de connexion sur le faux serveur en mémoire.
    await page.getByTestId('compte-menu-1').click();
    await page.getByTestId('tester-compte-1').click({ timeout: 20_000 });
    await expect(page.getByTestId('courrier-essai-ok')).toBeVisible();

    // Règle : objet « Invoice » → déplacer les pièces .pdf et ranger le courriel dans « Factures ».
    await page.getByTestId('nouvelle-regle').click();
    await page.getByTestId('regle-nom').fill('Factures E2E');
    await page.getByTestId('regle-compte').selectOption('Boîte E2E');
    await page.getByTestId('regle-filtre-objet').fill('Invoice');
    await page.getByTestId('regle-filtre-fichiers').fill('*.pdf');
    await page.getByTestId('regle-action').selectOption('2');
    await page.getByTestId('regle-parametre-action').fill('Factures');
    await page.getByTestId('action-creer-regle').click({ timeout: 20_000 });
    await expect(page.getByTestId('regle-1')).toBeVisible();

    // Traitement : une facture retenue, une publicité ignorée, le journal la montre.
    await page.getByTestId('compte-menu-1').click();
    await page.getByTestId('traiter-compte-1').click({ timeout: 30_000 });
    await expect(page.getByTestId('courrier-rapport-traites')).toContainText('1 courriel(s) traité(s)');
    await expect(page.getByTestId('table-journal')).toContainText('Invoice E2E');
    await expect(page.locator('[data-testid^="journal-statut-"]').first()).toHaveText('SUCCESS');

    // Second passage : plus rien à traiter (le journal évite tout double traitement).
    await page.getByTestId('compte-menu-1').click();
    await page.getByTestId('traiter-compte-1').click({ timeout: 30_000 });
    await expect(page.getByTestId('courrier-rapport-traites')).toContainText('0 courriel(s) traité(s)');
  });
});

test('Microsoft 365 et Gmail : connexion OAuth explicite, refus nommé et jeton déconnecté', async ({ browser }) => {
  await jouer(browser, async (page) => {
    await page.goto('/courrier');
    await page.getByTestId('nouveau-compte').click();
    await page.getByTestId('compte-nom').fill('Dépôt OAuth fictif');
    await page.getByTestId('compte-utilisateur').fill('depot@example.test');
    await page.getByTestId('compte-type').selectOption('2');
    await page.getByTestId('action-creer-compte').click();
    await expect(page.getByTestId('compte-jeton-1')).toHaveText('Déconnecté');
    await page.getByTestId('compte-menu-1').click();
    await page.getByTestId('editer-compte-1').click();
    await expect(page.locator('header.top')).toHaveCount(1);
    await expect(page.getByTestId('menu')).toBeVisible();
    await expect(page.getByTestId('oauth-etat')).toContainText('Lecture seule');
    await expect(page.getByTestId('compte-mot-de-passe')).toBeDisabled();
    let autorisation = '';
    await page.route('**/courrier/comptes/1/connecter', async (route) => {
      const reponse = await route.fetch({ maxRedirects: 0 });
      expect(reponse.status()).toBe(303);
      autorisation = reponse.headers().location;
      await route.fulfill({ status: 200, body: '<meta charset="utf-8"><p>Fournisseur OAuth synthétique : consentement refusé.</p>', contentType: 'text/html; charset=utf-8' });
    });
    await page.getByTestId('oauth-connecter').click();
    await expect(page.locator('body')).toContainText('Fournisseur OAuth synthétique');
    const url = new URL(autorisation);
    expect(url.origin).toBe('https://accounts.google.com');
    expect(url.searchParams.get('scope')).toBe('https://mail.google.com/');
    expect(url.searchParams.get('code_challenge_method')).toBe('S256');
    expect(url.searchParams.get('access_type')).toBe('offline');
    const retour = await page.goto(`/courrier/oauth?state=${url.searchParams.get('state')}&error=access_denied&error_description=SECRET-SYNTHETIQUE`);
    expect(retour?.status()).toBe(422);
    await expect(page.locator('body')).toContainText('autorisation refusée ou expirée');
    expect(await page.content()).not.toContain('SECRET-SYNTHETIQUE');
    await page.goto('/courrier');
    await expect(page.getByTestId('compte-jeton-1')).toHaveText('Déconnecté');
  });
});
