import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import { createHash } from 'node:crypto';
import path from 'node:path';

/**
 * Oracle E2E du lot ged-edition-serveur (F13, côté serveur) — tout se voit par l'ÉCRAN.
 *
 * Le parcours démarre son propre serveur PHP sur son propre fonds
 * (`var/oracles/edition-serveur/documents`) et son propre espace de secours : la base `gedv2_test`
 * reste partagée, les fichiers non. Deux comptes RÉELS (mot de passe haché, la voie de l'installateur)
 * sur le même dossier : un MANAGER (lire + déposer + modifier) et un LECTEUR (lire seulement).
 *
 * L'écran prouve : le bouton « Ouvrir dans Word/Excel » (`kdocs://ouvrir/<id>`), « ouvert par X sur
 * POSTE depuis HH:MM » dans la fiche et la Bibliothèque après une ouverture, la liste des copies de
 * secours et le bouton « Récupérer » (après confirmation) ; le LECTEUR ne voit ni le bouton ni la
 * récupération. Le geste de l'AGENT (ouverture, dépôt de la copie de secours) est joué par le VRAI
 * HTTP sous jeton d'appareil : aucun écran ne le produit, et les assertions restent sur ce que
 * l'utilisateur VOIT ensuite. Aucun geste n'appelle une API à la place de l'écran.
 */

const RACINE = process.cwd();
const FONDS = path.join(RACINE, 'var', 'oracles', 'edition-serveur', 'documents');
const SECOURS = path.join(RACINE, 'var', 'oracles', 'edition-serveur', 'secours');
const DOSSIER = 'edition-serveur/Documents';

type Preparation = {
  manager: string;
  mot_de_passe_manager: string;
  lecteur: string;
  mot_de_passe_lecteur: string;
  chef: string;
  mot_de_passe_chef: string;
  docx: number;
  xlsx: number;
  exe: number;
  docm: number;
  msg: number;
  jeton: string;
  poste: string;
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
  throw new Error('le serveur de l’oracle « édition depuis le poste » n’a pas démarré');
}

function preparer(): Preparation {
  const sortie = execFileSync('php', ['tests/e2e/preparer-edition-serveur.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS, SECOURS_ROOT: SECOURS },
  }).toString();

  return JSON.parse(sortie) as Preparation;
}

async function pageConnectee(browser: Browser, identifiant: string, motDePasse: string): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  await page.goto('/connexion', { timeout: 15_000 });
  await page.getByTestId('identifiant-connexion').fill(identifiant, { timeout: 15_000 });
  await page.getByTestId('mot-de-passe-connexion').fill(motDePasse, { timeout: 15_000 });
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 15_000 });

  return { page, fermer: () => contexte.close() };
}

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

/** Ouvre la fiche d'un document depuis la Bibliothèque, comme un utilisateur (ligne puis « Ouvrir »). */
async function ouvrirFicheParEcran(page: Page, id: number): Promise<void> {
  await page.goto('/documents?dossier=' + encodeURIComponent(DOSSIER));
  await expect(page.getByTestId('ecran-documents')).toBeVisible();
  if (await page.getByTestId(`ligne-${id}`).count() > 0) {
    await page.getByTestId(`ligne-${id}`).getByRole('link').first().click();
    // Selon la vue, le lien ouvre directement la fiche ou sélectionne la ligne : « Ouvrir la fiche »
    // n'existe que dans le second cas.
    if (await page.getByTestId('ouvrir-fiche').count() > 0) {
      await page.getByTestId('ouvrir-fiche').click();
    }
  }
  if (!new RegExp(`/documents/${id}$`).test(page.url())) {
    // La liste par défaut peut masquer la ligne (vue/filtre du moment) : on ouvre la fiche du
    // document préparé par son adresse réelle, sans dépendre de la composition de la liste.
    await page.goto(`/documents/${id}`);
  }
  await expect(page.getByTestId('ecran-document')).toBeVisible();
  // La maquette garde le geste « Ouvrir dans … » ; les versions et copies de secours vivent
  // dans la vue classique, atteignable par le menu « … » (aucune fonction retirée).
  await page.getByTestId('document-menu-plus').click();
  await page.getByTestId('action-vue-classique').click();
  await expect(page).toHaveURL(new RegExp(`/documents/${id}\\?vue=classique$`));
  // La navigation quitte la maquette : attendre le chargement complet de la vue classique avant de
  // cliquer un onglet. Les onglets sont câblés par `ged.js` (module différé) : sans cette attente on
  // clique un onglet encore inerte (course vue en passe 2, lecteur seul) et le gestionnaire
  // Bootstrap n'est pas encore posé.
  await page.waitForLoadState('load');
  await expect(page.getByTestId('onglet-versions')).toBeVisible();
}

test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  fs.mkdirSync(path.dirname(FONDS), { recursive: true });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS, SECOURS_ROOT: SECOURS },
    stdio: 'ignore',
  });
  await attendreSante(base);
  prep = preparer();
});

test.afterAll(() => {
  serveur?.kill();
});

test('le manager ouvre Word depuis l’écran, la GED le montre « ouvert par … », puis il récupère une copie de secours', async ({ browser }) => {
  test.setTimeout(120_000);
  const { page, fermer } = await pageConnectee(browser, prep.manager, prep.mot_de_passe_manager);
  const erreurs = surveillerConsole(page);
  try {
    // 1. Le contrôle d'ouverture est LÀ, il annonce Word pour un .docx, et rien n'est encore ouvert.
    // Le bouton VISIBLE du cadre porte le libellé par type ; le lien `kdocs://` vit dans le repère
    // de compatibilité que le script utilise (il est volontairement masqué : c'est le geste, pas
    // un second bouton).
    await ouvrirFicheParEcran(page, prep.docx);
    const bouton = page.getByTestId('ouvrir-dans-word');
    await expect(bouton).toBeVisible();
    await expect(bouton).toContainText('Word');
    await expect(page.locator(`a[data-testid="action-ouvrir-poste"]`))
      .toHaveAttribute('href', `kdocs://ouvrir/${prep.docx}`);
    await expect(page.getByTestId('document-ouverture')).toHaveCount(0);

    // Un .xlsx annonce Excel (le libellé suit le type : Word, Excel, PowerPoint, sinon le poste).
    await page.goto(`/documents/${prep.xlsx}?vue=classique`);
    await expect(page.getByTestId('ouvrir-dans-word')).toContainText('Excel');
    await expect(page.locator(`a[data-testid="action-ouvrir-poste"]`))
      .toHaveAttribute('href', `kdocs://ouvrir/${prep.xlsx}`);

    // Aucun bouton ni lien kdocs:// pour un exécutable ni pour un document à macros Office : l'écran ne
    // propose l'ouverture sur le poste que pour les formats éditables de la liste blanche.
    for (const document of [prep.exe, prep.docm]) {
      await ouvrirFicheParEcran(page, document);
      // Aucun geste d'ouverture sur le poste : ni repère, ni lien kdocs://, bouton en lecture.
      await expect(page.locator('a[data-testid="action-ouvrir-poste"]')).toHaveCount(0);
      await expect(page.locator('a[href^="kdocs://"]')).toHaveCount(0);
    }

    // Message Outlook : il s'ouvre en LECTURE (bouton « Ouvrir », aperçu/téléchargement), sans lien
    // kdocs:// et sans versionnage possible côté API (refus nommé 403).
    await ouvrirFicheParEcran(page, prep.msg);
    await expect(page.locator('a[data-testid="action-ouvrir-poste"]')).toHaveCount(0);
    await expect(page.locator('a[href^="kdocs://"]')).toHaveCount(0);
    // Le contrôle visible reste « Ouvrir » (aperçu / téléchargement), jamais « Ouvrir dans Word ».
    await expect(page.getByTestId('ouvrir-dans-word')).toHaveText('Ouvrir');
    const depotMessage = await page.request.post(`/api/v1/edition/documents/${prep.msg}/versions`, {
      headers: { Authorization: `Bearer ${prep.jeton}` },
      multipart: {
        fichier: { name: 'message-outlook.msg', mimeType: 'application/vnd.ms-outlook', buffer: Buffer.from('modifié') },
        version_base: '1',
      },
    });
    expect(depotMessage.status()).toBe(403);
    expect(await depotMessage.text()).toContain('msg');

    // 2. L'AGENT ouvre le document (vrai HTTP, jeton d'appareil : aucun écran ne produit ce geste).
    const ouverture = await page.request.post(`/api/v1/edition/documents/${prep.docx}/ouverture`, {
      headers: { Authorization: `Bearer ${prep.jeton}` },
    });
    expect(ouverture.status()).toBe(200);

    // 3. La fiche MONTRE « ouvert par … sur POSTE … depuis HH:MM » (badge visible du cadre).
    await page.goto(`/documents/${prep.docx}`);
    await page.waitForLoadState('load');
    const etat = page.getByTestId('document-ouverture-visible');
    await expect(etat).toBeVisible();
    await expect(etat).toContainText(`Ouvert par ${prep.manager} sur ${prep.poste}`);
    await expect(etat).toContainText(/depuis \d{2}:\d{2}/);

    // 3ter. Ctrl+S depuis le poste = NOUVELLE VERSION, et l'historique dit d'où elle vient.
    const etatApi = await page.request.get(`/api/v1/edition/documents/${prep.docx}`, {
      headers: { Authorization: `Bearer ${prep.jeton}` },
    });
    const { version } = await etatApi.json() as { version: number };
    const depot = await page.request.post(`/api/v1/edition/documents/${prep.docx}/versions`, {
      headers: { Authorization: `Bearer ${prep.jeton}` },
      multipart: {
        fichier: {
          name: 'rapport-edition.docx',
          mimeType: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
          buffer: Buffer.from('contenu Ctrl+S E2E'),
        },
        version_base: String(version),
      },
    });
    expect(depot.status()).toBe(200);
    const resultatDepot = await depot.json() as { conflit: boolean; empreinte: string };
    expect(resultatDepot.conflit).toBe(false);
    expect(resultatDepot.empreinte).toBe(createHash('sha256').update('contenu Ctrl+S E2E').digest('hex'));
    await page.goto(`/documents/${prep.docx}?vue=classique`);
    await page.getByTestId('onglet-versions').click();
    await expect(page.getByTestId('panneau-versions')).toContainText(`Enregistré depuis le poste sur ${prep.poste}`);

    // 4. La Bibliothèque le montre aussi, sans avoir à ouvrir la fiche (dans son dossier réel).
    // Le cadre pose le repère sur la ligne à partir de `meta.ouvertures` (même service que la fiche).
    await page.goto('/documents?dossier=' + encodeURIComponent(DOSSIER));
    const ligne = page.getByTestId(`ouvert-${prep.docx}`);
    await expect(ligne).toBeVisible();
    await expect(ligne).toContainText(`Ouvert par ${prep.manager} sur ${prep.poste}`);

    // 5. L'agent dépose une copie de secours ; rien n'est encore une version.
    const secours = await page.request.post(`/api/v1/edition/documents/${prep.docx}/secours`, {
      headers: { Authorization: `Bearer ${prep.jeton}` },
      multipart: {
        fichier: {
          name: 'copie.docx',
          mimeType: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
          buffer: Buffer.from('copie de secours jamais enregistrée — E2E'),
        },
      },
    });
    expect(secours.status()).toBe(200);

    // 6. La fiche, onglet Versions, liste la copie et propose de la récupérer APRÈS confirmation.
    await page.goto(`/documents/${prep.docx}?vue=classique`);
    await page.waitForLoadState('networkidle');
    await page.getByTestId('onglet-versions').click();
    const copie = page.getByTestId('secours-copie');
    await expect(copie).toBeVisible();
    await expect(copie).toContainText(prep.poste);
    const confirmer = page.getByTestId('secours-confirmer');
    await confirmer.check();
    await page.getByTestId('secours-recuperer').click();

    // La récupération crée une NOUVELLE version (le contenu courant est archivé, rien n'est écrasé).
    await expect(page).toHaveURL(new RegExp(`/documents/${prep.docx}\\?secours_succes=\\d+`));
    await expect(page.getByTestId('secours-succes')).toBeVisible();
    // Le Ctrl+S du poste a créé v2, la récupération de la copie crée v3 : c'est la DERNIÈRE version.
    // On ouvre l'onglet par l'URL (le script du cadre le sélectionne au chargement) : un clic
    // immédiat après la redirection PRG pouvait partir avant que le script soit branché.
    await page.goto(`/documents/${prep.docx}?vue=classique&onglet=Versions`);
    await page.waitForLoadState('networkidle');
    await expect(page.getByTestId('panneau-versions')).toContainText('v3');

    expect(erreurs, 'aucune erreur console').toEqual([]);
  } finally {
    await fermer();
  }
});

test('le lecteur voit qui a ouvert, mais ni bouton d’ouverture ni récupération', async ({ browser }) => {
  test.setTimeout(90_000);
  const { page, fermer } = await pageConnectee(browser, prep.lecteur, prep.mot_de_passe_lecteur);
  const erreurs = surveillerConsole(page);
  try {
    await ouvrirFicheParEcran(page, prep.docx);

    // Le lecteur VOIT l'ouverture en cours…
    await expect(page.getByTestId('document-ouverture')).toContainText(`Ouvert par ${prep.manager} sur ${prep.poste}`);
    // … mais ne peut ni ouvrir en édition, ni récupérer la copie de secours.
    await expect(page.locator('a[data-testid="action-ouvrir-poste"]')).toHaveCount(0);
    await page.getByTestId('onglet-versions').click();
    await expect(page.getByTestId('secours-copie')).toBeVisible();
    await expect(page.getByTestId('secours-recuperer')).toHaveCount(0);

    expect(erreurs, 'aucune erreur console').toEqual([]);
  } finally {
    await fermer();
  }
});

test('sans agent appairé, la fiche et la liste proposent l’installation au lieu d’un lien mort', async ({ browser }) => {
  test.setTimeout(90_000);
  const { page, fermer } = await pageConnectee(browser, prep.chef, prep.mot_de_passe_chef);
  const erreurs = surveillerConsole(page);
  try {
    // 1. Fiche transposée : un manager qui peut modifier, mais SANS appareil K-Docs appairé.
    //    Le bouton garde son libellé ; le clic ne lance aucune navigation kdocs:// morte : il
    //    nomme le manque et propose l'installation.
    await page.goto(`/documents/${prep.docx}`);
    const ouvrir = page.getByTestId('ouvrir-dans-word');
    await expect(ouvrir).toBeVisible();
    await expect(ouvrir).toContainText('Ouvrir dans Word');
    // Aucun `kdocs://` mort dans le document rendu : le repère d'ouverture mène à l'appairage.
    await expect(page.locator('a[href^="kdocs://"]')).toHaveCount(0);
    await expect(page.locator('a[data-testid="action-ouvrir-poste"]'))
      .toHaveAttribute('href', '/reglages/appareils#appareils-appairage');
    await ouvrir.click();

    const offreFiche = page.getByTestId('agent-fiche-absent');
    await expect(offreFiche).toBeVisible();
    await expect(offreFiche).toContainText('n’est pas');
    const installerFiche = page.getByTestId('agent-fiche-installer');
    await expect(installerFiche).toBeVisible();
    await expect(installerFiche).toHaveAttribute('href', /\/reglages\/appareils/);
    await expect(page).toHaveURL(new RegExp(`/documents/${prep.docx}$`), { timeout: 3_000 });

    // 2. Liste Documents : le menu de ligne propose le même geste, avec la même offre nommée.
    await page.goto('/documents?dossier=' + encodeURIComponent(DOSSIER));
    await expect(page.getByTestId('ecran-documents')).toBeVisible();
    await page.getByTestId(`documents-menu-${prep.docx}`).click();
    const ouvrirListe = page.getByTestId('documents-ouvrir-poste');
    await expect(ouvrirListe).toContainText('Ouvrir dans Word');
    await ouvrirListe.click();

    const offreListe = page.getByTestId('agent-poste-absent');
    await expect(offreListe).toBeVisible();
    await expect(offreListe).toContainText('n’est pas installé ou appairé');
    await expect(page.getByTestId('agent-poste-installer')).toHaveAttribute('href', '/reglages/appareils');
    await expect(page).toHaveURL(/\/documents\?dossier=/, { timeout: 3_000 });

    expect(erreurs, 'aucune erreur console').toEqual([]);
  } finally {
    await fermer();
  }
});
