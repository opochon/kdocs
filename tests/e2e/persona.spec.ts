import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter } from './connexion';

/**
 * Test utilisateur « persona » (avant RC1) : deux défauts vus à l'écran, protégés ici.
 *  - le volet d'aperçu de Documents : « Ouvrir » est un bouton de taille normale (pas un glyphe de 20 px)
 *    et « Ouvrir la fiche » ne colle pas au bord bas du volet ;
 *  - À traiter : des boutons de tri sont en haut de l'écran et réordonnent la file.
 * Données fictives, base `gedv2_test`.
 */

const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };

type Preparation = { facture: { id: number; relatif: string } };

let prep: Preparation;

test.beforeAll(() => {
  test.setTimeout(120_000);
  prep = JSON.parse(execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { env: ENV }).toString()) as Preparation;
});

test.afterAll(() => {
  execFileSync('php', ['tests/e2e/nettoyer-ecrans.php'], { env: ENV });
});

test('Documents — le volet d’aperçu a des boutons de taille normale, bien posés', async ({ page }) => {
  await connecter(page);
  await page.goto(`/documents?dossier=2026/Facture&doc=${prep.facture.id}`);
  await expect(page.getByTestId('volet-details')).toBeVisible();

  const ouvrir = page.getByTestId('apercu-plein-ecran');
  await expect(ouvrir).toBeVisible();
  const taille = await ouvrir.evaluate((e) => parseFloat(getComputedStyle(e).fontSize));
  expect(taille, '« Ouvrir » n’est pas un glyphe de pagination agrandi').toBeLessThanOrEqual(16);

  const fiche = page.getByTestId('ouvrir-fiche');
  await expect(fiche).toBeVisible();
  const volet = await page.getByTestId('volet-details').boundingBox();
  const bouton = await fiche.boundingBox();
  expect(volet && bouton).toBeTruthy();
  expect(volet!.y + volet!.height - (bouton!.y + bouton!.height), '« Ouvrir la fiche » ne colle pas au bord').toBeGreaterThanOrEqual(8);
});

test('À traiter — les boutons de tri sont en haut et gardent le choix', async ({ page }) => {
  await connecter(page);
  await page.goto('/a-traiter');

  const boutons = page.locator('[data-testid^="tri-a-traiter-"]');
  await expect(boutons).toHaveCount(4);
  await expect(page.getByTestId('tri-a-traiter-anciens')).toHaveAttribute('aria-pressed', 'true');
  const haut = await boutons.first().boundingBox();
  const file = await page.getByTestId('file-a-traiter').boundingBox();
  expect(haut!.y, 'les boutons de tri sont au-dessus de la file').toBeLessThan(file!.y);

  await page.getByTestId('tri-a-traiter-recents').click();
  await expect(page).toHaveURL(/tri=recents/);
  await expect(page.getByTestId('tri-a-traiter-recents')).toHaveAttribute('aria-pressed', 'true');

  // Le filtre garde le tri choisi.
  await page.getByTestId('filtre-a-traiter-2').click();
  await expect(page).toHaveURL(/filtre=Factures.*tri=recents|tri=recents.*filtre=Factures/);
});

test('Personnes — inviter une personne propose le rôle le plus restreint, jamais Administrateur', async ({ page }) => {
  await connecter(page);
  await page.goto('/administration/comptes');
  await page.getByTestId('inviter-une-personne').click({ timeout: 20_000 });
  await expect(page.getByTestId('compte-role')).toHaveValue('utilisateur');
});

test('Déposer — un fichier déjà dans la GED est signalé tout de suite, pas ajouté une seconde fois', async ({ page }) => {
  await connecter(page);
  await page.goto('/deposer');
  await page.getByTestId('champ-photo').setInputFiles(`tests/corpus/apercu/documents/${prep.facture.relatif}`);
  await page.getByRole('button', { name: 'Envoyer' }).click();
  const doublon = page.getByTestId('depot-deja-connu');
  await expect(doublon).toBeVisible();
  await expect(doublon).toContainText('déjà dans la GED');
  await expect(doublon).toContainText('l’original n’a pas été touché');
  await expect(page.getByTestId('depot-retour')).toHaveCount(0);
});

test('Finition — « Enregistrer la recherche » sans trou dans le libellé, pas de bouton « Ancien écran »', async ({ page }) => {
  await connecter(page);
  await page.goto('/recherche?q=' + encodeURIComponent('E2E facture profil'));
  const bouton = page.locator('.recherche-enregistrer').first();
  await expect(bouton).toBeVisible();
  const trou = await bouton.evaluate((b) => {
    const mot = b.querySelector('span')!.firstChild as Text;           // « Enregistrer »
    const suite = b.querySelector('span span')!.getBoundingClientRect(); // « la recherche »
    const plage = document.createRange();
    plage.selectNodeContents(mot);
    return suite.left - plage.getBoundingClientRect().right;
  });
  expect(trou, 'un seul espace entre « Enregistrer » et « la recherche »').toBeLessThan(8);

  await page.goto('/depot-fileserver');
  await expect(page.getByTestId('depot-fileserver-scanner')).toBeVisible();
  await expect(page.getByText('Ancien écran')).toHaveCount(0);
});
