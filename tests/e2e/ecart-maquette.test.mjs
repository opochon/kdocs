import { test } from 'node:test';
import assert from 'node:assert/strict';
import { comparerZone } from '../../tools/ui/ecart-maquette.mjs';

const image = (f) => ({ width: 240, height: 160, gris: Float32Array.from({ length: 240 * 160 }, (_, i) => f(i % 240, Math.floor(i / 240))) });
test('identité et suppression de contenu : la mesure sait rougir', () => {
  const rail = image((x, y) => x > 16 && x < 180 && y % 36 < 12 ? 36 : 250);
  assert.equal(comparerZone(rail, rail, [0, 0, 240, 160]).score, 100);
  assert.ok(comparerZone(rail, image(() => 250), [0, 0, 240, 160]).score < 85);
});
test('contraste inversé et décalage du rail refusés', () => {
  const a = image((x, y) => (x + y) % 32 < 16 ? 20 : 240);
  const b = image((x, y) => (x + y + 16) % 32 < 16 ? 20 : 240);
  assert.equal(comparerZone(a, b, [0, 0, 240, 160]).score, 0);
});
test('dimensions ou zones invalides échouent au lieu de rendre un vert vide', () => {
  const a = image(() => 250);
  assert.throws(() => comparerZone(a, { ...a, width: 1600 }, [0, 0, 240, 160]));
  assert.throws(() => comparerZone(a, a, [240, 0, 10, 10]));
});
