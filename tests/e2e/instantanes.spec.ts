import { test, expect, type Page } from '@playwright/test';
import { connecter } from './connexion';

/**
 * Porte de l'écran INSTANTANÉS sur le cadre unique : les pastilles sont la détection réelle, les
 * trois onglets mènent aux vues du service, le filtre texte garde les autres filtres, la liste des
 * instantanés expose la rétention/planification, et le journal se déplie sur ses traces brutes.
 * Aucune donnée de démonstration n'est exigée : un dépôt vide est un état nommé.
 */

test.beforeEach(async ({ page }) => { await connecter(page); });

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

test('instantanés : cadre, pastilles réelles et trois onglets', async ({ page }) => {
  const erreurs = surveillerConsole(page);
  const rep = await page.goto('/instantanes');

  expect(rep?.status()).toBe(200);
  await expect(page.getByTestId('ecran-instantanes')).toBeVisible();
  await expect(page.getByTestId('instantanes-pastilles')).toBeVisible();
  await expect(page.getByTestId('instantanes-onglets')).toBeVisible();
  await expect(page.getByTestId('instantanes-liste')).toBeVisible();
  await expect(page.getByTestId('instantanes-details')).toBeVisible();
  // Trois onglets, avec leur libellé réel (le troisième nomme le dépôt, pas « 168 »).
  await expect(page.getByTestId('instantanes-onglet-activite')).toContainText('Qui a fait quoi');
  await expect(page.getByTestId('instantanes-onglet-restaurer')).toContainText('Revenir à un instant');
  await expect(page.getByTestId('instantanes-onglet-instantanes')).toContainText('Instantanés');
  await expect(page.getByTestId('instantanes-onglet-instantanes')).not.toContainText('168');
  expect(erreurs, `erreurs console : ${erreurs.join(' | ')}`).toEqual([]);
});

test('instantanés : le filtre texte revient rempli et garde les autres filtres', async ({ page }) => {
  await page.goto('/instantanes?onglet=activite&texte=facture&action%5B0%5D=Supprim%C3%A9');

  await expect(page.getByTestId('instantanes-recherche')).toHaveValue('facture');
  await expect(page.locator('input[name="action[]"][value="Supprimé"]')).toHaveCount(1);
});

test('instantanés : les vues « revenir » et « instantanés » sont servies', async ({ page }) => {
  const erreurs = surveillerConsole(page);

  await page.goto('/instantanes?onglet=restaurer');
  await expect(page.getByTestId('instantanes-restaurer')).toBeVisible();

  await page.goto('/instantanes?onglet=instantanes');
  await expect(page.getByTestId('instantanes-liste-instantanes')).toBeVisible();
  await expect(page.getByTestId('instantanes-retention')).toBeVisible();
  await expect(page.getByTestId('instantanes-planification')).toBeVisible();
  await expect(page.getByTestId('instantanes-retention')).toContainText('Nombre maximum');

  expect(erreurs, `erreurs console : ${erreurs.join(' | ')}`).toEqual([]);
});
