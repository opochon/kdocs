import { test, expect } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Porte de non-régression du rail (lot v4-perf-2), sur la base de TEST peuplée de 130 documents.
 *
 * Un écran du rail qui dépasse est un échec :
 *   - réponse serveur > 250 ms ;
 *   - chargement complet > 800 ms ;
 *   - /documents : premier affichage utile (arbre + première page de liste) > 400 ms à froid ;
 *   - chaque widget du tableau de bord > 150 ms de service PROPRE (relu seul, hors file du serveur) ;
 *   - des départs de widgets espacés de plus de 100 ms (ils ne partent plus ensemble).
 *
 * La mesure est faite par `tools/perf/mesurer-pages.mjs` dans un navigateur NEUF (cache vide) et sur
 * un serveur DÉDIÉ (fonds `var/perf/documents`, OPcache actif). Aucune donnée réelle.
 */

const RACINE = process.cwd();
const FONDS = 'var/perf/documents';
const ENV = {
  ...process.env,
  DB_NAME: 'gedv2_test',
  APP_ENV: 'test',
  STORAGE_ROOT: FONDS,
};
const PHP_SERVEUR = [
  '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=1',
  '-d', 'opcache.revalidate_freq=0', '-d', 'opcache.memory_consumption=128', '-d', 'opcache.max_accelerated_files=20000',
];

let serveur: ChildProcess | undefined;
let base = '';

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
  throw new Error('le serveur de la porte « rail » n’a pas démarré');
}

test.describe.configure({ mode: 'serial', timeout: 180_000 });

test.beforeAll(async () => {
  fs.mkdirSync(path.join(RACINE, 'var', 'perf'), { recursive: true });
  // Fonds synthétique de 130 documents et index en bloc (le dossier fait foi, sans identifiant dans
  // les `.meta.json` : c'est l'état laissé par l'ingestion).
  execFileSync('php', ['tools/perf/peupler.php', '--documents=130'], { cwd: RACINE, env: ENV, stdio: 'ignore' });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', [...PHP_SERVEUR, '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'],
    { cwd: RACINE, env: ENV, stdio: 'ignore' });
  await attendreSante(base);
});

test.afterAll(() => {
  serveur?.kill();
  // La base de test reste propre pour les parcours suivants (même verrou que PHPUnit).
  try {
    execFileSync('php', ['tools/perf/peupler.php', '--nettoyer'], { cwd: RACINE, env: ENV, stdio: 'ignore' });
  } catch {
    // L'hygiène de la base ne doit pas masquer le verdict de la porte.
  }
});

test('le rail tient ses budgets : serveur 250 ms, complet 800 ms, premier affichage 400 ms', async ({ request }) => {
  const rapportFichier = path.join(RACINE, 'var', 'perf', 'rail.json');
  let sortie = '';
  try {
    sortie = execFileSync('node', [
      'tools/perf/mesurer-pages.mjs',
      '--base', base,
      '--ecrans', '/workflows,/tableau-de-bord,/documents',
      '--verifier',
      '--sortie', rapportFichier,
    ], { cwd: RACINE, env: { ...ENV, MSYS_NO_PATHCONV: '1' }, encoding: 'utf8' }).toString();
  } catch (erreur) {
    const echec = erreur as { stdout?: Buffer | string; stderr?: Buffer | string };
    throw new Error(`budget du rail dépassé :\n${String(echec.stdout ?? sortie)}\n${String(echec.stderr ?? '')}`);
  }

  const rapport = JSON.parse(sortie) as {
    total_ecarts: number;
    ecarts: string[];
    ecrans: Record<string, { serveur_ms: number; complet_ms: number; premier_affichage_ms?: number; assets_total: number; assets_empreintes: number; widgets_ecart_depart_ms: number; widgets_pages: number; widgets: { nom: string; serveur_ms: number; service_ms: number; statut: number; depart_ms: number }[] }>;
  };
  expect(rapport.total_ecarts, `écarts : ${rapport.ecarts.join(' | ')}`).toBe(0);
  for (const ecran of ['/workflows', '/tableau-de-bord', '/documents']) {
    const mesure = rapport.ecrans[ecran];
    expect(mesure, `mesure présente pour ${ecran}`).toBeTruthy();
    expect(mesure.serveur_ms, `${ecran} : serveur < 250 ms`).toBeLessThan(250);
    expect(mesure.complet_ms, `${ecran} : complet < 800 ms`).toBeLessThan(800);
    test.info().annotations.push({
      type: 'budget',
      description: `${ecran} : serveur ${mesure.serveur_ms} ms, complet ${mesure.complet_ms} ms`
        + (mesure.premier_affichage_ms !== undefined ? `, premier affichage ${mesure.premier_affichage_ms} ms` : ''),
    });
  }
  expect(rapport.ecrans['/documents'].premier_affichage_ms, '/documents : premier affichage < 400 ms').toBeLessThan(400);
  const tableauDeBord = rapport.ecrans['/tableau-de-bord'];
  // Deux contrats valides depuis le rebase : soit les widgets sont demandés séparément (v4-perf-2),
  // soit ils sont peints par la page avec son JSON initial (v3-perf). Dans le second cas, le budget
  // serveur de la page couvre leur rendu ; on vérifie qu'ils sont bien TOUS posés dans la grille.
  if (tableauDeBord.widgets.length === 0) {
    expect(tableauDeBord.widgets_pages, 'les widgets du tableau de bord sont peints par la page')
      .toBeGreaterThanOrEqual(4);
  } else {
    for (const widget of tableauDeBord.widgets) {
      expect(widget.statut, `${widget.nom} : statut 200`).toBe(200);
      expect(widget.service_ms, `${widget.nom} : service < 150 ms`).toBeLessThan(150);
      test.info().annotations.push({ type: 'widget', description: `${widget.nom} : service ${widget.service_ms} ms, départ ${widget.depart_ms} ms` });
    }
    expect(tableauDeBord.widgets_ecart_depart_ms, 'widgets : départs groupés < 100 ms (parallèles)').toBeLessThan(100);
  }

  // Ressources statiques : l'URL porte son empreinte et le serveur autorise le cache long ; une
  // ressource non versionnée (module ES importé) reste revalidée, jamais figée par un déploiement.
  for (const ecran of ['/workflows', '/tableau-de-bord', '/documents']) {
    const mesure = rapport.ecrans[ecran];
    expect(mesure.assets_empreintes, `${ecran} : au moins une ressource statique empreintée`).toBeGreaterThan(0);
    expect(mesure.assets_empreintes, `${ecran} : le socle d’assets du layout est empreinté`).toBeGreaterThanOrEqual(5);
  }
  // L'empreinte réelle est celle rendue par la page : on vérifie le contrat bout en bout, pas un
  // `?v=` inventé. Un paramètre forgé ne doit jamais ouvrir le cache long (v3-perf, passes 2 et 4).
  // Cadre unique : la feuille servie est `kg.css` (ged.css, bootstrap et les feuilles des 36 écrans
  // classiques ont été retirées avec l'ancien moteur). Le contrat vérifié ne change pas : la page
  // rend l'empreinte du CONTENU, le serveur n'ouvre le cache immuable que pour cette empreinte.
  const page = await request.get(`${base}/connexion`);
  const html = await page.text();
  const version = /\/assets\/css\/kg\.css\?v=([0-9a-f]{12})/.exec(html)?.[1];
  expect(version, 'la page rend l’empreinte réelle de kg.css').toBeTruthy();
  const versionnee = await request.get(`${base}/assets/css/kg.css?v=${String(version)}`);
  expect(versionnee.headers()['cache-control'] ?? '').toContain('max-age=31536000');
  const forgee = await request.get(`${base}/assets/css/kg.css?v=123`);
  expect(forgee.headers()['cache-control'] ?? '').not.toContain('max-age=31536000');
  const brute = await request.get(`${base}/assets/js/ged.js`);
  expect(brute.headers()['cache-control'] ?? '').toContain('no-cache');
});
