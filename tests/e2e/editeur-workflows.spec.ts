import { test, expect, type Page } from '@playwright/test';
import { connecter } from './connexion';

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

test('éditeur visuel : ouvre le schéma, voit les nœuds, change une destination et enregistre', async ({ page }) => {
  test.setTimeout(60_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);

  await page.goto('/workflows?classique=1');
  await expect(page.getByTestId('ecran-workflows')).toBeVisible();
  await page.getByTestId('action-installer-facture_a_seuil').click();
  await page.goto('/workflows?classique=1');

  const carte = page.locator('[data-testid^="circuit-"]').filter({ hasText: 'Facture à seuil' }).first();
  await expect(carte).toBeVisible();
  const circuitId = Number(await carte.getAttribute('data-circuit-id'));
  expect(circuitId).toBeGreaterThan(0);

  await page.getByTestId(`editer-circuit-${circuitId}`).click();
  await expect(page).toHaveURL(new RegExp(`/workflows/circuits/${circuitId}/editeur`));
  await expect(page.getByTestId('workflows-editeur')).toBeVisible();
  await expect(page.getByTestId('editeur-canevas')).toBeVisible();
  await expect(page.getByTestId('editeur-chaine-0')).toBeVisible();
  await expect(page.getByTestId('editeur-noeud-destination-0')).toBeVisible();

  const champAssigne = page.locator('[data-testid^="action-assigne-"]').first();
  await expect(champAssigne).toBeVisible();
  const nouveauRole = `Direction E2E ${Date.now()}`;
  await champAssigne.fill(nouveauRole);
  await expect(page.getByTestId('editeur-destination-0')).toContainText(nouveauRole);

  await page.getByTestId('editeur-enregistrer').click();
  await expect(page.getByTestId('editeur-statut')).toContainText('enregistré');

  await page.reload();
  await expect(page.getByTestId('workflows-editeur')).toBeVisible();
  await expect(page.locator('[data-testid^="action-assigne-"]').first()).toHaveValue(nouveauRole);
  await expect(page.getByTestId('editeur-destination-0')).toContainText(nouveauRole);

  expect(erreurs, 'aucune erreur console').toEqual([]);
});
