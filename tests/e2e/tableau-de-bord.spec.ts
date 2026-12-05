import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { connecter } from './connexion';

/**
 * Accueil — lot v5-brancher-accueil2.
 *
 * L'écran est le gabarit VALIDÉ de la maquette (Accueil), alimenté par le fonds réel. Les
 * comportements de l'ancien tableau de bord restent vérifiés, avec les sélecteurs de la maquette :
 *   - prénom, date et compteurs RÉELS (aucun chiffre de la maquette) ;
 *   - file « À classer » : sélection souris et clavier, aperçu réel, validation DANS le widget
 *     (CSRF, exceptions « sans date » / « émetteur inconnu » inscrites au dossier) ;
 *   - KPI qui ouvrent la liste réelle ;
 *   - « Modifier la page » : la personnalisation EXISTANTE (disposition serveur par utilisateur).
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

test('l’accueil rend la composition de la maquette avec les données réelles du fonds', async ({ page }) => {
  test.setTimeout(90_000);
  const erreurs = surveillerConsole(page);
  const corpus = etat();

  await connecter(page);
  await page.getByTestId('menu-tableau-de-bord').click({ timeout: 20_000 });
  await expect(page).toHaveURL(/\/tableau-de-bord$/);
  await expect(page.getByTestId('ecran-tableau-de-bord')).toBeVisible();
  await expect(page.getByTestId('ecran-accueil')).toBeVisible();

  // En-tête : prénom du lecteur (jamais « Olivier »), date du jour, compteurs réels.
  await expect(page.locator('main h1')).toHaveText('Bonjour Testeur');
  const sousTitre = (await page.locator('main h1 + div').innerText()).trim();
  expect(sousTitre).toMatch(/^(Lundi|Mardi|Mercredi|Jeudi|Vendredi|Samedi|Dimanche) \d{1,2} [a-zéû]+\s·\s\d+ documents? à classer, \d+ tâches? de workflow$/);
  const kpiAClasser = Number((await page.getByTestId('etat-fonds-a_classer').locator('span').first().innerText()).trim());
  expect(kpiAClasser).toBeGreaterThanOrEqual(2);
  const sectionAClasser = page.locator('[data-widget="a-classer"]');
  await expect(sectionAClasser.locator('h2 + span')).toHaveText(String(kpiAClasser));

  // Quatre KPI cliquables vers la liste réelle.
  for (const testid of ['etat-fonds-a_classer', 'etat-fonds-classes_semaine', 'etat-fonds-workflows', 'etat-fonds-documents']) {
    await expect(page.getByTestId(testid)).toBeVisible();
  }

  // File « À classer » : les pièces réelles du corpus, avec l'aperçu de la vignette réelle.
  await expect(sectionAClasser).toContainText('E2E document à classer');
  await expect(sectionAClasser.locator(`[data-testid="accueil-document-${corpus.a_classer.id}"]`)).toBeVisible();
  await expect(sectionAClasser.locator(`[data-testid="accueil-document-${corpus.a_classer_b.id}"]`)).toBeVisible();
  await expect(page.getByTestId('accueil-apercu')).toHaveAttribute('src', new RegExp(`/documents/${corpus.a_classer.id}/miniature$`));

  // Activité : le journal qui me concerne (la connexion de ce parcours y figure).
  await expect(page.locator('[data-widget="activite"]')).toContainText('connexion');

  // Aucune fonction de l'ancien accueil perdue : « Mes imports » reste dans la barre de commandes.
  await expect(page.getByTestId('tb-mes-imports')).toHaveAttribute('href', '/imports');

  expect(erreurs).toEqual([]);
});

test('la file se sélectionne à la souris et au clavier, et remplit le formulaire réel', async ({ page }) => {
  test.setTimeout(90_000);
  const erreurs = surveillerConsole(page);
  const corpus = etat();

  await connecter(page);
  await page.goto('/tableau-de-bord');
  await expect(page.getByTestId('ecran-tableau-de-bord')).toBeVisible();

  // Le formulaire démarre sur la PREMIÈRE pièce : action réelle, CSRF, valeurs du fonds.
  await expect(page.getByTestId(`widget-type-${corpus.a_classer.id}`)).toHaveValue('Facture');
  await expect(page.locator('section form')).toHaveAttribute('action', `/a-traiter/${corpus.a_classer.id}/valider`);
  await expect(page.locator('section form input[name="csrf"]')).toHaveValue(/.+/);

  // Clic sur la deuxième ligne : les champs suivent, sans quitter l'accueil.
  await page.getByTestId(`accueil-document-${corpus.a_classer_b.id}`).click();
  await expect(page.getByTestId(`widget-type-${corpus.a_classer_b.id}`)).toHaveValue('Facture');
  await expect(page.getByTestId(`widget-date-${corpus.a_classer_b.id}`)).toHaveValue('2026-10-02');
  await expect(page.locator('section form')).toHaveAttribute('action', `/a-traiter/${corpus.a_classer_b.id}/valider`);
  await expect(page.getByTestId(`accueil-document-${corpus.a_classer_b.id}`)).toHaveAttribute('aria-current', 'true');

  // Clavier : flèche haut dans la liste → la première pièce redevient courante.
  await page.getByTestId(`accueil-document-${corpus.a_classer_b.id}`).focus();
  await page.keyboard.press('ArrowUp');
  await expect(page.getByTestId(`accueil-document-${corpus.a_classer.id}`)).toHaveAttribute('aria-current', 'true');
  await expect(page.getByTestId(`widget-date-${corpus.a_classer.id}`)).toHaveValue('2026-10-01');

  expect(erreurs).toEqual([]);
});

test('« Passer » avance dans la file sans rien écrire', async ({ page }) => {
  test.setTimeout(60_000);
  const corpus = etat();

  await connecter(page);
  await page.goto('/tableau-de-bord');
  await expect(page.getByTestId(`widget-type-${corpus.a_classer.id}`)).toBeVisible();
  await page.getByTestId('accueil-passer').click();

  await expect(page).toHaveURL(/\/tableau-de-bord$/);
  await expect(page.getByTestId(`accueil-document-${corpus.a_classer_b.id}`)).toHaveAttribute('aria-current', 'true');
  await expect(page.getByTestId(`widget-type-${corpus.a_classer_b.id}`)).toHaveValue('Facture');

  // Aucune écriture : la pièce est toujours à contrôler dans son `.meta.json`.
  expect(meta(corpus.a_classer.relatif).statut).toBe('a_controler');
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
  await page.getByTestId('widget-recents-retirer').click();
  await expect(page.locator('[data-widget="recents"]')).toBeHidden();
  await page.waitForTimeout(500);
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

test('le chiffre « À classer » ouvre Documents avec son filtre', async ({ page }) => {
  test.setTimeout(60_000);
  await connecter(page);
  await page.goto('/tableau-de-bord');
  const lien = page.getByTestId('etat-fonds-a_classer');
  await expect(lien).toHaveAttribute('href', '/explorateur?statut=a_controler');

  const attente = page.waitForRequest((r) => r.url().includes('/explorateur/liste')
    && r.url().includes('statut=a_controler'));
  await lien.click();
  await attente;

  await expect(page).toHaveURL(/\/explorateur\?statut=a_controler$/);
  await expect(page.locator('[data-lignes] tr[data-id]').first()).toBeVisible({ timeout: 15_000 });
  const statuts = await page.locator('[data-lignes] tr[data-id] .col-statut').allTextContents();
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

  // Vue transverse : la requête ne porte pas `direct=1` (elle ne se limite pas à la racine).
  const attente = page.waitForRequest((r) => {
    if (!r.url().includes('/explorateur/liste')) return false;
    return !new URL(r.url()).searchParams.has('direct');
  });
  await lien.click();
  await attente;

  await expect(page).toHaveURL(/\/explorateur\?tri=date_desc$/);
  await expect(page.locator('[data-lignes] tr[data-id]').first()).toBeVisible({ timeout: 15_000 });
  await expect(page.locator('[data-lignes] tr[data-id]')).toHaveCount(compteur);
});

test('les cases d’exception tiennent sur la ligne de leur libellé, dans le widget', async ({ page }) => {
  test.setTimeout(90_000);
  const erreurs = surveillerConsole(page);

  await connecter(page);
  await page.goto('/tableau-de-bord');
  const aClasser = page.locator('[data-widget="a-classer"]');
  await expect(aClasser.locator('[data-testid^="widget-valider-"]')).toBeVisible({ timeout: 20_000 });

  // La règle générale `.widget-champs label { display: grid }` empilait la case et son libellé, et la
  // case prenait la largeur d'un champ texte. On mesure la géométrie réelle, pas un balisage.
  for (const prefixe of ['widget-sans-date-', 'widget-emetteur-inconnu-']) {
    const boite = aClasser.locator(`[data-testid^="${prefixe}"]`).first();
    await expect(boite).toBeVisible();
    const g = await boite.evaluate((el) => {
      const caseRect = el.getBoundingClientRect();
      const libelle = el.parentElement?.querySelector('.form-check-label');
      const libelleRect = libelle?.getBoundingClientRect() ?? null;
      const widgetRect = el.closest('[data-widget="a-classer"]')!.getBoundingClientRect();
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
        widgetDroite: widgetRect.right,
      };
    });

    expect(g.largeur, `${prefixe} : la case garde la taille d'une case`).toBeLessThanOrEqual(24);
    expect(g.hauteur, `${prefixe} : la case garde la taille d'une case`).toBeLessThanOrEqual(24);
    // Le libellé est À DROITE de la case et sur sa ligne.
    expect(g.libelleGauche, `${prefixe} : libellé à droite de la case`)
      .toBeGreaterThanOrEqual(g.caseDroite - 1);
    const memeLigne = g.libelleHaut < g.caseBas && g.libelleBas > g.caseHaut;
    expect(memeLigne, `${prefixe} : libellé sur la même ligne que la case`).toBe(true);
    expect(g.libelleDroite, `${prefixe} : libellé dans le widget`).toBeLessThanOrEqual(g.widgetDroite);
  }

  expect(erreurs).toEqual([]);
});

test('valider dans le widget exige date et émetteur, puis les exceptions cochées sont tracées', async ({ page }) => {
  test.setTimeout(120_000);
  const erreurs = surveillerConsole(page);
  const corpus = etat();
  const id = corpus.a_classer.id;

  await connecter(page);
  await page.goto('/tableau-de-bord');
  await expect(page.getByTestId(`widget-valider-${id}`)).toBeVisible({ timeout: 20_000 });

  // Sans date ni émetteur : refus NOMMÉ côté écran, rien n'est envoyé.
  await page.getByTestId(`widget-emetteur-${id}`).fill('');
  await page.getByTestId(`widget-date-${id}`).fill('');
  await page.getByTestId(`widget-valider-${id}`).click();
  await expect(page.getByTestId(`widget-refus-${id}`)).toContainText('Date requise');

  // Exceptions EXPLICITES : la validation part sur la route réelle et revient sur l'accueil.
  await page.getByTestId(`widget-sans-date-${id}`).check();
  await page.getByTestId(`widget-emetteur-inconnu-${id}`).check();
  await page.getByTestId(`widget-valider-${id}`).click();
  await expect(page).toHaveURL(/\/tableau-de-bord\?valide=1$/, { timeout: 20_000 });
  await expect(page.getByTestId('accueil-valide')).toBeVisible();

  // La pièce a quitté la file et son `.meta.json` porte les deux exceptions (le dossier fait foi).
  const fiche = metaParJeton(path.basename(corpus.a_classer.relatif).replace(/\.pdf$/, ''));
  expect(fiche.statut).toBe('valide');
  const exceptions = JSON.stringify(fiche.exceptions_validation ?? []);
  expect(exceptions).toContain('sans_date');
  expect(exceptions).toContain('emetteur_inconnu');

  expect(erreurs).toEqual([]);
});
