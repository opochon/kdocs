import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
const racine = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const bootstrap = fs.readFileSync(path.join(racine, 'public/assets/vendor/bootstrap/bootstrap.min.css'), 'utf8');
const classesBootstrap = new Set([...bootstrap.matchAll(/\.([a-zA-Z][\w-]*)/g)].map(m=>m[1]));
// Composants partages et crochets de comportement (aucun nom d'ecran n'est admis).
const composants = new Set(['app','rail','marque','version-produit','top','contenu','ico','kbd','avatar','ged-screen','ged-pane','ged-min-0','ged-scroll','ged-list','ged-col-state','ged-col-number','ged-col-icon','ged-field-name','ged-field-short','badge-neutre','valeur','compte','ged-detail','ged-col-name','ged-col-date','ged-reference-list','ged-dialog','icone','sep','titre-section','bas','recherche-globale','droite','avis-ordinateur','onglets-bas','onglet-plus','onglet-plus-liste']);
export function verifierGabarit(source, nom) {
  const erreurs = [];
  if (/\sstyle\s*=|["']?style["']?\s*:/i.test(source)) erreurs.push(`${nom}: style en ligne`);
  if (/<(?:table|button|input)\b/i.test(source)) erreurs.push(`${nom}: controle HTML hors composant`);
  const attributsClasses = [...source.matchAll(/\bclass="([^"]*)"/g), ...source.matchAll(/(?:["']class["']|\bclass)\s*:\s*["']([^"']*)["']/g)];
  for (const m of attributsClasses) {
    const statiques = m[1].replace(/{[{%][\s\S]*?[}%]}/g, '').trim().split(/\s+/).filter(Boolean);
    for (const c of statiques) if (!classesBootstrap.has(c) && !composants.has(c) && !/^visionneuse[-\w]*$/.test(c)) erreurs.push(`${nom}: classe non declaree ${c}`);
  }
  return [...new Set(erreurs)];
}
export function verifierCss(source) {
  const erreurs=[];
  for (const m of source.matchAll(/([^{}]+)\{/g)) {
    const selecteur=m[1].replace(/\/\*[\s\S]*?\*\//g,'').trim();
    const coque = new Set(['app','rail','marque','version-produit','compte','sep','bas','ico','top','recherche-globale','kbd','droite','avatar','contenu','titre-section','onglets-bas','avis-ordinateur','ged-screen','onglet-plus','onglet-plus-liste']);
    if ([...selecteur.matchAll(/\.([a-zA-Z][\w-]*)/g)].some(c=>!coque.has(c[1]))) erreurs.push(`ged.css: selecteur hors coque ${selecteur}`);
  }
  return erreurs;
}
function fichiers(dossier) {return fs.readdirSync(dossier,{withFileTypes:true}).flatMap(e=>e.isDirectory()?fichiers(path.join(dossier,e.name)):[path.join(dossier,e.name)]);}
export function verifierSources() {
  const erreurs=[];
  for(const dossier of ['ecrans','securite','connexion']) for(const fichier of fichiers(path.join(racine,'templates',dossier)).filter(p=>p.endsWith('.twig'))) erreurs.push(...verifierGabarit(fs.readFileSync(fichier,'utf8'),path.relative(racine,fichier)));
  for (const nom of ['layout','erreur']) erreurs.push(...verifierGabarit(fs.readFileSync(path.join(racine,'templates',nom+'.twig'),'utf8'),nom));
  erreurs.push(...verifierCss(fs.readFileSync(path.join(racine,'public/assets/css/ged.css'),'utf8')));
  return erreurs;
}
if(process.argv[1] && import.meta.url===pathToFileURL(process.argv[1]).href){
  if(process.argv.includes('--contre-epreuves')){
    const cas=[['style', '<div style="color:red"></div>'],['primitive','<button>Action</button>'],['classe','<div class="ecran-invente"></div>']];
    if(verifierGabarit('<div class="card p-3"></div>','reference').length) throw Error('Reference Bootstrap invalide');
    for(const [nom,source] of cas) if(!verifierGabarit(source,nom).length) throw Error('Mutant non detecte : '+nom);
    if(!verifierCss('.ecran-invente { color: red; }').length) throw Error('Selecteur ecran non detecte');
    console.log('4 contre-epreuves du garde-fou : VERT');
  } else {
    const ecran=process.argv.find(a=>a.startsWith('--ecran='))?.split('=')[1];
    const erreurs=ecran?verifierGabarit(fs.readFileSync(path.join(racine,'templates/ecrans',ecran+'.twig'),'utf8'),ecran):verifierSources();
    console.log(erreurs.length?erreurs.join('\n'):'VERT : composants Bootstrap et CSS de coque');process.exitCode=erreurs.length?1:0;
  }
}
