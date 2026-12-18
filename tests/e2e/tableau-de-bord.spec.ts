import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { connecter, attendrePret } from './connexion';

/**
 * Accueil — point 6b (vague 2).
 *
 * L'écran garde le cadre de la maquette et les KPI réels, et sa composition demandée par Olivier est :
 * « Vos derniers fichiers », « Dossiers favoris », « Fichiers favoris », puis « À traiter » en bloc
 * COMPACT (nombre + 5 premiers + lien). Les parcours de la file qui vivaient dans l'ancien widget
 * restent vérifiés là où ils vivent désormais : sur l'écran « À traiter » (sélection souris et
 * clavier, « Passer » sans écriture, cases d'exception, validation exigeant date et émetteur avec
 * exceptions tracées). La personnalisation des widgets par utilisateur reste vérifiée sur l'Accueil.
 *
 * Base gedv2_test, corpus synthétique, aucune donnée réelle.
 */

const RACINE = process.cwd();
const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };
const ETAT = path.join(RACINE, 'var', 'e2e-ecrans.json');
const FONDS = path.join(RACINE, 'tests', 'corpus', 'apercu', 'documents');

type Etat = {
  a_classer: { id: number; relatif: string };
  a_classer_b: { id: number; relatif: string };
};

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

function etat(): Etat {
  return JSON.parse(fs.readFileSync(ETAT, 'utf8')) as Etat;
}

function meta(relatif: string): Record<string, unknown> {
  return JSON.parse(fs.readFileSync(path.join(FONDS, relatif + '.meta.json'), 'utf8')) as Record<string, unknown>;
}

/**
 * Métadonnées d'une pièce RETROUVÉE par son jeton : la validation range la pièce (dossier recalculé
 * depuis le type, l'émetteur et la date), son chemin relatif change donc. Le dossier fait foi.
 */
function metaParJeton(jeton: string): Record<string, unknown> {
  const pile = [FONDS];
  while (pile.length > 0) {
    const dossier = pile.pop() as string;
    for (const entree of fs.readdirSync(dossier, { withFileTypes: true })) {
      const chemin = path.join(dossier, entree.name);
      if (entree.isDirectory()) {
        if (entree.name !== '.apercu' && entree.name !== '.ged') pile.push(chemin);
      } else if (entree.name.includes(jeton) && entree.name.endsWith('.meta.json')) {
        return JSON.parse(fs.readFileSync(chemin, 'utf8')) as Record<string, unknown>;
      }
    }
  }
  throw new Error(`métadonnées de la pièce ${jeton} introuvables`);
}

test.beforeAll(() => {
  execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { cwd: RACINE, env: ENV });
});

test.afterAll(() => {
  execFileSync('php', ['tests/e2e/nettoyer-ecrans.php'], { cwd: RACINE, env: ENV });
});

test('l’accueil met en tête ce que j’ai à faire puis les listes personnelles et la ligne technique', async ({ page }) => {
  test.setTimeout(90_000);
  const erreurs = surveillerConsole(page);
  const corpus = etat();

  await connecter(page);
  await page.getByTestId('logo-accueil').click({ timeout: 20_000 });
  await expect(page).toHaveURL(/\/tableau-de-bord$/);
  await expect(page.getByTestId('ecran-tableau-de-bord')).toBeVisible();
  await expect(page.getByTestId('ecran-accueil')).toBeVisible();

  // Ligne technique discrète : OCR, indexation, stockage réels ; pas de détail quand tout va bien.
  const technique = page.getByTestId('accueil-etat-technique');
  await expect(technique).toBeVisible();
  await expect(technique).toContainText('OCR :');
  await expect(technique).toContainText('Indexation :');
  await expect(technique).toContainText('Stockage :');
  await expect(page.getByTestId('accueil-etat-technique-detail')).toHaveCount(0);

  // En-tête : prénom du lecteur (jamais « Olivier »), date du jour, compteurs réels.
  await expect(page.locator('main h1')).toHaveText('Bonjour Testeur');
  const sousTitre = (await page.locator('main h1 + div').innerText()).trim();
  expect(sousTitre).toMatch(/^(Lundi|Mardi|Mercredi|Jeudi|Vendredi|Samedi|Dimanche) \d{1,2} [a-zéû]+\s·\s\d+ documents? à classer, \d+ tâches? de workflow$/);

  const kpiAClasser = Number((await page.getByTestId('etat-fonds-a_classer').locator('span').first().innerText()).trim());
  expect(kpiAClasser).toBeGreaterThanOrEqual(2);
  for (const testid of ['etat-fonds-a_classer', 'etat-fonds-classes_semaine', 'etat-fonds-workflows', 'etat-fonds-documents']) {
    await expect(page.getByTestId(testid)).toBeVisible();
  }

  // Lot dc-essentiel : « À traiter » et « Mes validations » d'abord, puis les listes personnelles.
  const titres = await page.locator('main section h2').allTextContents();
  expect(titres.indexOf('À traiter')).toBeGreaterThanOrEqual(0);
  expect(titres.indexOf('Mes validations')).toBeGreaterThan(titres.indexOf('À traiter'));
  expect(titres.indexOf('Vos derniers fichiers')).toBeGreaterThan(titres.indexOf('Mes validations'));
  expect(titres.indexOf('Dossiers favoris')).toBeGreaterThan(titres.indexOf('Vos derniers fichiers'));
  expect(titres.indexOf('Fichiers favoris')).toBeGreaterThan(titres.indexOf('Dossiers favoris'));
  await expect(page.getByTestId('accueil-validations').locator('h2')).toHaveText('Mes validations');

  // « À traiter » : le nombre réel et AU PLUS cinq lignes, plus un lien — jamais la page entière.
  const bloc = page.getByTestId('accueil-a-traiter');
  await expect(bloc.locator('h2')).toHaveText('À traiter');
  await expect(bloc.locator('h2 + span')).toHaveText(String(kpiAClasser));
  const premieres = bloc.locator('[data-testid^="accueil-document-"]');
  expect(await premieres.count()).toBeGreaterThan(0);
  expect(await premieres.count()).toBeLessThanOrEqual(5);
  await expect(bloc.getByTestId('tb-tout-a-traiter')).toHaveAttribute('href', '/a-traiter');
  await expect(bloc.locator('form')).toHaveCount(0);
  await expect(bloc.locator(`[data-testid="accueil-document-${corpus.a_classer.id}"]`)).toBeVisible();

  // Les listes personnelles ont soit des lignes réelles, soit un état vide NOMMÉ.
  for (const [blocId, videId] of [
    ['accueil-derniers', 'accueil-derniers-vide'],
    ['accueil-favoris-dossiers', 'accueil-favoris-dossiers-vide'],
    ['accueil-favoris-fichiers', 'accueil-favoris-fichiers-vide'],
  ]) {
    const contenu = page.getByTestId(blocId);
    await expect(contenu).toBeVisible();
    const lignes = contenu.locator('a.k-row');
    const vide = contenu.getByTestId(videId);
    expect(await lignes.count() + await vide.count()).toBeGreaterThan(0);
  }

  // Activité : le journal qui me concerne (la connexion de ce parcours y figure).
  await expect(page.locator('[data-widget="activite"]')).toContainText(/connexion/i);

  // Aucune fonction de l'ancien accueil perdue : « Mes imports » reste dans la barre de commandes.
  await expect(page.getByTestId('tb-mes-imports')).toHaveAttribute('href', '/imports');
  await expect(page.getByTestId('ouvrir-par-defaut')).toBeVisible();

  expect(erreurs).toEqual([]);
});

test('le chiffre « À classer » ouvre Documents avec son filtre', async ({ page }) => {
  test.setTimeout(60_000);
  await connecter(page);
  await page.goto('/tableau-de-bord');
  const lien = page.getByTestId('etat-fonds-a_classer');
  await expect(lien).toHaveAttribute('href', '/explorateur?statut=a_controler');

  await lien.click();

  // Le cadre unique sert Documents : l'ancien /explorateur y redirige en gardant le filtre.
  await expect(page).toHaveURL(/\/documents\?statut=a_controler$/);
  const lignes = page.locator('[role="grid"] .k-row');
  await expect(lignes.first()).toBeVisible({ timeout: 15_000 });
  const statuts = await lignes.locator('.kg-badge').allTextContents();
  expect(statuts.length).toBeGreaterThan(0);
  expect(statuts.every((valeur) => valeur.trim() === 'À contrôler')).toBe(true);
});

test('le chiffre « Documents » ouvre la liste transverse de tout le fonds', async ({ page }) => {
  test.setTimeout(60_000);
  await connecter(page);
  await page.goto('/tableau-de-bord');

  const lien = page.getByTestId('etat-fonds-documents');
  await expect(lien).toHaveAttribute('href', '/explorateur?tri=date_desc');
  const compteur = Number((await lien.locator('span').first().innerText()).trim());
  expect(compteur).toBeGreaterThan(0);

  await lien.click();

  await expect(page).toHaveURL(/\/documents\?tri=date_desc$/);
  const lignes = page.locator('[role="grid"] .k-row').filter({ has: page.locator('input[type="checkbox"]') });
  await expect(lignes.first()).toBeVisible({ timeout: 15_000 });
  await expect(lignes).toHaveCount(compteur);
});

test('la personnalisation des widgets est enregistrée par utilisateur et rétablissable', async ({ page }) => {
  test.setTimeout(120_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);
  await page.goto('/tableau-de-bord');
  await expect(page.getByTestId('ecran-tableau-de-bord')).toBeVisible();
  await expect(page.locator('[data-widget="recents"]')).toBeVisible();

  // « Modifier la page » ouvre le panneau de personnalisation (la disposition du serveur).
  await page.getByTestId('bouton-modifier-page').click();
  await expect(page.getByTestId('catalogue-widgets')).toBeVisible();

  // Retirer un widget : la carte disparaît et le choix survit au rechargement.
  const enregistrement = page.waitForResponse((r) => r.request().method() !== 'GET');
  await page.getByTestId('widget-recents-retirer').click();
  await expect(page.locator('[data-widget="recents"]')).toBeHidden();
  expect((await enregistrement).ok()).toBe(true);
  await attendrePret(page);
  await page.reload();
  await expect(page.getByTestId('ecran-tableau-de-bord')).toBeVisible();
  await expect(page.locator('[data-widget="recents"]')).toBeHidden();

  // Le remettre par le catalogue.
  await page.getByTestId('bouton-modifier-page').click();
  await page.getByTestId('catalogue-ajouter-recents').check();
  await expect(page.locator('[data-widget="recents"]')).toBeVisible({ timeout: 15_000 });

  // Rétablir par défaut réécrit la disposition du rôle.
  await page.getByTestId('bouton-modifier-page').click();
  await page.getByTestId('bouton-retablir-page').click();
  await expect(page.locator('[data-widget="a-classer"]')).toBeVisible({ timeout: 15_000 });
  await expect(page.locator('[data-widget="recents"]')).toBeVisible({ timeout: 15_000 });

  expect(erreurs).toEqual([]);
});

test('la file se sélectionne à la souris et au clavier, et remplit le formulaire réel', async ({ page }) => {
  test.setTimeout(90_000);
  const erreurs = surveillerConsole(page);
  const corpus = etat();

  await connecter(page);
  await page.goto('/a-traiter');
  await expect(page.getByTestId('ecran-a-traiter')).toBeVisible();

  // Le formulaire démarre sur la PREMIÈRE pièce : action réelle, CSRF, valeurs du fonds.
  await expect(page.getByTestId('champ-type')).toHaveValue('Facture');
  await expect(page.getByTestId('formulaire-validation')).toHaveAttribute('action', `/a-traiter/${corpus.a_classer.id}/valider`);
  await expect(page.locator('[data-testid="formulaire-validation"] input[name="csrf"]')).toHaveValue(/.+/);
  await expect(page.getByTestId(`file-item-${corpus.a_classer.id}`)).toHaveAttribute('aria-current', 'true');
  await expect(page.getByTestId('champ-date')).toHaveValue('2026-10-01');

  // Clic sur la deuxième ligne : la pièce ouverte et ses champs suivent.
  await page.getByTestId(`file-item-${corpus.a_classer_b.id}`).click();
  await expect(page).toHaveURL(new RegExp(`doc=${corpus.a_classer_b.id}$`));
  await expect(page.getByTestId(`file-item-${corpus.a_classer_b.id}`)).toHaveAttribute('aria-current', 'true');
  await expect(page.getByTestId('formulaire-validation')).toHaveAttribute('action', `/a-traiter/${corpus.a_classer_b.id}/valider`);
  await expect(page.getByTestId('champ-date')).toHaveValue('2026-10-02');

  // Clavier : flèche haut → la première pièce redevient courante.
  await page.keyboard.press('ArrowUp');
  await expect(page).toHaveURL(new RegExp(`doc=${corpus.a_classer.id}$`));
  await expect(page.getByTestId(`file-item-${corpus.a_classer.id}`)).toHaveAttribute('aria-current', 'true');
  await expect(page.getByTestId('champ-date')).toHaveValue('2026-10-01');

  expect(erreurs).toEqual([]);
});

test('« Passer » avance dans la file sans rien écrire', async ({ page }) => {
  test.setTimeout(60_000);
  const corpus = etat();

  await connecter(page);
  await page.goto('/a-traiter');
  await expect(page.getByTestId(`file-item-${corpus.a_classer.id}`)).toHaveAttribute('aria-current', 'true');

  await page.getByTestId('action-passer').click();

  await expect(page).toHaveURL(new RegExp(`doc=${corpus.a_classer_b.id}$`));
  await expect(page.getByTestId(`file-item-${corpus.a_classer_b.id}`)).toHaveAttribute('aria-current', 'true');
  await expect(page.getByTestId('champ-date')).toHaveValue('2026-10-02');

  // Aucune écriture : la pièce est toujours à contrôler dans son `.meta.json`.
  expect(meta(corpus.a_classer.relatif).statut).toBe('a_controler');
});

test('les cases d’exception tiennent sur la ligne de leur libellé, dans le volet', async ({ page }) => {
  test.setTimeout(90_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);
  await page.goto('/a-traiter');
  const volet = page.locator('.volet-proposition');
  const voletRect = await volet.boundingBox();
  expect(voletRect).not.toBeNull();

  // La règle générale `.k-f label { display: grid }` empilait la case et son libellé, et la case
  // prenait la largeur d'un champ texte. On mesure la géométrie réelle, pas un balisage.
  for (const [prefixe, champ] of [
    ['exception-sans-date', 'f-sans-date'],
    ['exception-emetteur-inconnu', 'f-emetteur-inconnu'],
  ] as const) {
    const boite = page.getByTestId(prefixe);
    await expect(boite).toBeVisible();
    const g = await boite.evaluate((el, identifiant) => {
      const caseRect = el.getBoundingClientRect();
      const libelle = document.querySelector(`label[for="${identifiant}"]`);
      // La case et son texte sont dans le MÊME label : on mesure le texte visible, pas le label
      // entier (dont la boîte commence à la case).
      const noeudTexte = libelle
        ? [...libelle.childNodes].find((n) => n.nodeType === Node.TEXT_NODE && (n.textContent ?? '').trim() !== '')
        : undefined;
      const plage = document.createRange();
      if (noeudTexte) plage.selectNodeContents(noeudTexte);
      const libelleRect = noeudTexte ? plage.getBoundingClientRect() : null;
      const voletRect = el.closest('.volet-proposition')!.getBoundingClientRect();
      return {
        largeur: caseRect.width,
        hauteur: caseRect.height,
        caseHaut: caseRect.top,
        caseBas: caseRect.bottom,
        caseDroite: caseRect.right,
        libelleGauche: libelleRect?.left ?? -1,
        libelleDroite: libelleRect?.right ?? -1,
        libelleHaut: libelleRect?.top ?? 0,
        libelleBas: libelleRect?.bottom ?? 0,
        voletDroite: voletRect.right,
      };
    }, champ);

    expect(g.largeur, `${prefixe} : la case garde la taille d'une case`).toBeLessThanOrEqual(24);
    expect(g.hauteur, `${prefixe} : la case garde la taille d'une case`).toBeLessThanOrEqual(24);
    // Le libellé est À DROITE de la case et sur sa ligne.
    expect(g.libelleGauche, `${prefixe} : libellé à droite de la case`)
      .toBeGreaterThanOrEqual(g.caseDroite - 1);
    const memeLigne = g.libelleHaut < g.caseBas && g.libelleBas > g.caseHaut;
    expect(memeLigne, `${prefixe} : libellé sur la même ligne que la case`).toBe(true);
    expect(g.libelleDroite, `${prefixe} : libellé dans le volet`).toBeLessThanOrEqual(g.voletDroite);
  }

  expect(erreurs).toEqual([]);
});

test('valider exige date et émetteur, puis les exceptions cochées sont tracées', async ({ page }) => {
  test.setTimeout(120_000);
  const erreurs = surveillerConsole(page);
  const corpus = etat();

  await connecter(page);
  await page.goto('/a-traiter');
  await expect(page.getByTestId('formulaire-validation')).toBeVisible();
  const emetteurReel = (await page.getByTestId('champ-emetteur').inputValue()).trim();
  expect(emetteurReel).not.toBe('');

  // Sans émetteur ni date : refus NOMMÉ côté écran, rien n'est envoyé.
  await page.getByTestId('champ-emetteur').fill('');
  await page.getByTestId('champ-date').fill('');
  await page.getByTestId('action-valider').click();
  await expect(page.getByTestId('refus-validation')).toContainText('Indiquez l’émetteur');
  await expect(page).toHaveURL(/\/a-traiter/);

  // Avec l'émetteur mais sans date : la date est nommée à son tour.
  await page.getByTestId('champ-emetteur').fill(emetteurReel);
  await page.getByTestId('action-valider').click();
  await expect(page.getByTestId('refus-validation')).toContainText('Indiquez la date');
  await expect(page).toHaveURL(/\/a-traiter/);

  // Exceptions EXPLICITES : la validation part sur la route réelle, la pièce quitte la file et
  // l'écran ouvre la suivante (même geste « Valider et suivant »).
  await page.getByTestId('champ-emetteur').fill('');
  await page.getByTestId('exception-sans-date').check();
  await page.getByTestId('exception-emetteur-inconnu').check();
  await page.getByTestId('action-valider').click();
  await expect(page).toHaveURL(/\/a-traiter(\?doc=\d+)?$/, { timeout: 20_000 });
  await expect(page.getByTestId(`file-item-${corpus.a_classer.id}`)).toHaveCount(0);

  // La pièce a quitté la file et son `.meta.json` porte les deux exceptions (le dossier fait foi).
  const fiche = metaParJeton(path.basename(corpus.a_classer.relatif).replace(/\.pdf$/, ''));
  expect(fiche.statut).toBe('valide');
  const exceptions = JSON.stringify(fiche.exceptions_validation ?? []);
  expect(exceptions).toContain('sans_date');
  expect(exceptions).toContain('emetteur_inconnu');

  expect(erreurs).toEqual([]);
});
