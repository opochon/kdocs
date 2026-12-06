import { expect, type Page } from '@playwright/test';

/**
 * Connexion avec le compte synthétique des tests (voir tests/e2e/README.md) : la garde refuse tout sans session.
 *
 * Les budgets d'action (5 s) sont trop courts quand plusieurs parcours partagent le serveur `php -S`
 * mono-processus : la file d'attente dépasse la limite et fait tomber des parcours sans défaut produit.
 * Le clic et l'attente d'URL reçoivent donc un délai explicite, comme le fait déjà la connexion réelle.
 */
export async function connecter(page: Page): Promise<void> {
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill('testeur@gedv2.test');
  await page.getByTestId('mot-de-passe-connexion').fill('MotDePasse-Test-2026!');
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 15_000 });
  await attendreChargement(page);
}

/**
 * Attend la fin du chargement du document après une navigation.
 *
 * Playwright rend la main dès que la navigation est engagée : le clic suivant peut tomber sur un DOM
 * encore en cours d'analyse (`readyState === 'loading'`), avant que les scripts de l'écran aient attaché
 * leurs gestes (menu du compte du cadre commun, boutons de commande). Le geste partait alors dans le vide
 * et la vérification suivante échouait au hasard de la charge — lot v5-e2e-admin, mêmes parcours, même
 * application. On attend l'état `load`, qui garantit l'exécution des scripts et des modules, sans changer
 * ce que le parcours vérifie ensuite. Même règle que le parcours du menu du compte (`ecrans-reels`).
 */
export async function attendreChargement(page: Page): Promise<void> {
  await page.waitForLoadState('load');
}

/**
 * Verdict v5 : le menu de gauche replie « Administration » en UNE entrée (maquette Main). Les écrans
 * restent tous atteignables ; les parcours ouvrent donc le groupe avant de cliquer une entrée
 * d'administration. Le comportement vérifié (arriver sur /application, /journaux…) ne change pas.
 */
export async function ouvrirAdministration(page: Page): Promise<void> {
  const resume = page.getByTestId('menu-administration');
  await expect(resume).toBeVisible({ timeout: 15_000 });
  const details = page.locator('nav.rail details.rail-admin').first();
  const ouvert = await details.evaluate((n) => (n as HTMLDetailsElement).open).catch(() => false);
  if (!ouvert) await resume.click();
  await expect(details).toHaveAttribute('open', '');
}