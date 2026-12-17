import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';
import { connecter } from './connexion';

/**
 * Volet « Classement proposé » de À traiter : actions collées en haut, champs directement éditables,
 * pas de mode « Corriger », portée de la correction seulement après modification.
 * Preuve à 1366×768 et 1920×1080, captures dans /srv/lots/captures-atraiter/.
 */

const RACINE = process.cwd();
const DOSSIER_ORACLE = path.join(RACINE, 'var', 'oracles', 'interface');
const FONDS = path.join(DOSSIER_ORACLE, 'documents');

type Preparation = { emetteur: string; ids: number[]; index_divergent: string };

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
  throw new Error('le serveur de l’oracle « À traiter » n’a pas démarré');
}

function preparer(): Preparation {
  const sortie = execFileSync('php', ['tests/oracles/interface/preparer-a-traiter.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS },
  }).toString();
  return JSON.parse(sortie) as Preparation;
}

function classerPiece4(): { source: string; type: string; valide: boolean; emetteur: string } {
  const sortie = execFileSync('php', ['tests/oracles/interface/classer-piece-4.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS },
  }).toString();
  return JSON.parse(sortie);
}

async function pageConnectee(browser: Browser): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  await connecter(page);

  return { page, fermer: () => contexte.close() };
}

test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  fs.mkdirSync(DOSSIER_ORACLE, { recursive: true });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS },
    stdio: 'ignore',
  });
  await attendreSante(base);
});

test.afterAll(() => {
  serveur?.kill();
});

test.beforeEach(() => {
  prep = preparer();
});


const TAILLES = [
  { largeur: 1366, hauteur: 768 },
  { largeur: 1920, hauteur: 1080 },
];
const CAPTURES = '/srv/lots/captures-atraiter';

function lireDocument(id: number): { emetteur: string; type: string; statut: string } {
  return JSON.parse(execFileSync('php', ['tests/oracles/interface/lire-document.php', String(id)], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS },
  }).toString());
}

async function pageTaille(browser: Browser, largeur: number, hauteur: number): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: largeur, height: hauteur }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  await connecter(page);
  return { page, fermer: () => contexte.close() };
}

for (const { largeur, hauteur } of TAILLES) {
  test(`${largeur}×${hauteur} : actions et champs Type + Émetteur visibles sans défilement, pas de mode Corriger`, async ({ browser }) => {
    const { page, fermer } = await pageTaille(browser, largeur, hauteur);
    try {
      await page.goto(`/a-traiter?doc=${prep.ids[0]}`);
      await expect(page.getByTestId('action-corriger')).toHaveCount(0);
      for (const id of ['action-valider', 'action-passer', 'action-ecarter', 'champ-type', 'champ-emetteur']) {
        await expect(page.getByTestId(id), id).toBeInViewport({ ratio: 1 });
      }
      // Ordre : actions, puis champs, puis (repliés) pourquoi / indices / confiance.
      const y = async (id: string) => (await page.getByTestId(id).boundingBox())!.y;
      expect(await y('action-valider')).toBeLessThan(await y('champ-type'));
      expect(await y('champ-etiquettes')).toBeLessThan(await y('pourquoi-resume'));
      await expect(page.getByTestId('pourquoi-panneau')).not.toHaveAttribute('open', '');
      // Largeur du volet : 420 px au moins, l'aperçu garde de la place.
      const volet = (await page.locator('aside.volet-proposition').boundingBox())!;
      expect(volet.width).toBeGreaterThanOrEqual(419);
      expect((await page.getByTestId('apercu').boundingBox())!.width).toBeGreaterThan(250);
      // Rien n'est modifié : ni marque ni choix de portée.
      await expect(page.getByTestId('portee-correction')).toBeHidden();
      await expect(page.getByTestId('modifie-emetteur')).toBeHidden();
      fs.mkdirSync(CAPTURES, { recursive: true });
      await page.screenshot({ path: `${CAPTURES}/a-traiter-${largeur}x${hauteur}.png` });
      // Les barres restent visibles après défilement du volet.
      await page.locator('aside.volet-proposition').evaluate((n) => { n.scrollTop = n.scrollHeight; });
      await expect(page.getByTestId('action-valider')).toBeInViewport({ ratio: 1 });
      await page.screenshot({ path: `${CAPTURES}/a-traiter-${largeur}x${hauteur}-defile.png` });
    } finally {
      await fermer();
    }
  });
}

test('modifier l’émetteur marque le champ, révèle la portée, et Valider enregistre la valeur corrigée', async ({ browser }) => {
  const { page, fermer } = await pageTaille(browser, 1366, 768);
  try {
    await page.goto(`/a-traiter?doc=${prep.ids[0]}`);
    await expect(page.getByTestId('portee-correction')).toBeHidden();
    const corrige = `${prep.emetteur} Corrigé`;
    await page.getByTestId('champ-emetteur').fill(corrige);
    await expect(page.getByTestId('modifie-emetteur')).toBeVisible();
    await expect(page.getByTestId('portee-correction')).toBeVisible();
    await expect(page.getByTestId('portee-document')).toBeChecked();
    await expect(page.getByTestId('portee-emetteur')).toBeVisible();
    // Revenir à la valeur d'origine retire marque et portée.
    await page.getByTestId('champ-emetteur').fill(prep.emetteur);
    await expect(page.getByTestId('portee-correction')).toBeHidden();
    await page.getByTestId('champ-emetteur').fill(corrige);
    await expect(page.getByTestId('portee-correction')).toBeVisible();

    await page.getByTestId('action-valider').click();
    await expect(page.getByTestId(`file-item-${prep.ids[0]}`)).toHaveCount(0);
    await expect(page.getByTestId(`file-item-${prep.ids[1]}`)).toHaveAttribute('aria-current', 'true');
    const enregistre = lireDocument(prep.ids[0]);
    expect(enregistre.emetteur).toBe(corrige);
    expect(enregistre.statut).toBe('valide');
  } finally {
    await fermer();
  }
});

test('Valider sans modification enregistre la proposition telle quelle', async ({ browser }) => {
  const { page, fermer } = await pageTaille(browser, 1920, 1080);
  try {
    await page.goto(`/a-traiter?doc=${prep.ids[1]}`);
    await expect(page.getByTestId('champ-emetteur')).toHaveValue(prep.emetteur);
    await expect(page.getByTestId('portee-correction')).toBeHidden();
    await page.getByTestId('action-valider').click();
    await expect(page.getByTestId(`file-item-${prep.ids[1]}`)).toHaveCount(0);
    const enregistre = lireDocument(prep.ids[1]);
    expect(enregistre.emetteur).toBe(prep.emetteur);
    expect(enregistre.type).toBe('Facture');
    expect(enregistre.statut).toBe('valide');
  } finally {
    await fermer();
  }
});

test('le détail « Pourquoi » se déplie à la demande', async ({ browser }) => {
  const { page, fermer } = await pageTaille(browser, 1366, 768);
  try {
    await page.goto(`/a-traiter?doc=${prep.ids[0]}`);
    await expect(page.getByTestId('bloc-suggere')).toBeHidden();
    await page.getByTestId('pourquoi-resume').click();
    await expect(page.getByTestId('bloc-suggere')).toBeVisible();
    await expect(page.getByTestId('raison-controle')).toBeVisible();
  } finally {
    await fermer();
  }
});

test('téléphone 390×844 : « Valider » reste à portée du pouce, sans mode Corriger', async ({ browser }) => {
  const { page, fermer } = await pageTaille(browser, 390, 844);
  try {
    await page.goto(`/a-traiter?doc=${prep.ids[0]}`);
    await expect(page.getByTestId('action-corriger')).toHaveCount(0);
    await expect(page.getByTestId('action-valider')).toBeInViewport({ ratio: 1 });
    await expect(page.getByTestId('resume-proposition')).toBeVisible();
    await expect(page.getByTestId('champ-emetteur')).toHaveValue(prep.emetteur);
  } finally {
    await fermer();
  }
});
