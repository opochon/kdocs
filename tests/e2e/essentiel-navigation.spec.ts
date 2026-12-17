import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { connecter } from './connexion';

/**
 * Lot dc-essentiel — preuve d'écran et mesure de gestes.
 *
 * Ce parcours fixe la fenêtre à 1366 × 768, prépare le fonds synthétique habituel (`preparer-ecrans.php`,
 * base gedv2_test uniquement) et produit :
 *   - les captures de l'accueil, du rail fermé, du rail ouvert et de la fiche ;
 *   - le nombre de clics depuis l'accueil pour Documents, À traiter et Recherche (1 chacun) ;
 *   - le nombre de clics depuis la fiche pour restaurer une version (2 : onglet Versions, Restaurer) ;
 *   - l'accès à un écran d'administration en 2 clics au plus (Administration, puis l'écran).
 * Le détail mesuré est écrit dans `/srv/lots/captures-essentiel2/clics.json` avec les captures.
 */

const RACINE = process.cwd();
const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };
const CAPTURES = '/srv/lots/captures-essentiel2';
const ETAT = path.join(RACINE, 'var', 'e2e-ecrans.json');

test.use({ viewport: { width: 1366, height: 768 }, locale: 'fr-CH' });

type Etat = {
  facture: { id: number };
};

function etat(): Etat {
  return JSON.parse(fs.readFileSync(ETAT, 'utf8')) as Etat;
}

test.beforeAll(() => {
  fs.mkdirSync(CAPTURES, { recursive: true });
  execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { cwd: RACINE, env: ENV });
});

test.afterAll(() => {
  execFileSync('php', ['tests/e2e/nettoyer-ecrans.php'], { cwd: RACINE, env: ENV });
});

async function retourAccueil(page: Page): Promise<void> {
  await page.getByTestId('logo-accueil').click();
  await expect(page).toHaveURL(/\/tableau-de-bord$/);
  await page.waitForLoadState('load');
}

test('accueil, rail fermé/ouvert et fiche : captures 1366×768 et clics mesurés', async ({ page }) => {
  test.setTimeout(120_000);
  await connecter(page);

  // Depuis l'accueil, un clic mène à chacun des trois écrans de travail.
  await retourAccueil(page);
  await expect(page.getByTestId('ecran-accueil')).toBeVisible();
  await expect(page.getByTestId('accueil-etat-technique')).toBeVisible();
  await page.waitForTimeout(250);
  await page.screenshot({ path: path.join(CAPTURES, 'essentiel-accueil-1366x768.png') });

  const rail = page.locator('nav.rail[data-testid="menu"]');
  const details = rail.locator('details.kg-rail__admin');
  await expect(details).not.toHaveAttribute('open', '');
  await expect(page.getByTestId('menu-administration')).toBeVisible();

  const clics: Record<string, number> = {};
  for (const [cle, testid, url] of [
    ['documents', 'menu-explorateur', /\/documents$/],
    ['a_traiter', 'menu-a-traiter', /\/a-traiter$/],
    ['recherche', 'menu-recherche', /\/recherche$/],
  ] as const) {
    let compte = 0;
    await page.getByTestId(testid).click();
    compte++;
    clics[cle] = compte;
    await expect(page).toHaveURL(url);
    await page.waitForLoadState('load');
    if (cle === 'documents') {
      // Capture du rail fermé depuis un écran de travail (Administration repliée).
      await page.waitForTimeout(200);
      await page.screenshot({ path: path.join(CAPTURES, 'essentiel-rail-ferme-1366x768.png') });
    }
    await retourAccueil(page);
  }
  expect(clics).toEqual({ documents: 1, a_traiter: 1, recherche: 1 });

  // Administration : ouverte d'un clic, écran atteint au second clic.
  const enregistrement = page.waitForResponse((r) => r.url().includes('/reglages/rail-administration'));
  await page.getByTestId('menu-administration').click();
  expect((await enregistrement).ok()).toBe(true);
  await expect(details).toHaveAttribute('open', '');
  await expect(rail.locator('.kg-rail__groupe').first()).toBeVisible();
  await expect(rail.locator('.kg-rail__groupe')).not.toHaveCount(0);
  await page.waitForTimeout(200);
  await page.screenshot({ path: path.join(CAPTURES, 'essentiel-rail-ouvert-1366x768.png') });

  let clicsAdmin = 1;
  await page.getByTestId('menu-application').click();
  clicsAdmin++;
  await expect(page.getByTestId('ecran-application')).toBeVisible();
  await page.waitForLoadState('load');
  expect(clicsAdmin, 'un écran d’administration est atteint en deux clics au plus').toBeLessThanOrEqual(2);

  // Referme le groupe (choix mémorisé par compte) avant la capture de la fiche.
  const fermeture = page.waitForResponse((r) => r.url().includes('/reglages/rail-administration'));
  await page.getByTestId('menu-administration').click();
  expect((await fermeture).ok()).toBe(true);
  await expect(details).not.toHaveAttribute('open', '');

  // Fiche : barre d'actions courantes, gestes secondaires dans « Plus », restauration en 2 clics.
  const document = etat().facture.id;
  const v2 = path.join(RACINE, 'var', 'oracles', 'essentiel', 'version-v2.pdf');
  fs.mkdirSync(path.dirname(v2), { recursive: true });
  fs.writeFileSync(v2, '%PDF-1.4\n% essentiel v2 synthétique\n%%EOF\n');
  await page.goto(`/documents/${document}`);
  await page.waitForLoadState('load');
  await expect(page.getByTestId('ecran-document')).toBeVisible();
  for (const testid of ['ouvrir-dans-word', 'action-telecharger', 'deplacer-vers', 'partager', 'document-menu-plus']) {
    await expect(page.getByTestId(testid)).toBeVisible();
  }
  await expect(page.getByTestId('action-nouvelle-version')).toBeHidden();

  await page.getByTestId('document-menu-plus').click();
  await page.getByTestId('action-nouvelle-version').click();
  await expect(page.getByTestId('dialogue-nouvelle-version')).toBeVisible();
  await page.getByTestId('document-fichier-version').setInputFiles(v2);
  await page.getByTestId('document-envoyer-version').click();
  await page.waitForLoadState('load');
  await expect(page.getByTestId('version-succes')).toBeVisible();

  await page.waitForTimeout(250);
  await page.screenshot({ path: path.join(CAPTURES, 'essentiel-fiche-1366x768.png') });

  // Les droits effectifs (Accès) et le journal (Activité) sont dans les onglets, sans doublon dans « Plus ».
  await expect(page.getByTestId('onglet-versions')).toBeVisible();
  await expect(page.getByTestId('onglet-historique')).toBeVisible();
  await expect(page.getByTestId('onglet-liens-notes')).toBeVisible();
  await page.locator('[popovertarget="autres-onglets"]').click();
  await expect(page.getByTestId('onglet-acces')).toBeVisible();
  await expect(page.getByTestId('onglet-partager')).toBeVisible();
  await page.keyboard.press('Escape');
  await page.getByTestId('document-menu-plus').click();
  await expect(page.getByTestId('action-vue-classique')).toBeVisible();
  await expect(page.locator('.kg-menu--flottant').getByText('Historique des versions')).toHaveCount(0);
  await page.keyboard.press('Escape');

  let clicsRestauration = 0;
  await page.getByTestId('onglet-versions').click();
  clicsRestauration++;
  await page.waitForLoadState('load');
  await expect(page.getByTestId('restaurer-version-1')).toBeVisible();
  await expect(page.getByTestId('restaurer-version-2')).toHaveCount(0);
  await page.screenshot({ path: path.join(CAPTURES, 'essentiel-fiche-versions-1366x768.png') });
  await Promise.all([
    page.waitForURL(/version_succes=/, { timeout: 15_000 }),
    page.getByTestId('restaurer-version-1').click(),
  ]);
  clicsRestauration++;
  await page.waitForLoadState('load');
  await expect(page.getByTestId('version-succes')).toContainText('v3');

  const mesures = {
    fenetre: '1366x768',
    clics_depuis_accueil: { documents: clics.documents, a_traiter: clics.a_traiter, recherche: clics.recherche },
    clics_restaurer_version_depuis_fiche: clicsRestauration,
    clics_ecran_administration: clicsAdmin,
    captures: [
      'essentiel-accueil-1366x768.png',
      'essentiel-rail-ferme-1366x768.png',
      'essentiel-rail-ouvert-1366x768.png',
      'essentiel-fiche-1366x768.png',
      'essentiel-fiche-versions-1366x768.png',
    ],
  };
  fs.writeFileSync(path.join(CAPTURES, 'clics.json'), `${JSON.stringify(mesures, null, 2)}\n`, 'utf8');
  expect(clicsRestauration).toBe(2);
});
