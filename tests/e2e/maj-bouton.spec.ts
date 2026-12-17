import { expect, test } from '@playwright/test';

/**
 * Parcours réel du canal de mise à jour en mode « avertir » :
 *   1. connexion administrateur ;
 *   2. vérification du catalogue depuis l'écran Application ;
 *   3. bandeau « Nouvelle version disponible » et bouton « Mettre à jour » ;
 *   4. clic sur le bouton, attente de la bascule (services redémarrés), /sante annonce la
 *      version cible, le bandeau disparaît et l'écran reste fonctionnel.
 *
 * Les identifiants et la version cible viennent de l'environnement de la preuve (aucune donnée
 * réelle dans le dépôt).
 */
const ADMIN = process.env.KGED_MAJ_ADMIN ?? 'admin@kged-maj.localhost';
const MOT_DE_PASSE = process.env.KGED_MAJ_MOTDEPASSE ?? 'MotDePasse-Test-2026';
const CIBLE = process.env.KGED_MAJ_CIBLE ?? '0.7.0-rc3';

test('mode avertir : vérifier, bandeau, bouton Mettre à jour, version cible servie', async ({ page, request }) => {
  test.setTimeout(180_000);

  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(ADMIN);
  await page.getByTestId('mot-de-passe-connexion').fill(MOT_DE_PASSE);
  await page.getByTestId('action-connexion').click();
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 20_000 });

  await page.goto('/application');
  await page.waitForLoadState('load');
  await expect(page.getByTestId('ecran-application')).toBeVisible();
  await expect(page.getByTestId('carte-mise-a-jour')).toBeVisible();

  // Vérification réelle du catalogue depuis l'administration.
  await page.getByTestId('verifier').click();
  await page.waitForLoadState('load');
  await expect(page.getByTestId('bandeau-mise-a-jour')).toBeVisible({ timeout: 20_000 });
  await expect(page.getByTestId('bandeau-mise-a-jour')).toContainText('Nouvelle version disponible');
  await expect(page.getByTestId('bandeau-mise-a-jour')).toContainText(CIBLE);
  await expect(page.getByTestId('bouton-mettre-a-jour')).toBeVisible();

  // Clic sur « Mettre à jour » : le lanceur privilégié démarre la bascule.
  await page.getByTestId('bouton-mettre-a-jour').click();
  await page.waitForLoadState('load');

  // Les services redémarrent : on interroge /sante jusqu'à ce que la version cible soit servie.
  await expect.poll(async () => {
    try {
      const reponse = await request.get('/sante', { timeout: 8_000 });
      if (!reponse.ok()) return '';
      const json = await reponse.json() as { produit?: { version?: string } };
      return json.produit?.version ?? '';
    } catch {
      return '';
    }
  }, { timeout: 150_000, intervals: [1_000, 2_000, 3_000] }).toBe(CIBLE);

  await page.goto('/application');
  await page.waitForLoadState('load');
  await expect(page.getByTestId('ecran-application')).toBeVisible();
  await expect(page.getByTestId('bandeau-mise-a-jour')).toHaveCount(0);
  await expect(page.getByTestId('bouton-mettre-a-jour')).toHaveCount(0);
  await expect(page.getByTestId('mise-a-jour-etat')).toContainText('Version installée');
  await expect(page.getByTestId('mise-a-jour-etat')).toContainText(CIBLE);
  await expect(page.getByTestId('mise-a-jour-etat')).toContainText('à jour');
});
