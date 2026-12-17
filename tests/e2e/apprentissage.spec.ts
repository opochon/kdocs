import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import { connecter, attendreChargement } from './connexion';

/**
 * Oracle E2E de l'écran d'administration « Apprentissage ».
 *
 * Le parcours agit comme un administrateur réel : depuis Métadonnées, il ouvre « Apprentissage »,
 * lance l'analyse d'une arborescence synthétique (dossiers bricolés « 01 », « 09 »,
 * « Fournisseurs/Hornbach/2024 »), modifie puis valide une règle, constate qu'elle devient une
 * règle de rangement réelle appliquée à une pièce « À traiter » SANS déplacement, puis refuse une
 * autre règle (conservée avec l'état « refusée »). Aucune donnée réelle.
 */

const RACINE = process.cwd();
const ENV = {
  ...process.env,
  DB_NAME: 'gedv2_test',
  APP_ENV: 'test',
  STORAGE_ROOT: 'tests/corpus/apercu/documents',
};

type Preparation = {
  fonds: string;
  fixture: string;
  dossier_analyse: string;
  document_id: number;
  chemin_document: string;
};

let prep: Preparation;

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

test.describe.configure({ mode: 'serial' });
test.use({ actionTimeout: 20_000, navigationTimeout: 30_000 });

test.beforeAll(() => {
  mkdirSync('var/captures', { recursive: true });
  const sortie = execFileSync('php', ['tests/e2e/preparer-apprentissage.php'], { cwd: RACINE, env: ENV }).toString();
  prep = JSON.parse(sortie.trim()) as Preparation;
});

test.afterAll(() => {
  try {
    execFileSync('php', ['tests/e2e/nettoyer-apprentissage.php'], { cwd: RACINE, env: ENV });
  } catch (e) {
    // Le nettoyage ne masque jamais le verdict du parcours ; l'erreur reste visible dans le journal.
    console.error('nettoyage apprentissage e2e :', e);
  }
});

test('un administrateur analyse, modifie, valide et refuse des règles apprises, appliquées sans déplacement', async ({ page }) => {
  test.setTimeout(120_000);
  const erreurs = surveillerConsole(page);
  await connecter(page);

  // Découvrabilité : l'écran Apprentissage est atteignable depuis Métadonnées.
  await page.goto('/metadonnees');
  await attendreChargement(page);
  await expect(page.getByTestId('ecran-metadonnees')).toBeVisible();
  await page.getByTestId('lien-apprentissage').click();
  await expect(page).toHaveURL(/\/apprentissage$/);
  await expect(page.getByTestId('ecran-apprentissage')).toBeVisible();
  await expect(page.getByTestId('menu')).toBeVisible();
  await expect(page.getByTestId('apprentissage-ia')).toContainText('IA non configurée');
  await expect(page.getByTestId('apprentissage-vide')).toBeVisible();

  // Analyse de l'arborescence bricolée.
  await page.getByTestId('champ-dossier-analyse').fill(prep.dossier_analyse);
  await page.getByTestId('action-analyser').click();
  await expect(page).toHaveURL(/\/apprentissage\?dossier=/);
  await expect(page.getByTestId('apprentissage-message')).toContainText('Analyse terminée');
  await expect(page.getByTestId('apprentissage-liste')).toBeVisible();
  const cartes = page.locator('[data-testid^="regle-apprentissage-"][data-etat]');
  await expect(cartes).toHaveCount(3);
  const textePage = await page.locator('body').innerText();
  expect(textePage).toContain('Hornbach');
  expect(textePage).toContain('Fournisseurs/Hornbach/{année}');
  expect(textePage).toContain('confirment');
  expect(textePage).toContain('contre-exemple(s)');
  expect(textePage).toContain('proposée');

  // Ce que l'analyse statistique ne tranche pas est visible (groupe Ambigu) sans invention de règle.
  await expect(page.getByTestId('apprentissage-groupements')).toBeVisible();
  await expect(page.getByTestId('groupements-ia')).toContainText('Ambigu');
  await expect(page.getByTestId('groupements-ia')).toContainText('à nommer');
  await expect(cartes.filter({ hasText: 'Ambigu' })).toHaveCount(0);

  // Modifier la règle Delta (condition type + émetteur) puis la valider.
  const carteDelta = cartes.filter({ hasText: 'Delta' });
  await expect(carteDelta).toHaveCount(1);
  const idDelta = ((await carteDelta.getAttribute('data-testid')) ?? '').replace('regle-apprentissage-', '');
  expect(idDelta).not.toBe('');
  await page.getByTestId(`regle-apprentissage-modifier-bloc-${idDelta}`).locator('summary').click();
  await page.getByTestId(`regle-apprentissage-nom-champ-${idDelta}`).fill('Delta — factures fournisseurs');
  await page.getByTestId(`regle-apprentissage-dossier-${idDelta}`)
    .fill(`${prep.dossier_analyse}/Fournisseurs/Delta/Neuf/{année}`);
  await page.getByTestId(`regle-apprentissage-enregistrer-${idDelta}`).click();
  await expect(page).toHaveURL(/\/apprentissage\?message=/);
  await expect(page.getByTestId(`regle-apprentissage-${idDelta}`)).toContainText('Delta — factures fournisseurs');
  await expect(page.getByTestId(`regle-apprentissage-${idDelta}`))
    .toContainText(`${prep.dossier_analyse}/Fournisseurs/Delta/Neuf/{année}`);

  await page.getByTestId(`regle-apprentissage-valider-${idDelta}`).click();
  await expect(page).toHaveURL(/\/apprentissage\?message=/);
  await expect(page.getByTestId(`regle-apprentissage-etat-${idDelta}`)).toContainText('validée');

  // La règle validée est une vraie règle de rangement, visible dans Métadonnées.
  await page.goto('/metadonnees?onglet=regles-classement');
  await attendreChargement(page);
  await expect(page.getByTestId('ecran-metadonnees')).toBeVisible();
  await expect(page.locator('body')).toContainText('Delta');
  await expect(page.locator('body')).toContainText(`${prep.dossier_analyse}/Fournisseurs/Delta/Neuf/{année}`);

  // À traiter : la pièce montre la règle qui a produit sa proposition, et le fichier n'a pas bougé.
  await page.goto(`/a-traiter?doc=${prep.document_id}`);
  await attendreChargement(page);
  await expect(page.getByTestId('ecran-a-traiter')).toBeVisible();
  await page.getByTestId('pourquoi-resume').click(); // bloc « Pourquoi », replié par défaut
  await expect(page.getByTestId('suggestion-dossier-valeur')).toContainText('Neuf');
  await expect(page.getByTestId('suggestion-dossier-valeur')).toContainText('2026');
  await expect(page.getByTestId('regle-proposition')).toBeVisible();
  await expect(page.getByTestId('regle-proposition')).toContainText('Delta');
  await expect(page.getByTestId(`regle-piece-${prep.document_id}`)).toBeVisible();
  await expect(page.getByTestId(`regle-piece-${prep.document_id}`)).toContainText('Règle');
  // Le chemin de la pièce est resté celui du dépôt (pas de déplacement).
  await expect(page.getByTestId('file-item-' + prep.document_id)).toContainText('Delta');

  // Refuser la règle des contrats : elle reste visible, avec l'état « refusée ».
  await page.goto('/apprentissage');
  await attendreChargement(page);
  const cartesFinales = page.locator('[data-testid^="regle-apprentissage-"][data-etat]');
  const carteContrat = cartesFinales.filter({ hasText: 'Contrat' });
  await expect(carteContrat).toHaveCount(1);
  const idContrat = ((await carteContrat.getAttribute('data-testid')) ?? '').replace('regle-apprentissage-', '');
  await page.getByTestId(`regle-apprentissage-refuser-${idContrat}`).click();
  await expect(page).toHaveURL(/\/apprentissage\?message=/);
  await expect(page.getByTestId(`regle-apprentissage-etat-${idContrat}`)).toContainText('refusée');
  await expect(page.getByTestId(`regle-apprentissage-${idContrat}`)).toBeVisible();

  // Captures PC et téléphone (la page est stabilisée avant la mesure).
  await page.goto('/apprentissage');
  await attendreChargement(page);
  await expect(page.getByTestId('apprentissage-liste')).toBeVisible();
  await page.screenshot({ path: 'var/captures/apprentissage-pc.png', fullPage: true });

  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/apprentissage');
  await attendreChargement(page);
  await expect(page.getByTestId('ecran-apprentissage')).toBeVisible();
  await page.screenshot({ path: 'var/captures/apprentissage-tel.png', fullPage: true });
  const largeur = await page.evaluate(() => Math.max(document.documentElement.scrollWidth, document.body.scrollWidth));
  expect(largeur, 'aucun débordement horizontal sur téléphone').toBeLessThanOrEqual(392);

  expect(erreurs, 'aucune erreur console').toEqual([]);
});
