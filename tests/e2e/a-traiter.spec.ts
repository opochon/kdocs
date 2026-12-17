import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';
import { connecter } from './connexion';

/**
 * Oracle du lot V2-03-écran — l'écran « À traiter » branché sur les VRAIES données.
 *
 * Le fonds de test est déposé par `tests/oracles/interface/preparer-a-traiter.php` via `DepotFichiers`
 * dans un dossier d'essai (`var/oracles/interface/documents`), JAMAIS dans `tests/corpus`. Pour que
 * l'application lise ce fonds sans dépendre de la racine du serveur Playwright, le parcours démarre son
 * propre serveur PHP avec ce `STORAGE_ROOT` — et se connecte avec `tests/e2e/connexion.ts`.
 *
 * Preuve : trois pièces validées au clavier (Entrée), sans souris, puis la quatrième pièce du même
 * émetteur arrive avec la source « habitude » (l'écran n'a jamais classé seul : seuls les choix humains
 * enseignent).
 */

const RACINE = process.cwd();
const DOSSIER_ORACLE = path.join(RACINE, 'var', 'oracles', 'interface');
const FONDS = path.join(DOSSIER_ORACLE, 'documents');

type Preparation = { emetteur: string; ids: number[]; index_divergent: string };

let serveur: ChildProcess | undefined;
let base = '';
let prep: Preparation;

async function portLibre(): Promise<number> {
  return new Promise((resolve, reject) => {
    const sonde = createServer();
    sonde.once('error', reject);
    sonde.listen(0, '127.0.0.1', () => {
      const adresse = sonde.address();
      const port = typeof adresse === 'object' && adresse !== null ? adresse.port : 0;
      sonde.close(() => resolve(port));
    });
  });
}

async function attendreSante(url: string): Promise<void> {
  for (let essai = 0; essai < 100; essai++) {
    try {
      const reponse = await fetch(`${url}/sante`);
      if (reponse.ok) return;
    } catch {
      // le serveur PHP est encore en amorçage
    }
    await new Promise((resoudre) => setTimeout(resoudre, 100));
  }
  throw new Error('le serveur de l’oracle « À traiter » n’a pas démarré');
}

function preparer(): Preparation {
  const sortie = execFileSync('php', ['tests/oracles/interface/preparer-a-traiter.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS },
  }).toString();
  return JSON.parse(sortie) as Preparation;
}

function classerPiece4(): { source: string; type: string; valide: boolean; emetteur: string } {
  const sortie = execFileSync('php', ['tests/oracles/interface/classer-piece-4.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS },
  }).toString();
  return JSON.parse(sortie);
}

async function pageConnectee(browser: Browser): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  await connecter(page);

  return { page, fermer: () => contexte.close() };
}

test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  fs.mkdirSync(DOSSIER_ORACLE, { recursive: true });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS },
    stdio: 'ignore',
  });
  await attendreSante(base);
});

test.afterAll(() => {
  serveur?.kill();
});

test.beforeEach(() => {
  prep = preparer();
});

test('l’écran montre le fonds réel, la proposition du Classeur et l’aperçu', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/a-traiter');

    await expect(page.getByTestId('ecran-a-traiter')).toBeVisible();
    await expect(page.getByTestId('bilan-a-controler').locator('.valeur')).toHaveText(String(prep.ids.length));
    await expect(page.getByTestId('file-a-traiter')).toContainText('Facture oracle 1');
    await expect(page.getByTestId(`file-item-${prep.ids[0]}`)).toHaveAttribute('aria-current', 'true');

    // Récapitulatif EN HAUT : état de stockage réel, raison du non-classement, et actions immédiates.
    const recap = page.getByTestId('atraiter-recap');
    await expect(recap).toBeVisible();
    await expect(page.getByTestId('atraiter-etat')).toContainText('déjà dans le fonds');
    await expect(page.getByTestId('atraiter-pourquoi-pas-classe')).toContainText('Pourquoi pas encore classée');
    await expect(recap.getByTestId('action-valider')).toBeVisible();
    await expect(recap.getByTestId('action-passer')).toBeVisible();
    await expect(recap.getByTestId('action-ecarter')).toBeVisible();
    // Les actions sont AU-DESSUS des champs de correction (travail rapide sans faire défiler) ;
    // la proposition du Classeur, elle, reste au-dessus des actions (oracle « maquettes »).
    const yRecap = (await recap.boundingBox())?.y ?? 0;
    const yChamps = (await page.getByTestId('champ-type').boundingBox())?.y ?? 0;
    expect(yRecap, 'le récapitulatif précède les champs').toBeLessThan(yChamps);

    // « Classement proposé » pré-rempli par ce que le Classeur a proposé : source (règle) et raison.
    await expect(page.getByTestId('formulaire-validation').locator('.source').first()).toContainText('Règle');
    await expect(page.getByTestId('raison-controle')).toContainText('confiance IA insuffisante');
    await expect(page.getByTestId('champ-emetteur')).toHaveValue(prep.emetteur);
    await expect(page.getByTestId('champ-type')).toHaveValue('Facture');

    // Aperçu réel : la visionneuse du secteur Aperçu, pas la page de papier.
    await expect(page.getByTestId('apercu')).toHaveAttribute('data-src', /\/documents\/\d+\/apercu\/fichier/);
    await expect(page.getByTestId('apercu')).toHaveAttribute('data-categorie', 'pdf');
  } finally {
    await fermer();
  }
});

test('le bloc Suggéré explique chaque valeur et le dialogue de règle s’ouvre à la correction', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/a-traiter');

    // Chaque valeur suggérée porte sa source et sa raison courte (bloc « Pourquoi », replié par défaut).
    await page.getByTestId('pourquoi-resume').click();
    await expect(page.getByTestId('bloc-suggere')).toBeVisible();
    await expect(page.getByTestId('suggestion-type')).toBeVisible();
    await expect(page.getByTestId('suggestion-dossier')).toBeVisible();
    await expect(page.getByTestId('suggestion-etiquettes')).toBeVisible();
    await expect(page.getByTestId('raison-type')).not.toBeEmpty();

    // Le dialogue est fermé tant que rien ne change, puis s’ouvre et reste coché par défaut.
    await expect(page.getByTestId('dialogue-regle')).toBeHidden();
    await page.getByTestId('champ-type').selectOption('Courrier');
    await expect(page.getByTestId('dialogue-regle')).toBeVisible();
    await expect(page.getByTestId('regle-retenir')).toBeChecked();
    await expect(page.getByTestId('regle-condition-emetteur')).toHaveValue(prep.emetteur);
    await expect(page.getByTestId('regle-motif')).not.toHaveValue('');
    await expect(page.getByTestId('regle-resultat')).toContainText('catégorie');
  } finally {
    await fermer();
  }
});

test('l’écran Métadonnées › Règles de classement est accessible', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/metadonnees?onglet=regles-classement');
    await expect(page.getByTestId('ecran-metadonnees')).toBeVisible();
    await expect(page.getByTestId('onglet-regles-classement')).toHaveAttribute('aria-current', 'page');
    await expect(page.getByTestId('regles-classement')).toBeVisible();
    await expect(page.getByTestId('regles-classement-liste')).toBeVisible();
  } finally {
    await fermer();
  }
});

test('le bloc compact de l’accueil renvoie aux mêmes pièces que « À traiter »', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    // L'index de la première pièce est volontairement périmé (« Courrier ») : le `.meta.json` dit
    // « Facture » et c'est lui qui fait foi, pour les DEUX écrans.
    expect(prep.index_divergent).toBe('Courrier');

    await page.goto(`/a-traiter?doc=${prep.ids[0]}`);
    await expect(page.getByTestId('champ-type')).toHaveValue('Facture');
    await expect(page.getByTestId(`file-item-${prep.ids[0]}`)).toContainText('Facture');

    // L'accueil ne porte plus le formulaire de la file : il en montre les cinq premières pièces
    // avec la proposition du dossier (type) et un lien vers la fiche réelle.
    await page.goto('/tableau-de-bord');
    const bloc = page.locator('[data-widget="a-classer"]');
    await expect(bloc).toHaveAttribute('data-widget-charge', '1');
    await expect(bloc.locator('form')).toHaveCount(0);
    const ligne = page.getByTestId(`accueil-document-${prep.ids[0]}`);
    await expect(ligne).toBeVisible();
    await expect(ligne).toContainText('Facture');
    await expect(ligne).toHaveAttribute('href', `/documents/${prep.ids[0]}`);
  } finally {
    await fermer();
  }
});

test('les cases d’exception gardent leur taille et tiennent dans le volet', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto(`/a-traiter?doc=${prep.ids[0]}`);
    const volet = page.locator('.volet-proposition');
    const voletBox = await volet.boundingBox();
    expect(voletBox).not.toBeNull();

    // Le style des champs texte du volet élargissait la case à toute la colonne : le libellé
    // sortait du volet et se lisait en colonne de trois lettres. Une case reste une case.
    for (const [champ, caseId] of [
      ['f-emetteur-inconnu', 'exception-emetteur-inconnu'],
      ['f-sans-date', 'exception-sans-date'],
    ]) {
      const boite = page.getByTestId(caseId);
      await expect(boite).toBeVisible();
      const mesure = await boite.boundingBox();
      expect(mesure).not.toBeNull();
      expect(mesure!.width).toBeLessThanOrEqual(24);
      expect(mesure!.height).toBeLessThanOrEqual(24);

      const libelle = page.locator(`label[for="${champ}"]`);
      await expect(libelle).toContainText('exception tracée au journal');
      const libelleBox = await libelle.boundingBox();
      expect(libelleBox).not.toBeNull();
      expect(libelleBox!.x + libelleBox!.width).toBeLessThanOrEqual(voletBox!.x + voletBox!.width + 1);
      expect(libelleBox!.width).toBeGreaterThan(120);
    }
  } finally {
    await fermer();
  }
});

test('valider trois pièces au clavier enseigne l’habitude à la quatrième', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    // Les trois pièces sont dans la file, du plus ancien au plus récent.
    for (const id of prep.ids) {
      await expect(page.getByTestId(`file-item-${id}`)).toBeVisible();
    }

    // Trois validations au clavier, sans souris : Entrée sur chacune, dans l'ordre de la file.
    for (const id of prep.ids) {
      await page.goto(`/a-traiter?doc=${id}`);
      await expect(page.getByTestId(`file-item-${id}`)).toHaveAttribute('aria-current', 'true');
      await page.keyboard.press('Enter');
      // La pièce validée quitte la file (POST suivi du rendu de la suivante).
      await expect(page.getByTestId(`file-item-${id}`)).toHaveCount(0);
    }
    await expect(page.getByTestId('file-a-traiter').locator('a')).toHaveCount(0);

    // La quatrième pièce du même émetteur est classée par l'habitude formée par les choix humains.
    const quatrieme = classerPiece4();
    expect(quatrieme.emetteur).toBe(prep.emetteur);
    expect(quatrieme.source).toBe('habitude');
    expect(quatrieme.type).toBe('Facture');
    expect(quatrieme.valide).toBe(true);
  } finally {
    await fermer();
  }
});

test('« Passer » (→) va au suivant sans rien écrire', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto(`/a-traiter?doc=${prep.ids[0]}`);
    await expect(page.getByTestId(`file-item-${prep.ids[0]}`)).toHaveAttribute('aria-current', 'true');

    await page.keyboard.press('ArrowRight');

    await expect(page).toHaveURL(new RegExp(`doc=${prep.ids[1]}$`));
    // Passer ne valide pas : la première pièce est toujours dans la file, le bilan inchangé.
    await expect(page.getByTestId(`file-item-${prep.ids[0]}`)).toBeVisible();
    await expect(page.getByTestId('bilan-a-controler').locator('.valeur')).toHaveText(String(prep.ids.length));
  } finally {
    await fermer();
  }
});
