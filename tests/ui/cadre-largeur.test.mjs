import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { chromium } from '@playwright/test';

test('le redimensionnement du rail conserve la limite de la colonne', async () => {
  const css = ['ged.css', 'fluent-ged.css'].map((n) => readFileSync(new URL('../../public/assets/css/' + n, import.meta.url), 'utf8')).join('\n');
  const b = await chromium.launch();
  try {
    const p = await b.newPage({ viewport: { width: 1600, height: 892 } });
    await p.setContent(`<!doctype html><style>${css}</style><div class="app"><header class="top"></header><nav class="rail"></nav><main class="contenu">Pièce fictive</main></div>`);
    for (const largeur of [200, 240, 300]) {
      const limites = await p.evaluate((valeur) => {
        document.documentElement.style.setProperty('--rail', valeur + 'px');
        return { rail: document.querySelector('.rail').getBoundingClientRect().right, contenu: document.querySelector('main').getBoundingClientRect().left };
      }, largeur);
      assert.equal(limites.rail, limites.contenu, `rail ${largeur}px : aucun recouvrement du contenu`);
    }
  } finally { await b.close(); }
});
