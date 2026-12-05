/**
 * Conflit de versions — gestes de l'écran transposé (lot v5-brancher-documents).
 *
 * Le gabarit porte désormais les quatre issues (liens et formulaires POST réels,
 * CSRF du fournisseur) et ses `data-testid`. Ce fichier ne fabrique aucune
 * donnée : il ne complète que les repères absents pour les parcours existants.
 */
(() => {
  const racine = document.querySelector('[data-testid="ecran-conflit"]') || document.querySelector('body > div');
  if (!racine) return;

  const url = new URL(window.location.href);
  const morceaux = url.pathname.split('/').filter(Boolean);
  const docId = Number(morceaux[1] || 0);
  const jeton = morceaux[3] || '';

  racine.setAttribute('data-testid', 'ecran-conflit');
  racine.setAttribute('data-document-id', String(docId));
  racine.setAttribute('data-conflit-id', jeton);

  const poser = (selecteur, testid) => {
    const el = racine.querySelector(selecteur);
    if (el && !el.hasAttribute('data-testid')) el.setAttribute('data-testid', testid);
    return el;
  };

  poser('[data-testid="conflit-version-autre"]', 'conflit-version-autre');
  poser('[data-testid="conflit-version-mienne"]', 'conflit-version-mienne');
  poser('[data-testid="conflit-actions"]', 'conflit-actions');
  poser('[data-testid="conflit-etat"]', 'conflit-etat');

  const telecharger = racine.querySelector('[data-testid="conflit-copie-mienne"]');
  if (!telecharger && docId > 0 && jeton !== '') {
    const lien = document.createElement('a');
    lien.href = '/documents/' + docId + '/conflit/' + jeton + '/copie?cote=mine';
    lien.setAttribute('data-testid', 'conflit-copie-mienne');
    lien.textContent = 'Télécharger ma copie';
    racine.appendChild(lien);
  }
})();
