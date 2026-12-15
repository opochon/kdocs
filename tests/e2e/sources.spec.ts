import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';

/**
 * Parcours E2E « Dossiers sources » : deux sources montées, deux comptes de groupes différents.
 *
 * Chaque compte ne voit sa source ni dans l'arbre ni dans la liste ; l'URL directe vers la source
 * ou la pièce de l'autre rend 403 (source non autorisée). Un administrateur retrouve les sources
 * dans Application › Stockage › Dossiers sources et en déclare une nouvelle.
 *
 * Captures : /srv/lots/captures-dc/sources-*.png.
 */
const CAPTURES = '/srv/lots/captures-dc';
const DELAI_PREPARATION_MS = 120_000;

type Cote = {
  identifiant: string;
  mot_de_passe: string;
  source_id: number;
  source_nom: string;
  source_dir: string;
  dossier: string;
  doc_id: number;
  titre: string;
};
type Donnees = {
  alpha: Cote;
  beta: Cote;
  admin: { identifiant: string; mot_de_passe: string; gamma_nom: string; gamma_dir: string };
};

let donnees: Donnees;

test.beforeAll(() => {
  test.setTimeout(DELAI_PREPARATION_MS);
  mkdirSync(CAPTURES, { recursive: true });
  try {
    const sortie = execFileSync('php', ['tests/e2e/preparer-sources.php'], {
      cwd: process.cwd(),
      env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test' },
      stdio: ['ignore', 'pipe', 'pipe'],
      timeout: DELAI_PREPARATION_MS,
    }).toString();
    donnees = JSON.parse(sortie.trim().split('\n').pop() || '{}') as Donnees;
  } catch (erreur) {
    const echec = erreur as { stderr?: Buffer; stdout?: Buffer; message?: string };
    const cause = [echec.stderr?.toString().trim(), echec.stdout?.toString().trim(), echec.message]
      .filter(Boolean).join(' — ');
    throw new Error(`préparation des sources impossible : ${cause || 'cause inconnue'}`);
  }
});

async function connecterCompte(page: Page, identifiant: string, motDePasse: string): Promise<void> {
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(identifiant);
  await page.getByTestId('mot-de-passe-connexion').fill(motDePasse);
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 15_000 });
  await page.waitForLoadState('load');
}

async function verifierSource(page: Page, sien: Cote, autre: Cote, capture: string): Promise<void> {
  await connecterCompte(page, sien.identifiant, sien.mot_de_passe);
  await page.goto('/documents');
  await page.waitForLoadState('load');

  // L'arbre montre les racines accessibles : la sienne, jamais celle de l'autre groupe.
  await expect(page.getByTestId(`source-${sien.source_id}`)).toBeVisible();
  await expect(page.getByTestId(`source-${autre.source_id}`)).toHaveCount(0);
  await expect(page.locator('body')).toContainText(sien.source_nom);
  await expect(page.locator('body')).not.toContainText(autre.source_nom);

  // Ouvrir la racine de sa source charge la liste de CETTE source.
  await page.getByTestId(`source-${sien.source_id}`).locator('.arbre-nom').click({ timeout: 15_000 });
  await expect(page).toHaveURL(new RegExp(`[?&]source=${sien.source_id}(?:&|$)`), { timeout: 15_000 });
  await page.waitForLoadState('load');
  // Le dossier de la source est visible ; on l'ouvre pour retrouver la pièce de CE compte.
  await page.goto(`/documents?source=${sien.source_id}&dossier=${encodeURIComponent(sien.dossier)}`);
  await page.waitForLoadState('load');
  await expect(page.locator('body')).toContainText(sien.titre);
  await expect(page.locator('body')).not.toContainText(autre.titre);

  // URL directe vers la source fermée : 403 nommé.
  const reponseSource = await page.goto(`/documents?source=${autre.source_id}`);
  expect(reponseSource?.status(), 'source non autorisée refusée').toBe(403);
  await expect(page.locator('body')).toContainText('source non autorisée');

  // URL directe vers la pièce ou la fiche de l'autre source : 403 nommé, aucun contenu servi.
  const reponseFichier = await page.goto(`/documents/${autre.doc_id}/fichier`);
  expect(reponseFichier?.status(), 'fichier d’une source fermée refusé').toBe(403);
  await expect(page.locator('body')).toContainText('source non autorisée');
  const reponseFiche = await page.goto(`/documents/${autre.doc_id}`);
  expect(reponseFiche?.status(), 'fiche d’une source fermée refusée').toBe(403);
  await expect(page.locator('body')).toContainText('source non autorisée');

  // Retour sur sa source pour la capture de référence.
  await page.goto(`/documents?source=${sien.source_id}&dossier=${encodeURIComponent(sien.dossier)}`);
  await expect(page.getByTestId('ecran-documents')).toBeVisible();
  await expect(page.locator('body')).toContainText(sien.titre);
  await page.screenshot({ path: `${CAPTURES}/${capture}` });
}

test('sources : le compte alpha ne voit que sa source et l’accès direct à beta est refusé', async ({ page }) => {
  await verifierSource(page, donnees.alpha, donnees.beta, 'sources-alpha.png');
});

test('sources : le compte beta ne voit que sa source et l’accès direct à alpha est refusé', async ({ page }) => {
  await verifierSource(page, donnees.beta, donnees.alpha, 'sources-beta.png');
});

test('sources : Application › Stockage › Dossiers sources liste et déclare une source', async ({ page }) => {
  await connecterCompte(page, donnees.admin.identifiant, donnees.admin.mot_de_passe);
  await page.goto('/application');
  const groupe = page.locator('#s-3');
  await groupe.locator('summary').click();
  await expect(page.getByTestId('dossiers-sources')).toBeVisible();

  // Les deux sources déclarées par la préparation sont listées avec leur chemin monté.
  await expect(page.getByTestId(`source-${donnees.alpha.source_id}`)).toBeVisible();
  await expect(page.getByTestId(`source-${donnees.beta.source_id}`)).toBeVisible();
  await expect(page.getByTestId(`source-${donnees.alpha.source_id}`))
    .toContainText(donnees.alpha.source_dir);
  await expect(page.getByTestId(`source-${donnees.beta.source_id}`))
    .toContainText(donnees.beta.source_dir);

  // Déclarer une troisième source depuis le formulaire : elle apparaît sans rechargement manuel.
  await page.getByTestId('source-nom').fill(donnees.admin.gamma_nom);
  await page.getByTestId('source-chemin').fill(donnees.admin.gamma_dir);
  await page.getByTestId('source-mode').selectOption('1');
  await Promise.all([
    page.waitForURL(/\/application\?sources=creee/, { timeout: 15_000 }),
    page.getByTestId('source-ajouter').click({ timeout: 15_000 }),
  ]);
  await page.waitForLoadState('load');
  await groupe.locator('summary').click();
  await expect(page.locator('[data-testid="dossiers-sources-liste"]')).toContainText(donnees.admin.gamma_nom);
  await page.screenshot({ path: `${CAPTURES}/sources-application.png` });
});
