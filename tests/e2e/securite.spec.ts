import { test, expect, type Page } from '@playwright/test';

const identifiant = 'testeur@gedv2.test';
const motDePasse = 'MotDePasse-Test-2026!';

async function connecter(page: Page): Promise<void> {
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(identifiant);
  await page.getByTestId('mot-de-passe-connexion').fill(motDePasse);
  await page.getByTestId('action-connexion').click();
  await expect(page).toHaveURL(/\/a-traiter$/);
}

test('connexion : une session durcie protège les écrans', async ({ page }) => {
  const refus = await page.goto('/bibliotheque');
  expect(refus?.status()).toBe(403);
  await expect(page.getByTestId('refus-acces')).toBeVisible();

  await connecter(page);
  await expect(page.getByTestId('ecran-a-traiter')).toBeVisible();
  const cookie = (await page.context().cookies()).find((item) => item.name === 'gedv2_session');
  expect(cookie?.httpOnly).toBe(true);
  expect(cookie?.sameSite).toBe('Lax');
});

test('déconnexion : POST et CSRF sont obligatoires', async ({ page }) => {
  await connecter(page);
  const sansCsrf = await page.request.post('/deconnexion', { maxRedirects: 0 });
  expect(sansCsrf.status()).toBe(403);

  const csrf = (await page.context().cookies()).find((item) => item.name === 'gedv2_csrf')?.value;
  expect(csrf).toBeTruthy();
  const deconnexion = await page.request.post('/deconnexion', { headers: { 'X-CSRF-Token': csrf! }, maxRedirects: 0 });
  expect(deconnexion.status()).toBe(303);

  const refus = await page.goto('/a-traiter');
  expect(refus?.status()).toBe(403);
});

test('déconnexion : le menu du compte propose « Se déconnecter » et ferme vraiment la session', async ({ page }) => {
  await connecter(page);
  await page.getByTestId('utilisateur').click();
  const bouton = page.getByTestId('avatar-deconnecter');
  await expect(bouton).toBeVisible();
  await expect(bouton).toHaveText('Se déconnecter');
  await bouton.click();
  await expect(page).toHaveURL(/\/connexion$/);
  await expect(page.getByTestId('identifiant-connexion')).toBeVisible();

  // Oracle : la session est fermée côté serveur, pas seulement l'écran changé.
  const refus = await page.goto('/a-traiter');
  expect(refus?.status()).toBe(403);
});

test('menu du compte : « Outils du poste » mène à la page des outils à installer', async ({ page }) => {
  // 11.12 (Olivier, redemandé) : les outils du poste (ouverture dans Office, disque, extension) se
  // chargent depuis le menu du compte, sans chercher l'adresse.
  await connecter(page);
  await page.getByTestId('utilisateur').click();
  const lien = page.getByTestId('avatar-outils-poste');
  await expect(lien).toBeVisible();
  await expect(lien).toContainText('Outils du poste');
  await lien.click();
  await expect(page).toHaveURL(/\/reglages\/appareils$/);
  // Ce qu'on LIT : les trois outils, leurs vrais sous-titres (un garde-fou les remplaçait par
  // « non configuré ») et aucune classe Bootstrap orpheline qui rendrait la page en HTML brut.
  for (const outil of ['outil-office', 'outil-disque', 'outil-extension']) await expect(page.getByTestId(outil)).toBeVisible();
  await expect(page.getByTestId('outil-office')).toContainText('Windows 10');
  await expect(page.getByTestId('outil-disque')).toContainText('Explorateur Windows');
  await expect(page.locator('main')).not.toContainText('non configuré');
  expect(await page.locator('main .card, main .btn, main .alert').count(), 'aucune classe Bootstrap').toBe(0);
});
