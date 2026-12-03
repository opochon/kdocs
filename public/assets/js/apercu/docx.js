/**
 * Rendu Word .docx avec docx-preview (Apache-2.0) et JSZip (MIT), tous deux vendus localement.
 * docx-preview 0.4.1 attend le global `JSZip` : JSZip est donc chargé AVANT la brique, à la première
 * pièce Word. `useBase64URL` évite les URL blob non couvertes par la CSP de la coque.
 */
import { briqueGlobale } from './chargeur.js';
import { el } from '../explorateur/utils.js';

let docx = null;

async function briques() {
  if (docx) return docx;
  await briqueGlobale('/assets/vendor/jszip/jszip.min.js', 'JSZip');
  docx = await briqueGlobale('/assets/vendor/docx-preview/docx-preview.min.js', 'docx');
  return docx;
}

export async function afficher(conteneur, fiche, { signal } = {}) {
  const bibliotheque = await briques();
  const reponse = await fetch(fiche.rendu.url, { signal, credentials: 'same-origin' });
  if (!reponse.ok) throw new Error(await cause(reponse));
  const donnees = await reponse.arrayBuffer();
  if (signal?.aborted) throw new DOMException('abandon', 'AbortError');

  const styles = el('div', { class: 'docx-styles', 'aria-hidden': 'true' });
  const corps = el('div', { class: 'docx-corps bg-white p-2 rounded shadow-sm', 'data-testid': 'apercu-docx' });
  conteneur.append(styles, corps);

  await bibliotheque.renderAsync(donnees, corps, styles, {
    className: 'docx',
    inWrapper: true,
    breakPages: true,
    ignoreLastRenderedPageBreak: false,
    useBase64URL: true,
    renderHeaders: true,
    renderFooters: true,
    renderFootnotes: true,
    renderEndnotes: true,
  });

  return () => {
    corps.remove();
    styles.remove();
  };
}

async function cause(reponse) {
  try {
    const donnees = await reponse.json();
    return donnees && donnees.cause ? `aperçu indisponible : ${donnees.cause}` : `aperçu indisponible (HTTP ${reponse.status})`;
  } catch (erreur) {
    return `aperçu indisponible (HTTP ${reponse.status})`;
  }
}
