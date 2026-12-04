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

test('recherche : le résultat suivant est préchargé et s’affiche en moins de 400 ms', async ({ page }) => {
  await page.goto('/recherche?q=facture');
  // Ordre du moteur pour « facture » : 208 (image), 206 (image), 201 (PDF). On part de 206 pour
  // mesurer l'ouverture du PDF suivant 201, celui que PDF.js lit à l'avance.
  await page.getByTestId('resultat-206').locator('[data-lien-principal]').click();
  await expect(page).toHaveURL(/doc=206/);
  await expect(page.getByTestId('apercu')).toHaveAttribute('data-categorie', 'image');
  await expect(page.getByTestId('resultat-201')).toBeVisible();

  // Le préchargement du PDF suivant est TERMINÉ avant la mesure : c'est le scénario visé (l'utilisateur
  // a lu la pièce courante le temps que le voisin se prépare), et cela rend la mesure déterministe.
  await expect.poll(
    () => page.evaluate(async () => {
      const api = (window as unknown as { gedListeApercu?: { apercuPret?: () => Promise<boolean> } }).gedListeApercu;
      return api?.apercuPret ? await api.apercuPret() : false;
    }),
    { message: 'le PDF du résultat suivant est préchargé avant la mesure', timeout: 5_000 },
  ).toBe(true);

  // Départ à la frappe, arrivée au canevas du document 201 réellement peint (mesure dans la page).
  await page.evaluate(() => {
    const w = window as unknown as { __debut?: number; __affiche?: number };
    w.__debut = 0;
    w.__affiche = 0;
    document.addEventListener('keydown', () => { w.__debut = performance.now(); }, { capture: true, once: true });
    const cible = document.querySelector('[data-liste-apercu]');
    if (!cible) return;
    const observateur = new MutationObserver(() => {
      const canevas = document.querySelector('[data-testid="apercu"][data-src*="/documents/201/"] canvas');
      if (canevas && canevas.getBoundingClientRect().width > 0 && !w.__affiche) {
        w.__affiche = performance.now();
        observateur.disconnect();
      }
    });
    observateur.observe(cible, { childList: true, subtree: true });
  });
  await page.keyboard.press('ArrowDown');
  await page.waitForFunction(
    () => ((window as unknown as { __affiche?: number }).__affiche ?? 0) > 0,
    undefined,
    { timeout: 5_000 },
  );
  const mesure = await page.evaluate(() => {
    const w = window as unknown as { __debut?: number; __affiche?: number };
    return Math.round((w.__affiche ?? 0) - (w.__debut ?? 0));
  });

  await expect(page).toHaveURL(/doc=201/);
  await expect(page.getByTestId('apercu')).toHaveAttribute('data-src', /\/documents\/201\/apercu\/fichier/);
  test.info().annotations.push({
    type: 'budget',
    description: `résultat suivant (PDF préchargé) : ${mesure} ms (< 400)`,
  });
  expect(mesure, 'le résultat suivant s’affiche en moins de 400 ms').toBeLessThan(400);
});

test('recherche : « occurrence suivante » saute à la page qui contient le terme', async ({ page }) => {
  // Le contrat de test fait 3 pages ; « Document fictif » est répété sur chaque page. Le terme
  // arrive par l'URL, comme depuis la recherche, et PDF.js se place sur la première page qui le porte.
  await page.goto('/recherche?q=Document&doc=204');
  await expect(page.getByTestId('apercu')).toHaveAttribute('data-categorie', 'pdf');
  await expect(page.getByTestId('apercu-pdf-page')).toContainText('Page 1 / 3');
  await expect(page.locator('[data-testid="apercu-pdf-texte"] .bg-warning').first()).toBeVisible();

  await page.getByTestId('apercu-pdf-occurrence').click();

  await expect(page.getByTestId('apercu-pdf-page')).toContainText('Page 2 / 3');
  await expect(page.locator('[data-testid="apercu-pdf-texte"] .bg-warning').first()).toBeVisible();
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
