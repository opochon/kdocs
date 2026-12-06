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
  await page.goto('/application');
  await expect(page.getByTestId('ecran-application')).toBeVisible({ timeout: 15_000 });
}

test('chaque onglet de section mene a une section reelle de la page', async ({ page }) => {
  test.setTimeout(60_000);
  await ouvrirApplication(page);

  const onglets = page.locator('[data-testid^="section-"]');
  const nombre = await onglets.count();
  // Lot v5-admin : la navigation secondaire verticale de la maquette compte 8 sections.
  expect(nombre).toBe(8);

  // Décision de maquette (verdict v5-cadre, validé par Olivier) : la maquette
  // n'empile plus les sections dans une même page. Chaque entrée mène à SA section
  // réelle de l'écran complet ; aucune ancre morte, donc on visite les 7 destinations.
  for (let i = 2; i <= nombre; i++) {
    const onglet = page.getByTestId(`section-${i}`);
    const cible = await onglet.getAttribute('data-cible');
    expect(cible, `onglet ${i} : une destination de section réelle`).toMatch(new RegExp(`/application\\?classique=1#s-${i}$`));
    await onglet.click();
    await expect(page).toHaveURL(new RegExp(`/application\\?classique=1#s-${i}$`));
    // La section existe une seule fois et porte bien son titre : le clic mène quelque part.
    await expect(page.locator(`#s-${i}`), `section #s-${i}`).toHaveCount(1);
    await expect(page.locator(`#s-${i}`).locator('h2')).toHaveCount(1);
    await page.goto('/application');
  }
});

test('la section lue est la seule allumee et chaque entree mene a sa section', async ({ page }) => {
  test.setTimeout(60_000);
  await ouvrirApplication(page);

  const actifs = page.locator('[data-testid^="section-"].active');
  await expect(actifs).toHaveCount(1);
  await expect(page.getByTestId('section-1')).toHaveClass(/active/);
  await expect(page.getByTestId('section-1')).toHaveAttribute('aria-current', 'true');

  // L'entrée « E-mail entrant et sortant » ouvre sa section réelle ; sur cette page,
  // l'entrée correspondante est la seule allumée (même règle, autre composition).
  await page.getByTestId('section-5').click();
  await expect(page).toHaveURL(/\/application\?classique=1#s-5$/);
  // Sur l'écran complet, le lien de la section visée allume SON onglet au clic
  // (l'observateur de défilement peut avoir repositionné l'état après le chargement).
  await page.getByTestId('section-5').click();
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
  // La section complète reste servie par son adresse historique (`?classique=1`),
  // accessible depuis le menu « … » de l'écran Réglages de la maquette.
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
