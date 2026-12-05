import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter, ouvrirAdministration } from './connexion';

/**
 * Lot ged-parite-ecrans-1 : les JOURNAUX (modèle Paperless `LogsComponent`, réservé aux administrateurs).
 *
 * Un administrateur ouvre le menu Administration puis « Journaux », voit le journal d'audit, filtre par
 * action et borne le nombre de lignes. Tout passe par l'écran ; aucune écriture (le journal est en ajout
 * seul côté serveur). Base gedv2_test, aucune donnée réelle.
 */

const RACINE = process.cwd();
const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

test.beforeAll(() => {
  execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { cwd: RACINE, env: ENV });
});

test.afterAll(() => {
  execFileSync('php', ['tests/e2e/nettoyer-ecrans.php'], { cwd: RACINE, env: ENV });
});

test('un administrateur consulte les journaux', async ({ page }) => {
  test.setTimeout(60_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);

  await ouvrirAdministration(page);
  await page.getByTestId('menu-journaux').click({ timeout: 20_000 });
  await expect(page).toHaveURL(/\/journaux$/);
  await expect(page.getByTestId('ecran-journaux')).toBeVisible();

  // Le filtre par action est proposé et la liste suit : on choisit l'action posée par la préparation.
  await page.getByTestId('journaux-action').selectOption('e2e-journal');
  await page.getByTestId('journaux-appliquer').click({ timeout: 20_000 });
  await expect(page).toHaveURL(/action=e2e-journal/);
  await expect(page.getByTestId('journaux-liste')).toContainText('e2e-journal');

  // Le détail d'un événement s'ouvre dans le volet de droite au clic sur la ligne.
  await page.getByTestId('journal-ligne-1').click();
  await expect(page.locator('[data-volet-plein]')).toBeVisible();
  await expect(page.locator('[data-volet-champs]')).toContainText('Horodatage');

  // La borne de lignes est un vrai réglage d'écran.
  await page.getByTestId('journaux-lignes').fill('10');
  await page.getByTestId('journaux-appliquer').click({ timeout: 20_000 });
  await expect(page).toHaveURL(/lignes=10/);
  await expect(page.getByTestId('ecran-journaux')).toBeVisible();

  // Le volet montre les valeurs AVANT / APRÈS de la modification préparée.
  await page.getByTestId('journaux-action').selectOption('changement_metadonnees');
  await page.getByTestId('journaux-appliquer').click({ timeout: 20_000 });
  await page.getByTestId('journal-ligne-1').click();
  await expect(page.locator('.journaux-avant-apres')).toContainText('Fournisseur inconnu');
  await expect(page.locator('.journaux-avant-apres')).toContainText('Fournisseur Fictif SA');
  await expect(page.locator('[data-volet-champs]')).toContainText('Empreinte');

  // Export CSV et vérification d'intégrité : lecture seule, résultat nommé.
  const csv = await page.request.get('/journaux/export.csv?action=changement_metadonnees');
  expect(csv.status()).toBe(200);
  expect(csv.headers()['content-type']).toContain('text/csv');
  expect(await csv.text()).toContain('Horodatage');
  await page.getByTestId('journaux-verifier').click({ timeout: 20_000 });
  await expect(page.getByTestId('journaux-integrite-ok')).toBeVisible();

  expect(erreurs).toEqual([]);
});
