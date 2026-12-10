import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter } from './connexion';

/**
 * Oracle du lot v2-listes — composition SharePoint fine des écrans de listes.
 *
 * Ce parcours mesure ce que les règles R1..R6 ne voient pas : la grammaire des écrans.
 *   - Bibliothèque : barre de commandes en tête, colonne de sélection, menu « … » par ligne
 *     (Ouvrir, Télécharger, Partager, Historique des versions, Déplacer), volet de détails au clic,
 *     choix des colonnes affichées mémorisé par utilisateur.
 *   - Recherche : saisie en tête, facettes dans un volet « Filtrer », chemin du dossier dans le
 *     résultat, menu de ligne et volet de détails.
 *   - À traiter : file compacte à gauche, document et classement proposé à droite ; le clavier
 *     (Entrée, →) reste le geste de contrôle.
 *   - Workflows : liste des circuits avec état, menu de ligne, création dans un volet à droite.
 *
 * Le comportement métier (validation, POST, droits) est prouvé par les oracles de secteur ; ici,
 * seule la composition est mesurée. Base gedv2_test, corpus synthétique, compte fictif.
 */

const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };

type Preparation = { jeton: string; a_classer: { id: number }; corbeille: { id: number }; archive: { id: number; relatif: string }; vue: { id: number } };

let prep: Preparation;

function preparerEcrans(): Preparation {
  return JSON.parse(execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { cwd: process.cwd(), env: ENV }).toString()) as Preparation;
}

function nettoyerEcrans(): void {
  execFileSync('php', ['tests/e2e/nettoyer-ecrans.php'], { cwd: process.cwd(), env: ENV });
}

// Machine chargée (serveur PHP mono-processus, autres agents) : budgets d'action explicites.
test.use({ actionTimeout: 30_000, navigationTimeout: 60_000 });
test.describe.configure({ mode: 'serial' });

// Une seule préparation pour les quatre écrans : les pièces synthétiques sont créées une fois puis
// retirées en fin de parcours. Deux préparations laisseraient dans le corpus des pièces sans `id`
// que `preparer-recherche.php` ne sait pas réindexer (défaut partagé connu de gedv2_test).
test.beforeAll(() => { prep = preparerEcrans(); });
test.afterAll(() => { nettoyerEcrans(); });

test.beforeEach(async ({ page }) => { await connecter(page); });

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

test('bibliothèque : commandes, menu de ligne, colonnes mémorisées et volet de détails', async ({ page }) => {
  const erreurs = surveillerConsole(page);

  // Les fonctions avancées de la liste (volet Filtrer, colonnes mémorisées, menu de ligne) restent
  // portées par l'écran historique `/explorateur` : le comportement mesuré est le même.
  const dossier = prep.archive.relatif.split('/').slice(0, -1).join('/');
  await page.goto(`/explorateur?dossier=${encodeURIComponent(dossier)}`);
  await expect(page.getByTestId('barre-commandes')).toBeVisible();
  // Verdict v5 : le choix des colonnes vit dans le volet Filtrer (icône de la barre).
  await page.getByTestId('documents-filtrer').click();
  await expect(page.getByTestId('action-colonnes')).toBeVisible();
  await expect(page.getByTestId('liste-documents')).toBeVisible();

  // Le menu « … » de la ligne porte les cinq actions de la bibliothèque SharePoint.
  await page.getByTestId(`menu-ligne-${prep.archive.id}`).click();
  await expect(page.getByTestId(`ligne-${prep.archive.id}-ouvrir`)).toBeVisible();
  await expect(page.getByTestId(`ligne-${prep.archive.id}-telecharger`)).toBeVisible();
  await expect(page.getByTestId(`ligne-${prep.archive.id}-partager`)).toBeVisible();
  await expect(page.getByTestId(`ligne-${prep.archive.id}-historique`)).toBeVisible();
  await expect(page.getByTestId(`ligne-${prep.archive.id}-deplacer`)).toBeVisible();

  // Choix des colonnes (cadre unique) : la colonne Dossier est visible par défaut, se masque, et le choix
  // survit au rechargement (mémorisé par navigateur).
  await page.getByTestId('action-colonnes').click();
  const colonneDossier = page.getByTestId('colonne-dossier');
  const enteteDossier = page.locator('[data-testid="explorateur-liste"] [data-colonne="dossier"]');
  await expect(colonneDossier).toBeChecked();
  await expect(enteteDossier).toBeVisible();
  await colonneDossier.uncheck();
  await expect(enteteDossier).toBeHidden();
  await page.reload();
  await expect(enteteDossier).toBeHidden();
  // Après rechargement, le volet Filtrer est refermé : on le rouvre pour retrouver les colonnes.
  await page.getByTestId('documents-filtrer').click();
  await page.getByTestId('action-colonnes').click();
  await expect(page.getByTestId('colonne-dossier')).not.toBeChecked();
  await page.getByTestId('colonne-dossier').check();
  await expect(enteteDossier).toBeVisible();

  // Un clic sur la ligne ouvre le volet de détails du document (sans passer par le titre).
  // Verdict v5 : la liste est une grille (plus de `td`) ; la cellule de titre garde le geste.
  await page.getByTestId(`ligne-${prep.archive.id}`).locator('[data-colonne="titre"]').click();
  // La vue mémorisée ajoute `details=1` : le document sélectionné reste la vérification.
  await expect(page).toHaveURL(new RegExp(`doc=${prep.archive.id}(&|$)`));
  await expect(page.getByTestId('volet-details')).toBeVisible();
  await expect(page.getByTestId('apercu-meta')).toContainText('Contrat');

  // Le module liste/volet est chargé sur TOUTES les pages : une ancre qui n'est pas un sélecteur
  // CSS valide (#2026) ne doit pas lever d'erreur ni empêcher l'écran de fonctionner.
  await page.goto('/documents#2026');
  await expect(page.getByTestId('barre-commandes')).toBeVisible();

  expect(erreurs, 'aucune erreur console').toEqual([]);
});

test('recherche : saisie en tête, volet Filtrer, chemin du dossier et menu de ligne', async ({ page }) => {
  const erreurs = surveillerConsole(page);
  const id = prep.archive.id;

  // La composition historique de la recherche (saisie en tête, volet Filtrer) reste servie par
  // la vue classique ; le gabarit transposé est vérifié par les parcours de Recherche.
  await page.goto(`/recherche?vue=classique&q=${prep.jeton}`);
  await expect(page.getByTestId('recherche-champ')).toBeVisible();
  await expect(page.getByTestId('action-rechercher')).toBeVisible();
  await expect(page.getByTestId('filtres')).toBeVisible();
  await expect(page.getByTestId(`resultat-${id}`)).toBeVisible();
  // La métadonnée montre le chemin des DOSSIERS avec des chevrons (maquette), jamais le fichier.
  await expect(page.getByTestId(`recherche-chemin-${id}`)).toContainText('2026 › Contrat › Partenaire_Fictif_SA');
  await expect(page.getByTestId(`recherche-chemin-${id}`)).not.toContainText('.pdf');

  // Le menu de ligne et le volet de détails d'un résultat.
  await page.getByTestId(`menu-resultat-${id}`).click();
  await expect(page.getByTestId(`resultat-${id}-ouvrir`)).toBeVisible();
  await expect(page.getByTestId(`resultat-${id}-telecharger`)).toBeVisible();
  await expect(page.getByTestId(`resultat-${id}-partager`)).toBeVisible();
  await expect(page.getByTestId(`resultat-${id}-historique`)).toBeVisible();
  await expect(page.getByTestId(`resultat-${id}-deplacer`)).toBeVisible();

  await page.getByTestId(`resultat-${id}`).locator('[data-colonne="type"]').click();
  await expect(page.getByTestId('details-recherche-titre')).toContainText(prep.jeton);
  await expect(page.getByTestId('details-recherche-chemin')).toContainText('2026/Contrat/Partenaire_Fictif_SA');

  // La sélection d'un résultat alimente la barre de commandes (pas une barre flottante) et vise le
  // premier résultat choisi : c'est la grammaire SharePoint, mesurée ici sur le DOM rendu. La case
  // n'est plus visible (maquette) : c'est le clic sur la ligne qui sélectionne.
  await page.getByTestId(`resultat-${id}`).locator('[data-colonne="type"]').click();
  const actionsSelection = page.locator('[data-testid="barre-commandes"] .selection-actions');
  await expect(actionsSelection).toBeVisible();
  await expect(page.getByTestId('selection-ouvrir')).toHaveAttribute('href', new RegExp(`/documents/${id}$`));
  await expect(page.getByTestId(`coche-resultat-${id}`)).toBeHidden();

  // Le volet de détails porte l'aperçu miniature du résultat, servi par la route de vignette.
  await expect(page.getByTestId('details-recherche-miniature')).toHaveAttribute('src', new RegExp(`/documents/${id}/miniature$`));

  expect(erreurs, 'aucune erreur console').toEqual([]);
});

test('à traiter : file compacte à gauche, pièce et proposition à droite, clavier conservé', async ({ page }) => {
  await page.goto('/a-traiter');
  await expect(page.getByTestId('ecran-a-traiter')).toBeVisible();
  await expect(page.getByTestId('bloc-file')).toBeVisible();
  await expect(page.getByTestId('formulaire-validation')).toBeVisible();
  await expect(page.getByTestId('champ-type')).toBeVisible();
  await expect(page.getByTestId('action-valider')).toContainText('Entrée');
  await expect(page.getByTestId('action-passer')).toContainText('→');

  // La composition est une rangée à TROIS colonnes : file bornée, aperçu et proposition élastiques
  // (le gabarit transposé porte la rangée ; les séparateurs ne sont pas des colonnes).
  const colonnes = await page.getByTestId('rangee-a-traiter').evaluate((el) => {
    const trouvees: Element[] = [];
    const parcourir = (noeud: Element) => {
      for (const enfant of [...noeud.children]) {
        if (!(enfant instanceof HTMLElement) || enfant.classList.contains('k-split')) continue;
        if (getComputedStyle(enfant).display === 'none') continue;
        if (getComputedStyle(enfant).display === 'contents') parcourir(enfant);
        else trouvees.push(enfant);
      }
    };
    parcourir(el);
    return trouvees.length;
  });
  expect(colonnes).toBe(3);
});

test('workflows : liste avec état, menu de ligne et création dans un volet à droite', async ({ page }) => {
  const erreurs = surveillerConsole(page);
  // L'ancien écran Workflows (création dans un volet) reste servi par `?classique=1`.
  await page.goto('/workflows?classique=1');
  await expect(page.getByTestId('volet-creation-circuit')).toBeVisible();
  await expect(page.getByTestId('action-nouveau-circuit')).toBeVisible();
  await expect(page.getByTestId('circuit-nom')).toBeVisible();

  // Un circuit réel : installer le gabarit, puis vérifier la ligne et son menu.
  const installation = page.getByTestId('action-installer-facture_a_seuil');
  if (await installation.count()) {
    await installation.click();
    // L'installation renvoie sur l'écran Workflows courant ; le parcours de l'ancien écran y revient.
    await page.goto('/workflows?classique=1');
  }
  const lignes = page.locator('[data-testid^="circuit-"][data-circuit-id]');
  await expect(lignes.first()).toBeVisible();
  const id = await lignes.first().getAttribute('data-circuit-id');
  expect(Number(id)).toBeGreaterThan(0);
  await expect(page.getByTestId(`etat-circuit-${id}`)).toBeVisible();
  await page.getByTestId(`menu-circuit-${id}`).click();
  await expect(page.getByTestId(`editer-circuit-${id}`)).toBeVisible();
  await expect(page.getByTestId(`detail-circuit-${id}-lien`)).toBeVisible();

  // « Voir les transitions » est une action de ligne : elle OUVRE le détail replié, elle ne laisse
  // pas l'utilisateur devant une ancre morte (le <details> restait fermé).
  await page.getByTestId(`detail-circuit-${id}-lien`).click();
  await expect(page.getByTestId(`detail-circuit-${id}`)).toHaveAttribute('open', '');
  await expect(page.getByTestId(`diagramme-circuit-${id}`)).toBeVisible();

  expect(erreurs, 'aucune erreur console').toEqual([]);
});
