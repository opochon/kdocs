import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';

/**
 * Point 6b — « Ouvrir par défaut », de bout en bout.
 *
 * Le bouton vit sur Accueil, Documents, À traiter et Recherche. Le choix est mémorisé PAR COMPTE
 * (préférences du fonds), et la connexion SUIVANTE ouvre directement cette page. Le parcours
 * vérifie les quatre pages, puis remet la préférence de repos (`a-traiter`) pour ne pas laisser
 * d'état aux autres parcours.
 *
 * Base gedv2_test, compte synthétique, aucune donnée réelle.
 */

const RACINE = process.cwd();
const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };

function preparer(): void {
  execFileSync('php', ['tests/e2e/preparer-page-ouverture.php'], { cwd: RACINE, env: ENV });
}

async function connecter(page: Page): Promise<void> {
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill('testeur@gedv2.test');
  await page.getByTestId('mot-de-passe-connexion').fill('MotDePasse-Test-2026!');
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await page.waitForLoadState('load');
}

/** Connexion neuve (cookies effacés) : c'est là que la page d'ouverture est appliquée. */
async function seConnecter(page: Page): Promise<void> {
  await page.context().clearCookies();
  await connecter(page);
}

test.beforeAll(preparer);
test.afterAll(preparer);

test('chaque écran mémorise SA page d’ouverture et la connexion suivante y conduit', async ({ page }) => {
  test.setTimeout(120_000);

  // Repos : un compte sans choix explicite arrive sur À traiter.
  await seConnecter(page);
  await expect(page).toHaveURL(/\/a-traiter$/);

  for (const [chemin, pageId, motif] of [
    ['/documents', 'documents', /\/documents$/],
    ['/recherche', 'recherche', /\/recherche$/],
    ['/tableau-de-bord', 'accueil', /\/tableau-de-bord$/],
  ] as const) {
    await page.goto(chemin);
    await expect(page.getByTestId('ouvrir-par-defaut')).toBeVisible();
    await page.getByTestId('ouvrir-par-defaut').click({ timeout: 10_000 });
    // Le geste reste sur l'écran courant et confirme le choix.
    await expect(page).toHaveURL(new RegExp(`page_defaut=${pageId}`));
    await expect(page.getByTestId('page-defaut-confirmee')).toBeVisible();

    await seConnecter(page);
    await expect(page).toHaveURL(motif, { timeout: 15_000 });
  }

  // Remise au repos par le MÊME geste : À traiter.
  await page.goto('/a-traiter');
  await page.getByTestId('ouvrir-par-defaut').click({ timeout: 10_000 });
  await expect(page).toHaveURL(/page_defaut=a-traiter/);
  await seConnecter(page);
  await expect(page).toHaveURL(/\/a-traiter$/);
});

test('l’accueil montre les listes personnelles puis À traiter en bloc compact', async ({ page }) => {
  test.setTimeout(90_000);
  await connecter(page);
  await page.goto('/tableau-de-bord');
  await expect(page.getByTestId('ecran-accueil')).toBeVisible();

  await expect(page.locator('[data-testid="accueil-derniers"] h2')).toHaveText('Vos derniers fichiers');
  await expect(page.locator('[data-testid="accueil-favoris-dossiers"] h2')).toHaveText('Dossiers favoris');
  await expect(page.locator('[data-testid="accueil-favoris-fichiers"] h2')).toHaveText('Fichiers favoris');
  const bloc = page.getByTestId('accueil-a-traiter');
  await expect(bloc.locator('h2')).toHaveText('À traiter');
  // Bloc COMPACT : au plus cinq lignes et un lien vers la file, jamais le formulaire de la page entière.
  expect(await bloc.locator('[data-testid^="accueil-document-"]').count()).toBeLessThanOrEqual(5);
  await expect(bloc.getByTestId('tb-tout-a-traiter')).toHaveAttribute('href', '/a-traiter');
  await expect(bloc.locator('form')).toHaveCount(0);
  await expect(page.getByTestId('ouvrir-par-defaut')).toBeVisible();
});
