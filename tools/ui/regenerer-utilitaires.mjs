#!/usr/bin/env node
/**
 * Régénère la section d'utilitaires de kg.css à partir de DEUX sources :
 *  - la révision d'origine des gabarits maquette (avant migration des styles) ;
 *  - les gabarits actuels (styles résiduels, partiels).
 * Les déclarations sont traduites en jetons ; les couleurs restent dans kg.css.
 *
 * Usage : node tools/ui/regenerer-utilitaires.mjs [--rev f6fc4b9c]
 */
import { execFileSync } from 'node:child_process';
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const racine = process.cwd();
const args = process.argv.slice(2);
const rev = args.includes('--rev') ? args[args.indexOf('--rev') + 1] : 'f6fc4b9c';
const dossiers = ['templates/maquette/pages', 'templates/maquette/composants', 'templates/maquette/partiels'];

const COULEURS = {
  '#fff': 'var(--kg-surface)', '#ffffff': 'var(--kg-surface)', '#fafafa': 'var(--kg-surface-2)',
  '#f5f5f5': 'var(--kg-surface-3)', '#f0f0f0': 'var(--kg-surface-4)', '#eee': 'var(--kg-surface-5)',
  '#f2f2f2': 'var(--kg-surface-6)', '#fdfdfd': 'var(--kg-surface-7)', '#ebebeb': 'var(--kg-surface-active)',
  '#242424': 'var(--kg-text)', '#222': 'var(--kg-text-strong)', '#616161': 'var(--kg-text-2)',
  '#707070': 'var(--kg-text-3)', '#555': 'var(--kg-text-4)', '#999': 'var(--kg-text-muted)',
  '#bdbdbd': 'var(--kg-text-disabled)', '#e0e0e0': 'var(--kg-border)', '#d1d1d1': 'var(--kg-border-strong)',
  '#0f6cbd': 'var(--kg-accent)', '#115ea3': 'var(--kg-accent-hover)', '#1a3d8f': 'var(--kg-accent-deep)',
  '#ebf3fc': 'var(--kg-accent-soft)', '#c7e0f4': 'var(--kg-accent-soft-2)', '#0e700e': 'var(--kg-success)',
  '#f1faf1': 'var(--kg-success-soft)', '#e7f4e4': 'var(--kg-success-soft-2)', '#9fd89f': 'var(--kg-border-success)',
  '#b10e1c': 'var(--kg-danger)', '#c4314b': 'var(--kg-danger-2)', '#fdf3f4': 'var(--kg-danger-soft)',
  '#fde7e9': 'var(--kg-danger-soft-2)', '#f1bbbc': 'var(--kg-border-error)', '#e0a800': 'var(--kg-warn)',
  '#835b00': 'var(--kg-warn-text)', '#bc4b09': 'var(--kg-warn-text-2)', '#fff4ce': 'var(--kg-warn-soft)',
  '#fffbea': 'var(--kg-warn-soft-2)', '#ffc83d': 'var(--kg-folder)', '#f2d27a': 'var(--kg-folder-2)',
  '#038387': 'var(--kg-teal)', '#8764b8': 'var(--kg-purple)', '#ca5010': 'var(--kg-orange)',
  '#424242': 'var(--kg-text-2)', '#8a8886': 'var(--kg-text-2)', '#000': 'var(--kg-text-strong)',
  '#ddd': 'var(--kg-border)',
};
const RGBA = {
  'rgba(255,255,255,.16)': 'var(--kg-header-button)', 'rgba(255,255,255,.24)': 'var(--kg-header-button-hover)',
  'rgba(0,0,0,.12)': 'var(--kg-shadow-pop)', 'rgba(0,0,0,.16)': 'var(--kg-shadow-menu)',
  'rgba(0,0,0,.18)': 'var(--kg-shadow)', 'rgba(0,0,0,.2)': 'var(--kg-shadow)', 'rgba(0,0,0,.25)': 'var(--kg-shadow)',
  'rgba(0,0,0,.35)': 'var(--kg-overlay)',
};
const ABREVIATIONS = {
  display: 'd', flex: 'flex', 'flex-direction': 'dir', 'flex-wrap': 'wrap', 'flex-grow': 'grow',
  'flex-shrink': 'shrink', 'flex-basis': 'basis', 'align-items': 'items', 'align-self': 'self',
  'justify-content': 'justify', gap: 'gap', 'row-gap': 'gap-y', 'column-gap': 'gap-x',
  padding: 'p', 'padding-top': 'pt', 'padding-right': 'pr', 'padding-bottom': 'pb', 'padding-left': 'pl',
  margin: 'm', 'margin-top': 'mt', 'margin-right': 'mr', 'margin-bottom': 'mb', 'margin-left': 'ml',
  'font-size': 'fs', 'font-weight': 'fw', 'font-family': 'font', font: 'font', 'line-height': 'lh',
  'text-align': 'text', 'text-decoration': 'deco', 'text-overflow': 'ellipsis', 'white-space': 'ws',
  color: 'c', background: 'bg', 'background-color': 'bg', border: 'border', 'border-top': 'border-t',
  'border-right': 'border-r', 'border-bottom': 'border-b', 'border-left': 'border-l', 'border-color': 'border-c',
  'border-radius': 'r', 'border-bottom-color': 'border-bc', 'border-top-color': 'border-tc',
  'border-left-color': 'border-lc', 'border-right-color': 'border-rc', width: 'w', 'min-width': 'minw',
  'max-width': 'maxw', height: 'h', 'min-height': 'minh', 'max-height': 'maxh', overflow: 'overflow',
  'overflow-x': 'overflow-x', 'overflow-y': 'overflow-y', position: 'pos', top: 'top', right: 'right',
  bottom: 'bottom', left: 'left', 'box-sizing': 'box', 'box-shadow': 'shadow', opacity: 'op',
  'z-index': 'z', 'grid-template-columns': 'cols', 'grid-template-rows': 'rows', 'grid-column': 'col',
  'grid-row': 'row', 'place-items': 'place', 'aspect-ratio': 'ratio', transform: 'tf', 'object-fit': 'fit',
  'list-style': 'list', cursor: 'cursor', 'border-collapse': 'collapse', 'table-layout': 'table',
  'vertical-align': 'va', float: 'float',
};
const PRIORITE = ['font', 'background', 'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
  'margin', 'padding', 'flex', 'grid-template-columns', 'grid-template-rows', 'overflow', 'box-shadow', 'text-decoration'];
const rang = (p) => { const i = PRIORITE.indexOf(p); return i === -1 ? PRIORITE.length : i; };
const slug = (v) => v.toLowerCase().replace(/\s+/g, '-').replace(/%/g, 'p')
  .replace(/[^a-z0-9._-]+/g, '-').replace(/-+/g, '-').replace(/^-|-$/g, '').slice(0, 48) || 'x';
const jetoniser = (d) => {
  let s = d;
  for (const [c, j] of Object.entries(RGBA)) s = s.split(c).join(j);
  return s.replace(/#[0-9a-fA-F]{3,8}\b/g, (c) => COULEURS[c.toLowerCase()] ?? c);
};

const utilitaires = new Map();
function collecter(source) {
  for (const m of source.matchAll(/style="([^"]*)"/g)) {
    const valeur = m[1];
    if (valeur.includes('{{') || valeur.includes('{%')) continue;
    const parProp = new Map();
    for (const morceau of valeur.split(';')) {
      const d = morceau.trim();
      const i = d.indexOf(':');
      if (i <= 0) continue;
      parProp.set(d.slice(0, i).trim(), jetoniser(d));
    }
    for (const [prop, declaration] of parProp) {
      const classe = 'kg-' + (ABREVIATIONS[prop] ?? slug(prop)) + '-' + slug(declaration.slice(declaration.indexOf(':') + 1));
      utilitaires.set(classe, { declaration, propriete: prop });
    }
  }
}

// 1. Révision d'origine : toutes les déclarations statiques des maquettes.
for (const dossier of dossiers) {
  let fichiers = [];
  try { fichiers = readdirSync(join(racine, dossier)); } catch { continue; }
  for (const fichier of fichiers) {
    if (!fichier.endsWith('.twig')) continue;
    try {
      collecter(execFileSync('git', ['show', `${rev}:${dossier}/${fichier}`], { cwd: racine, encoding: 'utf8' }));
    } catch { /* fichier absent à cette révision */ }
  }
}
// 2. Gabarits actuels (styles résiduels des partiels, cas dynamiques déjà convertis).
for (const dossier of dossiers) {
  let fichiers = [];
  try { fichiers = readdirSync(join(racine, dossier)); } catch { continue; }
  for (const fichier of fichiers) {
    if (fichier.endsWith('.twig')) collecter(readFileSync(join(racine, dossier, fichier), 'utf8'));
  }
}
// 3. Utilitaires employés par les valeurs dynamiques (pourcentages, tailles de la maquette).
const EXTRA = {
  'kg-fs-22px': ['font-size:22px', 'font-size'], 'kg-fs-26px': ['font-size:26px', 'font-size'],
  'kg-fs-28px': ['font-size:28px', 'font-size'], 'kg-h-7p': ['height:7%', 'height'],
  'kg-h-8px': ['height:8px', 'height'], 'kg-h-150px': ['height:150px', 'height'],
  'kg-h-160px': ['height:160px', 'height'], 'kg-w-45p': ['width:45%', 'width'],
  'kg-w-50p': ['width:50%', 'width'], 'kg-w-60p': ['width:60%', 'width'],
  'kg-w-62p': ['width:62%', 'width'], 'kg-w-70p': ['width:70%', 'width'],
  'kg-w-56px': ['width:56px', 'width'], 'kg-h-76px': ['height:76px', 'height'],
  'kg-r-2px': ['border-radius:2px', 'border-radius'], 'kg-p-10p': ['padding:10%', 'padding'],
  'kg-gap-6p': ['gap:6%', 'gap'], 'kg-minw-320px': ['min-width:320px', 'min-width'],
};
for (const [classe, [declaration, propriete]] of Object.entries(EXTRA)) utilitaires.set(classe, { declaration, propriete });

const regles = [...utilitaires.entries()]
  .sort((a, b) => rang(a[1].propriete) - rang(b[1].propriete) || a[0].localeCompare(b[0]))
  .map(([classe, { declaration }]) => `.${classe}{${declaration}}`)
  .join('\n');
const kg = readFileSync(join(racine, 'public/assets/css/kg.css'), 'utf8');
const sortie = kg.replace(/\/\* @utilitaires-debut \*\/[\s\S]*?\/\* @utilitaires-fin \*\//,
  `/* @utilitaires-debut */\n${regles}\n/* @utilitaires-fin */`);
writeFileSync(join(racine, 'public/assets/css/kg.css'), sortie, 'utf8');
console.log(`${utilitaires.size} classes utilitaires régénérées (${Object.keys(EXTRA).length} supplémentaires).`);
