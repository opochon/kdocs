import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter } from './connexion';

/**
 * Lot v5-chirurgie-1 — trois corrections ciblées demandées par Olivier (07.12.2026).
 *
 * 1. Le menu « Sources distantes » ouvre bien /sources-distantes, avec l'entrée du rail
 *    marquée comme courante et le titre de l'écran.
 * 2. L'aperçu central d'« À traiter » et de la fiche remplit la largeur utile de la zone
 *    (ajustement à la largeur par défaut), sans la page de ~300 px centrée dans du vide.
 * 3. La recherche montre une vignette réelle (ou l'icône du type), propose le même choix
 *    Liste / Vignettes que Documents, et un volet d'aperçu qui affiche la page entière
 *    ajustée à sa largeur, avec défilement.
 *
 * Le corpus est synthétique et la base est `gedv2_test` (voir tests/e2e/README.md).
 */

const base = `http://127.0.0.1:${process.env.GED_PORT_TESTS ?? 8871}`;

test.beforeAll(() => {
  const env = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };
  execFileSync('php', ['tests/e2e/preparer-recherche.php'], { cwd: process.cwd(), env });
  execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { cwd: process.cwd(), env });
});

async function connecterMesure(page: Page): Promise<void> {
  await page.goto(`${base}/connexion`);
  await page.getByTestId('identifiant-connexion').fill('mesure-ecrans@gedv2.test');
  await page.getByTestId('mot-de-passe-connexion').fill('MotDePasse-Test-2026!');
  await page.getByTestId('action-connexion').click();
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 15_000 });
  await page.waitForLoadState('load');
}

test('Sources distantes : le menu ouvre l’écran, jamais Application', async ({ browser }) => {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1600, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  try {
    await connecterMesure(page);
    await page.goto(`${base}/application`);
    const details = page.locator('nav.rail details.rail-admin').first();
    const ouvert = await details.evaluate((n) => (n as HTMLDetailsElement).open).catch(() => false);
    if (!ouvert) await page.getByTestId('menu-administration').click();

    await page.getByTestId('menu-sources-distantes').click();
    await expect(page).toHaveURL(/\/sources-distantes$/, { timeout: 15_000 });
    await expect(page.locator('[data-testid="ecran-sources-distantes"] h1')).toHaveText('Sources distantes');
    // L'entrée courante est celle de Sources distantes, jamais Application.
    await expect(page.getByTestId('menu-sources-distantes')).toHaveAttribute('aria-current', 'page');
    await expect(page.getByTestId('menu-application')).not.toHaveAttribute('aria-current', 'page');
    // Jamais de redirection muette : soit une source est listée, soit l'écran DIT qu'il n'y en a
    // aucune et propose d'en ajouter une.
    const liste = page.getByTestId('sources-liste');
    await expect(liste).toBeVisible();
    const vide = page.getByTestId('sources-vide');
    if (await vide.count() > 0) {
      await expect(vide).toContainText('Aucune source connectée');
    } else {
      await expect(liste).toContainText('Sources connectées');
    }
    await expect(page.getByTestId('sources-connecter')).toBeVisible();
  } finally {
    await contexte.close();
  }
});

test('À traiter : la page d’aperçu remplit la largeur de la zone', async ({ page }) => {
  await connecter(page);
  await page.goto('/a-traiter');
  await page.waitForSelector('[data-testid="visionneuse-canvas-1"][data-rendu="1"]', { state: 'visible', timeout: 30_000 });

  const mesure = await page.evaluate(() => {
    const canvas = document.querySelector('[data-testid="visionneuse-canvas-1"]');
    const racine = canvas?.closest('[data-visionneuse]');
    if (!(racine instanceof HTMLElement) || !(canvas instanceof HTMLCanvasElement)) return null;
    // La « zone d'aperçu » est l'aire centrale réelle : on remonte les enveloppes qui
    // n'occupent que la largeur intrinsèque de la page (celle qui causait le vide).
    let zone: HTMLElement | null = racine.parentElement;
    while (zone && zone.getBoundingClientRect().width < 500) zone = zone.parentElement;
    if (!zone) return null;
    return { zone: zone.getBoundingClientRect().width, page: canvas.getBoundingClientRect().width };
  });
  expect(mesure, 'zone et page mesurables').not.toBeNull();
  expect(mesure!.page / mesure!.zone, 'page ≥ 85 % de la zone d’aperçu').toBeGreaterThanOrEqual(0.85);
});

test('Fiche : la page d’aperçu remplit la largeur de la zone', async ({ page }) => {
  await connecter(page);
  // 1920 : la zone centrale dépasse l'ancien plafond de 860 px ; la page doit suivre.
  await page.setViewportSize({ width: 1920, height: 900 });
  await page.goto('/documents/204');
  await page.waitForSelector('[data-testid="visionneuse-canvas-1"][data-rendu="1"]', { state: 'visible', timeout: 30_000 });

  const mesure = await page.evaluate(() => {
    const canvas = document.querySelector('[data-testid="visionneuse-canvas-1"]');
    const racine = canvas?.closest('[data-visionneuse]');
    if (!(racine instanceof HTMLElement) || !(canvas instanceof HTMLCanvasElement)) return null;
    const zone = racine.parentElement;
    if (!zone) return null;
    return { zone: zone.getBoundingClientRect().width, page: canvas.getBoundingClientRect().width };
  });
  expect(mesure, 'zone et page mesurables').not.toBeNull();
  expect(mesure!.page / mesure!.zone, 'page ≥ 85 % de la zone d’aperçu').toBeGreaterThanOrEqual(0.85);
});

test('Recherche : chaque résultat montre une vignette réelle ou l’icône du type', async ({ page }) => {
  await connecter(page);
  await page.goto('/recherche?q=facture');

  await expect(page.locator('[data-testid^="resultat-media-"]').first()).toBeVisible({ timeout: 15_000 });
  // Le corpus porte des pièces avec vignette et d'autres sans : les deux chemins sont exercés.
  await expect(page.locator('img[data-testid^="resultat-vignette-"]').first()).toBeVisible();
  await expect(page.locator('[data-testid^="resultat-icone-"]').first()).toBeVisible();

  const couples = await page.evaluate(() => {
    const lignes = [...document.querySelectorAll('[data-testid^="resultat-"]')]
      .filter((el) => /^resultat-\d+$/.test(el.getAttribute('data-testid') || ''));
    return lignes.map((ligne) => {
      const id = (ligne.getAttribute('data-testid') || '').replace('resultat-', '');
      return {
        id,
        vignette: Boolean(ligne.querySelector(`[data-testid="resultat-vignette-${id}"]`)),
        icone: Boolean(ligne.querySelector(`[data-testid="resultat-icone-${id}"]`)),
      };
    });
  });
  expect(couples.length).toBeGreaterThan(0);
  for (const { id, vignette, icone } of couples) {
    expect(vignette || icone, `résultat ${id} : une vignette ou une icône, jamais un rectangle vide`).toBe(true);
  }
});

test('Recherche : Liste / Vignettes comme Documents, choix mémorisé', async ({ page }) => {
  await connecter(page);
  await page.goto('/recherche?q=facture');

  const resultats = page.getByTestId('recherche-resultats');
  await expect(resultats).toHaveAttribute('data-affichage', 'liste');

  await page.getByTestId('recherche-vue-vignettes').click();
  await expect(resultats).toHaveAttribute('data-affichage', 'vignettes');
  expect(await resultats.evaluate((el) => getComputedStyle(el).display)).toBe('grid');

  // Le choix survit au rechargement (paramètre d'URL et mémoire du navigateur).
  await page.reload();
  await expect(page.getByTestId('recherche-resultats')).toHaveAttribute('data-affichage', 'vignettes');

  await page.getByTestId('recherche-vue-liste').click();
  await expect(page.getByTestId('recherche-resultats')).toHaveAttribute('data-affichage', 'liste');
});

test('Recherche : le volet d’aperçu montre la page entière, ajustée et défilante', async ({ page }) => {
  await connecter(page);
  // « CM-2026-04 » place le PDF de 3 pages du corpus (204) en PREMIER résultat.
  await page.goto('/recherche?q=CM-2026-04');
  // Le document 204 porte 3 pages : la dernière rendue prouve le défilement vertical.
  await page.waitForSelector('[data-testid="recherche-apercu"] [data-testid="visionneuse-canvas-3"][data-rendu="1"]',
    { state: 'visible', timeout: 30_000 });

  const mesure = await page.evaluate(() => {
    const volet = document.querySelector('[data-testid="recherche-apercu"]');
    const zone = volet?.querySelector('[data-testid="visionneuse-pages"]');
    const canvas = volet?.querySelector('[data-testid="visionneuse-canvas-1"]');
    if (!(zone instanceof HTMLElement) || !(canvas instanceof HTMLCanvasElement)) return null;
    const style = getComputedStyle(zone);
    return {
      zone: zone.clientWidth,
      page: canvas.getBoundingClientRect().width,
      overflowY: style.overflowY,
      defilant: zone.scrollHeight > zone.clientHeight,
    };
  });
  expect(mesure, 'volet et page mesurables').not.toBeNull();
  expect(mesure!.page / mesure!.zone, 'page ajustée à la largeur du volet').toBeGreaterThanOrEqual(0.85);
  expect(['auto', 'scroll'], 'le volet défile verticalement').toContain(mesure!.overflowY);
  expect(mesure!.defilant, 'les pages suivantes se lisent en défilant').toBe(true);
});
