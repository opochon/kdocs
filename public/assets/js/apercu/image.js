/**
 * Images (png, jpg, webp, gif, bmp, avif et TIFF converti en PNG par le serveur) : le navigateur fait
 * le rendu, l'URL vient de la route d'aperçu existante. Un échec est nommé, jamais un cadre vide.
 */
import { el } from '../explorateur/utils.js';

export async function afficher(conteneur, fiche, { signal } = {}) {
  const image = el('img', {
    class: 'img-fluid d-block mx-auto rounded shadow-sm bg-white',
    alt: fiche.titre || fiche.nom || 'aperçu image',
    loading: 'eager',
    'data-testid': 'apercu-image',
  });
  const promesse = new Promise((resolve, reject) => {
    image.addEventListener('load', () => resolve(), { once: true });
    image.addEventListener('error', () => reject(new Error('aperçu indisponible : image illisible')), { once: true });
  });
  if (signal) signal.addEventListener('abort', () => reject(new DOMException('abandon', 'AbortError')), { once: true });
  conteneur.append(image);
  image.src = fiche.rendu.url;
  await promesse;

  return () => image.remove();
}
