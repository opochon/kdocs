/**
 * Repli serveur : les formats que le navigateur ne rend pas (.doc, .odt, .pptx…) passent par la chaîne
 * EXISTANTE `src/Apercu` (LibreOffice -> PDF -> PDF.js). Le contenu est demandé À LA CARTE : si le
 * serveur répond un PDF, on le donne à PDF.js ; si une image, au rendu image ; si un JSON nommé, on
 * affiche sa cause (jamais un cadre muet).
 */
import * as pdf from './pdf.js';
import * as image from './image.js';

export async function afficher(conteneur, fiche, options = {}) {
  const reponse = await fetch(fiche.rendu.url, { signal: options.signal, credentials: 'same-origin' });
  if (!reponse.ok) throw new Error(await cause(reponse));
  const type = (reponse.headers.get('content-type') || '').toLowerCase();
  if (type.startsWith('application/pdf')) {
    return pdf.afficher(conteneur, { ...fiche, rendu: { ...fiche.rendu, moteur: 'pdf', url: fiche.rendu.url } }, options);
  }
  if (type.startsWith('image/')) {
    return image.afficher(conteneur, { ...fiche, rendu: { ...fiche.rendu, moteur: 'image', url: fiche.rendu.url } }, options);
  }
  throw new Error('aperçu indisponible : format non rendu par le navigateur');
}

async function cause(reponse) {
  try {
    const donnees = await reponse.json();
    return donnees && donnees.cause ? `aperçu indisponible : ${donnees.cause}` : `aperçu indisponible (HTTP ${reponse.status})`;
  } catch (erreur) {
    return `aperçu indisponible (HTTP ${reponse.status})`;
  }
}
