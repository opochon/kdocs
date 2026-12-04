import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter } from './connexion';

/**
 * Porte F5 du lot V2-05b — l'écran /recherche est branché sur les VRAIS documents du fonds (corpus
 * synthétique d'aperçu, STORAGE_ROOT des tests) : le terme est surligné, les filtres restreignent la
 * liste, une absence se dit, jamais une liste vide muette. Aucune donnée réelle.
 *
 * PERF-1 : l'index plein texte est bâti HORS requête par le job `tools/indexer-recherche.php` (comme le
 * planificateur en production) ; l'écran ne le synchronise plus jamais lui-même.
 */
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

test('recherche : les documents du fonds remontent, terme surligné, 0 erreur', async ({ page }) => {
  const erreurs = surveillerConsole(page);
  const rep = await page.goto('/recherche?q=maintenance');

  expect(rep?.status()).toBe(200);
  await expect(page.getByTestId('resultat-204')).toBeVisible();
  await expect(page.getByTestId('resultat-204').locator('mark').first()).toHaveText(/maintenance/i);
  await expect(page.getByTestId('recherche-compte')).toContainText('résultat');
  expect(erreurs, 'aucune erreur console').toEqual([]);
});

test('recherche : la sélection affiche l’aperçu et surligne le terme sans quitter la liste', async ({ page }) => {
  const erreurs = surveillerConsole(page);
  await page.goto('/recherche?q=maintenance');
  await page.evaluate(() => { (window as unknown as { __sansRechargement: number }).__sansRechargement = 1; });

  // Le TITRE du résultat (lien principal) est le geste naturel : il doit ouvrir l'aperçu sans
  // changer de page, et non naviguer vers /documents/{id}.
  await page.getByTestId('resultat-204').locator('[data-lien-principal]').click();

  // URL mise à jour par pushState (on reste sur /recherche), aperçu PDF.js rendu dans le volet
  // central, propriétés à droite.
  await expect(page).toHaveURL(/\/recherche\?.*doc=204/);
  await expect(page.getByTestId('apercu')).toBeVisible();
  await expect(page.getByTestId('apercu')).toHaveAttribute('data-categorie', 'pdf');
  await expect(page.getByTestId('details-recherche-titre')).toContainText('Contrat de maintenance');
  await expect(page.getByTestId('apercu-pdf-occurrence')).toBeVisible();
  await expect(page.locator('[data-testid="apercu-pdf-texte"] .bg-warning').first()).toBeVisible();
  expect(await page.evaluate(() => (window as unknown as { __sansRechargement?: number }).__sansRechargement)).toBe(1);
  expect(erreurs, 'aucune erreur console').toEqual([]);
});

test('recherche : le filtre type restreint la liste', async ({ page }) => {
  await page.goto('/recherche?q=facture&type=Facture');

  await expect(page.getByTestId('resultat-201')).toBeVisible();
  await expect(page.getByTestId('resultat-204')).toHaveCount(0);
});

test('recherche : une absence se nomme, jamais un écran muet', async ({ page }) => {
  await page.goto('/recherche?q=zzzintrouvable');

  await expect(page.getByTestId('recherche-vide')).toBeVisible();
  await expect(page.getByTestId('recherche-erreur')).toHaveCount(0);
});

test('recherche : le clic sur « Documents semblables » ouvre une vraie liste de semblables', async ({ page }) => {
  await page.goto('/recherche?q=facture');
  await expect(page.getByTestId('resultat-206')).toBeVisible();

  // Le lien de voisinage est visible SOUS l'extrait (parcours mobile V2-10e) : il n'est pas
  // enfermé dans le menu « … » et garde sa destination.
  const semblables = page.getByTestId('semblables-206');
  await expect(semblables).toBeVisible();
  await expect(semblables).toContainText('Documents semblables');
  await semblables.click();

  // L'URL de la liste, l'en-tête qui nomme le document source, et une liste SANS le document lui-même.
  await expect(page).toHaveURL(/\/recherche\?semblable=206/);
  await expect(page.getByTestId('recherche-semblables')).toBeVisible();
  await expect(page.getByTestId('recherche-semblables')).toContainText('Facture PS-2026-102');
  await expect(page.getByTestId('resultat-208')).toBeVisible();
  await expect(page.getByTestId('resultat-206')).toHaveCount(0);
});

// Le budget « écran < 1 s » vit dans `budget-recherche.spec.ts` (projet « budgets », serveur dédié) :
// mesuré dans la file du serveur mono-processus partagé par les workers, il tombait au hasard (PERF-2).
