import { test, expect, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';
import { connecter, attendreChargement } from './connexion';

/**
 * Parcours « dc-annuaire » :
 * 1. désigner un dossier de réception dans Dépôt surveillé → il disparaît de Documents et de l'arbre,
 *    et Application rappelle « dossier de réception (masqué) » ; le fichier reste sur le disque ;
 * 2. Application › Sécurité et connexion : la détection préremplit domaine, contrôleur, serveur,
 *    port et base DN ; « Tester la connexion » affiche une cause NOMMÉE (ici le port).
 *
 * Fonds et dossier de sécurité isolés sous var/oracles/dc-annuaire ; base gedv2_test uniquement.
 */

const RACINE = process.cwd();
const ORACLE = path.join(RACINE, 'var', 'oracles', 'dc-annuaire');
const FONDS = path.join(ORACLE, 'documents');
const SECURITE = path.join(ORACLE, 'securite');
const CAPTURES = '/srv/lots/captures-dc';
const ENV = {
  ...process.env,
  DB_NAME: 'gedv2_test',
  APP_ENV: 'test',
  STORAGE_ROOT: FONDS,
  SECURITE_DOSSIER: SECURITE,
  EXIGER_VOLUME_SEPARE: '0',
};

type Preparation = {
  fonds: string;
  securite: string;
  scan_id: number;
  visible_id: number;
  scan_chemin: string;
  visible_chemin: string;
  scan_fichier: string;
  mot_de_passe: string;
};

let serveur: ChildProcess | undefined;
let base = '';
let prep: Preparation;

async function portLibre(): Promise<number> {
  return new Promise((ok, ko) => {
    const s = createServer();
    s.once('error', ko);
    s.listen(0, '127.0.0.1', () => {
      const a = s.address();
      const p = typeof a === 'object' && a ? a.port : 0;
      s.close(() => ok(p));
    });
  });
}

async function attendreServeur(url: string): Promise<void> {
  for (let i = 0; i < 100; i++) {
    try {
      if ((await fetch(`${url}/sante`)).ok) return;
    } catch {
      // le serveur démarre
    }
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error('serveur dc-annuaire indisponible');
}

function capturer(page: Page, nom: string): Promise<Buffer> {
  fs.mkdirSync(CAPTURES, { recursive: true });
  return page.screenshot({ path: path.join(CAPTURES, `annuaire-${nom}.png`), fullPage: false });
}

async function ouvrirSection(page: Page, ancre: string): Promise<void> {
  const details = page.locator(`#${ancre}`);
  await expect(details).toHaveCount(1);
  const ouvert = await details.evaluate((n) => (n as HTMLDetailsElement).open);
  if (!ouvert) await details.locator('summary').first().click();
  await expect(details).toHaveAttribute('open', '');
}

test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], {
    cwd: RACINE, env: ENV, stdio: 'ignore',
  });
  await attendreServeur(base);
  prep = JSON.parse(execFileSync('php', ['tests/e2e/preparer-dc-annuaire.php'], {
    cwd: RACINE, env: ENV,
  }).toString()) as Preparation;
});

test.afterAll(() => {
  serveur?.kill();
  try {
    execFileSync('php', ['tests/e2e/nettoyer-dc-annuaire.php'], { cwd: RACINE, env: ENV });
  } catch {
    // le nettoyage ne doit pas masquer le résultat des parcours
  }
});

test('dossier de réception : désigné dans Dépôt surveillé, masqué dans Documents et l’arbre, cité dans Application', async ({ browser }) => {
  test.setTimeout(90_000);
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  try {
    await connecter(page);

    // Avant désignation, Scans est un dossier ordinaire de Documents, visible dans la liste et l'arbre.
    await page.goto('/documents');
    await expect(page.getByTestId('explorateur-liste')).toBeVisible({ timeout: 15_000 });
    await expect(page.getByTestId('explorateur-liste')).toContainText('Scans');
    await expect(page.getByTestId('explorateur-liste')).toContainText('Visible');
    await expect(page.getByTestId('explorateur-arbre').locator('[data-id="Scans"]')).toBeVisible();
    await page.goto('/documents?dossier=Scans');
    await expect(page.getByTestId('explorateur-liste')).toContainText('Scan masqué annuaire');

    // Dépôt surveillé : déclarer `Scans` comme dossier de réception.
    await page.goto('/depot-fileserver');
    await expect(page.getByTestId('ecran-depot')).toBeVisible({ timeout: 15_000 });
    await page.getByTestId('depot-source-nom').fill('Scans');
    await page.getByTestId('depot-source-chemin').fill('Scans');
    await page.getByTestId('depot-source-reception').check();
    await page.getByTestId('depot-source-enregistrer').click();
    await expect(page).toHaveURL(/\/depot-fileserver\?.*source=/, { timeout: 15_000 });
    await attendreChargement(page);
    await expect(page.getByTestId('depot-source-reception-mention').first()).toBeVisible();
    await expect(page.getByTestId('depot-source-reception-mention').first()).toContainText('dossier de réception (masqué)');
    await capturer(page, 'depot-reception');

    // Documents et arbre : le dossier et sa pièce ont disparu ; la pièce visible et l'original demeurent.
    await page.goto('/documents');
    await expect(page.getByTestId('explorateur-liste')).toBeVisible({ timeout: 15_000 });
    await expect(page.getByTestId('explorateur-liste')).toContainText('Visible');
    await expect(page.getByTestId('explorateur-liste')).not.toContainText('Scans');
    await expect(page.getByTestId('explorateur-arbre').locator('[data-id="Scans"]')).toHaveCount(0);
    await expect(page.getByTestId('explorateur-arbre')).not.toContainText('Scans');
    await page.goto('/documents?dossier=Scans');
    await expect(page.getByTestId('explorateur-liste')).not.toContainText('Scan masqué annuaire');
    await page.goto('/documents?dossier=Visible');
    await expect(page.getByTestId('explorateur-liste')).toContainText('Pièce visible annuaire');
    expect(fs.existsSync(prep.scan_fichier), 'l’original n’est ni déplacé ni supprimé').toBe(true);
    await page.goto('/documents');
    await expect(page.getByTestId('explorateur-liste')).toBeVisible();
    await capturer(page, 'documents-reception-masquee');

    // Application › Stockage : mention administrateur du dossier de réception (masqué).
    await page.goto('/application');
    await expect(page.getByTestId('ecran-application')).toBeVisible({ timeout: 15_000 });
    await ouvrirSection(page, 's-3');
    const carte = page.getByTestId('application-dossiers-reception');
    await expect(carte).toBeVisible();
    await expect(carte).toContainText('Scans');
    await expect(carte).toContainText('dossier de réception (masqué)');
    await capturer(page, 'application-reception');
  } finally {
    await contexte.close();
  }
});

test('Annuaire : la détection préremplit l’écran et le test de connexion nomme la cause', async ({ browser }) => {
  test.setTimeout(90_000);
  const contexte = await browser.newContext({ baseURL: base, viewport: { width: 1440, height: 900 }, locale: 'fr-CH' });
  const page = await contexte.newPage();
  try {
    await connecter(page);
    await page.goto('/application');
    await expect(page.getByTestId('ecran-application')).toBeVisible({ timeout: 15_000 });
    await ouvrirSection(page, 's-6');
    await expect(page.getByTestId('application-annuaire')).toBeVisible();

    // Détection mémorisée : message nommé + champs préremplis (domaine, contrôleur, serveur, port, base DN).
    await expect(page.getByTestId('annuaire-detection-message')).toContainText('Détection réussie');
    await expect(page.getByTestId('annuaire-domaine-champ')).toHaveValue('exemple.lan');
    await expect(page.getByTestId('annuaire-controleurs')).toHaveValue('dc1.exemple.lan');
    await expect(page.getByTestId('annuaire-serveur')).toHaveValue('ldaps://dc1.exemple.lan:636');
    await expect(page.getByTestId('annuaire-port')).toHaveValue('636');
    await expect(page.getByTestId('annuaire-base-dn')).toHaveValue('DC=EXEMPLE,DC=LAN');
    await expect(page.getByTestId('annuaire-tls')).toHaveValue('ldaps');
    await page.getByTestId('annuaire-domaine-champ').scrollIntoViewIfNeeded();
    await capturer(page, 'detection-prefill');

    // Test de connexion réel : le port 1 est fermé, le message doit nommer « port » (jamais un 500 muet).
    await page.getByTestId('annuaire-serveur').fill('ldaps://127.0.0.1:1');
    await page.getByTestId('annuaire-compte-service').fill('svc-ged@exemple.lan');
    await page.getByTestId('annuaire-secret').fill('MotDePasse-E2E-2026!');
    await page.getByTestId('annuaire-tester').click({ timeout: 15_000 });
    await expect(page).toHaveURL(/\/application\?test_ok=0/, { timeout: 20_000 });
    await attendreChargement(page);
    await ouvrirSection(page, 's-6');
    const resultat = page.getByTestId('annuaire-test-message');
    await expect(resultat).toBeVisible();
    await expect(resultat).toContainText('Échec port');
    await expect(page.getByTestId('annuaire-secret')).toHaveValue('');
    await expect(page.getByTestId('annuaire-secret')).toHaveAttribute('placeholder', /À saisir/);
    await page.getByTestId('annuaire-test-resultat').scrollIntoViewIfNeeded();
    await capturer(page, 'test-echec-port');
  } finally {
    await contexte.close();
  }
});
