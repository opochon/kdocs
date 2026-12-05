import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium } from '@playwright/test';

test('une URL ouvre une ligne et un onglet sans déclencher une mutation', async () => {
  const code = readFileSync(new URL('../../public/assets/js/ui/etat-url.js', import.meta.url), 'utf8');
  const b = await chromium.launch();
  try {
    const p = await b.newPage();
    await p.route('http://etat.test/**', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body: `
      <div data-liste-volet><table><tr data-ligne="42"><td>Pièce fictive</td></tr></table></div>
      <div role="tablist"><button role="tab" aria-selected="true">Aperçu</button><button role="tab" aria-selected="false">Propriétés</button></div>
      <script>document.querySelector('tr').onclick=e=>e.currentTarget.setAttribute('aria-selected','true');
      document.querySelectorAll('[role=tab]').forEach(b=>b.onclick=()=>{document.querySelectorAll('[role=tab]').forEach(t=>t.setAttribute('aria-selected',String(t===b)))})</script>` }));
    await p.goto('http://etat.test/?ligne=42&onglet=Propri%C3%A9t%C3%A9s');
    await p.addScriptTag({ content: code });
    await p.waitForFunction(() => document.querySelector('tr').getAttribute('aria-selected') === 'true');
    assert.equal(await p.getByRole('tab', { name: 'Propriétés' }).getAttribute('aria-selected'), 'true');
    assert.equal(await p.locator('input:checked').count(), 0);
  } finally { await b.close(); }
});

test('un onglet déjà rendu par le serveur conserve son URL native', async () => {
  const code = readFileSync(new URL('../../public/assets/js/ui/etat-url.js', import.meta.url), 'utf8');
  const b = await chromium.launch();
  try {
    const p = await b.newPage();
    await p.route('http://etat.test/**', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body:
      '<a role="tab" aria-selected="true" href="?onglet=avec-moi">Avec moi (6)</a>' }));
    await p.goto('http://etat.test/?onglet=avec-moi');
    await p.addScriptTag({ content: code });
    assert.equal(await p.evaluate(() => document.documentElement.dataset.etatUrlErreur), undefined);
    assert.equal(p.url(), 'http://etat.test/?onglet=avec-moi');
  } finally { await b.close(); }
});

test('la sélection explicite de deux pièces rejoue les cases sans mutation', async () => {
  const code = readFileSync(new URL('../../public/assets/js/ui/etat-url.js', import.meta.url), 'utf8');
  const b = await chromium.launch();
  try {
    const p = await b.newPage();
    await p.route('http://etat.test/**', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body:
      '<input type="checkbox" data-selection value="37"><input type="checkbox" data-selection value="38"><input type="checkbox" data-selection value="39">' }));
    await p.goto('http://etat.test/?coches=37%2C38');
    await p.addScriptTag({ content: code });
    assert.deepEqual(await p.locator('input:checked').evaluateAll((cases) => cases.map((c) => c.value)), ['37', '38']);
  } finally { await b.close(); }
});
