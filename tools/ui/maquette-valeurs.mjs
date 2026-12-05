// Calcule les valeurs d'une maquette (renderVals) et les écrit en JSON.
// Usage : node tools/ui/maquette-valeurs.mjs templates/maquette templates/maquette/valeurs
// Le JSON produit sert à la MESURE (tools/ui/ecart-maquette.mjs) : il rend le
// gabarit avec les valeurs de la maquette, exactement comme le pilot v5-calque.
import { readFileSync, writeFileSync, readdirSync, mkdirSync } from 'node:fs';

const [, , dir, sortie] = process.argv;
if (!dir || !sortie) throw new Error('Usage : maquette-valeurs.mjs <dossier-maquette> <dossier-json>');
const contrat = JSON.parse(readFileSync(dir + '/contrat.json', 'utf8'));

function vals(nom, props) {
  const fichier = `${dir}/donnees/${nom}.js`;
  let code = '';
  try { code = readFileSync(fichier, 'utf8'); } catch { return {}; }
  if (!code.trim()) return {};
  const DCLogic = class {
    constructor(p) { this.props = p || {}; this.state = {}; this.setState = (s) => { Object.assign(this.state, s); }; }
  };
  const Composant = new Function('DCLogic', code + '\nreturn Component;')(DCLogic);
  const composant = new Composant({ ...(contrat[nom]?.props || {}), ...props });
  const valeurs = composant.renderVals() || {};
  valeurs._inc = (contrat[nom]?.inclusions || []).map((inc) => (
    Object.keys(inc.dyn || {}).length ? { _nom: inc.nom, ...inc.props } : vals(inc.nom, inc.props)
  ));
  return valeurs;
}

mkdirSync(sortie, { recursive: true });
const pages = readdirSync(dir + '/pages').filter((f) => f.endsWith('.twig')).map((f) => f.replace('.twig', ''));
for (const page of pages) {
  const valeurs = vals(page, {});
  writeFileSync(`${sortie}/${page}.json`, JSON.stringify(valeurs, (cle, valeur) => (typeof valeur === 'function' ? null : valeur)), 'utf8');
  console.log(`${page} -> ${sortie}/${page}.json (${Object.keys(valeurs).length} clés)`);
}
