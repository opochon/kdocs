/**
 * Courriels .eml : le serveur rend déjà le HTML nettoyé par le lecteur zbateson existant (secteur
 * Jonctions). Le client le nettoie UNE SECONDE FOIS avant insertion : aucune balise active, aucun
 * gestionnaire d'événement, aucune ressource distante.
 */
import { el } from '../explorateur/utils.js';

const BALISES = new Set(['P', 'DIV', 'SPAN', 'BR', 'B', 'I', 'U', 'STRONG', 'EM', 'UL', 'OL', 'LI', 'BLOCKQUOTE',
  'TABLE', 'THEAD', 'TBODY', 'TR', 'TD', 'TH', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'A', 'PRE', 'CODE', 'HR', 'IMG']);

export async function afficher(conteneur, fiche, { signal } = {}) {
  const reponse = await fetch(fiche.rendu.url, { signal, credentials: 'same-origin' });
  if (!reponse.ok) throw new Error(await cause(reponse));
  const html = await reponse.text();
  if (signal?.aborted) throw new DOMException('abandon', 'AbortError');

  const source = new DOMParser().parseFromString(html, 'text/html');
  const cible = el('div', { class: 'bg-white border rounded p-3', 'data-testid': 'apercu-message' });
  for (const enfant of source.body.childNodes) copier(enfant, cible);
  conteneur.append(cible);

  return () => cible.remove();
}

function copier(source, cible) {
  if (source.nodeType === Node.TEXT_NODE) {
    cible.append(document.createTextNode(source.textContent || ''));
    return;
  }
  if (source.nodeType !== Node.ELEMENT_NODE) return;
  const balise = source.tagName.toUpperCase();
  if (!BALISES.has(balise)) return;
  const noeud = document.createElement(balise.toLowerCase());
  if (balise === 'A') {
    const href = source.getAttribute('href') || '';
    if (href.startsWith('/') || href.startsWith('#')) noeud.setAttribute('href', href);
  }
  if (balise === 'IMG') {
    const src = source.getAttribute('src') || '';
    if (src.startsWith('/')) noeud.setAttribute('src', src);
    noeud.setAttribute('alt', source.getAttribute('alt') || '');
  }
  for (const enfant of source.childNodes) copier(enfant, noeud);
  cible.append(noeud);
}

async function cause(reponse) {
  try {
    const donnees = await reponse.json();
    return donnees && donnees.cause ? `aperçu indisponible : ${donnees.cause}` : `aperçu indisponible (HTTP ${reponse.status})`;
  } catch (erreur) {
    return `aperçu indisponible (HTTP ${reponse.status})`;
  }
}
