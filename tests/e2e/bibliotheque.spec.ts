import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';
import { connecter } from './connexion';

/**
 * Oracle du lot V2-04 — métadonnées, types, champs personnalisés, vues. Un persona crée SANS AIDE
 * un champ « Échéance » (date) sur le type Contrat, pose sa valeur sur un contrat du fonds, puis
 * enregistre la vue « Contrats à échéance < 90 j ». La bibliothèque montre les vraies vues et les
 * vrais documents du fonds ; une vue est un filtre, jamais un déplacement de fichier.
 *
 * Comme l'oracle « À traiter », le parcours démarre son propre serveur PHP sur son propre fonds
 * d'essai (var/oracles/socle/documents) : la base gedv2_test reste partagée, le fonds non.
 */

const RACINE = process.cwd();
const FONDS = path.join(RACINE, 'var', 'oracles', 'socle', 'documents');

type Preparation = { preparation: string; ids: { essai: number; maintenance: number; facture: number }; dossiers: Record<string, string>; titre_essai: string };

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
  throw new Error('le serveur de l’oracle « Bibliothèque » n’a pas démarré');
}

/** Remise à neuf déterministe : fonds recréé, nomenclature reposée, aucun champ ni vue d’essai. */
function preparer(): Preparation {
  const sortie = execFileSync('php', ['tests/oracles/socle/preparer-bibliotheque.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS },
  }).toString();
  return JSON.parse(sortie) as Preparation;
}

async function pageConnectee(browser: Browser): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  await connecter(page);

  return { page, fermer: () => contexte.close() };
}

/** Date ISO (YYYY-MM-DD) à J+n : le seul calcul du persona, fait comme au clavier. */
function dans(jours: number): string {
  return new Date(Date.now() + jours * 86_400_000).toISOString().slice(0, 10);
}

function surveillerConsole(page: Page): string[] {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  return erreurs;
}

test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  fs.mkdirSync(path.dirname(FONDS), { recursive: true });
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
}, { timeout: 90_000 }); // le verrou de préparation a son budget; les gestes gardent le délai global.

test('la bibliothèque redirige vers Documents, seule bibliothèque, et montre le fonds', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  const erreurs = surveillerConsole(page);
  try {
    // L'ancienne adresse n'est plus un écran : elle répond 302 vers Documents, sans perdre les
    // paramètres utiles (vue, filtre, tri) — le marque-page d'un utilisateur continue d'aboutir.
    const direct = await page.request.get(`${base}/bibliotheque`, { maxRedirects: 0 });
    expect(direct.status(), 'la bibliothèque redirige').toBe(302);
    expect(direct.headers()['location']).toBe('/documents');

    const parametree = await page.request.get(`${base}/bibliotheque?vue=7&type=Contrat&tri=created`, { maxRedirects: 0 });
    expect(parametree.status()).toBe(302);
    const cible = new URL(parametree.headers()['location'] ?? '/documents', base);
    expect(cible.pathname).toBe('/documents');
    expect(cible.searchParams.get('vue')).toBe('7');
    expect(cible.searchParams.get('type')).toBe('Contrat');
    expect(cible.searchParams.get('tri'), 'tri de la vue traduit').toBe('date_asc');

    await page.goto('/bibliotheque');
    await expect(page).toHaveURL(/\/documents$/);
    await expect(page.getByTestId('ecran-documents')).toBeVisible();

    // Le fonds préparé vit dans des sous-dossiers : la recherche de la bibliothèque est transverse,
    // comme dans SharePoint, et ramène les trois pièces quel que soit leur dossier.
    await page.goto('/explorateur?q=Exemple');

    // La base de test est partagée entre parcours : on n'asserte QUE les documents de CE fonds
    // (protocole « À traiter ») — jamais un compte global, que les restes d'un autre parcours fausseraient.
    for (const id of [prep.ids.essai, prep.ids.maintenance, prep.ids.facture]) {
      await expect(page.getByTestId(`explorateur-document-${id}`)).toBeVisible();
    }
    await expect(page.getByTestId('explorateur-liste')).toContainText('Contrat de maintenance CM-2026-04');
    await expect(page.getByTestId('explorateur-liste')).toContainText('Facture AN-5001');

    // Une seule bibliothèque dans le rail : Documents. L'ancienne entrée « Bibliothèque » a disparu,
    // et les vues enregistrées restent visibles (rail + menu « Vues » de la barre de commandes).
    await expect(page.getByTestId('menu-explorateur')).toHaveAttribute('aria-current', 'page');
    await expect(page.getByTestId('menu-bibliotheque')).toHaveCount(0);
    // Les commandes de service vivent dans le menu « … » depuis le lot v5-documents (barre permanente
    // réduite à + Nouveau et Importer) : le comportement des vues reste vérifié, pas l'ancien balisage.
    await page.getByTestId('documents-plus').click();
    await expect(page.getByTestId('documents-vues')).toBeVisible();
    await page.getByTestId('documents-vues').click();
    await expect(page.getByTestId('vues')).toContainText('Tous les documents');

    expect(erreurs, 'aucune erreur console').toEqual([]);
  } finally {
    await fermer();
  }
});

test('un persona crée le champ Échéance et la vue Contrats à échéance < 90 j, sans aide', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  const erreurs = surveillerConsole(page);
  try {
    // 1. L'administrateur crée le champ « Échéance » (nature date) sur le type Contrat.
    // Verdict v5 : les formulaires de la nomenclature restent sur l'écran complet
    // (`?classique=1`), comme le documente BRANCHEMENT.md pour Metadonnees.
    await page.goto('/metadonnees?classique=1');
    // Le formulaire de champ vit dans la boîte de dialogue « Champ » de l'écran complet.
    await page.getByTestId('action-ouvrir-champ').click();
    await expect(page.getByTestId('formulaire-nouveau-champ')).toBeVisible();
    await page.getByTestId('champ-type-doc').selectOption({ label: 'Contrat' });
    await page.getByTestId('champ-nom-champ').fill('Échéance');
    await page.getByTestId('champ-nature').selectOption({ label: 'date' });
    await page.getByTestId('action-ajouter-champ').click();
    await expect(page.getByTestId('champs-contrat')).toContainText('Échéance');

    // 2. La valeur du champ se pose sur le document par le geste serveur EXISTANT
    //    (`POST /documents/champ`, écriture du `.meta.json` voisin). L'écran Documents l'affiche
    //    ensuite dans le volet de détails : le dossier fait foi.
    await page.goto('/explorateur');
    await expect(page.getByTestId('ecran-documents')).toBeVisible();
    const csrf = (await page.locator('[data-documents]').getAttribute('data-csrf')) ?? '';
    const depot = await page.request.post(`${base}/documents/champ`, {
      form: { csrf, doc: String(prep.ids.essai), 'champ[echeance]': dans(45) },
      maxRedirects: 0,
    });
    expect([302, 303], 'le champ est accepté par le formulaire du Socle').toContain(depot.status());

    // 3. Filtres typés : type Contrat, champ Échéance dans moins de 90 jours. Documents les applique
    //    CÔTÉ SERVEUR, exactement comme la bibliothèque historique.
    await page.goto('/explorateur?dossier=2026&recursif=1&type=Contrat&champ_cle=echeance&champ_op=avant_jours&champ_valeur=90');
    await expect(page.getByTestId(`explorateur-document-${prep.ids.essai}`)).toBeVisible();
    await expect(page.getByTestId('explorateur-liste')).not.toContainText('Facture AN-5001',
      'la facture ne satisfait pas le filtre de type');
    await expect(page.getByTestId('explorateur-liste')).not.toContainText('Contrat de maintenance',
      'le contrat sans échéance posée n’est pas retenu par le filtre de champ');

    // 4. Enregistrer cette vue depuis Documents, la nommer comme le persona le ferait.
    await page.getByTestId('documents-plus').click();
    await page.getByTestId('documents-vues').click();
    await page.getByTestId('action-enregistrer-vue').click();
    await page.getByTestId('nom-nouvelle-vue').fill('Contrats à échéance < 90 j');
    await page.getByTestId('action-creer-vue').click();
    await expect(page).toHaveURL(/\/documents\?vue=\d+/);

    // 5. La vue appliquée ne montre QUE les documents qui la satisfont — et aucun fichier n'a bougé.
    await expect(page.getByTestId(`explorateur-document-${prep.ids.essai}`)).toBeVisible();
    await expect(page.getByTestId('explorateur-liste')).not.toContainText('Facture AN-5001');
    await expect(page.getByTestId('explorateur-liste')).not.toContainText('Contrat de maintenance');
    await page.getByTestId('documents-plus').click();
    await page.getByTestId('documents-vues').click();
    await expect(page.getByTestId('vues')).toContainText('Contrats à échéance');

    // La fiche du document retenu s'ouvre dans le volet : le titre vient du `.meta.json` (pas d'un déplacement).
    await page.getByTestId(`explorateur-document-${prep.ids.essai}`).click();
    await expect(page.getByTestId('apercu-fiche-titre')).toContainText('Contrat d’essai');

    expect(erreurs, 'aucune erreur console').toEqual([]);
    await page.screenshot({ path: 'var/captures/bibliotheque-vue-echeance.png', fullPage: false });
  } finally {
    await fermer();
  }
});
