/**
 * Bibliothèque de documents au modèle SharePoint : dossiers d'abord puis fichiers du dossier courant,
 * fil d'Ariane, tri par colonne, sélection, volet de détails (aperçu + propriétés), visionneuse plein écran.
 * Données : points d'entrée JSON existants `/explorateur/*` (droits appliqués côté serveur).
 * Aperçus : PDF par le lecteur du navigateur ; Word, Excel, images, courriels par l'aiguilleur existant
 * (docx-preview, SheetJS…), sans serveur de conversion.
 */
import { afficher as afficherApercu, arreter as arreterApercu } from '../apercu/aiguilleur.js';

const API = '/explorateur';
const hote = document.querySelector('[data-documents]');
const $ = (s) => hote.querySelector(s);
const etat = { dossier: '', q: '', triCol: 'date', triSens: -1, dossiers: [], docs: [], selection: null, fiche: null };
let jetonListe = 0;
let jetonFiche = 0;

/* ---------- utilitaires ---------- */
function el(tag, attrs = {}, enfants = []) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === null || v === undefined || v === false) continue;
    if (k === 'text') n.textContent = v; else n.setAttribute(k, v === true ? '' : v);
  }
  for (const e of [].concat(enfants)) if (e) n.append(e);
  return n;
}
async function json(chemin, params = {}) {
  const url = new URL(API + chemin, location.origin);
  for (const [k, v] of Object.entries(params)) if (v !== '' && v !== null && v !== undefined) url.searchParams.set(k, v);
  const r = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
  const d = await r.json().catch(() => null);
  if (!r.ok) throw new Error((d && d.cause) || `erreur HTTP ${r.status}`);
  return d;
}
const lisible = (s) => String(s || '').replace(/_/g, ' ');
const dateFr = (d) => (d ? new Date(`${d}T00:00:00`).toLocaleDateString('fr-CH', { day: '2-digit', month: 'short', year: 'numeric' }) : '');
function taille(o) {
  if (!o && o !== 0) return '';
  if (o < 1024) return `${o} o`;
  if (o < 1048576) return `${Math.round(o / 102.4) / 10} Ko`;
  return `${Math.round(o / 104857.6) / 10} Mo`;
}
const ext = (nom) => (String(nom).split('.').pop() || '').toLowerCase();

const COULEURS = {
  pdf: ['#c4314b', 'PDF'], doc: ['#185abd', 'W'], docx: ['#185abd', 'W'], odt: ['#185abd', 'W'], rtf: ['#185abd', 'W'],
  xls: ['#107c41', 'X'], xlsx: ['#107c41', 'X'], ods: ['#107c41', 'X'], csv: ['#107c41', 'X'], ppt: ['#c43e1c', 'P'], pptx: ['#c43e1c', 'P'],
  png: ['#8764b8', 'IMG'], jpg: ['#8764b8', 'IMG'], jpeg: ['#8764b8', 'IMG'], gif: ['#8764b8', 'IMG'], tif: ['#8764b8', 'IMG'], tiff: ['#8764b8', 'IMG'],
  eml: ['#0f6cbd', '@'], txt: ['#605e5c', 'TXT'], md: ['#605e5c', 'TXT'],
};
function svg(html) { const s = document.createElement('span'); s.innerHTML = html; return s.firstElementChild; }
function iconeFichier(nom, px = 24) {
  const [c, t] = COULEURS[ext(nom)] || ['#605e5c', ext(nom).slice(0, 3).toUpperCase() || '?'];
  const f = t.length > 2 ? 6.5 : 9;
  return svg(`<svg class="ico-fichier" style="width:${px}px;height:${px}px" viewBox="0 0 24 24" aria-hidden="true">`
    + '<path d="M5 1.5h10l5 5V22.5H5z" fill="#fff" stroke="#8a8886" stroke-width="1"/><path d="M15 1.5v5h5" fill="none" stroke="#8a8886"/>'
    + `<rect x="1.5" y="10" width="15" height="9" rx="1.5" fill="${c}"/>`
    + `<text x="9" y="16.9" font-family="Segoe UI,Arial" font-weight="700" font-size="${f}" fill="#fff" text-anchor="middle">${t}</text></svg>`);
}
const DOSSIER = '<path d="M2 5.5A1.5 1.5 0 0 1 3.5 4h5.4l2 2h9.6A1.5 1.5 0 0 1 22 7.5v11a1.5 1.5 0 0 1-1.5 1.5h-17A1.5 1.5 0 0 1 2 18.5z" fill="#ffb900"/>'
  + '<path d="M2 9h20v9.5a1.5 1.5 0 0 1-1.5 1.5h-17A1.5 1.5 0 0 1 2 18.5z" fill="#ffd75e"/>';
const iconeDossier = () => svg(`<svg class="ico-fichier" viewBox="0 0 24 24" aria-hidden="true">${DOSSIER}</svg>`);
function badgeStatut(statut) {
  const b = el('fluent-badge', { appearance: 'tint', shape: 'rounded', color: statut === 'valide' ? 'success' : 'warning' });
  b.textContent = statut === 'valide' ? 'Validé' : statut === 'a_controler' ? 'À contrôler' : lisible(statut);
  return b;
}

/* ---------- chargement ---------- */
async function tousLesDocuments(params) {
  const tout = [];
  for (let page = 1; page <= 40; page++) {
    const d = await json('/liste', { ...params, page, taille: 100, tri: 'date_desc' });
    tout.push(...(d.documents || []));
    if (page >= (d.pages || 1)) break;
  }
  return tout;
}

async function charger() {
  const mon = ++jetonListe;
  const corps = $('[data-lignes]');
  corps.replaceChildren(el('tr', {}, el('td', { colspan: 8, text: 'Chargement…' })));
  try {
    if (etat.q) {
      const docs = await tousLesDocuments({ dossier: etat.dossier, q: etat.q });
      if (mon !== jetonListe) return;
      etat.dossiers = []; etat.docs = docs;
    } else {
      const [arbre, docs] = await Promise.all([json('/arbre', { dossier: etat.dossier }), tousLesDocuments({ dossier: etat.dossier })]);
      if (mon !== jetonListe) return;
      etat.dossiers = arbre.enfants || [];
      etat.docs = docs.filter((d) => (d.dossier || '') === etat.dossier);
    }
    rendreListe();
  } catch (e) {
    corps.replaceChildren(el('tr', {}, el('td', { colspan: 8, text: `Liste indisponible : ${e.message}` })));
  }
  rendreFil();
}

/* ---------- rendu ---------- */
function rendreFil() {
  const fil = $('[data-fil]');
  fil.replaceChildren();
  const morceaux = etat.dossier ? etat.dossier.split('/') : [];
  const lien = (libelle, chemin) => {
    const a = el('a', { href: '#', text: libelle });
    a.addEventListener('click', (e) => { e.preventDefault(); naviguer(chemin); });
    return a;
  };
  fil.append(morceaux.length === 0 ? el('span', { class: 'actuel', text: 'Documents' }) : lien('Documents', ''));
  morceaux.forEach((m, i) => {
    fil.append(el('span', { class: 'chevron', text: '›' }));
    const chemin = morceaux.slice(0, i + 1).join('/');
    fil.append(i === morceaux.length - 1 ? el('span', { class: 'actuel', text: lisible(m) }) : lien(lisible(m), chemin));
  });
  if (etat.q) fil.append(el('span', { class: 'chevron', text: '›' }), el('span', { class: 'actuel', text: `Résultats pour « ${etat.q} »` }));
}

function cle(d, col) {
  switch (col) {
    case 'titre': return (d.titre || d.nom || '').toLocaleLowerCase('fr');
    case 'date': return d.date || '';
    case 'emetteur': return (d.emetteur || '').toLocaleLowerCase('fr');
    case 'type': return (d.type || '').toLocaleLowerCase('fr');
    case 'statut': return d.statut || '';
    case 'taille': return d.taille || 0;
    default: return '';
  }
}

function rendreListe() {
  const corps = $('[data-lignes]');
  corps.replaceChildren();
  const docs = [...etat.docs].sort((a, b) => {
    const x = cle(a, etat.triCol); const y = cle(b, etat.triCol);
    return (x < y ? -1 : x > y ? 1 : 0) * etat.triSens;
  });
  const sensNom = etat.triCol === 'titre' ? etat.triSens : 1;
  const dossiers = [...etat.dossiers].sort((a, b) => a.libelle.localeCompare(b.libelle, 'fr', { numeric: true }) * sensNom);

  for (const f of dossiers) {
    const tr = el('tr', { 'data-testid': 'arbre-dossier', 'data-chemin': f.chemin });
    const nom = el('a', { class: 'nom-lien', text: f.libelle });
    nom.addEventListener('click', () => naviguer(f.chemin));
    tr.append(el('td', { class: 'col-sel' }), el('td', { class: 'col-ico' }, iconeDossier()), el('td', { class: 'col-nom' }, nom),
      el('td', { class: 'col-date' }), el('td', { class: 'col-emet' }), el('td', { class: 'col-cat' }), el('td', { class: 'col-statut' }),
      el('td', { class: 'col-taille', text: `${f.compte} élément${f.compte > 1 ? 's' : ''}` }));
    tr.addEventListener('dblclick', () => naviguer(f.chemin));
    corps.append(tr);
  }
  for (const d of docs) {
    const tr = el('tr', { 'data-id': d.id, 'data-testid': `explorateur-document-${d.id}`, 'aria-selected': etat.selection === d.id ? 'true' : 'false' });
    const nom = el('a', { class: 'nom-lien', title: d.nom, text: d.titre || d.nom });
    nom.addEventListener('click', (e) => { e.stopPropagation(); ouvrir(d.id); });
    const cellNom = el('td', { class: 'col-nom' }, [nom]);
    if (etat.q && d.dossier) cellNom.append(el('span', { class: 'nom-sous', text: lisible(d.dossier).replace(/\//g, ' › ') }));
    tr.append(el('td', { class: 'col-sel' }, el('span', { class: 'rond' })), el('td', { class: 'col-ico' }, iconeFichier(d.nom)), cellNom,
      el('td', { class: 'col-date', text: dateFr(d.date) }), el('td', { class: 'col-emet', text: d.emetteur || '' }),
      el('td', { class: 'col-cat', text: d.type || '' }), el('td', { class: 'col-statut' }, badgeStatut(d.statut)),
      el('td', { class: 'col-taille', text: taille(d.taille) }));
    tr.addEventListener('click', () => selectionner(d.id));
    tr.addEventListener('dblclick', () => ouvrir(d.id));
    corps.append(tr);
  }
  const total = dossiers.length + docs.length;
  const vide = $('[data-vide]');
  vide.hidden = total > 0;
  vide.textContent = etat.q ? `Aucun résultat pour « ${etat.q} ».` : 'Ce dossier est vide.';
  $('[data-compte]').textContent = `${docs.length} document${docs.length > 1 ? 's' : ''}`
    + (dossiers.length ? ` · ${dossiers.length} dossier${dossiers.length > 1 ? 's' : ''}` : '');
  for (const th of hote.querySelectorAll('th[data-tri]')) {
    th.setAttribute('aria-sort', th.dataset.tri === etat.triCol ? (etat.triSens > 0 ? 'ascending' : 'descending') : 'none');
  }
  majCommandes();
}

function majCommandes() {
  for (const n of hote.querySelectorAll('[data-sel]')) n.hidden = etat.selection === null;
}

/* ---------- navigation ---------- */
function naviguer(chemin) {
  etat.dossier = chemin; etat.q = ''; $('[data-recherche]').value = '';
  etat.selection = null; viderDetails();
  history.replaceState(null, '', chemin ? `?dossier=${encodeURIComponent(chemin)}` : location.pathname);
  charger();
}

/* ---------- détails ---------- */
function viderDetails() {
  arreterApercu();
  etat.fiche = null;
  $('[data-details-vide]').hidden = false;
  $('[data-details-plein]').hidden = true;
  majCommandes();
}

async function selectionner(id) {
  etat.selection = id;
  for (const tr of hote.querySelectorAll('tr[data-id]')) tr.setAttribute('aria-selected', String(Number(tr.dataset.id) === id));
  majCommandes();
  const mon = ++jetonFiche;
  try {
    const f = await json(`/document/${id}`);
    if (mon !== jetonFiche || etat.selection !== id) return;
    etat.fiche = f;
    $('[data-details-vide]').hidden = true;
    $('[data-details-plein]').hidden = false;
    $('[data-details-icone]').replaceChildren(iconeFichier(f.nom, 32));
    $('[data-details-nom]').textContent = f.titre || f.nom;
    const props = $('[data-details-props]');
    props.replaceChildren();
    const ligne = (t, v) => {
      if (v === null || v === undefined || v === '') return;
      props.append(el('dt', { text: t }), el('dd', {}, typeof v === 'string' ? document.createTextNode(v) : v));
    };
    ligne('Nom du fichier', f.nom);
    ligne('Catégorie', f.type);
    ligne('Émetteur', f.emetteur);
    ligne('Date du document', dateFr(f.date));
    if (f.montant !== null && f.montant !== undefined) ligne('Montant', `${Number(f.montant).toLocaleString('fr-CH', { minimumFractionDigits: 2 })} CHF`);
    ligne('Statut', badgeStatut(f.statut));
    if ((f.etiquettes || []).length) {
      ligne('Étiquettes', el('span', { class: 'etiquettes' }, f.etiquettes.map((e) => {
        const b = el('fluent-badge', { appearance: 'outline', shape: 'rounded' }); b.textContent = e; return b;
      })));
    }
    for (const c of f.champs || []) ligne(c.libelle || c.nom || c.cle || 'Champ', String(c.valeur ?? ''));
    ligne('Taille', taille(f.taille));
    ligne('Emplacement', lisible(f.chemin).replace(/\//g, ' › '));
    await rendreApercu($('[data-details-apercu]'), f, true);
  } catch (e) {
    if (mon !== jetonFiche) return;
    $('[data-details-vide]').hidden = false;
    $('[data-details-plein]').hidden = true;
    $('[data-details-vide] p').textContent = `Aperçu indisponible : ${e.message}`;
  }
}

// Tous les formats passent par l'aiguilleur (PDF.js, docx-preview, SheetJS…) : la GED interdit d'être
// affichée en cadre (frame-ancestors 'none'), le lecteur PDF du navigateur n'est donc pas utilisable ici.
async function rendreApercu(zone, fiche, compact) {
  arreterApercu();
  zone.replaceChildren();
  zone.classList.toggle('compact', compact);
  await afficherApercu(zone, fiche);
}

/* ---------- visionneuse ---------- */
const visionneuse = document.querySelector('[data-visionneuse]');
async function ouvrir(id) {
  if (etat.selection !== id || !etat.fiche) await selectionner(id);
  const f = etat.fiche;
  if (!f) return;
  visionneuse.hidden = false;
  visionneuse.querySelector('[data-visionneuse-icone]').replaceChildren(iconeFichier(f.nom, 24));
  visionneuse.querySelector('[data-visionneuse-nom]').textContent = f.titre || f.nom;
  await rendreApercu(visionneuse.querySelector('[data-visionneuse-corps]'), f, false);
}
function fermer() {
  visionneuse.hidden = true;
  visionneuse.querySelector('[data-visionneuse-corps]').replaceChildren();
  if (etat.fiche) rendreApercu($('[data-details-apercu]'), etat.fiche, true);
}
visionneuse.querySelector('[data-visionneuse-fermer]').addEventListener('click', fermer);
visionneuse.querySelector('[data-visionneuse-telecharger]').addEventListener('click', () => { if (etat.fiche) location.href = etat.fiche.rendu.fichier; });
visionneuse.querySelector('[data-visionneuse-fiche]').addEventListener('click', () => { if (etat.fiche) location.href = `/documents/${etat.fiche.id}`; });
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && !visionneuse.hidden) fermer();
});

/* ---------- commandes ---------- */
$('.barre-commandes').addEventListener('click', async (e) => {
  const b = e.target.closest('[data-cmd]');
  if (!b) return;
  const id = etat.selection;
  switch (b.dataset.cmd) {
    case 'deposer': location.href = '/deposer'; break;
    case 'ouvrir': if (id !== null) ouvrir(id); break;
    case 'telecharger': if (id !== null) location.href = `/documents/${id}/fichier`; break;
    case 'versions': if (id !== null) location.href = `/documents/${id}/versions`; break;
    case 'fiche': if (id !== null) location.href = `/documents/${id}`; break;
    case 'lien':
      if (id !== null) {
        try {
          await navigator.clipboard.writeText(`${location.origin}/documents/${id}`);
          b.title = 'Lien copié';
        } catch { /* presse-papiers refusé par le navigateur */ }
      }
      break;
    case 'details': $('[data-details]').classList.toggle('ferme'); break;
    default: break;
  }
});

for (const th of hote.querySelectorAll('th[data-tri]')) {
  th.addEventListener('click', () => {
    if (etat.triCol === th.dataset.tri) etat.triSens = -etat.triSens;
    else { etat.triCol = th.dataset.tri; etat.triSens = th.dataset.tri === 'date' || th.dataset.tri === 'taille' ? -1 : 1; }
    rendreListe();
  });
}

let minuterie = null;
$('[data-recherche]').addEventListener('input', (e) => {
  clearTimeout(minuterie);
  minuterie = setTimeout(() => { etat.q = e.target.value.trim(); etat.selection = null; viderDetails(); charger(); }, 300);
});

/* ---------- arbre de navigation (Fluent tree, chargement paresseux) ---------- */
function noeud(f) {
  const item = el('fluent-tree-item', { 'data-chemin': f.chemin, title: lisible(f.chemin) });
  const ico = el('span', { slot: 'start' });
  ico.append(svg(`<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true">${DOSSIER}</svg>`));
  item.append(ico, document.createTextNode(f.libelle));
  const attente = el('fluent-tree-item', { slot: 'item' });
  attente.textContent = 'Chargement…';
  item.append(attente);
  let charge = false;
  item.addEventListener('toggle', async (e) => {
    if (e.target !== item || charge || !item.hasAttribute('expanded')) return;
    charge = true;
    try {
      const d = await json('/arbre', { dossier: f.chemin });
      attente.remove();
      const enfants = d.enfants || [];
      if (enfants.length === 0) item.setAttribute('empty', '');
      for (const enfant of enfants) { const n = noeud(enfant); n.slot = 'item'; item.append(n); }
    } catch { attente.textContent = 'Indisponible'; }
  });
  item.addEventListener('click', (e) => {
    if (e.target.closest('fluent-tree-item') !== item) return;
    naviguer(f.chemin);
  });
  return item;
}
async function arbreRacine() {
  const t = $('[data-arbre]');
  try {
    const d = await json('/arbre', { dossier: '' });
    for (const f of d.enfants || []) t.append(noeud(f));
  } catch (e) { t.textContent = `Dossiers indisponibles : ${e.message}`; }
}

/* ---------- démarrage ---------- */
etat.dossier = new URLSearchParams(location.search).get('dossier') || '';
arbreRacine();
charger();
majCommandes();
