import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter } from './connexion';

/**
 * Budget du lot « une seule bibliothèque » : un dossier de 100 documents s'affiche en VIGNETTES en
 * moins d'une seconde, miniatures EN CACHE. Le corpus est dédié (dossier `E2E_Vignettes_100`, 100
 * pièces synthétiques, vignettes déjà copiées dans `.apercu/`) : aucune conversion n'est payée par la
 * mesure. Le premier passage chauffe le cache du navigateur ; la mesure porte sur le second.
 *
 * Le projet Playwright `budgets` a son propre serveur : la file du serveur mono-processus ne fausse
 * pas la mesure (`php -S`).
 */
const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };

test.beforeAll(() => {
  // Le corpus de recherche remet les tables de fonds à zéro ; le corpus du budget est posé APRÈS.
  execFileSync('php', ['tests/e2e/preparer-recherche.php'], { cwd: process.cwd(), env: ENV, stdio: 'ignore' });
  execFileSync('php', ['tests/oracles/socle/preparer-vignettes-100.php'], { cwd: process.cwd(), env: ENV, stdio: 'ignore' });
});

test.afterAll(() => {
  execFileSync('php', ['tests/oracles/socle/nettoyer-vignettes-100.php'], { cwd: process.cwd(), env: ENV, stdio: 'ignore' });
});

async function attendreVignettes(page: import('@playwright/test').Page, nombre: number): Promise<void> {
  // Cadre unique : la carte du dossier est une tuile `.kg-tile.vignette` qui porte l'identifiant du
  // document dans `data-ged-id` (l'ancien explorateur classique le portait dans `data-id`).
  await page.waitForFunction((n) => document.querySelectorAll('.vignette[data-ged-id]').length === n,
    nombre, { timeout: 20_000 });
}

async function attendreImagesVisibles(page: import('@playwright/test').Page): Promise<void> {
  await page.waitForFunction(() => {
    const images = [...document.querySelectorAll('.vignette-image')].filter((image) => {
      const r = image.getBoundingClientRect();
      return r.top < window.innerHeight && r.bottom > 0;
    });
    return images.length > 0 && images.every((image) => (image as HTMLImageElement).complete);
  }, undefined, { timeout: 10_000 });
}

test('documents : 100 pièces en vignettes s’affichent en moins d’une seconde, miniatures en cache', async ({ page }) => {
  test.setTimeout(120_000);
  await connecter(page);

  // Cadre unique : `/documents` est LA bibliothèque (l'ancienne adresse `/explorateur` y redirige).
  // `limite=100` demande la page entière du dossier : le budget porte sur 100 cartes affichées, pas
  // sur la pagination par défaut (50).
  const url = '/documents?dossier=E2E_Vignettes_100&affichage=vignettes&limite=100';

  // Passage de chauffe : les 100 vignettes entrent dans le cache HTTP du navigateur. On n'attend PAS
  // `load` : le chargement paresseux des images ne fait pas partie de « l'écran s'affiche ».
  await page.goto(url, { waitUntil: 'domcontentloaded' });
  await attendreVignettes(page, 100);
  await attendreImagesVisibles(page);
  // Les vignettes de la première rangée sont réellement en cache avant de mesurer : sans cette
  // attente, leurs requêtes encore en vol feraient la queue devant le serveur mono-processus.
  await page.waitForLoadState('networkidle', { timeout: 90_000 });

  // Mesure : même écran, cache chaud, du début de navigation aux 100 cartes affichées.
  const debut = Date.now();
  await page.goto(url, { waitUntil: 'domcontentloaded' });
  await attendreVignettes(page, 100);
  const cartes = Date.now() - debut;
  await attendreImagesVisibles(page);
  const complet = Date.now() - debut;

  test.info().annotations.push({
    type: 'budget',
    description: `100 documents en vignettes : cartes ${cartes} ms, vignettes visibles ${complet} ms (< 1 000)`,
  });

  // Cadre unique : la carte de la tuile est `.kg-tile.vignette` (identifiant dans `data-ged-id`),
  // son image porte la classe `.vignette-image` du composant Vignette.
  await expect(page.locator('.vignette[data-ged-id]')).toHaveCount(100);
  await expect(page.locator('img.vignette-image')).toHaveCount(100);
  // Chargement paresseux : le dossier ne télécharge pas 100 vignettes avant le premier défilement.
  const chargements = await page.locator('img.vignette-image').evaluateAll(
    (images) => images.map((image) => image.getAttribute('loading')),
  );
  expect(chargements.every((valeur) => valeur === 'lazy')).toBe(true);

  expect(cartes, '100 cartes en vignettes sous 1 s, miniatures en cache').toBeLessThan(1000);
  expect(complet, 'première rangée de vignettes (cache chaud) sous 1 s').toBeLessThan(1000);
});
