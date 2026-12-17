import { expect, test } from '@playwright/test';

/**
 * Réglages du canal de mise à jour depuis Administration › Application : passage en mode
 * « automatique la nuit » et fenêtre horaire. Le mode est relu au rechargement.
 */
const ADMIN = process.env.KGED_MAJ_ADMIN ?? 'admin@kged-maj.localhost';
const MOT_DE_PASSE = process.env.KGED_MAJ_MOTDEPASSE ?? 'MotDePasse-Test-2026';

test('régler le mode automatique la nuit et la fenêtre horaire', async ({ page }) => {
  test.setTimeout(60_000);
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(ADMIN);
  await page.getByTestId('mot-de-passe-connexion').fill(MOT_DE_PASSE);
  await page.getByTestId('action-connexion').click();
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 20_000 });

  await page.goto('/application');
  await page.waitForLoadState('load');
  await page.getByTestId('maj-mode').selectOption('auto');
  await page.getByTestId('maj-debut').fill('02:00');
  await page.getByTestId('maj-fin').fill('05:00');
  await page.getByTestId('maj-reglages-enregistrer').click();
  await page.waitForLoadState('load');
  await expect(page.getByTestId('maj-message')).toContainText('Réglages de mise à jour enregistrés');

  await page.reload();
  await page.waitForLoadState('load');
  await expect(page.getByTestId('maj-mode')).toHaveValue('auto');
  await expect(page.getByTestId('maj-debut')).toHaveValue('02:00');
  await expect(page.getByTestId('maj-fin')).toHaveValue('05:00');
});
