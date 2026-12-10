import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { attendreChargement, connecter } from './connexion';

/**
 * Oracle E2E de la FICHE d'un objet MULTI-FICHIERS (slice 3 de docs/MULTI-FICHIERS.md) : la fiche
 * liste les pièces de l'objet, la pièce principale est celle qui porte le nom de l'objet et c'est elle
 * qui s'affiche dans la visionneuse, CHAQUE pièce se télécharge, une annexe s'ajoute par le formulaire
 * réel (et apparaît aussitôt), puis se retire vers la corbeille de l'objet (elle n'est plus servie).
 *
 * Préparation et nettoyage : tests/e2e/preparer-multi-fichiers.php / nettoyer-multi-fichiers.php
 * (base `gedv2_test`, corpus synthétique, aucun nom de client). Le serveur est celui de
 * `playwright-multi-fichiers.config.ts` : il charge le code de cette copie de travail.
 */

const RACINE = path.resolve(__dirname, '..', '..');
const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };

type Preparation = { id: number; relatif: string; principal: string; annexe: string };

let prep: Preparation;

test.beforeAll(() => {
  test.setTimeout(180_000);
  prep = JSON.parse(
    execFileSync('php', ['tests/e2e/preparer-multi-fichiers.php'], { env: ENV, cwd: RACINE }).toString(),
  ) as Preparation;
});

test.afterAll(() => {
  execFileSync('php', ['tests/e2e/nettoyer-multi-fichiers.php'], { env: ENV, cwd: RACINE });
});

test('Fiche multi-fichiers — les pièces sont listées, téléchargeables, ajoutables et retirables', async ({ page }) => {
  await connecter(page);
  await page.goto(`/documents/${prep.id}`);
  await attendreChargement(page);

  // Le panneau des pièces est rendu par le serveur : deux pièces, la principale en tête et nommée.
  const panneau = page.getByTestId('fiche-pieces');
  await expect(panneau).toBeVisible();
  await expect(page.getByTestId('fiche-pieces-liste').getByTestId('fiche-piece')).toHaveCount(2);
  await expect(page.getByTestId('fiche-piece').first()).toHaveAttribute('data-nom', prep.principal);
  await expect(page.getByTestId('fiche-piece-principale')).toHaveCount(1);
  await expect(page.getByTestId('fiche-piece-principale')).toHaveText('principale');

  // C'est bien la PIÈCE PRINCIPALE qui est prévisualisée (route réelle de la visionneuse).
  const visionneuse = page.locator('[data-testid="apercu"]');
  await expect(visionneuse).toBeVisible();
  await expect(visionneuse).toHaveAttribute('data-src', `/documents/${prep.id}/apercu/fichier`);
  expect((await page.request.get(`/documents/${prep.id}/apercu`)).status()).toBe(200);

  // Téléchargement de la principale (route existante) et de l'annexe (route de la pièce nommée).
  const principale = await page.request.get(`/documents/${prep.id}/fichier`);
  expect(principale.status()).toBe(200);
  expect(principale.headers()['content-type']).toContain('application/pdf');

  const annexe = await page.request.get(`/documents/${prep.id}/pieces/${encodeURIComponent(prep.annexe)}`);
  expect(annexe.status()).toBe(200);
  expect(await annexe.text()).toContain('annexe tarifs');

  // Ajout d'une annexe par le formulaire réel de la fiche.
  await page.setInputFiles('[data-testid="fiche-piece-fichier"]', {
    name: 'preuve-e2e.txt', mimeType: 'text/plain', buffer: Buffer.from('preuve e2e'),
  });
  await page.getByTestId('fiche-piece-ajouter').click();
  await expect(page).toHaveURL(new RegExp('/documents/' + prep.id + '\\?piece_ajoutee=preuve-e2e\\.txt$'));
  await attendreChargement(page);
  await expect(page.getByTestId('fiche-piece-ajoutee')).toContainText('preuve-e2e.txt');
  await expect(page.getByTestId('fiche-pieces-liste').getByTestId('fiche-piece')).toHaveCount(3);
  await expect(page.locator('[data-testid="fiche-piece"][data-nom="preuve-e2e.txt"]')).toHaveCount(1);

  const nouvelle = await page.request.get(`/documents/${prep.id}/pieces/preuve-e2e.txt`);
  expect(nouvelle.status()).toBe(200);
  expect(await nouvelle.text()).toBe('preuve e2e');

  // Retrait de cette annexe : elle part dans la corbeille de l'OBJET et n'est plus servie.
  await page.locator('[data-testid="fiche-piece"][data-nom="preuve-e2e.txt"]').getByTestId('fiche-piece-retirer').click();
  await expect(page).toHaveURL(new RegExp('/documents/' + prep.id + '\\?piece_retiree=preuve-e2e\\.txt$'));
  await attendreChargement(page);
  await expect(page.getByTestId('fiche-piece-retiree')).toContainText('preuve-e2e.txt');
  await expect(page.locator('[data-testid="fiche-piece"][data-nom="preuve-e2e.txt"]')).toHaveCount(0);
  await expect(page.getByTestId('fiche-pieces-liste').getByTestId('fiche-piece')).toHaveCount(2);
  expect((await page.request.get(`/documents/${prep.id}/pieces/preuve-e2e.txt`)).status()).toBe(422);

  // La pièce principale n'a jamais bougé : la fiche répond toujours et la visionneuse la sert encore.
  expect((await page.request.get(`/documents/${prep.id}`)).status()).toBe(200);
  expect((await page.request.get(`/documents/${prep.id}/fichier`)).status()).toBe(200);
});
