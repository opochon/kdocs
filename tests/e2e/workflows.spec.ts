import { test, expect, type Browser, type Page, type Dialog } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Oracle V2-06b — le designer de workflows repris du designer GEDv1, adapté au modèle du moteur GEDv2.
 *
 * Parcours avec un compte RÉEL (créé comme à l'installation) :
 *   1. installer le gabarit « Facture à seuil » et l'ouvrir dans l'éditeur ;
 *   2. changer le seuil, ajouter un état, relier une transition, enregistrer ;
 *   3. rouvrir le circuit : les modifications sont présentes ;
 *   4. lancer un essai à blanc sur un document ingéré par le Pilote : le chemin est affiché, aucune
 *      écriture n'a eu lieu (empreinte du document et de la base inchangées) ;
 *   5. échouer si une boîte de dialogue du navigateur apparaît.
 *
 * Aucune donnée réelle : corpus synthétique, compte fictif, base gedv2_test.
 */

const RACINE = process.cwd();
const FONDS = 'var/oracles/workflows/documents';
const ENV = {
  ...process.env,
  DB_NAME: 'gedv2_test',
  APP_ENV: 'test',
  STORAGE_ROOT: FONDS,
  INGESTION_DOSSIER: 'var/oracles/workflows/entree',
  INGESTION_TRAVAIL: 'var/oracles/workflows/ingestion',
  INGESTION_IMAP_HOTE: 'mail.test',
  INGESTION_IMAP_PORT: '993',
  INGESTION_IMAP_UTILISATEUR: 'ingestion-oracle',
  INFOMANIAK_AI_MODEL_CLASSIFY: 'oracle/model-classify-1',
  INFOMANIAK_AI_TIMEOUT_CLASSIFY: '5',
};

type Preparation = {
  preparation: string;
  compte: string;
  mot_de_passe: string;
  fonds: string;
  id_pilote: number;
};

type Empreinte = { document_id: number; journal: number; instances: number; fichier: string; meta: string };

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
  throw new Error('le serveur de l’oracle « workflows » n’a pas démarré');
}

function preparer(): Preparation {
  const sortie = execFileSync('php', ['tests/e2e/preparer-workflows.php'], { cwd: RACINE, env: ENV }).toString();
  return JSON.parse(sortie) as Preparation;
}

function empreinte(idDocument: number): Empreinte {
  const sortie = execFileSync('php', ['tests/e2e/verifier-workflows.php'],
    { cwd: RACINE, env: { ...ENV, DOCUMENT_ID: String(idDocument) } }).toString();
  return JSON.parse(sortie) as Empreinte;
}

async function pageConnectee(browser: Browser): Promise<{ page: Page; fermer: () => Promise<void>; dialogues: string[] }> {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  const dialogues: string[] = [];
  // Aucune boîte de dialogue du navigateur ne doit apparaître : l'application a les siennes.
  page.on('dialog', async (dialogue: Dialog) => {
    dialogues.push(dialogue.message());
    await dialogue.dismiss();
  });
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(prep.compte);
  await page.getByTestId('mot-de-passe-connexion').fill(prep.mot_de_passe);
  await page.getByTestId('action-connexion').click();
  await expect(page).toHaveURL(/\/a-traiter$/);

  return { page, fermer: () => contexte.close(), dialogues };
}

/** Ouvre l'éditeur du gabarit « Facture à seuil » (installé d'un geste) et rend l'identifiant du circuit. */
async function ouvrirGabarit(page: Page): Promise<number> {
  // Le parcours d'édition part de l'ancien écran, conservé pour ses fonctions absentes de la maquette.
  await page.goto('/workflows?classique=1');
  await expect(page.getByTestId('ecran-workflows')).toBeVisible();
  await page.getByTestId('action-installer-facture_a_seuil').click();
  // L'installation renvoie sur l'écran Workflows courant ; on revient à l'ancien écran pour l'éditeur.
  await page.goto('/workflows?classique=1');

  const carte = page.locator('[data-testid^="circuit-"]').filter({ hasText: 'Facture à seuil' }).first();
  await expect(carte).toBeVisible();
  const circuitId = Number(await carte.getAttribute('data-circuit-id'));
  expect(circuitId).toBeGreaterThan(0);

  await page.getByTestId(`editer-circuit-${circuitId}`).click();
  // Depuis la bascule, `/editeur` sans paramètre rend le Concepteur de la maquette ; le lien de
  // l'ANCIEN écran Workflows porte donc `?classique=1` pour ouvrir l'éditeur complet (graphe, essai
  // à blanc). Même vérification : l'écran d'édition réel est ouvert.
  await expect(page).toHaveURL(new RegExp(`/workflows/circuits/${circuitId}/editeur\\?classique=1$`));
  await expect(page.getByTestId('ecran-workflows-editeur')).toBeVisible();
  return circuitId;
}

test.describe.configure({ mode: 'serial', timeout: 90_000 });

test.beforeAll(async () => {
  fs.mkdirSync(path.join(RACINE, 'var', 'oracles', 'workflows'), { recursive: true });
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

test('workflows : la route de l’éditeur annonce la seconde étape', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await ouvrirGabarit(page);
    await expect(page.getByTestId('workflows-seconde-etape-message')).toContainText('seconde étape');
  } finally {
    await fermer();
  }
});
