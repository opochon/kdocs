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
