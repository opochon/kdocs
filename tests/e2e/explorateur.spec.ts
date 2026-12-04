import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync, rmSync } from 'node:fs';
import { connecter } from './connexion';

/**
 * Porte E2E de la bibliothèque Documents (modèle SharePoint) : arbre, fil d'Ariane, liste triable et
 * paginée côté serveur, sélection multiple, barre de commandes contextuelle, menu « … » par ligne,
 * volet de filtres, vue vignettes, création de dossier, et aperçus PDF/Word/Excel du corpus SYNTHÉTIQUE
 * `tests/corpus/apercu` (aucune donnée réelle, aucun artefact `.apercu` commité).
 *
 * Le balisage a changé au lot v2-documents (Fluent 2 recomposé) ; les parcours vérifient les MÊMES
 * comportements (navigation, recherche, aperçu réel, chaque format rendu) plus les gestes de
 * bibliothèque. La préparation existante de Recherche reconstruit le fonds et son index avant la suite.
 */
const DELAI_PREPARATION_MS = 600_000;
const DOSSIER_E2E = 'E2E_Dossier_Bibliotheque';
// Dossier de travail du parcours d'arbre : le corpus de Recherche est PLAT (aucun sous-dossier), donc le
// parcours fabrique le sien, puis le retire. Le test ne dépend d'aucun reste d'une exécution précédente.
const DOSSIER_ARBRE = 'E2E_Arbre_Bibliotheque';

function preparerCorpus(): void {
  try {
    execFileSync('php', ['tests/e2e/preparer-recherche.php'], {
      cwd: process.cwd(),
      env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' },
      stdio: ['ignore', 'pipe', 'pipe'],
      timeout: DELAI_PREPARATION_MS,
    });
  } catch (erreur) {
    const echec = erreur as { stderr?: Buffer; stdout?: Buffer; message?: string };
    const cause = [echec.stderr?.toString().trim(), echec.stdout?.toString().trim(), echec.message]
      .filter(Boolean).join(' — ');
    throw new Error(`préparation du corpus impossible : ${cause || 'cause inconnue'}`);
  }
}

test.beforeAll(() => {
  test.setTimeout(DELAI_PREPARATION_MS);
  preparerCorpus();
});

test.afterAll(() => {
  // Les dossiers créés par le parcours sont retirés du corpus synthétique (le parcours les a créés, le
  // parcours les nettoie). Aucune donnée utilisateur n'est touchée. Le nettoyage du dossier d'arbre est
  // aussi fait dans le test lui-même ; il est répété ici pour couvrir une interruption au milieu du test.
  rmSync(`tests/corpus/apercu/documents/${DOSSIER_E2E}`, { recursive: true, force: true });
  rmSync(`tests/corpus/apercu/documents/${DOSSIER_ARBRE}`, { recursive: true, force: true });
});

test.beforeEach(async ({ page }) => { await connecter(page); });

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

async function rechercher(page: Page, valeur: string): Promise<void> {
  const champ = page.getByTestId('explorateur-recherche');
  // Attendre LA réponse de la liste pour CE filtre (débounce compris) : un délai fixe laissait la liste
  // vide quand le serveur mono-processus répondait après la course, et le clic suivant échouait sur un
  // élément absent. Le comportement vérifié ne change pas ; seule l'attente devient déterministe.
  const reponseListe = page.waitForResponse(
    (r) => r.url().includes('/explorateur/liste') && new URL(r.url()).searchParams.get('q') === valeur,
    { timeout: 15_000 },
  ).catch(() => null);
  await champ.fill(valeur);
  await reponseListe;
}

test('documents : arbre, liste, compteur et volet de filtres se chargent sans erreur console', async ({ page }) => {
  const erreurs = surveillerConsole(page);
  const reponse = await page.goto('/explorateur');

  expect(reponse?.status()).toBe(200);
  await expect(page.getByTestId('explorateur-arbre')).toBeVisible();
  await expect(page.getByTestId('explorateur-document-204')).toBeVisible();
  await expect(page.getByTestId('explorateur-compte')).toContainText('document');
  await expect(page.getByTestId('documents-nouveau')).toBeVisible();

  // Le volet de filtres regroupe les facettes CÔTÉ SERVEUR (il n'occupe plus une colonne de la liste).
  await page.getByTestId('documents-filtrer').click();
  await expect(page.getByTestId('documents-filtres')).toBeVisible();
  await expect(page.locator('[data-filtres] .filtre-valeur').first()).toBeVisible();
  await page.getByTestId('documents-filtrer').click();

  expect(erreurs, 'aucune erreur console').toEqual([]);
});

test('documents : le nœud de l’arbre se déplie et la ligne du dossier garde ses colonnes', async ({ page }) => {
  // Le fonds de Recherche est PLAT : l'arbre n'a aucun dossier au départ. Le parcours crée donc le sien
  // (avec un sous-dossier) dans le fonds synthétique, puis le retire : aucune dépendance à un artefact
  // laissé par une exécution précédente, et le dépliage a bien des enfants à charger.
  const racine = `tests/corpus/apercu/documents/${DOSSIER_ARBRE}`;
  mkdirSync(`${racine}/Enfant`, { recursive: true });
  try {
    await page.goto('/explorateur');

    // La ligne du dossier expose bien une colonne Modifié. Aucune date n'est inventée pour un dossier
    // sans pièce datée : la cellule est présente et vide. `title` porte le libellé complet (seul le Nom
    // peut s'ellipser).
    const ligneRacine = page.locator(`tbody tr[data-chemin="${DOSSIER_ARBRE}"]`).first();
    await expect(ligneRacine).toBeVisible();
    await expect(ligneRacine.locator('td.col-date')).toHaveCount(1);
    await expect(ligneRacine.locator('td.col-date')).toHaveText('');
    await expect(ligneRacine.locator('a.nom-lien')).toHaveAttribute('title', 'E2E Arbre Bibliotheque');

    // Déplier le nœud charge ses enfants À LA DEMANDE : il ne reste pas sur « Chargement… ».
    const noeud = page.locator(`fluent-tree-item[data-chemin="${DOSSIER_ARBRE}"]`).first();
    await expect(noeud).toBeVisible();
    await noeud.click();
    await expect(page.locator(`fluent-tree-item[data-chemin="${DOSSIER_ARBRE}/Enfant"]`).first()).toBeVisible();
    // Le nœud déplié n'a plus AUCUN enfant d'attente sans chemin : chaque enfant est un vrai dossier.
    await expect(noeud.locator(':scope > fluent-tree-item:not([data-chemin])')).toHaveCount(0);
    await expect(noeud.locator(':scope > fluent-tree-item[data-chemin]')).toHaveCount(1);
  } finally {
    rmSync(racine, { recursive: true, force: true });
  }
});

test('documents : la recherche filtre la liste côté serveur', async ({ page }) => {
  await page.goto('/explorateur');
  await expect(page.getByTestId('explorateur-document-204')).toBeVisible();

  await rechercher(page, 'maintenance');

  await expect(page.getByTestId('explorateur-document-204')).toBeVisible();
  await expect(page.getByTestId('explorateur-document-201')).toHaveCount(0);
  await expect(page.getByTestId('explorateur-compte')).not.toContainText('0 document');

  await rechercher(page, 'zzzintrouvable');
  await expect(page.getByTestId('explorateur-vide')).toBeVisible();
});

test('documents : la navigation clavier ouvre l’aperçu PDF', async ({ page }) => {
  await page.goto('/explorateur');
  await rechercher(page, 'maintenance');
  await page.getByTestId('explorateur-document-204').click();
  await expect(page.getByTestId('apercu-fiche-titre')).toContainText('Contrat de maintenance');

  const liste = page.getByTestId('explorateur-liste');
  await liste.focus();
  await liste.press('Home');
  await expect(page.getByTestId('apercu-fiche-titre')).toContainText('Contrat de maintenance');
  await liste.press('Enter');

  await expect(page.getByTestId('apercu-pdf')).toBeVisible();
  await expect(page.getByTestId('apercu-pdf-page')).toContainText('Page 1 / 3');
  await page.getByTestId('apercu-pdf').focus();
  await page.getByTestId('apercu-pdf').press('ArrowRight');
  await expect(page.getByTestId('apercu-pdf-page')).toContainText('Page 2 / 3');
});

test('documents : chaque type du corpus a un rendu (ou un message nommé)', async ({ page }) => {
  await page.goto('/explorateur');

  // PDF
  await rechercher(page, 'Contrat de maintenance');
  await page.getByTestId('explorateur-document-204').click();
  await expect(page.getByTestId('apercu-pdf')).toBeVisible();

  // PNG et JPG
  await rechercher(page, 'Facture PS');
  await page.getByTestId('explorateur-document-206').click();
  await expect(page.getByTestId('apercu-image')).toBeVisible();
  await rechercher(page, 'Recu R-2002');
  await page.getByTestId('explorateur-document-207').click();
  await expect(page.getByTestId('apercu-image')).toBeVisible();

  // TIFF : le serveur sert la conversion PNG existante
  await rechercher(page, 'energie');
  await page.getByTestId('explorateur-document-208').click();
  await expect(page.getByTestId('apercu-image')).toBeVisible();

  // Word .docx
  await rechercher(page, 'attestation');
  await page.getByTestId('explorateur-document-209').click();
  await expect(page.getByTestId('apercu-docx')).toBeVisible();

  // Excel .xlsx : onglet et tableau
  await rechercher(page, 'tableau');
  await page.getByTestId('explorateur-document-213').click();
  await expect(page.getByTestId('apercu-tableur')).toBeVisible();
  await expect(page.getByTestId('apercu-feuille-0')).toBeVisible();

  // ODT : chaîne serveur existante (PDF si LibreOffice, sinon message nommé)
  await rechercher(page, 'police');
  await page.getByTestId('explorateur-document-210').click();
  await expect(page.getByTestId('apercu-pdf').or(page.getByTestId('apercu-message'))).toBeVisible();
});

test('documents : sélection multiple, barre contextuelle et menu « … » par ligne', async ({ page }) => {
  await page.goto('/explorateur');
  await expect(page.getByTestId('explorateur-document-204')).toBeVisible();

  // Modèle SharePoint : les commandes de sélection restent DANS la barre, grisées tant que rien n'est choisi.
  for (const commande of ['documents-telecharger', 'documents-deplacer', 'documents-renommer', 'documents-supprimer']) {
    await expect(page.getByTestId(commande)).toBeVisible();
    await expect(page.getByTestId(commande)).toHaveAttribute('disabled', '');
  }

  const cases = page.locator('tbody input[data-case]');
  await cases.nth(0).check();
  await cases.nth(1).check();
  await expect(page.getByTestId('documents-selection')).toHaveText('2 sélectionnés');
  await expect(page.getByTestId('documents-deplacer')).not.toHaveAttribute('disabled', '');
  await expect(page.getByTestId('documents-supprimer')).not.toHaveAttribute('disabled', '');
  // Télécharger et Renommer ne s'appliquent qu'à UNE pièce : le refus est visible, pas silencieux.
  await expect(page.getByTestId('documents-renommer')).toHaveAttribute('disabled', '');

  // Le menu « … » est porté hors du tableau (une seule commande par ligne, R2).
  await page.locator('tbody [data-menu]').first().click();
  const menu = page.locator('[data-menu-ligne]');
  await expect(menu).toBeVisible();
  await expect(menu.locator('button')).toHaveCount(7);
  await expect(menu).toContainText('Ouvrir');
  await expect(menu).toContainText('Historique des versions');
  await expect(menu).toContainText('Supprimer');
  await page.keyboard.press('Escape');
  await expect(menu).toBeHidden();

  // Vue vignettes / liste : même contenu, autre présentation.
  await page.getByTestId('documents-vue-vignettes').click();
  await expect(page.locator('.vignette').first()).toBeVisible();
  await page.getByTestId('documents-vue-liste').click();
  await expect(page.getByTestId('explorateur-liste')).toBeVisible();
});

test('documents : la vue Vignettes montre la première page, chargée paresseusement', async ({ page }) => {
  await page.goto('/explorateur');
  await expect(page.getByTestId('explorateur-document-204')).toBeVisible();
  await page.getByTestId('documents-vue-vignettes').click();

  const carte = page.getByTestId('explorateur-vignette-204');
  await expect(carte).toBeVisible();
  const image = carte.locator('img.vignette-image');
  // La route de miniatures EXISTANTE est utilisée, et le chargement est paresseux : un dossier de
  // 100 pièces ne télécharge pas 100 vignettes avant d'avoir défilé.
  await expect(image).toHaveAttribute('src', /\/documents\/204\/miniature$/);
  await expect(image).toHaveAttribute('loading', 'lazy');
  await expect.poll(async () => image.evaluate((e) => (e as HTMLImageElement).naturalWidth)).toBeGreaterThan(0);

  // Cadre à ratio fixe (A4 portrait) et titre SOUS la vignette : la grille ne saute pas à l'arrivée
  // de l'image, et le document se reconnaît à sa première page.
  const cadre = carte.locator('.vignette-cadre');
  const boite = await cadre.boundingBox();
  expect(boite).not.toBeNull();
  expect((boite?.height ?? 0)).toBeGreaterThan(boite?.width ?? 0);
  const titre = await carte.locator('.vignette-nom').textContent();
  expect((titre ?? '').length).toBeGreaterThan(0);
  const basImage = (await image.boundingBox())?.y ?? 0;
  const hautTitre = (await carte.locator('.vignette-nom').boundingBox())?.y ?? 0;
  expect(hautTitre, 'le titre est sous la vignette').toBeGreaterThan(basImage);
});

test('documents : « Nouveau → Dossier » crée un dossier réel et le montre dans la liste', async ({ page }) => {
  await page.goto('/explorateur');
  await page.getByTestId('documents-nouveau').click();
  await page.getByTestId('documents-nouveau-dossier').click();
  await expect(page.getByTestId('dossier-nom')).toBeVisible();
  await page.getByTestId('dossier-nom').fill(DOSSIER_E2E);
  await page.getByTestId('dossier-creer').click();
  await page.waitForLoadState('load');

  await expect(page.locator('tbody tr[data-testid="arbre-dossier"]', { hasText: 'E2E Dossier Bibliotheque' }))
    .toBeVisible();
  await expect(page.getByTestId('explorateur-compte')).toContainText('dossier');
});
