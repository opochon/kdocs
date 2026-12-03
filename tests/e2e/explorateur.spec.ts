import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter } from './connexion';

/**
 * Porte E2E du lot explorateur (03-12-2026) : le navigateur de fichiers monte l'arbre, la liste,
 * les facettes et l'aperçu sur le corpus SYNTHÉTIQUE `tests/corpus/apercu` (pdf, docx, odt, xlsx,
 * png, jpg, tiff). Aucune donnée réelle, aucun artefact `.apercu` commité : la préparation existante
 * de Recherche reconstruit le fonds et son index avant la suite.
 *
 * La préparation existante prend le verrou PARTAGÉ de `gedv2_test` (`flock` bloquant). Quand un
 * autre agent rejoue la suite complète, l'attente dépasse le budget par défaut du hook (20 s) et
 * Playwright ne remontait qu'un « Command failed » muet (trace du 03-12-2026 12:57). Le hook a donc
 * son propre budget — API Playwright : `test.setTimeout` appelé DANS `beforeAll` borne le hook — et
 * tout échec nomme la sortie du préparateur (étape, cause), jamais un code de sortie nu.
 */
const DELAI_PREPARATION_MS = 600_000;

function preparerCorpus(): void {
  try {
    execFileSync('php', ['tests/e2e/preparer-recherche.php'], {
      cwd: process.cwd(),
      env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' },
      stdio: ['ignore', 'pipe', 'pipe'],
      timeout: DELAI_PREPARATION_MS,
    });
  } catch (erreur) {
    const echec = erreur as { stderr?: Buffer; stdout?: Buffer; message?: string };
    const cause = [echec.stderr?.toString().trim(), echec.stdout?.toString().trim(), echec.message]
      .filter(Boolean).join(' — ');
    throw new Error(`préparation du corpus impossible : ${cause || 'cause inconnue'}`);
  }
}

test.beforeAll(() => {
  test.setTimeout(DELAI_PREPARATION_MS);
  preparerCorpus();
});

test.beforeEach(async ({ page }) => { await connecter(page); });

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

async function rechercher(page: Page, valeur: string): Promise<void> {
  const champ = page.getByTestId('explorateur-recherche');
  await champ.fill(valeur);
  // Débounce de 250 ms + une requête : on laisse la liste se rafraîchir, puis les assertions et les
  // clics attendent l'élément attendu (aucun `waitForTimeout` long, aucune course).
  await page.waitForTimeout(450);
}

test('explorateur : arbre, liste et facettes se chargent sans erreur console', async ({ page }) => {
  const erreurs = surveillerConsole(page);
  const reponse = await page.goto('/explorateur');

  expect(reponse?.status()).toBe(200);
  await expect(page.getByTestId('explorateur-arbre')).toBeVisible();
  await expect(page.getByTestId('explorateur-document-204')).toBeVisible();
  await expect(page.getByTestId('explorateur-compte')).toContainText('document');
  await expect(page.getByTestId('facette-type')).toBeVisible();
  await expect(page.getByTestId('arbre-categorie').first()).toBeVisible();
  await expect(page.getByTestId('arbre-dossier').first().or(page.getByTestId('arbre-vide'))).toBeVisible();
  expect(erreurs, 'aucune erreur console').toEqual([]);
});

test('explorateur : la recherche filtre la liste côté serveur', async ({ page }) => {
  await page.goto('/explorateur');
  await expect(page.getByTestId('explorateur-document-204')).toBeVisible();

  await rechercher(page, 'maintenance');

  await expect(page.getByTestId('explorateur-document-204')).toBeVisible();
  await expect(page.getByTestId('explorateur-document-201')).toHaveCount(0);
  await expect(page.getByTestId('explorateur-compte')).not.toContainText('0 document');

  await rechercher(page, 'zzzintrouvable');
  await expect(page.getByTestId('explorateur-vide')).toBeVisible();
});

test('explorateur : la navigation clavier ouvre l’aperçu PDF', async ({ page }) => {
  await page.goto('/explorateur');
  await rechercher(page, 'maintenance');
  await page.getByTestId('explorateur-document-204').click();
  await expect(page.getByTestId('apercu-fiche-titre')).toContainText('Contrat de maintenance');

  const liste = page.getByTestId('explorateur-liste');
  await liste.focus();
  await liste.press('Home');
  await liste.press('Enter');

  await expect(page.getByTestId('apercu-pdf')).toBeVisible();
  await expect(page.getByTestId('apercu-pdf-page')).toContainText('Page 1 / 3');
  await page.getByTestId('apercu-pdf').focus();
  await page.getByTestId('apercu-pdf').press('ArrowRight');
  await expect(page.getByTestId('apercu-pdf-page')).toContainText('Page 2 / 3');
});

test('explorateur : chaque type du corpus a un rendu (ou un message nommé)', async ({ page }) => {
  await page.goto('/explorateur');

  // PDF
  await rechercher(page, 'Contrat de maintenance');
  await page.getByTestId('explorateur-document-204').click();
  await expect(page.getByTestId('apercu-pdf')).toBeVisible();

  // PNG et JPG
  await rechercher(page, 'Facture PS');
  await page.getByTestId('explorateur-document-206').click();
  await expect(page.getByTestId('apercu-image')).toBeVisible();
  await rechercher(page, 'Recu R-2002');
  await page.getByTestId('explorateur-document-207').click();
  await expect(page.getByTestId('apercu-image')).toBeVisible();

  // TIFF : le serveur sert la conversion PNG existante
  await rechercher(page, 'energie');
  await page.getByTestId('explorateur-document-208').click();
  await expect(page.getByTestId('apercu-image')).toBeVisible();

  // Word .docx
  await rechercher(page, 'attestation');
  await page.getByTestId('explorateur-document-209').click();
  await expect(page.getByTestId('apercu-docx')).toBeVisible();

  // Excel .xlsx : onglet et tableau
  await rechercher(page, 'tableau');
  await page.getByTestId('explorateur-document-213').click();
  await expect(page.getByTestId('apercu-tableur')).toBeVisible();
  await expect(page.getByTestId('apercu-feuille-0')).toBeVisible();

  // ODT : chaîne serveur existante (PDF si LibreOffice, sinon message nommé)
  await rechercher(page, 'police');
  await page.getByTestId('explorateur-document-210').click();
  await expect(page.getByTestId('apercu-pdf').or(page.getByTestId('apercu-message'))).toBeVisible();
});
