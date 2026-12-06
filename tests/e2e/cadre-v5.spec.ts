import { test, expect } from '@playwright/test';
import { connecter } from './connexion';
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';

// Le corpus semé est l'autorité pour le chemin : une racine composée de dossiers
// n'est pas une liste vide à ignorer. Aucun identifiant ni nom de pièce n'est figé.
function dossierDesPieces(): string {
  const preparation = JSON.parse(readFileSync('var/e2e-ecrans.json', 'utf8'));
  return String(preparation.a_classer.relatif).replace(/\/[^/]+$/, '');
}

function documentsDuDossier(dossier = dossierDesPieces()): string {
  return `/documents?dossier=${encodeURIComponent(dossier)}`;
}

/**
 * Bibliothèque historique `/explorateur` : les fonctions absentes du gabarit
 * transposé (modification en masse, largeurs de volets au clavier, mémoire de
 * présentation par dossier, rechargement de l'arbre par JSON) RESTENT
 * atteignables là. Mêmes vérifications, même fonds, seul l'adresse change.
 */
function documentsClassiques(dossier = dossierDesPieces()): string {
  return `/explorateur?dossier=${encodeURIComponent(dossier)}`;
}

test.beforeAll(() => {
  execFileSync('php', ['tests/e2e/preparer-ecrans.php'], {
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' },
    timeout: 120_000,
    stdio: 'pipe',
  });
});
test.beforeEach(async ({ page }) => { await connecter(page); });

test('le cadre v5 est identique sur les routes existantes et porte le build dans le haut', async ({ page }) => {
  // Décision d'Olivier du 05.12 (contradiction tranchée dans templates/layout.twig et
  // docs/rapports/v5-brancher-documents.md, demande hors secteur nº 6) : le numéro de build
  // rc2_AAMMJJ_HHMM DOIT être visible dans l'en-tête commun, à côté du nom du produit.
  // La règle v5 antérieure (« sans build dans le haut ») est remplacée par celle-ci.
  let menuReference: string[] | undefined;
  for (const route of ['/tableau-de-bord', '/documents', '/recherche', '/favoris', '/application']) {
    await page.goto(route);
    const entete = page.locator('header.top');
    await expect(entete).toBeVisible();
    // Les deux en-têtes communs (layout historique et composant transposé) exposent le build avec
    // un testid préfixé `produit-version` : même règle, même vérification sur toutes les routes.
    const version = entete.locator('[data-testid^="produit-version"]');
    await expect(version).toBeVisible();
    await expect(version).toHaveText(/(?:rc\d+|dev)_\d{6}_\d{4}/);
    await expect(entete.getByTestId('recherche-globale-champ')).toBeVisible();
    await page.keyboard.press('Control+k');
    await expect(page.getByTestId('recherche-globale-champ')).toBeFocused();
    const menu = page.locator('nav.rail[data-testid="menu"]');
    // Verdict v5 : Administration est repliée en UNE entrée (details fermé). On ne lit donc que les
    // entrées VISIBLES : les liens d'administration existent dans le DOM mais s'ouvrent d'un clic.
    const textes = await menu.locator(':scope > a, :scope > details > summary').evaluateAll((liens) => liens
      .map((a) => {
        const copie = a.cloneNode(true) as HTMLElement;
        copie.querySelectorAll('svg,.compte,.chevron').forEach((n) => n.remove());
        return (copie.textContent || '').trim();
      }));
    // Le menu suit le droit de CHAQUE route : ce compte porte `application:administrer` mais pas
    // `archivage:consulter`, donc « Archives » est absent (la route répond 403, vérifié juste après).
    // C'est le lien mort d'avant ce correctif. Les 16 routes mesurées par `verifier-ecrans.mjs` le sont
    // avec un compte administrateur complet : « Archives » y est présent et mesuré.
    expect(textes).toEqual([
      'Accueil', 'À traiter', 'Documents', 'Recherche', 'Partagés avec moi', 'Mon espace', 'Workflows',
      'Corbeille', 'Administration',
    ]);
    await expect(page.getByTestId('menu-administration')).toBeVisible();
    await expect(page.getByTestId('menu-reglages')).toHaveCount(0);
    await expect(page.getByTestId('menu-archives')).toHaveCount(0);
    if (menuReference === undefined) {
      // Preuve que l'absence du lien n'est pas un oubli : c'est bien la route qui refuserait.
      expect((await page.request.get('/archives')).status()).toBe(403);
    }
    if (menuReference) expect(textes).toEqual(menuReference);
    else menuReference = textes;
    // Une seule entrée ACTIVE VISIBLE : sur un écran d'administration, le groupe replié porte
    // lui-même le repère, et l'entrée réelle (cachée) garde le sien pour le lecteur d'écran.
    await expect(menu.locator('[aria-current="page"]:visible')).toHaveCount(1);
  }
});

test('Nouveau ouvre les trois destinations du contrat v5, et le dépôt les sert', async ({ page }) => {
  // Cadre v5 : le « Nouveau » de l'en-tête COMMUN est un menu (data-bs-toggle), plus un lien nu.
  // Le contrat vérifié ne change pas : les trois destinations sont présentes et câblées, la route
  // du dépôt les sert toujours et les notifications restent accessibles.
  await page.goto('/tableau-de-bord');
  await expect(page.getByTestId('depot-global-nouveau')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Notifications', exact: true })).toBeVisible();
  await page.getByTestId('depot-global-nouveau').click();
  await expect(page.getByTestId('depot-global-fichiers')).toBeVisible();
  await expect(page.getByTestId('depot-global-dossier')).toBeVisible();
  await expect(page.getByTestId('cadre-nouveau-dossier')).toHaveAttribute('href', '/documents?creer=dossier');
  await expect(page.getByTestId('depot-global-modele')).toHaveAttribute('href', '/modeles');

  await page.goto('/deposer');
  await expect(page.getByTestId('ecran-deposer')).toBeVisible({ timeout: 15_000 });
  await expect(page.getByTestId('depot-global-nouveau')).toBeVisible();
  await expect(page.getByTestId('depot-global-fichiers')).toHaveCount(1);
});

test('consulter une ligne ne coche pas ; la sélection a sa barre et se réinitialise', async ({ page }) => {
  await page.goto(documentsDuDossier());
  const cases = page.locator('input[data-case]');
  await expect(cases.first()).toBeVisible();
  await expect(page.locator('input[data-case]:checked')).toHaveCount(0);
  const ligne = page.locator('[data-testid^="explorateur-document-"]').first();
  const id = await cases.first().getAttribute('data-case');
  await ligne.click();
  await expect(page.locator('input[data-case]:checked')).toHaveCount(0);
  await expect(page.getByTestId('volet-details')).toBeVisible();
  const selection = page.locator('[data-actions-selection]');
  await expect(selection).toBeHidden();
  await cases.first().check();
  await expect(selection).toBeVisible();
  await expect(selection).toContainText(/1 document(?:\(s\))? sélectionné/);
  await page.locator('[data-selection-annuler]').click();
  await expect(page.locator('input[data-case]:checked')).toHaveCount(0);
  await expect(selection).toBeHidden();
  await page.getByTestId(`coche-doc-${id}`).check();
  await page.reload();
  await expect(page.locator('input[data-case]:checked')).toHaveCount(0);
  await expect(selection).toBeHidden();
});

test('Tout le résultat filtré est annulé quand la page revient du cache navigateur', async ({ page }) => {
  await page.goto(documentsClassiques());
  await page.locator('input[data-case]').first().check();
  await page.getByTestId('coche-tout-resultat').check();
  await expect(page.getByTestId('coche-tout-resultat')).toBeChecked();
  // Le navigateur restaure le DOM avant pageshow sur un retour bfcache.
  await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
  await expect(page.getByTestId('coche-tout-resultat')).not.toBeChecked();
  await expect(page.locator('input[data-case]:checked')).toHaveCount(0);
  await expect(page.getByTestId('barre-masse')).toBeHidden();
  await expect(page.locator('[data-actions-selection]')).toBeHidden();
});

test('Tout le résultat filtré ne se transporte pas dans un autre dossier', async ({ page }) => {
  await page.goto(documentsClassiques());
  await page.locator('input[data-case]').first().check();
  await page.getByTestId('coche-tout-resultat').check();
  await expect(page.getByTestId('coche-tout-resultat')).toBeChecked();
  await page.locator('[data-fil] a').last().click();
  await expect(page.getByTestId('coche-tout-resultat')).not.toBeChecked();
  await expect(page.locator('input[data-case]:checked')).toHaveCount(0);
  await expect(page.getByTestId('barre-masse')).toBeHidden();
  await expect(page.locator('[data-actions-selection]')).toBeHidden();
});

test('Liste, Vignettes et tailles S/M/L sont mémorisées par dossier et par utilisateur', async ({ page }) => {
  const pieces = dossierDesPieces();
  const parent = pieces.slice(0, pieces.lastIndexOf('/'));
  await page.goto(documentsClassiques(pieces));
  await expect(page.getByTestId('documents-vue-liste')).toHaveAttribute('aria-pressed', 'true');
  await page.getByTestId('documents-vue-vignettes').click();
  await expect(page.locator('[data-vignettes]')).toBeVisible();
  const tailles: number[] = [];
  for (const taille of ['s', 'm', 'l']) {
    await page.getByTestId(`documents-taille-${taille}`).click();
    await expect(page.getByTestId(`documents-taille-${taille}`)).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByTestId('ecran-documents')).toHaveAttribute('data-taille', taille);
    const carte = page.locator('[data-vignettes] .vignette[data-id]').first();
    await expect(carte).toBeVisible();
    // La taille se lit au cadre de la vignette (hauteur fixe par palier) : c'est ce que voit l'utilisateur.
    tailles.push((await carte.locator('.vignette-cadre').boundingBox())!.height);
  }
  expect(tailles[0]).toBeLessThan(tailles[1]);
  expect(tailles[1]).toBeLessThan(tailles[2]);
  await page.reload();
  await expect(page.getByTestId('documents-vue-vignettes')).toHaveAttribute('aria-pressed', 'true');
  await expect(page.getByTestId('documents-taille-l')).toHaveAttribute('aria-pressed', 'true');

  // Un AUTRE dossier garde SA présentation : Liste et taille M, jamais celles du dossier précédent.
  await page.goto(documentsClassiques(parent));
  await expect(page.getByTestId('documents-vue-liste')).toHaveAttribute('aria-pressed', 'true');
  await expect(page.getByTestId('documents-taille-m')).toHaveAttribute('aria-pressed', 'true');
  await page.getByTestId('documents-vue-vignettes').click();
  await page.getByTestId('documents-taille-s').click();
  await page.goto(documentsClassiques(pieces));
  await expect(page.getByTestId('documents-taille-l')).toHaveAttribute('aria-pressed', 'true');
  await expect(page.getByTestId('documents-vue-vignettes')).toHaveAttribute('aria-pressed', 'true');

  // Le même navigateur et le même localStorage, mais un autre compte rendu par le
  // serveur : seule l'identité de présentation est simulée, aucun droit n'est accordé.
  await page.route('**/explorateur?**', async (route) => {
    const reponse = await route.fetch();
    const html = (await reponse.text()).replace(/data-utilisateur="[^"]*"/, 'data-utilisateur="oracle-second-compte"');
    await route.fulfill({ response: reponse, body: html });
  });
  await page.goto(documentsClassiques(pieces));
  await expect(page.getByTestId('documents-vue-liste')).toHaveAttribute('aria-pressed', 'true');
  await expect(page.getByTestId('documents-taille-m')).toHaveAttribute('aria-pressed', 'true');
});

test('les deux volets se redimensionnent au clavier et conservent leur largeur après rechargement', async ({ page }) => {
  await page.goto(documentsClassiques());
  const ouvrir = async () => {
    const ligne = page.locator('tr[data-id]').first();
    await expect(ligne).toBeVisible();
    await ligne.locator('td').nth(2).click();
    await expect(page.getByTestId('volet-details')).toBeVisible();
  };
  await ouvrir();
  const attentes: { nom: string; largeur: number; valeur: string }[] = [];
  for (const [nom, touche] of [['arbre', 'ArrowRight'], ['details', 'ArrowLeft']]) {
    const volet = nom === 'arbre' ? page.locator('nav.rail') : page.locator('[data-details]');
    const prise = page.getByTestId(`poignee-${nom}`);
    const avant = (await volet.boundingBox())!.width;
    await prise.focus();
    await page.keyboard.press(touche);
    const valeur = await prise.getAttribute('aria-valuenow');
    const apres = (await volet.boundingBox())!.width;
    expect(apres).toBeGreaterThan(avant + 10);
    attentes.push({ nom, largeur: apres, valeur: valeur! });
  }
  await page.reload();
  await ouvrir();
  for (const { nom, largeur, valeur } of attentes) {
    await expect(page.getByTestId(`poignee-${nom}`)).toHaveAttribute('aria-valuenow', valeur);
    const volet = nom === 'arbre' ? page.locator('nav.rail') : page.locator('[data-details]');
    expect((await volet.boundingBox())!.width).toBeCloseTo(largeur, 0);
  }
});

test('le volet expose quatre onglets et le clavier active un seul panneau', async ({ page }) => {
  await page.goto(documentsClassiques());
  const ligne = page.locator('tr[data-id]').first();
  await expect(ligne).toBeVisible();
  await ligne.locator('td').nth(2).click();
  const volet = page.getByTestId('volet-details');
  const onglets = volet.getByRole('tab');
  await expect(onglets).toHaveText(['Aperçu', 'Propriétés', 'Accès', 'Versions']);
  await onglets.first().focus();
  for (const [touche, libelle] of [['ArrowRight', 'Propriétés'], ['ArrowRight', 'Accès'], ['End', 'Versions'], ['Home', 'Aperçu']]) {
    await page.keyboard.press(touche);
    const actif = volet.getByRole('tab', { name: libelle, exact: true });
    await expect(actif).toBeFocused();
    await expect(actif).toHaveAttribute('aria-selected', 'true');
    await expect(volet.locator('[role="tab"][aria-selected="true"]')).toHaveCount(1);
    await expect(volet.locator('[role="tabpanel"]:visible')).toHaveCount(1);
    const panneau = await actif.getAttribute('aria-controls');
    await expect(page.locator(`#${panneau}`)).toBeVisible();
  }
  await expect(page.locator('input[data-case]:checked')).toHaveCount(0);
});

test('les colonnes configurables distinguent Facture et Courrier et alignent le montant CHF', async ({ page }) => {
  // Sonde du composant générique, indépendante des colonnes métier de Documents.
  // Le même module doit accepter les profils des prochains lots sans connaître leurs types.
  await page.goto('/aide');
  const fixture = (numero: number) => `<!doctype html><html lang="fr"><head>
    <link rel="stylesheet" href="/assets/vendor/fluentui/fluent-clair.css">
    <link rel="stylesheet" href="/assets/css/fluent-ged.css"></head>
    <body data-utilisateur="oracle-profils-colonnes">
      <div data-colonnes-menu="facture"><label>Montant CHF
        <input type="checkbox" data-testid="oracle-facture-montant" data-colonne-case="montant" checked>
      </label></div>
      <table data-colonnes-liste="facture" class="table table-dense table-collante"><thead><tr>
        <th>Émetteur</th><th>N° — titre</th><th>Date</th><th data-colonne="montant">Montant CHF</th><th>Statut</th>
      </tr></thead><tbody><tr><td>Fournisseur Fictif SA</td><td>F-001 — Entretien fictif</td><td>04.12.2026</td>
        <td data-colonne="montant" class="montant-chf">1 234.50</td><td>Validé</td>
      </tr></tbody></table>
      <div data-colonnes-menu="courrier"><label>Date
        <input type="checkbox" data-testid="oracle-courrier-date" data-colonne-case="date" checked>
      </label></div>
      <table data-colonnes-liste="courrier" class="table"><thead><tr>
        <th>Expéditeur</th><th>Titre</th><th data-colonne="date">Date</th>
      </tr></thead><tbody><tr><td>Association Fictive</td><td>Invitation fictive</td><td data-colonne="date">04.12.2026</td></tr></tbody></table>
      <script type="module" src="/assets/js/ui/liste-volet.js?oracle-profils=${numero}"></script>
    </body></html>`;
  await page.setContent(fixture(1), { waitUntil: 'networkidle' });
  const facture = page.locator('[data-colonnes-liste="facture"]');
  const courrier = page.locator('[data-colonnes-liste="courrier"]');
  await expect(facture.locator('th')).toHaveText(['Émetteur', 'N° — titre', 'Date', 'Montant CHF', 'Statut']);
  await expect(courrier.locator('th')).toHaveText(['Expéditeur', 'Titre', 'Date']);
  await expect(facture.locator('td.montant-chf')).toHaveCSS('text-align', 'right');
  await expect(facture.locator('th').first()).toHaveCSS('position', 'sticky');
  await page.getByTestId('oracle-facture-montant').uncheck();
  await expect(facture.locator('td[data-colonne="montant"]')).toBeHidden();
  await expect(courrier.locator('td[data-colonne="date"]')).toBeVisible();
  await page.setContent(fixture(2), { waitUntil: 'networkidle' });
  await expect(page.getByTestId('oracle-facture-montant')).not.toBeChecked();
  await expect(facture.locator('td[data-colonne="montant"]')).toBeHidden();
  await expect(page.getByTestId('oracle-courrier-date')).toBeChecked();
});

test('le profil Facture configure les colonnes sans perdre les cases ni les menus techniques', async ({ page }) => {
  await page.goto('/aide');
  await page.setContent(`<link rel="stylesheet" href="/assets/vendor/fluentui/fluent-clair.css">
    <link rel="stylesheet" href="/assets/css/fluent-ged.css">
    <table class="table" data-testid="oracle-schema-facture"><thead><tr>
      <th data-technique="selection">Sélection</th><th data-colonne="titre">Nom</th><th data-colonne="taille">Taille</th>
      <th data-colonne="montant">Montant</th><th data-colonne="date">Date</th><th data-colonne="statut">Statut</th>
      <th data-colonne="emetteur">Émetteur</th><th data-technique="menu">Actions</th>
    </tr></thead><tbody><tr>
      <td data-technique="selection"><input type="checkbox" data-testid="oracle-schema-case"></td>
      <td data-colonne="titre">F-001 — Facture fictive</td><td data-colonne="taille">120 Ko</td>
      <td data-colonne="montant">1 234.50</td><td data-colonne="date">04.12.2026</td><td data-colonne="statut">Validé</td>
      <td data-colonne="emetteur">Fournisseur Fictif SA</td><td data-technique="menu"><button data-testid="oracle-schema-menu">…</button></td>
    </tr></tbody></table>`, { waitUntil: 'networkidle' });
  await page.evaluate(async () => {
    const { COLONNES_PAR_TYPE, configurerColonnes } = await import('/assets/js/ui/colonnes.js');
    configurerColonnes(document.querySelector('table'), COLONNES_PAR_TYPE.facture);
  });
  const table = page.getByTestId('oracle-schema-facture');
  await expect(table.locator('th[data-colonne]:visible')).toHaveText(['Émetteur', 'N° · titre', 'Date', 'Montant CHF', 'Statut']);
  await expect(table.locator('td[data-colonne]:visible')).toHaveText(['Fournisseur Fictif SA', 'F-001 — Facture fictive', '04.12.2026', '1 234.50', 'Validé']);
  await expect(table.locator('td[data-colonne="montant"]')).toHaveCSS('text-align', 'right');
  await expect(table.locator('[data-colonne="taille"]').first()).toBeHidden();
  await page.getByTestId('oracle-schema-case').check();
  await expect(page.getByTestId('oracle-schema-case')).toBeChecked();
  await expect(page.getByTestId('oracle-schema-menu')).toBeVisible();
});

test('le volet de proposition vide ne déborde pas de sa colonne', async ({ page }) => {
  // R4 : le pied de validation (explication + trois gestes) tient dans la colonne, même file vide.
  // L'état vide est injecté dans le vrai volet : la largeur de grille est celle de l'écran réel.
  await page.goto('/a-traiter');
  const volet = page.locator('.volet-proposition');
  await expect(volet).toBeVisible();
  await volet.evaluate((el) => {
    el.innerHTML = `<div class="volet-corps">
        <div class="volet-tete card-header">Classement proposé</div>
        <p class="muted text-body-secondary">Aucune proposition : la file est vide.</p>
      </div>
      <div class="pied-validation">
        <p class="muted text-body-secondary">Aucun document à valider : la file est vide.</p>
        <button class="btn primaire btn-sm btn-primary" type="button" disabled>Valider<span class="kbd">Entrée</span></button>
        <button class="btn btn-sm btn-outline-secondary" type="button" disabled>Corriger</button>
        <button class="btn btn-sm btn-outline-secondary" type="button" disabled>Passer<span class="kbd">→</span></button>
      </div>`;
  });
  const debord = await volet.evaluate((el) => el.scrollWidth - el.clientWidth);
  expect(debord).toBeLessThanOrEqual(4);
});

test('l’arbre des dossiers nomme une réponse illisible au lieu d’une erreur brute', async ({ page }) => {
  // Panne vue à la mesure : le serveur répond 200 sans JSON (corps vide), `json()` rendait null et le
  // panneau affichait « Cannot read properties of null (reading 'enfants') ». Une erreur se nomme.
  await page.route('**/explorateur/arbre**', (route) => route.fulfill({
    status: 200, contentType: 'application/json; charset=utf-8', body: '',
  }));
  // Le serveur peint l'arbre dans la page (rendu initial) : on retire ce JSON initial pour forcer le
  // chargement par la route, sinon la réponse illisible n'est jamais demandée et rien n'est prouvé.
  await page.route('**/explorateur', async (route) => {
    const reponse = await route.fetch();
    const html = (await reponse.text()).replace(/<script[^>]*id="ged-documents-initial"[^>]*>[\s\S]*?<\/script>/, '');
    await route.fulfill({ response: reponse, body: html });
  });
  await page.goto('/explorateur');
  const arbre = page.locator('[data-arbre]');
  await expect(arbre).toContainText('réponse illisible');
  await expect(arbre).not.toContainText('Cannot read properties');
});
