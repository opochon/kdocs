import { readFileSync } from 'node:fs';

const html = readFileSync('var/ui/atraiter.html', 'utf8');
const css = readFileSync('public/assets/css/kg.css', 'utf8');
const used = new Set();
for (const m of html.matchAll(/class="([^"]*)"/g)) {
  for (const c of m[1].split(/\s+/)) if (c.startsWith('kg-')) used.add(c);
}
const defined = new Set();
for (const m of css.matchAll(/\.(kg-[a-zA-Z0-9._-]+)/g)) defined.add(m[1]);
const missing = [...used].filter((c) => !defined.has(c)).sort();
console.log(missing.length);
console.log(missing.join('\n'));
