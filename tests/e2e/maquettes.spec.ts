import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { ouvrirAdministration, ouvrirMenuCompte } from './connexion';

/**
 * Contrat visuel des six écrans maîtres (lot MAQUETTES). Chaque écran : répond, se désigne, ne produit
 * aucune erreur console, tient dans la fenêtre sans défilement horizontal, et laisse une capture de référence
 * (claire et sombre) dans var/captures pour la revue humaine.
 */
const ecrans = [
  { nom: 'a-traiter', url: '/a-traiter', testid: 'ecran-a-traiter' },
  { nom: 'documents', url: '/documents', testid: 'ecran-documents' },
  { nom: 'recherche', url: '/recherche?q=maintenance', testid: 'ecran-recherche' },
  { nom: 'fiche', url: '/documents/201', testid: 'ecran-document' },
  { nom: 'workflows', url: '/workflows', testid: 'ecran-workflows' },
  { nom: 'application', url: '/application', testid: 'ecran-application' },
];

async function connecter(page: Page): Promise<void> {
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill('testeur@gedv2.test');
  await page.getByTestId('mot-de-passe-connexion').fill('MotDePasse-Test-2026!');
  await page.getByTestId('action-connexion').click();
  await expect(page).toHaveURL(/\/a-traiter$/);
}

test.beforeAll(() => {
  execFileSync('php', ['tests/e2e/preparer-recherche.php'], {
    cwd: process.cwd(),
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' },
  });
});
test.beforeEach(async ({ page }) => { await connecter(page); });

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

for (const e of ecrans) {
  test(`écran ${e.nom} : répond, sans erreur, sans défilement horizontal`, async ({ page }) => {
    const erreurs = surveillerConsole(page);
    const debut = Date.now();
    const rep = await page.goto(e.url);
    expect(rep?.status()).toBe(200);
    await expect(page.getByTestId(e.testid)).toBeVisible();
    expect(Date.now() - debut, 'écran en moins de 1,5 s').toBeLessThan(1500);
    const deborde = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
    expect(deborde, 'aucun défilement horizontal de la page').toBe(false);
    expect(erreurs, 'aucune erreur console').toEqual([]);
    await page.screenshot({ path: `var/captures/${e.nom}-clair.png` });
    await page.emulateMedia({ colorScheme: 'dark' });
    await page.screenshot({ path: `var/captures/${e.nom}-sombre.png` });
  });
}

test('menu : chaque entrée mène à son écran', async ({ page }) => {
  await page.goto('/a-traiter');
  for (const [menu, ecran] of [['menu-explorateur', 'ecran-documents'], ['menu-recherche', 'ecran-recherche'],
    ['menu-workflows', 'ecran-workflows'], ['menu-application', 'ecran-application'], ['menu-a-traiter', 'ecran-a-traiter']]) {
    if (menu === 'menu-workflows') await ouvrirMenuCompte(page);
    if (menu === 'menu-application') await ouvrirAdministration(page);
    await page.getByTestId(menu).click();
    await expect(page.getByTestId(ecran)).toBeVisible();
  }
});

test('menu : Administration est fermée par défaut, mémorisée par compte, et chaque écran est à deux clics', async ({ page }) => {
  const ecransAdmin = [
    ['/metadonnees', 'menu-metadonnees'],
    ['/administration/comptes', 'menu-comptes'],
    ['/depot-fileserver', 'menu-depot-fileserver'],
    ['/journaux', 'menu-journaux'],
    ['/instantanes', 'menu-instantanes'],
    ['/coffre', 'menu-coffre'],
    ['/application', 'menu-application'],
  ];
  // État de repos : le groupe est fermé ; sur un écran d'administration, le résumé porte le repère.
  // (Le parcours précédent a pu mémoriser « ouvert » pour ce compte : on referme par le geste réel.)
  let rep = await page.goto(ecransAdmin[0][0]);
  expect(rep?.status()).toBe(200);
  let details = page.locator('nav.rail details.kg-rail__admin');
  if (await details.evaluate((n) => (n as HTMLDetailsElement).open)) {
    const fermeture = page.waitForResponse((r) => r.url().includes('/reglages/rail-administration'));
    await page.getByTestId('menu-administration').click();
    expect((await fermeture).ok()).toBe(true);
  }
  await expect(details).not.toHaveAttribute('open', '');
  await expect(details.locator('summary')).toHaveAttribute('aria-current', 'page');
  await expect(page.locator('nav.rail').getByTestId(ecransAdmin[0][1])).toBeHidden();
  await expect(page.locator('nav.rail [aria-current="page"]:visible')).toHaveCount(1);

  // Un clic ouvre le groupe (deuxième clic = l'écran) et le choix est mémorisé pour ce compte.
  const enregistrement = page.waitForResponse((r) => r.url().includes('/reglages/rail-administration'));
  await page.getByTestId('menu-administration').click();
  expect((await enregistrement).ok()).toBe(true);
  await expect(details).toHaveAttribute('open', '');
  await expect(details.locator('summary')).not.toHaveAttribute('aria-current', 'page');
  await expect(page.locator('nav.rail').getByTestId(ecransAdmin[0][1])).toBeVisible();
  await expect(page.locator('nav.rail').getByTestId(ecransAdmin[0][1])).toHaveAttribute('aria-current', 'page');
  await expect(page.locator('nav.rail [aria-current="page"]:visible')).toHaveCount(1);

  // Le choix ouvert suit le compte sur les écrans d'administration suivants.
  for (const [url, entree] of ecransAdmin.slice(1)) {
    rep = await page.goto(url);
    expect(rep?.status()).toBe(200);
    details = page.locator('nav.rail details.kg-rail__admin');
    await expect(details).toHaveAttribute('open', '');
    await expect(page.locator('nav.rail').getByTestId(entree)).toHaveAttribute('aria-current', 'page');
    await expect(page.locator('nav.rail').getByTestId(entree)).toBeVisible();
    await expect(page.locator('nav.rail [aria-current="page"]:visible')).toHaveCount(1);
  }

  // Un écran de travail garde le groupe ouvert tant que le compte ne le referme pas.
  await page.goto('/documents');
  details = page.locator('nav.rail details.kg-rail__admin');
  await expect(details).toHaveAttribute('open', '');
  const fermeture = page.waitForResponse((r) => r.url().includes('/reglages/rail-administration'));
  await page.getByTestId('menu-administration').click();
  expect((await fermeture).ok()).toBe(true);
  await expect(details).not.toHaveAttribute('open', '');
  await expect(details.locator('summary')).not.toHaveAttribute('aria-current', 'page');
  await page.reload();
  await expect(page.locator('nav.rail details.kg-rail__admin')).not.toHaveAttribute('open', '');
});

test('à traiter : le bilan est visible, le dossier d’ingestion jamais', async ({ page }) => {
  await page.goto('/a-traiter');
  await expect(page.getByTestId('bilan-auto')).toContainText('Classés automatiquement');
  await expect(page.getByTestId('bilan-a-controler')).toContainText('À contrôler');
  await expect(page.getByTestId('bilan-en-cours')).toContainText('En cours de lecture');
  await expect(page.locator('body')).not.toContainText(/consume|storage\//i);
});

// Le comportement clavier (Entrée = valider la pièce, → = passer au suivant) est prouvé par l'oracle
// `tests/e2e/a-traiter.spec.ts`, sur un fonds d'essai déposé via le Socle. Ici, le contrat visuel : les
// gestes sont offerts sous le titre, sans écrire.
test('à traiter : les gestes de contrôle sont offerts (Entrée / →)', async ({ page }) => {
  await page.goto('/a-traiter');
  await expect(page.getByTestId('action-valider')).toBeVisible();
  await expect(page.getByTestId('action-valider')).toContainText('Entrée');
  await expect(page.getByTestId('action-passer')).toBeVisible();
  await expect(page.getByTestId('action-passer')).toContainText('→');
});

test('recherche : Ctrl+K depuis n’importe quel écran, terme surligné', async ({ page }) => {
  await page.goto('/documents');
  await page.keyboard.press('Control+k');
  await expect(page.getByTestId('recherche-globale-champ')).toBeFocused();
  await page.keyboard.type('maintenance');
  await page.keyboard.press('Enter');
  await expect(page.getByTestId('ecran-recherche')).toBeVisible();
  await expect(page.locator('mark').first()).toHaveText(/maintenance/i);
});

test('fiche : le titre et les champs réels remplacent les valeurs de la maquette', async ({ page }) => {
  // Le gabarit de la maquette est généré : ses textes figés sont remplacés par les valeurs du
  // fournisseur (data-maquette-fiche) sur les éléments VISIBLES. Document 201 du corpus de test.
  await page.goto('/documents/201');
  await expect(page.locator('main h1')).toHaveText('Facture AN-5001');
  await expect(page).toHaveTitle('Facture AN-5001 · K-GED');
  // Les champs RÉELS : le formulaire éditable porte le vrai titre (repère stable du champ d'objet).
  await expect(page.getByTestId('titre-objet-champ')).toHaveValue('Facture AN-5001');
  await expect(page.getByRole('textbox', { name: 'Type', exact: true })).toHaveValue('Facture');
  await expect(page.locator('main')).not.toContainText('Contrat de maintenance informatique 2027');
  // L'aperçu est le FICHIER réel servi par Ged\Apercu (plus la pièce de la maquette).
  const apercu = page.getByTestId('apercu');
  await expect(apercu).toHaveAttribute('data-src', '/documents/201/apercu/fichier');
  await expect(page.locator('[data-testid="visionneuse-canvas-1"][data-rendu="1"]')).toBeVisible();
  await expect(page.getByTestId('visionneuse-page')).toHaveText(/^page 1 \/ \d+$/);
});

test('fiche : les onglets changent le panneau', async ({ page }) => {
  await page.goto('/documents/201');
  await page.getByTestId('onglet-versions').click();
  await expect(page.getByTestId('panneau-versions')).toBeVisible();
  await expect(page.getByTestId('panneau-metadonnees')).toBeHidden();
});

test('partages : l’état vide appartient à la liste, jamais au-dessus de l’en-tête', async ({ page }) => {
  // Un filtre sans partageur rend la liste vide : le message de compatibilité doit vivre DANS
  // la liste des partages, pas avant l'en-tête commun.
  await page.goto('/partages-avec-moi?partageur=Aucun%20partageur');
  const entete = page.getByTestId('entete-partages');
  await expect(entete).toContainText('Partagé le');
  const positions = await entete.locator('span').evaluateAll(xs => xs.slice(1, 6).map(x => x.getBoundingClientRect().x));
  expect(positions.every((x, i) => !i || x > positions[i - 1])).toBe(true);
  for (const action of ['ouvrir', 'telecharger', 'ajouter', 'masquer']) {
    await expect(page.getByTestId('partages-' + action)).toBeDisabled();
  }
  const vide = page.getByTestId('partages-vide');
  await expect(vide).toBeVisible();
  expect(await vide.evaluate((el) => Boolean(el.closest('main')))).toBe(true);
  // Le conteneur défilant de la maquette porte une CLASSE (`kg-overflow-auto`), pas un style en ligne.
  expect(await vide.evaluate((el) => {
    const style = window.getComputedStyle(el.parentElement);
    return style.overflowY === 'auto' || style.overflowY === 'scroll';
  })).toBe(true);
});

test('partages : l’onglet actif est celui de la source affichée', async ({ page }) => {
  // `?onglet=par-moi` rend les partages émis : le soulignement doit suivre la source,
  // sinon l'écran affiche « Par moi » sous un onglet « Avec moi » actif.
  await page.goto('/partages-avec-moi?onglet=par-moi');
  const parMoi = page.getByTestId('onglet-partages-par-moi');
  const avecMoi = page.getByTestId('onglet-partages-avec-moi');
  await expect(parMoi).toHaveAttribute('aria-selected', 'true');
  await expect(avecMoi).toHaveAttribute('aria-selected', 'false');
  // Le soulignement ACTIF se lit au style calculé : le gabarit de la maquette marque l'onglet par une classe,
  // pas par une couleur en ligne — les deux onglets doivent donc différer visuellement.
  const bordureActive = await parMoi.evaluate((el) => getComputedStyle(el).borderBottomColor);
  const bordureInactive = await avecMoi.evaluate((el) => getComputedStyle(el).borderBottomColor);
  expect(bordureActive).not.toBe(bordureInactive);
  // La troisième colonne porte le destinataire : elle s'appelle « Partagé avec », pas « Partagé par ».
  await expect(page.locator('main span').filter({ hasText: /^Partagé avec$/ })).toHaveCount(1);
  await expect(page.locator('main span').filter({ hasText: /^Partagé par$/ })).toHaveCount(0);
});

test('garde : une page inconnue est refusée et la cause est nommée', async ({ page }) => {
  // Depuis le lot « adresse inconnue → 404 » (70ea0eb), une route non déclarée est une PAGE
  // INTROUVABLE nommée, pas un refus 403 : c'est la règle actuelle du produit. Le test garde son
  // intention : la réponse est refusée, l'étape et la cause sont lisibles, jamais un 500 muet.
  const rep = await page.goto('/nulle-part');
  expect(rep?.status()).toBe(404);
  await expect(page.getByTestId('erreur-etape')).toContainText('GET /nulle-part');
  await expect(page.getByTestId('erreur-cause')).toContainText('Cette page n’existe pas');
});

test('Documents sur téléphone : dossiers, actions et filtres repliables', async ({ page }) => {
  await page.setViewportSize({ width: 412, height: 839 });
  await page.goto('/documents');
  for (const [bouton, cible] of [['arbre-mobile', 'volet-arbre'], ['actions-mobile', 'commandes-bibliotheque'], ['documents-filtrer', 'documents-filtres']]) {
    await expect(page.getByTestId(cible)).toBeHidden();
    const position = await page.locator('main').boundingBox();
    await page.getByTestId(bouton).click();
    await expect(page.getByTestId(cible)).toBeVisible();
    if (bouton === 'arbre-mobile') {
      await expect(page.getByTestId(cible)).toHaveCSS('position', 'fixed');
      expect(await page.locator('main').boundingBox()).toEqual(position);
    }
    await page.getByTestId(bouton).click();
    await expect(page.getByTestId(cible)).toBeHidden();
  }
  await expect(page.locator('.kg-cols-documents.k-row').first()).toBeInViewport({ ratio: 1 });
  const ligne = page.locator('.kg-cols-documents.k-row').first();
  await expect(ligne.locator('[data-colonne="dossier"]')).toHaveCount(1);
  const emetteur = (await ligne.locator('[data-colonne="emetteur"]').boundingBox())!;
  const date = (await ligne.locator('[data-colonne="date"]').boundingBox())!;
  expect(emetteur.width).toBeGreaterThan(100);
  expect(emetteur.x + emetteur.width).toBeLessThanOrEqual(date.x);
  const caseLigne = (await ligne.getByRole('checkbox').boundingBox())!;
  expect(Math.min(caseLigne.width, caseLigne.height)).toBeGreaterThanOrEqual(44);
  await ligne.getByRole('button', { name: "Plus d'actions" }).click();
  const menu = page.locator('[data-menu-ligne-ouvert]');
  await expect(menu).toBeInViewport({ ratio: 1 });
  const basMenu = await menu.evaluate(el => el.getBoundingClientRect().bottom);
  expect(basMenu).toBeLessThanOrEqual((await page.locator('.kg-rail').boundingBox())!.y);
  await page.keyboard.press('Escape');
  await expect(menu).toBeHidden();
  await page.getByTestId('actions-mobile').click();
  await expect(page.getByTestId('ouvrir-par-defaut')).toBeVisible();
  await page.getByRole('button', { name: 'Vignettes', exact: true }).click();
  await expect(page.getByTestId('documents-sous-titre')).toHaveText(/^[1-9]\d* document/);
});

test('Recherche : un document Word propose le téléchargement sans erreur PDF', async ({ page }) => {
  // Simuler un résultat Word sur le corpus de recherche synthétique.
  await page.route('**/recherche-maquette.js*', async route => {
    const reponse = await route.fetch();
    await route.fulfill({ response: reponse, body: `
      {
        const noeud = document.querySelector('[data-maquette-recherche]');
        const meta = JSON.parse(noeud.dataset.maquetteRecherche);
        for (const id of Object.keys(meta.extensions)) meta.extensions[id] = 'docx';
        noeud.dataset.maquetteRecherche = JSON.stringify(meta);
      }
    ` + await reponse.text() });
  });
  await page.goto('/recherche?q=maintenance');
  await expect(page.getByTestId('recherche-apercu-indisponible')).toContainText('DOCX');
  await expect(page.getByTestId('details-recherche-telecharger')).toBeVisible();
  await expect(page.getByTestId('recherche-apercu-visionneuse')).toHaveCount(0);
});

test('À traiter : les actions précèdent la proposition et Entrée respecte le menu du compte', async ({ page }) => {
  await page.goto('/a-traiter');
  await page.getByTestId('pourquoi-resume').click();
  const proposition = page.getByTestId('bloc-suggere');
  await expect(proposition).toBeVisible();
  expect((await page.getByTestId('action-valider').boundingBox())!.y).toBeLessThan((await proposition.boundingBox())!.y);
  await expect(page.getByTestId('bilan-auto').locator('.valeur')).toHaveCSS('margin-right', '6px');
  await page.setViewportSize({ width: 412, height: 839 });
  await expect(page.locator('[data-raccourcis]')).toBeHidden();
  const validations: string[] = [];
  page.on('request', requete => {
    if (/\/a-traiter\/\d+\/valider$/.test(new URL(requete.url()).pathname)) validations.push(requete.url());
  });
  await page.getByTestId('utilisateur').press('Enter');
  await expect(page.getByTestId('avatar-deconnecter')).toBeInViewport({ ratio: 1 });
  await page.getByTestId('avatar-deconnecter').press('Enter');
  await expect(page).toHaveURL(/\/connexion/);
  expect(validations).toEqual([]);
});

test('Corbeille : conservation expliquée et aucune sélection à vide', async ({ page }) => {
  await page.goto('/corbeille');
  const conservation = page.getByTestId('corbeille-conservation');
  await expect(conservation).toBeVisible();
  await expect(conservation).toContainText('Les documents restent ici jusqu’à leur restauration ou leur purge.');
  await expect(conservation).toContainText('Vous pouvez purger les documents non protégés.');
  await expect(conservation).toContainText('Un gel juridique ou un scellement actif interdit la purge.');
  await expect(page.getByTestId('corbeille-vide')).toBeVisible();
  await expect(page.getByTestId('corbeille-vide')).toContainText('La corbeille est vide');
  const dessin = await page.getByTestId('corbeille-vide').evaluate(el => getComputedStyle(el, '::before').backgroundImage);
  expect(dessin).toContain('svg');
  await expect(page.getByTestId('corbeille-tout-selectionner')).toBeDisabled();
  await expect(page.getByTestId('corbeille-liste')).toBeHidden();
  await expect(page.getByTestId('corbeille-restaurer-selection')).toBeHidden();
});

test('Métadonnées : initialisation et champs sans jargon', async ({ page }) => {
  await page.goto('/metadonnees');
  await expect(page.getByTestId('action-poser-graine')).toHaveText('Initialiser les types par défaut');
  await expect(page.getByTestId('formule-graine')).not.toContainText(/idempotent|graine/i);
  await expect(page.getByTestId('formule-graine')).toHaveCSS('padding-top', '16px');
  await expect(page.locator('[data-testid="champs-vides"], .kg-cols-champs.k-row').first()).toBeVisible();
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(page.getByRole('button', { name: 'Renommer', exact: true })).toBeInViewport();
  await expect(page.getByRole('button', { name: 'Désactiver', exact: true })).toBeInViewport();
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
  for (const creation of ['type', 'champ']) {
    const formulaire = page.getByTestId('formulaire-nouveau-' + creation);
    await expect(formulaire).toBeHidden();
    await page.locator('[aria-controls="creation-' + creation + '"]').click();
    await expect(formulaire).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(formulaire).toBeHidden();
  }
});
