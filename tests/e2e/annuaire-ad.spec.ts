import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

/**
 * Authentification Active Directory de production — parcours navigateur.
 *
 * Serveur PHP dédié, base gedv2_test, dossier de sécurité temporaire : aucun annuaire réel n'est
 * contacté. `ANNUAIRE_SIMULATION` n'est lu que sous APP_ENV=test (voir ClientLdapSimule) et décrit
 * un domaine fictif GEDTEST.LAN. Deux moments :
 *   1. connexion AD simulée normale (compte miroir + groupes synchronisés) ;
 *   2. annuaire devenu injoignable : la sonde SSO signale le mode secours, puis l'utilisateur déjà
 *      connu se connecte par le vérificateur local argon2id et voit le bandeau
 *      « Annuaire indisponible, connexion en mode secours ».
 * Un en-tête REMOTE_USER forgé n'ouvre aucune session.
 */

const RACINE = process.cwd();
let dossier = '';
let audit = '';
let simulation = '';
let serveur: ChildProcess | undefined;
let base = '';

function envServeur(): NodeJS.ProcessEnv {
  return {
    ...process.env,
    DB_NAME: 'gedv2_test',
    APP_ENV: 'test',
    STORAGE_ROOT: 'tests/corpus/apercu/documents',
    SECURITE_DOSSIER: audit,
    ANNUAIRE_SIMULATION: simulation,
    EXIGER_VOLUME_SEPARE: '0',
    ANNUAIRE_CLE: Buffer.alloc(32, 'a').toString('base64'),
  };
}

function ecrireSimulation(injoignable: boolean): void {
  const donnees = {
    injoignable,
    service: { compte: 'svc-ged@GEDTEST.LAN', secret: 'Svc-Ged-2026!' },
    utilisateurs: {
      alice: {
        mdp: 'Alice-2026!',
        dn: 'CN=alice,CN=Users,DC=GEDTEST,DC=LAN',
        sam: 'alice',
        uac: 512,
        groupes: ['GG-GED-Comptabilite', 'GG-GED-Direction'],
      },
      carol: {
        mdp: 'Carol-2026!',
        dn: 'CN=carol,CN=Users,DC=GEDTEST,DC=LAN',
        sam: 'carol',
        uac: 514,
        groupes: [],
      },
    },
  };
  fs.writeFileSync(simulation, JSON.stringify(donnees));
}

async function portLibre(): Promise<number> {
  return new Promise((ok, ko) => {
    const sonde = createServer();
    sonde.once('error', ko);
    sonde.listen(0, '127.0.0.1', () => {
      const adresse = sonde.address();
      const port = typeof adresse === 'object' && adresse ? adresse.port : 0;
      sonde.close(() => ok(port));
    });
  });
}

async function attendre(url: string): Promise<void> {
  for (let i = 0; i < 100; i++) {
    try {
      if ((await fetch(url + '/sante')).ok) return;
    } catch { /* serveur en cours d'amorçage */ }
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error('serveur annuaire-ad indisponible');
}

function etatCompte(identifiant: string): { source: string; groupes: Array<{ nom: string; actif: number }> } {
  const code = `
    require 'vendor/autoload.php';
    $config = new Ged\\Config(getcwd());
    $pdo = Ged\\Base::pdo($config);
    $st = $pdo->prepare('SELECT id, source FROM comptes WHERE identifiant = ?');
    $st->execute([$argv[1]]);
    $compte = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $groupes = [];
    if (!empty($compte['id'])) {
      $g = $pdo->prepare('SELECT g.nom, gc.actif FROM securite_groupes g JOIN securite_groupes_comptes gc ON gc.groupe_id = g.id WHERE gc.compte_id = ? ORDER BY g.nom');
      $g->execute([(int) $compte['id']]);
      $groupes = $g->fetchAll(PDO::FETCH_ASSOC);
    }
    echo json_encode(['source' => (string) ($compte['source'] ?? ''), 'groupes' => $groupes]);
  `;
  const sortie = execFileSync('php', ['-r', code, identifiant], {
    cwd: RACINE,
    env: { ...envServeur(), GED_VERROU_SUITE_TENU: '1' },
  }).toString();
  return JSON.parse(sortie) as { source: string; groupes: Array<{ nom: string; actif: number }> };
}

async function nouvellePage(browser: Browser, enTetes: Record<string, string> = {}): Promise<Page> {
  const contexte = await browser.newContext({ baseURL: base, extraHTTPHeaders: enTetes });
  return contexte.newPage();
}

test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  dossier = fs.mkdtempSync(path.join(os.tmpdir(), 'gedv2-annuaire-ad-'));
  audit = path.join(dossier, 'securite');
  fs.mkdirSync(audit, { recursive: true });
  simulation = path.join(dossier, 'annuaire-simulation.json');
  ecrireSimulation(false);
  const env = envServeur();
  execFileSync('php', ['tests/e2e/preparer-annuaire.php'], { cwd: RACINE, env, stdio: 'pipe' });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], {
    cwd: RACINE,
    env,
    stdio: 'ignore',
  });
  await attendre(base);
});

test.afterAll(() => {
  serveur?.kill();
  try {
    execFileSync('php', ['tests/e2e/preparer-annuaire.php', '--nettoyer'], {
      cwd: RACINE,
      env: { ...envServeur(), GED_VERROU_SUITE_TENU: '1' },
      stdio: 'pipe',
    });
  } catch { /* nettoyage best-effort */ }
  if (dossier !== '') fs.rmSync(dossier, { recursive: true, force: true });
});

test('connexion AD simulée : le compte miroir et ses groupes AD sont créés', async ({ browser }) => {
  ecrireSimulation(false);
  const page = await nouvellePage(browser);
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill('alice@GEDTEST.LAN');
  await page.getByTestId('mot-de-passe-connexion').fill('Alice-2026!');
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 15_000 });
  await expect(page.getByTestId('ecran-a-traiter')).toBeVisible({ timeout: 15_000 });

  const etat = etatCompte('alice@gedtest.lan');
  expect(etat.source).toBe('annuaire');
  const actifs = etat.groupes.filter((g) => Number(g.actif) === 1).map((g) => g.nom);
  expect(actifs).toEqual(expect.arrayContaining(['e2e-ad-comptabilite', 'e2e-ad-direction']));
});

test('annuaire injoignable : mode secours affiché et connexion de l’utilisateur déjà connu', async ({ browser }) => {
  ecrireSimulation(true);
  const page = await nouvellePage(browser);
  await page.goto('/connexion');

  await page.getByTestId('identifiant-connexion').fill('alice@GEDTEST.LAN');
  await page.getByTestId('mot-de-passe-connexion').fill('Alice-2026!');
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).toHaveURL(/\/a-traiter\?mode_secours=1$/, { timeout: 15_000 });
  await expect(page.getByTestId('mode-secours')).toBeVisible({ timeout: 15_000 });
  await expect(page.getByTestId('mode-secours')).toContainText('Annuaire indisponible, connexion en mode secours');

  // L'écran de connexion signale aussi l'indisponibilité tant que le dernier échec est récent.
  await page.goto('/connexion');
  await expect(page.getByTestId('connexion-mode-secours')).toBeVisible({ timeout: 15_000 });
  await expect(page.getByTestId('connexion-mode-secours')).toContainText('Annuaire indisponible, connexion en mode secours');

  const actifs = etatCompte('alice@gedtest.lan').groupes
    .filter((g) => Number(g.actif) === 1).map((g) => g.nom);
  expect(actifs).toEqual(expect.arrayContaining(['e2e-ad-comptabilite', 'e2e-ad-direction']));

  // Tout est journalisé sans jamais écrire le mot de passe.
  const journal = fs.readFileSync(path.join(audit, 'audit.ndjson'), 'utf8');
  expect(journal).toContain('"action":"connexion_secours"');
  expect(journal).toContain('"mode_secours":true');
  expect(journal).not.toContain('Alice-2026!');
});

test('un en-tête REMOTE_USER forgé n’authentifie personne', async ({ browser }) => {
  ecrireSimulation(false);
  const page = await nouvellePage(browser, {
    REMOTE_USER: 'alice@GEDTEST.LAN',
    'X-Remote-User': 'alice@GEDTEST.LAN',
  });
  const reponse = await page.request.get('/connexion/sso', {
    headers: { REMOTE_USER: 'alice@GEDTEST.LAN', 'X-Remote-User': 'alice@GEDTEST.LAN' },
    maxRedirects: 0,
  });
  expect(reponse.status()).toBe(204);
  await page.goto('/a-traiter');
  await expect(page).toHaveURL(/\/connexion\?next=%2Fa-traiter$/, { timeout: 15_000 });
  await expect(page.getByTestId('ecran-connexion')).toBeVisible();
  const journal = fs.readFileSync(path.join(audit, 'audit.ndjson'), 'utf8');
  expect(journal).toContain('sans le module GSSAPI');
});
