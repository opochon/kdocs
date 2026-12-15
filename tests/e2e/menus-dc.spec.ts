import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync, rmSync, writeFileSync } from 'node:fs';
import path from 'node:path';

/**
 * Lot dc-menus (captures Olivier du 15.12) :
 *   1. Application : les sections sont des zones repliables ; un clic du menu ouvre la zone
 *      et la met en vue SANS déplacer la fenêtre (seul le panneau de droite défile), l'état
 *      ouvert/fermé est mémorisé et l'ancre #stockage ouvre la zone au chargement ;
 *   2. Dépôt rapide : chaque entrée tient sur une ligne (hauteur <= 40 px), icône + libellé,
 *      « Importer un dossier » importe un dossier de deux fichiers en sous-dossier en gardant
 *      l'arborescence, et aucun menu ne propose « depuis un modèle ».
 *
 * Base gedv2_test uniquement ; corpus synthétique partagé `tests/corpus/apercu/documents`.
 */

interface Amorce {
  jeton: string;
  compte: string;
  mot_de_passe: string;
  dossier_autorise: string;
}

const RACINE = process.cwd();
const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };
const RACINE_DOSSIER = path.join(RACINE, 'var', 'e2e-menus-dc');
const CAPTURES = process.env.GED_CAPTURES_DC || '';
let amorce: Amorce;
let dossierImporte = '';

test.beforeAll(() => {
  test.setTimeout(600_000);
  const sortie = execFileSync('php', ['tests/e2e/preparer-depot-partout.php'], {
    cwd: RACINE, env: ENV, stdio: ['ignore', 'pipe', 'pipe'], timeout: 300_000,
  }).toString().trim().split('\n').pop() ?? '';
  amorce = JSON.parse(sortie) as Amorce;
});

test.afterAll(() => {
  rmSync(RACINE_DOSSIER, { recursive: true, force: true });
  if (dossierImporte !== '') rmSync(dossierImporte, { recursive: true, force: true });
  try {
    execFileSync('php', ['tests/e2e/preparer-depot-partout.php', '--nettoyer'], {
      cwd: RACINE, env: ENV, stdio: 'ignore', timeout: 60_000,
    });
  } catch {
    // Nettoyage du corpus synthétique : un échec ne change pas le verdict des parcours.
  }
});

async function connecterCompte(page: Page): Promise<void> {
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(amorce.compte);
  await page.getByTestId('mot-de-passe-connexion').fill(amorce.mot_de_passe);
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 15_000 });
  await page.waitForLoadState('load');
}

test.beforeEach(async ({ page }) => {
  await connecterCompte(page);
});

async function capturer(page: Page, nom: string): Promise<void> {
  if (CAPTURES === '') return;
  mkdirSync(CAPTURES, { recursive: true });
  await page.screenshot({ path: path.join(CAPTURES, nom) });
}

async function documentsDuDossier(page: Page, dossier: string): Promise<Array<{ id: number; titre: string; chemin: string }>> {
  return page.evaluate(async (dossierCible) => {
    const reponse = await fetch(
      `/explorateur/liste?dossier=${encodeURIComponent(dossierCible)}&direct=0&limite=200`,
      { credentials: 'same-origin', headers: { Accept: 'application/json' } },
    );
    const donnees = await reponse.json();
    return Array.isArray(donnees.documents) ? donnees.documents : [];
  }, dossier);
}

test('Application : le menu ouvre la zone sans défiler la fenêtre, l’état est mémorisé, #stockage ouvre la zone', async ({ page }) => {
  test.setTimeout(60_000);
  await page.goto('/application');
  await expect(page.getByTestId('ecran-application')).toBeVisible({ timeout: 15_000 });

  // Huit zones repliables ; seule « État et version » est ouverte par défaut.
  await expect(page.locator('details.kg-app-groupe')).toHaveCount(8);
  await expect(page.locator('#s-1')).toHaveAttribute('open', '');
  for (let i = 2; i <= 8; i++) {
    await expect.poll(() => page.locator(`#s-${i}`).evaluate((el) => (el as HTMLDetailsElement).open)).toBe(false);
  }

  // Le panneau de droite est le seul conteneur défilant : la fenêtre reste à 0.
  await page.evaluate(() => {
    const panneau = document.querySelector('[data-panneau-sections]') as HTMLElement;
    panneau.scrollTop = panneau.scrollHeight;
  });
  const defilementAvant = await page.evaluate(() => window.scrollY);
  expect(defilementAvant).toBe(0);
  await expect(page.getByTestId('section-3')).toBeVisible();

  await page.getByTestId('section-3').click();
  await expect(page).toHaveURL(/\/application#s-3$/);
  await expect.poll(() => page.locator('#s-3').evaluate((el) => (el as HTMLDetailsElement).open)).toBe(true);
  expect(await page.evaluate(() => window.scrollY), 'la fenêtre ne doit pas défiler').toBe(defilementAvant);
  await expect(page.getByTestId('section-3')).toBeVisible();
  // La zone ouverte est réellement amenée dans le panneau de droite.
  const vue = await page.evaluate(() => {
    const panneau = document.querySelector('[data-panneau-sections]') as HTMLElement;
    const zone = document.querySelector('#s-3') as HTMLElement;
    const p = panneau.getBoundingClientRect();
    const z = zone.getBoundingClientRect();
    return { dansPanneau: z.top >= p.top - 1 && z.top < p.bottom, panneauAdefile: panneau.scrollTop >= 0 };
  });
  expect(vue.dansPanneau).toBe(true);
  expect(vue.panneauAdefile).toBe(true);

  // L'état ouvert est mémorisé dans localStorage (protégé par try/catch dans le script).
  const memoire = await page.evaluate(() => localStorage.getItem('ged-application-sections'));
  expect(JSON.parse(memoire || '{}')['s-3']).toBe(true);
  await page.goto('/application');
  await expect.poll(() => page.locator('#s-3').evaluate((el) => (el as HTMLDetailsElement).open)).toBe(true);

  // Une zone se replie par son titre, et l'état fermé est mémorisé aussi.
  await page.locator('#s-2 > summary').click();
  await expect.poll(() => page.locator('#s-2').evaluate((el) => (el as HTMLDetailsElement).open)).toBe(true);
  await page.locator('#s-2 > summary').click();
  await expect.poll(() => page.locator('#s-2').evaluate((el) => (el as HTMLDetailsElement).open)).toBe(false);
  await page.goto('/application');
  await expect.poll(() => page.locator('#s-2').evaluate((el) => (el as HTMLDetailsElement).open)).toBe(false);
  await expect.poll(() => page.locator('#s-1').evaluate((el) => (el as HTMLDetailsElement).open)).toBe(true);

  // Ancre nommée (#stockage) : la zone correspondante est ouverte au chargement.
  await page.goto('/application#stockage');
  await expect.poll(() => page.locator('#s-3').evaluate((el) => (el as HTMLDetailsElement).open)).toBe(true);
  expect(await page.evaluate(() => window.scrollY)).toBe(0);
  await capturer(page, 'menus-application.png');
});

test('Dépôt rapide : entrées sur une ligne, icône + libellé, aucun lien « depuis un modèle »', async ({ page }) => {
  test.setTimeout(60_000);
  await page.goto('/a-traiter');
  await page.getByTestId('depot-global-nouveau').click();
  const menu = page.locator('.kg-menu--depot .kg-menu__liste');
  await expect(menu).toBeVisible();
  await capturer(page, 'menus-depot-rapide.png');

  const attendues = [
    { testid: 'depot-global-fichiers', libelle: 'Importer des fichiers', icone: 'deposer' },
    { testid: 'depot-global-dossier', libelle: 'Importer un dossier', icone: 'dossier' },
    { testid: 'cadre-nouveau-dossier', libelle: 'Nouveau dossier', icone: 'dossier' },
  ];
  const entrees = menu.locator('.kg-menu__entree');
  await expect(entrees).toHaveCount(attendues.length);
  for (const [index, attendue] of attendues.entries()) {
    const entree = entrees.nth(index);
    await expect(entree).toHaveAttribute('data-testid', attendue.testid);
    await expect(entree).toHaveAttribute('data-icone', attendue.icone);
    await expect(entree).toHaveText(attendue.libelle);
    const mesures = await entree.evaluate((el) => {
      const boite = el.getBoundingClientRect();
      return {
        hauteur: boite.height,
        largeur: boite.width,
        debordement: el.scrollWidth - el.clientWidth,
        blanc: getComputedStyle(el).whiteSpace,
      };
    });
    expect(mesures.hauteur, `${attendue.libelle} tient sur une ligne`).toBeLessThanOrEqual(40);
    expect(mesures.debordement, `${attendue.libelle} n’est pas coupé`).toBeLessThanOrEqual(1);
    expect(mesures.blanc).toBe('nowrap');
  }
  await expect(page.getByTestId('depot-global-modele')).toHaveCount(0);
  await expect(page.locator('a[href="/modeles"]')).toHaveCount(0);

  // Hors Documents, « Nouveau dossier » demande où créer (champ parent visible).
  await page.getByTestId('cadre-nouveau-dossier').click();
  const dialogue = page.getByTestId('dossier-dialogue');
  await expect(dialogue).toBeVisible();
  await expect(dialogue.getByTestId('dossier-parent')).toBeVisible();
  await expect(dialogue.getByTestId('dossier-nom')).toBeVisible();
  await dialogue.getByTestId('dossier-annuler').click();
  await expect(dialogue).toHaveCount(0);
});

test('Dépôt rapide : « Importer un dossier » conserve l’arborescence de deux fichiers en sous-dossier', async ({ page }) => {
  test.setTimeout(120_000);
  dossierImporte = path.join(RACINE_DOSSIER, `Dossier ${amorce.jeton}`);
  const sousDossier = path.join(dossierImporte, 'Sous dossier');
  rmSync(dossierImporte, { recursive: true, force: true });
  mkdirSync(sousDossier, { recursive: true });
  const premier = `Piece A ${amorce.jeton}.pdf`;
  const second = `Piece B ${amorce.jeton}.pdf`;
  writeFileSync(path.join(sousDossier, premier), `%PDF-1.4\n% premier fichier synthetique ${amorce.jeton}\n%%EOF\n`);
  writeFileSync(path.join(sousDossier, second), `%PDF-1.4\n% second fichier synthetique ${amorce.jeton}\n%%EOF\n`);

  await page.goto(`/documents?dossier=${encodeURIComponent(amorce.dossier_autorise)}`);
  await expect(page.getByTestId('explorateur-liste')).toBeVisible({ timeout: 15_000 });

  // Dans Documents, « Nouveau dossier » vise le dossier courant (pas de champ parent).
  await page.getByTestId('depot-global-nouveau').click();
  await page.getByTestId('cadre-nouveau-dossier').click();
  const dialogue = page.getByTestId('dossier-dialogue');
  await expect(dialogue).toBeVisible();
  await expect(dialogue.getByTestId('dossier-parent')).toBeHidden();
  await dialogue.getByTestId('dossier-annuler').click();
  await expect(dialogue).toHaveCount(0);

  // L'entrée distincte « Importer un dossier » ouvre le sélecteur webkitdirectory.
  await page.getByTestId('depot-global-nouveau').click();
  const [selecteur] = await Promise.all([
    page.waitForEvent('filechooser'),
    page.getByTestId('depot-global-dossier').click(),
  ]);
  await selecteur.setFiles(dossierImporte);

  await expect(page.locator('[data-testid="depot-envoi"][data-statut="recu"]').first()).toBeVisible({ timeout: 30_000 });
  await expect(page.getByTestId('bilan-import')).toBeVisible({ timeout: 30_000 });
  await capturer(page, 'menus-import-dossier.png');

  const documents = await documentsDuDossier(page, amorce.dossier_autorise);
  const titres = documents.map((d) => d.titre);
  expect(titres, 'les deux fichiers du dossier sont importés').toEqual(
    expect.arrayContaining([premier.replace(/\.pdf$/i, ''), second.replace(/\.pdf$/i, '')]),
  );
  const nomRacine = path.basename(dossierImporte).replace(/\s+/g, '_');
  for (const document of documents.filter((d) => titres.includes(d.titre)
    && (d.titre === premier.replace(/\.pdf$/i, '') || d.titre === second.replace(/\.pdf$/i, '')))) {
    expect(document.chemin, 'le sous-dossier relatif est conservé').toContain(`/${nomRacine}/Sous_dossier/`);
    expect(document.chemin.startsWith(`${amorce.dossier_autorise}/`)).toBe(true);
  }
});
