import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { connecter } from './connexion';

/**
 * Accueil — point 6b (vague 2).
 *
 * L'écran garde le cadre de la maquette et les KPI réels, mais sa composition demandée par Olivier
 * est : « Vos derniers fichiers », « Dossiers favoris », « Fichiers favoris », puis « À traiter »
 * en bloc COMPACT (nombre + 5 premiers + lien). Le formulaire de la page entière et la file
 * clavier qui vivaient dans l'ancien widget ont été retirés : leurs parcours sont remplacés par
 * les vérifications du bloc compact et des états vides nommés.
 *
 * Base gedv2_test, corpus synthétique, aucune donnée réelle.
 */

const RACINE = process.cwd();
const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };
const ETAT = path.join(RACINE, 'var', 'e2e-ecrans.json');

type Etat = { a_classer: { id: number; relatif: string } };

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

function etat(): Etat {
  return JSON.parse(fs.readFileSync(ETAT, 'utf8')) as Etat;
}

test.beforeAll(() => {
  execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { cwd: RACINE, env: ENV });
});

test.afterAll(() => {
  execFileSync('php', ['tests/e2e/nettoyer-ecrans.php'], { cwd: RACINE, env: ENV });
});

test('l’accueil montre les listes personnelles puis À traiter en bloc compact', async ({ page }) => {
  test.setTimeout(90_000);
  const erreurs = surveillerConsole(page);
  const corpus = etat();

  await connecter(page);
  await page.getByTestId('menu-tableau-de-bord').click({ timeout: 20_000 });
  await expect(page).toHaveURL(/\/tableau-de-bord$/);
  await expect(page.getByTestId('ecran-tableau-de-bord')).toBeVisible();
  await expect(page.getByTestId('ecran-accueil')).toBeVisible();

  // En-tête : prénom du lecteur (jamais « Olivier »), date du jour, compteurs réels.
  await expect(page.locator('main h1')).toHaveText('Bonjour Testeur');
  const sousTitre = (await page.locator('main h1 + div').innerText()).trim();
  expect(sousTitre).toMatch(/^(Lundi|Mardi|Mercredi|Jeudi|Vendredi|Samedi|Dimanche) \d{1,2} [a-zéû]+\s·\s\d+ documents? à classer, \d+ tâches? de workflow$/);

  const kpiAClasser = Number((await page.getByTestId('etat-fonds-a_classer').locator('span').first().innerText()).trim());
  expect(kpiAClasser).toBeGreaterThanOrEqual(2);
  for (const testid of ['etat-fonds-a_classer', 'etat-fonds-classes_semaine', 'etat-fonds-workflows', 'etat-fonds-documents']) {
    await expect(page.getByTestId(testid)).toBeVisible();
  }

  // Les quatre blocs demandés, dans l'ordre.
  const titres = await page.locator('main section h2').allTextContents();
  expect(titres.indexOf('Vos derniers fichiers')).toBeGreaterThanOrEqual(0);
  expect(titres.indexOf('Dossiers favoris')).toBeGreaterThan(titres.indexOf('Vos derniers fichiers'));
  expect(titres.indexOf('Fichiers favoris')).toBeGreaterThan(titres.indexOf('Dossiers favoris'));
  expect(titres.indexOf('À traiter')).toBeGreaterThan(titres.indexOf('Fichiers favoris'));

  // « À traiter » : le nombre réel et AU PLUS cinq lignes, plus un lien — jamais la page entière.
  const bloc = page.getByTestId('accueil-a-traiter');
  await expect(bloc.locator('h2')).toHaveText('À traiter');
  await expect(bloc.locator('h2 + span')).toHaveText(String(kpiAClasser));
  const premieres = bloc.locator('[data-testid^="accueil-document-"]');
  expect(await premieres.count()).toBeGreaterThan(0);
  expect(await premieres.count()).toBeLessThanOrEqual(5);
  await expect(bloc.getByTestId('tb-tout-a-traiter')).toHaveAttribute('href', '/a-traiter');
  await expect(bloc.locator('form')).toHaveCount(0);
  await expect(bloc.locator(`[data-testid="accueil-document-${corpus.a_classer.id}"]`)).toBeVisible();

  // Les listes personnelles ont soit des lignes réelles, soit un état vide NOMMÉ.
  for (const [blocId, videId] of [
    ['accueil-derniers', 'accueil-derniers-vide'],
    ['accueil-favoris-dossiers', 'accueil-favoris-dossiers-vide'],
    ['accueil-favoris-fichiers', 'accueil-favoris-fichiers-vide'],
  ]) {
    const contenu = page.getByTestId(blocId);
    await expect(contenu).toBeVisible();
    const lignes = contenu.locator('a.k-row');
    const vide = contenu.getByTestId(videId);
    expect(await lignes.count() + await vide.count()).toBeGreaterThan(0);
  }

  // Activité : le journal qui me concerne (la connexion de ce parcours y figure).
  await expect(page.locator('[data-widget="activite"]')).toContainText('connexion');

  // Aucune fonction de l'ancien accueil perdue : « Mes imports » reste dans la barre de commandes.
  await expect(page.getByTestId('tb-mes-imports')).toHaveAttribute('href', '/imports');
  await expect(page.getByTestId('ouvrir-par-defaut')).toBeVisible();

  expect(erreurs).toEqual([]);
});

test('le chiffre « À classer » ouvre Documents avec son filtre', async ({ page }) => {
  test.setTimeout(60_000);
  await connecter(page);
  await page.goto('/tableau-de-bord');
  const lien = page.getByTestId('etat-fonds-a_classer');
  await expect(lien).toHaveAttribute('href', '/explorateur?statut=a_controler');

  await lien.click();

  // Le cadre unique sert Documents : l'ancien /explorateur y redirige en gardant le filtre.
  await expect(page).toHaveURL(/\/documents\?statut=a_controler$/);
  const lignes = page.locator('[role="grid"] .k-row');
  await expect(lignes.first()).toBeVisible({ timeout: 15_000 });
  const statuts = await lignes.locator('.kg-badge').allTextContents();
  expect(statuts.length).toBeGreaterThan(0);
  expect(statuts.every((valeur) => valeur.trim() === 'À contrôler')).toBe(true);
});

test('le chiffre « Documents » ouvre la liste transverse de tout le fonds', async ({ page }) => {
  test.setTimeout(60_000);
  await connecter(page);
  await page.goto('/tableau-de-bord');

  const lien = page.getByTestId('etat-fonds-documents');
  await expect(lien).toHaveAttribute('href', '/explorateur?tri=date_desc');
  const compteur = Number((await lien.locator('span').first().innerText()).trim());
  expect(compteur).toBeGreaterThan(0);

  await lien.click();

  await expect(page).toHaveURL(/\/documents\?tri=date_desc$/);
  const lignes = page.locator('[role="grid"] .k-row').filter({ has: page.locator('input[type="checkbox"]') });
  await expect(lignes.first()).toBeVisible({ timeout: 15_000 });
  await expect(lignes).toHaveCount(compteur);
});

test('« Modifier la page » ouvre encore la personnalisation serveur', async ({ page }) => {
  test.setTimeout(60_000);
  const erreurs = surveillerConsole(page);
  await connecter(page);
  await page.goto('/tableau-de-bord');
  await page.getByTestId('bouton-modifier-page').click();
  await expect(page.getByTestId('catalogue-widgets')).toBeVisible();
  expect(erreurs).toEqual([]);
});
