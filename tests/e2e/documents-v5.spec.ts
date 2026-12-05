import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter } from './connexion';

/**
 * Oracle E2E du volet de droite de Documents (lot v5-documents, écran Main) : cliquer une pièce du
 * dossier Facture ouvre le volet et y rend la VRAIE première page du fichier (PDF.js), pas un cadre vide.
 *
 * La préparation dépose une pièce synthétique dans `2026/Facture` ; son PDF doit être structurellement
 * valide (catalogue, page, xref), sinon l'écran affiche « Invalid PDF structure » et la vignette promise
 * par la maquette Main manque. Données fictives uniquement, base `gedv2_test`, aucun nom de client.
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

test('Documents — le volet de droite rend la vraie page du fichier du dossier Facture', async ({ page }) => {
  await connecter(page);
  await page.goto(`/documents?dossier=2026/Facture&doc=${prep.facture.id}`);

  // Le volet s'ouvre sur la pièce cliquée, avec sa vraie page PDF (et non un message d'erreur).
  await expect(page.getByTestId('volet-details')).toBeVisible();
  await expect(page.getByTestId('apercu-fiche-titre')).toContainText('E2E facture profil');
  const apercu = page.getByTestId('apercu');
  await expect(apercu).toBeVisible();
  // Le gabarit transposé branche l'aperçu sur la route réelle de la visionneuse : la
  // vérification reste « c'est le fichier de CE document qui est affiché », pas un cadre vide.
  await expect(apercu).toHaveAttribute('data-src', `/documents/${prep.facture.id}/apercu/fichier`);
  await expect(page.locator('[data-testid="visionneuse-canvas-1"][data-rendu="1"]')).toBeVisible();
  await expect(page.getByTestId('apercu-page')).toContainText(/Page 1 \/ \d+/);
  await expect(page.getByTestId('apercu-message')).toHaveCount(0);
  const largeur = await apercu.evaluate((cadre) => cadre.getBoundingClientRect().width);
  expect(largeur, 'la page tient dans la largeur du volet').toBeGreaterThan(150);

  // Le nom de la colonne « N° · titre » et les métadonnées du profil Facture restent ceux de la maquette.
  await expect(page.getByTestId('explorateur-liste')).toContainText('Montant CHF');
  await expect(page.getByTestId('explorateur-liste')).toContainText('Statut');
  // Le sous-titre nomme l'origine des droits, même quand une pièce est ouverte (maquette Main).
  await expect(page.locator('[data-droits-dossier]')).toContainText('droits hérités de');
  await expect(page.locator('[data-droits-dossier]')).not.toContainText('droits du dossier de ce document');

  // La vue mémorisée par dossier est NOMMÉE à la largeur de mesure (1440), à droite de la barre.
  await expect(page.locator('.vue-memoisee')).toBeVisible();
  await expect(page.locator('.vue-memoisee')).toHaveText('vue mémorisée pour ce dossier');
});

test('Documents — la barre permanente ne porte que Nouveau et Importer', async ({ page }) => {
  await connecter(page);
  await page.goto('/documents');

  const actions = page.getByTestId('barre-commandes').locator('.commandes-actions');
  await expect(actions.getByTestId('documents-nouveau')).toBeVisible();
  await expect(actions.getByTestId('documents-importer')).toBeVisible();

  // Verdict v5 : Nouveau est un bouton SIMPLE (plus de flèche de menu). Les services (Charger,
  // Vues, Déposer) vivent dans le menu « … » du bord droit, avec les mêmes data-testid.
  const nouveau = actions.getByTestId('documents-nouveau');
  await expect(nouveau).not.toHaveClass(/dropdown-toggle/);
  expect((await nouveau.innerText()).trim()).toBe('Nouveau');
  const plus = page.getByTestId('documents-plus');
  await expect(plus).toBeVisible();
  await expect(plus).toHaveAttribute('aria-label', 'Autres commandes');
  await expect(plus).not.toHaveClass(/dropdown-toggle/);
  await expect(page.getByTestId('documents-filtrer')).toHaveAttribute('aria-label', 'Filtrer');

  const libelles = await actions.locator(':scope > .btn').allInnerTexts();
  expect(libelles.map((s) => s.trim()).filter(Boolean)).toEqual(['Nouveau', 'Importer']);

  // Le menu de service reste complet et atteignable.
  await plus.click();
  for (const id of ['documents-charger', 'documents-vues', 'documents-deposer']) {
    await expect(page.getByTestId(id)).toBeVisible();
  }
});

test('Documents — un clic hors du menu des vues le referme et atteint la ligne', async ({ page }) => {
  await connecter(page);
  await page.goto(`/documents?dossier=2026/Facture&doc=${prep.facture.id}`);

  // Le menu de service s'ouvre depuis le chevron de Nouveau ; un clic sur une ligne de la liste
  // doit le refermer ET sélectionner la ligne, jamais rester bloqué sous le menu.
  await page.getByTestId('documents-plus').click();
  await page.getByTestId('documents-vues').click();
  await expect(page.getByTestId('vues')).toBeVisible();

  await page.getByTestId(`explorateur-document-${prep.facture.id}`).click();
  await expect(page.getByTestId('vues')).toBeHidden();
  await expect(page.getByTestId('apercu-fiche-titre')).toContainText('E2E facture profil');
});

test('Documents — le titre et l arbre comptent les mêmes éléments que la liste', async ({ page }) => {
  // Le gabarit transposé nomme le dossier et son compte au-dessus de la liste ; l'arbre
  // reste la navigation réelle du fonds. Les deux compteurs doivent décrire le MÊME périmètre.
  await connecter(page);
  await page.goto('/documents');
  await expect(page.getByTestId('explorateur-liste')).toBeVisible();
  await expect(page.getByTestId('explorateur-arbre')).toBeVisible();

  const nbDocuments = await page.locator('[data-testid^="explorateur-document-"]').count();
  const nbDossiers = await page.locator('[data-testid="explorateur-arbre"] [role="treeitem"]').count();
  expect(nbDossiers, 'la racine du corpus de test porte au moins le dossier 2026').toBeGreaterThan(0);
  const pluriel = (n: number, mot: string) => `${n} ${mot}${n > 1 ? 's' : ''}`;

  const sousTitre = page.getByTestId('documents-sous-titre');
  await expect(sousTitre).toContainText(pluriel(nbDocuments, 'document'));
  await expect(sousTitre).toContainText('Documents (racine)');
  const titre = page.getByTestId('documents-titre');
  await expect(titre).toHaveText('Documents');
});

test('Documents — le fil d’Ariane porte une vraie adresse à chaque niveau', async ({ page }) => {
  // Verdict v5 : « remplacer le fil d'Ariane par un VRAI fil cliquable Documents › 2025 › Facture ».
  // Un `href="#"` n'est pas une adresse : le clic milieu, la copie du lien et le rechargement
  // perdaient le dossier. Chaque niveau intermédiaire mène donc au dossier qu'il nomme.
  await connecter(page);
  await page.goto(`/documents?dossier=2026/Facture&doc=${prep.facture.id}`);

  const liens = page.locator('[data-fil] a');
  await expect(liens).toHaveCount(2);
  await expect(liens.nth(0)).toHaveText('Documents');
  await expect(liens.nth(0)).toHaveAttribute('href', '/documents');
  await expect(liens.nth(1)).toHaveText('2026');
  const adresseAnnee = await liens.nth(1).getAttribute('href');
  expect(adresseAnnee).toBe('/documents?dossier=2026');

  // Le dernier niveau est l'état courant, pas un lien (maquette : texte gras).
  await expect(page.locator('[data-fil]').locator('span.actuel')).toHaveText('Facture');

  // L'adresse suffit : ouverte SANS le gestionnaire de navigation, elle rend le dossier qu'elle nomme.
  await page.goto(adresseAnnee as string);
  await expect(page.getByTestId('documents-titre')).toHaveText('2026');
  await expect(page.locator('[data-fil] a')).toHaveCount(1);
  await expect(page.locator('[data-fil]').locator('span.actuel')).toHaveText('2026');

  // Et le lien racine ramène à Documents, sans paramètre.
  await page.getByTestId('documents-fil').getByRole('link', { name: 'Documents' }).click();
  await expect(page.getByTestId('documents-titre')).toHaveText('Documents');
  await expect(page).toHaveURL(/\/documents$/);
  await expect(page.locator('[data-fil] a')).toHaveCount(0);
});
