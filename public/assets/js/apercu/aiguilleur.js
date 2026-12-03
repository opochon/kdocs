/**
 * Aiguilleur d'aperçu : un moteur par type de document, un seul aperçu vivant à la fois.
 *
 * - PDF -> PDF.js ; Word -> docx-preview ; tableur -> SheetJS ; image -> navigateur ; texte -> pre ;
 *   .eml -> HTML nettoyé ; le reste -> chaîne serveur LibreOffice existante.
 * - Changer de document ANNULAIT la requête et le rendu précédents (AbortController + nettoyage du
 *   moteur). Une brique n'est chargée qu'à la première pièce de son type (voir `chargeur.js`).
 * - Un format non lisible produit un message nommé, jamais un cadre vide.
 */
import * as pdf from './pdf.js';
import * as docx from './docx.js';
import * as tableur from './tableur.js';
import * as image from './image.js';
import * as texte from './texte.js';
import * as message from './message.js';
import * as serveur from './serveur.js';
import { vider } from '../explorateur/utils.js';

const MOTEURS = { pdf, docx, tableur, image, texte, message, serveur };
let generation = 0;
let courant = null;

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
  const module = MOTEURS[rendu.moteur];
  if (!module) {
    afficherMessage(conteneur, rendu.message || 'aperçu indisponible : format non pris en charge');
    return undefined;
  }
  try {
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
  alerte.className = 'alert alert-secondary mb-0';
  alerte.setAttribute('role', 'status');
  alerte.setAttribute('data-testid', 'apercu-message');
  alerte.textContent = cause;
  conteneur.append(alerte);
}
