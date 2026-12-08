import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync, rmSync } from 'node:fs';
import { join, resolve } from 'node:path';
// Le module de mesure est partagé avec l'outil : une seule définition du snapshot et de la clé
// d'action, donc le rapport, l'inventaire et la garde ne peuvent pas diverger.
// eslint-disable-next-line @typescript-eslint/ban-ts-comment
// @ts-ignore module JavaScript partagé, sans types générés
import { ecrans, instantane, actionsSeulementClassiques, indexerJs } from '../../tools/ui/double-ui.mesure.mjs';

/**
 * Garde-cliquet de la DOUBLE UI (lot v5-double-ui-1).
 *
 * L'inventaire `docs/maquette/DOUBLE-UI.json` est la liste GELÉE des actions encore servies
 * seulement par le chemin classique. La garde échoue :
 *   A. si une action classique absente de l'inventaire apparaît (nouvelle couche) ;
 *   B. si une action marquée `portee` est encore servie par le chemin classique ;
 *   C. si l'inventaire d'un écran dépasse son plafond (l'inventaire ne fait que décroître).
 *
 * Aucune suppression, aucune route modifiée : la garde ne fait que lire le DOM rendu.
 */

const RACINE = process.cwd();

function preparer(): Record<string, unknown> {
  const sortie = execFileSync('php', ['tests/e2e/preparer-double-ui.php'], {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test',
      STORAGE_ROOT: 'tests/corpus/apercu/documents' },
    encoding: 'utf8',
  });
  const lignes = sortie.trim().split(/\r?\n/).filter(Boolean);
  return JSON.parse(lignes[lignes.length - 1]) as Record<string, unknown>;
}

test('double UI : aucune action classique hors inventaire, aucune action portée encore classique', async ({ page }) => {
  test.setTimeout(240_000);

  const prep = preparer();
  const inventaire = JSON.parse(readFileSync(resolve(RACINE, 'docs/maquette/DOUBLE-UI.json'), 'utf8'));
  const indexJs = indexerJs(RACINE);
  const definitions = ecrans(prep);

  // Les 24 écrans du Registre doivent tous figurer dans l'inventaire, même sans action.
  expect(Object.keys(inventaire.ecrans).sort()).toEqual(definitions.map((d: { ecran: string }) => d.ecran).sort());

  await page.goto('/connexion', { waitUntil: 'load' });
  await page.getByTestId('identifiant-connexion').fill('mesure-ecrans@gedv2.test');
  await page.getByTestId('mot-de-passe-connexion').fill('MotDePasse-Test-2026!');
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await page.waitForURL(/\/a-traiter$/, { timeout: 15_000 });
  await page.waitForLoadState('load');

  const horsInventaire: string[] = [];
  const porteesEncoreClassiques: string[] = [];
  const inventaireElargi: string[] = [];

  for (const definition of definitions) {
    // Une URL classique absente (écran sans commutateur) ne peut rien cacher.
    const lire = async (url: string | null) => {
      if (url === null) return null;
      const reponse = await page.goto(`${url}`, { waitUntil: 'load', timeout: 20_000 });
      await page.waitForLoadState('networkidle').catch(() => {});
      await page.waitForTimeout(100);
      if (reponse && reponse.status() >= 400) {
        throw new Error(`${definition.ecran} : ${url} répond ${reponse.status()}`);
      }
      return page.evaluate(instantane);
    };

    const defaut = await lire(definition.defaut);
    if (defaut === null) throw new Error(`${definition.ecran} : aucune route par défaut`);
    const classique = await lire(definition.classique);

    const fiche = inventaire.ecrans[definition.ecran];
    const actionsInventoriees = new Set<string>((fiche.actions || []).map((a: { cle: string }) => a.cle));
    const actionsPortees = new Set<string>((fiche.actions || [])
      .filter((a: { etat: string }) => a.etat === 'portee')
      .map((a: { cle: string }) => a.cle));

    if (classique === null) continue;

    const cheminsDefaut = ((defaut as { ressources?: string[] }).ressources || [])
      .map((u) => new URL(u, page.url()).pathname.replace(/^\//, ''));
    const indexEcran = indexJs.filter((j: { fichier: string }) =>
      cheminsDefaut.some((c: string) => c.endsWith(j.fichier.replace(/^public\//, ''))));
    const actions = actionsSeulementClassiques(defaut, classique, indexEcran);
    const residuelles = actions.filter((a: { couvert_js: string | null }) => a.couvert_js === null);

    // C. non-croissance : un écran ne peut pas gagner d'actions dans l'inventaire.
    const plafond = Number(fiche.plafond ?? 0);
    if (residuelles.length > plafond) {
      inventaireElargi.push(`${definition.ecran} : ${residuelles.length} action(s) classique(s) > plafond ${plafond}`);
    }

    for (const action of residuelles) {
      // A. toute action classique doit être inventoriée.
      if (!actionsInventoriees.has(action.cle)) {
        horsInventaire.push(`${definition.ecran} :: ${action.cle}`);
      }
      // B. une action marquée portée ne doit plus être servie par le classique.
      if (actionsPortees.has(action.cle)) {
        porteesEncoreClassiques.push(`${definition.ecran} :: ${action.cle}`);
      }
    }
  }

  expect(inventaireElargi, `L'inventaire ne fait que décroître :\n${inventaireElargi.join('\n')}`).toEqual([]);
  expect(horsInventaire, `Actions classiques hors inventaire (nouvelle couche) :\n${horsInventaire.join('\n')}`).toEqual([]);
  expect(porteesEncoreClassiques, `Actions marquées portées mais encore servies par le classique :\n${porteesEncoreClassiques.join('\n')}`).toEqual([]);
});

/**
 * La préparation de ce lot crée des dossiers synthétiques dans le corpus (année, partages, conflit).
 * Ils portent des `.meta.json` avec de petits identifiants ; laissés en place, ils participent à la
 * reconstruction d'index d'un parcours suivant (`explorateur.spec`) et peuvent lui voler l'id 204.
 * On retire donc CES dossiers (artefacts de test, jamais le corpus committé) après la garde.
 */
test.afterAll(() => {
  const corpus = join(RACINE, 'tests/corpus/apercu/documents');
  for (const dossier of ['2026', 'Sans_date', 'Sans date', 'Partages', 'oracle-workflows',
    '.e2e-conflit', '.ged', '.corbeille', '.depot-fileserver']) {
    rmSync(join(corpus, dossier), { recursive: true, force: true });
  }
});
