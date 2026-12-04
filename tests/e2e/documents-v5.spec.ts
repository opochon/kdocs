import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter } from './connexion';

/**
 * Oracle E2E du volet de droite de Documents (lot v5-documents, écran Main) : cliquer une pièce du
 * dossier Facture ouvre le volet et y rend la VRAIE première page du fichier (PDF.js), pas un cadre vide.
 *
 * La préparation dépose une pièce synthétique dans `2026/Facture` ; son PDF doit être structurellement
 * valide (catalogue, page, xref), sinon l'écran affiche « Invalid PDF structure » et la vignette promise
 * par la maquette Main manque. Données fictives uniquement, base `gedv2_test`, aucun nom de client.
 */

const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };

type Preparation = { facture: { id: number; relatif: string } };

let prep: Preparation;

test.beforeAll(() => {
  test.setTimeout(120_000);
  prep = JSON.parse(execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { env: ENV }).toString()) as Preparation;
});

test.afterAll(() => {
  execFileSync('php', ['tests/e2e/nettoyer-ecrans.php'], { env: ENV });
});

test('Documents — le volet de droite rend la vraie page du fichier du dossier Facture', async ({ page }) => {
  await connecter(page);
  await page.goto(`/documents?dossier=2026/Facture&doc=${prep.facture.id}`);

  // Le volet s'ouvre sur la pièce cliquée, avec sa vraie page PDF (et non un message d'erreur).
  await expect(page.getByTestId('volet-details')).toBeVisible();
  await expect(page.getByTestId('apercu-fiche-titre')).toContainText('E2E facture profil');
  await expect(page.getByTestId('apercu-pdf')).toBeVisible();
  await expect(page.getByTestId('apercu-pdf-page')).toContainText('Page 1 / 1');
  await expect(page.getByTestId('apercu-message')).toHaveCount(0);

  // La page est réellement dessinée : toile non vide, largeur utile dans le volet par défaut.
  const toile = page.locator('[data-testid="apercu-pdf"] canvas');
  await expect(toile).toBeVisible();
  const mesure = await toile.evaluate((c: HTMLCanvasElement) => ({
    pixels: c.width * c.height,
    largeur: c.getBoundingClientRect().width,
  }));
  expect(mesure.pixels, 'la toile PDF est dessinée').toBeGreaterThan(100_000);
  expect(mesure.largeur, 'la page tient dans la largeur du volet').toBeGreaterThan(150);

  // Le nom de la colonne « N° · titre » et les métadonnées du profil Facture restent ceux de la maquette.
  await expect(page.getByTestId('explorateur-liste')).toContainText('Montant CHF');
  await expect(page.getByTestId('explorateur-liste')).toContainText('Statut');

  // La vue mémorisée par dossier est NOMMÉE à la largeur de mesure (1440), à droite de la barre.
  await expect(page.locator('.vue-memoisee')).toBeVisible();
  await expect(page.locator('.vue-memoisee')).toHaveText('vue mémorisée pour ce dossier');
});
