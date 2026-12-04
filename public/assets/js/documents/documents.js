/**
 * Bibliothèque de documents au modèle SharePoint : dossiers d'abord puis fichiers du dossier courant,
 * fil d'Ariane, tri et pagination CÔTÉ SERVEUR (100 par page, défilement qui charge la suite), sélection
 * multiple, barre de commandes contextuelle, vue liste / vignettes, volet de filtres (facettes serveur),
 * menu « … » par ligne, création de dossier, déplacement, renommage, corbeille, partage et historique
 * des versions. Dépôt par glisser-déposer sur la liste ou sur un dossier de l'arbre : il emprunte la
 * route d'ingestion EXISTANTE (`POST /deposer`), aucune nouvelle voie d'écriture.
 *
 * Données : points d'entrée JSON `/explorateur/*` (droits ACL appliqués côté serveur). Aperçus :
 * l'aiguilleur existant (PDF.js, docx-preview, SheetJS…). Aucun style en ligne dans le balisage.
 */
import { afficher as afficherApercu, arreter as arreterApercu } from '../apercu/aiguilleur.js';

const API = '/explorateur';
const hote = document.querySelector('[data-documents]');
const visionneuse = document.querySelector('[data-visionneuse-docs]');
const $ = (s) => hote.querySelector(s);
const boite = (s) => document.querySelector(s);

const etat = {
  dossier: '', q: '', triCol: 'date', triSens: -1,
  dossiers: [], docs: [], page: 0, pages: 1, total: 0,
  selection: new Set(), fiche: null, ficheId: null, vue: 'liste',
  facettes: {}, filtres: { type: null, emetteur: null, annee: null, statut: null, etiquette: null, de: null, a: null, champ_cle: null, champ_op: null, champ_valeur: null },
  // Vue transverse ouverte par une URL filtrée (accueil « État du fonds ») : le filtre porte sur
  // tout le fonds, pas seulement sur les pièces posées à la racine du dossier courant.
  transverse: false,
  chargement: false, csrf: '', vueId: 0, docInitial: 0, triTouche: false, recursif: false,
};
let jetonListe = 0;
let jetonFiche = 0;
let curseur = -1;
let menuCible = null;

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
function option(valeur, libelle) {
  const o = document.createElement('option');
  o.value = valeur;
  o.textContent = libelle;
  return o;
}
// Requêtes identiques simultanées : une seule requête, promesse partagée. L'ARBRE est en plus gardé
// 2 secondes : le démarrage et la première liste le demandent tous les deux, et il ne change pas entre
// les deux. Toute mutation vide ce cache (voir poster) : le geste suivant relit l'état réel.
const attentes = new Map();
const arbresRecents = new Map();
async function json(chemin, params = {}) {
  const url = new URL(API + chemin, location.origin);
  for (const [k, v] of Object.entries(params)) if (v !== '' && v !== null && v !== undefined) url.searchParams.set(k, v);
  const cle = url.toString();
  if (attentes.has(cle)) return attentes.get(cle);
  const arbreRecent = chemin === '/arbre' ? arbresRecents.get(cle) : null;
  if (arbreRecent && arbreRecent.expire > Date.now()) return arbreRecent.promesse;
  const promesse = (async () => {
    const r = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    const d = await r.json().catch(() => null);
    if (!r.ok) throw new Error((d && d.cause) || `erreur HTTP ${r.status}`);
    return d;
  })();
  if (chemin === '/arbre') arbresRecents.set(cle, { promesse, expire: Date.now() + 2000 });
  attentes.set(cle, promesse);
  try {
    return await promesse;
  } catch (erreur) {
    if (chemin === '/arbre') arbresRecents.delete(cle);
    throw erreur;
  } finally {
    attentes.delete(cle);
  }
}
/**
 * Mutation de la bibliothèque : formulaire encodé (le serveur lit le corps parsé), jeton CSRF en en-tête.
 * Le jeton est à USAGE UNIQUE : il est renouvelé après chaque appel, succès comme refus, sinon le geste
 * suivant partirait en 403.
 */
async function poster(chemin, donnees) {
  const corps = new URLSearchParams();
  for (const [k, v] of Object.entries(donnees)) {
    if (Array.isArray(v)) v.forEach((x) => corps.append(`${k}[]`, String(x)));
    else if (v !== null && v !== undefined) corps.set(k, String(v));
  }
  const r = await fetch(API + chemin, {
    method: 'POST', credentials: 'same-origin', body: corps,
    headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': etat.csrf },
  });
  const d = await r.json().catch(() => null);
  arbresRecents.clear();
  await rafraichirJeton();
  if (!r.ok) throw new Error((d && d.cause) || `erreur HTTP ${r.status}`);
  return d;
}
async function rafraichirJeton() {
  try {
    const r = await fetch(API + '/jeton', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    const d = await r.json();
    if (d && d.csrf) etat.csrf = d.csrf;
  } catch { /* le prochain geste nommera le refus ; on ne masque rien ici */ }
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
const normaliserChemin = (s) => String(s || '').replace(/\\/g, '/').replace(/^\/+|\/+$/g, '');
const pluriel = (n, mot) => `${n} ${mot}${n > 1 ? 's' : ''}`;
/** Dossier parent d'un chemin : la colonne « Dossier » d'une ligne montre OÙ vit l'élément. */
const dossierParent = (chemin) => {
  const morceaux = normaliserChemin(chemin).split('/').filter(Boolean);
  morceaux.pop();
  return morceaux.join('/');
};

/* ---------- colonnes affichées (même clé de mémoire que le module partagé liste-volet.js) ---------- */
// Le choix appartient à l'utilisateur (`ged-colonnes:<compte>:documents`). Le module partagé applique
// le choix aux cellules EXISTANTES ; la liste étant rendue en JavaScript, chaque nouveau rendu relit
// ce choix, sinon une colonne masquée réapparaîtrait au chargement de la page suivante.
const COLONNES_DEFAUT = { type: true, emetteur: true, date: true, statut: true, taille: true, dossier: false };
function colonnesChoisies() {
  const utilisateur = document.body?.getAttribute('data-utilisateur') || 'anonyme';
  try {
    const brut = localStorage.getItem(`ged-colonnes:${utilisateur}:documents`);
    const lu = brut ? JSON.parse(brut) : null;
    return { ...COLONNES_DEFAUT, ...(lu && typeof lu === 'object' && !Array.isArray(lu) ? lu : {}) };
  } catch {
    // Stockage refusé : le rendu repart des colonnes par défaut, jamais d'une exception.
    return { ...COLONNES_DEFAUT };
  }
}
function appliquerColonnes() {
  const choix = colonnesChoisies();
  for (const cellule of hote.querySelectorAll('[data-colonne]')) {
    const nom = cellule.getAttribute('data-colonne');
    if (!(nom in choix)) continue;
    if (choix[nom] === false) cellule.setAttribute('hidden', '');
    else cellule.removeAttribute('hidden');
  }
}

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
  return svg(`<svg class="ico-fichier" width="${px}" height="${px}" viewBox="0 0 24 24" aria-hidden="true">`
    + '<path d="M5 1.5h10l5 5V22.5H5z" fill="#fff" stroke="#8a8886" stroke-width="1"/><path d="M15 1.5v5h5" fill="none" stroke="#8a8886"/>'
    + `<rect x="1.5" y="10" width="15" height="9" rx="1.5" fill="${c}"/>`
    + `<text x="9" y="16.9" font-family="Segoe UI,Arial" font-weight="700" font-size="${f}" fill="#fff" text-anchor="middle">${t}</text></svg>`);
}
const DOSSIER = '<path d="M2 5.5A1.5 1.5 0 0 1 3.5 4h5.4l2 2h9.6A1.5 1.5 0 0 1 22 7.5v11a1.5 1.5 0 0 1-1.5 1.5h-17A1.5 1.5 0 0 1 2 18.5z" fill="#ffb900"/>'
  + '<path d="M2 9h20v9.5a1.5 1.5 0 0 1-1.5 1.5h-17A1.5 1.5 0 0 1 2 18.5z" fill="#ffd75e"/>';
const iconeDossier = (px = 24) => svg(`<svg class="ico-fichier" width="${px}" height="${px}" viewBox="0 0 24 24" aria-hidden="true">${DOSSIER}</svg>`);
function badgeStatut(statut) {
  const b = el('fluent-badge', { appearance: 'tint', shape: 'rounded', color: statut === 'valide' ? 'success' : 'warning' });
  b.textContent = statut === 'valide' ? 'Validé' : statut === 'a_controler' ? 'À contrôler' : lisible(statut);
  return b;
}
/* ---------- requête de liste (pagination et facettes CÔTÉ SERVEUR) ---------- */
function triServeur() {
  if (etat.q && etat.triCol === 'pertinence') return 'pertinence';
  const sens = etat.triSens > 0 ? 'asc' : 'desc';
  const colonne = ['titre', 'date', 'emetteur', 'type', 'statut', 'taille'].includes(etat.triCol) ? etat.triCol : 'date';
  return `${colonne}_${sens}`;
}
function parametresListe(page) {
  const p = { dossier: etat.dossier, q: etat.q, page, limite: 100 };
  // La vue enregistrée porte ses filtres et son tri CÔTÉ SERVEUR : tant que l'utilisateur n'a pas
  // cliqué un en-tête, le client ne lui impose pas un tri par défaut.
  if (etat.vueId > 0) p.vue = etat.vueId;
  if (etat.q || etat.triTouche) p.tri = triServeur();
  // Une vue enregistrée, un filtre ou un lien de l'accueil est TRANSVERSE (modèle SharePoint : une
  // vue peut couvrir plusieurs dossiers). Seule la navigation nue dans un dossier reste « directe ».
  const filtreActif = etat.vueId > 0
    || Object.values(etat.filtres).some((valeur) => valeur !== null && valeur !== '');
  if (!etat.q && !etat.recursif && !etat.transverse && !filtreActif) p.direct = 1;
  if (page > 1) p.facettes = 0;
  for (const [cle, valeur] of Object.entries(etat.filtres)) if (valeur !== null && valeur !== '') p[cle] = valeur;
  return p;
}

async function charger(remplacer = true) {
  if (etat.chargement && !remplacer) return;
  etat.chargement = true;
  const mon = ++jetonListe;
  const page = remplacer ? 1 : etat.page + 1;
  if (remplacer) {
    etat.docs = [];
    etat.page = 0;
    const corps = $('[data-lignes]');
    corps.replaceChildren(el('tr', {}, el('td', { colspan: 10, text: 'Chargement…' })));
    $('[data-vignettes]').replaceChildren();
  }
  $('[data-fin-liste]').hidden = true;
  try {
    const liste = await json('/liste', parametresListe(page));
    if (mon !== jetonListe) return;
    if (remplacer) {
      etat.docs = liste.documents || [];
      // Les sous-dossiers arrivent APRÈS le premier rendu : le serveur est mono-processus, les
      // attendre avant de peindre la liste coûtait une requête entière sur un dossier de 100 pièces.
      etat.dossiers = [];
      etat.facettes = liste.facettes || {};
    } else {
      etat.docs = etat.docs.concat(liste.documents || []);
    }
    etat.total = Number(liste.total || 0);
    etat.page = Number(liste.page || page);
    etat.pages = Number(liste.pages || 1);
    rendreListe();
    rendreFil();
    rendreFiltres();
    // Sous-dossiers et droits du dossier ACTIF : une seule requête, HORS du chemin de la liste.
    if (remplacer && !etat.q) {
      const monArbre = mon;
      json('/arbre', { dossier: etat.dossier }).then((arbre) => {
        if (monArbre !== jetonListe) return;
        etat.dossiers = arbre.enfants || [];
        // Les droits du dossier ACTIF arrivent avec l'arbre : aucune requête supplémentaire.
        appliquerDroitsDossier(arbre.droits || null);
        rendreListe();
      }).catch((e) => {
        if (monArbre !== jetonListe) return;
        // La liste des pièces reste lisible ; le défaut des sous-dossiers est NOMMÉ sous la liste.
        const vide = $('[data-vide]');
        vide.textContent = `Sous-dossiers indisponibles : ${e.message}`;
        vide.hidden = false;
      });
    }
  } catch (e) {
    if (mon !== jetonListe) return;
    $('[data-lignes]').replaceChildren(el('tr', {}, el('td', { colspan: 10, text: `Liste indisponible : ${e.message}` })));
    $('[data-vide]').hidden = true;
  } finally {
    if (mon === jetonListe) etat.chargement = false;
    explorerSuite();
  }
}

/** Défilement infini : le sentinelle devient visible quand la fin de la page approche. */
let observateur = null;
function explorerSuite() {
  const sentinelle = $('[data-fin-liste]');
  const suite = etat.page < etat.pages;
  sentinelle.hidden = !suite;
  $('[data-fin-texte]').textContent = suite ? 'Charger la suite…' : '';
  if (!suite) return;
  if (observateur === null && 'IntersectionObserver' in window) {
    observateur = new IntersectionObserver((entrees) => {
      if (entrees.some((e) => e.isIntersecting) && !etat.chargement && etat.page < etat.pages) charger(false);
    }, { root: $('[data-liste-hote]'), rootMargin: '240px' });
  }
  if (observateur) { observateur.disconnect(); observateur.observe(sentinelle); }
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

function rendreListe() {
  const table = hote.querySelector('table[data-testid="explorateur-liste"]');
  const corps = $('[data-lignes]');
  const grille = $('[data-vignettes]');
  corps.replaceChildren();
  grille.replaceChildren();
  table.hidden = etat.vue !== 'liste';
  grille.hidden = etat.vue !== 'vignettes';

  const dossiers = [...etat.dossiers].sort((a, b) => a.libelle.localeCompare(b.libelle, 'fr', { numeric: true }));
  // On ne construit QUE la vue affichée : bâtir en parallèle les lignes du tableau et les cartes de
  // vignettes doublait le coût de rendu des composants Fluent (mesuré : 3,4 s sur 100 pièces).
  if (etat.vue === 'vignettes') {
    for (const f of dossiers) grille.append(vignetteDossier(f));
    for (const d of etat.docs) grille.append(vignetteDocument(d));
    // Les cartes sont CONNECTÉES : l'observateur peut décider lesquelles charger (200 px autour
    // du volet), sans provoquer la rafale de requêtes du chargement paresseux natif seul.
    for (const image of grille.querySelectorAll('.vignette-image[data-src]')) observerImage(image);
  } else {
    for (const f of dossiers) corps.append(ligneDossier(f));
    for (const d of etat.docs) corps.append(ligneDocument(d));
  }

  const visible = dossiers.length + etat.docs.length;
  const vide = $('[data-vide]');
  vide.hidden = visible > 0;
  vide.textContent = etat.q ? `Aucun résultat pour « ${etat.q} ».` : 'Ce dossier est vide.';
  $('[data-compte]').textContent = `${pluriel(etat.total, 'document')}`
    + (dossiers.length ? ` · ${pluriel(dossiers.length, 'dossier')}` : '');
  // Nombre total que « Tout le résultat filtré » vise : c'est le total de la MÊME requête de liste.
  const barreMasse = boite('[data-barre-masse]');
  if (barreMasse) barreMasse.dataset.total = String(etat.total);
  for (const th of hote.querySelectorAll('th[data-tri]')) {
    th.setAttribute('aria-sort', th.dataset.tri === etat.triCol ? (etat.triSens > 0 ? 'ascending' : 'descending') : 'none');
  }
  majSelection();
  appliquerColonnes();
  explorerSuite();
}

function ligneDossier(f) {
  const tr = el('tr', { 'data-testid': 'arbre-dossier', 'data-chemin': f.chemin });
  // Vrai lien : le dossier s'ouvre aussi au clavier, au clic milieu et dans un nouvel onglet. Le
  // clic est intercepté pour la navigation client (sans rechargement de la page).
  const nom = el('a', {
    class: 'nom-lien', href: `/documents?dossier=${encodeURIComponent(f.chemin)}`,
    title: f.libelle, text: f.libelle,
  });
  nom.addEventListener('click', (e) => { e.preventDefault(); naviguer(f.chemin); });
  tr.append(el('td', { class: 'col-sel' }), el('td', { class: 'col-ico' }, iconeDossier()), el('td', { class: 'col-nom' }, nom),
    // Date du document le plus récent du dossier, calculée par le serveur (aucune requête par dossier).
    el('td', { class: 'col-date', text: dateFr(f.date), 'data-colonne': 'date' }),
    el('td', { class: 'col-emet', 'data-colonne': 'emetteur' }), el('td', { class: 'col-cat', 'data-colonne': 'type' }),
    el('td', { class: 'col-statut', 'data-colonne': 'statut' }),
    el('td', { class: 'col-taille', text: pluriel(f.compte || 0, 'élément'), 'data-colonne': 'taille' }),
    el('td', { class: 'col-dossier', 'data-colonne': 'dossier', text: dossierParent(f.chemin) }),
    el('td', { class: 'col-actions' }));
  tr.addEventListener('dblclick', () => naviguer(f.chemin));
  return tr;
}

function ligneDocument(d) {
  const choisie = etat.selection.has(d.id);
  const tr = el('tr', {
    'data-id': d.id, // `ligne-<id>` : repère historique de la bibliothèque ; le repère Documents
    // `explorateur-document-<id>` vit sur la cellule du nom, visible et cliquable.
    'data-testid': `ligne-${d.id}`, 'aria-selected': choisie ? 'true' : 'false',
  });
  const coche = el('input', {
    type: 'checkbox', class: 'sel-case', 'data-case': d.id, checked: choisie,
    // Rattachement au formulaire de masse par l'attribut HTML `form` : la case part avec « Appliquer »
    // sans imbriquer un formulaire dans le tableau.
    form: 'formulaire-masse', name: 'documents[]', value: d.id,
    'data-testid': `coche-doc-${d.id}`,
    'aria-label': `Sélectionner ${d.titre || d.nom}`,
  });
  coche.addEventListener('click', (e) => e.stopPropagation());
  coche.addEventListener('change', () => basculerSelection(d.id, coche.checked));

  // Le Nom est la SEULE valeur qui peut s'ellipser : `title` donne toujours le libellé affiché complet.
  const nom = el('a', { class: 'nom-lien', href: '#', title: d.titre || d.nom, text: d.titre || d.nom });
  nom.addEventListener('click', (e) => { e.preventDefault(); e.stopPropagation(); selectionnerSeul(d.id); });
  const cellNom = el('td', { class: 'col-nom', 'data-colonne': 'titre', 'data-testid': `explorateur-document-${d.id}` }, [nom]);
  if (d.dossier) cellNom.append(el('span', { class: 'nom-sous', text: lisible(d.dossier).replace(/\//g, ' › ') }));

  const menu = boutonMenu(d);
  tr.append(
    el('td', { class: 'col-sel' }, coche), el('td', { class: 'col-ico' }, iconeFichier(d.nom)), cellNom,
    el('td', { class: 'col-date', text: dateFr(d.date), 'data-colonne': 'date' }),
    el('td', { class: 'col-emet', text: d.emetteur || '', 'data-colonne': 'emetteur' }),
    el('td', { class: 'col-cat', text: d.type || '', 'data-colonne': 'type' }),
    el('td', { class: 'col-statut', 'data-colonne': 'statut' }, badgeStatut(d.statut)),
    el('td', { class: 'col-taille', text: taille(d.taille), 'data-colonne': 'taille' }),
    el('td', { class: 'col-dossier', 'data-colonne': 'dossier', text: d.dossier || '' }),
    el('td', { class: 'col-actions' }, menu),
  );
  tr.addEventListener('click', (e) => {
    if (e.target.closest('a, input, button, fluent-button')) return;
    selectionnerSeul(d.id);
  });
  tr.addEventListener('dblclick', (e) => {
    if (e.target.closest('a, input, button, fluent-button')) return;
    ouvrir(d.id);
  });
  return tr;
}

function vignetteDocument(d) {
  const article = el('article', {
    class: `vignette${etat.selection.has(d.id) ? ' choisie' : ''}`, 'data-id': d.id,
    'data-testid': `explorateur-vignette-${d.id}`, tabindex: '0',
  });
  // Cadre à RATIO FIXE : la vignette réelle de la première page (route existante `/documents/{id}/miniature`),
  // chargée paresseusement. L'icône du type n'est posée QUE si la miniature n'existe pas (erreur 404) ;
  // une miniature absente est alors demandée au job court, sans bloquer l'écran.
  const cadre = el('div', { class: 'vignette-cadre' });
  // Le repli est fabriqué SEULEMENT s'il sert : une vignette présente ne paie ni l'icône ni son SVG.
  const repli = el('span', { class: 'vignette-repli', hidden: true });
  cadre.append(repli);
  const montrerRepli = () => {
    if (!repli.firstChild) repli.append(iconeFichier(d.nom, 48));
    repli.hidden = false;
  };
  if (d.miniature && d.miniature_disponible !== false) {
    // `loading="lazy"` ET IntersectionObserver : sur un dossier de 100 pièces, le navigateur
    // téléchargeait ~50 vignettes « proches » d'un coup et saturait le serveur. L'observateur ne
    // pose `src` qu'à 200 px du volet visible, puis se retire.
    const image = el('img', {
      class: 'vignette-image', alt: '', loading: 'lazy', decoding: 'async',
      'data-vignette-image': d.id, 'data-src': d.miniature,
    });
    image.addEventListener('load', () => { repli.hidden = true; });
    image.addEventListener('error', () => {
      image.remove();
      montrerRepli();
      demanderMiniature(d.id);
    });
    cadre.append(image);
  } else if (etat.vue === 'vignettes') {
    // Aucune vignette en cache : repli immédiat, et demande de fabrication hors requête. En vue
    // Liste, aucune demande n'est faite : la vignette ne sert pas.
    montrerRepli();
    demanderMiniature(d.id);
  }
  const titre = el('div', { class: 'vignette-titre' }, [
    el('span', { class: 'vignette-nom', title: d.titre || d.nom, text: d.titre || d.nom }),
    boutonMenu(d),
  ]);
  article.append(cadre, titre,
    el('span', { class: 'vignette-meta', text: [d.type, dateFr(d.date)].filter(Boolean).join(' · ') }));
  article.addEventListener('click', (e) => { if (!e.target.closest('button, fluent-button')) selectionnerSeul(d.id); });
  article.addEventListener('dblclick', (e) => { if (!e.target.closest('button, fluent-button')) ouvrir(d.id); });
  article.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { e.preventDefault(); ouvrir(d.id); }
    if (e.key === ' ') { e.preventDefault(); basculerSelection(d.id, !etat.selection.has(d.id)); }
  });
  return article;
}

/**
 * Les miniatures absentes sont demandées PAR LOT (une seule mutation CSRF, puis renouvellement du
 * jeton) : le job court `php tools/tache.php miniatures` les fabrique hors requête. L'icône de repli
 * reste affichée en attendant — jamais un cadre vide ni une erreur bloquante.
 */
let observateurImages = null;
function observerImage(image) {
  if (!('IntersectionObserver' in window)) {
    image.src = image.dataset.src;
    return;
  }
  if (observateurImages === null) {
    observateurImages = new IntersectionObserver((entrees) => {
      for (const entree of entrees) {
        if (!entree.isIntersecting) continue;
        const img = entree.target;
        if (img.dataset.src) {
          img.src = img.dataset.src;
          img.removeAttribute('data-src');
        }
        observateurImages.unobserve(img);
      }
    }, { root: $('[data-liste-hote]'), rootMargin: '200px 0px' });
  }
  observateurImages.observe(image);
}

const miniaturesAbsentes = new Set();
let minuterieMiniatures = null;
function demanderMiniature(id) {
  miniaturesAbsentes.add(Number(id));
  clearTimeout(minuterieMiniatures);
  minuterieMiniatures = setTimeout(async () => {
    const ids = [...miniaturesAbsentes];
    miniaturesAbsentes.clear();
    if (!ids.length) return;
    try {
      await poster('/miniatures', { ids });
    } catch {
      // La file est un confort : l'écran garde son repli lisible et le prochain affichage réessaiera.
    }
  }, 600);
}

function vignetteDossier(f) {
  const article = el('article', { class: 'vignette', 'data-testid': 'arbre-dossier', 'data-chemin': f.chemin, tabindex: '0' });
  // Même cadre à ratio fixe qu'un document : la carte d'un dossier n'est jamais une boîte vide.
  article.append(el('div', { class: 'vignette-cadre' }, el('span', { class: 'vignette-repli' }, iconeDossier(64))),
    el('div', { class: 'vignette-titre' }, el('span', { class: 'vignette-nom', title: f.libelle, text: f.libelle })),
    el('span', { class: 'vignette-meta', text: pluriel(f.compte || 0, 'élément') }));
  article.addEventListener('click', () => naviguer(f.chemin));
  article.addEventListener('keydown', (e) => { if (e.key === 'Enter') naviguer(f.chemin); });
  return article;
}

function boutonMenu(d) {
  // Bouton Bootstrap sobre (pas un composant Fluent) : sur 100 pièces, l'upgrade de 100 éléments
  // personnalisés coûtait l'essentiel du temps de rendu mesuré. Les 7 actions restent dans le menu
  // porté hors du tableau (R2), inchangé.
  const menu = el('button', {
    type: 'button', class: 'btn btn-sm btn-outline-secondary bouton-menu',
    'aria-label': `Actions pour ${d.titre || d.nom}`,
    'data-menu': d.id, 'data-testid': `menu-ligne-${d.id}`,
  });
  menu.append(el('span', { class: 'sr', 'data-testid': `documents-menu-${d.id}`, text: 'Actions' }));
  menu.append(svg('<svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true"><circle cx="4" cy="10" r="1.5" fill="currentColor"/><circle cx="10" cy="10" r="1.5" fill="currentColor"/><circle cx="16" cy="10" r="1.5" fill="currentColor"/></svg>'));
  menu.addEventListener('click', (e) => { e.stopPropagation(); ouvrirMenuLigne(d.id, menu); });
  return menu;
}

/* ---------- sélection multiple ---------- */
function basculerSelection(id, coche) {
  if (coche) etat.selection.add(id); else etat.selection.delete(id);
  synchroniserSelection();
  if (coche) chargerFiche(id);
}
function selectionnerSeul(id) {
  etat.selection.clear();
  etat.selection.add(id);
  synchroniserSelection();
  majUrlDocument(id);
  chargerFiche(id);
}
/**
 * L'URL porte le document ouvert (`?doc=`) : un lien copié, un rafraîchissement ou le retour depuis la
 * fiche rouvre le même volet. Le paramètre est reconstruit en DERNIER pour rester lisible, et la
 * navigation de dossier, elle, le retire (le dossier est alors le seul contexte).
 */
function majUrlDocument(id) {
  const p = new URLSearchParams(location.search);
  p.delete('doc');
  if (id) p.set('doc', String(id));
  const requete = p.toString();
  history.replaceState(null, '', `${location.pathname}${requete ? `?${requete}` : ''}`);
}
function synchroniserSelection() {
  for (const tr of hote.querySelectorAll('tr[data-id]')) {
    const id = Number(tr.dataset.id);
    tr.setAttribute('aria-selected', etat.selection.has(id) ? 'true' : 'false');
    const coche = tr.querySelector('input[data-case]');
    if (coche) coche.checked = etat.selection.has(id);
  }
  for (const v of hote.querySelectorAll('.vignette[data-id]')) {
    v.classList.toggle('choisie', etat.selection.has(Number(v.dataset.id)));
  }
  majSelection();
}
function majSelection() {
  const n = etat.selection.size;
  $('[data-selection-info]').textContent = n === 0 ? '' : (n === 1 ? '1 sélectionné' : `${n} sélectionnés`);
  for (const b of hote.querySelectorAll('[data-sel]')) {
    // Modèle SharePoint : les commandes restent dans la barre, grisées tant que la sélection ne permet pas l'action.
    b.hidden = false;
    const cmd = b.dataset.cmd;
    const seul = cmd === 'telecharger' || cmd === 'renommer';
    b.toggleAttribute('disabled', n === 0 || (seul && n !== 1));
  }
  const tout = $('[data-selection-tout]');
  const total = etat.docs.length;
  const choisis = etat.docs.filter((d) => etat.selection.has(d.id)).length;
  tout.checked = total > 0 && choisis === total;
  tout.indeterminate = choisis > 0 && choisis < total;
  // La barre groupée n'apparaît qu'avec une sélection (recette rc1) et le nombre visé est ANNONCÉ
  // avant d'appliquer, exactement comme la bibliothèque historique.
  const barreMasse = boite('[data-barre-masse]');
  if (barreMasse) barreMasse.hidden = n === 0 && !nombreViseMasse();
  majConfirmationMasse();
}

/* ---------- modification en masse ---------- */
function nombreViseMasse() {
  const tout = boite('[data-masse-tout-resultat]');
  if (tout && tout.checked) return Number(boite('[data-barre-masse]')?.dataset.total || 0);
  return etat.selection.size;
}
function majConfirmationMasse() {
  const p = boite('[data-masse-confirmation]');
  if (!p) return;
  const n = nombreViseMasse();
  const action = boite('[data-masse-action]');
  const libelle = action && action.value ? (action.options[action.selectedIndex]?.textContent || '') : '';
  p.textContent = n === 0
    ? 'Sélectionnez des documents, puis une action : le nombre sera annoncé avant d’appliquer.'
    : `${pluriel(n, 'document')} — ${libelle}`.trim();
}
boite('[data-masse-tout-resultat]')?.addEventListener('change', majConfirmationMasse);
boite('[data-masse-action]')?.addEventListener('change', majConfirmationMasse);
boite('[data-formulaire-masse]')?.addEventListener('submit', () => {
  // « Tout le résultat filtré » est résolu par le SERVEUR avec exactement les filtres de la liste :
  // on les pose au dernier moment, pour ne jamais figer dans le gabarit un état périmé.
  const formulaire = boite('[data-formulaire-masse]');
  const poser = (nom, valeur) => {
    const champ = formulaire?.querySelector(`[data-masse-filtre="${nom}"]`);
    if (champ) champ.value = valeur === null || valeur === undefined ? '' : String(valeur);
  };
  poser('vue', etat.vueId > 0 ? etat.vueId : '');
  poser('dossier', etat.dossier);
  for (const cle of ['type', 'emetteur', 'annee', 'statut', 'etiquette', 'de', 'a', 'champ_cle', 'champ_op', 'champ_valeur']) {
    poser(cle, etat.filtres[cle]);
  }
});

/* ---------- navigation ---------- */
function naviguer(chemin) {
  etat.dossier = normaliserChemin(chemin);
  // Le voile de dépôt GLOBAL lit le dossier courant sur ce même nœud : il suit la navigation interne.
  hote.dataset.dossier = etat.dossier;
  etat.q = '';
  etat.transverse = false;   // un clic sur un dossier reprend la vue directe du dossier
  $('[data-recherche]').value = '';
  etat.selection.clear();
  curseur = -1;
  viderDetails();
  history.replaceState(null, '', etat.dossier ? `?dossier=${encodeURIComponent(etat.dossier)}` : location.pathname);
  charger();
}

/**
 * Lien « Droits du dossier » du dossier ACTIF, résolu par le SERVEUR (id réel de l'ACL, jamais une
 * valeur du navigateur) et livré avec l'arbre du dossier. Absent pour un compte sans droit de
 * gestion : le serveur ne rend rien, le lien existant est retiré.
 *
 * @param {{url?: string}|null} droits
 */
function appliquerDroitsDossier(droits) {
  const nav = hote.querySelector('.nav-gauche');
  if (!nav) return;
  const url = droits && typeof droits.url === 'string' ? droits.url : '';
  let lien = nav.querySelector('[data-testid="lien-droits-dossier"]');
  if (url === '') {
    if (lien) lien.remove();
    return;
  }
  if (!lien) {
    lien = el('a', { class: 'btn btn-sm btn-outline-secondary nav-droits', 'data-testid': 'lien-droits-dossier', text: 'Droits du dossier' });
    nav.append(lien);
  }
  lien.setAttribute('href', url);
}

/* ---------- détails ---------- */
function viderDetails() {
  arreterApercu();
  etat.fiche = null; etat.ficheId = null;
  $('[data-details]').classList.add('ferme');
  $('[data-details-vide]').hidden = false;
  $('[data-details-plein]').hidden = true;
  const zoneChamps = $('[data-details-champs]');
  if (zoneChamps) zoneChamps.replaceChildren();
  $('[data-details-vide] p').textContent = 'Sélectionnez un fichier pour afficher son aperçu et ses propriétés.';
}

/**
 * Formulaire des champs personnalisés du TYPE, dans le volet de détails : libellé au-dessus, champ
 * borné à la largeur du volet, un seul bouton primaire en pied de formulaire (R1/R5/R6). Les options
 * viennent de la liste nommée résolue par le serveur ; une valeur retirée reste proposée et marquée
 * pour que le document ne perde jamais ce qu'il porte.
 */
function construireFormulaireChamps(f) {
  const form = el('form', { method: 'post', action: '/documents/champ', 'data-testid': 'formulaire-champs' });
  form.append(
    el('input', { type: 'hidden', name: 'csrf', value: etat.csrf }),
    el('input', { type: 'hidden', name: 'doc', value: f.id }),
    el('h3', { class: 'details-section', text: 'Champs personnalisés' }),
  );
  for (const c of f.champs_formulaire || []) {
    const cle = String(c.cle);
    const id = `champ-${cle}`;
    const label = el('label', { class: 'form-label small mb-1', for: id, text: c.nom || cle });
    if (c.obligatoire) {
      label.append(' ', el('span', {
        class: 'chip badge text-bg-warning', 'data-testid': `saisie-champ-${cle}-obligatoire`, text: 'obligatoire',
      }));
    }
    const bloc = el('div', { class: 'champ-details mb-2' }, [label]);
    const valeur = c.valeur === null || c.valeur === undefined ? '' : String(c.valeur);
    let champ;
    if (c.nature === 'liste' || c.nature === 'booleen') {
      champ = el('select', {
        class: 'form-select form-select-sm', id, name: `champ[${cle}]`, 'data-testid': `saisie-champ-${cle}`,
      });
      champ.append(option('', '—'));
      const options = c.nature === 'booleen' ? ['oui', 'non'] : (c.options || []).map(String);
      let trouve = valeur === '';
      for (const o of options) {
        const opt = option(o, c.nature === 'booleen' ? (o === 'oui' ? 'Oui' : 'Non') : o);
        if (valeur === o) { opt.selected = true; trouve = true; }
        champ.append(opt);
      }
      if (!trouve) {
        const opt = option(valeur, `${valeur} (valeur retirée)`);
        opt.selected = true;
        opt.setAttribute('data-testid', `saisie-champ-${cle}-retiree`);
        champ.append(opt);
      }
    } else {
      const type = c.nature === 'date' ? 'date'
        : c.nature === 'nombre' || c.nature === 'montant' ? 'number'
          : c.nature === 'url' || c.nature === 'lien' ? 'url' : 'text';
      champ = el('input', {
        class: 'form-control form-control-sm', id, name: `champ[${cle}]`, type,
        step: c.nature === 'montant' ? '0.01' : c.nature === 'nombre' ? 'any' : null,
        value: valeur, 'data-testid': `saisie-champ-${cle}`,
      });
    }
    bloc.append(champ);
    form.append(bloc);
  }
  form.append(el('button', {
    class: 'btn btn-sm btn-primary', type: 'submit', 'data-testid': 'action-enregistrer-champs', text: 'Enregistrer',
  }));

  return form;
}

async function chargerFiche(id) {
  const mon = ++jetonFiche;
  try {
    const f = await json(`/document/${id}`);
    if (mon !== jetonFiche) return;
    etat.fiche = f; etat.ficheId = id;
    $('[data-details]').classList.remove('ferme');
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
    // Les champs DÉFINIS du type s'éditent dans le volet (route existante `/documents/champ`) : le
    // serveur relit et réécrit le `.meta.json` voisin. Les valeurs sans définition restent lisibles
    // en clair, jamais perdues ni masquées.
    const zoneChamps = $('[data-details-champs]');
    zoneChamps.replaceChildren();
    if (Array.isArray(f.champs_formulaire) && f.champs_formulaire.length > 0) {
      zoneChamps.append(construireFormulaireChamps(f));
    }
    const definies = new Set((f.champs_formulaire || []).map((c) => String(c.cle)));
    // `champs` est écrit par le Socle tantôt en liste d'objets, tantôt en objet clé → valeur : les
    // deux formes sont rendues, jamais une exception au milieu du volet.
    const champs = Array.isArray(f.champs)
      ? f.champs
      : Object.entries(f.champs && typeof f.champs === 'object' ? f.champs : {})
        .map(([cle, valeur]) => ({ cle, libelle: cle, valeur }));
    for (const c of champs) {
      if (definies.has(String(c.cle ?? ''))) continue;
      ligne(c.libelle || c.nom || c.cle || 'Champ', String(c.valeur ?? ''));
    }
    ligne('Taille', taille(f.taille));
    ligne('Emplacement', el('span', { 'data-testid': 'apercu-chemin', text: lisible(f.chemin).replace(/\//g, ' › ') }));
    await rendreApercu($('[data-details-apercu]'), f, true);
  } catch (e) {
    if (mon !== jetonFiche) return;
    etat.fiche = null; etat.ficheId = null;
    $('[data-details]').classList.remove('ferme');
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
async function ouvrir(id) {
  if (etat.ficheId !== id || etat.fiche === null) await chargerFiche(id);
  const f = etat.fiche;
  if (!f) return;
  visionneuse.hidden = false;
  visionneuse.querySelector('[data-visionneuse-icone]').replaceChildren(iconeFichier(f.nom, 24));
  visionneuse.querySelector('[data-visionneuse-nom]').textContent = f.titre || f.nom;
  await rendreApercu(visionneuse.querySelector('[data-visionneuse-corps]'), f, false);
}
function fermerVisionneuse() {
  visionneuse.hidden = true;
  visionneuse.querySelector('[data-visionneuse-corps]').replaceChildren();
  if (etat.fiche) rendreApercu($('[data-details-apercu]'), etat.fiche, true);
}
visionneuse.querySelector('[data-visionneuse-fermer]').addEventListener('click', fermerVisionneuse);
visionneuse.querySelector('[data-visionneuse-telecharger]').addEventListener('click', () => { if (etat.fiche) location.href = etat.fiche.rendu.fichier; });
visionneuse.querySelector('[data-visionneuse-fiche]').addEventListener('click', () => { if (etat.fiche) location.href = `/documents/${etat.fiche.id}`; });
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && !visionneuse.hidden) fermerVisionneuse();
});

/* ---------- menus « … » et « Nouveau » (portés hors du tableau) ---------- */
function placerMenu(menu, ancre) {
  menu.hidden = false;
  const r = ancre.getBoundingClientRect();
  const largeur = menu.offsetWidth;
  const hauteur = menu.offsetHeight;
  let gauche = Math.min(r.right - largeur, window.innerWidth - largeur - 8);
  gauche = Math.max(8, gauche);
  let haut = r.bottom + 4;
  if (haut + hauteur > window.innerHeight - 8) haut = Math.max(8, r.top - hauteur - 4);
  menu.style.left = `${Math.round(gauche)}px`;
  menu.style.top = `${Math.round(haut)}px`;
}
function fermerMenus() {
  boite('[data-menu-ligne]').hidden = true;
  boite('[data-menu-nouveau]').hidden = true;
  const vues = boite('[data-menu-vues]');
  if (vues) {
    vues.hidden = true;
    const bouton = vues.closest('[data-menu-commandes]')?.querySelector('[data-cmd="vues"]');
    if (bouton) bouton.setAttribute('aria-expanded', 'false');
  }
  menuCible = null;
}

/** Menu « Vues » de la barre de commandes : ancré à son bouton (position absolue, pas de calcul fixe). */
function basculerMenuVues(ancre) {
  const menu = boite('[data-menu-vues]');
  const etaitFerme = menu.hidden;
  fermerMenus();
  menu.hidden = !etaitFerme;
  ancre.setAttribute('aria-expanded', String(etaitFerme));
}

/** Boîte « Enregistrer cette vue » : les filtres affichés deviennent une vue nommée. */
function ouvrirVue() {
  const dialogue = boite('[data-boite-vue]');
  const formulaire = dialogue.querySelector('[data-formulaire-vue]');
  // Les filtres affichés viennent de l'URL (facettes et champ personnalisé) et de l'état local ;
  // ils priment sur le pré-remplissage d'une vue active. La vue enregistrée les rejouera telle quelle.
  const url = new URLSearchParams(location.search);
  for (const cle of ['type', 'emetteur', 'de', 'a', 'etiquette', 'champ_cle', 'champ_op', 'champ_valeur']) {
    const valeur = url.get(cle) ?? etat.filtres[cle];
    if (valeur === null || valeur === undefined || valeur === '') continue;
    const champ = formulaire.querySelector(`[data-filtre-vue="${cle}"]`);
    if (champ) champ.value = String(valeur);
  }
  dialogue.showModal();
  const nom = dialogue.querySelector('[data-testid="nom-nouvelle-vue"]');
  if (nom) nom.focus();
}
function elementMenu(libelle, action, testid, options = {}) {
  const b = el('button', { type: 'button', role: 'menuitem', text: libelle, 'data-testid': testid });
  if (options.classe) b.className = options.classe;
  b.addEventListener('click', () => { fermerMenus(); action(); });
  return b;
}
function ouvrirMenuLigne(id, ancre) {
  const d = etat.docs.find((x) => Number(x.id) === Number(id));
  if (!d) return;
  const menu = boite('[data-menu-ligne]');
  menu.replaceChildren(
    elementMenu('Ouvrir', () => ouvrir(id), `ligne-${id}-ouvrir`),
    elementMenu('Télécharger', () => { location.href = `/documents/${id}/fichier`; }, `ligne-${id}-telecharger`),
    elementMenu('Partager', () => ouvrirPartager(id), `ligne-${id}-partager`),
    elementMenu('Historique des versions', () => ouvrirVersions(id), `ligne-${id}-historique`),
    elementMenu('Déplacer', () => { selectionnerSeul(id); ouvrirDeplacer(); }, `ligne-${id}-deplacer`),
    elementMenu('Renommer', () => { selectionnerSeul(id); ouvrirRenommer(); }, `ligne-${id}-renommer`),
    el('div', { class: 'menu-separateur', role: 'separator' }),
    elementMenu('Supprimer', () => { selectionnerSeul(id); ouvrirSupprimer(); }, `ligne-${id}-supprimer`),
  );
  menuCible = id;
  placerMenu(menu, ancre);
}
function basculerMenuNouveau(ancre) {
  const menu = boite('[data-menu-nouveau]');
  const etaitFerme = menu.hidden;
  fermerMenus();
  if (etaitFerme) placerMenu(menu, ancre);
}
document.addEventListener('click', (e) => {
  if (e.target.closest('[data-menu-ligne], [data-menu-nouveau], [data-menu-vues], [data-menu-commandes], [data-menu], [data-cmd="nouveau"], [data-cmd="vues"]')) return;
  fermerMenus();
});
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') fermerMenus(); });
document.addEventListener('scroll', fermerMenus, true);

/* ---------- boîtes de dialogue ---------- */
function ouvrirBoite(sel) {
  const b = boite(sel);
  if (b && !b.open) b.showModal();
}
function fermerBoite(b) { if (b && b.open) b.close(); }
for (const b of document.querySelectorAll('[data-fermer-boite]')) {
  b.addEventListener('click', () => fermerBoite(b.closest('dialog')));
}
for (const d of document.querySelectorAll('dialog.boite')) {
  d.addEventListener('click', (e) => { if (e.target === d) d.close(); });
}
function erreurBoite(sel, message) {
  const p = boite(sel);
  if (!p) return;
  p.hidden = false;
  p.textContent = message;
}
function cacherErreurs() {
  for (const p of document.querySelectorAll('.boite-erreur')) { p.hidden = true; p.textContent = ''; }
}
function recharger() { location.reload(); }

function ouvrirDossier() {
  cacherErreurs();
  boite('[data-dossier-parent]').textContent = etat.dossier ? lisible(etat.dossier).replace(/\//g, ' › ') : 'Documents';
  const form = boite('[data-formulaire-dossier]');
  form.querySelector('input[name="nom"]').value = '';
  ouvrirBoite('[data-boite-dossier]');
  form.querySelector('input[name="nom"]').focus();
}
boite('[data-formulaire-dossier]').addEventListener('submit', async (e) => {
  e.preventDefault();
  const form = e.currentTarget;
  const nom = form.querySelector('input[name="nom"]').value.trim();
  if (nom === '') { erreurBoite('[data-erreur-dossier]', 'Le nom du dossier est requis.'); return; }
  try {
    await poster('/dossier', { dossier: etat.dossier, nom });
    fermerBoite(boite('[data-boite-dossier]'));
    recharger();
  } catch (err) {
    erreurBoite('[data-erreur-dossier]', `Création impossible : ${err.message}`);
  }
});

let idRenommer = null;
function ouvrirRenommer() {
  const id = [...etat.selection][0];
  const d = etat.docs.find((x) => Number(x.id) === Number(id));
  if (!d) return;
  cacherErreurs();
  idRenommer = id;
  boite('[data-renommer-aide]').textContent = d.nom;
  const form = boite('[data-formulaire-renommer]');
  form.querySelector('input[name="nom"]').value = d.titre || d.nom;
  ouvrirBoite('[data-boite-renommer]');
  form.querySelector('input[name="nom"]').select();
}
boite('[data-formulaire-renommer]').addEventListener('submit', async (e) => {
  e.preventDefault();
  if (idRenommer === null) return;
  const nom = e.currentTarget.querySelector('input[name="nom"]').value.trim();
  if (nom === '') { erreurBoite('[data-erreur-renommer]', 'Le nom du fichier est requis.'); return; }
  try {
    await poster('/renommer', { id: idRenommer, nom });
    fermerBoite(boite('[data-boite-renommer]'));
    recharger();
  } catch (err) {
    erreurBoite('[data-erreur-renommer]', `Renommage impossible : ${err.message}`);
  }
});

async function ouvrirDeplacer() {
  if (etat.selection.size === 0) return;
  cacherErreurs();
  boite('[data-deplacer-aide]').textContent = `${pluriel(etat.selection.size, 'élément')} à déplacer.`;
  const select = boite('[data-formulaire-deplacer]').querySelector('select[name="cible"]');
  select.replaceChildren(option('', 'Documents (racine)'));
  try {
    const d = await json('/dossiers');
    for (const dossier of d.dossiers || []) {
      select.append(option(dossier.chemin, `${'— '.repeat(Math.max(0, dossier.profondeur - 1))}${dossier.libelle}`));
    }
  } catch (err) {
    erreurBoite('[data-erreur-deplacer]', `Dossiers indisponibles : ${err.message}`);
  }
  select.value = etat.dossier;
  ouvrirBoite('[data-boite-deplacer]');
}
boite('[data-formulaire-deplacer]').addEventListener('submit', async (e) => {
  e.preventDefault();
  const cible = e.currentTarget.querySelector('select[name="cible"]').value;
  try {
    await poster('/deplacer', { ids: [...etat.selection], cible });
    fermerBoite(boite('[data-boite-deplacer]'));
    recharger();
  } catch (err) {
    erreurBoite('[data-erreur-deplacer]', `Déplacement impossible : ${err.message}`);
  }
});

function ouvrirSupprimer() {
  if (etat.selection.size === 0) return;
  cacherErreurs();
  boite('[data-supprimer-aide]').textContent = `${pluriel(etat.selection.size, 'élément')} sélectionné(s).`;
  ouvrirBoite('[data-boite-supprimer]');
}
boite('[data-formulaire-supprimer]').addEventListener('submit', async (e) => {
  e.preventDefault();
  try {
    await poster('/supprimer', { ids: [...etat.selection] });
    fermerBoite(boite('[data-boite-supprimer]'));
    recharger();
  } catch (err) {
    erreurBoite('[data-erreur-supprimer]', `Suppression impossible : ${err.message}`);
  }
});

function ouvrirPartager(id) {
  const fiche = etat.fiche && Number(etat.fiche.id) === Number(id) ? etat.fiche : etat.docs.find((x) => Number(x.id) === Number(id));
  const lien = `${location.origin}/documents/${id}`;
  const input = boite('[data-partager-lien]');
  input.value = lien;
  boite('[data-partager-succes]').hidden = true;
  boite('[data-partager-aide]').textContent = fiche
    ? `Lien interne de « ${fiche.titre || fiche.nom} ». Les droits du destinataire restent ceux de la GED.`
    : 'Copiez ce lien interne. Les droits du destinataire restent ceux de la GED.';
  ouvrirBoite('[data-boite-partager]');
}
boite('[data-partager-copier]').addEventListener('click', async () => {
  const input = boite('[data-partager-lien]');
  input.select();
  try {
    await navigator.clipboard.writeText(input.value);
  } catch {
    document.execCommand('copy');   // repli local quand le presse-papiers est refusé
  }
  boite('[data-partager-succes]').hidden = false;
});

async function ouvrirVersions(id) {
  const liste = boite('[data-versions-liste]');
  liste.replaceChildren(el('li', { class: 'versions-vide', text: 'Chargement…' }));
  boite('[data-versions-aide]').textContent = '';
  ouvrirBoite('[data-boite-versions]');
  try {
    const d = await json(`/document/${id}/versions`);
    boite('[data-versions-aide]').textContent = d.titre || d.nom || '';
    liste.replaceChildren();
    if (!(d.versions || []).length) {
      liste.append(el('li', { class: 'versions-vide', text: 'Aucune version archivée pour ce document.' }));
      return;
    }
    for (const v of d.versions) {
      const lien = el('a', { href: v.url, text: 'Télécharger' });
      liste.append(el('li', {}, [
        el('span', { text: `Version ${v.numero} · ${v.date} · ${taille(v.taille)}` }),
        lien,
      ]));
    }
  } catch (err) {
    liste.replaceChildren(el('li', { class: 'versions-vide', text: `Historique indisponible : ${err.message}` }));
  }
}

/* ---------- barre de commandes ---------- */
$('.barre-commandes').addEventListener('click', (e) => {
  const vue = e.target.closest('[data-vue]');
  if (vue) { changerVue(vue.dataset.vue); return; }
  const b = e.target.closest('[data-cmd]');
  if (!b) return;
  switch (b.dataset.cmd) {
    case 'nouveau': basculerMenuNouveau(b); break;
    case 'telecharger': {
      const id = [...etat.selection][0];
      if (id !== undefined) location.href = `/documents/${id}/fichier`;
      break;
    }
    case 'deplacer': ouvrirDeplacer(); break;
    case 'renommer': ouvrirRenommer(); break;
    case 'supprimer': ouvrirSupprimer(); break;
    case 'filtrer': basculerFiltres(); break;
    case 'vues': basculerMenuVues(b); break;
    case 'enregistrer-vue': fermerMenus(); ouvrirVue(); break;
    default: break;
  }
});
boite('[data-menu-vues]').addEventListener('click', (e) => {
  const tous = e.target.closest('[data-vue-tous]');
  if (!tous) return;
  fermerMenus();
  etat.vueId = 0;
  for (const cle of Object.keys(etat.filtres)) etat.filtres[cle] = null;
  etat.q = '';
  const champ = $('[data-recherche]');
  if (champ) champ.value = '';
  history.replaceState(null, '', etat.dossier ? `?dossier=${encodeURIComponent(etat.dossier)}` : location.pathname);
  charger();
});
boite('[data-menu-nouveau]').addEventListener('click', (e) => {
  const b = e.target.closest('[data-nouveau]');
  if (!b) return;
  fermerMenus();
  if (b.dataset.nouveau === 'dossier') ouvrirDossier();
  else boite('[data-champ-fichiers]').click();
});
boite('[data-champ-fichiers]').addEventListener('change', (e) => {
  envoyerFichiers(e.target.files);
  e.target.value = '';
});
$('[data-selection-tout]').addEventListener('change', (e) => {
  const cocher = e.currentTarget.checked;
  etat.selection.clear();
  if (cocher) for (const d of etat.docs) etat.selection.add(d.id);
  synchroniserSelection();
});

function changerVue(vue) {
  etat.vue = vue === 'vignettes' ? 'vignettes' : 'liste';
  for (const b of hote.querySelectorAll('[data-vue]')) {
    b.setAttribute('aria-pressed', String(b.dataset.vue === etat.vue));
  }
  rendreListe();
}

/* ---------- filtres (facettes serveur) ---------- */
const LIBELLES_FACETTES = { type: 'Catégorie', emetteur: 'Émetteur', annee: 'Année', statut: 'Statut', etiquettes: 'Étiquettes' };
function basculerFiltres() {
  const volet = $('[data-filtres]');
  const ouvrir = volet.hidden;
  volet.hidden = !ouvrir;
  hote.classList.toggle('filtres-ouverts', ouvrir);
  $('[data-cmd="filtrer"]').setAttribute('aria-pressed', String(ouvrir));
}
$('[data-filtres-fermer]').addEventListener('click', () => {
  $('[data-filtres]').hidden = true;
  hote.classList.remove('filtres-ouverts');
  $('[data-cmd="filtrer"]').setAttribute('aria-pressed', 'false');
});
$('[data-filtres-effacer]').addEventListener('click', () => {
  for (const cle of Object.keys(etat.filtres)) etat.filtres[cle] = null;
  charger();
});
function rendreFiltres() {
  const corps = $('[data-filtres-corps]');
  corps.replaceChildren();
  for (const [cle, libelle] of Object.entries(LIBELLES_FACETTES)) {
    const valeurs = etat.facettes[cle] || [];
    const groupe = el('section', { class: 'filtre-groupe' }, el('h3', { class: 'filtre-titre', text: libelle }));
    if (valeurs.length === 0) groupe.append(el('p', { class: 'filtre-vide', text: 'Aucune valeur' }));
    for (const entree of valeurs) {
      const valeur = String(entree.valeur);
      const libelleValeur = cle === 'statut'
        ? (valeur === 'valide' ? 'Validé' : valeur === 'a_controler' ? 'À contrôler' : lisible(valeur))
        : lisible(valeur);
      const input = el('input', {
        type: 'checkbox', 'data-facette': cle, value: valeur,
        checked: etat.filtres[cle] !== null && String(etat.filtres[cle]) === valeur,
      });
      input.addEventListener('change', () => {
        etat.filtres[cle] = input.checked ? valeur : null;
        charger();
      });
      groupe.append(el('label', { class: 'filtre-valeur' }, [
        input, el('span', { text: libelleValeur || '(vide)' }), el('span', { class: 'compte', text: String(entree.compte) }),
      ]));
    }
    corps.append(groupe);
  }
}

/* ---------- tri serveur ---------- */
for (const th of hote.querySelectorAll('th[data-tri]')) {
  th.addEventListener('click', () => {
    if (etat.triCol === th.dataset.tri) etat.triSens = -etat.triSens;
    else { etat.triCol = th.dataset.tri; etat.triSens = th.dataset.tri === 'date' || th.dataset.tri === 'taille' ? -1 : 1; }
    etat.triTouche = true;
    etat.selection.clear();
    synchroniserSelection();
    charger();
  });
}

/* ---------- recherche ---------- */
let minuterie = null;
$('[data-recherche]').addEventListener('input', (e) => {
  clearTimeout(minuterie);
  minuterie = setTimeout(() => {
    etat.q = e.target.value.trim();
    etat.transverse = false;   // une recherche explicite garde la sémantique transverse par `q`
    etat.selection.clear();
    curseur = -1;
    synchroniserSelection();
    viderDetails();
    charger();
  }, 300);
});
$('[data-recherche]').addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && e.target.value !== '') {
    e.target.value = '';
    etat.q = '';
    charger();
  }
});

/* ---------- clavier sur la liste ---------- */
const table = hote.querySelector('table[data-testid="explorateur-liste"]');
table.tabIndex = 0;
table.setAttribute('role', 'grid');
table.setAttribute('aria-label', 'Documents du dossier');
table.addEventListener('keydown', (e) => {
  if (e.target.closest('input, fluent-button')) return;
  const docs = etat.docs;
  if (docs.length === 0) return;
  if (e.key === 'Home') { e.preventDefault(); curseur = 0; }
  else if (e.key === 'End') { e.preventDefault(); curseur = docs.length - 1; }
  else if (e.key === 'ArrowDown') { e.preventDefault(); curseur = Math.min(docs.length - 1, curseur + 1); }
  else if (e.key === 'ArrowUp') { e.preventDefault(); curseur = Math.max(0, curseur - 1); }
  else if (e.key === 'Enter' && curseur >= 0) { e.preventDefault(); ouvrir(docs[curseur].id); return; }
  else if (e.key === ' ' && curseur >= 0) { e.preventDefault(); basculerSelection(docs[curseur].id, !etat.selection.has(docs[curseur].id)); return; }
  else return;
  const d = docs[Math.max(0, curseur)];
  selectionnerSeul(d.id);
  const ligne = hote.querySelector(`tr[data-id="${d.id}"]`);
  if (ligne) ligne.scrollIntoView({ block: 'nearest' });
});

/* ---------- arbre de navigation (Fluent tree, chargement paresseux) ---------- */
function noeud(f) {
  const item = el('fluent-tree-item', { 'data-chemin': f.chemin, title: lisible(f.chemin),
    // Repère stable d'un dossier dans l'arbre (même convention que l'ancienne bibliothèque).
    'data-testid': 'dossier-' + String(f.chemin).replace(/\//g, '-') });
  const ico = el('span', { slot: 'start' });
  ico.append(svg(`<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true">${DOSSIER}</svg>`));
  item.append(ico, document.createTextNode(f.libelle));
  const attente = el('fluent-tree-item', { slot: 'item' });
  attente.textContent = 'Chargement…';
  item.append(attente);
  let charge = false;
  item.addEventListener('toggle', async (e) => {
    if (e.target !== item || charge) return;
    // `expanded` n'est pas encore reflété quand l'événement `toggle` part : lire l'état dans le détail
    // de l'événement, sinon le nœud restait sur « Chargement… » à la première ouverture.
    const ouvert = e.detail ? e.detail.newState === 'open' : item.expanded;
    if (!ouvert) return;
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
  // Dépôt sur un dossier de l'arbre : même route d'ingestion que la liste.
  item.addEventListener('dragover', (e) => { e.preventDefault(); e.stopPropagation(); item.setAttribute('data-survol', ''); });
  item.addEventListener('dragleave', () => item.removeAttribute('data-survol'));
  item.addEventListener('drop', (e) => {
    e.preventDefault(); e.stopPropagation();
    item.removeAttribute('data-survol');
    envoyerFichiers(e.dataTransfer.files);
  });
  return item;
}
async function arbreRacine(donnees = null) {
  const t = $('[data-arbre]');
  t.replaceChildren();
  try {
    const d = donnees ?? await json('/arbre', { dossier: '' });
    const enfants = d.enfants || [];
    if (enfants.length === 0) { t.append(el('span', { class: 'filtre-vide', 'data-testid': 'arbre-vide', text: 'Aucun dossier' })); return; }
    for (const f of enfants) t.append(noeud(f));
  } catch (e) { t.textContent = `Dossiers indisponibles : ${e.message}`; }
}

/* ---------- glisser-déposer et progression ---------- */
const listeHote = $('[data-liste-hote]');
listeHote.addEventListener('dragover', (e) => {
  if (!e.dataTransfer || ![...e.dataTransfer.types].includes('Files')) return;
  e.preventDefault();
  listeHote.classList.add('depot-actif');
});
listeHote.addEventListener('dragleave', (e) => {
  if (e.relatedTarget && listeHote.contains(e.relatedTarget)) return;
  listeHote.classList.remove('depot-actif');
});
listeHote.addEventListener('drop', (e) => {
  e.preventDefault(); e.stopPropagation();
  listeHote.classList.remove('depot-actif');
  envoyerFichiers(e.dataTransfer.files);
});
// Hors zone de dépôt, le navigateur ne doit jamais ouvrir le fichier à la place de la GED.
document.addEventListener('dragover', (e) => { if (e.dataTransfer && [...e.dataTransfer.types].includes('Files')) e.preventDefault(); });
document.addEventListener('drop', (e) => { if (e.dataTransfer && [...e.dataTransfer.types].includes('Files')) e.preventDefault(); });

function progression(texte, pourcent) {
  const bandeau = boite('[data-progression]');
  bandeau.hidden = false;
  boite('[data-progression-texte]').textContent = texte;
  boite('[data-progression-barre]').value = Math.max(0, Math.min(100, Math.round(pourcent)));
}
boite('[data-progression-fermer]').addEventListener('click', () => { boite('[data-progression]').hidden = true; });

function envoyerFichiers(fichiers) {
  const liste = [...(fichiers || [])].filter((f) => f && f.size > 0);
  if (liste.length === 0) return;
  // Lot v3-depot-partout : le glisser-déposer de la bibliothèque passe par la couche GLOBALE, avec le
  // dossier COURANT. Le fichier va donc DANS ce dossier (destination=dossier) et n'est pas reclassé.
  // Repli sur l'ancien envoi si le module global n'est pas encore chargé : aucun geste ne se perd.
  if (window.GedDepot && typeof window.GedDepot.deposer === 'function') {
    window.GedDepot.deposer(liste, { dossier: etat.dossier });
    return;
  }
  progression(`Envoi de ${pluriel(liste.length, 'fichier')}…`, 0);
  const xhr = new XMLHttpRequest();
  xhr.open('POST', '/deposer');
  xhr.setRequestHeader('X-CSRF-Token', etat.csrf);
  xhr.upload.addEventListener('progress', (e) => {
    if (e.lengthComputable) progression(`Envoi de ${pluriel(liste.length, 'fichier')}… ${Math.round((e.loaded / e.total) * 100)} %`, (e.loaded / e.total) * 100);
  });
  xhr.addEventListener('load', async () => {
    await rafraichirJeton();
    const url = new URL(xhr.responseURL || '/deposer', location.origin);
    const recu = Number(url.searchParams.get('recu') || 0);
    const erreur = url.searchParams.get('erreur') || '';
    if (erreur !== '') {
      progression(`Dépôt refusé : ${erreur}`, 100);
      return;
    }
    progression(`${pluriel(recu, 'fichier')} reçu(s), en cours de lecture par la GED.`, 100);
    setTimeout(() => { boite('[data-progression]').hidden = true; }, 8000);
  });
  xhr.addEventListener('error', () => progression('Dépôt interrompu : le serveur n’a pas répondu.', 0));
  const corps = new FormData();
  for (const f of liste) corps.append('fichiers[]', f, f.name);
  xhr.send(corps);
}

/* ---------- démarrage ---------- */
// Une seule bibliothèque : la vue enregistrée, l'affichage (liste/vignettes) et le document ouvert
// viennent de l'URL ou du serveur. `/bibliotheque?vue=…&doc=…` arrive ici après la redirection 302.
// Les liens de l'accueil (« État du fonds », « Récents ») portent aussi leur filtre dans l'URL : on
// l'applique ICI, au chargement, et la vue est TRANSVERSE (tout le fonds, pas la racine du dossier).
const parametresDepart = new URLSearchParams(location.search);
etat.dossier = normaliserChemin(hote.dataset.dossier || parametresDepart.get('dossier') || '');
etat.csrf = hote.dataset.csrf || '';
etat.vueId = Number(hote.dataset.vueActive || parametresDepart.get('vue') || 0) || 0;
etat.docInitial = Number(hote.dataset.doc || parametresDepart.get('doc') || 0) || 0;
etat.recursif = parametresDepart.get('recursif') === '1';
etat.q = (parametresDepart.get('q') || '').trim().slice(0, 200);
if (etat.q !== '') {
  const champRecherche = $('[data-recherche]');
  if (champRecherche) champRecherche.value = etat.q;
  etat.transverse = true;
}
for (const cle of ['type', 'emetteur', 'annee', 'statut', 'etiquette', 'de', 'a', 'champ_cle', 'champ_op', 'champ_valeur']) {
  const valeur = (parametresDepart.get(cle) || '').trim();
  if (valeur !== '') {
    etat.filtres[cle] = cle === 'annee' ? Number.parseInt(valeur, 10) || null : valeur.slice(0, 190);
    etat.transverse = true;
  }
}
const triUrl = /^(titre|date|emetteur|type|statut|taille)_(asc|desc)$/.exec((parametresDepart.get('tri') || '').trim());
if (triUrl) {
  etat.triCol = triUrl[1];
  etat.triSens = triUrl[2] === 'asc' ? 1 : -1;
  etat.triTouche = true;
  etat.transverse = true;   // « Récents — Tout voir » : les documents de tout le fonds, pas la racine seule.
}

/** Premier écran rendu par le serveur : arbre du dossier + première page de la liste. */
function donneesInitiales() {
  const bloc = document.getElementById('ged-documents-initial');
  if (!bloc) return null;
  try {
    const d = JSON.parse(bloc.textContent || 'null');
    return d && d.arbre && d.liste ? d : null;
  } catch {
    return null;   // JSON absent/illisible : on repasse par les routes existantes, rien n'est inventé
  }
}

/**
 * Vrai quand l'URL porte un filtre, une recherche, un tri, une vue ou `direct` : le JSON initial du
 * serveur ne les applique pas (il rend la racine, tri date, direct). Dans ce cas on repasse par
 * `/explorateur/liste`, sinon le filtre cliqué (ex. « À classer » du tableau de bord) serait ignoré.
 */
function urlFiltree() {
  return ['q', 'type', 'emetteur', 'annee', 'statut', 'etiquette', 'de', 'a', 'champ_cle',
    'champ_op', 'champ_valeur', 'tri', 'recursif', 'vue', 'direct']
    .some((cle) => (parametresDepart.get(cle) || '') !== '');
}

const initial = urlFiltree() ? null : donneesInitiales();
if (initial) {
  // Le serveur a rendu le premier écran de la racine : on peint sans nouvel aller-retour.
  etat.docs = initial.liste.documents || [];
  etat.facettes = initial.liste.facettes || {};
  etat.total = Number(initial.liste.total || 0);
  etat.page = Number(initial.liste.page || 1);
  etat.pages = Number(initial.liste.pages || 1);
  etat.dossiers = initial.arbre.enfants || [];
  arbreRacine(initial.arbre);
  rendreFil();
  rendreFiltres();
  rendreListe();
  if ((hote.dataset.affichage || '') === 'vignettes') changerVue('vignettes');
  if (etat.docInitial > 0) selectionnerSeul(etat.docInitial);
  majSelection();
} else {
  if ((hote.dataset.affichage || '') === 'vignettes') changerVue('vignettes');
  // La liste part EN PREMIER : sur le serveur mono-processus, l'arbre du rail attend son tour et ne
  // retarde plus l'affichage des documents (budget « 100 pièces en vignettes < 1 s »).
  charger().then(() => {
    if (etat.docInitial > 0) selectionnerSeul(etat.docInitial);
  });
  arbreRacine();
  majSelection();
}
