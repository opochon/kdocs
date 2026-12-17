import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';

/**
 * Oracle du lot v5-traiter-import (branche ged/v5-traiter-import).
 *
 * Compte réel sur son propre fonds synthétique. Contrôle ce que la mission exige :
 * - À traiter : le volet « Pourquoi ? » relie chaque champ au passage lu, un clic surligne la
 *   zone dans l'aperçu, la portée de correction est explicite ;
 * - Bilan d'import : compteurs, lien vers À traiter filtré, doublons avec leurs trois gestes ;
 * - Dépôt surveillé : sources, derniers fichiers, indicateurs, volet de réglage, adresse e-mail ;
 * - Métadonnées : la règle créée par la portée est visible dans l'onglet « Règles de classement ».
 */

const RACINE = process.cwd();

type Preparation = {
  compte: string;
  mot_de_passe: string;
  a_controler: number;
  classee: number;
  import: number;
  fonds: string;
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
      if ((await fetch(`${url}/sante`)).ok) return;
    } catch {
      // amorçage
    }
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error('serveur traiter-import indisponible');
}

function preparer(): Preparation {
  const sortie = execFileSync('php', ['tests/e2e/preparer-traiter-import.php'], {
    cwd: RACINE, env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test' },
  }).toString();
  return JSON.parse(sortie.trim()) as Preparation;
}

async function pageConnectee(browser: Browser): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(prep.compte);
  await page.getByTestId('mot-de-passe-connexion').fill(prep.mot_de_passe);
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 15_000 });
  return { page, fermer: () => contexte.close() };
}

test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  prep = preparer();
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: prep.fonds, INGESTION_ADRESSE: 'depot@exemple-fictif.test' },
    stdio: 'ignore',
  });
  await attendreSante(base);
});

test.afterAll(() => {
  serveur?.kill();
});

test('À traiter : « Pourquoi ? » mène au passage, la portée est explicite', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto(`/a-traiter?doc=${prep.a_controler}`);
    await page.getByTestId('pourquoi-resume').click(); // bloc « Pourquoi » replié par défaut
    await expect(page.getByTestId('pourquoi')).toBeVisible();
    await expect(page.getByTestId('justification-montant')).toContainText('Total CHF 1 254.00');
    await expect(page.getByTestId('justification-montant')).toContainText('page 1');

    // L'aperçu est le document RÉEL. Le montant a été localisé : le clic pose sa zone sur
    // la vraie page. Ce clic arrive avant la fin du chargement du PDF : il doit attendre,
    // jamais geler l'onglet (régression `rendreJusqua`).
    await page.getByTestId('justification-montant').click();
    const zoneApercu = page.getByTestId('apercu-zone');
    await expect(zoneApercu).toBeVisible({ timeout: 10_000 });
    const zone = await zoneApercu.boundingBox();
    expect(zone?.width ?? 0).toBeGreaterThan(4);
    expect(zone?.height ?? 0).toBeGreaterThan(2);
    await expect(page.getByTestId('apercu-zone')).toHaveCount(1);

    // La date n'a pas de coordonnées lues : l'absence est NOMMÉE, la zone précédente est
    // retirée et aucune position n'est inventée.
    await page.getByTestId('justification-date').click();
    await expect(page.getByTestId('apercu')).toHaveAttribute('data-sans-zone', '1');
    await expect(page.getByTestId('apercu-zone')).toHaveCount(0);

    // Portée explicite : document seul / document et prochains de l'émetteur.
    const portee = page.getByTestId('portee-correction');
    await expect(portee).toContainText('Ma correction s’applique à');
    await expect(portee.locator('input[name="portee"]')).toHaveCount(2);
    await expect(portee.locator('input[value="emetteur"]')).toBeEnabled();

    // Le seuil d'Olivier est rappelé sur les champs obligatoires.
    await expect(page.getByTestId('champ-emetteur')).toHaveAttribute('required', '');
    await expect(page.getByTestId('champ-date')).toHaveAttribute('required', '');
  } finally {
    await fermer();
  }
});

test('Bilan d’import : compteurs, accès filtré, doublon et décision tracée', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto(`/imports?import=${prep.import}`);
    await expect(page.getByTestId('bilan-import')).toBeVisible();
    const compteurs = page.getByTestId('bilan-import-compteurs');
    await expect(compteurs).toContainText('5');
    await expect(compteurs).toContainText('classés');
    await expect(compteurs).toContainText('à vérifier');
    await expect(compteurs).toContainText('doublons');
    await expect(page.getByTestId('bilan-doublons')).toHaveText('2');

    const verifier = page.getByTestId('bilan-verifier-tout');
    await expect(verifier).toHaveAttribute('href', new RegExp(`/a-traiter\\?import=${prep.import}`));
    await expect(page.locator('[data-testid^="bilan-doublon-voir-"]').first()).toBeVisible();
    await expect(page.locator('[data-testid^="bilan-doublon-importer-"]').first()).toBeEnabled();

    // « Importer quand même » crée un second document et laisse l'original intact.
    await page.locator('[data-testid^="bilan-doublon-importer-"]').first().click();
    await expect(page.getByTestId('imports-message')).toContainText('Doublon importé');
    await expect(page.getByTestId('bilan-doublons')).toHaveText('1');

    // « Ignorer » retire l'autre doublon de la file sans effacer sa trace.
    await page.locator('[data-testid^="bilan-doublon-ignorer-"]').first().click();
    await expect(page.getByTestId('imports-message')).toContainText('Doublon ignoré');
    await expect(page.getByTestId('bilan-doublons')).toHaveText('0');
  } finally {
    await fermer();
  }
});

test('Bilan d’import : le volet « Import terminé » s’ouvre après un dépôt', async ({ browser }) => {
  test.setTimeout(60_000);
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/a-traiter');
    await expect(page.getByTestId('ecran-a-traiter')).toBeVisible();
    // Le gabarit de la maquette n'a plus la zone de dépôt locale : la fonction reste atteignable par
    // « Plus d'options › Déposer des documents », puis le dépôt global de /deposer fait le reste.
    await page.getByTestId('menu-plus-a-traiter').click();
    await page.getByTestId('lien-deposer').click();
    await expect(page).toHaveURL(/\/deposer/);
    await page.waitForFunction(() => Boolean((window as unknown as { GedDepot?: unknown }).GedDepot));
    // Une pièce synthétique au contenu unique : jamais un doublon d'un autre parcours.
    const modele = readFileSync(join(RACINE, 'tests/corpus/apercu/documents/204-contrat-maintenance.pdf'));
    const unique = Buffer.concat([modele, Buffer.from(`\n% e2e bilan ${Date.now()}\n`)]);
    await page.getByTestId('depot-champ-fichiers').setInputFiles({
      name: 'bilan-e2e.pdf', mimeType: 'application/pdf', buffer: unique,
    });
    await expect(page.locator('[data-testid="depot-envoi"]').last()).toContainText('Reçu', { timeout: 30_000 });

    // Le bilan du dépôt reste consultable dans Mes imports (dernier import).
    await page.goto('/imports');
    const bilan = page.getByTestId('bilan-import');
    await expect(bilan).toBeVisible({ timeout: 30_000 });
    await expect(bilan).toContainText('Import terminé');
    await expect(bilan).toContainText('1 fichier');
    await expect(page.getByTestId('bilan-import-compteurs')).toContainText('reçus');
    await expect(page.getByTestId('bilan-import-lien')).toBeVisible();
  } finally {
    await fermer();
  }
});

test('Dépôt surveillé : sources, indicateurs, réglage et adresse e-mail', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    // Sources et réglages vivent sur l'écran classique du dépôt surveillé (le gabarit de la maquette
    // expose ses indicateurs ; les formulaires détaillés restent dans `?classique=1`).
    await page.goto('/depot-fileserver?classique=1');
    await expect(page.getByTestId('ecran-depot-fileserver')).toBeVisible();
    await expect(page.getByTestId('depot-sources')).toContainText('Scanner bureau');
    await expect(page.getByTestId('depot-sources')).toContainText('Export comptabilité');
    await expect(page.getByTestId('depot-indicateur-recus')).toBeVisible();
    await expect(page.getByTestId('depot-source-reglage')).toBeVisible();
    await expect(page.getByTestId('depot-source-nom')).toHaveValue('Scanner bureau');
    await expect(page.getByTestId('depot-adresse-depot')).toContainText('depot@exemple-fictif.test');
  } finally {
    await fermer();
  }
});

test('Métadonnées : la règle de portée est consultable et retirable', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    // Les correspondances (règles de portée) vivent sur l'écran classique de Métadonnées.
    await page.goto('/metadonnees?classique=1');
    await page.getByTestId('onglet-correspondances').click();
    await expect(page.getByTestId('table-correspondances').first()).toContainText('Fournisseur Fictif SA');
    await expect(page.getByTestId('table-correspondances').first()).toContainText('Facture');
    await expect(page.getByTestId('correspondance-supprimer-0').first()).toBeVisible();
  } finally {
    await fermer();
  }
});
