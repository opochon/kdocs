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
 * Attend que l'écran se déclare prêt : le cadre pose `data-kg-pret="1"` sur <html> une fois la page chargée
 * et ses requêtes asynchrones (listes, aperçu) terminées ; il le retire pendant une navigation interne ou
 * une requête, puis le repose. Remplace toute attente à durée fixe. Après un geste qui lance une requête,
 * attendre d'abord la réponse (waitForResponse) : le drapeau peut encore valoir 1 l'instant du clic.
 */
export async function attendrePret(page: Page): Promise<void> {
  await page.waitForSelector('html[data-kg-pret="1"]', { state: 'attached', timeout: 15_000 });
}

/**
 * Lot dc-essentiel : le rail replie « Administration » en UNE entrée, fermée par défaut. Les écrans
 * restent tous atteignables en deux clics au plus (ouvrir le groupe, cliquer l'écran). Si le compte
 * a activé le réglage « Afficher les outils d'administration en permanence », les entrées sont déjà
 * visibles et le groupe n'existe pas : le parcours continue sans clic supplémentaire.
 */
export async function ouvrirAdministration(page: Page): Promise<void> {
  const details = page.locator('nav.rail details.kg-rail__admin');
  if (await details.count() === 0) {
    // Réglage personnel « en permanence » : les entrées d'administration sont déjà dépliées.
    await expect(page.locator('nav.rail [data-testid="menu-application"], nav.rail [data-testid="menu-explorateur"]').first())
      .toBeVisible({ timeout: 15_000 });
    return;
  }
  const resume = page.getByTestId('menu-administration');
  await expect(resume).toBeVisible({ timeout: 15_000 });
  const ouvert = await details.evaluate((n) => (n as HTMLDetailsElement).open).catch(() => false);
  if (!ouvert) await resume.click();
  await expect(details).toHaveAttribute('open', '');
}

/**
 * Ouvre le menu du compte dans l'en-tête commun (Mon espace, Mes validations, Mes réglages).
 * Le menu est un `<details>` natif : un clic sur l'avatar l'ouvre, un second le referme.
 */
export async function ouvrirMenuCompte(page: Page): Promise<void> {
  const details = page.locator('header details:has([data-testid="utilisateur"])');
  await expect(details).toHaveCount(1, { timeout: 15_000 });
  const ouvert = await details.evaluate((n) => (n as HTMLDetailsElement).open).catch(() => false);
  if (!ouvert) await page.getByTestId('utilisateur').click();
  await expect(details).toHaveAttribute('open', '');
}

/** Ouvre le menu « ⋯ » des onglets de la fiche (Accès, Partages) : ces onglets rares n'encombrent plus la barre. */
export async function ouvrirAutresOnglets(page: Page): Promise<void> {
  await page.locator('[popovertarget="autres-onglets"]').click();
  await expect(page.getByTestId('onglet-acces')).toBeVisible();
}


/** Sur téléphone, la fiche montre Aperçu OU Propriétés : on passe au panneau des onglets (sans effet sur le bureau). */
export async function ouvrirPanneauProprietes(page: Page): Promise<void> {
  const bascule = page.locator('[data-action="vue-fiche"][data-vue="proprietes"]');
  if (await bascule.isVisible()) await bascule.click();
}
