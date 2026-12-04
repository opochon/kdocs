/**
 * Rendu PDF page à page avec PDF.js (version vendue localement, Apache-2.0). Document unique en cache :
 * changer de PDF détruit le précédent, et un changement de document annule le rendu en cours. Le
 * contrôleur de texte superpose les glyphes de la page ; la recherche saute à la première page qui
 * contient le terme demandé.
 */
import { briqueGlobale } from './chargeur.js';
import { el, vider } from '../explorateur/utils.js';

const VERSION = '3.11.174';
const URL_BIBLIOTHEQUE = '/assets/vendor/pdfjs/pdf.min.js';
const URL_WORKER = '/assets/vendor/pdfjs/pdf.worker.min.js';

let bibliotheque = null;
let documentCourant = null;
let prechargement = null;   // { url, tache, promesse } — un seul voisin lu à l'avance

async function lib() {
  if (bibliotheque) return bibliotheque;
  bibliotheque = await briqueGlobale(URL_BIBLIOTHEQUE, 'pdfjsLib');
  bibliotheque.GlobalWorkerOptions.workerSrc = URL_WORKER;
  return bibliotheque;
}

/**
 * Lit le PDF SUIVANT à l'avance (sélection sans rechargement de /recherche) : PDF.js télécharge et
 * analyse le fichier pendant que l'utilisateur lit la pièce courante. La sélection consomme ensuite
 * ce document déjà prêt (budget de 400 ms du lot v3-apercu). Un échec retombe sur la lecture normale.
 */
export function precharger(url) {
  if (typeof url !== 'string' || url === '' || prechargement?.url === url || documentCourant?.url === url) return;
  const ancien = prechargement;
  if (ancien) ancien.promesse.then((pdf) => pdf?.destroy?.()).catch(() => {});
  const entree = { url, tache: null, promesse: null };
  entree.promesse = lib()
    .then((pdfjs) => {
      entree.tache = pdfjs.getDocument({ url, withCredentials: true });
      return entree.tache.promise;
    })
    .catch(() => {
      if (prechargement === entree) prechargement = null;
      return null;
    });
  prechargement = entree;
}

/** Résout vrai quand le PDF préchargé est prêt (ou faux s'il n'y en a plus). */
export function prechargementPret() {
  return prechargement ? prechargement.promesse.then((pdf) => pdf !== null) : Promise.resolve(false);
}

export async function afficher(conteneur, fiche, { signal } = {}) {
  const pdfjs = await lib();
  if (signal?.aborted) throw new DOMException('abandon', 'AbortError');
  const url = fiche.rendu.url;

  if (!documentCourant || documentCourant.url !== url) {
    if (documentCourant) {
      try { await documentCourant.tache.destroy(); } catch (erreur) { /* déjà détruit */ }
    }
    let tache;
    let pdf;
    if (prechargement?.url === url) {
      const pret = prechargement;
      prechargement = null;   // consommé : il appartient au document affiché
      pdf = await pret.promesse;
      tache = pret.tache;
    }
    if (!pdf || !tache) {
      tache = pdfjs.getDocument({ url, withCredentials: true });
      pdf = await tache.promise;
    }
    documentCourant = { url, tache, pdf };
    if (signal) signal.addEventListener('abort', () => { tache.destroy().catch(() => {}); }, { once: true });
  }
  const pdf = documentCourant.pdf;
  const total = pdf.numPages;

  const barre = el('div', { class: 'd-flex flex-wrap align-items-center gap-1 mb-2', 'data-testid': 'apercu-pdf-barre' });
  const precedent = el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', 'data-testid': 'apercu-pdf-precedent', text: '‹' });
  const suivant = el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', 'data-testid': 'apercu-pdf-suivant', text: '›' });
  const pageLabel = el('span', { class: 'small text-body-secondary mx-1', 'data-testid': 'apercu-pdf-page' });
  const zoomMoins = el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', text: '−' });
  const zoomPlus = el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', text: '+' });
  const recherche = el('input', {
    type: 'search', class: 'form-control form-control-sm ms-auto', style: 'max-width: 12rem',
    placeholder: 'Rechercher dans le texte', 'aria-label': 'Rechercher dans le texte',
    'data-testid': 'apercu-pdf-recherche',
  });
  // Lot v3-apercu : le terme de la recherche d'écran arrive déjà renseigné, et l'occurrence
  // suivante saute de page sans quitter la liste.
  const occurrence = el('button', {
    type: 'button', class: 'btn btn-sm btn-outline-secondary', text: 'Occurrence suivante',
    'data-testid': 'apercu-pdf-occurrence', title: 'Occurrence suivante (Entrée)',
  });
  const termeInitial = String(fiche.recherche || '').trim();
  if (termeInitial !== '') recherche.value = termeInitial;
  barre.append(precedent, suivant, pageLabel, zoomMoins, zoomPlus, recherche, occurrence);

  const zone = el('div', {
    class: 'position-relative bg-body-tertiary p-1 rounded overflow-auto',
    tabindex: '0', 'data-testid': 'apercu-pdf', 'aria-label': 'Aperçu PDF',
    style: 'max-height: 70vh',
  });
  const toile = el('canvas', { class: 'd-block mx-auto bg-white shadow-sm' });
  const couche = el('div', { class: 'position-absolute top-0 start-0', 'data-testid': 'apercu-pdf-texte', style: 'pointer-events:none' });
  zone.append(toile, couche);

  conteneur.append(barre, zone);
  let page = 1;
  let echelle = 1.15;
  let tacheRendu = null;
  let textes = new Map();
  let terme = '';

  async function textePage(numero) {
    if (textes.has(numero)) return textes.get(numero);
    const p = await pdf.getPage(numero);
    const contenu = await p.getTextContent();
    const valeur = contenu.items.map((item) => (item.str || '')).join(' ').replace(/\s+/g, ' ').trim();
    textes.set(numero, { page: p, texte: valeur, items: contenu.items });
    return textes.get(numero);
  }

  async function dessiner(numero) {
    if (tacheRendu) {
      try { tacheRendu.cancel(); } catch (erreur) { /* rendu déjà terminé */ }
      tacheRendu = null;
    }
    const { page: p, items } = await textePage(numero);
    const viewport = p.getViewport({ scale: echelle });
    const dpr = window.devicePixelRatio || 1;
    toile.width = Math.floor(viewport.width * dpr);
    toile.height = Math.floor(viewport.height * dpr);
    toile.style.width = `${Math.floor(viewport.width)}px`;
    toile.style.height = `${Math.floor(viewport.height)}px`;
    tacheRendu = p.render({
      canvasContext: toile.getContext('2d'),
      viewport,
      transform: dpr !== 1 ? [dpr, 0, 0, dpr, 0, 0] : undefined,
    });
    await tacheRendu.promise;
    tacheRendu = null;
    dessinerTexte(p, viewport, items, pdfjs);
    pageLabel.textContent = `Page ${numero} / ${total}`;
    precedent.disabled = numero <= 1;
    suivant.disabled = numero >= total;
  }

  function dessinerTexte(p, viewport, items, pdfjs) {
    vider(couche);
    couche.style.width = `${Math.floor(viewport.width)}px`;
    couche.style.height = `${Math.floor(viewport.height)}px`;
    for (const item of items) {
      if (!item.str) continue;
      const transform = pdfjs.Util.transform(viewport.transform, item.transform);
      const taille = Math.max(6, Math.hypot(transform[2], transform[3]));
      const span = el('span', {
        text: item.str,
        style: `position:absolute;left:${transform[4]}px;top:${transform[5] - taille}px;`
          + `font-size:${taille}px;font-family:sans-serif;white-space:pre;`
          + `color:${terme && item.str.toLocaleLowerCase('fr').includes(terme) ? '#000' : 'transparent'};`,
      });
      if (terme && item.str.toLocaleLowerCase('fr').includes(terme)) {
        span.className = 'bg-warning bg-opacity-50';
      }
      couche.append(span);
    }
  }

  async function aller(numero) {
    page = Math.max(1, Math.min(total, numero));
    await dessiner(page);
  }

  /** Première page qui contient le terme, à partir de `depart`, puis en bouclant. */
  async function pageQuiContient(depart) {
    for (let n = Math.max(1, depart); n <= total; n++) {
      const { texte } = await textePage(n);
      if (texte.toLocaleLowerCase('fr').includes(terme)) return n;
    }
    for (let n = 1; n < Math.max(1, depart); n++) {
      const { texte } = await textePage(n);
      if (texte.toLocaleLowerCase('fr').includes(terme)) return n;
    }
    return 0;
  }

  async function chercher(valeur) {
    terme = valeur.trim().toLocaleLowerCase('fr');
    if (terme === '') { await dessiner(page); return; }
    const trouvee = await pageQuiContient(1);
    if (trouvee > 0) await aller(trouvee);
    else await dessiner(page);
  }

  /** « Occurrence suivante » saute à la page suivante qui contient le terme. */
  async function occurrenceSuivante() {
    if (terme === '') return;
    let trouvee = 0;
    for (let n = page + 1; n <= total && trouvee === 0; n++) {
      const { texte } = await textePage(n);
      if (texte.toLocaleLowerCase('fr').includes(terme)) trouvee = n;
    }
    if (trouvee === 0) trouvee = await pageQuiContient(1);
    if (trouvee > 0) await aller(trouvee);
  }

  precedent.addEventListener('click', () => { aller(page - 1).catch(() => {}); });
  suivant.addEventListener('click', () => { aller(page + 1).catch(() => {}); });
  zoomMoins.addEventListener('click', () => { echelle = Math.max(0.5, echelle - 0.15); dessiner(page).catch(() => {}); });
  zoomPlus.addEventListener('click', () => { echelle = Math.min(3, echelle + 0.15); dessiner(page).catch(() => {}); });
  occurrence.addEventListener('click', () => { occurrenceSuivante().catch(() => {}); });
  let minuterie = null;
  recherche.addEventListener('input', () => {
    clearTimeout(minuterie);
    minuterie = setTimeout(() => { chercher(recherche.value).catch(() => {}); }, 200);
  });
  recherche.addEventListener('keydown', (evenement) => {
    if (evenement.key !== 'Enter') return;
    evenement.preventDefault();
    occurrenceSuivante().catch(() => {});
  });
  zone.addEventListener('keydown', (evenement) => {
    if (evenement.key === 'ArrowRight' || evenement.key === 'PageDown') { evenement.preventDefault(); aller(page + 1).catch(() => {}); }
    if (evenement.key === 'ArrowLeft' || evenement.key === 'PageUp') { evenement.preventDefault(); aller(page - 1).catch(() => {}); }
  });

  await dessiner(1);
  if (termeInitial !== '') await chercher(termeInitial);

  return () => {
    clearTimeout(minuterie);
    if (tacheRendu) { try { tacheRendu.cancel(); } catch (erreur) { /* terminé */ } }
    barre.remove();
    zone.remove();
  };
}

export const version = VERSION;
