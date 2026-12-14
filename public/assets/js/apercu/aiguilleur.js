/**
 * Aiguilleur d'aperçu : un moteur par type de document, un seul aperçu vivant à la fois.
 *
 * - PDF -> PDF.js ; Word -> docx-preview ; tableur -> SheetJS ; image -> navigateur ; texte -> pre ;
 *   .eml -> HTML nettoyé ; le reste -> chaîne serveur LibreOffice existante.
 * - Changer de document ANNULAIT la requête et le rendu précédents (AbortController + nettoyage du
 *   moteur). Une brique n'est chargée qu'à la première pièce de son type (voir `chargeur.js`).
 * - Les moteurs sont importés À LA DEMANDE (import dynamique) : ouvrir la bibliothèque Documents ne
 *   télécharge plus docx, tableur, image, texte et serveur avant qu'un aperçu ne soit demandé.
 * - Un format non lisible produit un message nommé, jamais un cadre vide.
 */
import { vider } from '../explorateur/utils.js';

/** Chemin de chaque moteur : c'est la seule liste à tenir à jour. */
const MOTEURS = {
  pdf: './pdf.js',
  docx: './docx.js',
  tableur: './tableur.js',
  image: './image.js',
  texte: './texte.js',
  message: './message.js',
  serveur: './serveur.js',
};

/** Promesses d'import partagées : deux aperçus du même type n'ouvrent pas deux fois le module. */
const chargements = new Map();
let generation = 0;
let courant = null;

async function moteur(nom) {
  const chemin = MOTEURS[nom];
  if (!chemin) return null;
  if (!chargements.has(nom)) chargements.set(nom, import(chemin));
  return chargements.get(nom);
}

export function arreter() {
  ++generation;
  if (courant) {
    try { courant.detruire(); } catch (erreur) { /* déjà détruit */ }
    courant = null;
  }
}

export async function afficher(conteneur, fiche) {
  const jeton = ++generation;
  if (courant) {
    try { courant.detruire(); } catch (erreur) { /* déjà détruit */ }
  }
  vider(conteneur);
  const controleur = new AbortController();
  let detruireRendu = null;
  courant = { detruire: () => { controleur.abort(); if (detruireRendu) detruireRendu(); } };

  const rendu = fiche && fiche.rendu ? fiche.rendu : {};
  try {
    const module = await moteur(rendu.moteur);
    if (jeton !== generation) return undefined;
    if (!module) {
      afficherMessage(conteneur, rendu.message || 'aperçu indisponible : format non pris en charge');
      return undefined;
    }
    detruireRendu = await module.afficher(conteneur, fiche, { signal: controleur.signal });
    if (jeton !== generation) {
      if (detruireRendu) detruireRendu();
      return undefined;
    }
    return detruireRendu;
  } catch (erreur) {
    if (erreur && erreur.name === 'AbortError') return undefined;
    if (jeton !== generation) return undefined;
    vider(conteneur);
    afficherMessage(conteneur, erreur && erreur.message ? erreur.message : 'aperçu indisponible');
    return undefined;
  }
}

function afficherMessage(conteneur, cause) {
  const alerte = document.createElement('div');
  alerte.className = 'kg-alerte kg-alerte--info kg-m-0';
  alerte.setAttribute('role', 'status');
  alerte.setAttribute('data-testid', 'apercu-message');
  alerte.textContent = cause;
  conteneur.append(alerte);
}
