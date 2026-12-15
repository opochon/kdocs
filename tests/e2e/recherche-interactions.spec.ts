import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter } from './connexion';

/**
 * Écran Recherche — constats d'Olivier :
 *   1. un simple clic sélectionne la ligne et met à jour l'aperçu de CETTE ligne, sans ouvrir la
 *      fiche ; le double-clic ou Entrée ouvre la fiche ;
 *   2. une seule ligne est active (aria-selected) à la fois ;
 *   3. le menu « … » est un vrai menu (<details class="k-menu">) dont chaque entrée agit ;
 *   4. les recherches récentes et enregistrées sont proposées, persistées par utilisateur,
 *      rejouables, et retirer une recherche enregistrée la sort de la liste sans la supprimer.
 */
test.use({ permissions: ['clipboard-read', 'clipboard-write'] });

test.beforeAll(() => {
  execFileSync('php', ['tests/e2e/preparer-recherche.php'], {
    cwd: process.cwd(),
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' },
  });
});

test.beforeEach(async ({ page }) => { await connecter(page); });

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

test('recherche : clic simple sélectionne et change l’aperçu, double-clic ou Entrée ouvre', async ({ page }) => {
  const erreurs = surveillerConsole(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/recherche?q=facture');

  const lignes = page.locator('[role="option"][data-testid^="resultat-"]');
  await expect(lignes.first()).toBeVisible();
  expect(await lignes.count(), 'au moins deux résultats pour changer de ligne').toBeGreaterThan(1);

  const id1 = String(await lignes.nth(0).getAttribute('data-testid')).replace('resultat-', '');
  const id2 = String(await lignes.nth(1).getAttribute('data-testid')).replace('resultat-', '');
  const titre2 = (await lignes.nth(1).locator('a').first().innerText()).trim();

  // Au chargement, la première ligne est active et son aperçu est montré.
  await expect(lignes.nth(0)).toHaveAttribute('aria-selected', 'true');
  await expect(lignes.nth(1)).toHaveAttribute('aria-selected', 'false');

  // Clic simple sur le LIEN DU TITRE : il ne navigue pas, il sélectionne la ligne et son aperçu.
  await lignes.nth(1).locator('a').first().click();
  await expect(page).toHaveURL(/\/recherche\?q=facture$/);
  await expect(lignes.nth(1)).toHaveAttribute('aria-selected', 'true');
  await expect(lignes.nth(0)).toHaveAttribute('aria-selected', 'false');
  await expect(page.locator('[role="option"][aria-selected="true"]')).toHaveCount(1);
  await expect(page.getByTestId('details-recherche-titre')).toHaveText(titre2);
  await expect(page.getByTestId('recherche-apercu')).toBeVisible();

  // Double-clic : ouvre la fiche de la ligne.
  await lignes.nth(0).dblclick();
  await expect(page).toHaveURL(new RegExp(`/documents/${id1}$`));

  // Entrée sur la ligne sélectionnée : ouvre la fiche.
  await page.goto('/recherche?q=facture');
  await expect(lignes.nth(1)).toBeVisible();
  await lignes.nth(1).click();
  await lignes.nth(1).focus();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(new RegExp(`/documents/${id2}$`));
  expect(erreurs, 'aucune erreur console').toEqual([]);
});

test('recherche : le menu « … » est un vrai menu et chaque entrée agit', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/recherche?q=facture');
  const ligne = page.getByTestId('resultat-201');
  await expect(ligne).toBeVisible();
  const id = 201;

  await page.getByTestId(`menu-resultat-${id}`).click();
  await expect(page.getByTestId(`menu-resultat-${id}`).locator('..')).toHaveAttribute('open', '');

  const ouvrir = page.getByTestId(`resultat-${id}-ouvrir`);
  const nouvelOnglet = page.getByTestId(`resultat-${id}-nouvel-onglet`);
  const dossier = page.getByTestId(`resultat-${id}-dossier`);
  const telecharger = page.getByTestId(`resultat-${id}-telecharger`);
  const copier = page.getByTestId(`resultat-${id}-copier-lien`);
  const enregistrer = page.getByTestId(`resultat-${id}-enregistrer-recherche`);

  await expect(ouvrir).toBeVisible();
  await expect(ouvrir).toHaveAttribute('href', `/documents/${id}`);
  await expect(nouvelOnglet).toBeVisible();
  await expect(nouvelOnglet).toHaveAttribute('href', `/documents/${id}`);
  await expect(nouvelOnglet).toHaveAttribute('target', '_blank');
  await expect(dossier).toBeVisible();
  await expect(dossier).toHaveAttribute('href', /^\/documents\?dossier=/);
  await expect(telecharger).toBeVisible();
  await expect(telecharger).toHaveAttribute('href', `/documents/${id}/fichier`);
  await expect(telecharger).toHaveAttribute('download', '');
  await expect(copier).toBeVisible();
  await expect(enregistrer).toBeVisible();

  // Copier le lien : le presse-papiers reçoit le lien réel et un retour est annoncé.
  await copier.click();
  await expect(page.getByTestId('recherche-annonce')).toContainText(`/documents/${id}`);
  const colle = await page.evaluate(() => navigator.clipboard.readText());
  expect(colle, 'le lien du document est dans le presse-papiers').toContain(`/documents/${id}`);

  // Enregistrer cette recherche : la requête courante rejoint les recherches enregistrées.
  await page.getByTestId(`menu-resultat-${id}`).click();
  await Promise.all([
    page.waitForURL(/recherche_enregistree=/),
    page.getByTestId(`resultat-${id}-enregistrer-recherche`).click(),
  ]);
  await expect(page.getByTestId('recherche-message')).toContainText('Recherche enregistrée');
  await page.getByTestId('recherches-enregistrees-bouton').click();
  const enregistree = page.getByTestId('recherches-enregistrees')
    .getByRole('link', { name: /^Recherche : facture/ }).first();
  await expect(enregistree).toBeVisible();
  await enregistree.click();
  await expect(page).toHaveURL(/\/recherche\?q=facture$/);

  // Afficher dans le dossier : ouvre l'explorateur sur le dossier réel du document.
  await page.getByTestId(`menu-resultat-${id}`).click();
  await page.getByTestId(`resultat-${id}-dossier`).click();
  await expect(page).toHaveURL(/\/documents\?dossier=/);

  // Ouvrir : mène à la fiche du document.
  await page.goto('/recherche?q=facture');
  await page.getByTestId(`menu-resultat-${id}`).click();
  await page.getByTestId(`resultat-${id}-ouvrir`).click();
  await expect(page).toHaveURL(new RegExp(`/documents/${id}$`));
});

test('recherche : les requêtes récentes sont proposées sous le champ et rejouées au clic', async ({ page }) => {
  const jeton = `e2e-recent-${Date.now()}`;
  await page.goto(`/recherche?q=${encodeURIComponent(jeton)}`);
  await expect(page.getByTestId('recherche-globale-champ')).toHaveValue(jeton);

  await page.goto('/recherche');
  const panneau = page.getByTestId('recherches-recentes');
  await expect(panneau).toBeVisible();
  const lien = panneau.getByRole('link', { name: jeton, exact: true });
  await expect(lien).toBeVisible();

  // Le panneau suit le champ : masqué dès qu'une saisie commence, proposé quand il est vide.
  const champ = page.getByTestId('recherche-globale-champ');
  await champ.fill('x');
  await expect(panneau).toBeHidden();
  await champ.fill('');
  await champ.focus();
  await expect(panneau).toBeVisible();

  await lien.click();
  await expect(page).toHaveURL(new RegExp(`/recherche\\?q=${jeton}$`));
  await expect(page.getByTestId('recherche-globale-champ')).toHaveValue(jeton);
});

test('recherche : une recherche enregistrée se rejoue et se retire de la liste (archivée)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  const nom = `E2E factures ${Date.now()}`;
  await page.goto('/recherche?q=facture&type=Facture');

  await page.getByTestId('recherches-enregistrees-bouton').click();
  await page.getByTestId('nom-recherche-enregistree').fill(nom);
  await Promise.all([
    page.waitForURL(/recherche_enregistree=/),
    page.getByTestId('enregistrer-recherche-courante').click(),
  ]);
  await expect(page.getByTestId('recherche-message')).toContainText('Recherche enregistrée');

  await page.getByTestId('recherches-enregistrees-bouton').click();
  const ligne = page.getByTestId('recherches-enregistrees')
    .locator('.kg-recherche-enregistree').filter({ hasText: nom });
  await expect(ligne).toBeVisible();
  const lien = ligne.getByRole('link', { name: nom, exact: true });
  await expect(lien).toHaveAttribute('href', /q=facture/);
  await expect(lien).toHaveAttribute('href', /type=Facture/);
  await lien.click();
  await expect(page).toHaveURL(/\/recherche\?q=facture&type=Facture$/);

  // Retirer de la liste : la recherche quitte la liste active, avec message et trace serveur.
  await page.getByTestId('recherches-enregistrees-bouton').click();
  const ligne2 = page.getByTestId('recherches-enregistrees')
    .locator('.kg-recherche-enregistree').filter({ hasText: nom });
  await Promise.all([
    page.waitForURL(/recherche_archivee=1/),
    ligne2.getByRole('button', { name: `Retirer ${nom} de la liste` }).click(),
  ]);
  await expect(page.getByTestId('recherche-message')).toContainText('retirée de la liste');
  await page.getByTestId('recherches-enregistrees-bouton').click();
  await expect(page.getByTestId('recherches-enregistrees')).not.toContainText(nom);
});
