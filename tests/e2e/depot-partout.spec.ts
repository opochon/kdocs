import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync, rmSync, writeFileSync } from 'node:fs';

/**
 * Parcours « déposer ses fichiers où on veut » (lot v3-depot-partout), modèle OneDrive / SharePoint.
 *
 * Ce que le parcours prouve, avec un compte RÉEL administrateur (ACL de dossier exercées) :
 *   1. dépôt sur Documents, dans un dossier → le fichier est DANS ce dossier ;
 *   2. dépôt sur la fiche d'un document → nouvelle version (route existante), après confirmation ;
 *   3. dépôt sur l'accueil / À traiter → file d'ingestion « À classer » ;
 *   4. doublon → choix explicite « Nouvelle version / Garder les deux / Ignorer », jamais d'écrasement ;
 *   5. dossier sans droit → voile « Dépôt non autorisé ici », refus nommé dans le panneau ;
 *   6. bouton « + Nouveau » de l'en-tête commun (fichiers et dossier webkitdirectory) ;
 *   7. panneau d'envois conservé entre deux écrans (sessionStorage).
 *
 * Corpus synthétique `tests/corpus/apercu/documents` uniquement. Aucune donnée réelle.
 */

interface Amorce {
  jeton: string;
  compte: string;
  compte_limite: string;
  mot_de_passe: string;
  dossier_autorise: string;
  dossier_refuse: string;
  fiche: { id: number; titre: string };
}

const RACINE_AMORCE = 'var/e2e-depot-partout';
let amorce: Amorce;

test.beforeAll(() => {
  test.setTimeout(600_000);
  try {
    const sortie = execFileSync('php', ['tests/e2e/preparer-depot-partout.php'], {
      cwd: process.cwd(),
      env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' },
      stdio: ['ignore', 'pipe', 'pipe'],
      timeout: 300_000,
    }).toString().trim().split('\n').pop() ?? '';
    amorce = JSON.parse(sortie) as Amorce;
  } catch (erreur) {
    const echec = erreur as { stderr?: Buffer; stdout?: Buffer; message?: string };
    const cause = [echec.stderr?.toString().trim(), echec.stdout?.toString().trim(), echec.message]
      .filter(Boolean).join(' — ');
    throw new Error(`préparation du dépôt partout impossible : ${cause || 'cause inconnue'}`);
  }
  // Dossier réel envoyé par « Charger un dossier » : l'arborescence doit être conservée.
  rmSync(RACINE_AMORCE, { recursive: true, force: true });
  mkdirSync(`${RACINE_AMORCE}/2026`, { recursive: true });
  writeFileSync(`${RACINE_AMORCE}/2026/Rapport synthetique.pdf`, '%PDF-1.4\n% corpus synthétique\n%%EOF\n');
});

test.afterAll(() => {
  rmSync(RACINE_AMORCE, { recursive: true, force: true });
  // Le corpus de test est PARTAGÉ : on retire index + fichiers créés par ce parcours, sinon la
  // reconstruction des parcours suivants retrouve des pièces sans identifiant.
  try {
    execFileSync('php', ['tests/e2e/preparer-depot-partout.php', '--nettoyer'], {
      cwd: process.cwd(),
      env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' },
      stdio: 'ignore',
      timeout: 60_000,
    });
  } catch {
    // Le nettoyage est une hygiène du corpus de test : un échec ne masque pas le verdict des parcours.
  }
});

test.beforeEach(async ({ page }) => {
  await connecterCompte(page, amorce.compte, amorce.mot_de_passe);
});

async function connecterCompte(page: Page, identifiant: string, motDePasse: string): Promise<void> {
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(identifiant);
  await page.getByTestId('mot-de-passe-connexion').fill(motDePasse);
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 15_000 });
}

/**
 * Glisser-déposer synthétique : un vrai `DataTransfer` porteur d'un `File`, puis les événements
 * `dragenter / dragover / drop` sur la cible. Comme un geste réel, l'événement remonte au document.
 */
async function glisser(page: Page, selecteur: string, nom: string, contenu: string): Promise<void> {
  await page.evaluate(({ selecteur, nom, contenu }) => {
    const cible = document.querySelector(selecteur);
    if (!cible) throw new Error(`cible de dépôt absente : ${selecteur}`);
    const transfert = new DataTransfer();
    transfert.items.add(new File([contenu], nom, { type: 'application/pdf' }));
    for (const type of ['dragenter', 'dragover', 'drop']) {
      cible.dispatchEvent(new DragEvent(type, {
        bubbles: true, cancelable: true, dataTransfer: transfert,
      }));
    }
  }, { selecteur, nom, contenu });
}

async function documentsDuDossier(
  page: Page, dossier: string, direct = true,
): Promise<Array<{ id: number; titre: string; chemin: string }>> {
  return page.evaluate(async ({ dossierCible, directCible }) => {
    const reponse = await fetch(
      `/explorateur/liste?dossier=${encodeURIComponent(dossierCible)}&direct=${directCible ? 1 : 0}&limite=100`,
      { credentials: 'same-origin', headers: { Accept: 'application/json' } },
    );
    const donnees = await reponse.json();
    return Array.isArray(donnees.documents) ? donnees.documents : [];
  }, { dossierCible: dossier, directCible: direct });
}

test('dépôt sur Documents : le fichier entre DANS le dossier choisi et le panneau survit à la navigation', async ({ page }) => {
  const nom = 'E2E Depot dossier.pdf';
  await page.goto(`/documents?dossier=${encodeURIComponent(amorce.dossier_autorise)}`);
  await expect(page.getByTestId('explorateur-liste')).toBeVisible();

  await glisser(page, '[data-liste-hote]', nom, '%PDF-1.4\n% depot dossier\n%%EOF\n');

  await expect(page.getByTestId('depot-panneau')).toBeVisible({ timeout: 15_000 });
  const recu = page.locator('[data-testid="depot-envoi"][data-statut="recu"]').first();
  await expect(recu).toBeVisible({ timeout: 20_000 });
  await expect(recu).toContainText(`Déposé dans « ${amorce.dossier_autorise} »`);
  await expect(recu.getByTestId('depot-envoi-lien')).toBeVisible();

  const documents = await documentsDuDossier(page, amorce.dossier_autorise);
  const cree = documents.find((d) => d.titre === nom.replace(/\.pdf$/i, ''));
  expect(cree, 'le document doit exister dans le dossier choisi').toBeTruthy();
  expect(cree?.chemin.startsWith(`${amorce.dossier_autorise}/`)).toBe(true);

  // Le panneau survit à un changement d'écran (sessionStorage) : aucun envoi ne « disparaît ».
  await page.goto('/a-traiter');
  await expect(page.getByTestId('depot-panneau')).toBeVisible();
  await expect(page.locator('[data-testid="depot-envoi"]').first()).toContainText(nom);
});

test('dépôt sur une fiche : nouvelle version du document, après confirmation', async ({ page }) => {
  await page.goto(`/documents/${amorce.fiche.id}`);
  await expect(page.getByTestId('ecran-document')).toBeVisible();

  await glisser(page, 'main', 'E2E version 2.pdf', '%PDF-1.4\n% version 2\n%%EOF\n');

  const boite = page.getByTestId('depot-confirmation');
  await expect(boite).toBeVisible({ timeout: 15_000 });
  await expect(boite).toContainText(amorce.fiche.titre);
  await boite.getByTestId('depot-confirmation-valider').click();

  const recu = page.locator('[data-testid="depot-envoi"][data-statut="recu"]').first();
  await expect(recu).toBeVisible({ timeout: 20_000 });
  await expect(recu).toContainText('Nouvelle version v2');
  await expect(recu.getByTestId('depot-envoi-lien')).toHaveAttribute('href', `/documents/${amorce.fiche.id}`);

  const versions = await page.evaluate(async (id) => {
    const reponse = await fetch(`/explorateur/document/${id}/versions`, {
      credentials: 'same-origin', headers: { Accept: 'application/json' },
    });
    return (await reponse.json()).versions ?? [];
  }, amorce.fiche.id);
  expect(versions.length, 'la version précédente est conservée et la nouvelle archivée').toBeGreaterThanOrEqual(2);
});

test('dépôt sur l’accueil : le fichier entre dans la file « À classer »', async ({ page }) => {
  await page.goto('/a-traiter');
  // Contenu UNIQUE par exécution : la file d'ingestion dédoublonne par empreinte entre deux passages.
  await glisser(page, 'main', 'E2E a classer.pdf', `%PDF-1.4\n% a classer ${amorce.jeton}\n%%EOF\n`);

  const recu = page.locator('[data-testid="depot-envoi"][data-statut="recu"]').first();
  await expect(recu).toBeVisible({ timeout: 20_000 });
  await expect(recu).toContainText('Ajouté à la file « À classer »');
});

test('doublon : choix explicite, « Garder les deux » crée un second document sans écrasement', async ({ page }) => {
  const nom = 'E2E Doublon partout.pdf';
  const contenu = '%PDF-1.4\n% doublon identique\n%%EOF\n';
  await page.goto(`/documents?dossier=${encodeURIComponent(amorce.dossier_autorise)}`);
  await expect(page.getByTestId('explorateur-liste')).toBeVisible();

  await glisser(page, '[data-liste-hote]', nom, contenu);
  await expect(page.locator('[data-testid="depot-envoi"][data-statut="recu"]').first()).toBeVisible({ timeout: 20_000 });

  await glisser(page, '[data-liste-hote]', nom, contenu);
  const boite = page.getByTestId('depot-doublon');
  await expect(boite).toBeVisible({ timeout: 20_000 });
  await expect(boite).toContainText('n’est écrasé');
  await boite.getByTestId('depot-doublon-garder').click();

  await expect(page.locator('[data-testid="depot-envoi"][data-statut="recu"]')).toHaveCount(2, { timeout: 20_000 });
  const documents = await documentsDuDossier(page, amorce.dossier_autorise);
  const memes = documents.filter((d) => d.titre === nom.replace(/\.pdf$/i, ''));
  expect(memes.length, 'deux documents distincts portent le même contenu').toBe(2);
});

test('doublon : un seul fichier identique propose « Ouvrir l’original », sans bilan qui répète, et y mène', async ({ page }) => {
  // 11.12 : « Nouvelle version » d'un contenu IDENTIQUE ne changeait rien ; le bilan brut (non stylé)
  // répétait en plus la boîte de choix et la file d'envois.
  const nom = 'E2E Doublon ouvrir.pdf';
  const contenu = `%PDF-1.4\n% doublon ouvrir ${amorce.jeton}\n%%EOF\n`;
  await page.goto(`/documents?dossier=${encodeURIComponent(amorce.dossier_autorise)}`);
  await expect(page.getByTestId('explorateur-liste')).toBeVisible();
  await glisser(page, '[data-liste-hote]', nom, contenu);
  await expect(page.locator('[data-testid="depot-envoi"][data-statut="recu"]').first()).toBeVisible({ timeout: 20_000 });
  const original = (await documentsDuDossier(page, amorce.dossier_autorise)).find((d) => d.titre === 'E2E Doublon ouvrir');
  expect(original, 'le premier dépôt existe').toBeTruthy();

  await glisser(page, '[data-liste-hote]', nom, contenu);
  const boite = page.getByTestId('depot-doublon');
  await expect(boite).toBeVisible({ timeout: 20_000 });
  await expect(boite.getByTestId('depot-doublon-version')).toHaveCount(0);
  await expect(boite, 'même dossier : on le dit').toContainText('est déjà dans ce dossier');
  await expect(boite.getByTestId('depot-doublon-garder')).toHaveText('Garder les deux');
  await expect(page.getByTestId('bilan-import'), 'pas de bilan pour un seul doublon').toHaveCount(0);
  await boite.getByTestId('depot-doublon-ouvrir').click();
  await expect(page).toHaveURL(new RegExp(`/documents/${(original as { id: number }).id}$`));

  // Aucun second document n'a été créé.
  const apres = (await documentsDuDossier(page, amorce.dossier_autorise)).filter((d) => d.titre === 'E2E Doublon ouvrir');
  expect(apres.length).toBe(1);
});

test('doublon déposé AILLEURS : la boîte dit où est l’original et propose « Ajouter aussi ici »', async ({ page }) => {
  // 11.12 (Olivier) : « je dépose dans un autre dossier et on me dit “existe déjà” : étrange ».
  const nom = 'E2E Doublon ailleurs.pdf';
  const contenu = `%PDF-1.4\n% doublon ailleurs ${amorce.jeton}\n%%EOF\n`;
  await page.goto(`/documents?dossier=${encodeURIComponent(amorce.dossier_autorise)}`);
  await expect(page.getByTestId('explorateur-liste')).toBeVisible();
  await glisser(page, '[data-liste-hote]', nom, contenu);
  await expect(page.locator('[data-testid="depot-envoi"][data-statut="recu"]').first()).toBeVisible({ timeout: 20_000 });

  await page.goto('/a-traiter');
  await glisser(page, 'main', nom, contenu);
  const boite = page.getByTestId('depot-doublon');
  await expect(boite).toBeVisible({ timeout: 20_000 });
  const lieu = amorce.dossier_autorise.split('/').filter(Boolean).join(' › ');
  await expect(boite, 'le dossier de l’original est nommé').toContainText(`existe déjà dans « ${lieu} »`);
  await expect(boite.getByTestId('depot-doublon-garder')).toHaveText('Ajouter aussi ici');
  await expect(boite).not.toContainText('Déjà connu');
  await boite.getByTestId('depot-doublon-ignorer').click();
  await expect(page.locator('[data-testid="depot-envoi"][data-statut="ignore"]').first()).toBeVisible();
});

test('même nom, contenu modifié : « Nouvelle version » archive l’ancienne sans créer un second document', async ({ page }) => {
  // Cas Waelti : l'Excel retravaillé est redéposé sous le même nom, dans le même dossier.
  const nom = 'E2E Homonyme.pdf';
  await page.goto(`/documents?dossier=${encodeURIComponent(amorce.dossier_autorise)}`);
  await expect(page.getByTestId('explorateur-liste')).toBeVisible();

  await glisser(page, '[data-liste-hote]', nom, `%PDF-1.4\n% homonyme A ${amorce.jeton}\n%%EOF\n`);
  await expect(page.locator('[data-testid="depot-envoi"][data-statut="recu"]').first()).toBeVisible({ timeout: 20_000 });
  const avant = (await documentsDuDossier(page, amorce.dossier_autorise))
    .find((d) => d.titre === 'E2E Homonyme');
  expect(avant, 'le premier dépôt existe').toBeTruthy();

  await glisser(page, '[data-liste-hote]', nom, `%PDF-1.4\n% homonyme B ${amorce.jeton}\n%%EOF\n`);
  const boite = page.getByTestId('depot-homonyme');
  await expect(boite).toBeVisible({ timeout: 20_000 });
  await expect(boite).toContainText('contenu a changé');
  await expect(boite.getByTestId('depot-homonyme-version')).toBeVisible();
  await expect(boite.getByTestId('depot-homonyme-garder')).toBeVisible();
  await expect(boite.getByTestId('depot-homonyme-annuler')).toBeVisible();
  await boite.getByTestId('depot-homonyme-version').click();

  const recu = page.locator('[data-testid="depot-envoi"][data-statut="recu"]').last();
  await expect(recu).toContainText('Nouvelle version v2', { timeout: 20_000 });

  const apres = (await documentsDuDossier(page, amorce.dossier_autorise))
    .filter((d) => d.titre === 'E2E Homonyme');
  expect(apres.length, 'un seul document : aucune copie suffixée').toBe(1);
  const versions = await page.evaluate(async (id) => {
    const reponse = await fetch(`/explorateur/document/${id}/versions`, {
      credentials: 'same-origin', headers: { Accept: 'application/json' },
    });
    return (await reponse.json()).versions ?? [];
  }, (avant as { id: number }).id);
  expect(versions.length, 'la version précédente est conservée').toBeGreaterThanOrEqual(2);
});

test('bilan d’import : panneau mis en forme (compteurs en grille, flottant), jamais du HTML brut', async ({ page }) => {
  await page.goto(`/documents?dossier=${encodeURIComponent(amorce.dossier_autorise)}`);
  await expect(page.getByTestId('explorateur-liste')).toBeVisible();
  // Deux fichiers d'un coup : un import de LOT, donc un bilan.
  await page.evaluate(({ selecteur, jeton }) => {
    const cible = document.querySelector(selecteur);
    if (!cible) throw new Error('cible de dépôt absente');
    const transfert = new DataTransfer();
    for (const n of [1, 2]) transfert.items.add(new File([`%PDF-1.4\n% bilan ${n} ${jeton}\n%%EOF\n`], `E2E bilan ${n}.pdf`, { type: 'application/pdf' }));
    for (const type of ['dragenter', 'dragover', 'drop']) {
      cible.dispatchEvent(new DragEvent(type, { bubbles: true, cancelable: true, dataTransfer: transfert }));
    }
  }, { selecteur: '[data-liste-hote]', jeton: amorce.jeton });
  const bilan = page.getByTestId('bilan-import');
  await expect(bilan).toBeVisible({ timeout: 30_000 });
  const style = await bilan.evaluate((e) => {
    const s = getComputedStyle(e);
    const kpi = e.querySelector('[data-testid="bilan-import-compteurs"]');
    return { position: s.position, fond: s.backgroundColor, grille: kpi ? getComputedStyle(kpi).display : '' };
  });
  expect(style.position, 'panneau flottant').toBe('fixed');
  expect(style.grille, 'compteurs en grille').toBe('grid');
  expect(style.fond).not.toBe('rgba(0, 0, 0, 0)');
  await expect(bilan.getByTestId('bilan-import-fermer')).toHaveClass(/k-btn/);
});

test('droits : un utilisateur sans droit d’écriture voit « Dépôt non autorisé ici » et son fichier est refusé', async ({ page }) => {
  // Compte LIMITÉ (rôle Utilisateur, aucun groupe ACL) : c'est lui qui prouve le refus de dossier.
  await connecterCompte(page, amorce.compte_limite, amorce.mot_de_passe);
  await page.goto(`/documents?dossier=${encodeURIComponent(amorce.dossier_refuse)}`);
  await expect(page.getByTestId('explorateur-liste')).toBeVisible();

  await page.evaluate((selecteur) => {
    const cible = document.querySelector(selecteur);
    if (!cible) throw new Error('cible de dépôt absente');
    const transfert = new DataTransfer();
    transfert.items.add(new File(['%PDF-1.4 refus'], 'E2E refuse.pdf', { type: 'application/pdf' }));
    cible.dispatchEvent(new DragEvent('dragenter', { bubbles: true, cancelable: true, dataTransfer: transfert }));
    cible.dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true, dataTransfer: transfert }));
  }, 'main');

  const voile = page.getByTestId('depot-voile');
  await expect(voile).toBeVisible({ timeout: 15_000 });
  await expect(voile).toContainText('Dépôt non autorisé ici');

  await glisser(page, 'main', 'E2E refuse.pdf', '%PDF-1.4 refus\n%%EOF\n');
  const refuse = page.locator('[data-testid="depot-envoi"][data-statut="refuse"]').first();
  await expect(refuse).toBeVisible({ timeout: 15_000 });
  await expect(refuse).toContainText(amorce.dossier_refuse);
});

test('le bouton « + Nouveau » de l’en-tête commun charge des fichiers et un dossier (arborescence conservée)', async ({ page }) => {
  await page.goto(`/documents?dossier=${encodeURIComponent(amorce.dossier_autorise)}`);
  await expect(page.getByTestId('explorateur-liste')).toBeVisible();

  await page.getByTestId('depot-global-nouveau').click();
  const [fichiers] = await Promise.all([
    page.waitForEvent('filechooser'),
    page.getByTestId('depot-global-fichiers').click(),
  ]);
  await fichiers.setFiles({
    name: 'E2E Nouveau fichier.pdf',
    mimeType: 'application/pdf',
    buffer: Buffer.from('%PDF-1.4\n% nouveau\n%%EOF\n'),
  });
  await expect(page.locator('[data-testid="depot-envoi"][data-statut="recu"]').first()).toBeVisible({ timeout: 20_000 });

  await page.getByTestId('depot-global-nouveau').click();
  const [dossier] = await Promise.all([
    page.waitForEvent('filechooser'),
    page.getByTestId('depot-global-dossier').click(),
  ]);
  await dossier.setFiles(RACINE_AMORCE);

  await expect(page.locator('[data-testid="depot-envoi"][data-statut="recu"]')).toHaveCount(2, { timeout: 20_000 });
  const documents = await documentsDuDossier(page, amorce.dossier_autorise, false);
  const rapport = documents.find((d) => d.titre === 'Rapport synthetique');
  expect(rapport, 'le fichier du dossier est déposé').toBeTruthy();
  expect(
    rapport?.chemin.startsWith(`${amorce.dossier_autorise}/`) && rapport?.chemin.includes('/2026/'),
    'l’arborescence du dossier est conservée sous le dossier choisi',
  ).toBe(true);
});
