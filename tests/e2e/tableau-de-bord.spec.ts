import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { connecter } from './connexion';

/**
 * Lot v3-accueil : l'accueil /tableau-de-bord est une GRILLE DE WIDGETS à la SharePoint.
 *
 * On vérifie le comportement, pas un ancien balisage : contenu vivant chargé widget par widget,
 * action DANS le widget (recherche, navigation clavier), et composition PERSISTÉE côté serveur
 * (taille, retrait, ajout au catalogue, glisser-déposer, rétablissement).
 * Base gedv2_test, corpus synthétique, aucune donnée réelle.
 */

const RACINE = process.cwd();
const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

async function ajouterWidget(page: Page, id: string) {
  if (await page.locator(`[data-widget="${id}"]`).count()) return;
  await page.getByTestId('bouton-modifier-page').click();
  await page.getByTestId(`catalogue-ajouter-${id}`).click();
  await expect(page.locator(`[data-widget="${id}"]`)).toBeVisible();
}

test.beforeAll(() => {
  if (process.env.GED_ECRANS_PREPARES_SOUS_VERROU === '1') {
    expect(existsSync('var/e2e-ecrans.json')).toBe(true);
    return;
  }
  execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { cwd: RACINE, env: ENV });
});

test.beforeEach(() => {
  execFileSync('php', ['tests/e2e/verifier-banc-accueil.php'], { cwd: RACINE, env: ENV });
});

test.afterAll(() => {
  if (process.env.GED_ECRANS_PREPARES_SOUS_VERROU === '1') return;
  execFileSync('php', ['tests/e2e/nettoyer-ecrans.php'], { cwd: RACINE, env: ENV });
});

test('les widgets sont vivants et agissent sur place', async ({ page }) => {
  test.setTimeout(90_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);
  await page.getByTestId('menu-tableau-de-bord').click({ timeout: 20_000 });
  await expect(page).toHaveURL(/\/tableau-de-bord$/);
  await expect(page.getByTestId('ecran-tableau-de-bord')).toBeVisible();
  await expect(page.locator('[data-widgets-grille]')).toBeVisible();

  // À classer : liste réelle, aperçu de première page (vignette réelle), formulaire de validation.
  const aClasser = page.locator('[data-widget="a-classer"]');
  await expect(aClasser).toContainText('E2E document à classer');
  await expect(aClasser.locator('img.widget-apercu')).toHaveAttribute('src', /\/documents\/\d+\/miniature/);
  await expect(aClasser.locator('[data-testid^="widget-valider-"]')).toBeVisible();

  await ajouterWidget(page, 'etat-fonds');
  await ajouterWidget(page, 'recherche');

  // État du fonds : chiffres réels et cliquables vers Documents filtré.
  await expect(page.locator('[data-widget="etat-fonds"] .widget-chiffre')).toHaveCount(4);
  await expect(page.getByTestId('etat-fonds-documents')).toHaveAttribute('href', /\/explorateur/);

  // Activité : le journal qui me concerne (la connexion de ce parcours y figure).
  await expect(page.locator('[data-widget="activite"]')).toContainText('connexion');

  // Recherche rapide : champ + bouton COLLÉS (input-group), résultats rendus DANS le widget.
  const recherche = page.locator('[data-widget="recherche"]');
  await recherche.getByTestId('widget-recherche-champ').fill('E2E document');
  await recherche.getByTestId('widget-recherche-lancer').click();
  await expect(recherche.locator('.widget-recherche-resultats')).toContainText('E2E document');

  // Navigation clavier haut/bas dans la file : la sélection courante change sans quitter l'accueil.
  const boutons = aClasser.locator('.widget-ligne');
  const secondTitre = (await boutons.nth(1).locator('.l1').innerText()).trim();
  await aClasser.locator('.widget-liste').focus();
  await page.keyboard.press('ArrowDown');
  await expect(aClasser.locator('.widget-ligne[aria-current="true"] .l1')).toHaveText(secondTitre);

  expect(erreurs).toEqual([]);
});

test('la composition est enregistrée par utilisateur (taille, retrait, ajout, rétablissement)', async ({ page }) => {
  test.setTimeout(120_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);
  await page.goto('/tableau-de-bord');
  await expect(page.getByTestId('ecran-tableau-de-bord')).toBeVisible();

  await ajouterWidget(page, 'recherche');
  await ajouterWidget(page, 'etat-fonds');

  // Modifier la page ouvre le catalogue ; la taille choisie est enregistrée puis relue.
  await page.getByTestId('bouton-modifier-page').click();
  await expect(page.getByTestId('catalogue-widgets')).toBeVisible();
  await page.getByTestId('widget-recherche-menu').click();
  await page.getByTestId('widget-recherche-taille-1-3').click();
  await expect(page.locator('[data-widget="recherche"]')).toHaveClass(/taille-1-3/);
  await page.waitForTimeout(700);
  await page.reload();
  await expect(page.locator('[data-widget="recherche"]')).toHaveClass(/taille-1-3/, { timeout: 15_000 });

  // Retirer un widget : la page serveur ne le rend plus.
  await page.getByTestId('bouton-modifier-page').click();
  await page.getByTestId('widget-etat-fonds-menu').click();
  await page.getByTestId('widget-etat-fonds-retirer').click();
  await expect(page.locator('[data-widget="etat-fonds"]')).toHaveCount(0);
  await page.waitForTimeout(700);
  await page.reload();
  await expect(page.locator('[data-widget="etat-fonds"]')).toHaveCount(0);

  // L'ajouter au catalogue le fait revenir.
  await page.getByTestId('bouton-modifier-page').click();
  await page.getByTestId('catalogue-ajouter-etat-fonds').click();
  await expect(page.locator('[data-widget="etat-fonds"]')).toBeVisible({ timeout: 15_000 });

  // Rétablir remet la composition de référence ; les widgets optionnels restent au catalogue.
  await page.getByTestId('bouton-modifier-page').click();
  await Promise.all([page.waitForEvent('load'), page.getByTestId('bouton-retablir-page').click()]);
  await expect(page.locator('[data-widget="etat-fonds"]')).toHaveCount(0);
  await expect(page.locator('[data-widget="a-classer"]')).toHaveClass(/taille-2-3/);
  await expect(page.locator('[data-widget="recherche"]')).toHaveCount(0);

  expect(erreurs).toEqual([]);
});

test('le glisser-déposer réordonne la page et l ordre survit au rechargement', async ({ page }) => {
  test.setTimeout(90_000);
  await connecter(page);
  await page.goto('/tableau-de-bord');
  await expect(page.getByTestId('ecran-tableau-de-bord')).toBeVisible();
  await ajouterWidget(page, 'favoris');
  await page.getByTestId('bouton-modifier-page').click();

  const ordreAvant = await page.locator('.widget[data-widget]').evaluateAll((n) => n.map((e) => (e as HTMLElement).dataset.widget));
  const source = page.locator('[data-widget="favoris"]');
  const cible = page.locator('[data-widget="recents"]');
  const transfert = await page.evaluateHandle(() => new DataTransfer());
  await source.dispatchEvent('dragstart', { dataTransfer: transfert });
  await cible.dispatchEvent('dragover', { dataTransfer: transfert });
  await cible.dispatchEvent('drop', { dataTransfer: transfert });
  await page.waitForTimeout(900);
  await page.reload();
  await expect(page.getByTestId('ecran-tableau-de-bord')).toBeVisible();
  const ordreApres = await page.locator('.widget[data-widget]').evaluateAll((n) => n.map((e) => (e as HTMLElement).dataset.widget));
  expect(ordreApres.indexOf('favoris')).toBeLessThan(ordreApres.indexOf('recents'));
  expect(ordreApres).not.toEqual(ordreAvant);

  // Remise au défaut pour les autres parcours.
  await page.getByTestId('bouton-modifier-page').click();
  await Promise.all([page.waitForEvent('load'), page.getByTestId('bouton-retablir-page').click()]);
  await expect(page.locator('[data-widget="a-classer"]')).toHaveClass(/taille-2-3/);
  await expect(page.locator('[data-widget="recherche"]')).toHaveCount(0);
});

test('retirer un favori agit dans le widget sans quitter l accueil', async ({ page }) => {
  test.setTimeout(60_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);
  await page.goto('/tableau-de-bord');
  await ajouterWidget(page, 'favoris');
  const favoris = page.locator('[data-widget="favoris"]');
  await expect(favoris.locator('.widget-favoris-ligne').first()).toBeVisible({ timeout: 15_000 });
  const avant = await favoris.locator('.widget-favoris-ligne').count();

  // Le menu « … » de la ligne, puis « Retirer » : le geste reste DANS le widget.
  await favoris.locator('[data-testid^="favori-retirer-"]').first().click();

  await expect(page).toHaveURL(/\/tableau-de-bord$/);
  await expect(favoris.locator('.widget-favoris-ligne')).toHaveCount(avant - 1, { timeout: 15_000 });
  expect(erreurs).toEqual([]);
});

test('le chiffre « À classer » ouvre Documents avec son filtre', async ({ page }) => {
  test.setTimeout(60_000);
  await connecter(page);
  await page.goto('/tableau-de-bord');
  await ajouterWidget(page, 'etat-fonds');
  const lien = page.getByTestId('etat-fonds-a_classer');
  await expect(lien).toHaveAttribute('href', '/explorateur?statut=a_controler');

  const attente = page.waitForRequest((r) => r.url().includes('/explorateur/liste')
    && r.url().includes('statut=a_controler'));
  await lien.click();
  await attente;

  await expect(page).toHaveURL(/\/explorateur\?statut=a_controler$/);
  await expect(page.locator('[data-lignes] tr[data-id]').first()).toBeVisible({ timeout: 15_000 });
  const statuts = await page.locator('[data-lignes] tr[data-id] .col-statut').allTextContents();
  expect(statuts.length).toBeGreaterThan(0);
  expect(statuts.every((valeur) => valeur.trim() === 'À contrôler')).toBe(true);
});

test('le chiffre « Documents » ouvre la liste transverse de tout le fonds', async ({ page }) => {
  test.setTimeout(60_000);
  await connecter(page);
  await page.goto('/tableau-de-bord');

  await ajouterWidget(page, 'etat-fonds');
  const lien = page.getByTestId('etat-fonds-documents');
  await expect(lien).toHaveAttribute('href', '/explorateur?tri=date_desc');
  const compteur = Number((await lien.locator('strong').innerText()).trim());
  expect(compteur).toBeGreaterThan(0);

  // Vue transverse : la requête ne porte pas `direct=1` (elle ne se limite pas à la racine).
  const attente = page.waitForRequest((r) => {
    if (!r.url().includes('/explorateur/liste')) return false;
    return !new URL(r.url()).searchParams.has('direct');
  });
  await lien.click();
  await attente;

  await expect(page).toHaveURL(/\/explorateur\?tri=date_desc$/);
  await expect(page.locator('[data-lignes] tr[data-id]').first()).toBeVisible({ timeout: 15_000 });
  await expect(page.locator('[data-lignes] tr[data-id]')).toHaveCount(compteur);
});

test('les cases d exception du widget tiennent sur la ligne de leur libellé', async ({ page }) => {
  test.setTimeout(90_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);
  await page.goto('/tableau-de-bord');
  const aClasser = page.locator('[data-widget="a-classer"]');
  await expect(aClasser.locator('[data-testid^="widget-valider-"]')).toBeVisible({ timeout: 20_000 });

  // Même défaut que celui mesuré dans le volet d'À traiter (passe 5), mais dans le widget : la règle
  // générale `.widget-champs label { display: grid }` empilait la case et son libellé, et la case
  // prenait la largeur d'un champ texte. On mesure la géométrie réelle, pas un balisage.
  await aClasser.locator('[data-testid^="widget-exceptions-"]').click();
  for (const prefixe of ['widget-sans-date-', 'widget-emetteur-inconnu-']) {
    const boite = aClasser.locator(`[data-testid^="${prefixe}"]`).first();
    await expect(boite).toBeVisible();
    const g = await boite.evaluate((el) => {
      const caseRect = el.getBoundingClientRect();
      const libelle = el.parentElement?.querySelector('.form-check-label');
      const libelleRect = libelle?.getBoundingClientRect() ?? null;
      const widgetRect = el.closest('[data-widget="a-classer"]')!.getBoundingClientRect();
      return {
        largeur: caseRect.width,
        hauteur: caseRect.height,
        caseHaut: caseRect.top,
        caseBas: caseRect.bottom,
        caseDroite: caseRect.right,
        libelleGauche: libelleRect?.left ?? -1,
        libelleDroite: libelleRect?.right ?? -1,
        libelleHaut: libelleRect?.top ?? 0,
        libelleBas: libelleRect?.bottom ?? 0,
        widgetDroite: widgetRect.right,
      };
    });

    expect(g.largeur, `${prefixe} : la case garde la taille d'une case`).toBeLessThanOrEqual(24);
    expect(g.hauteur, `${prefixe} : la case garde la taille d'une case`).toBeLessThanOrEqual(24);
    // Le libellé est À DROITE de la case et sur sa ligne : les deux rectangles se chevauchent en
    // hauteur, et le libellé commence après le bord droit de la case.
    expect(g.libelleGauche, `${prefixe} : libellé à droite de la case`)
      .toBeGreaterThanOrEqual(g.caseDroite - 1);
    const memeLigne = g.libelleHaut < g.caseBas && g.libelleBas > g.caseHaut;
    expect(memeLigne, `${prefixe} : libellé sur la même ligne que la case`).toBe(true);
    expect(g.libelleDroite, `${prefixe} : libellé dans le widget`).toBeLessThanOrEqual(g.widgetDroite);
  }

  expect(erreurs).toEqual([]);
});



test('Mon espace garde sept récents, réordonne les favoris et conserve le retrait', async ({ page }) => {
  await connecter(page);
  await page.goto('/favoris');
  await expect(page.locator('[data-widget="recents"] .widget-vignette')).toHaveCount(7);
  await expect(page.locator('[data-widget="favoris"]')).toContainText('glisser pour réordonner');
  const lignes = page.locator('.widget-favoris-ligne');
  const second = await lignes.nth(1).getAttribute('data-testid');
  await lignes.nth(1).focus();
  await page.keyboard.press('Alt+ArrowUp');
  await expect(lignes.first()).toHaveAttribute('data-testid', second!);
  await page.reload();
  await expect(lignes.first()).toHaveAttribute('data-testid', second!);
  const deplace = await lignes.nth(1).getAttribute('data-testid');
  const transfert = await page.evaluateHandle(() => new DataTransfer());
  await lignes.nth(1).dispatchEvent('dragstart', { dataTransfer: transfert });
  await lignes.first().dispatchEvent('dragover', { dataTransfer: transfert });
  await lignes.first().dispatchEvent('drop', { dataTransfer: transfert });
  await page.reload();
  await expect(lignes.first()).toHaveAttribute('data-testid', deplace!);
  await expect(page.locator('[data-widget="vues-enregistrees"]')).toContainText('Type = Contrat');
  const visible = await page.locator('.widget-tete .widget-tout-voir').evaluateAll((liens) => liens.filter((a) => a.getBoundingClientRect().width > 0).length);
  expect(visible).toBe(0);
});

test('Passer sélectionne une autre pièce sans écrire dans le fonds', async ({ page }) => {
  await connecter(page);
  await page.goto('/tableau-de-bord');
  const widget = page.locator('[data-widget="a-classer"]');
  const avant = await widget.locator('.widget-ligne[aria-current="true"]').getAttribute('data-doc');
  const ecritures: string[] = [];
  page.on('request', (r) => { if (r.method() === 'POST') ecritures.push(r.url()); });
  await widget.locator('[data-widget-passer]').click();
  await expect(widget.locator('.widget-ligne[aria-current="true"]')).not.toHaveAttribute('data-doc', avant!);
  await expect(widget.locator('[name="emetteur"]')).toBeVisible();
  expect(ecritures).toEqual([]);
});
