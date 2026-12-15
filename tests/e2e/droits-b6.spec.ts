import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

type Preparation = { mot_de_passe: string; comptes: Record<string, { id: number; identifiant: string }>; dossiers: Record<string, number>; chemins: Record<string, string>; documents: Record<string, number>; groupe_utilisateurs: number };
let prep: Preparation;

function preparer(): Preparation {
  // Même fonds que le serveur Playwright : le dossier fait foi, les documents du parcours
  // doivent donc y être écrits pour que la fiche existe avant le contrôle de droit.
  return JSON.parse(execFileSync('php', ['tests/e2e/preparer-droits-b6.php'], {
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' },
  }).toString()) as Preparation;
}
async function connecter(browser: Browser, role: string): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext();
  const page = await contexte.newPage();
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(prep.comptes[role].identifiant);
  await page.getByTestId('mot-de-passe-connexion').fill(prep.mot_de_passe);
  await page.getByTestId('action-connexion').click();
  await expect(page).toHaveURL(/\/a-traiter$/);
  return { page, fermer: () => contexte.close() };
}

test.describe.configure({ mode: 'serial' });
test.beforeAll(() => { prep = preparer(); });
test.afterAll(() => {
  // Les fichiers b6-* sont des pièces synthétiques du parcours : on remet le corpus committé
  // dans son état (aucune donnée utilisateur, aucune pièce du dépôt supprimée).
  const fonds = path.join(process.cwd(), 'tests', 'corpus', 'apercu', 'documents');
  for (const nom of fs.readdirSync(fonds)) {
    if (nom.startsWith('b6-')) fs.rmSync(path.join(fonds, nom), { recursive: true, force: true });
  }
});

test('B6 : trois comptes réels respectent les droits sur les dossiers A et B', async ({ browser }) => {
  const utilisateur = await connecter(browser, 'utilisateur');
  try {
    expect((await utilisateur.page.goto(`/documents/${prep.documents.A}`))?.status()).toBe(200);
    expect((await utilisateur.page.goto(`/documents/${prep.documents.B}`))?.status()).toBe(403);
    expect((await utilisateur.page.goto(`/documents/${prep.documents.B}/apercu`))?.status()).toBe(403);
    expect((await utilisateur.page.goto(`/documents/${prep.documents.B}/fichier`))?.status()).toBe(403);
    expect((await utilisateur.page.goto(`/recherche?q=${encodeURIComponent('B6 dossier B')}`))?.status()).toBe(200);
    await expect(utilisateur.page.getByTestId(`resultat-${prep.documents.B}`)).toHaveCount(0);
    expect((await utilisateur.page.goto(`/explorateur`))?.status()).toBe(200);
    await expect(utilisateur.page.getByTestId(`ligne-${prep.documents.B}`)).toHaveCount(0);
    expect((await utilisateur.page.goto(`/dossiers/${prep.dossiers.A}/droits`))?.status()).toBe(403);
    expect((await utilisateur.page.goto('/administration/comptes'))?.status()).toBe(403);
    // Persona : un dossier refusé ne se montre pas comme un dossier « vide » — l'écran dit pourquoi.
    await utilisateur.page.goto(`/documents?dossier=${encodeURIComponent(prep.chemins.B)}`);
    await expect(utilisateur.page.locator('[data-acces-refuse]')).toContainText('Vous n’avez pas accès à ce dossier');
    await utilisateur.page.goto(`/documents?dossier=${encodeURIComponent(prep.chemins.A)}`);
    await expect(utilisateur.page.getByTestId('explorateur-liste')).toBeVisible();
    await expect(utilisateur.page.locator('[data-acces-refuse]')).toHaveCount(0);
  } finally { await utilisateur.fermer(); }

  const manager = await connecter(browser, 'manager');
  try {
    expect((await manager.page.goto(`/dossiers/${prep.dossiers.A}/droits`))?.status()).toBe(200);
    await expect(manager.page.getByTestId('action-enregistrer-droit')).toBeVisible();
    await manager.page.getByTestId('droit-groupe').selectOption(String(prep.groupe_utilisateurs));
    await manager.page.getByTestId('droit-niveau').selectOption('lire');
    await manager.page.getByTestId('droit-decision').selectOption('1');
    await manager.page.getByTestId('action-enregistrer-droit').click();
    await expect(manager.page).toHaveURL(new RegExp(`/dossiers/${prep.dossiers.A}/droits$`));
  } finally { await manager.fermer(); }

  const administrateur = await connecter(browser, 'administrateur');
  try {
    expect((await administrateur.page.goto('/administration/comptes'))?.status()).toBe(200);
    expect((await administrateur.page.goto(`/documents/${prep.documents.B}`))?.status()).toBe(200);
  } finally { await administrateur.fermer(); }
});
