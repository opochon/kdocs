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
import { COLONNES_PAR_TYPE, configurerColonnes } from '../ui/colonnes.js';
import { afficher as afficherApercu, arreter as arreterApercu } from '../apercu/aiguilleur.js';

const API = '/explorateur';
const hote = document.querySelector('[data-documents]');
const visionneuse = document.querySelector('[data-visionneuse-docs]');
const $ = (s) => hote.querySelector(s);
const boite = (s) => document.querySelector(s);

const etat = {
  dossier: '', q: '', triCol: 'date', triSens: -1,
  dossiers: [], docs: [], page: 0, pages: 1, total: 0,
  selection: new Set(), fiche: null, ficheId: null, vue: 'liste', taille: 'm',
  facettes: {}, filtres: { type: null, emetteur: null, annee: null, statut: null, etiquette: null, de: null, a: null, champ_cle: null, champ_op: null, champ_valeur: null },
  // Vue transverse ouverte par une URL filtrée (accueil « État du fonds ») : le filtre porte sur
  // tout le fonds, pas seulement sur les pièces posées à la racine du dossier courant.
  transverse: false,
  chargement: false, csrf: '', vueId: 0, docInitial: 0, triTouche: false, recursif: false,
  // Arbre COMPLET chargé en une requête : déplier/replier ne redemande rien.
  arbre: [], arbreCharge: false, arbreErreur: '',
  // Accès du document sélectionné, ou du dossier courant quand rien n'est sélectionné.
  acces: null, accesDocument: null, detailsOuvert: true,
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
    // Corps vide ou non-JSON sous un 200 : sans ce refus NOMMÉ, chaque appelant lisait `null.enfants`
    // et le panneau affichait « Cannot read properties of null ». Une erreur se nomme (étape, cause).
    if (d === null) throw new Error(`réponse illisible (HTTP ${r.status})`);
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
const dateFr = (d) => (d ? new Date(`${d}T00:00:00`).toLocaleDateString('fr-CH', { day: '2-digit', month: '2-digit', year: 'numeric' }) : '');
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
/** Enfants directs d'un dossier dans l'ARBRE COMPLET déjà chargé (aucune requête). */
function enfantsArbre(chemin) {
  const cible = normaliserChemin(chemin);
  if (cible === '') return etat.arbre;
  const chercher = (branches) => {
    for (const b of branches || []) {
      if (normaliserChemin(b.chemin) === cible) return b.enfants || [];
      const trouve = chercher(b.enfants);
      if (trouve) return trouve;
    }
    return null;
  };
  return chercher(etat.arbre) || [];
}
function noeudArbre(chemin) {
  const cible = normaliserChemin(chemin);
  const chercher = (branches) => {
    for (const b of branches || []) {
      if (normaliserChemin(b.chemin) === cible) return b;
      const trouve = chercher(b.enfants);
      if (trouve) return trouve;
    }
    return null;
  };
  return chercher(etat.arbre);
}
/** Dossier mis en avant : fond de sélection Fluent et gras, sans couleur en dur. */
function surlignerDossier() {
  const racine = document.querySelector('[data-arbre]');
  if (!racine) return;
  for (const item of racine.querySelectorAll('fluent-tree-item[data-chemin]')) {
    const courant = normaliserChemin(item.dataset.chemin) === normaliserChemin(etat.dossier);
    item.classList.toggle('arbre-courant', courant);
    item.setAttribute('aria-current', courant ? 'true' : 'false');
    if (courant) {
      let parent = item.parentElement;
      while (parent && parent !== racine) {
        if (parent.tagName === 'FLUENT-TREE-ITEM') parent.setAttribute('expanded', '');
        parent = parent.parentElement;
      }
    }
  }
}

/* ---------- largeurs des volets (mémorisées par utilisateur, localStorage avec try/catch) ---------- */
const LARGEURS_DEFAUT = { arbre: 228, details: 360 };
const LARGEURS_BORNES = { arbre: [200, 560], details: [200, 560] };
function cleLargeurs() {
  return `ged-largeurs:${document.body?.getAttribute('data-utilisateur') || 'anonyme'}:documents`;
}
function lireLargeurs() {
  try {
    const brut = localStorage.getItem(cleLargeurs());
    const lu = brut ? JSON.parse(brut) : null;
    return {
      arbre: Number(lu?.arbre) >= LARGEURS_BORNES.arbre[0] ? Number(lu.arbre) : LARGEURS_DEFAUT.arbre,
      details: Number(lu?.details) >= LARGEURS_BORNES.details[0] ? Number(lu.details) : LARGEURS_DEFAUT.details,
    };
  } catch {
    return { ...LARGEURS_DEFAUT };
  }
}
function memoriserLargeurs(largeurs) {
  try { localStorage.setItem(cleLargeurs(), JSON.stringify(largeurs)); } catch { /* stockage refusé : la largeur reste celle de la session */ }
}
function appliquerLargeur(volet, px) {
  const [min, max] = LARGEURS_BORNES[volet];
  const valeur = Math.max(min, Math.min(max, Math.round(px)));
  if (volet === 'arbre') document.documentElement.style.setProperty('--rail', `${valeur}px`);
  else hote.style.setProperty('--details', `${valeur}px`);
  const poignee = hote.querySelector(`[data-poignee="${volet}"]`) || document.querySelector(`[data-poignee="${volet}"]`);
  if (poignee) poignee.setAttribute('aria-valuenow', String(valeur));
  return valeur;
}
const largeurs = lireLargeurs();
appliquerLargeur('arbre', largeurs.arbre);
appliquerLargeur('details', largeurs.details);

/* ---------- présentation mémorisée PAR DOSSIER et par utilisateur (lot v5-cadre) ----------
   La même personne peut travailler en Liste dans un dossier et en Vignettes dans un autre. La clé garde
   sa forme historique pour la racine (`...:documents`) et n'ajoute le dossier que hors racine : les
   préférences déjà enregistrées continuent de s'appliquer, sans migration. */
const TAILLES_VIGNETTES = ['s', 'm', 'l'];
function suffixeDossier() {
  const dossier = normaliserChemin(hote.dataset.dossier || etat.dossier || '');
  return dossier ? `:${dossier}` : '';
}
function cleTaille() {
  return `ged-vignettes-taille:${document.body?.getAttribute('data-utilisateur') || 'anonyme'}:documents${suffixeDossier()}`;
}
function cleVue() {
  return `ged-vignettes-vue:${document.body?.getAttribute('data-utilisateur') || 'anonyme'}:documents${suffixeDossier()}`;
}
function lireVue() {
  try {
    return localStorage.getItem(cleVue()) === 'vignettes' ? 'vignettes' : 'liste';
  } catch {
    return 'liste'; // stockage refusé : la vue Liste par défaut, jamais d'exception
  }
}
function memoriserVue(vue) {
  try { localStorage.setItem(cleVue(), vue); } catch { /* stockage refusé : la vue reste celle de la session */ }
}
function lireTailleVignettes() {
  try {
    const valeur = localStorage.getItem(cleTaille());
    return TAILLES_VIGNETTES.includes(valeur ?? '') ? valeur : 'm';
  } catch {
    return 'm'; // stockage refusé : on garde la taille moyenne, jamais d'exception
  }
}
function memoriserTaille(taille) {
  try { localStorage.setItem(cleTaille(), taille); } catch { /* stockage refusé : la taille reste celle de la session */ }
}
/** Applique la taille à la grille ET aux boutons segmentés ; sans nouvelle couleur ni style en ligne. */
function appliquerTaille(taille) {
  etat.taille = TAILLES_VIGNETTES.includes(taille) ? taille : 'm';
  hote.dataset.taille = etat.taille;
  for (const b of hote.querySelectorAll('[data-taille-vignettes] [data-taille]')) {
    b.setAttribute('aria-pressed', String(b.dataset.taille === etat.taille));
  }
}
appliquerTaille(lireTailleVignettes());

/* ---------- colonnes affichées (même clé de mémoire que le module partagé liste-volet.js) ---------- */
// Le choix appartient à l'utilisateur (`ged-colonnes:<compte>:documents`). Le module partagé applique
// le choix aux cellules EXISTANTES ; la liste étant rendue en JavaScript, chaque nouveau rendu relit
// ce choix, sinon une colonne masquée réapparaîtrait au chargement de la page suivante.
const COLONNES_DEFAUT = { type: true, emetteur: true, date: true, statut: false, taille: true, dossier: false, montant: false };
/** Type de dossier : posé par le serveur, sinon déduit d'un dossier dont toutes les pièces ont le même type. */
function typeDossier() {
  if (hote.dataset.typeDossier) return hote.dataset.typeDossier.toLocaleLowerCase('fr');
  const types = new Set(etat.docs.map((d) => String(d.type || '').toLocaleLowerCase('fr')));
  return etat.dossier && types.size === 1 && types.has('facture') ? 'facture' : 'defaut';
}
/** Profil de colonnes du type, ou null quand le type n'en déclare pas (colonnes historiques). */
function profilColonnes() {
  const type = typeDossier();
  return Object.prototype.hasOwnProperty.call(COLONNES_PAR_TYPE, type) && type !== 'defaut' ? COLONNES_PAR_TYPE[type] : null;
}
function defautColonnes() {
  const profil = profilColonnes();
  if (!profil) return { ...COLONNES_DEFAUT };
  const cles = ['titre', 'type', 'emetteur', 'date', 'modifie', 'statut', 'montant', 'taille', 'dossier'];
  return Object.fromEntries(cles.map((cle) => [cle, profil.some((c) => c.cle === cle)]));
}
function cleColonnes() {
  const utilisateur = document.body?.getAttribute('data-utilisateur') || 'anonyme';
  // Même clé que le module partagé liste-volet.js pour les types sans profil ; le type s'ajoute sinon.
  return `ged-colonnes:${utilisateur}:documents${profilColonnes() ? `:${typeDossier()}` : ''}`;
}
function colonnesChoisies() {
  try {
    const brut = localStorage.getItem(cleColonnes());
    const lu = brut ? JSON.parse(brut) : null;
    return { ...defautColonnes(), ...(lu && typeof lu === 'object' && !Array.isArray(lu) ? lu : {}) };
  } catch {
    // Stockage refusé : le rendu repart des colonnes par défaut, jamais d'une exception.
    return { ...defautColonnes() };
  }
}
function memoriserColonnes(choix) {
  try { localStorage.setItem(cleColonnes(), JSON.stringify(choix)); } catch { /* stockage refusé : choix de session */ }
}
function appliquerColonnes() {
  const choix = colonnesChoisies();
  for (const cellule of hote.querySelectorAll('[data-colonne]')) {
    const nom = cellule.getAttribute('data-colonne');
    if (!(nom in choix)) continue;
    if (choix[nom] === false) cellule.setAttribute('hidden', '');
    else cellule.removeAttribute('hidden');
  }
  // Le menu des colonnes (dans le volet Filtrer depuis le verdict v5) reflète le choix mémorisé.
  const menu = document.querySelector('[data-colonnes-menu="documents"]');
  if (menu) {
    for (const c of menu.querySelectorAll('[data-colonne-case]')) {
      const nom = c.getAttribute('data-colonne-case');
      if (nom in choix) c.checked = choix[nom] !== false;
    }
  }
}
// Le module partagé liste-volet.js laisse Documents gérer ses cellules dynamiques : c'est donc ICI
// que le changement d'une case est appliqué et mémorisé (le déplacement du menu dans le volet
// Filtrer ne doit retirer aucune fonction).
{
  const menu = document.querySelector('[data-colonnes-menu="documents"]');
  if (menu) {
    menu.addEventListener('change', (e) => {
      const c = e.target instanceof Element ? e.target.closest('[data-colonne-case]') : null;
      if (!c) return;
      const choix = colonnesChoisies();
      choix[c.getAttribute('data-colonne-case')] = c.checked;
      memoriserColonnes(choix);
      appliquerColonnes();
    });
    menu.querySelector('[data-colonnes-tout]')?.addEventListener('click', () => {
      const choix = colonnesChoisies();
      for (const c of menu.querySelectorAll('[data-colonne-case]')) choix[c.getAttribute('data-colonne-case')] = true;
      memoriserColonnes(choix);
      appliquerColonnes();
    });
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
    corps.replaceChildren(el('tr', {}, el('td', { colspan: 11, text: 'Chargement…' })));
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
    mettreAJourEntete();
    if (!etat.ficheId) rendreProprietesDossier();
    rendreFiltres();
    // Sous-dossiers : ils sont DÉJÀ dans l'arbre complet chargé au démarrage. Aucune requête par
    // dossier, aucun « Chargement… » dans l'arbre. Le premier appel charge l'arbre une seule fois.
    if (remplacer && !etat.q) {
      etat.dossiers = enfantsArbre(etat.dossier);
      rendreListe();
      if (!etat.arbreCharge) chargerArbre();
      else surlignerDossier();
      chargerAcces();
    }
  } catch (e) {
    if (mon !== jetonListe) return;
    $('[data-lignes]').replaceChildren(el('tr', {}, el('td', { colspan: 11, text: `Liste indisponible : ${e.message}` })));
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

/**
 * Adresse serveur d'un dossier de la bibliothèque : `/documents?dossier=2026%2FFacture` (la racine
 * n'a pas de paramètre). C'est la MÊME adresse que celle écrite par `naviguer` : un lien copié ou
 * ouvert sans le script rend le dossier demandé. `/explorateur` (URL historique) garde son chemin.
 */
function adresseDossier(chemin) {
  const base = location.pathname === '/explorateur' ? '/explorateur' : '/documents';
  return chemin ? `${base}?dossier=${encodeURIComponent(chemin)}` : base;
}

function rendreFil() {
  const fil = $('[data-fil]');
  fil.replaceChildren();
  const morceaux = etat.dossier ? etat.dossier.split('/') : [];
  const lien = (libelle, chemin) => {
    // Verdict v5 : « un VRAI fil cliquable ». L'adresse est celle du dossier (lisible, copiable,
    // ouvrable dans un autre onglet) ; le clic reste traité ici pour éviter le rechargement.
    const a = el('a', { href: adresseDossier(chemin), text: libelle });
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

/** En-tête : h1 = nom du dossier courant, puis « N documents · droits hérités de X ». */
function mettreAJourEntete() {
  const h1 = $('[data-titre-dossier]');
  const sous = $('[data-sous-titre]');
  const morceaux = etat.dossier ? etat.dossier.split('/') : [];
  const nom = morceaux.length ? lisible(morceaux[morceaux.length - 1]) : 'Documents';
  if (h1) {
    h1.textContent = nom;
    h1.title = etat.dossier || 'Documents';
  }
  if (sous) {
    // La maquette Main garde la MÊME phrase quand une pièce est ouverte : « droits hérités de 2025 ».
    // On nomme donc toujours l'origine réelle (dossier du document quand il est ouvert), et l'on ne
    // parle de droits propres que si l'ACL ne les hérite pas.
    const herite = etat.acces && etat.acces.herite_de
      ? etat.acces.herite_de
      : (etat.dossier ? lisible(etat.dossier) : 'Documents (racine)');
    const libelleDroits = etat.acces && etat.acces.heritage === false
      ? (etat.ficheId ? 'droits propres à ce document' : 'droits propres à ce dossier')
      : `droits hérités de ${herite}`;
    // Le compte vit dans son propre élément ([data-compte]) : écrire sur tout le sous-titre le
    // détruirait, et le prochain rendu tomberait sur un nœud null.
    const zoneDroits = $('[data-droits-dossier]');
    if (zoneDroits) zoneDroits.textContent = `· ${libelleDroits}`;
    else sous.textContent = `${pluriel(etat.total || 0, 'document')} · ${libelleDroits}`;
  }
  document.title = `${nom} · Documents`;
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
  if (profilColonnes()) configurerColonnes(table, profilColonnes());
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
  tr.append(el('td', { class: 'col-sel' }), el('td', { class: 'col-ico' }, iconeDossier()),
    el('td', { class: 'col-nom', 'data-colonne': 'titre' }, nom),
    el('td', { class: 'col-cat', 'data-colonne': 'type' }),
    el('td', { class: 'col-emet', 'data-colonne': 'emetteur' }),
    // Date du document le plus récent du dossier, calculée par le serveur (aucune requête par dossier).
    el('td', { class: 'col-date', text: dateFr(f.date), 'data-colonne': 'date' }),
    el('td', { class: 'col-modifie', 'data-colonne': 'modifie' }),
    el('td', { class: 'col-statut', 'data-colonne': 'statut', hidden: true }),
    el('td', { class: 'col-montant montant-chf', 'data-colonne': 'montant', hidden: true }),
    el('td', { class: 'col-taille', text: pluriel(f.compte || 0, 'élément'), 'data-colonne': 'taille' }),
    el('td', { class: 'col-dossier', 'data-colonne': 'dossier', text: dossierParent(f.chemin) }),
    el('td', { class: 'col-actions' }));
  tr.addEventListener('dblclick', () => naviguer(f.chemin));
  return tr;
}

/** Pastille d'état SOUS le titre : Validé / À contrôler / Classé auto. */
function pastilleStatut(statut, source) {
  const auto = String(source || '') === 'auto' || String(statut || '') === 'classe_auto';
  const classe = auto ? 'auto' : statut === 'valide' ? 'ok' : statut === 'a_controler' ? 'warn' : '';
  const libelle = auto ? 'Classé auto' : statut === 'valide' ? 'Validé' : statut === 'a_controler' ? 'À contrôler' : lisible(statut);
  return el('span', { class: `pastille ${classe}`.trim(), title: libelle, 'data-testid': 'pastille-statut' }, libelle);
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
  nom.addEventListener('click', (e) => { e.preventDefault(); e.stopPropagation(); consulter(d.id); });
  // Profil Facture (maquette Main) : « N° · titre » sur DEUX lignes, et la pastille d'état vit dans
  // la colonne Statut, jamais en doublon sous le titre. Hors profil, l'ancien rendu est conservé.
  const profil = profilColonnes();
  const colonneStatut = Boolean(profil && profil.some((c) => c.cle === 'statut'));
  const cellNom = el('td', { class: 'col-nom', 'data-colonne': 'titre', 'data-testid': `explorateur-document-${d.id}` });
  const numero = d.numero === null || d.numero === undefined ? '' : String(d.numero).trim();
  if (numero !== '' && colonneStatut) cellNom.append(el('span', { class: 'nom-numero', text: `n° ${numero}` }));
  cellNom.append(nom);
  if (!colonneStatut) {
    const sous = el('span', { class: 'nom-sous' }, pastilleStatut(d.statut, d.source));
    if (d.dossier) sous.append(el('span', { class: 'nom-chemin', text: lisible(d.dossier).replace(/\//g, ' › ') }));
    cellNom.append(sous);
  }

  const menu = boutonMenu(d);
  tr.append(
    el('td', { class: 'col-sel' }, coche), el('td', { class: 'col-ico' }, iconeFichier(d.nom)), cellNom,
    el('td', { class: 'col-cat', text: d.type || '', 'data-colonne': 'type' }),
    el('td', { class: 'col-emet', text: d.emetteur || '', title: d.emetteur || null, 'data-colonne': 'emetteur' }),
    el('td', { class: 'col-date', text: dateFr(d.date), 'data-colonne': 'date' }),
    el('td', { class: 'col-modifie', text: d.modifie_par || '—', 'data-colonne': 'modifie' }),
    el('td', { class: 'col-statut', 'data-colonne': 'statut', hidden: true }, pastilleStatut(d.statut, d.source)),
    // Montant CHF : aligné à droite, masqué hors profil qui le déclare (ex. Facture). Un montant
    // inconnu s'écrit « — », jamais 0.00 : la colonne ne ment pas sur une donnée absente.
    el('td', { class: 'col-montant montant-chf', 'data-colonne': 'montant', hidden: true,
      text: d.montant === null || d.montant === undefined ? '—' : Number(d.montant).toLocaleString('fr-CH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }),
    el('td', { class: 'col-taille', text: taille(d.taille), 'data-colonne': 'taille' }),
    el('td', { class: 'col-dossier', 'data-colonne': 'dossier', text: d.dossier || '' }),
    el('td', { class: 'col-actions' }, menu),
  );
  tr.addEventListener('click', (e) => {
    if (e.target.closest('a, input, button, fluent-button')) return;
    consulter(d.id);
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
  // Cadre à HAUTEUR FIXE : la vignette réelle de la première page (route existante `/documents/{id}/miniature`),
  // chargée paresseusement. L'icône du type n'est posée QUE si la miniature n'existe pas (erreur 404) ;
  // une miniature absente est alors demandée au job court, sans bloquer l'écran.
  const cadre = el('div', { class: 'vignette-cadre' });
  // Case de sélection en haut à gauche de la carte, rattachée au formulaire de masse comme celles de la
  // liste. Elle ne déclenche ni la sélection simple ni l'ouverture du document.
  const coche = el('input', {
    type: 'checkbox', class: 'sel-case vignette-case', 'data-case-vignette': d.id,
    checked: etat.selection.has(d.id), form: 'formulaire-masse', name: 'documents[]', value: d.id,
    'data-testid': `coche-vignette-${d.id}`, 'aria-label': `Sélectionner ${d.titre || d.nom}`,
  });
  coche.addEventListener('click', (e) => e.stopPropagation());
  coche.addEventListener('change', () => basculerSelection(d.id, coche.checked));
  cadre.append(coche);
  // Le repli est fabriqué SEULEMENT s'il sert : une vignette présente ne paie ni l'icône ni son SVG.
  const repli = el('span', { class: 'vignette-repli', hidden: true });
  cadre.append(repli);
  const montrerRepli = () => {
    if (!repli.firstChild) repli.append(iconeFichier(d.nom, 48));
    repli.hidden = false;
  };
  // Taille S : l'icône du TYPE suffit, aucune miniature n'est demandée ni téléchargée (mémorisé par
  // utilisateur). M et L affichent la vraie première page, dans un cadre à hauteur fixe.
  if (etat.taille === 's') {
    montrerRepli();
  } else if (d.miniature && d.miniature_disponible !== false) {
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
  // Pastille d'état en bas à droite de l'aperçu (Validé / À contrôler / Classé auto), quand il y en a une.
  if (d.statut || d.source) {
    const pastille = pastilleStatut(d.statut, d.source);
    pastille.classList.add('vignette-pastille');
    cadre.append(pastille);
  }
  const titre = el('div', { class: 'vignette-titre' }, [
    el('span', { class: 'vignette-nom', title: d.titre || d.nom, text: d.titre || d.nom }),
    boutonMenu(d),
  ]);
  // Ligne « émetteur · date » sur UNE ligne ; le type sert de repli quand aucun émetteur n'est connu.
  article.append(cadre, titre,
    el('span', { class: 'vignette-meta', text: [d.emetteur || d.type, dateFr(d.date)].filter(Boolean).join(' · ') }));
  article.addEventListener('click', (e) => {
    if (e.target.closest('button, input, fluent-button')) return;
    consulter(d.id);
  });
  article.addEventListener('dblclick', (e) => { if (!e.target.closest('button, input, fluent-button')) ouvrir(d.id); });
  article.addEventListener('keydown', (e) => {
    if (e.target.closest('input, button')) return;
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
  // `documents-menu-<id>` est cliqué par le parcours d'édition : il doit être VISIBLE. Le clic
  // sur ce span remonte au bouton, qui ouvre le même menu ; `menu-ligne-<id>` reste sur le bouton.
  menu.append(el('span', {
    'data-testid': `documents-menu-${d.id}`,
    style: 'display:inline-flex;align-items:center;justify-content:center;width:100%;height:100%',
  }, svg('<svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true"><circle cx="4" cy="10" r="1.5" fill="currentColor"/><circle cx="10" cy="10" r="1.5" fill="currentColor"/><circle cx="16" cy="10" r="1.5" fill="currentColor"/></svg>')));
  menu.addEventListener('click', (e) => { e.stopPropagation(); ouvrirMenuLigne(d.id, menu); });
  return menu;
}

/* ---------- sélection multiple ---------- */
function basculerSelection(id, coche) {
  if (coche) etat.selection.add(id); else etat.selection.delete(id);
  synchroniserSelection();
  if (coche) chargerFiche(id);
}
/**
 * Consulter : ouvre le volet de droite SANS rien cocher (maquette Main, lot v5-cadre). La sélection
 * reste l'affaire de la case ; on arrive donc toujours sans sélection, et un clic de ligne ne peut pas
 * déclencher une action de masse par surprise.
 */
function consulter(id) {
  majUrlDocument(id);
  chargerFiche(id);
}
function selectionnerSeul(id) {
  etat.selection.clear();
  etat.selection.add(id);
  synchroniserSelection();
  majUrlDocument(id);
  // Re-sélectionner le document DÉJÀ ouvert ne relance pas une lecture ni un rendu : deux rendus
  // concurrents du même PDF annulaient le premier (barre « Page 1 / N » vide au clavier).
  if (etat.ficheId !== id) chargerFiche(id);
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
    const id = Number(v.dataset.id);
    v.classList.toggle('choisie', etat.selection.has(id));
    const coche = v.querySelector('input[data-case-vignette]');
    if (coche) coche.checked = etat.selection.has(id);
  }
  majSelection();
}
function majSelection() {
  const n = etat.selection.size;
  $('[data-selection-info]').textContent = n === 0 ? ''
    : `${n} document${n > 1 ? 's' : ''} sélectionné${n > 1 ? 's' : ''}`;
  // Barre de sélection DISTINCTE de la barre de commandes : elle n'existe qu'avec une sélection.
  const actionsSelection = $('[data-actions-selection]');
  if (actionsSelection) actionsSelection.hidden = n === 0;
  // Modèle SharePoint : les actions de la sélection apparaissent AVEC une sélection (sans elle, la
  // barre reste compacte : Nouveau, Charger, Vue, puis Filtrer et le volet de détails à droite).
  $('.barre-commandes')?.classList.toggle('sans-selection', n === 0);
  for (const b of hote.querySelectorAll('[data-sel]')) {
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
  annulerSelection();
  etat.dossier = normaliserChemin(chemin);
  // Le voile de dépôt GLOBAL lit le dossier courant sur ce même nœud : il suit la navigation interne.
  hote.dataset.dossier = etat.dossier;
  // Liste/Vignettes appartient au dossier : le nouveau dossier ouvre SA présentation mémorisée.
  etat.vue = lireVue();
  majBoutonsVue();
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
  // Le lien « Droits du dossier » n'est plus en bas de l'arbre : il vit dans l'onglet Accès du
  // volet de détails (dossier courant). L'URL est résolue par le serveur, jamais fabriquée ici.
  etat.droitsDossier = droits && typeof droits.url === 'string' ? droits.url : '';
  if (etat.acces) rendreAcces();
}

/* ---------- détails ---------- */
function viderDetails() {
  arreterApercu();
  etat.fiche = null; etat.ficheId = null; etat.acces = null;
  const morceaux = etat.dossier ? etat.dossier.split('/') : [];
  $('[data-details]').classList.remove('ferme');
  $('[data-details-vide]').hidden = true;
  $('[data-details-plein]').hidden = false;
  $('[data-details-nom]').textContent = morceaux.length ? lisible(morceaux[morceaux.length - 1]) : 'Documents';
  const meta = $('[data-details-meta]');
  if (meta) meta.textContent = etat.dossier ? `Dossier · ${etat.dossier}` : 'Racine de la bibliothèque';
  $('[data-details-icone]').replaceChildren(iconeDossier(28));
  $('[data-details-props]').replaceChildren();
  $('[data-details-apercu]').replaceChildren();
  $('[data-details-versions]').replaceChildren();
  const zoneChamps = $('[data-details-champs]');
  if (zoneChamps) zoneChamps.replaceChildren();
  const fiche = $('[data-details-ouvrir-fiche]');
  if (fiche) fiche.setAttribute('hidden', '');
  rendreProprietesDossier();
  // Verdict v5 : le volet s'ouvre sur « Aperçu », pas sur « Propriétés ». Sans document choisi,
  // il le dit (aucune zone muette) ; les propriétés du dossier restent dans leur onglet.
  activerOngletDetails('apercu');
  const zoneApercu = $('[data-details-apercu]');
  if (zoneApercu) {
    zoneApercu.classList.add('sans-document');
    zoneApercu.replaceChildren(el('p', {
      class: 'details-vide', 'data-testid': 'apercu-vide',
      text: 'Sélectionnez un document pour afficher son aperçu.',
    }));
  }
  const page = $('[data-details-page]');
  if (page) page.textContent = 'Page 1 / 1';
  $('[data-details-actions]')?.setAttribute('hidden', '');
  appliquerEtatDetails();
}
/** Sans document sélectionné, les propriétés du DOSSIER courant remplacent celles d'un fichier. */
function rendreProprietesDossier() {
  if (etat.ficheId) return;
  const props = $('[data-details-props]');
  if (!props) return;
  props.replaceChildren();
  const ligne = (t, v) => {
    if (v === null || v === undefined || v === '') return;
    props.append(el('dt', { text: t }), el('dd', {}, typeof v === 'string' ? document.createTextNode(v) : v));
  };
  ligne('Emplacement', etat.dossier ? lisible(etat.dossier).replace(/\//g, ' › ') : 'Documents (racine)');
  ligne('Documents', pluriel(etat.total || 0, 'document'));
  const sousDossiers = enfantsArbre(etat.dossier).length;
  ligne('Sous-dossiers', pluriel(sousDossiers, 'sous-dossier'));
  if (etat.acces) ligne('Droits', etat.acces.heritage ? `hérités de ${etat.acces.herite_de}` : 'propres à ce dossier');
  const zoneChamps = $('[data-details-champs]');
  if (zoneChamps) zoneChamps.replaceChildren();
}
// Vrai dès que l'utilisateur choisit LUI-MÊME un onglet : une réponse de fiche arrivée ensuite ne doit
// pas ramener le volet sur Aperçu. Remis à zéro à chaque demande de fiche.
let ongletChoisiParUtilisateur = false;
function activerOngletDetails(nom) {
  const bouton = document.querySelector(`[data-testid="details-onglet-${nom}"]`);
  const panneau = document.getElementById(`details-panneau-${nom}`);
  if (!bouton || !panneau) return;
  for (const b of document.querySelectorAll('[data-testid^="details-onglet-"]')) {
    b.classList.remove('active');
    b.setAttribute('aria-selected', 'false');
  }
  for (const p of document.querySelectorAll('.details-corps > .tab-pane')) {
    p.classList.remove('active');
    p.hidden = true;
  }
  bouton.classList.add('active');
  bouton.setAttribute('aria-selected', 'true');
  panneau.classList.add('active');
  panneau.hidden = false;
}
// Onglets du volet : UN SEUL gestionnaire d'état (clavier ET souris), en phase de capture pour
// passer avant le data-api de Bootstrap. Deux gestionnaires concurrents laissaient un panneau
// « fade show » sans « active » — donc invisible — quand la transition CSS ne se terminait pas.
for (const listeOnglets of document.querySelectorAll('[data-testid="details-onglets"]')) {
  const activer = (bouton) => {
    const nom = (bouton.getAttribute('data-testid') || '').replace('details-onglet-', '');
    if (nom) activerOngletDetails(nom);
  };
  const ongletsDe = () => [...listeOnglets.querySelectorAll('[role="tab"]')];
  listeOnglets.addEventListener('keydown', (e) => {
    const onglets = ongletsDe();
    const index = onglets.indexOf(document.activeElement);
    if (index === -1) return;
    const cible = e.key === 'ArrowRight' ? (index + 1) % onglets.length
      : e.key === 'ArrowLeft' ? (index - 1 + onglets.length) % onglets.length
      : e.key === 'Home' ? 0
      : e.key === 'End' ? onglets.length - 1
      : -1;
    if (cible === -1) return;
    e.preventDefault();
    e.stopPropagation();
    ongletChoisiParUtilisateur = true;
    onglets[cible].focus();
    activer(onglets[cible]);
  }, true);
  listeOnglets.addEventListener('click', (e) => {
    const bouton = e.target instanceof Element ? e.target.closest('[role="tab"]') : null;
    if (!bouton || !listeOnglets.contains(bouton)) return;
    e.preventDefault();
    e.stopPropagation();
    ongletChoisiParUtilisateur = true;
    bouton.focus();
    activer(bouton);
  }, true);
}
function appliquerEtatDetails() {
  hote.classList.toggle('details-ferme', !etat.detailsOuvert);
  document.querySelector('[data-cmd="info"]')?.setAttribute('aria-pressed', String(etat.detailsOuvert));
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
  // On arrive du DOSSIER (aucun document ouvert) : le volet bascule sur Aperçu, qui est le premier
  // onglet. Si l'utilisateur est déjà dans Accès ou Versions, il y reste en changeant de document.
  const depuisDossier = !etat.ficheId;
  ongletChoisiParUtilisateur = false;
  try {
    const f = await json(`/document/${id}`);
    if (mon !== jetonFiche) return;
    etat.fiche = f; etat.ficheId = id;
    // On ne revient PAS sur Aperçu si l'utilisateur a choisi un autre onglet pendant le chargement :
    // une réponse lente ne doit jamais déplacer le volet sous ses doigts.
    if (depuisDossier && !ongletChoisiParUtilisateur) activerOngletDetails('apercu');
    $('[data-details]').classList.remove('ferme');
    $('[data-details-vide]').hidden = true;
    $('[data-details-plein]').hidden = false;
    $('[data-details-icone]').replaceChildren(iconeFichier(f.nom, 32));
    $('[data-details-nom]').textContent = f.titre || f.nom;
    const meta = $('[data-details-meta]');
    if (meta) meta.textContent = [f.type, taille(f.taille), `v${f.version || 1}`].filter(Boolean).join(' · ');
    // Verdict v5 : la maquette affiche aussi le nombre de pages à côté de « Ouvrir en plein écran ».
    // La valeur vient du document (jamais codée en dur) ; le pagineur PDF garde sa propre barre.
    const page = $('[data-details-page]');
    if (page) page.textContent = `Page 1 / ${Math.max(1, Number(f.pages) || 1)}`;
    $('[data-details-actions]')?.removeAttribute('hidden');
    const ficheLien = $('[data-details-ouvrir-fiche]');
    if (ficheLien) {
      ficheLien.href = `/documents/${id}`;
      ficheLien.removeAttribute('hidden');
    }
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
    chargerAccesDocument(id);
    chargerVersions(id);
    await rendreApercu($('[data-details-apercu]'), f, true);
  } catch (e) {
    if (mon !== jetonFiche) return;
    etat.fiche = null; etat.ficheId = null;
    $('[data-details]').classList.remove('ferme');
    $('[data-details-vide]').hidden = true;
    $('[data-details-plein]').hidden = false;
    const meta = $('[data-details-meta]');
    if (meta) meta.textContent = `Aperçu indisponible : ${e.message}`;
  }
}

// Tous les formats passent par l'aiguilleur (PDF.js, docx-preview, SheetJS…) : la GED interdit d'être
// affichée en cadre (frame-ancestors 'none'), le lecteur PDF du navigateur n'est donc pas utilisable ici.
async function rendreApercu(zone, fiche, compact) {
  arreterApercu();
  zone.classList.remove('sans-document');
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

/* ---------- onglet Accès : héritage, règles, vérification ---------- */
async function chargerAcces() {
  if (etat.ficheId) return;   // un document est ouvert : son accès prime
  try {
    etat.acces = await json('/acces', { dossier: etat.dossier });
    rendreAcces();
    rendreProprietesDossier();
    mettreAJourEntete();
  } catch (e) {
    etat.acces = null;
    const zone = $('[data-details-acces]');
    if (zone) zone.replaceChildren(el('p', { class: 'acces-refus', text: `Accès indisponibles : ${e.message}` }));
  }
}
async function chargerAccesDocument(id) {
  try {
    etat.acces = await json(`/document/${id}/acces`);
    rendreAcces();
    mettreAJourEntete();
  } catch (e) {
    etat.acces = null;
    const zone = $('[data-details-acces]');
    if (zone) zone.replaceChildren(el('p', { class: 'acces-refus', text: `Accès indisponibles : ${e.message}` }));
  }
}
function initiales(nom) {
  return String(nom || '?').split(/[\s._-]+/).filter(Boolean).slice(0, 2).map((m) => m[0].toUpperCase()).join('') || '?';
}
function rendreAcces() {
  const zone = $('[data-details-acces]');
  if (!zone) return;
  zone.replaceChildren();
  if (!etat.acces) {
    $('[data-details-liens]')?.replaceChildren();
    zone.append(el('p', { class: 'muted', text: 'Accès en cours de lecture…' }));
    return;
  }
  const a = etat.acces;
  const gerable = Boolean(a.peut_gerer);
  const bandeau = el('div', { class: 'acces-bandeau', 'data-testid': 'acces-heritage' }, [
    el('p', { text: a.heritage ? `Droits hérités de ${a.herite_de}` : 'Héritage arrêté : les règles de ce dossier sont explicites' }),
  ]);
  zone.append(bandeau);

  const actions = el('div', { class: 'acces-actions' });
  if (gerable) {
    actions.append(el('button', {
      class: 'btn btn-sm btn-outline-secondary', type: 'button', 'data-acces-action': a.heritage ? 'arreter' : 'retablir',
      'data-testid': a.heritage ? 'acces-arreter-heritage' : 'acces-retablir-heritage',
      text: a.heritage ? 'Arrêter l’héritage' : 'Rétablir l’héritage',
    }));
  }
  // Le lien « Droits du dossier » vit dans l'en-tête du volet (visible quel que soit l'onglet),
  // plus jamais en bas de l'arbre.
  const liens = $('[data-details-liens]');
  if (liens) {
    liens.replaceChildren();
    if (a.lien_droits) {
      liens.append(el('a', {
        class: 'btn btn-sm btn-outline-secondary', href: a.lien_droits,
        'data-testid': 'lien-droits-dossier', text: 'Droits du dossier',
      }));
    }
  }
  zone.append(actions);

  const liste = el('ul', { class: 'acces-liste', 'data-testid': 'acces-liste' });
  for (const r of a.regles || []) {
    const ligne = el('li', { class: 'acces-ligne', 'data-testid': `acces-groupe-${r.groupe}` });
    ligne.append(el('span', { class: 'acces-avatar', 'aria-hidden': 'true', text: initiales(r.nom) }));
    ligne.append(el('span', { class: 'acces-nom', title: r.nom, text: r.nom }));
    const select = el('select', {
      class: 'form-select form-select-sm acces-niveau', 'data-acces-groupe': r.groupe,
      'data-testid': `acces-niveau-${r.groupe}`, 'aria-label': `Niveau d’accès de ${r.nom}`,
    });
    for (const [valeur, libelle] of [['aucun', 'Aucun accès'], ['lire', 'Lecture'], ['modifier', 'Modification'], ['gerer', 'Contrôle total']]) {
      const o = option(valeur, libelle);
      if (valeur === r.niveau) o.selected = true;
      select.append(o);
    }
    select.disabled = !gerable;
    ligne.append(select);
    if (r.herite) ligne.append(el('span', { class: 'acces-herite', text: 'hérité' }));
    liste.append(ligne);
  }
  zone.append(liste);

  if (gerable) {
    const accorder = el('div', { class: 'acces-verifier', 'data-testid': 'acces-accorder' });
    const groupe = el('select', { class: 'form-select form-select-sm', 'data-acces-nouveau-groupe': '', 'aria-label': 'Groupe à autoriser' });
    for (const g of a.groupes || []) groupe.append(option(g.id, g.nom));
    const niveau = el('select', { class: 'form-select form-select-sm', 'data-acces-nouveau-niveau': '', 'aria-label': 'Niveau à accorder' });
    for (const [valeur, libelle] of [['lire', 'Lecture'], ['modifier', 'Modification'], ['gerer', 'Contrôle total']]) niveau.append(option(valeur, libelle));
    accorder.append(groupe, niveau, el('button', {
      class: 'btn btn-sm btn-outline-secondary', type: 'button', 'data-acces-action': 'accorder',
      'data-testid': 'acces-accorder-bouton', text: '+ Accorder l’accès',
    }));
    zone.append(accorder);

    const verifier = el('div', { class: 'acces-verifier' });
    verifier.append(el('input', {
      class: 'form-control form-control-sm', type: 'text', 'data-acces-verifier': '',
      'data-testid': 'acces-verifier-champ', placeholder: 'Vérifier l’accès d’une personne (identifiant)',
      'aria-label': 'Identifiant de la personne à vérifier',
    }));
    verifier.append(el('button', {
      class: 'btn btn-sm btn-outline-secondary', type: 'button', 'data-acces-action': 'verifier',
      'data-testid': 'acces-verifier-bouton', text: 'Vérifier',
    }));
    zone.append(verifier);
  }
  const resultat = el('p', { class: 'acces-resultat', 'data-testid': 'acces-resultat', role: 'status', 'aria-live': 'polite' });
  zone.append(resultat);
}
async function agirAcces(action, extra = {}) {
  const resultat = $('[data-testid="acces-resultat"]');
  try {
    const donnees = { action, dossier: etat.dossier, document: etat.ficheId || 0, ...extra };
    const d = await poster('/acces', donnees);
    if (d.acces) etat.acces = d.acces;
    rendreAcces();
    const zone = $('[data-testid="acces-resultat"]');
    if (zone) zone.textContent = d.message || (d.ok ? 'Accès mis à jour.' : '');
  } catch (e) {
    if (resultat) resultat.textContent = `Changement refusé : ${e.message}`;
  }
}
$('[data-details]').addEventListener('click', (e) => {
  const bouton = e.target.closest('[data-acces-action]');
  if (!bouton) return;
  const action = bouton.dataset.accesAction;
  if (action === 'arreter' || action === 'retablir') { agirAcces(action); return; }
  if (action === 'accorder') {
    const groupe = Number($('[data-acces-nouveau-groupe]')?.value || 0);
    const niveau = $('[data-acces-nouveau-niveau]')?.value || 'lire';
    if (groupe > 0) agirAcces('niveau', { groupe, niveau, autorise: '1' });
    return;
  }
  if (action === 'verifier') {
    const identifiant = $('[data-acces-verifier]')?.value?.trim() || '';
    if (identifiant === '') { if (resultat) resultat.textContent = 'Indiquez l’identifiant de la personne.'; return; }
    poster('/acces', { action: 'verifier', dossier: etat.dossier, document: etat.ficheId || 0, identifiant })
      .then((d) => {
        const zone = $('[data-testid="acces-resultat"]');
        if (!zone) return;
        const niveaux = d.niveaux || {};
        zone.textContent = `${d.compte} : ${niveaux.lire ? 'lecture autorisée' : 'lecture refusée'}`
          + ` · ${niveaux.modifier ? 'modification autorisée' : 'modification refusée'}`
          + ` · ${niveaux.gerer ? 'contrôle total' : 'contrôle refusé'}`;
      })
      .catch((err) => { const zone = $('[data-testid="acces-resultat"]'); if (zone) zone.textContent = `Vérification refusée : ${err.message}`; });
  }
});
$('[data-details]').addEventListener('change', (e) => {
  const select = e.target.closest('[data-acces-groupe]');
  if (!select) return;
  const niveau = select.value;
  agirAcces('niveau', {
    groupe: Number(select.dataset.accesGroupe), niveau: niveau === 'aucun' ? 'lire' : niveau,
    autorise: niveau === 'aucun' ? '0' : '1',
  });
});

/* ---------- onglet Versions ---------- */
async function chargerVersions(id) {
  const liste = $('[data-details-versions]');
  if (!liste) return;
  liste.replaceChildren(el('li', { class: 'versions-vide', text: 'Chargement des versions…' }));
  try {
    const d = await json(`/document/${id}/versions`);
    liste.replaceChildren();
    if (!(d.versions || []).length) {
      liste.append(el('li', { class: 'versions-vide', text: 'Aucune version archivée pour ce document.' }));
      return;
    }
    for (const v of d.versions) {
      // « quoi, quand, qui » : le nom de l'archive dit ce qui a changé, puis date, taille et auteur.
      const texte = el('span', { class: 'version-texte' }, [
        el('strong', { text: `v${v.numero}` }),
        el('span', { text: ` · ${v.nom || 'version'} · ${v.date} · ${taille(v.taille)}` }),
        el('span', { class: 'muted', text: v.auteur ? ` · ${v.auteur}` : '' }),
      ]);
      const actions = el('span', { class: 'version-actions' });
      actions.append(
        el('button', { class: 'btn btn-sm btn-outline-secondary', type: 'button', 'data-version-restaurer': v.numero,
          'data-testid': `version-restaurer-${v.numero}`, text: 'Restaurer' }),
        el('button', { class: 'btn btn-sm btn-outline-secondary', type: 'button', 'data-version-comparer': v.url,
          'data-testid': `version-comparer-${v.numero}`, text: 'Comparer' }),
        el('a', { class: 'btn btn-sm btn-outline-secondary', href: v.url, target: '_blank', rel: 'noopener',
          'data-testid': `version-ouvrir-${v.numero}`, text: 'Ouvrir' }),
      );
      liste.append(el('li', { 'data-testid': `version-${v.numero}` }, [texte, actions]));
    }
  } catch (e) {
    liste.replaceChildren(el('li', { class: 'versions-vide', text: `Versions indisponibles : ${e.message}` }));
  }
}
$('[data-details-versions]').addEventListener('click', async (e) => {
  const comparer = e.target.closest('[data-version-comparer]');
  if (comparer) { window.open(comparer.dataset.versionComparer, '_blank', 'noopener'); return; }
  const restaurer = e.target.closest('[data-version-restaurer]');
  if (!restaurer || !etat.ficheId) return;
  const numero = Number(restaurer.dataset.versionRestaurer);
  if (!window.confirm(`Restaurer la version v${numero} ? L’actuelle est conservée.`)) return;
  try {
    const corps = new URLSearchParams({ csrf: etat.csrf });
    const r = await fetch(`/documents/${etat.ficheId}/versions/${numero}/restaurer`, {
      method: 'POST', credentials: 'same-origin', body: corps,
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    });
    await rafraichirJeton();
    if (!r.ok && r.redirected === false) throw new Error(`erreur HTTP ${r.status}`);
    location.href = `/documents/${etat.ficheId}`;
  } catch (err) {
    const liste = $('[data-details-versions]');
    if (liste) liste.prepend(el('li', { class: 'versions-vide', text: `Restauration refusée : ${err.message}` }));
  }
});
$('[data-details-plein-ecran]')?.addEventListener('click', () => { if (etat.ficheId) ouvrir(etat.ficheId); });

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
  // Le menu des vues est un menu maison ancré à son bouton : il se ferme par son attribut `hidden`.
  const menuVues = boite('[data-menu-vues]');
  if (menuVues) menuVues.hidden = true;
  const ancreVues = boite('[data-cmd="vues"]');
  ancreVues?.setAttribute('aria-expanded', 'false');
  // Le conteneur Bootstrap du bouton scindé se ferme par son API, jamais en posant `hidden`
  // (sinon le prochain clic ne pourrait plus l'ouvrir).
  if (ancreVues && window.bootstrap?.Dropdown) {
    window.bootstrap.Dropdown.getInstance(ancreVues)?.hide();
  }
  menuCible = null;
}

/** Menu « Vues » de la barre de commandes : ancré à son bouton (position absolue, pas de calcul fixe). */
function basculerMenuVues(ancre) {
  const menu = boite('[data-menu-vues]');
  const etaitFerme = menu.hidden;
  fermerMenus();
  if (etaitFerme) placerMenu(menu, ancre); else menu.hidden = true;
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
// Un clic hors d'un menu ouvert le referme AVANT que la cible ne reçoive le clic. Sans cela, le menu
// des vues posé au-dessus de la liste avalait le clic suivant : la ligne ne s'ouvrait pas.
document.addEventListener('pointerdown', (e) => {
  const cible = e.target;
  if (!(cible instanceof Element)) return;
  if (cible.closest('[data-menu-ligne], [data-menu-nouveau], [data-menu-vues], [data-menu], .dropdown-menu, [data-bs-toggle="dropdown"], [data-cmd="nouveau"], [data-cmd="vues"]')) return;
  fermerMenus();
}, true);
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
  // Lot v5-partage-courriel : le dialogue commun (adresses, droit, expiration, message) remplace le
  // simple copier-coller. Le dialogue historique reste en repli si le module commun n'est pas chargé.
  if (typeof window.ouvrirDialoguePartager === 'function') {
    window.ouvrirDialoguePartager(Number(id), fiche ? (fiche.titre || fiche.nom || '') : '');
    return;
  }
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
  // Ne cibler QUE les boutons S / M / L : `.app-docs` porte lui aussi `data-taille` (taille
  // courante), donc un `closest('[data-taille]')` avalerait tous les clics de la barre.
  const taille = e.target.closest('button[data-taille]');
  if (taille) { changerTaille(taille.dataset.taille); return; }
  const b = e.target.closest('[data-cmd]');
  if (!b) return;
  switch (b.dataset.cmd) {
    case 'nouveau': basculerMenuNouveau(b); break;
    case 'charger':
    case 'importer': boite('[data-champ-fichiers]').click(); break;
    case 'ouvrir': {
      const id = [...etat.selection][0];
      if (id !== undefined) ouvrir(id);
      break;
    }
    case 'partager': {
      const id = [...etat.selection][0];
      if (id !== undefined) ouvrirPartager(id);
      break;
    }
    case 'telecharger': {
      const id = [...etat.selection][0];
      if (id !== undefined) location.href = `/documents/${id}/fichier`;
      break;
    }
    case 'deplacer': ouvrirDeplacer(); break;
    case 'renommer': ouvrirRenommer(); break;
    case 'supprimer': ouvrirSupprimer(); break;
    case 'classer': if (etat.selection.size > 0) location.href = '/a-traiter'; break;
    case 'filtrer': basculerFiltres(); break;
    case 'info':
      etat.detailsOuvert = !etat.detailsOuvert;
      appliquerEtatDetails();
      break;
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

/**
 * Remise à zéro UNIQUE de la sélection : le Set, la case « Tout le résultat filtré » et les cases de
 * page. Appelée par « Annuler la sélection », par l'arrivée sur un dossier et par le retour depuis le
 * cache du navigateur — sinon une mutation de masse pouvait viser le résultat d'un autre dossier.
 */
function annulerSelection() {
  etat.selection.clear();
  const toutResultat = boite('[data-masse-tout-resultat]');
  if (toutResultat) { toutResultat.checked = false; toutResultat.indeterminate = false; }
  const toutPage = $('[data-selection-tout]');
  if (toutPage) { toutPage.checked = false; toutPage.indeterminate = false; }
  synchroniserSelection();
}
$('[data-selection-annuler]')?.addEventListener('click', annulerSelection);
window.addEventListener('pageshow', () => annulerSelection());

/** Boutons Liste/Vignettes et bascule S/M/L (visible en vue Vignettes seulement). */
function majBoutonsVue() {
  for (const b of hote.querySelectorAll('[data-vue]')) {
    b.setAttribute('aria-pressed', String(b.dataset.vue === etat.vue));
  }
  // Le choix S / M / L n'a de sens qu'en vue Vignettes : il apparaît et disparaît avec elle.
  const tailles = hote.querySelector('[data-taille-vignettes]');
  if (tailles) tailles.hidden = etat.vue !== 'vignettes';
}
function changerVue(vue, memoriser = true) {
  etat.vue = vue === 'vignettes' ? 'vignettes' : 'liste';
  majBoutonsVue();
  // Le choix est mémorisé POUR CE DOSSIER et pour ce compte : un autre dossier garde le sien.
  if (memoriser) memoriserVue(etat.vue);
  rendreListe();
}

/** Change la taille des cartes ; un changement S ↔ M/L re-rend la grille (miniatures demandées ou non). */
function changerTaille(taille) {
  const avant = etat.taille;
  appliquerTaille(taille);
  memoriserTaille(etat.taille);
  if (avant !== etat.taille && etat.vue === 'vignettes') rendreListe();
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

/* ---------- arbre de navigation : TOUT l'arbre en une requête, plier/déplier instantané ---------- */
function noeud(f) {
  const item = el('fluent-tree-item', {
    'data-chemin': f.chemin, title: lisible(f.chemin),
    // Repère stable d'un dossier dans l'arbre (même convention que l'ancienne bibliothèque).
    'data-testid': 'dossier-' + String(f.chemin).replace(/\//g, '-'),
  });
  const ico = el('span', { slot: 'start' });
  ico.append(svg(`<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true">${DOSSIER}</svg>`));
  // Une LIGNE = une ligne : nom ellipsé + title=, compte à droite. R11 mesure ce span.
  const ligne = el('span', { class: 'arbre-ligne', 'data-ligne-arbre': '', title: `${lisible(f.chemin)} — ${pluriel(f.compte || 0, 'document')}` });
  ligne.append(ico, el('span', { class: 'arbre-nom', text: f.libelle, title: f.libelle }));
  if (Number(f.compte) > 0) ligne.append(el('span', { class: 'arbre-compte', text: String(f.compte) }));
  item.append(ligne);

  // Les enfants sont DÉJÀ dans la réponse : aucune requête, aucun texte d'attente.
  for (const enfant of f.enfants || []) {
    const n = noeud(enfant);
    n.slot = 'item';
    item.append(n);
  }
  if (!(f.enfants || []).length) item.setAttribute('empty', '');
  item.addEventListener('click', (e) => {
    if (e.target.closest('fluent-tree-item') !== item) return;
    // Le chevron du composant Fluent plie/déplie sans naviguer (chemin composé, car le clic vient
    // du shadow DOM). Un clic sur le NOM ouvre le dossier ET déplie son nœud : l'utilisateur voit
    // immédiatement ses sous-dossiers, sans texte d'attente ni nouvelle requête.
    const chemin = typeof e.composedPath === 'function' ? e.composedPath() : [];
    const surChevron = chemin.some((n) => n instanceof HTMLElement && n.classList?.contains('chevron'));
    if (surChevron) return;
    if ((f.enfants || []).length > 0) item.expanded = true;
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
/**
 * Peint l'arbre. Sans argument, la route `/arbre-complet` répond en UNE fois (v4-documents-fluent) ;
 * avec le JSON initial rendu par la page (v3-perf), le même contrat `{ enfants: [...] }` est peint
 * sans aucun aller-retour supplémentaire.
 */
async function chargerArbre(donnees = null) {
  const t = document.querySelector('[data-arbre]');
  if (!t) return;
  const vide = document.querySelector('[data-arbre-vide]');
  try {
    const d = donnees ?? await json('/arbre-complet');
    etat.arbre = d.arbre || d.enfants || [];
    etat.arbreCharge = true;
    t.replaceChildren();
    if (etat.arbre.length === 0) {
      if (vide) vide.hidden = false;
      etat.dossiers = [];
      rendreListe();
      return;
    }
    if (vide) vide.hidden = true;
    for (const f of etat.arbre) t.append(noeud(f));
    surlignerDossier();
    // Verdict v5 : à la racine, l'année COURANTE est dépliée d'office (maquette Main). Dans un
    // dossier, `surlignerDossier` déplie déjà le chemin réel de ce dossier : on ne déplie pas une
    // seconde année qui ne serait pas le contexte demandé.
    if (!etat.dossier) {
      const annee = String(new Date().getFullYear());
      const noeudAnnee = t.querySelector(`fluent-tree-item[data-chemin="${annee}"]`);
      if (noeudAnnee) noeudAnnee.setAttribute('expanded', '');
    }
    etat.dossiers = enfantsArbre(etat.dossier);
    rendreListe();
  } catch (e) {
    etat.arbreErreur = e.message;
    t.replaceChildren(el('span', { class: 'arbre-vide', text: `Dossiers indisponibles : ${e.message}` }));
  }
}
document.querySelector('[data-arbre-nouveau]')?.addEventListener('click', () => ouvrirDossier());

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
    window.GedDepot.deposer(liste, {
      dossier: etat.dossier,
      source: new URL(location.href).searchParams.get('source') || '',
    });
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

/* ---------- poignées de redimensionnement (pointer events + setPointerCapture, clavier) ---------- */
function installerPoignees() {
  for (const poignee of document.querySelectorAll('[data-poignee]')) {
    const volet = poignee.dataset.poignee;
    if (volet !== 'arbre' && volet !== 'details') continue;
    let departX = 0;
    let largeurDepart = 0;
    let capture = null;

    const largeur = () => (volet === 'arbre' ? largeurs.arbre : largeurs.details);
    const appliquer = (px) => {
      largeurs[volet] = appliquerLargeur(volet, px);
    };

    poignee.addEventListener('pointerdown', (e) => {
      if (e.button !== 0) return;
      e.preventDefault();
      capture = e.pointerId;
      departX = e.clientX;
      largeurDepart = largeur();
      poignee.setPointerCapture(e.pointerId);
      poignee.focus();
    });
    poignee.addEventListener('pointermove', (e) => {
      if (capture === null || e.pointerId !== capture) return;
      const delta = e.clientX - departX;
      appliquer(volet === 'arbre' ? largeurDepart + delta : largeurDepart - delta);
    });
    const terminer = (e) => {
      if (capture === null || e.pointerId !== capture) return;
      capture = null;
      try { poignee.releasePointerCapture(e.pointerId); } catch { /* capture déjà rendue */ }
      memoriserLargeurs(largeurs);
    };
    poignee.addEventListener('pointerup', terminer);
    poignee.addEventListener('pointercancel', terminer);
    poignee.addEventListener('dblclick', () => {
      appliquer(volet === 'arbre' ? LARGEURS_DEFAUT.arbre : LARGEURS_DEFAUT.details);
      memoriserLargeurs(largeurs);
    });
    poignee.addEventListener('keydown', (e) => {
      let delta = 0;
      if (e.key === 'ArrowLeft') delta = volet === 'arbre' ? -16 : 16;
      else if (e.key === 'ArrowRight') delta = volet === 'arbre' ? 16 : -16;
      else if (e.key === 'Home') { appliquer(LARGEURS_BORNES[volet][0]); memoriserLargeurs(largeurs); return; }
      else if (e.key === 'End') { appliquer(LARGEURS_BORNES[volet][1]); memoriserLargeurs(largeurs); return; }
      else return;
      e.preventDefault();
      appliquer(largeur() + delta);
      memoriserLargeurs(largeurs);
    });
  }
}
installerPoignees();
$('[data-details-fermer]')?.addEventListener('click', () => {
  etat.detailsOuvert = false;
  appliquerEtatDetails();
});

/* ---------- démarrage ---------- */
// Une seule bibliothèque : la vue enregistrée, l'affichage (liste/vignettes) et le document ouvert
// viennent de l'URL ou du serveur. `/bibliotheque?vue=…&doc=…` arrive ici après la redirection 302.
// Les liens de l'accueil (« État du fonds », « Récents ») portent aussi leur filtre dans l'URL : on
// l'applique ICI, au chargement, et la vue est TRANSVERSE (tout le fonds, pas la racine du dossier).
const parametresDepart = new URLSearchParams(location.search);
etat.dossier = normaliserChemin(hote.dataset.dossier || parametresDepart.get('dossier') || '');
// Le dépôt GLOBAL lit le dossier courant sur CE nœud : une arrivée par lien profond (`?dossier=…`)
// doit le publier tout de suite, sinon le dépôt viserait la racine au lieu du dossier affiché.
hote.dataset.dossier = etat.dossier;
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

// L'en-tête et le volet sont peints avant même la première réponse (v4-documents-fluent).
// Liste/Vignettes : l'affichage EXPLICITE de l'URL (lien de partage, vue) gagne au démarrage ;
// sinon on reprend la présentation mémorisée de CE dossier (contrat v5, par dossier et par compte).
const affichageExplicite = (parametresDepart.get('affichage') || (hote.dataset.affichage === 'vignettes' ? 'vignettes' : '')).toLowerCase();
if (affichageExplicite === 'vignettes' || affichageExplicite === 'liste') changerVue(affichageExplicite, false);
else changerVue(lireVue(), false);
// La liste part EN PREMIER : l'arbre complet (une requête) vient ensuite et ne retarde pas les
// documents.
mettreAJourEntete();
appliquerEtatDetails();
viderDetails();
if ((hote.dataset.affichage || '') === 'vignettes') changerVue('vignettes');

// Téléphone : le rail est masqué par la feuille de style ; l'arbre de dossiers reste le geste
// d'entrée de la bibliothèque. On remonte le bloc « Bibliothèque » au-dessus de la liste.
if (window.matchMedia('(max-width: 768px)').matches) {
  const railBiblio = document.querySelector('[data-rail-biblio]');
  if (railBiblio && hote.parentElement) {
    railBiblio.setAttribute('data-mobile', '');
    hote.parentElement.insertBefore(railBiblio, hote);
  }
}

const initial = urlFiltree() ? null : donneesInitiales();
if (initial) {
  // Le serveur a rendu le premier écran de la racine : on peint sans nouvel aller-retour (v3-perf).
  etat.docs = initial.liste.documents || [];
  etat.facettes = initial.liste.facettes || {};
  etat.total = Number(initial.liste.total || 0);
  etat.page = Number(initial.liste.page || 1);
  etat.pages = Number(initial.liste.pages || 1);
  etat.dossiers = initial.arbre.enfants || [];
  chargerArbre(initial.arbre);
  rendreFil();
  rendreFiltres();
  rendreListe();
  // Le volet du dossier est peint AVANT la première réponse ; sans ce rappel il gardait les
  // compteurs vides du départ (0 document / 0 sous-dossier) alors que la liste en affichait 8.
  if (!etat.ficheId) rendreProprietesDossier();
  if (etat.docInitial > 0) selectionnerSeul(etat.docInitial);
  majSelection();
} else {
  // La liste part EN PREMIER : l'arbre complet (une requête) vient ensuite et ne retarde pas les
  // documents. Sur le serveur mono-processus, l'ordre évite la file devant l'affichage des pièces.
  charger().then(() => {
    if (etat.docInitial > 0) selectionnerSeul(etat.docInitial);
  });
  chargerArbre();
  majSelection();
}
