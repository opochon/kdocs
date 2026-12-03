import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { controler, ecrans } from '../../tools/ui/mesures.cjs';
import { connecter } from './connexion';

// Contre-epreuves tirees des huit regles d'Olivier : un defaut par regle.
const valide = `<main><section class="card"><h2 class="card-header">Reference</h2><div class="card-body p-3"><form><label class="d-block" for="nom">Nom</label><div class="input-group input-group-sm"><input id="nom" name="nom" class="form-control form-control-sm ged-field-name"><button type="submit" class="btn btn-sm btn-outline-secondary" data-testid="renommer">Renommer</button></div></form><table class="table table-sm"><thead><tr><th class="text-nowrap" title="Nom">Nom</th></tr></thead><tbody><tr><td>Exemple</td></tr></tbody></table><div class="btn-toolbar justify-content-end"><button class="btn btn-sm btn-primary">Enregistrer</button></div></div></section><section class="card"><h2 class="card-header">Suite</h2><div class="card-body p-3">Etat</div></section></main>`;
const mutants = [
  ['R1', (s: string) => s.replace('input-group input-group-sm', 'd-flex gap-3')],
  ['R2', (s: string) => s.replace('<td>Exemple</td>', '<td><button>Modifier</button></td>')],
  ['R3', (s: string) => s.replace('Enregistrer</button>', 'Enregistrer</button><button class="btn btn-sm btn-primary">Publier</button>')],
  ['R4', (s: string) => s.replace('<h2 class="card-header">Reference</h2>', '<h2>Reference</h2>')],
  ['R5', (s: string) => s.replace('title="Nom"', '')],
  ['R6', (s: string) => s.replace('input-group input-group-sm', 'input-group input-group-sm w-100').replace('form-control-sm ged-field-name', 'form-control-sm w-100')],
  ['R7', (s: string) => s.replace('<h2 class="card-header">Suite</h2>', '<h2 class="card-header">Suite</h2><p>Explication sous le titre</p>')],
  ['R8', (s: string) => s.replace('card-body p-3">Etat', 'card-body p-1">Etat')],
] as const;
for (const [rule, mutate] of mutants) test(`contre-epreuve ${rule} : le defaut rend la porte rouge`, async ({ page }) => {
  await page.setContent(valide);
  for (const file of ['vendor/bootstrap/bootstrap.min.css', 'css/ged.css', 'css/bootstrap-ged.css']) {
    await page.addStyleTag({ content: fs.readFileSync(path.resolve('public/assets', file), 'utf8') });
  }
  expect(await controler(page)).toEqual([]);
  await page.locator('main').evaluate((e, html) => { e.outerHTML = html; }, mutate(valide));
  expect((await controler(page)).map((i: {rule: string}) => i.rule)).toContain(rule);
});

for (const [name, route] of ecrans.filter(([, url]) => url && url !== '/connexion')) {
  test(`regles Microsoft : ${name}`, async ({ page }) => {
    await connecter(page);
    const response = await page.goto(route!);
    expect(response?.ok()).toBeTruthy();
    expect(await controler(page)).toEqual([]);
    for (const tab of await page.locator('[data-bs-toggle="tab"],[data-onglets] [role="tab"]').all()) {
      await tab.click();
      expect(await controler(page)).toEqual([]);
    }
  });
}

// Le garde-fou source fait partie du parcours e2e, et donc du harness.
test('garde-fou Bootstrap : aucun style ni controle hors composant', async () => {
  const { spawnSync } = await import('node:child_process');
  const result = spawnSync(process.execPath, ['--preserve-symlinks', '--preserve-symlinks-main', 'tools/ui/garde.mjs'], {cwd:process.cwd(),encoding:'utf8'});
  expect(result.status, result.stdout + result.stderr).toBe(0);
});

// La fiche et la connexion sont aussi des ecrans : aucune exclusion implicite du registre.
test('regles Microsoft : connexion', async ({ page }) => {
  await page.goto('/connexion');
  expect(await controler(page)).toEqual([]);
});
test('regles Microsoft : fiche document', async ({ page }) => {
  await connecter(page);
  await page.goto('/bibliotheque');
  const url = await page.locator('[data-testid="liste-documents"] tbody a').first().getAttribute('href');
  const id = url?.match(/(?:documents\/|doc=)(\d+)/)?.[1];
  expect(id, 'Une piece du corpus est necessaire pour mesurer la fiche').toBeTruthy();
  const response = await page.goto('/documents/' + id);
  expect(response?.ok()).toBeTruthy();
  expect(await controler(page)).toEqual([]);
  for (const tab of await page.locator('[data-onglets] [role="tab"]').all()) {
    await tab.click();
    expect(await controler(page)).toEqual([]);
  }
});
