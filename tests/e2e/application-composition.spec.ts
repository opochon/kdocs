import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter } from './connexion';

/**
 * Lot ui-application (passe 4) : la navigation secondaire de /application est un SOMMAIRE d'onglets.
 * Chaque onglet doit donc mener à une section réelle de la page (aucune ancre morte) et l'onglet de la
 * section en cours de lecture doit être allumé — sinon la barre d'onglets n'est qu'une liste de liens
 * qui ne dit jamais où l'on est.
 */

const RACINE = process.cwd();
const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };

test.beforeAll(() => {
  execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { cwd: RACINE, env: ENV });
});

test.afterAll(() => {
  execFileSync('php', ['tests/e2e/nettoyer-ecrans.php'], { cwd: RACINE, env: ENV });
});

async function ouvrirApplication(page: Page): Promise<void> {
  await connecter(page);
  await page.goto('/application?classique=1');
  await expect(page.getByTestId('ecran-application')).toBeVisible({ timeout: 15_000 });
}

test('chaque onglet de section mene a une section reelle de la page', async ({ page }) => {
  test.setTimeout(60_000);
  await ouvrirApplication(page);

  const onglets = page.locator('[data-testid^="section-"]');
  const nombre = await onglets.count();
  // Lot v5-admin : la navigation secondaire verticale de la maquette compte 8 sections.
  expect(nombre).toBe(8);

  for (let i = 0; i < nombre; i++) {
    const onglet = onglets.nth(i);
    const href = await onglet.getAttribute('href');
    expect(href, `onglet ${i + 1} : une ancre de section de CETTE page`).toMatch(/^#s-[0-9]+$/);
    // L'ancre existe une seule fois sur la page : le clic mène quelque part.
    await expect(page.locator(`#${href!.slice(1)}`), `section ${href}`).toHaveCount(1);
  }
});

test('l’onglet de la section lue est le seul allume et suit le defilement', async ({ page }) => {
  test.setTimeout(60_000);
  await ouvrirApplication(page);

  const actifs = page.locator('[data-testid^="section-"].active');
  await expect(actifs).toHaveCount(1);
  await expect(page.getByTestId('section-1')).toHaveClass(/active/);
  await expect(page.getByTestId('section-1')).toHaveAttribute('aria-current', 'true');

  await page.getByTestId('section-5').click();
  await expect(page).toHaveURL(/#s-5$/);
  await expect(page.getByTestId('section-5')).toHaveClass(/active/);
  await expect(page.getByTestId('section-1')).not.toHaveClass(/active/);
  await expect(actifs).toHaveCount(1);
});

test('l’etat et version montre les cartes de statut et les taches planifiees avec Lancer', async ({ page }) => {
  test.setTimeout(60_000);
  await ouvrirApplication(page);

  // Six cartes de statut réelles, et le build rcN_AAMMJJ_HHMM vit ici.
  await expect(page.locator('.application-etat-carte')).toHaveCount(6);
  await expect(page.getByTestId('application-build')).toHaveText(/^[a-z0-9]+_\d{6}_\d{4}$/);

  // Les tâches planifiées ont leur bouton « Lancer » actionnable.
  await expect(page.getByTestId('application-taches')).toBeVisible();
  await expect(page.locator('[data-testid^="tache-planifiee-"]')).toHaveCount(5);
  const lancer = page.getByTestId('tache-lancer-1');
  await expect(lancer).toBeEnabled();
  await expect(lancer).toHaveText('Lancer');
});

test('l’ecran reglages rappelle la section en sous-titre, pas en pastille de commande', async ({ page }) => {
  test.setTimeout(60_000);
  await connecter(page);
  await page.goto('/reglages/notifications?classique=1');
  await expect(page.getByTestId('ecran-reglages')).toBeVisible({ timeout: 15_000 });

  // La section courante est rappelée en gris dans le sous-titre (R1 : titre + phrase courte), pas comme un
  // troisième bouton de la barre de commandes à côté de Comptes et Groupes.
  const section = page.getByTestId('reglage-section');
  await expect(section).toHaveText('Notifications');
  await expect(section).toHaveClass(/text-body-secondary/);
  await expect(page.locator('.page-tete .titre [data-testid="reglage-section"]')).toHaveCount(1);
  await expect(page.locator('.page-tete .actions [data-testid="reglage-section"]')).toHaveCount(0);

  // Un seul onglet actif, celui de la section lue.
  await expect(page.locator('.nav-tabs .nav-link.active')).toHaveCount(1);
  await expect(page.getByTestId('reglage-onglet-notifications')).toHaveClass(/active/);
  await expect(page.getByTestId('reglage-onglet-notifications')).toHaveAttribute('aria-current', 'page');
});
