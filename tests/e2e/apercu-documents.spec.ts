import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter } from './connexion';

/**
 * Volet d'aperçu de l'écran Documents (modèle Explorateur Windows) :
 * - clic simple sur une ligne → volet à droite avec la vraie page rendue (sans recharger la liste) ;
 * - bouton « Aperçu » → choix du mode « à droite » / « par-dessus » ;
 * - fenêtre étroite (900 px, ou moins de ~1100 px de contenu) → bascule seule en superposition ;
 * - Échap (ou la croix) ferme le panneau superposé ;
 * - double-clic sur une ligne → ouverture de la fiche.
 *
 * Le corpus est synthétique (`tests/corpus/apercu/documents`) et la base est `gedv2_test`.
 */
const ENV = {
  ...process.env,
  DB_NAME: 'gedv2_test',
  APP_ENV: 'test',
  STORAGE_ROOT: 'tests/corpus/apercu/documents',
};

test.beforeAll(() => {
  test.setTimeout(180_000);
  execFileSync('php', ['tests/e2e/preparer-recherche.php'], { env: ENV });
});

test.beforeEach(async ({ page }) => {
  await connecter(page);
});

/** Force le mode local de CE navigateur à « droite » (préférence serveur éventuelle ignorée). */
async function forcerModeLocal(page: Page): Promise<void> {
  const utilisateur = await page.locator('body').getAttribute('data-utilisateur');
  await page.evaluate((nom) => {
    try { localStorage.setItem(`ged-apercu-mode:${nom}`, 'droite'); } catch { /* stockage refusé */ }
  }, utilisateur || 'anonyme');
}

async function ouvrirContrat(page: Page): Promise<void> {
  await page.goto('/documents?q=CM-2026-04');
  await expect(page.getByTestId('ligne-204')).toBeVisible();
}

test('clic simple : le volet d’aperçu s’affiche à droite et rend une page du PDF', async ({ page }) => {
  await forcerModeLocal(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  await ouvrirContrat(page);

  // Aucun volet vide au repos : il n'apparaît qu'à la sélection d'un document.
  await expect(page.getByTestId('volet-details')).toHaveCount(0);

  await page.getByTestId('ligne-204').click();

  const volet = page.getByTestId('volet-details');
  await expect(volet).toBeVisible();
  await expect(volet).toHaveAttribute('data-apercu-mode', 'droite');
  await expect(page.getByTestId('apercu-fiche-titre')).toContainText('Contrat de maintenance');
  await expect(page.locator('[data-testid="visionneuse-canvas-1"][data-rendu="1"]')).toBeVisible();
  await expect(page.getByTestId('apercu-pdf-page')).toContainText(/Page 1 \/ \d+/);
  await expect(page.getByTestId('poignee-details')).toBeVisible();
  expect(new URL(page.url()).pathname).toBe('/documents');
  expect(new URL(page.url()).searchParams.get('doc')).toBe('204');

  // Le volet est bien À DROITE de la liste (pas superposé) à 1440 px.
  const liste = (await page.getByTestId('explorateur-liste').boundingBox())!;
  const panneau = (await volet.boundingBox())!;
  expect(panneau.x).toBeGreaterThanOrEqual(liste.x + liste.width - 1);

  await page.screenshot({ path: '/srv/lots/captures-dc/apercu-1440x900.png' });
});

test('changement de mode : « par-dessus » superpose le panneau à la liste, Échap le ferme', async ({ page }) => {
  await forcerModeLocal(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  await ouvrirContrat(page);

  await page.getByTestId('ligne-204').click();
  const volet = page.getByTestId('volet-details');
  await expect(volet).toHaveAttribute('data-apercu-mode', 'droite');

  // Bouton « Aperçu » de la barre de commandes : deux modes explicites.
  await page.getByTestId('documents-apercu').click();
  await expect(page.getByTestId('apercu-mode-droite')).toHaveAttribute('aria-checked', 'true');
  const [enregistrement] = await Promise.all([
    page.waitForResponse((r) => r.url().includes('/documents/apercu-mode') && r.request().method() === 'POST'),
    page.getByTestId('apercu-mode-par-dessus').click(),
  ]);
  expect(enregistrement.status()).toBe(200);

  await expect(volet).toHaveAttribute('data-apercu-mode', 'par-dessus');
  await expect(volet).toHaveCSS('position', 'fixed');
  await expect(page.getByTestId('poignee-details')).toBeHidden();
  await expect(page.locator('body')).toHaveAttribute('data-volet-ouvert', '1');

  // Le panneau recouvre la liste (il n'est plus dans le flux à sa droite).
  const liste = (await page.getByTestId('explorateur-liste').boundingBox())!;
  const panneau = (await volet.boundingBox())!;
  expect(panneau.x).toBeLessThan(liste.x + liste.width - 20);

  // Échap ferme le panneau superposé ; la liste reste en place.
  await page.keyboard.press('Escape');
  await expect(volet).toBeHidden();
  await expect(page.locator('body')).not.toHaveAttribute('data-volet-ouvert', '1');
  await expect(page.getByTestId('ligne-204')).toBeVisible();
  expect(new URL(page.url()).searchParams.get('doc')).toBeNull();

  // Remise du mode « à droite » pour ne pas laisser la préférence du compte sur « par-dessus ».
  await page.getByTestId('documents-apercu').click();
  const [retour] = await Promise.all([
    page.waitForResponse((r) => r.url().includes('/documents/apercu-mode') && r.request().method() === 'POST'),
    page.getByTestId('apercu-mode-droite').click(),
  ]);
  expect(retour.status()).toBe(200);
});

test('fenêtre étroite (900 px) : le mode bascule seul en « par-dessus »', async ({ page }) => {
  await page.setViewportSize({ width: 900, height: 800 });
  await ouvrirContrat(page);

  await page.getByTestId('ligne-204').click();
  const volet = page.getByTestId('volet-details');
  await expect(volet).toBeVisible();
  await expect(volet).toHaveAttribute('data-apercu-mode', 'par-dessus');
  await expect(volet).toHaveCSS('position', 'fixed');
  await expect(page.locator('body')).toHaveAttribute('data-volet-ouvert', '1');

  // Sur téléphone/étroit, le panneau occupe la largeur disponible et reste fermable par Échap.
  await page.keyboard.press('Escape');
  await expect(volet).toBeHidden();
});

test('1000 x 800 : le contenu est trop étroit, l’aperçu passe par-dessus la liste', async ({ page }) => {
  await forcerModeLocal(page);
  await page.setViewportSize({ width: 1000, height: 800 });
  await ouvrirContrat(page);

  await page.getByTestId('ligne-204').click();
  const volet = page.getByTestId('volet-details');
  await expect(volet).toBeVisible();
  await expect(volet).toHaveAttribute('data-apercu-mode', 'par-dessus');
  await expect(page.locator('[data-testid="visionneuse-canvas-1"][data-rendu="1"]')).toBeVisible();
  await expect(page.getByTestId('apercu-mode-note')).toBeHidden(); // le menu est fermé ici

  await page.screenshot({ path: '/srv/lots/captures-dc/apercu-1000x800.png' });

  // Le bouton « Aperçu » explique la bascule forcée et désactive « À droite ».
  await page.getByTestId('documents-apercu').click();
  await expect(page.getByTestId('apercu-mode-par-dessus')).toHaveAttribute('aria-checked', 'true');
  await expect(page.getByTestId('apercu-mode-droite')).toBeDisabled();
  await expect(page.getByTestId('apercu-mode-note')).toBeVisible();
});

test('double-clic sur une ligne : la fiche du document s’ouvre', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await ouvrirContrat(page);

  const ligne = page.getByTestId('ligne-204');
  await ligne.dblclick();
  await page.waitForURL(/\/documents\/204$/);
  await expect(page.getByTestId('ecran-document')).toBeVisible();
  await expect(page.locator('main h1')).toContainText('Contrat de maintenance');
});
