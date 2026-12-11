import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { connecter } from './connexion';
import { resumer, verifierBudgets } from '../../tools/perf/mesure.mjs';

/**
 * Budgets v3-perf des pages réelles : temps SERVEUR maximal et networkidle médian, mesurés par
 * `tools/perf/mesurer-pages.mjs` sur 5 chargements par écran. Le test échoue si un écran repasse
 * au-dessus du contrat (serveur >= 250 ms, networkidle médian >= 800 ms) : c'est la garde du lot.
 */
test.describe.configure({ mode: 'serial', timeout: 180_000 });

// Le widget « À classer » lit le fonds RÉEL : ce test se prépare donc lui-même la pièce
// synthétique qu'il cherche, au lieu de dépendre de l'état laissé par un autre parcours.
const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };
test.beforeAll(() => {
  execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { cwd: process.cwd(), env: ENV });
});
test.afterAll(() => {
  execFileSync('php', ['tests/e2e/nettoyer-ecrans.php'], { cwd: process.cwd(), env: ENV });
});

test('les quatre écrans tiennent les budgets serveur et networkidle', async ({}, testInfo) => {
  const base = String(testInfo.project.use.baseURL ?? '');
  expect(base, 'le projet budgets a son propre serveur').toMatch(/^http:\/\/127\.0\.0\.1:\d+$/);
  const sortie = join(process.cwd(), 'var', 'perf', 'budget-pages.json');

  let stdout = '';
  try {
    stdout = execFileSync(process.execPath, [
      join(process.cwd(), 'tools', 'perf', 'mesurer-pages.mjs'),
      '--base', base, '--runs', '5', '--json', sortie, '--enforce',
    ], {
      cwd: process.cwd(),
      encoding: 'utf8',
      stdio: 'pipe',
      env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' },
    });
  } catch (erreur) {
    const e = erreur as { stdout?: string; stderr?: string };
    throw new Error(`budget dépassé par l’outil v3-perf\n${e.stdout ?? ''}\n${e.stderr ?? ''}`);
  }
  test.info().annotations.push({ type: 'budget', description: stdout.trim().split('\n').slice(0, 8).join(' | ') });

  const rapport = JSON.parse(readFileSync(sortie, 'utf8')) as {
    ecrans: Array<{
      id: string; serveurMaxMs: number; networkidleMedianMs: number; requetes: number; statuts: number[];
    }>;
  };
  expect(rapport.ecrans.map((e) => e.id)).toEqual(['tableau-de-bord', 'corbeille', 'journaux', 'documents']);
  for (const ecran of rapport.ecrans) {
    expect(ecran.statuts, `${ecran.id} : chaque chargement répond 200`).toEqual([200]);
    expect(ecran.serveurMaxMs, `${ecran.id} : serveur max < 250 ms`).toBeLessThan(250);
    expect(ecran.networkidleMedianMs, `${ecran.id} : networkidle médian < 800 ms`).toBeLessThan(800);
  }
});

test('l’outil rend la médiane ET le max des trois temps, pas seulement le serveur', () => {
  // Contrat de l'outil (mission v3-perf) : médiane et max du temps serveur, du DOMContentLoaded et
  // de networkidle. Un résumé qui ne garde que la médiane du DCL cache un pic de rendu.
  const resume = resumer([
    { serveur: 10, domContentLoaded: 20, networkidle: 30, requetes: 2, poidsOctets: 100, statut: 200 },
    { serveur: 40, domContentLoaded: 90, networkidle: 140, requetes: 5, poidsOctets: 500, statut: 200 },
    { serveur: 20, domContentLoaded: 40, networkidle: 60, requetes: 3, poidsOctets: 200, statut: 200 },
  ]);
  expect(resume.serveurMedianMs).toBe(20);
  expect(resume.serveurMaxMs).toBe(40);
  expect(resume.domMedianMs).toBe(40);
  expect(resume.domMaxMs).toBe(90);
  expect(resume.networkidleMedianMs).toBe(60);
  expect(resume.networkidleMaxMs).toBe(140);
  expect(resume.requetes).toBe(3);
  expect(resume.poidsOctets).toBe(200);
});

test('un écran qui ne répond pas 200 est refusé par le vérificateur', () => {
  // Oracle de l'outil : un temps mesuré sur une page en erreur ne vaut pas validation.
  const depassements = verifierBudgets([
    { id: 'panne', serveurMaxMs: 12, networkidleMedianMs: 34, statuts: [500] },
  ]);
  expect(depassements).toContain('panne : statut HTTP 500');
});

test('documents : le premier écran est rendu par la page, sans rappeler arbre ni liste', async ({ page }) => {
  await connecter(page);
  const demandes: string[] = [];
  page.on('request', (requete) => demandes.push(new URL(requete.url()).pathname));

  await page.goto('/explorateur');
  await page.waitForLoadState('networkidle');

  expect(demandes.filter((u) => u === '/explorateur/arbre'), 'aucun aller-retour arbre au chargement').toEqual([]);
  expect(demandes.filter((u) => u === '/explorateur/liste'), 'aucun aller-retour liste au chargement').toEqual([]);
  // Le cadre unique rend l'arbre et la première page CÔTÉ SERVEUR : le bloc de valeurs initial
  // `ged-maquette-valeurs` en est la preuve (l'ancien `#ged-documents-initial` n'existe plus).
  await expect(page.locator('#ged-maquette-valeurs')).toHaveCount(1);
  await expect(page.getByTestId('explorateur-arbre')).toBeVisible();
  await expect(page.getByTestId('explorateur-liste')).toBeVisible();
});

test('tableau de bord : les widgets sont peints par la page, sans une requête par widget', async ({ page }) => {
  await connecter(page);
  const demandes: string[] = [];
  page.on('request', (requete) => demandes.push(new URL(requete.url()).pathname));

  await page.goto('/tableau-de-bord');
  await page.waitForLoadState('networkidle');

  // Oracle v3-perf : huit requêtes JSON se mettaient en file sur un serveur mono-processus ; le
  // gabarit de la maquette (lot v5-brancher-accueil2) porte TOUTES ses données dans la page. Une requête
  // `/tableau-de-bord/widget/*` au chargement est un retour de la cascade (le budget networkidle
  // repasserait au-dessus de 800 ms).
  expect(demandes.filter((u) => u.startsWith('/tableau-de-bord/widget/')),
    'aucune cascade de requêtes widget au chargement').toEqual([]);
  await expect(page.locator('#ged-maquette-valeurs')).toHaveCount(1);
  await expect(page.getByTestId('widget-a-classer')).toHaveAttribute('data-widget-charge', '1');
  await expect(page.getByTestId('widget-a-classer')).not.toContainText('Chargement…');
  await expect(page.getByTestId('widget-a-classer')).toContainText('E2E document à classer');
});
