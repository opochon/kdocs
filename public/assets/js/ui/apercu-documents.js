/**
 * Aperçu des formats AUTRES que PDF dans le volet Documents.
 *
 * La visionneuse du cadre ne sait rendre que le PDF. L'aiguilleur du secteur Recherche & aperçu
 * connaît tous les moteurs (docx-preview, SheetJS, image, texte, chaîne serveur) et garde un seul
 * aperçu vivant à la fois. Ce module lit la FICHE du document ouvert (`/explorateur/document/{id}`,
 * qui porte `rendu.moteur` et les bons octets), et branche l'aiguilleur quand le moteur n'est pas
 * celui de la visionneuse.
 *
 * Il est chargé AVANT `visionneuse.js` : la pièce non PDF est retirée du document avant que la
 * visionneuse n'initialise ses `[data-visionneuse]`, donc aucun double rendu. Le PDF garde la
 * visionneuse (pagination, page 1/N, flèches).
 */
import { afficher } from '../apercu/aiguilleur.js';

const racine = document.querySelector('[data-testid="ecran-documents"]');
const hote = racine ? racine.querySelector('[data-details-apercu]') : null;
const visionneuse = hote ? hote.querySelector('[data-visionneuse]') : null;
const id = Number(new URL(window.location.href).searchParams.get('doc') || 0);

if (hote && visionneuse && id > 0) {
  const zone = document.createElement('div');
  zone.className = 'apercu-aiguilleur';
  zone.style.cssText = 'width:100%';
  fetch(`/explorateur/document/${id}`, { headers: { Accept: 'application/json' } })
    .then((reponse) => (reponse.ok ? reponse.json() : Promise.reject(new Error('fiche indisponible'))))
    .then(async (fiche) => {
      const moteur = fiche && fiche.rendu ? String(fiche.rendu.moteur || '') : '';
      if (moteur === '' || moteur === 'pdf') return; // la visionneuse fait le travail
      visionneuse.replaceWith(zone);
      await afficher(zone, fiche);
    })
    .catch(() => {
      // Aucun cadre muet : le format est nommé. La visionneuse reste en place si elle peut servir.
      if (!zone.isConnected) return;
      zone.innerHTML = '<p data-testid="apercu-message">Aperçu indisponible pour ce format.</p>';
    });
}
