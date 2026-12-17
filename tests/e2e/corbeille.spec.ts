import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter, ouvrirAdministration } from './connexion';

/**
 * Lot ged-parite-ecrans-1 : la CORBEILLE (modèle Paperless `TrashComponent`).
 *
 * Un administrateur ouvre le menu Administration puis « Corbeille », voit la pièce mise de côté et la
 * RESTAURE. GEDv2 ne supprime jamais de donnée utilisateur : la suppression définitive n'existe pas et
 * l'écran le dit (le dossier fait foi). Tout passe par l'écran. Base gedv2_test, aucune donnée réelle.
 */

test.describe.configure({ mode: 'serial' });

const RACINE = process.cwd();
const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

let jeton = '';

test.beforeAll(() => {
  const sortie = execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { cwd: RACINE, env: ENV }).toString();
  jeton = String((JSON.parse(sortie) as { jeton?: string }).jeton || '');
});

test.afterAll(() => {
  execFileSync('php', ['tests/e2e/nettoyer-ecrans.php'], { cwd: RACINE, env: ENV });
});

test('à 1280 px, la case « Tout sélectionner » reste dans sa colonne', async ({ page }) => {
  // La colonne de sélection fait 40 px (12 + 16 + 12). Rendu en ligne, Chromium peint deux points
  // noirs après la case : le contenu de l'en-tête déborde. La case est rendue en bloc dans sa
  // cellule, donc l'en-tête ne déborde plus.
  await page.setViewportSize({ width: 1280, height: 900 });
  await connecter(page);
  await page.goto('/corbeille');

  const caseTout = page.getByTestId('corbeille-tout-selectionner');
  await expect(caseTout).toBeVisible();

  const mesures = await caseTout.evaluate((el) => {
    const cellule = el.closest('th')!;
    return { contenu: cellule.scrollWidth, visible: cellule.clientWidth };
  });
  expect(mesures.contenu, 'le contenu de l’en-tête ne dépasse pas sa colonne').toBeLessThanOrEqual(mesures.visible + 1);
});

test('un administrateur restaure un document de la corbeille', async ({ page }) => {
  test.setTimeout(60_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);

  // Lot dc-essentiel : la corbeille est dans Administration › Protection des données (deux clics).
  await ouvrirAdministration(page);
  await page.getByTestId('menu-corbeille').click({ timeout: 20_000 });
  await expect(page).toHaveURL(/\/corbeille$/);
  await expect(page.getByTestId('ecran-corbeille')).toBeVisible();

  // La pièce mise à la corbeille est visible, avec sa ligne de restauration.
  const ligne = page.locator('[data-testid^="corbeille-document-"]', { hasText: `E2E document corbeille A ${jeton}` });
  await expect(ligne).toBeVisible();

  // Le produit ne supprime jamais : la suppression définitive est annoncée indisponible, pas cachée.
  await expect(page.getByTestId('corbeille-suppression-desactivee')).toBeDisabled();
  await expect(page.getByTestId('corbeille-regle')).toContainText('ne supprime jamais');

  // Restauration par le menu « … » de la ligne (les actions d'une ligne ne s'empilent plus dans la liste).
  await ligne.getByTestId(/corbeille-menu-\d+/).click({ timeout: 20_000 });
  await ligne.getByTestId(/action-restaurer-\d+/).click({ timeout: 20_000 });
  await expect(page).toHaveURL(/\/corbeille$/);
  await expect(page.getByTestId('corbeille-liste')).not.toContainText(`E2E document corbeille A ${jeton}`);

  expect(erreurs).toEqual([]);
});

test('un administrateur restaure une sélection par la barre de commandes et lit le volet de détails', async ({ page }) => {
  test.setTimeout(60_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);
  await ouvrirAdministration(page);
  await page.getByTestId('menu-corbeille').click({ timeout: 20_000 });
  await expect(page.getByTestId('ecran-corbeille')).toBeVisible();

  const ligne = page.locator('[data-testid^="corbeille-document-"]', { hasText: `E2E document corbeille B ${jeton}` });
  await expect(ligne).toBeVisible();

  // La commande est inactive sans sélection, active dès qu'une ligne est cochée.
  await expect(page.getByTestId('corbeille-restaurer-selection')).toBeDisabled();
  await ligne.getByTestId(/corbeille-selection-\d+/).check();
  await expect(page.getByTestId('corbeille-restaurer-selection')).toBeEnabled();

  // Le volet de droite montre les propriétés de la ligne sélectionnée.
  await ligne.locator('td[data-colonne="titre"]').click();
  await expect(page.locator('[data-volet-titre]')).toContainText(`E2E document corbeille B ${jeton}`);
  await expect(page.locator('[data-volet-champs]')).toContainText('Emplacement d’origine');

  await page.getByTestId('corbeille-restaurer-selection').click({ timeout: 20_000 });
  await expect(page).toHaveURL(/\/corbeille$/, { timeout: 20_000 });
  await expect(page.getByTestId('corbeille-liste')).not.toContainText(`E2E document corbeille B ${jeton}`);

  expect(erreurs).toEqual([]);
});
