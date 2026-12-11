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
  // Le volet de droite montre le document réellement trouvé, pas l'exemple figé de la maquette.
  const apercu = page.getByTestId('recherche-apercu-reel');
  await expect(apercu).toHaveAttribute('src', /\/documents\/\d+\/miniature/);
  await expect.poll(() => apercu.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth > 0)).toBe(true);
  await expect(page.getByTestId('recherche-compte')).toContainText('résultat');
  expect(erreurs, 'aucune erreur console').toEqual([]);
});

test('recherche : le filtre type restreint la liste', async ({ page }) => {
  await page.goto('/recherche?q=facture&type=Facture');

  await expect(page.getByTestId('resultat-201')).toBeVisible();
  await expect(page.getByTestId('resultat-204')).toHaveCount(0);
  await expect(page.getByTestId('filtre-type-actif')).toHaveText('Type : Facture ✕');
});

test('recherche : une absence se nomme, jamais un écran muet', async ({ page }) => {
  await page.goto('/recherche?q=zzzintrouvable');

  await expect(page.getByTestId('recherche-vide')).toBeVisible();
  // L'état vide appartient à la liste des résultats, pas au-dessus de l'en-tête commun.
  expect(await page.getByTestId('recherche-vide').evaluate((el) => Boolean(el.closest('main')))).toBe(true);
  // Le gabarit ne laisse pas sa puce figée « Type : Contrat » quand aucun type n'est filtré.
  await expect(page.locator('span.k-chip').filter({ hasText: /^Type :/ })).toHaveCount(0);
  await expect(page.getByTestId('recherche-erreur')).toHaveCount(0);
});

test('recherche : une requête vide propose une astuce dans la liste', async ({ page }) => {
  await page.goto('/recherche');

  const aide = page.getByTestId('recherche-aide');
  await expect(aide).toBeVisible();
  await expect(aide).toContainText('Astuce');
  expect(await aide.evaluate((el) => Boolean(el.closest('main')))).toBe(true);
  // En TÊTE de la liste : l'aide reste visible sans faire défiler tous les résultats.
  expect(await aide.evaluate((el) => el.parentElement?.firstElementChild === el)).toBe(true);
});

test('recherche : le clic sur « Documents semblables » ouvre une vraie liste de semblables', async ({ page }) => {
  await page.goto('/recherche?q=facture');
  await expect(page.getByTestId('resultat-206')).toBeVisible();

  // L'action est une action de ligne comme les autres : elle vit dans le menu « … » de la ligne.
  await page.getByTestId('menu-resultat-206').click();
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
  // Aucun filtre de recherche n'est proposé : il serait sans effet sur cette liste.
  await expect(page.getByTestId('filtres')).toHaveCount(0);
});

test('recherche : une source de semblables inconnue se dit introuvable, sans accuser la base', async ({ page }) => {
  await page.goto('/recherche?semblable=999999');

  const introuvable = page.getByTestId('semblables-introuvable');
  await expect(introuvable).toBeVisible();
  await expect(introuvable).toContainText('introuvable');
  expect(await introuvable.evaluate((el) => Boolean(el.closest('main')))).toBe(true);
  await expect(page.getByTestId('recherche-erreur')).toHaveCount(0);
  await expect(page.getByTestId('recherche-vide')).toHaveCount(0);
});

// Le budget « écran < 1 s » vit dans `budget-recherche.spec.ts` (projet « budgets », serveur dédié) :
// mesuré dans la file du serveur mono-processus partagé par les workers, il tombait au hasard (PERF-2).

test('recherche : l’en-tête suggère les documents réels et ouvre la fiche', async ({ page }) => {
  await page.goto('/documents');
  const champ = page.getByTestId('recherche-globale-champ');
  await champ.fill('maintenance');

  const liste = page.getByTestId('suggestions-globales');
  await expect(liste).toBeVisible();
  const premiere = liste.locator('[role="option"]').first();
  await expect(premiere).toContainText('Contrat de maintenance');
  // La suggestion ouvre le document réel, elle ne relance pas une page de résultats vide.
  await premiere.click();
  await expect(page).toHaveURL(/\/documents\/204$/);
});


test('recherche : liste compacte (miniature 56 × 76) et aperçu assez large pour être lu', async ({ page }) => {
  // 11.12 : en Liste, une miniature à sa taille réelle (~280 × 400) faisait d'un résultat un écran entier,
  // et l'aperçu figé à 380 px rendait la page illisible.
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/recherche?q=facture&affichage=liste');
  const liste = page.getByTestId('recherche-resultats');
  await expect(liste).toBeVisible();
  const media = liste.locator('.resultat-media').first();
  await expect(media).toBeVisible();
  const boite = await media.boundingBox();
  expect(boite?.height ?? 999, 'miniature de liste au format maquette').toBeLessThanOrEqual(80);
  expect(boite?.width ?? 999).toBeLessThanOrEqual(60);

  const apercu = page.getByTestId('recherche-apercu');
  const largeur = (await apercu.boundingBox())?.width ?? 0;
  expect(largeur, 'volet d’aperçu ≥ 40 % de 1440 px').toBeGreaterThanOrEqual(576);
  // Le titre du volet reste lisible (le chemin, long, ne l'écrase plus en « Fact… »).
  const titre = page.getByTestId('details-recherche-titre');
  expect((await titre.boundingBox())?.width ?? 0, 'titre du volet lisible').toBeGreaterThanOrEqual(120);
  // Les gestes du volet restent visibles (l'en-tête passe à la ligne au lieu de les couper).
  for (const testid of ['details-recherche-ouvrir', 'details-recherche-telecharger']) {
    const geste = page.getByTestId(testid);
    if (await geste.count() === 0) continue;
    const g = await geste.boundingBox();
    expect((g?.x ?? 0) + (g?.width ?? 0), `${testid} entièrement dans le volet`).toBeLessThanOrEqual(1440);
  }
});
