import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter, ouvrirAdministration } from './connexion';

/**
 * Lot ged-parite-ecrans-1 : les RÉGLAGES de l'utilisateur (modèle Paperless `SettingsComponent`).
 *
 * Un utilisateur règle son interface (général), ses notifications, consulte ses permissions et ouvre une
 * section précise par son adresse. Tout passe par l'écran (menu, onglets, champs, bouton). Les réglages
 * vivent dans le fonds (.ged/preferences.json). Base gedv2_test, aucune donnée réelle.
 */

const RACINE = process.cwd();
const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

test.beforeAll(() => {
  execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { cwd: RACINE, env: ENV });
});

test.afterAll(() => {
  execFileSync('php', ['tests/e2e/nettoyer-ecrans.php'], { cwd: RACINE, env: ENV });
});

async function ouvrirReglages(page: Page): Promise<void> {
  // Verdict v5 : « Mes réglages » n'est plus en pied de rail ; il vit dans le menu du compte.
  await page.getByTestId('utilisateur').click({ timeout: 20_000 });
  await page.getByTestId('avatar-reglages').click({ timeout: 20_000 });
  await expect(page).toHaveURL(/\/reglages$/);
  await expect(page.getByTestId('ecran-reglages')).toBeVisible();
}

/**
 * La maquette validée montre les réglages courants ; les sections complètes (celles
 * que l'ancien écran portait déjà) restent accessibles par le menu « … » de l'écran,
 * qui ouvre l'écran réel à la section demandée. Le parcours continue donc de vérifier
 * les MÊMES enregistrements et la MÊME persistance, par un geste visible.
 */
async function ouvrirSectionReglages(page: Page, lien: string, url: RegExp): Promise<void> {
  await page.getByTestId('reglages-plus').click({ timeout: 20_000 });
  await page.getByTestId(lien).click({ timeout: 20_000 });
  await expect(page).toHaveURL(url);
  await expect(page.getByTestId('ecran-reglages')).toBeVisible();
}

test('un utilisateur regle ses preferences generales', async ({ page }) => {
  test.setTimeout(60_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);
  await ouvrirReglages(page);
  await ouvrirSectionReglages(page, 'reglage-lien-reglages-generaux', /\/reglages\/reglages-generaux$/);

  await page.getByTestId('reglage-theme').selectOption('sombre');
  await page.getByTestId('reglage-taille').fill('25');
  await page.getByTestId('action-enregistrer-reglages').click({ timeout: 20_000 });

  await expect(page).toHaveURL(/\/reglages\/reglages-generaux\?message=1$/);
  await expect(page.getByTestId('reglage-message')).toBeVisible();

  // Les réglages sont relus du fonds à l'ouverture suivante.
  await page.reload();
  await expect(page.getByTestId('reglage-theme')).toHaveValue('sombre');
  await expect(page.getByTestId('reglage-taille')).toHaveValue('25');

  expect(erreurs).toEqual([]);
});

test('un utilisateur choisit ses notifications', async ({ page }) => {
  test.setTimeout(60_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);
  await ouvrirReglages(page);
  await ouvrirSectionReglages(page, 'reglage-lien-notifications', /\/reglages\/notifications$/);

  await page.getByTestId('notification-echec').check();
  await page.getByTestId('action-enregistrer-notifications').click({ timeout: 20_000 });
  await expect(page).toHaveURL(/\/reglages\/notifications\?message=1$/);
  await expect(page.getByTestId('reglage-message')).toBeVisible();

  await page.reload();
  await expect(page.getByTestId('notification-echec')).toBeChecked();

  expect(erreurs).toEqual([]);
});

test('un utilisateur consulte ses permissions et les comptes', async ({ page }) => {
  test.setTimeout(60_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);
  await ouvrirReglages(page);
  await ouvrirSectionReglages(page, 'reglage-lien-permissions', /\/reglages\/permissions$/);

  await expect(page.getByTestId('reglage-permissions-liste')).toBeVisible();
  await expect(page.getByTestId('reglage-permission-1')).toBeVisible();
  await expect(page.getByTestId('reglage-permissions-comptes')).toHaveAttribute('href', '/administration/comptes');

  expect(erreurs).toEqual([]);
});

test('une section de reglages s ouvre par son adresse', async ({ page }) => {
  test.setTimeout(60_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);
  await page.goto('/reglages/notifications');
  await expect(page.getByTestId('ecran-reglages')).toBeVisible();
  await expect(page.getByTestId('reglage-section')).toHaveText('Notifications');
  await expect(page.getByTestId('reglage-onglet-notifications')).toHaveAttribute('aria-current', 'page');

  expect(erreurs).toEqual([]);
});

test('le réglage « afficher l’administration en permanence » est désactivé par défaut et mémorisé', async ({ page }) => {
  test.setTimeout(60_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);
  await page.goto('/reglages/reglages-generaux');
  const reglage = page.getByTestId('reglage-administration-permanente');
  await expect(reglage).not.toBeChecked();

  await reglage.check();
  await page.getByTestId('action-enregistrer-reglages').click({ timeout: 20_000 });
  await expect(page.getByTestId('reglage-message')).toBeVisible();
  await page.reload();
  await expect(page.getByTestId('reglage-administration-permanente')).toBeChecked();

  // Le rail montre alors les responsabilités d'administration sans repli, pour CE compte.
  await page.goto('/documents');
  await expect(page.getByTestId('rail-administration-permanente')).toBeVisible();
  await expect(page.locator('nav.rail details.kg-rail__admin')).toHaveCount(0);
  await expect(page.getByTestId('rail-administration-permanente')).toContainText('Protection des données');

  // Remise au repos par le même réglage : le groupe replié revient, fermé par défaut.
  await page.goto('/reglages/reglages-generaux');
  await page.getByTestId('reglage-administration-permanente').uncheck();
  await page.getByTestId('action-enregistrer-reglages').click({ timeout: 20_000 });
  await expect(page.getByTestId('reglage-message')).toBeVisible();
  await page.goto('/documents');
  const details = page.locator('nav.rail details.kg-rail__admin');
  await expect(details).toBeVisible();
  await expect(details).not.toHaveAttribute('open', '');

  expect(erreurs).toEqual([]);
});

test('un utilisateur règle son profil et son absence, et lit sa session', async ({ page }) => {
  test.setTimeout(60_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);

  // Profil : nom affiché enregistré dans le fonds, e-mail de connexion en lecture seule.
  await page.goto('/reglages/profil');
  await expect(page.getByTestId('ecran-reglages')).toBeVisible();
  await expect(page.getByTestId('reglage-email')).toHaveAttribute('readonly', '');
  await page.getByTestId('reglage-nom-affiche').fill('Testeur Fictif');
  await page.getByTestId('action-enregistrer-profil').click();
  await expect(page).toHaveURL(/\/reglages\/profil\?message=1$/);
  await page.reload();
  await expect(page.getByTestId('reglage-nom-affiche')).toHaveValue('Testeur Fictif');

  // Absence et délégation : dates au format JJ.MM.AAAA du composant du cadre.
  await page.goto('/reglages/absence');
  await page.getByTestId('reglage-absence-du').fill('23.12.2026');
  await page.getByTestId('reglage-absence-au').fill('04.01.2027');
  await page.getByTestId('action-enregistrer-absence').click();
  await expect(page).toHaveURL(/\/reglages\/absence\?message=1$/);
  await page.reload();
  await expect(page.getByTestId('reglage-absence-du')).toHaveValue('23.12.2026');
  await expect(page.getByTestId('reglage-absence-au')).toHaveValue('04.01.2027');

  // Sécurité et sessions : la session courante est nommée, le changement de mot de passe passe par Mon profil.
  await page.goto('/reglages/securite');
  await expect(page.getByTestId('reglage-sessions')).toBeVisible();
  await expect(page.getByTestId('reglage-changer-mot-de-passe')).toHaveAttribute('href', '/profil');

  expect(erreurs).toEqual([]);
});
