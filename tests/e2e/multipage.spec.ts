import { test, expect, devices, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';

/**
 * Parcours « Numériser plusieurs pages » sur smartphone (Pixel 7 émulé), lot multipage.
 *
 *   1. Dépôt rapide : « Numériser plusieurs pages » est la PREMIÈRE entrée du menu ;
 *   2. trois pages (rouge, verte, bleue) sont ajoutées ; on en réordonne et supprime une, puis on la remet ;
 *   3. reprise : après un rechargement de la page, les pages sont toujours là (IndexedDB) ;
 *   4. envoi : UN seul PDF de 3 pages, dans l'ordre choisi, passe par le découpeur de production
 *      puis arrive dans « À traiter » comme UN document ;
 *   5. l'envoi réussi vide le brouillon local.
 *
 * Aucune donnée réelle : images synthétiques, compte fictif, base gedv2_test.
 */

const RACINE = process.cwd();
const ENV = {
  ...process.env,
  DB_NAME: 'gedv2_test',
  APP_ENV: 'test',
  STORAGE_ROOT: 'var/oracles/mobile/documents',
  INGESTION_DOSSIER: 'var/oracles/mobile/entree',
  INGESTION_TRAVAIL: 'var/oracles/mobile/ingestion',
  INGESTION_IMAP_HOTE: 'mail.test',
  INGESTION_IMAP_PORT: '993',
  INGESTION_IMAP_UTILISATEUR: 'ingestion-oracle',
  INFOMANIAK_AI_MODEL_CLASSIFY: 'oracle/model-classify-1',
};

let serveur: ChildProcess | undefined;
let base = '';

function crc32(tampon: Buffer): number {
  let c, crc = 0xffffffff;
  for (const octet of tampon) {
    c = (crc ^ octet) & 0xff;
    for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
    crc = (crc >>> 8) ^ c;
  }
  return (crc ^ 0xffffffff) >>> 0;
}

/** PNG uni 120×160 de la couleur donnée (marqué d'un jeton : l'empreinte change à chaque passage). */
function png(rouge: number, vert: number, bleu: number, jeton: string): Buffer {
  const l = 120, h = 160;
  const brut = Buffer.alloc((l * 3 + 1) * h);
  for (let y = 0; y < h; y++) {
    for (let x = 0; x < l; x++) brut.set([rouge, vert, bleu], y * (l * 3 + 1) + 1 + x * 3);
  }
  const bloc = (type: string, donnees: Buffer): Buffer => {
    const t = Buffer.concat([Buffer.from(type, 'ascii'), donnees]);
    const long = Buffer.alloc(4); long.writeUInt32BE(donnees.length);
    const somme = Buffer.alloc(4); somme.writeUInt32BE(crc32(t));
    return Buffer.concat([long, t, somme]);
  };
  const entete = Buffer.alloc(13);
  entete.writeUInt32BE(l, 0); entete.writeUInt32BE(h, 4); entete[8] = 8; entete[9] = 2;
  return Buffer.concat([
    Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
    bloc('IHDR', entete), bloc('tEXt', Buffer.from(`jeton\0${jeton}`, 'latin1')),
    bloc('IDAT', zlib.deflateSync(brut)), bloc('IEND', Buffer.alloc(0)),
  ]);
}

async function portLibre(): Promise<number> {
  return new Promise((resolve, reject) => {
    const sonde = createServer();
    sonde.once('error', reject);
    sonde.listen(0, '127.0.0.1', () => {
      const a = sonde.address();
      const port = typeof a === 'object' && a !== null ? a.port : 0;
      sonde.close(() => resolve(port));
    });
  });
}

async function attendreSante(url: string): Promise<void> {
  for (let essai = 0; essai < 100; essai++) {
    try { if ((await fetch(`${url}/sante`)).ok) return; } catch { /* amorçage */ }
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error('le serveur du parcours multipage n’a pas démarré');
}

test.describe.configure({ mode: 'serial', timeout: 120_000 });

test.beforeAll(async () => {
  fs.mkdirSync(path.join(RACINE, 'var', 'oracles', 'mobile'), { recursive: true });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'],
    { cwd: RACINE, env: ENV, stdio: 'ignore' });
  await attendreSante(base);
});

test.afterAll(() => { serveur?.kill(); });

async function connecter(page: Page, compte: string, mdp: string): Promise<void> {
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(compte);
  await page.getByTestId('mot-de-passe-connexion').fill(mdp);
  await page.getByTestId('action-connexion').click();
  await expect(page).toHaveURL(/\/a-traiter$/);
  await page.locator('html[data-ged-js="1"]').waitFor({ state: 'attached' });
}

test('Pixel 7 : 3 pages photographiées, réordonnées, reprises après rechargement, envoyées en UN PDF', async ({ browser }) => {
  const prep = JSON.parse(execFileSync('php', ['tests/e2e/preparer-mobile.php'], { cwd: RACINE, env: ENV }).toString());
  const jeton = String(prep.jeton);
  const contexte = await browser.newContext({ ...devices['Pixel 7'], baseURL: base, locale: 'fr-CH' });
  const page = await contexte.newPage();
  const erreurs: string[] = [];
  page.on('pageerror', (e) => erreurs.push(e.message));
  try {
    await connecter(page, prep.compte, prep.mot_de_passe);

    // 1) Le bouton est la première entrée du Dépôt rapide.
    await page.getByTestId('depot-global-nouveau').click();
    const entrees = page.locator('.kg-menu--depot .kg-menu__entree');
    await expect(entrees.first()).toHaveAttribute('data-testid', 'depot-global-multipage');
    await expect(entrees.first()).toContainText('Numériser plusieurs pages');
    await expect(entrees.first()).toBeInViewport();
    await entrees.first().click();
    await expect(page.getByTestId('multipage')).toBeVisible();
    const photo = page.getByTestId('multipage-champ-photo');
    await expect(photo).toHaveAttribute('capture', 'environment');
    await expect(photo).toHaveAttribute('accept', 'image/*');

    // 2) Capture page par page : rouge, verte, bleue.
    const couleurs: Array<[number, number, number]> = [[220, 20, 20], [20, 200, 20], [20, 20, 220]];
    const noms = ['rouge', 'verte', 'bleue'];
    for (let i = 0; i < 3; i++) {
      await photo.setInputFiles({ name: `${noms[i]}.png`, mimeType: 'image/png', buffer: png(...couleurs[i], jeton) });
      await expect(page.getByTestId(`multipage-page-${i + 1}`)).toBeVisible();
    }
    await expect(page.getByTestId('multipage-compteur')).toContainText('3 pages');

    // Réordonner : la bleue monte en tête (bleue, rouge, verte), puis une page est supprimée et reprise.
    await page.getByTestId('multipage-monter-3').click();
    await page.getByTestId('multipage-monter-2').click();
    await page.getByTestId('multipage-supprimer-3').click();
    await expect(page.getByTestId('multipage-compteur')).toContainText('2 pages');
    await page.getByTestId('multipage-champ-galerie').setInputFiles({ name: 'verte.png', mimeType: 'image/png', buffer: png(...couleurs[1], jeton) });
    await expect(page.getByTestId('multipage-page-3')).toBeVisible();

    // 3) Reprise : rechargement de la page, les 3 pages sont conservées et le menu le dit.
    await page.reload();
    await page.locator('html[data-ged-js="1"]').waitFor({ state: 'attached' });
    await page.getByTestId('depot-global-nouveau').click();
    await expect(page.getByTestId('depot-global-multipage')).toContainText('Reprendre le scan (3 pages)');
    await page.getByTestId('depot-global-multipage').click();
    await expect(page.getByTestId('multipage-compteur')).toContainText('3 pages');
    await expect(page.locator('[data-testid^="multipage-page-"] img')).toHaveCount(3);

    // 4) Envoi en un lot.
    await page.getByTestId('multipage-envoyer').click();
    await expect(page.getByTestId('multipage-message')).toContainText('Document de 3 pages envoyé');
    await expect(page.getByTestId('multipage-compteur')).toContainText('Aucune page');

    // 5) Le brouillon local est vidé : rechargé, le menu a retrouvé son libellé d'origine.
    await page.reload();
    await page.locator('html[data-ged-js="1"]').waitFor({ state: 'attached' });
    await page.getByTestId('depot-global-nouveau').click();
    await expect(page.getByTestId('depot-global-multipage')).toHaveText('Numériser plusieurs pages');
  } finally {
    await contexte.close();
  }

  // Côté serveur : UN PDF de 3 pages, dans l'ordre choisi (bleue, rouge, verte), un seul document rangé.
  const passage = JSON.parse(execFileSync('php', ['tests/e2e/passer-multipage.php'], { cwd: RACINE, env: ENV }).toString());
  console.log('passage multipage', JSON.stringify(passage));
  expect(passage.pages).toBe(3);
  expect(passage.pieces).toBe(1);
  const dominante = (c: number[]) => ['rouge', 'verte', 'bleue'][c.indexOf(Math.max(...c))];
  expect(passage.couleurs.map(dominante)).toEqual(['bleue', 'rouge', 'verte']);

  const contexte2 = await browser.newContext({ ...devices['Pixel 7'], baseURL: base, locale: 'fr-CH' });
  try {
    const p2 = await contexte2.newPage();
    await connecter(p2, prep.compte, prep.mot_de_passe);
    await p2.goto('/a-traiter');
    await p2.locator('html[data-ged-js="1"]').waitFor({ state: 'attached' });
    await p2.getByTestId('file-repli').click();
    await expect(p2.getByTestId(`file-item-${passage.document}`)).toBeVisible();
  } finally {
    await contexte2.close();
  }
  expect(erreurs, erreurs.join(' | ')).toEqual([]);
});
