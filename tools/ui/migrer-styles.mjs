#!/usr/bin/env node
/**
 * Migration one-shot des gabarits maquette vers kg.css.
 *
 * - retire les blocs <style> embarqués (leurs règles sont désormais dans kg.css) ;
 * - remplace chaque attribut style="…" STATIQUE par des classes utilitaires
 *   définies dans la section balisée de kg.css ;
 * - signale les attributs style dynamiques (Twig) qui restent à porter à la main.
 *
 * Usage : node tools/ui/migrer-styles.mjs [--ecrire]
 * Sans --ecrire : rapport seulement.
 */
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const racine = process.cwd();
const dossiers = ['templates/maquette/pages', 'templates/maquette/composants', 'templates/maquette/partiels'];
const ecrire = process.argv.includes('--ecrire');

// Couleur figée → jeton. Toute couleur des maquettes validées est ici, une seule fois.
const COULEURS = {
  '#fff': 'var(--kg-surface)',
  '#ffffff': 'var(--kg-surface)',
  '#fafafa': 'var(--kg-surface-2)',
  '#f5f5f5': 'var(--kg-surface-3)',
  '#f0f0f0': 'var(--kg-surface-4)',
  '#eee': 'var(--kg-surface-5)',
  '#f2f2f2': 'var(--kg-surface-6)',
  '#fdfdfd': 'var(--kg-surface-7)',
  '#ebebeb': 'var(--kg-surface-active)',
  '#242424': 'var(--kg-text)',
  '#222': 'var(--kg-text-strong)',
  '#616161': 'var(--kg-text-2)',
  '#707070': 'var(--kg-text-3)',
  '#555': 'var(--kg-text-4)',
  '#999': 'var(--kg-text-muted)',
  '#bdbdbd': 'var(--kg-text-disabled)',
  '#e0e0e0': 'var(--kg-border)',
  '#d1d1d1': 'var(--kg-border-strong)',
  '#f0f0f0': 'var(--kg-surface-4)',
  '#0f6cbd': 'var(--kg-accent)',
  '#115ea3': 'var(--kg-accent-hover)',
  '#1a3d8f': 'var(--kg-accent-deep)',
  '#ebf3fc': 'var(--kg-accent-soft)',
  '#c7e0f4': 'var(--kg-accent-soft-2)',
  '#0e700e': 'var(--kg-success)',
  '#f1faf1': 'var(--kg-success-soft)',
  '#e7f4e4': 'var(--kg-success-soft-2)',
  '#9fd89f': 'var(--kg-border-success)',
  '#b10e1c': 'var(--kg-danger)',
  '#c4314b': 'var(--kg-danger-2)',
  '#fdf3f4': 'var(--kg-danger-soft)',
  '#fde7e9': 'var(--kg-danger-soft-2)',
  '#f1bbbc': 'var(--kg-border-error)',
  '#e0a800': 'var(--kg-warn)',
  '#835b00': 'var(--kg-warn-text)',
  '#bc4b09': 'var(--kg-warn-text-2)',
  '#fff4ce': 'var(--kg-warn-soft)',
  '#fffbea': 'var(--kg-warn-soft-2)',
  '#ffc83d': 'var(--kg-folder)',
  '#f2d27a': 'var(--kg-folder-2)',
  '#038387': 'var(--kg-teal)',
  '#8764b8': 'var(--kg-purple)',
  '#ca5010': 'var(--kg-orange)',
  '#424242': 'var(--kg-text-2)',
  '#8a8886': 'var(--kg-text-2)',
  '#000': 'var(--kg-text-strong)',
  '#ddd': 'var(--kg-border)',
};
const COULEURS_RGBA = {
  'rgba(255,255,255,.16)': 'var(--kg-header-button)',
  'rgba(255,255,255,.24)': 'var(--kg-header-button-hover)',
  'rgba(0,0,0,.12)': 'var(--kg-shadow-pop)',
  'rgba(0,0,0,.16)': 'var(--kg-shadow-menu)',
  'rgba(0,0,0,.2)': 'var(--kg-shadow)',
  'rgba(0,0,0,.25)': 'var(--kg-shadow)',
};

// Abréviations lisibles pour les noms de classes utilitaires.
const ABREVIATIONS = {
  display: 'd', flex: 'flex', 'flex-direction': 'dir', 'flex-wrap': 'wrap',
  'flex-grow': 'grow', 'flex-shrink': 'shrink', 'flex-basis': 'basis',
  'align-items': 'items', 'align-self': 'self', 'justify-content': 'justify',
  gap: 'gap', 'row-gap': 'gap-y', 'column-gap': 'gap-x',
  padding: 'p', 'padding-top': 'pt', 'padding-right': 'pr', 'padding-bottom': 'pb', 'padding-left': 'pl',
  margin: 'm', 'margin-top': 'mt', 'margin-right': 'mr', 'margin-bottom': 'mb', 'margin-left': 'ml',
  'font-size': 'fs', 'font-weight': 'fw', 'font-family': 'font', font: 'font',
  'line-height': 'lh', 'text-align': 'text', 'text-decoration': 'deco', 'text-overflow': 'ellipsis',
  'white-space': 'ws', color: 'c', background: 'bg', 'background-color': 'bg',
  border: 'border', 'border-top': 'border-t', 'border-right': 'border-r', 'border-bottom': 'border-b',
  'border-left': 'border-l', 'border-color': 'border-c', 'border-radius': 'r',
  'border-bottom-color': 'border-bc', 'border-top-color': 'border-tc',
  'border-left-color': 'border-lc', 'border-right-color': 'border-rc',
  width: 'w', 'min-width': 'minw', 'max-width': 'maxw',
  height: 'h', 'min-height': 'minh', 'max-height': 'maxh',
  overflow: 'overflow', 'overflow-x': 'overflow-x', 'overflow-y': 'overflow-y',
  position: 'pos', top: 'top', right: 'right', bottom: 'bottom', left: 'left',
  'box-sizing': 'box', 'box-shadow': 'shadow', opacity: 'op', 'z-index': 'z',
  'grid-template-columns': 'cols', 'grid-template-rows': 'rows', 'grid-column': 'col',
  'grid-row': 'row', 'place-items': 'place', 'aspect-ratio': 'ratio',
  transform: 'tf', 'object-fit': 'fit', 'list-style': 'list', cursor: 'cursor',
  'border-collapse': 'collapse', 'table-layout': 'table', 'vertical-align': 'va',
};

function slug(valeur) {
  return valeur
    .toLowerCase()
    .replace(/\s+/g, '-')
    .replace(/%/g, 'p')
    .replace(/[^a-z0-9._-]+/g, '-')
    .replace(/-+/g, '-')
    .replace(/^-|-$/g, '')
    .slice(0, 48) || 'x';
}

function jetoniser(declaration) {
  let sortie = declaration;
  for (const [couleur, jeton] of Object.entries(COULEURS_RGBA)) {
    sortie = sortie.split(couleur).join(jeton);
  }
  sortie = sortie.replace(/#[0-9a-fA-F]{3,8}\b/g, (c) => COULEURS[c.toLowerCase()] ?? c);
  return sortie;
}

// Priorité de définition : les raccourcis avant les propriétés longues, pour que la cascade
// reproduise l'ordre de l'attribut style d'origine.
const PRIORITE = [
  'font', 'background', 'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
  'margin', 'padding', 'flex', 'grid-template-columns', 'grid-template-rows', 'overflow',
  'box-shadow', 'text-decoration',
];
function rang(propriete) {
  const i = PRIORITE.indexOf(propriete);
  return i === -1 ? PRIORITE.length : i;
}

const utilitaires = new Map(); // classe → { declaration, propriete }
let statiques = 0;
let dynamiques = [];
let blocsStyle = 0;

for (const dossier of dossiers) {
  for (const fichier of readdirSync(join(racine, dossier))) {
    const chemin = join(racine, dossier, fichier);
    if (!fichier.endsWith('.twig')) continue;
    let source = readFileSync(chemin, 'utf8');
    const avant = source;

    source = source.replace(/<style>[\s\S]*?<\/style>/g, () => { blocsStyle += 1; return ''; });

    source = source.replace(/style="([^"]*)"/g, (tout, valeur, position) => {
      if (valeur.includes('{{') || valeur.includes('{%')) {
        dynamiques.push({ fichier: join(dossier, fichier), valeur });
        return tout;
      }
      statiques += 1;
      // Dernière déclaration gagnante par propriété (sémantique inline).
      const parProp = new Map();
      for (const morceau of valeur.split(';')) {
        const d = morceau.trim();
        if (!d) continue;
        const i = d.indexOf(':');
        if (i <= 0) continue;
        const prop = d.slice(0, i).trim();
        parProp.set(prop, jetoniser(d));
      }
      const classes = [];
      for (const [prop, declaration] of parProp) {
        const classe = 'kg-' + (ABREVIATIONS[prop] ?? slug(prop)) + '-' + slug(declaration.slice(declaration.indexOf(':') + 1));
        utilitaires.set(classe, { declaration, propriete: prop });
        classes.push(classe);
      }
      return `class="${classes.join(' ')}"`;
    });

    // Fusionne class="…" class="…" produits sur un même tag (style et class d'origine).
    source = source.replace(/<([a-zA-Z][\w:-]*)([^>]*?)\bclass="([^"]*)"([^>]*?)\bclass="([^"]*)"([^>]*)>/g,
      '<$1$2class="$3 $5"$4$6>');

    if (ecrire && source !== avant) writeFileSync(chemin, source, 'utf8');
  }
}

const regles = [...utilitaires.entries()]
  .sort((a, b) => rang(a[1].propriete) - rang(b[1].propriete) || a[0].localeCompare(b[0]))
  .map(([classe, { declaration }]) => `.${classe}{${declaration}}`)
  .join('\n');

console.log(`attributs statiques convertis : ${statiques}`);
console.log(`blocs <style> retirés : ${blocsStyle}`);
console.log(`classes utilitaires : ${utilitaires.size}`);
console.log(`attributs dynamiques restants : ${dynamiques.length}`);
for (const d of dynamiques) console.log(`  DYNAMIQUE ${d.fichier} : style="${d.valeur}"`);

const kg = readFileSync(join(racine, 'public/assets/css/kg.css'), 'utf8');
const bloc = `/* @utilitaires-debut */\n${regles}\n/* @utilitaires-fin */`;
const sortie = kg.replace(/\/\* @utilitaires-debut \*\/[\s\S]*?\/\* @utilitaires-fin \*\//, bloc);
if (ecrire && sortie !== kg) writeFileSync(join(racine, 'public/assets/css/kg.css'), sortie, 'utf8');
