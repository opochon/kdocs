import { test, expect, type Page, type Locator } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import { connecter, attendreChargement } from './connexion';

/**
 * Parcours réel du menu contextuel UNIQUE (lot dc-contextuel) sur le fonds synthétique
 * `E2E_Menu_Contextuel` : clic droit document et dossier, Renommer, Déplacer vers, Copier vers,
 * Cloner, Propriétés, clavier Maj+F10, fond vide et Nouveau → Nouveau dossier, reuse sur Recherche,
 * À traiter, Corbeille, Partagés et vignettes. Les captures 1440×900 sont déposées dans
 * `/srv/lots/captures-dc/contextuel-*.png`.
 */
const DELAI_PREPARATION_MS = 600_000;
const CAPTURES = '/srv/lots/captures-dc';

interface Prep {
  dossier: string;
  cible: string;
  vide: string;
  rapport: number;
  note: number;
  word: number;
  cible_doc: number;
  a_traiter: number;
  corbeille: number;
  partage: number;
}

let prep: Prep;

function lancerPhp(script: string): string {
  try {
    return execFileSync('php', [script], {
      cwd: process.cwd(),
      env: {
        ...process.env,
        DB_NAME: 'gedv2_test',
        APP_ENV: 'test',
        STORAGE_ROOT: 'tests/corpus/apercu/documents',
      },
      stdio: ['ignore', 'pipe', 'pipe'],
      timeout: DELAI_PREPARATION_MS,
    }).toString();
  } catch (erreur) {
    const echec = erreur as { stderr?: Buffer; stdout?: Buffer; message?: string };
    const cause = [echec.stderr?.toString().trim(), echec.stdout?.toString().trim(), echec.message]
      .filter(Boolean).join(' — ');
    throw new Error(`préparation du menu contextuel impossible : ${cause || 'cause inconnue'}`);
  }
}

function preparerMenu(): Prep {
  return JSON.parse(lancerPhp('tests/e2e/preparer-menu-contextuel.php').trim()) as Prep;
}

test.beforeAll(() => {
  test.setTimeout(DELAI_PREPARATION_MS);
  mkdirSync(CAPTURES, { recursive: true });
  // Un parcours interrompu peut laisser E2E_Menu_Contextuel : on le retire avant de reconstruire
  // le fonds de Recherche (les .meta.json déposés n'ont pas la clé `id` du corpus versionné).
  lancerPhp('tests/e2e/nettoyer-menu-contextuel.php');
  lancerPhp('tests/e2e/preparer-recherche.php');
});

test.afterAll(() => {
  test.setTimeout(DELAI_PREPARATION_MS);
  lancerPhp('tests/e2e/nettoyer-menu-contextuel.php');
});

test.beforeEach(async ({ page }) => {
  prep = preparerMenu();
  await page.setViewportSize({ width: 1440, height: 900 });
  await connecter(page);
});

async function ouvrirDossier(page: Page, dossier: string): Promise<void> {
  await page.goto('/documents?dossier=' + encodeURIComponent(dossier));
  await attendreChargement(page);
  await expect(page.getByTestId('ecran-documents')).toBeVisible();
}

function ligneDocument(page: Page, titre: string): Locator {
  return page.locator('[role="grid"] [data-ged-id]')
    .filter({ has: page.locator(`span[title="${titre}"]`) })
    .first();
}

function menu(page: Page): Locator {
  return page.getByTestId('menu-contextuel');
}

async function clicDroit(page: Page, cible: Locator): Promise<Locator> {
  await cible.click({ button: 'right' });
  await expect(menu(page)).toBeVisible();
  return menu(page);
}

async function rechargementApres(page: Page, action: () => Promise<void>): Promise<void> {
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'load' }),
    action(),
  ]);
  await attendreChargement(page);
}

test('Documents : clic droit document — notre menu, contextmenu empêché, entrées réelles, Renommer', async ({ page }) => {
  test.setTimeout(60_000);
  await ouvrirDossier(page, prep.dossier);
  await page.evaluate(() => {
    (window as unknown as { __ctxEmpeche?: boolean }).__ctxEmpeche = undefined;
    window.addEventListener('contextmenu', (e) => {
      (window as unknown as { __ctxEmpeche?: boolean }).__ctxEmpeche = e.defaultPrevented;
    }, false);
  });

  const boite = await clicDroit(page, ligneDocument(page, 'E2E rapport contexte'));
  expect(await page.evaluate(() => (window as unknown as { __ctxEmpeche?: boolean }).__ctxEmpeche))
    .toBe(true);
  for (const testid of ['menu-contextuel-ouvrir', 'menu-contextuel-apercu', 'menu-contextuel-telecharger',
    'menu-contextuel-renommer', 'menu-contextuel-deplacer', 'menu-contextuel-copier-vers',
    'menu-contextuel-cloner', 'menu-contextuel-partager', 'menu-contextuel-proprietes',
    'menu-contextuel-versions', 'menu-contextuel-corbeille', 'menu-contextuel-version',
    'menu-contextuel-copier']) {
    await expect(boite.getByTestId(testid)).toBeVisible();
  }
  // Le compte de test ne porte pas `dossiers:gerer` : l'entrée est visible, désactivée, avec sa raison.
  await expect(boite.getByTestId('menu-contextuel-droits')).toBeDisabled();
  await expect(boite.getByTestId('menu-contextuel-droits')).toContainText('dossiers:gerer');
  await page.screenshot({ path: `${CAPTURES}/contextuel-document.png` });

  await boite.getByTestId('menu-contextuel-renommer').click();
  const dialogue = page.getByTestId('dialogue-renommer');
  await expect(dialogue).toBeVisible();
  await dialogue.getByTestId('dialogue-renommer-champ').fill('E2E rapport contexte renomme');
  await rechargementApres(page, () => dialogue.getByTestId('dialogue-renommer-valider').click());
  await expect(ligneDocument(page, 'E2E rapport contexte renomme')).toBeVisible();
  await expect(ligneDocument(page, 'E2E rapport contexte')).toHaveCount(0);
});

test('Documents : Déplacer vers, Copier vers et Cloner réels, vérifiés dans la liste', async ({ page }) => {
  test.setTimeout(90_000);
  await ouvrirDossier(page, prep.dossier);

  // 1) Déplacer vers… : sélecteur de dossier dans un <dialog>, puis vérification dans le dossier cible.
  let boite = await clicDroit(page, ligneDocument(page, 'E2E note contexte'));
  await boite.getByTestId('menu-contextuel-deplacer').click();
  let dialogue = page.getByTestId('dialogue-selection-dossier');
  await expect(dialogue).toBeVisible();
  await expect(dialogue.getByTestId('choix-dossier-E2E_Menu_Contextuel-Cible')).toBeVisible();
  await page.screenshot({ path: `${CAPTURES}/contextuel-deplacer.png` });
  await dialogue.getByTestId('choix-dossier-E2E_Menu_Contextuel-Cible').click();
  await rechargementApres(page, () => dialogue.getByTestId('dialogue-dossier-valider').click());
  await expect(ligneDocument(page, 'E2E note contexte')).toHaveCount(0);

  await ouvrirDossier(page, prep.cible);
  await expect(ligneDocument(page, 'E2E note contexte')).toBeVisible();
  await expect(ligneDocument(page, 'E2E document cible')).toBeVisible();

  // 2) Copier vers… depuis la racine : l'original reste, une copie arrive dans Cible.
  await ouvrirDossier(page, prep.dossier);
  boite = await clicDroit(page, ligneDocument(page, 'E2E rapport contexte'));
  await boite.getByTestId('menu-contextuel-copier-vers').click();
  dialogue = page.getByTestId('dialogue-selection-dossier');
  await expect(dialogue).toBeVisible();
  await expect(dialogue.getByTestId('choix-dossier-E2E_Menu_Contextuel-Cible')).toBeVisible();
  await dialogue.getByTestId('choix-dossier-E2E_Menu_Contextuel-Cible').click();
  await page.screenshot({ path: `${CAPTURES}/contextuel-copier.png` });
  await rechargementApres(page, () => dialogue.getByTestId('dialogue-dossier-valider').click());
  await expect(ligneDocument(page, 'E2E rapport contexte')).toBeVisible();

  await ouvrirDossier(page, prep.cible);
  await expect(ligneDocument(page, 'E2E rapport contexte')).toBeVisible();
  await expect(ligneDocument(page, 'E2E note contexte')).toBeVisible();

  // 3) Cloner : copie dans le MÊME dossier, titre suffixé « (copie) ».
  await ouvrirDossier(page, prep.dossier);
  boite = await clicDroit(page, ligneDocument(page, 'E2E rapport contexte'));
  await rechargementApres(page, () => boite.getByTestId('menu-contextuel-cloner').click());
  await expect(ligneDocument(page, 'E2E rapport contexte (copie)')).toBeVisible();
  await expect(ligneDocument(page, 'E2E rapport contexte')).toBeVisible();
  await page.screenshot({ path: `${CAPTURES}/contextuel-cloner.png` });
});

test('Documents : propriétés document et dossier, clavier Maj+F10, flèches, Échap et focus rendu', async ({ page }) => {
  test.setTimeout(60_000);
  await ouvrirDossier(page, prep.dossier);

  const ligne = ligneDocument(page, 'E2E rapport contexte');
  await expect(ligne).toBeVisible();
  await ligne.focus();
  await page.keyboard.press('Shift+F10');
  await expect(menu(page)).toBeVisible();
  const premier = page.getByTestId('menu-contextuel-ouvrir');
  await expect(premier).toBeFocused();
  await page.keyboard.press('ArrowDown');
  await expect(page.getByTestId('menu-contextuel-apercu')).toBeFocused();
  await page.keyboard.press('ArrowUp');
  await expect(premier).toBeFocused();
  await page.screenshot({ path: `${CAPTURES}/contextuel-clavier.png` });
  await page.keyboard.press('Escape');
  await expect(menu(page)).toHaveCount(0);
  await expect(ligne).toBeFocused();

  // Propriétés d'un document : taille, type, dates, version, empreinte, chemin.
  await page.keyboard.press('Shift+F10');
  await expect(menu(page)).toBeVisible();
  await menu(page).getByTestId('menu-contextuel-proprietes').click();
  const dialogueDoc = page.getByTestId('dialogue-proprietes');
  await expect(dialogueDoc).toBeVisible();
  await expect(dialogueDoc.getByTestId('proprietes-document')).toBeVisible();
  for (const cle of ['taille', 'type', 'dates', 'version', 'empreinte', 'chemin']) {
    await expect(dialogueDoc.getByTestId('proprietes-' + cle)).toBeVisible();
    await expect(dialogueDoc.getByTestId('proprietes-' + cle)).not.toHaveText('');
  }
  await page.screenshot({ path: `${CAPTURES}/contextuel-proprietes-document.png` });
  await dialogueDoc.getByTestId('proprietes-fermer').click();
  await expect(dialogueDoc).toHaveCount(0);

  // Dossier : clic droit sur la ligne Cible → menu dossier complet.
  const ligneDossier = page.locator(`.ligne-dossier[data-chemin="${prep.cible}"]`).first();
  await expect(ligneDossier).toBeVisible();
  const boite = await clicDroit(page, ligneDossier);
  for (const testid of ['menu-contextuel-ouvrir-dossier', 'menu-contextuel-nouveau-dossier',
    'menu-contextuel-importer-ici', 'menu-contextuel-renommer-dossier',
    'menu-contextuel-deplacer-dossier', 'menu-contextuel-copier-dossier',
    'menu-contextuel-proprietes-dossier', 'menu-contextuel-corbeille-dossier']) {
    await expect(boite.getByTestId(testid)).toBeVisible();
  }
  await expect(boite.getByTestId('menu-contextuel-droits-dossier')).toBeDisabled();
  await page.screenshot({ path: `${CAPTURES}/contextuel-dossier.png` });

  await boite.getByTestId('menu-contextuel-proprietes-dossier').click();
  const dialogueDossier = page.getByTestId('dialogue-proprietes');
  await expect(dialogueDossier.getByTestId('proprietes-dossier')).toBeVisible();
  await expect(dialogueDossier.getByTestId('proprietes-fichiers')).toHaveText('1');
  await expect(dialogueDossier.getByTestId('proprietes-sous_dossiers')).toHaveText('0');
  await expect(dialogueDossier.getByTestId('proprietes-taille')).not.toHaveText('');
  await page.screenshot({ path: `${CAPTURES}/contextuel-proprietes-dossier.png` });
  await dialogueDossier.getByTestId('proprietes-fermer').click();

  // Renommer le dossier par le menu : la ligne change de nom dans la liste.
  const boite2 = await clicDroit(page, page.locator(`.ligne-dossier[data-chemin="${prep.cible}"]`).first());
  await boite2.getByTestId('menu-contextuel-renommer-dossier').click();
  const renommer = page.getByTestId('dialogue-renommer');
  await expect(renommer).toBeVisible();
  await renommer.getByTestId('dialogue-renommer-champ').fill('Cible renommee');
  await rechargementApres(page, () => renommer.getByTestId('dialogue-renommer-valider').click());
  await expect(page.locator('.ligne-dossier[data-chemin="E2E_Menu_Contextuel/Cible renommee"]')).toBeVisible();

  // Document Word : l'entrée « Ouvrir dans Word » est proposée par le serveur.
  const boiteWord = await clicDroit(page, ligneDocument(page, 'E2E rapport Word'));
  await expect(boiteWord.getByTestId('menu-contextuel-edition')).toBeVisible();
  await expect(boiteWord.getByTestId('menu-contextuel-edition')).toContainText(/Word|Excel/);
  await page.keyboard.press('Escape');
});

test('Documents : fond vide → Nouveau dossier, et Nouveau → Nouveau dossier dans le dossier courant', async ({ page }) => {
  test.setTimeout(60_000);
  await ouvrirDossier(page, prep.vide);

  // Fond vide de la liste : notre menu contextuel s'ouvre (Nouveau dossier, Importer, Coller, Actualiser).
  const grille = page.locator('[role="grid"]').first();
  const boite = await clicDroit(page, grille);
  for (const testid of ['menu-contextuel-nouveau-dossier', 'menu-contextuel-importer',
    'menu-contextuel-coller', 'menu-contextuel-actualiser']) {
    await expect(boite.getByTestId(testid)).toBeVisible();
  }
  await page.screenshot({ path: `${CAPTURES}/contextuel-fond.png` });

  await boite.getByTestId('menu-contextuel-nouveau-dossier').click();
  let dialogue = page.getByTestId('dossier-dialogue');
  await expect(dialogue).toBeVisible();
  await dialogue.getByTestId('dossier-nom').fill('Sous dossier cree');
  await rechargementApres(page, () => dialogue.getByTestId('dossier-creer').click());
  await expect(page.locator(`.ligne-dossier[data-chemin="${prep.vide}/Sous dossier cree"]`)).toBeVisible();

  // Bouton Nouveau de Documents : il propose clairement « Nouveau dossier » dans le dossier courant.
  await page.getByTestId('documents-nouveau').click();
  await expect(page).toHaveURL(/nouveau=1/);
  const menuNouveau = page.getByTestId('documents-nouveau-menu');
  await expect(menuNouveau).toBeVisible();
  const entreeDossier = menuNouveau.getByTestId('documents-nouveau-dossier');
  await expect(entreeDossier).toHaveText('Nouveau dossier');
  await page.screenshot({ path: `${CAPTURES}/contextuel-nouveau.png` });
  await entreeDossier.click();
  dialogue = page.getByTestId('dossier-dialogue');
  await expect(dialogue).toBeVisible();
  await dialogue.getByTestId('dossier-nom').fill('Depuis nouveau');
  await rechargementApres(page, () => dialogue.getByTestId('dossier-creer').click());
  await expect(page.locator(`.ligne-dossier[data-chemin="${prep.vide}/Depuis nouveau"]`)).toBeVisible();
});

test('Autres écrans : Recherche, À traiter, Corbeille, Partagés et vignettes réutilisent le même menu', async ({ page }) => {
  test.setTimeout(90_000);

  // Recherche : clic droit sur une ligne de résultat.
  await page.goto('/recherche?q=' + encodeURIComponent('E2E rapport contexte'));
  await attendreChargement(page);
  const resultat = page.locator('.kg-resultat[data-testid^="resultat-"]').first();
  await expect(resultat).toBeVisible();
  let boite = await clicDroit(page, resultat);
  await expect(boite.getByTestId('menu-contextuel-ouvrir')).toBeVisible();
  await expect(boite.getByTestId('menu-contextuel-renommer')).toBeVisible();
  await page.keyboard.press('Escape');

  // À traiter : clic droit sur la pièce de la file.
  await page.goto('/a-traiter?doc=' + prep.a_traiter);
  await attendreChargement(page);
  const piece = page.getByTestId('file-item-' + prep.a_traiter);
  await expect(piece).toBeVisible();
  boite = await clicDroit(page, piece);
  await expect(boite.getByTestId('menu-contextuel-proprietes')).toBeVisible();
  await page.keyboard.press('Escape');

  // Corbeille : clic droit sur la ligne du document, puis Propriétés réelles depuis la corbeille.
  await page.goto('/corbeille');
  await attendreChargement(page);
  const ligneCorbeille = page.getByTestId('corbeille-document-' + prep.corbeille);
  await expect(ligneCorbeille).toBeVisible();
  boite = await clicDroit(page, ligneCorbeille);
  await expect(boite.getByTestId('menu-contextuel-restaurer')).toBeVisible();
  await page.screenshot({ path: `${CAPTURES}/contextuel-corbeille.png` });
  await boite.getByTestId('menu-contextuel-proprietes').click();
  const propsCorbeille = page.getByTestId('dialogue-proprietes');
  await expect(propsCorbeille.getByTestId('proprietes-document')).toBeVisible();
  await expect(propsCorbeille.getByTestId('proprietes-chemin')).toBeVisible();
  await propsCorbeille.getByTestId('proprietes-fermer').click();

  // Partagés avec moi (onglet Par moi alimenté par le partage émis synthétique) : la ligne k-row réutilise le menu.
  await page.goto('/partages-avec-moi?onglet=par-moi');
  await attendreChargement(page);
  const lignePartage = page.locator('[data-testid="ecran-partages"] .k-row')
    .filter({ hasText: 'E2E partage contexte' }).first();
  await expect(lignePartage).toBeVisible();
  boite = await clicDroit(page, lignePartage);
  await expect(boite.getByTestId('menu-contextuel-ouvrir')).toBeVisible();
  await expect(boite.getByTestId('menu-contextuel-proprietes')).toBeVisible();
  await page.screenshot({ path: `${CAPTURES}/contextuel-partages.png` });
  await page.keyboard.press('Escape');

  // Vignettes : la tuile d'un document ET la tuile d'un dossier ouvrent le même menu.
  await page.goto('/documents?affichage=vignettes&dossier=' + encodeURIComponent(prep.dossier));
  await attendreChargement(page);
  const tuileDoc = page.getByTestId('explorateur-vignette-' + prep.rapport);
  await expect(tuileDoc).toBeVisible();
  boite = await clicDroit(page, tuileDoc);
  await expect(boite.getByTestId('menu-contextuel-ouvrir')).toBeVisible();
  await page.screenshot({ path: `${CAPTURES}/contextuel-vignettes.png` });
  await page.keyboard.press('Escape');

  const tuileDossier = page.getByTestId('tuile-dossier-E2E_Menu_Contextuel-Cible');
  await expect(tuileDossier).toBeVisible();
  boite = await clicDroit(page, tuileDossier);
  await expect(boite.getByTestId('menu-contextuel-proprietes-dossier')).toBeVisible();
  await page.keyboard.press('Escape');
});

test('Documents : sélection multiple — le menu ne propose que les actions applicables à plusieurs', async ({ page }) => {
  test.setTimeout(60_000);
  await ouvrirDossier(page, prep.dossier);
  const lignes = page.locator('[role="grid"] [data-ged-id]');
  await expect(lignes.nth(1)).toBeVisible();
  await lignes.nth(0).locator('input[type="checkbox"]').check();
  await lignes.nth(1).locator('input[type="checkbox"]').check();

  const boite = await clicDroit(page, lignes.nth(0));
  await expect(boite.getByTestId('menu-contextuel-titre')).toContainText('2 documents sélectionnés');
  for (const testid of ['menu-contextuel-deplacer', 'menu-contextuel-copier-vers',
    'menu-contextuel-cloner', 'menu-contextuel-corbeille']) {
    await expect(boite.getByTestId(testid)).toBeVisible();
  }
  await expect(boite.getByTestId('menu-contextuel-renommer')).toHaveCount(0);
  await expect(boite.getByTestId('menu-contextuel-proprietes')).toHaveCount(0);
  await page.screenshot({ path: `${CAPTURES}/contextuel-multiple.png` });
  await page.keyboard.press('Escape');
});
