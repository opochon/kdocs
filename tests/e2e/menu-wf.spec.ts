import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';

/**
 * Lot menu-wf : le menu de gauche redonne accès au travail quotidien et les compteurs de tâches de
 * workflow sont les mêmes partout (accueil, badge du menu, écran /workflows).
 */
const prep = JSON.parse(execFileSync('php', ['tests/e2e/preparer-menu-wf.php'], {
  env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test' }, encoding: 'utf8',
}).trim().split('\n').pop() as string) as { compte: string; mot_de_passe: string; attendues: number };

async function entrer(page: Page): Promise<void> {
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(prep.compte);
  await page.getByTestId('mot-de-passe-connexion').fill(prep.mot_de_passe);
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).not.toHaveURL(/\/connexion/, { timeout: 15_000 });
  await page.waitForLoadState('load');
}

const ENTREES: Array<[string, string, RegExp]> = [
  ['menu-tableau-de-bord', 'Accueil', /\/tableau-de-bord$/],
  ['menu-explorateur', 'Documents', /\/documents/],
  ['menu-a-traiter', 'À traiter', /\/a-traiter/],
  ['menu-recherche', 'Recherche', /\/recherche/],
  ['menu-favoris', 'Mon espace', /\/favoris/],
  ['menu-workflows', 'Workflows', /\/workflows/],
  ['menu-partages', 'Partagés avec moi', /\/partages-avec-moi/],
];

test('les 7 entrées du menu sont présentes, dans l’ordre, et chacune mène à sa page en un clic', async ({ page }) => {
  await entrer(page);
  await page.goto('/tableau-de-bord');
  const menu = page.locator('nav.rail[data-testid="menu"]');
  const ids = await menu.locator(':scope > a[data-testid^="menu-"]:not([data-testid^="menu-vue-"])')
    .evaluateAll((liens) => liens.map((a) => a.getAttribute('data-testid')));
  expect(ids).toEqual(ENTREES.map((e) => e[0]));
  for (const [testid, libelle, url] of ENTREES) {
    await page.goto('/tableau-de-bord');
    const lien = menu.getByTestId(testid);
    await expect(lien).toBeVisible();
    await expect(lien).toContainText(libelle);
    await lien.click();
    await expect(page).toHaveURL(url, { timeout: 15_000 });
    expect((await page.locator('body').innerText()).length).toBeGreaterThan(0);
  }
});

test('avec 8 tâches en attente, l’accueil, le badge du menu et /workflows affichent 8', async ({ page }) => {
  await entrer(page);
  await page.goto('/tableau-de-bord');
  await expect(page.getByTestId('etat-fonds-workflows')).toContainText(String(prep.attendues));
  await expect(page.locator('nav.rail').getByTestId('menu-workflows').locator('.kg-rail__badge')).toHaveText(String(prep.attendues));
  await expect(page.getByTestId('accueil-taches-vide')).toHaveCount(0);
  await page.goto('/workflows');
  await expect(page.getByTestId('mes-taches-3')).toContainText(`(${prep.attendues})`);
});

test('le bloc Administration n’est rendu qu’une fois dans le DOM', async ({ page }) => {
  await entrer(page);
  for (const route of ['/tableau-de-bord', '/documents', '/workflows']) {
    await page.goto(route);
    expect(await page.evaluate(() => document.querySelectorAll('[data-menu=administration]').length)).toBe(1);
  }
});
