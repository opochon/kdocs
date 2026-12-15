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
 *
 * Le volet est remplacé sans rechargement au clic simple sur une ligne de Documents : le même
 * branchement est rejoué sur le nouveau volet (`ged:volet-insere`), puis le module signale
 * `ged:volet-pret` pour que la visionneuse (PDF) prenne la main.
 */
import { afficher } from '../apercu/aiguilleur.js';

window.gedApercuDocumentsActif = true;

function signalerPret(hote) {
  document.dispatchEvent(new CustomEvent('ged:volet-pret', { detail: { hote } }));
}

/**
 * Branche l'aiguilleur sur le volet d'aperçu d'un document.
 * `signaler` est vrai pour un volet inséré à la volée (le chargement initial laisse la visionneuse
 * s'initialiser elle-même en fin de module, comme avant).
 */
function brancher(hote, id, signaler = false) {
  if (!hote) {
    if (signaler) signalerPret(hote);
    return;
  }
  const visionneuse = hote.querySelector('[data-visionneuse]');
  if (!visionneuse || !(id > 0)) {
    if (signaler) signalerPret(hote);
    return;
  }
  const zone = document.createElement('div');
  zone.className = 'apercu-aiguilleur';
  zone.style.cssText = 'width:100%';
  fetch(`/explorateur/document/${id}`, { headers: { Accept: 'application/json' } })
    .then((reponse) => (reponse.ok ? reponse.json() : Promise.reject(new Error('fiche indisponible'))))
    .then(async (fiche) => {
      const moteur = fiche && fiche.rendu ? String(fiche.rendu.moteur || '') : '';
      if (moteur === '' || moteur === 'pdf') {
        // la visionneuse fait le travail
        if (signaler) signalerPret(hote);
        return;
      }
      visionneuse.replaceWith(zone);
      if (signaler) signalerPret(hote);
      await afficher(zone, fiche);
    })
    .catch(() => {
      // Aucun cadre muet : le format est nommé. La visionneuse reste en place si elle peut servir.
      if (!zone.isConnected) {
        if (signaler) signalerPret(hote);
        return;
      }
      zone.innerHTML = '<p data-testid="apercu-message">Aperçu indisponible pour ce format.</p>';
    });
}

const racine = document.querySelector('[data-testid="ecran-documents"]');
const hote = racine ? racine.querySelector('[data-details-apercu]') : null;
const id = Number(new URL(window.location.href).searchParams.get('doc') || 0);
if (hote && id > 0) brancher(hote, id, false);

document.addEventListener('ged:volet-insere', (evenement) => {
  const details = evenement.detail || {};
  brancher(details.hote, Number(details.docId || 0), true);
});
