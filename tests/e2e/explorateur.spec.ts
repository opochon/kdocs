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

/**
 * Ouvre Documents sur une liste STABLE : le fonds de test est partagé par toute la suite e2e (des
 * centaines de pièces laissées par les autres parcours), donc « 204 » peut tomber au-delà de la page.
 * On filtre par son texte distinctif, ce qui rend le parcours indépendant de l'ordre des exécutions.
 */
async function ouvrirListe(page: Page) {
  const reponse = await page.goto('/documents');
  await rechercher(page, 'CM-2026-04');
  await expect(page.getByTestId('explorateur-document-204')).toBeVisible();

  return reponse;
}

async function rechercher(page: Page, valeur: string): Promise<void> {
  const champ = page.getByTestId('explorateur-recherche');
  // Verdict v5 : la recherche vit dans le volet Filtrer (l'icône de la barre). On l'ouvre d'abord ;
  // le comportement vérifié (frapper une recherche, attendre la liste) ne change pas.
  if (!(await champ.isVisible().catch(() => false))) await page.getByTestId('documents-filtrer').click();
  await expect(champ).toBeVisible();
  // Le cadre unique rend la liste côté serveur : Entrée applique le filtre et la page revient avec
  // `?q=…`. On attend CE chargement, jamais un délai fixe.
  await champ.fill(valeur);
  await Promise.all([
    page.waitForURL((adresse) => adresse.searchParams.get('q') === valeur, { timeout: 15_000 }),
    page.keyboard.press('Enter'),
  ]);
  await page.waitForLoadState('load');
}

/**
 * Mesure la barre de commandes rendue : deux groupes (actions / vue), chacun sur une ligne, et les
 * commandes « Filtrer » / « (i) » au bord droit. Une sélection peut faire passer le groupe de vue à la
 * ligne (deux rangées au total), mais jamais éclater un groupe ni perdre un contrôle.
 */
async function mesurerBarreCommandes(page: Page): Promise<{
  hauteur: number; rangees: number; ecartActions: number; ecartVue: number;
  droiteBarre: number; droiteFiltrer: number; droiteInfo: number;
  droiteSelection: number; droiteAnnuler: number; droiteBarreSelection: number; hauteurSelection: number;
}> {
  return page.evaluate(() => {
    const barre = document.querySelector('[data-testid="barre-commandes"]') as HTMLElement;
    const r = barre.getBoundingClientRect();
    const visibles = (selecteur: string): HTMLElement[] => [...barre.querySelectorAll(selecteur)]
      .filter((noeud) => {
        const el = noeud as HTMLElement;
        const style = getComputedStyle(el);
        const b = el.getBoundingClientRect();
        return style.display !== 'none' && style.visibility !== 'hidden' && b.width > 0 && b.height > 0;
      }) as HTMLElement[];
    const centre = (el: HTMLElement): number => {
      const b = el.getBoundingClientRect();
      return b.top + b.height / 2;
    };
    const ecart = (els: HTMLElement[]): number => {
      const centres = els.map(centre);
      return centres.length > 1 ? Math.round(Math.max(...centres) - Math.min(...centres)) : 0;
    };
    const actions = visibles('.commandes-actions > *');
    const vue = visibles('.commandes-vue > *');
    const centres = [...actions, ...vue].map(centre).sort((a, b) => a - b);
    let rangees = centres.length > 0 ? 1 : 0;
    for (let i = 1; i < centres.length; i++) if (centres[i] - centres[i - 1] > 8) rangees += 1;
    const filtrer = (document.querySelector('[data-testid="documents-filtrer"]') as HTMLElement).getBoundingClientRect();
    const info = (document.querySelector('[data-testid="documents-info"]') as HTMLElement).getBoundingClientRect();
    const selection = (document.querySelector('[data-testid="documents-selection"]') as HTMLElement | null);
    const barreSelection = document.querySelector('[data-testid="barre-selection"]') as HTMLElement | null;
    const annuler = document.querySelector('[data-testid="selection-annuler"]') as HTMLElement | null;
    // Sans sélection, la barre contextuelle n'existe pas : mesurer 0 plutôt que jeter.
    const rectSelection = barreSelection ? barreSelection.getBoundingClientRect()
      : (selection ? selection.getBoundingClientRect() : r);
    const rAnnuler = annuler ? annuler.getBoundingClientRect() : rectSelection;
    // Le compteur a SON rectangle (à gauche) ; la barre de sélection est le conteneur (largeur totale).
    const rectCompteur = selection ? selection.getBoundingClientRect() : rectSelection;
    return {
      hauteur: Math.round(r.height),
      rangees,
      ecartActions: ecart(actions),
      ecartVue: ecart(vue),
      droiteBarre: Math.round(r.right),
      droiteFiltrer: Math.round(filtrer.right),
      droiteInfo: Math.round(info.right),
      droiteSelection: Math.round(rectCompteur.right),
      droiteAnnuler: Math.round(rAnnuler.right),
      droiteBarreSelection: Math.round(rectSelection.right),
      hauteurSelection: Math.round(rectSelection.height),
    };
  });
}

async function verifierBarreCommandes(page: Page, largeur: number, avecSelection: boolean): Promise<void> {
  const barre = page.getByTestId('barre-commandes');
  await expect(barre.locator('.commandes-actions').getByTestId('documents-nouveau')).toBeVisible();
  await expect(barre.locator('.commandes-vue').getByTestId('documents-filtrer')).toBeVisible();
  const mesure = await mesurerBarreCommandes(page);
  // La barre de commandes PERMANENTE ne change pas avec la sélection : une rangée, bornée.
  expect(mesure.hauteur, `barre de commandes bornée à ${largeur} px`).toBeLessThanOrEqual(46);
  expect(mesure.rangees, `au plus deux rangées à ${largeur} px`).toBeLessThanOrEqual(2);
  expect(mesure.ecartActions, `groupe d'actions sur une ligne à ${largeur} px`).toBeLessThanOrEqual(8);
  expect(mesure.ecartVue, `groupe de vue sur une ligne à ${largeur} px`).toBeLessThanOrEqual(8);
  expect(mesure.droiteInfo, `bouton (i) au bord droit à ${largeur} px`)
    .toBeGreaterThanOrEqual(mesure.droiteBarre - 9);
  // Verdict v5 : entre Filtrer et (i) vit le menu « … » des services (Charger, Vues, Déposer).
  // Filtrer reste dans le groupe de droite, à une largeur de bouton près du bord.
  expect(mesure.droiteFiltrer, `Filtrer dans le groupe de droite à ${largeur} px`)
    .toBeGreaterThanOrEqual(mesure.droiteBarre - 80);
  if (avecSelection) {
    // Barre de sélection DISTINCTE (contrat v5) : « N document(s) sélectionné(s) » à gauche,
    // les actions au milieu, « Annuler la sélection » au bord droit ; sa hauteur reste bornée.
    // Une rangée quand la place suffit, deux sinon (sept actions + compteur + Annuler) : jamais plus.
    expect(mesure.hauteurSelection, `barre de sélection bornée à ${largeur} px`).toBeLessThanOrEqual(96);
    // Bord droit de la barre, rembourrage (12 px) près : « Annuler la sélection » ferme la rangée.
    expect(mesure.droiteAnnuler, `Annuler la sélection au bord droit à ${largeur} px`)
      .toBeGreaterThanOrEqual(mesure.droiteBarreSelection - 14);
    expect(mesure.droiteSelection, `compteur de sélection à gauche à ${largeur} px`)
      .toBeLessThanOrEqual(mesure.droiteBarreSelection - 200);
  }
}

test('documents : arbre, liste, compteur et volet de filtres se chargent sans erreur console', async ({ page }) => {
  const erreurs = surveillerConsole(page);
  // L'écran est servi par le cadre unique (maquette Main) : plus de testids de l'ancien moteur.
  const reponse = await ouvrirListe(page);

  expect(reponse?.status()).toBe(200);
  await expect(page.getByTestId('ecran-documents')).toBeVisible();
  await expect(page.getByTestId('explorateur-arbre')).toBeVisible();
  await expect(page.getByTestId('documents-titre')).toBeVisible();
  // Le compteur est calculé sur les lignes réellement rendues (jamais figé au nombre de la maquette).
  await expect(page.getByTestId('explorateur-compte')).toContainText('document');
  await expect(page.getByTestId('documents-filtrer')).toBeVisible();

  // Le volet de filtres s'ouvre sous la barre de commandes et se referme au second clic.
  await page.getByTestId('documents-filtrer').click();
  await expect(page.getByTestId('documents-filtres')).toBeVisible();
  await page.getByTestId('documents-filtrer').click();
  await expect(page.getByTestId('documents-filtres')).toBeHidden();

  expect(erreurs, 'aucune erreur console').toEqual([]);
});

test('documents : l’en-tête suit l’ordre dossier, icône, nom, émetteur, date, type', async ({ page }) => {
  await page.goto('/documents');
  await expect(page.getByTestId('ecran-documents')).toBeVisible();

  const entetes = (await page.locator('.kg-liste-entete > span').allTextContents())
    .map((texte) => texte.trim());
  // Colonne 0 : case à cocher ; 1 : dossier ; 2 : icône (vide, portée par la ligne) ; 3 : nom…
  expect(entetes[1], 'le dossier est une colonne à part').toBe('Dossier');
  expect(entetes[3], 'le nom du fichier vient après l’icône').toBe('Nom');
  expect(entetes[4]).toBe('Émetteur');
  expect(entetes[5]).toMatch(/^Date/);
  expect(entetes[6], 'le type est une colonne lisible').toBe('Type');
  expect(entetes[7]).toBe('Montant');
  expect(entetes[8]).toBe('Statut');
});

test('documents : le nœud de l’arbre se déplie et la ligne du dossier garde ses colonnes', async ({ page }) => {
  // Le fonds de Recherche est PLAT : l'arbre n'a aucun dossier au départ. Le parcours crée donc le sien
  // (avec un sous-dossier) dans le fonds synthétique, puis le retire : aucune dépendance à un artefact
  // laissé par une exécution précédente, et le dépliage a bien des enfants à charger.
  const racine = `tests/corpus/apercu/documents/${DOSSIER_ARBRE}`;
  mkdirSync(`${racine}/Enfant`, { recursive: true });
  try {
    await ouvrirListe(page);

    // La ligne du DOSSIER (div de la grille, cadre unique) garde ses colonnes : la colonne Date est
    // PRÉSENTE et VIDE (aucune date inventée), le nom est cliquable avec son libellé complet en title.
    const ligneRacine = page.locator(`[role="grid"] [data-chemin="${DOSSIER_ARBRE}"]`).first();
    await expect(ligneRacine).toBeVisible();
    await expect(ligneRacine.locator('[data-colonne="date"]')).toHaveCount(1);
    await expect(ligneRacine.locator('[data-colonne="date"]')).toHaveText('');
    await expect(ligneRacine.locator('a.nom-lien')).toHaveAttribute('title', 'E2E Arbre Bibliotheque');

    // ALIGNEMENT (11.12) : le nom du dossier est sous « Nom » et « Dossier » sous « Type », que la colonne
    // « Dossier » soit affichée ou repliée. Les lignes de dossiers arrivent après le repli : une cellule
    // en trop décalait toute la ligne (nom sous « Émetteur », type sous « Statut »).
    const gauche = async (l: import('@playwright/test').Locator): Promise<number> => (await l.boundingBox())?.x ?? -1;
    const enteteNom = page.locator('.kg-liste-entete > span:visible', { hasText: /^\s*Nom\s*$/ }).first();
    const enteteType = page.locator('.kg-liste-entete > span:visible', { hasText: /^\s*Type\s*$/ }).first();
    const typeDossier = ligneRacine.locator('span:visible', { hasText: /^Dossier$/ }).last();
    expect(Math.abs(await gauche(ligneRacine.locator('a.nom-lien')) - await gauche(enteteNom)), 'nom du dossier sous « Nom »').toBeLessThan(48);
    expect(Math.abs(await gauche(typeDossier) - await gauche(enteteType)), '« Dossier » sous « Type »').toBeLessThan(24);

    // VIGNETTES (11.12) : le dossier a aussi sa tuile, et aucune case ne déborde du contenu (une case de
    // vignette sans parent positionné recouvrait le logo).
    await page.goto('/documents?affichage=vignettes');
    const tuile = page.getByTestId(`tuile-dossier-${DOSSIER_ARBRE}`);
    await expect(tuile, 'tuile du dossier en mode Vignettes').toBeVisible();
    await expect(tuile).toContainText('E2E Arbre Bibliotheque');
    const logo = await page.getByTestId('logo-accueil').boundingBox();
    const casesSurLeLogo = await page.$$eval('.vignette-cadre input[type="checkbox"]', (cases, l) => cases.filter((c) => {
      const b = c.getBoundingClientRect();
      return l !== null && b.left < l.x + l.width && b.top < l.y + l.height;
    }).length, logo);
    expect(casesSurLeLogo, 'aucune case de vignette sur le logo').toBe(0);
    await tuile.click();
    await page.waitForLoadState('load');
    expect(new URL(page.url()).searchParams.get('dossier')).toBe(DOSSIER_ARBRE);
    await page.goto('/documents?affichage=liste');
    await expect(ligneRacine).toBeVisible();

    // Le nœud de l'arbre se déplie par son chevron : l'enfant est déjà chargé (rendu serveur).
    const noeud = page.locator(`[role="treeitem"][data-chemin="${DOSSIER_ARBRE}"]`).first();
    await expect(noeud).toBeVisible();
    await noeud.locator('button[aria-label="Déplier"]').click();
    // L'arbre est PLAT dans le DOM (une ligne = un `treeitem`, retrait croissant) : la hiérarchie se
    // lit à l'indentation, pas à l'imbrication. On vérifie donc que l'enfant est PLUS indenté.
    const enfant = page.locator(`[role="treeitem"][data-chemin="${DOSSIER_ARBRE}/Enfant"]`).first();
    await expect(enfant).toBeVisible();
    const retrait = async (l: import('@playwright/test').Locator): Promise<number> =>
      l.evaluate((e) => Number.parseFloat(getComputedStyle(e as HTMLElement).paddingLeft) || 0);
    expect(await retrait(enfant), 'l’enfant est indenté sous son dossier').toBeGreaterThan(await retrait(noeud));

    // La ligne de dossier est actionnable : elle ouvre le dossier (le cadre unique navigue par l'URL).
    await ligneRacine.locator('a.nom-lien').click();
    await page.waitForLoadState('load');
    expect(new URL(page.url()).searchParams.get('dossier')).toBe(DOSSIER_ARBRE);  } finally {
    rmSync(racine, { recursive: true, force: true });
  }
});

test('documents : trois volets redimensionnables, sans débordement (R12) ni chevauchement d’arbre (R13)', async ({ page }) => {
  // Le fonds de Recherche est PLAT : deux dossiers synthétiques (dont un nom très long) donnent à
  // l'arbre de vraies lignes à mesurer. Le second est retiré par ce parcours ; le premier par afterAll.
  const racine = `tests/corpus/apercu/documents/${DOSSIER_ARBRE}`;
  const autre = `${DOSSIER_ARBRE}_nom_tres_long_pour_eprouver_l_ellipse`;
  mkdirSync(`${racine}/Enfant`, { recursive: true });
  mkdirSync(`tests/corpus/apercu/documents/${autre}`, { recursive: true });
  try {
    await ouvrirListe(page);
    await expect(page.getByTestId('explorateur-document-204')).toBeVisible();
    await expect(page.getByTestId('menu')).toBeVisible();

  // Le volet de détails est CONTEXTUEL : il s'ouvre sur la pièce choisie (le modèle SharePoint
  // n'affiche pas de volet vide). On ouvre donc le contrat 204 avant de mesurer les trois volets.
  await page.getByTestId('explorateur-document-204').click();
  await page.waitForLoadState('load');

  // Les trois volets du modèle SharePoint : arbre dans le rail, liste au centre, détails à droite.
  for (const volet of ['explorateur-arbre', 'liste-documents', 'volet-details']) {
    await expect(page.getByTestId(volet)).toBeVisible();
  }

  // R12 : aucun conteneur principal ni volet ne déborde horizontalement (hors défilement volontaire).
  const debordements = await page.evaluate(() => {
    const selecteurs = ['main.contenu', '.app-docs', '[data-volet]', '.liste-hote', '.rail', '.details', '[data-arbre]'];
    const ecarts: string[] = [];
    for (const selecteur of selecteurs) {
      for (const noeud of document.querySelectorAll(selecteur)) {
        const el = noeud as HTMLElement;
        const style = getComputedStyle(el);
        if (style.overflowX === 'auto' || style.overflowX === 'scroll') continue;
        if (el.scrollWidth > el.clientWidth + 2) ecarts.push(`${selecteur} déborde de ${el.scrollWidth - el.clientWidth} px`);
      }
    }
    return ecarts;
  });
  expect(debordements, 'R12 débordement-horizontal').toEqual([]);

  // R13 : une ligne d'arbre = une ligne, deux rectangles ne se recouvrent jamais (nom ellipsé + title).
  const chevauchements = await page.evaluate(() => {
    const lignes = [...document.querySelectorAll('[data-ligne-arbre]')]
      .filter((e) => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0; })
      .map((e) => e.getBoundingClientRect());
    const ecarts: string[] = [];
    for (let i = 0; i < lignes.length; i++) {
      for (let j = i + 1; j < lignes.length; j++) {
        const a = lignes[i]; const b = lignes[j];
        if (Math.min(a.right, b.right) - Math.max(a.left, b.left) > 4
          && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 4) {
          ecarts.push(`lignes ${i} et ${j} se recouvrent`);
        }
      }
    }
    return ecarts;
  });
  expect(chevauchements, 'R13 chevauchement-arbre').toEqual([]);
  // La ligne porte le libellé complet au survol, jamais un retour à la ligne.
  const nomArbre = page.locator('[data-ligne-arbre] .arbre-nom').first();
  await expect(nomArbre).toHaveAttribute('title', /.+/);
  expect(await nomArbre.evaluate((e) => getComputedStyle(e).whiteSpace)).toBe('nowrap');

  // Poignée : focusable, flèches = ±16 px, largeur mémorisée par utilisateur, double-clic = défaut.
  const poignee = page.getByTestId('poignee-arbre');
  await poignee.focus();
  const avant = Number(await poignee.getAttribute('aria-valuenow'));
  await poignee.press('ArrowRight');
  await expect(poignee).toHaveAttribute('aria-valuenow', String(avant + 16));
  const cle = await page.evaluate(() => `ged-largeurs:${document.body?.getAttribute('data-utilisateur') || 'anonyme'}:documents`);
  const memorise = await page.evaluate((k) => JSON.parse(localStorage.getItem(k) || 'null'), cle);
  expect(memorise?.arbre, 'largeur mémorisée après le geste clavier').toBe(avant + 16);
  await poignee.dblclick();
  await expect(poignee).toHaveAttribute('aria-valuenow', '228');
  } finally {
    rmSync(`tests/corpus/apercu/documents/${autre}`, { recursive: true, force: true });
  }
});

test('documents : la recherche filtre la liste côté serveur', async ({ page }) => {
  await ouvrirListe(page);
  await expect(page.getByTestId('explorateur-document-204')).toBeVisible();

  await rechercher(page, 'maintenance');

  await expect(page.getByTestId('explorateur-document-204')).toBeVisible();
  await expect(page.getByTestId('explorateur-document-201')).toHaveCount(0);
  // La recherche filtre réellement : le compteur n'annonce plus ZÉRO (motif ancré, sinon
  // « 10 documents » contient « 0 document » et l'assertion ne prouverait rien).
  await expect(page.getByTestId('explorateur-compte')).not.toHaveText(/^0 documents?/);

  await rechercher(page, 'zzzintrouvable');
  await expect(page.getByTestId('explorateur-vide')).toBeVisible();
  await expect(page.getByTestId('explorateur-vide')).toHaveText('Aucun document ne correspond à cette recherche.');
});

test('Documents affiche une seule page du PDF dans le volet et la remplace à la navigation', async ({ page }) => {
  await ouvrirListe(page);
  await page.getByTestId('explorateur-document-204').click();
  const volet = page.getByTestId('panneau-apercu');
  await expect(volet.getByTestId('visionneuse-canvas-1')).toHaveAttribute('data-rendu', '1');
  await expect(volet.locator('canvas')).toHaveCount(1);
  await expect(volet.getByRole('button', { name: 'Page précédente' })).toBeDisabled();
  await volet.getByRole('button', { name: 'Page suivante' }).click();
  await expect(volet.getByTestId('apercu-pdf-page')).toHaveText('Page 2 / 3');
  await expect(volet.getByTestId('visionneuse-canvas-2')).toHaveAttribute('data-rendu', '1');
  await expect(volet.locator('canvas')).toHaveCount(1);
  await volet.getByRole('button', { name: 'Page précédente' }).click();
  await expect(volet.getByTestId('visionneuse-canvas-1')).toHaveAttribute('data-rendu', '1');
  const [visionneuse] = await Promise.all([
    page.waitForEvent('popup'),
    volet.getByRole('button', { name: 'Ouvrir', exact: true }).click(),
  ]);
  await expect(visionneuse).toHaveURL(/\/documents\/204\/apercu$/);
});

test('documents : la navigation clavier ouvre l’aperçu PDF', async ({ page }) => {
  await ouvrirListe(page);
  // Recherche distinctive du contrat 204 : la navigation clavier « Home » doit rester sur CE document
  // (le corpus de démonstration porte d'autres pièces dont le texte contient « maintenance »).
  await rechercher(page, 'CM-2026-04');
  await page.getByTestId('explorateur-document-204').click();
  await expect(page.getByTestId('apercu-fiche-titre')).toContainText('Contrat de maintenance');

  const liste = page.getByTestId('explorateur-liste');
  await liste.focus();
  await liste.press('Home');
  await expect(page.getByTestId('apercu-fiche-titre')).toContainText('Contrat de maintenance');
  await liste.press('Enter');

  await expect(page.getByTestId('apercu-pdf')).toBeVisible();
  await expect(page.getByTestId('apercu-pdf-page')).toContainText('Page 1 / 3');

  // HE-060 : budget de PERCEPTION, mesuré dans le navigateur (le « ~2 s » constaté à l'œil).
  // La visionneuse horodate sa première page rendue depuis le début de la navigation.
  const racineApercu = page.getByTestId('apercu-pdf');
  await expect(racineApercu).toHaveAttribute('data-premier-rendu-ms', /\d+/, { timeout: 10_000 });
  const premierRendu = Number(await racineApercu.getAttribute('data-premier-rendu-ms'));
  expect(premierRendu, `premier rendu de l'aperçu sous 1,5 s (mesuré ${premierRendu} ms)`).toBeLessThan(1500);

  await page.getByTestId('apercu-pdf').focus();
  await page.getByTestId('apercu-pdf').press('ArrowRight');
  await expect(page.getByTestId('apercu-pdf-page')).toContainText('Page 2 / 3');
});

test('documents : chaque type du corpus a un rendu (ou un message nommé)', async ({ page }) => {
  await ouvrirListe(page);

  // PDF : recherche par le NUMÉRO du contrat 204 (distinctif ; le fonds e2e partagé contient des
  // doublons de démonstration portant le même titre).
  await rechercher(page, 'CM-2026-04');
  // Icône de CLASSE/TYPE (dépassement M-Files) : le jeton suit l'extension réelle du fichier.
  await expect(page.getByTestId('icone-204')).toHaveAttribute('data-type', 'PDF');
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
  // Un .docx s'annonce DOC, pas PDF : le jeton vient de l'extension réelle.
  await expect(page.getByTestId('icone-209')).toHaveAttribute('data-type', 'DOC');
  await page.getByTestId('explorateur-document-209').click();
  await expect(page.getByTestId('apercu-docx')).toBeVisible();
  await expect(page.locator('[data-details-apercu] section.docx:visible')).toHaveCount(1);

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
  await ouvrirListe(page);
  await expect(page.getByTestId('explorateur-document-204')).toBeVisible();
  // La sélection a besoin de DEUX pièces : la liste complète (le filtre de `ouvrirListe` n'en laisse
  // qu'une) et pas la première page seulement — les deux premières lignes suffisent.
  await page.goto('/documents');
  await expect(page.locator('[role="grid"] input[data-case]').nth(1)).toBeVisible();

  // Modèle SharePoint contextuel : sans sélection, les actions de sélection ne sont PAS affichées
  // (la barre reste compacte) ; elles apparaissent avec une ligne choisie.
  await expect(page.getByTestId('barre-commandes')).toHaveClass(/sans-selection/);
  for (const commande of ['documents-telecharger', 'documents-deplacer', 'documents-renommer', 'documents-supprimer']) {
    await expect(page.getByTestId(commande)).toBeHidden();
  }

  const cases = page.locator('[role="grid"] input[data-case]');
  await cases.nth(0).check();
  await cases.nth(1).check();
  await expect(page.getByTestId('documents-selection')).toHaveText('2 documents sélectionnés');
  await expect(page.getByTestId('barre-commandes')).not.toHaveClass(/sans-selection/);
  await expect(page.getByTestId('documents-telecharger')).toBeVisible();
  await expect(page.getByTestId('documents-deplacer')).not.toHaveAttribute('disabled', '');
  await expect(page.getByTestId('documents-supprimer')).not.toHaveAttribute('disabled', '');
  // Télécharger et Renommer ne s'appliquent qu'à UNE pièce : le refus est visible, pas silencieux.
  await expect(page.getByTestId('documents-renommer')).toHaveAttribute('disabled', '');

  // Le menu « … » est porté hors du tableau (une seule commande par ligne, R2) : on ouvre celui de
  // la PREMIÈRE ligne de la liste (la sélection porte sur les deux premières pièces).
  await page.locator('[role="grid"] [data-action="menu-ligne"]').first().click();
  const menu = page.locator('[data-menu-ligne-ouvert]');
  await expect(menu).toBeVisible();
  // Les SEPT actions de la grammaire SharePoint sont toujours là ; « Ouvrir dans Word » s'y ajoute
  // quand le serveur offre une édition depuis le poste (lot v5-edition-poste). Compter 7 en dur
  // faisait échouer le parcours dès qu'une pièce était ouvrable dans Word.
  for (const action of ['Ouvrir', 'Télécharger', 'Partager', 'Historique des versions',
    'Déplacer', 'Renommer', 'Mettre à la corbeille']) {
    await expect(menu).toContainText(action);
  }
  expect([7, 8]).toContain(await menu.locator('button').count());
  await expect(menu).toContainText('Ouvrir');
  await expect(menu).toContainText('Historique des versions');
  await expect(menu).toContainText(/corbeille|supprimer/i);
  await page.keyboard.press('Escape');
  await expect(menu).toBeHidden();

  // Vue vignettes / liste : même contenu, autre présentation.
  await page.getByTestId('documents-vue-vignettes').click();
  await expect(page.locator('.vignette').first()).toBeVisible();
  await page.getByTestId('documents-vue-liste').click();
  await expect(page.getByTestId('explorateur-liste')).toBeVisible();
});

test('documents : la vue Vignettes montre la première page, chargée paresseusement', async ({ page }) => {
  await ouvrirListe(page);
  await expect(page.getByTestId('explorateur-document-204')).toBeVisible();
  await page.getByTestId('documents-vue-vignettes').click();

  const carte = page.getByTestId('explorateur-vignette-204');
  await expect(carte).toBeVisible();
  // Chargement paresseux : la vignette n'est demandée QUE lorsque la carte entre dans la zone
  // observable. Le corpus de démonstration a ajouté des pièces avant elle : on l'amène à l'écran.
  await carte.scrollIntoViewIfNeeded();
  const image = carte.locator('img.vignette-image');
  // La route de miniatures EXISTANTE est utilisée, et le chargement est paresseux : un dossier de
  // 100 pièces ne télécharge pas 100 vignettes avant d'avoir défilé.
  await expect(image).toHaveAttribute('src', /\/documents\/204\/miniature$/);
  await expect(image).toHaveAttribute('loading', 'lazy');
  await expect.poll(async () => image.evaluate((e) => (e as HTMLImageElement).naturalWidth)).toBeGreaterThan(0);

  // Cadre à HAUTEUR FIXE (200 px en taille M) et titre SOUS la vignette : la grille ne saute pas à
  // l'arrivée de l'image, et le document se reconnaît à sa première page.
  const cadre = carte.locator('.vignette-cadre');
  const avant = await cadre.boundingBox();
  expect(avant).not.toBeNull();
  expect(Math.round(avant?.height ?? 0), 'cadre M à hauteur fixe').toBe(200);
  await expect.poll(async () => image.evaluate((e) => (e as HTMLImageElement).naturalWidth)).toBeGreaterThan(0);
  const apres = await cadre.boundingBox();
  expect(apres?.height, 'aucun saut de mise en page quand la miniature arrive').toBe(avant?.height);
  const titre = await carte.locator('.vignette-nom').textContent();
  expect((titre ?? '').length).toBeGreaterThan(0);
  const basImage = (await image.boundingBox())?.y ?? 0;
  const hautTitre = (await carte.locator('.vignette-nom').boundingBox())?.y ?? 0;
  expect(hautTitre, 'le titre est sous la vignette').toBeGreaterThan(basImage);
});

test('documents : les vignettes S / M / L changent de cadre et se mémorisent par utilisateur', async ({ page }) => {
  await ouvrirListe(page);
  await expect(page.getByTestId('explorateur-document-204')).toBeVisible();
  await page.getByTestId('documents-vue-vignettes').click();

  const carte = page.getByTestId('explorateur-vignette-204');
  await expect(carte).toBeVisible();
  const cadre = carte.locator('.vignette-cadre');
  // La grille est re-rendue à chaque changement de taille : on attend la hauteur voulue (jamais un
  // délai fixe), ce qui vérifie du même coup le cadre de chaque palier S / M / L.
  const hauteur = async (): Promise<number> => Math.round((await carte.locator('.vignette-cadre').boundingBox())?.height ?? 0);
  const attendreHauteur = async (px: number): Promise<void> => {
    await expect.poll(hauteur, { timeout: 5_000 }).toBe(px);
  };

  // M (défaut) : aperçu réel de la 1re page dans un cadre de 200 px.
  await expect(page.getByTestId('documents-taille-m')).toHaveAttribute('aria-pressed', 'true');
  await attendreHauteur(200);
  await expect(carte.locator('img.vignette-image')).toHaveCount(1);

  // S : l'icône du type remplace la miniature ; plus aucune image n'est demandée.
  await page.getByTestId('documents-taille-s').click();
  await expect(page.getByTestId('ecran-documents')).toHaveAttribute('data-taille', 's');
  await attendreHauteur(120);
  await expect(carte.locator('img.vignette-image')).toHaveCount(0);
  await expect(page.getByTestId('documents-taille-s')).toHaveAttribute('aria-pressed', 'true');

  // L : grand aperçu, cadre de 300 px.
  await page.getByTestId('documents-taille-l').click();
  await attendreHauteur(300);
  await expect(carte.locator('img.vignette-image')).toHaveCount(1);

  // Choix mémorisé POUR CE DOSSIER et ce compte : après un rechargement, l'écran revient
  // directement en Vignettes taille L (contrat v5), sans re-cliquer la bascule. Clé du cadre unique :
  // `ged:taille:<compte>:<dossier>` (le dossier racine est la chaîne vide).
  const cle = await page.evaluate(() => `ged:taille:${document.body?.getAttribute('data-utilisateur') || ''}:`);
  expect(await page.evaluate((k) => localStorage.getItem(k), cle)).toBe('l');
  await page.reload();
  await expect(page.locator('[data-vignettes]')).toBeVisible();
  await expect(page.getByTestId('documents-vue-vignettes')).toHaveAttribute('aria-pressed', 'true');
  await expect(page.getByTestId('ecran-documents')).toHaveAttribute('data-taille', 'l');
  await expect(page.getByTestId('explorateur-vignette-204')).toBeVisible();
});

test('documents : « Nouveau → Dossier » crée un dossier réel et le montre dans la liste', async ({ page }) => {
  await ouvrirListe(page);
  await page.getByTestId('documents-nouveau').click();
  await page.waitForLoadState('load');
  await page.getByTestId('documents-nouveau-dossier').click();
  await expect(page.getByTestId('dossier-nom')).toBeVisible();
  await page.getByTestId('dossier-nom').fill(DOSSIER_E2E);
  await page.getByTestId('dossier-creer').click();
  await page.waitForLoadState('load');

  // Le dossier créé par l'écran est indexé : il apparaît comme LIGNE de la liste, sous son nom lisible.
  await expect(page.locator(`[role="grid"] [data-chemin="${DOSSIER_E2E}"] a.nom-lien`))
    .toHaveAttribute('title', 'E2E Dossier Bibliotheque');
});

test('documents : barre de commandes groupée et contextuelle à 1280 et 1440', async ({ page }) => {
  // Un dossier dans la liste élargit le compteur « N documents · 1 dossier ». On le crée par l'écran
  // (le geste invalide le cache de l'arbre), puis on mesure les deux largeurs du lot. Nettoyage
  // synthétique en fin de parcours.
  const nomDossier = 'E2E_Barre_Commandes';
  const racine = `tests/corpus/apercu/documents/${nomDossier}`;
  rmSync(racine, { recursive: true, force: true });
  try {
    await ouvrirListe(page);
    await page.getByTestId('documents-nouveau').click();
    // « Nouveau » NAVIGUE (`?nouveau=1`) : sans attendre le chargement, le clic suivant vise le menu
    // de la page précédente et la navigation en cours annule la création (dossier jamais créé).
    await page.waitForLoadState('load');
    await page.getByTestId('documents-nouveau-dossier').click();
    await expect(page.getByTestId('dossier-nom')).toBeVisible();
    await page.getByTestId('dossier-nom').fill(nomDossier);
    await page.getByTestId('dossier-creer').click();
    // La création recharge l'écran : attendre la LIGNE réelle (grille du cadre unique, dossier
    // cliquable sous son nom lisible) évite qu'un goto suivant n'interrompe le rechargement.
    await expect(page.locator(`[role="grid"] [data-chemin="${nomDossier}"] a.nom-lien`))
      .toHaveAttribute('title', 'E2E Barre Commandes');
    // La création recharge l'écran : on attend la fin du chargement avant le goto suivant, sinon la
    // navigation en cours est interrompue (ERR_ABORTED).
    await page.waitForLoadState('load');

    for (const largeur of [1280, 1440]) {
      await page.setViewportSize({ width: largeur, height: 900 });
      await ouvrirListe(page);
      await expect(page.getByTestId('explorateur-document-204')).toBeVisible();
      await expect(page.getByTestId('explorateur-compte')).toContainText('dossier');
      await expect(page.getByTestId('documents-nouveau')).toBeVisible();
      // Sans sélection : UNE rangée, actions à gauche, contrôles de vue à droite.
      await verifierBarreCommandes(page, largeur, false);

      // Avec une sélection, la barre est CONTEXTUELLE : les commandes générales laissent la place aux
      // actions de la sélection. Le groupe de vue reste visible (recherche, Liste/Vignettes, colonnes,
      // Filtrer, (i)) et peut passer ENTRE à la ligne, aligné à droite ; le compteur est au bord droit.
      await page.locator('[role="grid"] input[data-case]').first().check();
      await expect(page.getByTestId('documents-selection')).toHaveText('1 document sélectionné');
      // Contrat v5 : les commandes PERMANENTES ne disparaissent pas ; la sélection a sa propre barre.
      await expect(page.getByTestId('documents-nouveau')).toBeVisible();
      // Charger et Vues vivent dans le menu « … » (barre permanente réduite, lot v5-documents) :
      // on ouvre le menu et on vérifie que les commandes restent disponibles avec la sélection.
      await page.getByTestId('documents-plus').click();
      for (const commande of ['documents-charger', 'documents-vues']) {
        await expect(page.getByTestId(commande), `${commande} reste disponible avec la sélection`).toBeVisible();
      }
      await page.keyboard.press('Escape');
      await expect(page.getByTestId('barre-selection')).toBeVisible();
      for (const action of ['documents-ouvrir', 'documents-partager', 'documents-telecharger',
        'documents-deplacer', 'documents-classer', 'documents-renommer', 'documents-supprimer']) {
        await expect(page.getByTestId(action), `${action} visible avec la sélection`).toBeVisible();
      }
      // Le test historique « chaque type » clique une ligne puis recherche : ces deux contrôles ne
      // doivent jamais disparaître avec la sélection. La recherche est dans le volet Filtrer (v5).
      await page.getByTestId('documents-filtrer').click();
      await expect(page.getByTestId('explorateur-recherche')).toBeVisible();
      await page.getByTestId('documents-filtrer').click();
      await expect(page.getByTestId('documents-vue-vignettes')).toBeVisible();
      await verifierBarreCommandes(page, largeur, true);

      // Retour à la barre générale : même disposition, les commandes générales reviennent.
      await page.locator('[role="grid"] input[data-case]').first().uncheck();
      await expect(page.getByTestId('documents-nouveau')).toBeVisible();
      await expect(page.getByTestId('documents-ouvrir')).toBeHidden();
      await verifierBarreCommandes(page, largeur, false);
    }
  } finally {
    rmSync(racine, { recursive: true, force: true });
  }
});

/**
 * P1bis (constat Olivier 15:10) : le « + » de Bibliothèque crée un dossier (dialogue réel), la barre
 * de commandes porte une icône par action, les actions de sélection n'apparaissent qu'avec une
 * sélection, et un clic droit ouvre le menu de la GED (pas celui du navigateur).
 */
test('bibliothèque : « + » réel, icônes, actions de sélection contextuelles et menu GED au clic droit', async ({ page }) => {
  // Un dossier réel pour le clic droit (le corpus de Recherche est plat).
  const dossierMenu = 'tests/corpus/apercu/documents/E2E_Menu_Contexte';
  mkdirSync(`${dossierMenu}/Sous-dossier`, { recursive: true });
  await ouvrirListe(page);

  // 12b) La ligne d'un dossier porte une VRAIE icône (tracé SVG), jamais un emoji qui s'affiche
  // en carré vide selon la police du poste.
  const premiereLigneDossier = page.locator('.ligne-dossier').first();
  await expect(premiereLigneDossier).toBeVisible();
  await expect(premiereLigneDossier.getByTestId('icone-dossier')).toHaveCount(1);
  await expect(premiereLigneDossier.getByTestId('icone-dossier').locator('svg')).toHaveCount(1);

  // a) Le « + » ouvre le dialogue de création, il ne renvoie plus vers un ancien écran.
  await page.getByTestId('arbre-nouveau-dossier').click();
  const dialogue = page.getByTestId('dossier-dialogue');
  await expect(dialogue).toBeVisible();
  await expect(dialogue.getByTestId('dossier-nom')).toBeVisible();
  await dialogue.getByTestId('dossier-annuler').click();
  await expect(dialogue).toHaveCount(0);

  // b) Chaque commande visible porte une icône ET son libellé.
  const commandes = page.getByTestId('commandes-bibliotheque');
  await expect(commandes).toBeHidden();
  await page.getByTestId('documents-plus').click();
  await expect(commandes).toBeVisible();
  for (const testid of ['documents-vue-tous', 'documents-filtres-effacer', 'action-enregistrer-vue',
    'action-colonnes-menu', 'documents-renommer-administration', 'documents-nouveau-dossier-commande',
    'partager-copier']) {
    const commande = commandes.getByTestId(testid);
    await expect(commande).toBeVisible();
    await expect(commande.locator('svg')).toHaveCount(1);
    await expect(commande).not.toHaveText('');
  }

  await page.keyboard.press('Escape');
  await expect(commandes).toBeHidden();
  // Les actions de sélection sont masquées sans sélection, visibles avec une.
  await expect(page.getByTestId('commandes-lot')).toBeHidden();
  await page.locator('[role="grid"] input[data-case]').first().check();
  await expect(page.getByTestId('commandes-lot')).toBeVisible();

  // c) Clic droit sur un dossier : le menu GED s'ouvre et propose la création d'un sous-dossier.
  await page.locator('[data-ligne-arbre]').first().click({ button: 'right' });
  const menu = page.getByTestId('menu-contextuel');
  await expect(menu).toBeVisible();
  await expect(menu.getByTestId('menu-contextuel-nouveau-dossier')).toBeVisible();
  await expect(menu.getByTestId('menu-contextuel-ouvrir-dossier')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(menu).toHaveCount(0);

  // Clic droit sur un document : le menu de la GED, jamais celui du navigateur.
  await page.locator('[data-ged-id]').first().click({ button: 'right' });
  await expect(page.getByTestId('menu-contextuel')).toBeVisible();
  for (const testid of ['menu-contextuel-ouvrir', 'menu-contextuel-renommer', 'menu-contextuel-deplacer',
    'menu-contextuel-version', 'menu-contextuel-telecharger', 'menu-contextuel-copier',
    'menu-contextuel-corbeille']) {
    await expect(page.getByTestId(testid)).toBeVisible();
  }
  rmSync(dossierMenu, { recursive: true, force: true });
});

test('documents : une ligne par document sur poste, montants au format suisse 1\'243.15 (avis 14.12)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/documents?recursif=1');
  const lignes = page.locator('[role="grid"] .kg-cols-documents.k-row:has([data-testid^="explorateur-document-"])');
  await expect(lignes.first()).toBeVisible();
  const mesures = await lignes.evaluateAll((els) => els.slice(0, 20).map((l) => {
    const cellules = [...l.children].filter((c) => c.tagName === 'SPAN' && !c.classList.contains('kg-badge'));
    return {
      enLigne: cellules.every((c) => getComputedStyle(c).whiteSpace === 'nowrap'),
      titreUneLigne: (() => { const t = l.querySelector('[data-colonne="titre"] a span'); return !t || t.getBoundingClientRect().height <= 22; })(),
      typeInfobulle: (() => { const t = l.children[6] as HTMLElement | undefined; return !t || t.textContent === '' || t.title === t.textContent; })(),
      montant: (l.children[7]?.textContent || '').trim(),
    };
  }));
  for (const m of mesures) {
    expect(m.enLigne, 'aucune cellule ne passe à la ligne').toBe(true);
    expect(m.titreUneLigne, 'le nom tient sur une ligne').toBe(true);
    expect(m.typeInfobulle, 'le type tronqué garde son infobulle').toBe(true);
    if (m.montant !== '') expect(m.montant).toMatch(/^-?\d{1,3}('\d{3})*\.\d{2}( [A-Z]{3})?$/);
  }
});

test('documents : le compteur nomme dossiers et documents, sans « 0 document » devant des dossiers', async ({ page }) => {
  await page.goto('/documents');
  const sousTitre = page.locator('main h1').locator('xpath=following-sibling::*[1]');
  await expect(sousTitre).toBeVisible();
  const texte = (await sousTitre.innerText()).trim();
  const dossiers = await page.locator('[role="grid"] .ligne-dossier').count();
  if (dossiers > 0) {
    expect(texte).toContain(`${dossiers} dossier`);
    expect(texte).not.toMatch(/^0 document/);
  } else {
    expect(texte).toMatch(/^\d+ documents?$/);
  }
});
