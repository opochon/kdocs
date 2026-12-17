import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';
import { ouvrirAdministration, ouvrirMenuCompte } from './connexion';

/**
 * Oracle E2E du lot ged-parite-masse — modification en masse par l'écran, et écrans jamais parcourus.
 *
 * Le parcours démarre son propre serveur PHP sur son propre fonds (`var/oracles/parite-masse/documents`) :
 * la base `gedv2_test` reste partagée, le fonds non. Deux comptes RÉELS (mot de passe haché, la voie de
 * l'installateur) : un MANAGER (dossier « Modifiable » en modification, dossier « Lecture » en lecture
 * seule) et un ADMINISTRATEUR (écrans d'administration). Aucune donnée réelle, aucun nom de client.
 *
 * Aucun geste n'appelle une API interne : tout se fait par l'écran (cases, menu, boutons, formulaires).
 */

const RACINE = process.cwd();
const FONDS = path.join(RACINE, 'var', 'oracles', 'parite-masse', 'documents');

type Preparation = {
  manager: string;
  mot_de_passe_manager: string;
  admin: string;
  mot_de_passe_admin: string;
  modifiables: number[];
  lecture: number;
  partage: number;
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
  throw new Error('le serveur de l’oracle « modification en masse » n’a pas démarré');
}

function preparer(): Preparation {
  const sortie = execFileSync('php', ['tests/e2e/preparer-parite-masse.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS },
  }).toString();

  return JSON.parse(sortie) as Preparation;
}

async function pageConnectee(browser: Browser, identifiant: string, motDePasse: string): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  // Budgets d'action explicites, comme `tests/e2e/connexion.ts` : sous la charge du harness complet,
  // le serveur `php -S` mono-processus fait la queue devant la mesure et 5 s ne suffisent pas.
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

// Le serveur de l'oracle est mono-processus : chaque requete coute ~2 s sous charge. Budgéter large.
test.use({ actionTimeout: 30_000, navigationTimeout: 60_000 });
test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  fs.mkdirSync(path.dirname(FONDS), { recursive: true });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS },
    stdio: 'ignore',
  });
  await attendreSante(base);
  prep = preparer();
});

test.afterAll(() => {
  serveur?.kill();
});

test('« Partagés avec moi » est atteignable par le menu, comme un utilisateur', async ({ browser }) => {
  test.setTimeout(180_000);
  const { page, fermer } = await pageConnectee(browser, prep.manager, prep.mot_de_passe_manager);
  const erreurs = surveillerConsole(page);
  try {
    await expect(page.getByTestId('menu-partages')).toBeVisible();
    await page.getByTestId('menu-partages').click();
    await expect(page).toHaveURL(/\/partages-avec-moi$/);
    await expect(page.getByTestId('partages-avec-moi')).toBeVisible();
    await expect(page.getByTestId(`partage-document-${prep.partage}`)).toBeVisible();
    expect(erreurs, 'aucune erreur console').toEqual([]);
  } finally {
    await fermer();
  }
});

test('la modification en masse annonce, traite, refuse, et la liste puis la fiche suivent', async ({ browser }) => {
  test.setTimeout(180_000);
  const { page, fermer } = await pageConnectee(browser, prep.manager, prep.mot_de_passe_manager);
  const erreurs = surveillerConsole(page);
  const modifiable = prep.modifiables[0];
  try {
    // Une seule bibliothèque : l'écran est Documents. Le fonds de l'oracle vit sous `parite-masse/` ;
    // la vue transverse du dossier (`recursif=1`) montre les mêmes 4 pièces que l'ancienne liste.
    await page.goto('/explorateur?dossier=parite-masse&recursif=1', { waitUntil: 'domcontentloaded' });
    // Recette rc1 : la barre groupée est masquée sans sélection ; la case d'en-tête reste accessible.
    // Attente large : le serveur de l'oracle est mono-processus (~2 s par requête sous charge).
    await expect(page.getByTestId('barre-masse')).toBeHidden();
    await expect(page.getByTestId(`coche-doc-${modifiable}`)).toBeVisible({ timeout: 15_000 });

    // 1. « Toute la page » coche les lignes, puis on affine à deux documents : la confirmation
    //    ANNONCE le nombre de documents visés.
    for (const id of [...prep.modifiables, prep.lecture]) await page.getByTestId(`coche-doc-${id}`).check();
    await expect(page.getByTestId('barre-masse')).toBeVisible();
    await expect(page.getByTestId('masse-confirmation')).toContainText('4 documents');
    for (const id of [...prep.modifiables, prep.lecture]) await page.getByTestId(`coche-doc-${id}`).uncheck();
    await page.getByTestId(`coche-doc-${modifiable}`).check();
    await page.getByTestId(`coche-doc-${prep.lecture}`).check();
    await expect(page.getByTestId('masse-confirmation')).toContainText('2 documents');

    // 2. Choisir l'action, puis confirmer.
    await page.getByTestId('masse-action').selectOption('type');
    await page.getByTestId('masse-type').selectOption({ label: 'Contrat' });
    await expect(page.getByTestId('masse-confirmation')).toContainText('Changer le type');
    await page.getByTestId('action-appliquer-masse').click();

    // 3. Le bilan dit combien ont été traités / refusés, et pourquoi.
    await expect(page).toHaveURL(/\/documents\?masse=\d+/, { timeout: 15_000 });
    await expect(page.getByTestId('masse-bilan')).toBeVisible({ timeout: 15_000 });
    await expect(page.getByTestId('masse-bilan-chiffres')).toContainText('Traités : 1');
    await expect(page.getByTestId('masse-bilan-chiffres')).toContainText('Refusés : 1');
    await expect(page.getByTestId('masse-refus')).toContainText('droits insuffisants');

    // 4. La liste montre le type sur la ligne traitée ; celle du document refusé n'a pas bougé.
    await page.goto('/explorateur?dossier=parite-masse&recursif=1', { waitUntil: 'domcontentloaded' });
    await expect(page.getByTestId(`ligne-${modifiable}`)).toContainText('Contrat', { timeout: 30_000 });
    await expect(page.getByTestId(`ligne-${prep.lecture}`)).toContainText('Courrier', { timeout: 30_000 });

    // 5. La fiche du document traité suit. Le gabarit de la maquette porte le type dans le champ
    //    « Type » (valeur réelle posée par le fournisseur), plus dans un texte figé de maquette.
    await page.goto(`/documents/${modifiable}`);
    await expect(page.getByTestId('ecran-document')).toBeVisible();
    await expect(page.locator('label.k-f').filter({ hasText: /^Type/ }).locator('input')).toHaveValue('Contrat');

    expect(erreurs, 'aucune erreur console').toEqual([]);
  } finally {
    await fermer();
  }
});

test('« tout le résultat filtré » sélectionne au-delà de la page affichée', async ({ browser }) => {
  test.setTimeout(180_000);
  const { page, fermer } = await pageConnectee(browser, prep.manager, prep.mot_de_passe_manager);
  try {
    await page.goto('/explorateur?dossier=parite-masse&recursif=1', { waitUntil: 'domcontentloaded' });
    // Recette rc1 : la barre est masquée sans sélection ; on la révèle par la case d'en-tête.
    await expect(page.getByTestId('barre-masse')).toBeHidden();
    await expect(page.getByTestId(`coche-doc-${prep.modifiables[0]}`)).toBeVisible({ timeout: 15_000 });
    for (const id of [...prep.modifiables, prep.lecture]) await page.getByTestId(`coche-doc-${id}`).check();
    await expect(page.getByTestId('barre-masse')).toBeVisible();
    await page.getByTestId('coche-tout-resultat').check();
    // Le fonds de l'oracle compte les 3 documents modifiables + le document en lecture seule.
    await expect(page.getByTestId('masse-confirmation')).toContainText('4 documents');

    await page.getByTestId('masse-action').selectOption('etiquettes_ajouter');
    await page.getByTestId('masse-etiquettes').fill('Parite-Masse');
    await page.getByTestId('action-appliquer-masse').click();

    await expect(page).toHaveURL(/\/documents\?masse=\d+/, { timeout: 15_000 });
    await expect(page.getByTestId('masse-bilan-chiffres')).toContainText('Traités : 3', { timeout: 15_000 });
    await expect(page.getByTestId('masse-bilan-chiffres')).toContainText('Refusés : 1');
  } finally {
    await fermer();
  }
});

test('les écrans d’administration s’ouvrent par le menu, comme un utilisateur', async ({ browser }) => {
  test.setTimeout(180_000);
  const { page, fermer } = await pageConnectee(browser, prep.admin, prep.mot_de_passe_admin);
  const erreurs = surveillerConsole(page);
  try {
    await expect(page.getByTestId('menu-administration')).toBeVisible();
    await ouvrirAdministration(page);

    // Cadre v5 : Groupes est une section de Personnes et groupes (menu partagé).
    await page.getByTestId('menu-comptes').click();
    await expect(page).toHaveURL(/\/administration\/comptes$/);
    await page.getByTestId('menu-groupes').click();
    await expect(page).toHaveURL(/\/administration\/groupes$/);
    // La création de groupe reste accessible depuis l'écran Groupes.
    await page.getByTestId('action-nouveau-groupe').click();
    await expect(page.getByTestId('formulaire-groupe')).toBeVisible();

    await page.getByTestId('menu-roles').click();
    await expect(page).toHaveURL(/\/administration\/roles$/);
    await expect(page.getByTestId('role-administrateur')).toBeVisible();

    // Navigation HTTP vers /administration/roles : le groupe Administration est refermé, on le rouvre.
    await ouvrirAdministration(page);
    await page.getByTestId('menu-metadonnees').click();
    await expect(page).toHaveURL(/\/metadonnees$/);
    await expect(page.getByTestId('ecran-metadonnees')).toBeVisible();

    // Les droits d'un dossier s'ouvrent depuis Documents (dossier actif), pas par URL nue : on
    // descend par les lignes réelles de la liste (geste d'écran), puis le lien suit le dossier ouvert.
    await page.goto('/documents', { waitUntil: 'domcontentloaded' });
    await page.getByTestId('dossier-parite-masse').click();
    await page.getByTestId('dossier-parite-masse-Modifiable').click();
    // L'arbre de l'écran historique garde son adresse `/explorateur` ; sur Documents, l'URL est
    // `/documents`. Les deux ouvrent le MÊME dossier réel, seule la vérification suit.
    await expect(page).toHaveURL(/\/(documents|explorateur)\?dossier=/, { timeout: 30_000 });
    // Les commandes de la bibliothèque vivent dans le menu « … » de la barre de Documents.
    await page.getByTestId('documents-plus').click();
    await expect(page.getByTestId('lien-droits-dossier')).toBeVisible({ timeout: 30_000 });
    await page.getByTestId('lien-droits-dossier').click();
    await expect(page).toHaveURL(/\/dossiers\/\d+\/droits$/);
    await expect(page.getByTestId('droit-groupe')).toBeVisible();

    expect(erreurs, 'aucune erreur console').toEqual([]);
  } finally {
    await fermer();
  }
});

test('le catalogue des workflows s’ouvre par le menu, comme un utilisateur', async ({ browser }) => {
  test.setTimeout(180_000);
  const { page, fermer } = await pageConnectee(browser, prep.admin, prep.mot_de_passe_admin);
  const erreurs = surveillerConsole(page);
  try {
    await ouvrirMenuCompte(page);
    await page.getByTestId('menu-workflows').click();
    await expect(page).toHaveURL(/\/workflows$/);
    await page.goto('/workflows?classique=1');
    await page.getByTestId('lien-catalogue').click();
    await expect(page).toHaveURL(/\/workflows\/catalogue$/);
    await expect(page.getByTestId('ecran-workflows-catalogue')).toBeVisible();
    await expect(page.getByTestId('ecran-workflows-catalogue')).toContainText('Déclencheurs');
    expect(erreurs, 'aucune erreur console').toEqual([]);
  } finally {
    await fermer();
  }
});
