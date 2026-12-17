import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Oracle R1-ecrans — les écrans capturés sur l'instance installée mentaient : valeurs de maquette codées
 * en dur sur Application, type « Facture » pré-rempli sans proposition, « 1 pages », compteur de rail
 * incohérent, vues de la barre latérale figées. Ce parcours se connecte avec un compte RÉEL (créé par
 * l'installateur : adresse de courriel + mot de passe haché), sur son propre fonds synthétique
 * (`var/oracles/ecrans-reels/documents`), et confronte chaque valeur de l'écran à la configuration et à
 * l'état réellement posés par `tests/e2e/preparer-ecrans-reels.php`.
 *
 * Aucune donnée réelle : corpus synthétique, compte fictif, base gedv2_test.
 */

const RACINE = process.cwd();
const FONDS = 'var/oracles/ecrans-reels/documents';
const ENV = {
  ...process.env,
  DB_NAME: 'gedv2_test',
  APP_ENV: 'test',
  STORAGE_ROOT: FONDS,
  INGESTION_DOSSIER: 'var/oracles/ecrans-reels/entree',
  INGESTION_TRAVAIL: 'var/oracles/ecrans-reels/ingestion',
  INGESTION_IMAP_HOTE: 'mail.test',
  INGESTION_IMAP_PORT: '993',
  INGESTION_IMAP_UTILISATEUR: 'ingestion-oracle',
  INFOMANIAK_AI_MODEL_CLASSIFY: 'oracle/model-classify-1',
};

type Preparation = {
  preparation: string;
  compte: string;
  mot_de_passe: string;
  fonds: string;
  ids: { sans_proposition: number; avec_proposition: number; facture: number; contrat: number; pilote: number };
  pages_pilote: number;
  vues: { factures: number; contrats: number };
  compteur: number;
  modele: string;
  racine: string;
  tache: string;
};

let serveur: ChildProcess | undefined;
let base = '';
let prep: Preparation;

async function portLibre(): Promise<number> {
  return new Promise((resolve, reject) => {
    const sonde = createServer();
    sonde.once('error', reject);
    sonde.listen(0, '127.0.0.1', () => {
      const adresse = sonde.address();
      const port = typeof adresse === 'object' && adresse !== null ? adresse.port : 0;
      sonde.close(() => resolve(port));
    });
  });
}

async function attendreSante(url: string): Promise<void> {
  for (let essai = 0; essai < 100; essai++) {
    try {
      const reponse = await fetch(`${url}/sante`);
      if (reponse.ok) return;
    } catch {
      // le serveur PHP est encore en amorçage
    }
    await new Promise((resoudre) => setTimeout(resoudre, 100));
  }
  throw new Error('le serveur de l’oracle « écrans réels » n’a pas démarré');
}

function preparer(): Preparation {
  const sortie = execFileSync('php', ['tests/e2e/preparer-ecrans-reels.php'], { cwd: RACINE, env: ENV }).toString();
  return JSON.parse(sortie) as Preparation;
}

async function pageConnectee(browser: Browser): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(prep.compte);
  await page.getByTestId('mot-de-passe-connexion').fill(prep.mot_de_passe);
  await page.getByTestId('action-connexion').click();
  await expect(page).toHaveURL(/\/a-traiter$/);

  return { page, fermer: () => contexte.close() };
}

/**
 * Le rendu n'est PROUVÉ que par un canvas réellement dessiné : pdf.js marque `data-rendu="1"` une fois la
 * page peinte, mais un canvas vide porterait la même marque. On exige de l'encre (des pixels non blancs) :
 * c'est ce contrôle qui manquait quand les parcours « passaient » sans qu'aucun aperçu ne s'affiche.
 */
async function attendrePremierePage(page: Page, testid: string): Promise<void> {
  const canvas = page.locator(`[data-testid="${testid}"][data-rendu="1"]`);
  await canvas.waitFor({ state: 'visible', timeout: 8_000 });
  const encre = await canvas.evaluate((c: HTMLCanvasElement) => {
    const contexte = c.getContext('2d');
    if (!contexte || c.width === 0 || c.height === 0) return -1;
    const donnees = contexte.getImageData(0, 0, c.width, c.height).data;
    let pixels = 0;
    for (let i = 0; i < donnees.length; i += 4) {
      if (donnees[i + 3] > 0 && (donnees[i] < 240 || donnees[i + 1] < 240 || donnees[i + 2] < 240)) pixels++;
    }
    return pixels;
  });
  expect(encre, `la première page de « ${testid} » est dessinée (pixels d’encre)`).toBeGreaterThan(0);
}

/** Ce qu'un écran doit avoir demandé pour que l'aperçu soit réellement chargé. */
function verifierRequetesVisionneuse(requetes: string[], idDocument: number): void {
  expect(requetes.some((u) => u.includes('/assets/js/visionneuse.js')), 'visionneuse.js demandé').toBe(true);
  expect(requetes.some((u) => u.includes('/assets/vendor/pdfjs/pdf.min.js')), 'pdf.js demandé').toBe(true);
  expect(requetes.some((u) => u.includes(`/documents/${idDocument}/apercu/fichier`)), 'le PDF du document demandé').toBe(true);
}

test.describe.configure({ mode: 'serial', timeout: 90_000 });

test.beforeAll(async () => {
  fs.mkdirSync(path.join(RACINE, 'var', 'oracles', 'ecrans-reels'), { recursive: true });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'],
    { cwd: RACINE, env: ENV, stdio: 'ignore' });
  await attendreSante(base);
});

test.afterAll(() => {
  serveur?.kill();
});

test.beforeEach(() => {
  prep = preparer();
});

test('Application : chaque valeur vient de la configuration et de l’état réels', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/application');
    await expect(page.getByTestId('ecran-application')).toBeVisible();

    // Rien de la maquette ne subsiste.
    const corps = await page.locator('body').innerText();
    expect(corps).not.toContain('documents@exemple.ch');
    expect(corps).not.toContain('scanner-accueil');
    expect(corps).not.toContain('il y a 12 s');
    expect(corps).not.toContain('storage/documents');

    // Décision de maquette (verdict v5-cadre) : « Stockage et sauvegardes » ouvre la
    // section réelle ; chaque zone repliable s'ouvre par son entrée du sommaire.
    await page.getByTestId('section-3').click();
    await expect(page).toHaveURL(/\/application\#s-3$/);

    // Racine réelle (zone Stockage).
    await expect(page.getByTestId('reglage-racine')).toContainText(prep.racine);

    // Modèle IA réel de la configuration (zone Reconnaissance).
    await page.getByTestId('section-4').click();
    await expect(page).toHaveURL(/\/application\#s-4$/);
    await expect(page.getByTestId('reglage-modele-ia')).toContainText(prep.modele);

    // Zone E-mail : dossier d'ingestion configuré, adresse réelle (jamais le dossier montré),
    // dernière tâche RÉELLE et son horodatage (pas un « connecté il y a 12 s » inventé).
    await page.getByTestId('section-5').click();
    await expect(page).toHaveURL(/\/application\#s-5$/);
    await expect(page.getByTestId('reglage-dossier-ingestion')).toContainText('configuré');
    await expect(page.getByTestId('reglage-adresse-ingestion')).toContainText('ingestion-oracle@mail.test');
    await expect(page.getByTestId('reglage-derniere-tache')).toContainText(prep.tache);
    await expect(page.getByTestId('reglage-derniere-tache')).toContainText(/\d{2}\.\d{2}\.\d{4}/);

    // État réel des appairages Jonctions (zone Intégrations) : ClearMyMails relié, K-Time non
    // (chip exact, pas une sous-chaîne).
    await page.getByTestId('section-8').click();
    await expect(page).toHaveURL(/\/application\#s-8$/);
    await expect(page.getByTestId('etat-cmm').locator('.chip')).toHaveText('relié');
    await expect(page.getByTestId('etat-ktime').locator('.chip')).toHaveText('non relié');
  } finally {
    await fermer();
  }
});

test('À traiter : sans proposition, le type est vide et Valider est refusé', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto(`/a-traiter?doc=${prep.ids.sans_proposition}`);
    await expect(page.getByTestId('champ-type')).toHaveValue('');

    // Le badge de source n'apparaît que s'il y a une source réelle : ici, aucune.
    await expect(page.getByTestId('formulaire-validation').locator('.source')).toHaveCount(0);
    await expect(page.getByTestId('raison-controle')).toContainText('aucune proposition');

    // Entrée (validation au clavier) ne range pas un faux type : la pièce reste dans la file.
    await page.keyboard.press('Enter');
    await expect(page.getByTestId(`file-item-${prep.ids.sans_proposition}`)).toBeVisible();
    await expect(page.getByTestId('champ-type')).toHaveValue('');

    // Le refus est aussi posé côté serveur, et il est nommé.
    const csrf = (await page.context().cookies()).find((c) => c.name === 'gedv2_csrf')?.value ?? '';
    const refus = await page.request.post(`/a-traiter/${prep.ids.sans_proposition}/valider`,
      { headers: { 'X-CSRF-Token': csrf }, form: { type: '', titre: 'scans-dossier-103p (p. 1)' }, maxRedirects: 0 });
    expect(refus.status()).toBe(422);
    expect(await refus.text()).toContain('type');
  } finally {
    await fermer();
  }
});

test('À traiter : la proposition réelle est affichée et le compteur du rail est unique', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto(`/a-traiter?doc=${prep.ids.avec_proposition}`);
    await expect(page.getByTestId('champ-type')).toHaveValue('Facture');
    await expect(page.getByTestId('formulaire-validation').locator('.source').first()).toContainText('Règle');
    await expect(page.getByTestId('raison-controle')).toContainText('confiance IA insuffisante');
    await expect(page.getByTestId(`file-item-${prep.ids.avec_proposition}`)).toContainText('Facture oracle proposition');

    // Le titre proposé n'est jamais le nom de fichier technique.
    await expect(page.getByTestId('file-a-traiter')).not.toContainText('oracle-ecrans-reels');

    // Un compteur, une source : l'écran À traiter et les autres écrans lisent le même nombre réel.
    await expect(page.getByTestId('bilan-a-controler').locator('.valeur')).toHaveText(String(prep.compteur));
    const compteurs: string[] = [];
    for (const url of ['/a-traiter', '/explorateur', '/recherche', '/workflows', '/application']) {
      await page.goto(url);
      compteurs.push(((await page.getByTestId('menu-a-traiter').locator('.compte').textContent()) ?? '').trim());
    }
    expect(new Set(compteurs).size, `compteurs observés : ${compteurs.join(', ')}`).toBe(1);
    expect(compteurs[0]).toBe(String(prep.compteur));
  } finally {
    await fermer();
  }
});

test('Rail : les vues sont les vraies vues enregistrées du fonds', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/a-traiter');

    // Lot dc-essentiel : les vues enregistrées vivent dans la section principale du rail.
    const rail = page.locator('nav.rail[data-testid="menu"]');
    await expect(rail.getByTestId('rail-vues-titre')).toBeVisible();
    const factures = rail.getByTestId('menu-vue-factures-a-payer');
    await expect(factures).toBeVisible();
    await expect(factures).toHaveAttribute('href', `/documents?vue=${prep.vues.factures}`);
    await expect(rail.getByTestId('menu-vue-contrats-a-echeance'))
      .toHaveAttribute('href', `/documents?vue=${prep.vues.contrats}`);
    // Les vues ne sont plus dupliquées dans le menu du compte.
    await page.getByTestId('utilisateur').click();
    await expect(page.locator('header .kg-menu__liste [data-testid^="menu-vue-"]')).toHaveCount(0);

    // Aucun lien figé vers une vue inexistante.
    await expect(page.locator('a[href="/documents?vue=factures"]')).toHaveCount(0);
    await expect(page.locator('a[href="/documents?vue=contrats"]')).toHaveCount(0);

    // La vue réelle filtre vraiment le fonds.
    await factures.click();
    await expect(page).toHaveURL(new RegExp(`/documents\\?vue=${prep.vues.factures}$`));
    // La vue est chargée par JSON après la navigation HTML : on vérifie son contenu une
    // fois le chargement terminé. Un réseau qui ne se stabilise pas fait échouer le parcours.
    await page.waitForLoadState('networkidle', { timeout: 60_000 });
    await expect(page.getByTestId(`explorateur-document-${prep.ids.facture}`)).toBeVisible();
    await expect(page.getByTestId(`explorateur-document-${prep.ids.contrat}`)).toHaveCount(0);
  } finally {
    await fermer();
  }
});

test('Accords : « 1 page », « 2 documents », jamais « 1 pages »', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto(`/a-traiter?doc=${prep.ids.sans_proposition}`);
    await expect(page.getByTestId('apercu-pages')).toHaveText('1 page');

    await page.goto(`/a-traiter?doc=${prep.ids.avec_proposition}`);
    await expect(page.getByTestId('apercu-pages')).toHaveText('3 pages');

    // Un vrai scan de 13 pages ingéré par le Pilote : « 13 pages », jamais « 1 pages ».
    await page.goto(`/a-traiter?doc=${prep.ids.pilote}`);
    await expect(page.getByTestId('apercu-pages')).toHaveText(`${prep.pages_pilote} pages`);

    const corps = await page.locator('body').innerText();
    expect(corps).not.toMatch(/\b1 pages\b/);
    expect(corps).not.toMatch(/\b1 documents\b/);
  } finally {
    await fermer();
  }
});

test('À traiter : la visionneuse charge le PDF ingéré par le Pilote et rend la première page', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    const requetes: string[] = [];
    page.on('request', (r) => requetes.push(r.url()));

    const debut = Date.now();
    await page.goto(`/a-traiter?doc=${prep.ids.pilote}`);
    await expect(page.getByTestId('ecran-a-traiter')).toBeVisible();
    await attendrePremierePage(page, 'visionneuse-canvas-1');
    const ms = Date.now() - debut;

    verifierRequetesVisionneuse(requetes, prep.ids.pilote);
    expect(ms, `première page rendue en ${ms} ms (< 2 000)`).toBeLessThan(2000);
    await expect(page.getByTestId('apercu-pages')).toHaveText(`${prep.pages_pilote} pages`);
    await expect(page.getByTestId('visionneuse-page')).toHaveText(`page 1 / ${prep.pages_pilote}`);
  } finally {
    await fermer();
  }
});

test('Bibliothèque : la visionneuse charge le même PDF ingéré et rend la première page', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    const requetes: string[] = [];
    page.on('request', (r) => requetes.push(r.url()));

    const debut = Date.now();
    // La base de test est partagée avec les bancs de charge (10 000 documents) : la vue « Factures à
    // payer » borne la liste à ce que l'écran doit afficher, sans changer ce qu'on prouve (l'aperçu).
    // La Bibliothèque est désormais servie par l'adresse métier /documents (gabarit de la maquette
    // Main, même visionneuse réelle) ; /explorateur garde l'ancien écran. Même vérification.
    await page.goto(`/documents?vue=${prep.vues.factures}&doc=${prep.ids.pilote}`);
    await expect(page.getByTestId('ecran-documents')).toBeVisible();
    await attendrePremierePage(page, 'visionneuse-canvas-1');
    const ms = Date.now() - debut;

    verifierRequetesVisionneuse(requetes, prep.ids.pilote);
    expect(ms, `première page rendue en ${ms} ms (< 2 000)`).toBeLessThan(2000);
    await expect(page.getByTestId('visionneuse-page')).toHaveText(`page 1 / ${prep.pages_pilote}`);
  } finally {
    await fermer();
  }
});

test('Fiche document : la visionneuse charge le même PDF ingéré et rend la première page', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    const requetes: string[] = [];
    page.on('request', (r) => requetes.push(r.url()));

    const debut = Date.now();
    await page.goto(`/documents/${prep.ids.pilote}`);
    await expect(page.getByTestId('ecran-document')).toBeVisible();
    await attendrePremierePage(page, 'visionneuse-canvas-1');
    const ms = Date.now() - debut;

    verifierRequetesVisionneuse(requetes, prep.ids.pilote);
    expect(ms, `première page rendue en ${ms} ms (< 2 000)`).toBeLessThan(2000);
    await expect(page.getByTestId('visionneuse-page')).toHaveText(`page 1 / ${prep.pages_pilote}`);
  } finally {
    await fermer();
  }
});
