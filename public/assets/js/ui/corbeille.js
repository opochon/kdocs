/**
 * Corbeille — purge EXPLICITE (lot v5-admin).
 *
 * La barre de commandes ne purge qu'UN document à la fois : le bouton de la ligne choisie prépare le
 * formulaire de confirmation (action + nom du document), puis la modale Bootstrap s'ouvre. Une pièce
 * sous conservation légale n'offre pas la purge ; le service la refuse de toute façon.
 */
const cadre = document.querySelector('[data-testid="ecran-corbeille"]');

if (cadre) {
  const formulaire = cadre.querySelector('[data-form-purger]');
  const dialogue = cadre.querySelector('#modal-purger');
  const nom = cadre.querySelector('[data-purge-nom]');
  const message = cadre.querySelector('[data-message-selection]');

  function preparer(declencheur) {
    if (!formulaire || !declencheur) return false;
    formulaire.setAttribute('action', declencheur.getAttribute('data-purge-action') || '');
    if (nom) nom.textContent = declencheur.getAttribute('data-purge-titre') || '—';
    if (dialogue && typeof dialogue.showModal === 'function') dialogue.showModal();
    return true;
  }

  function signaler(texte) {
    if (!message) return;
    message.hidden = false;
    message.textContent = texte;
  }

  for (const declencheur of cadre.querySelectorAll('[data-purger]')) {
    declencheur.addEventListener('click', (evenement) => {
      if (declencheur.disabled) {
        evenement.preventDefault();
        signaler('Conservation légale : cette pièce ne peut pas être purgée.');
        return;
      }
      preparer(declencheur);
    });
  }

  const commande = cadre.querySelector('[data-purger-selection]');
  if (commande) {
    commande.addEventListener('click', (evenement) => {
      const coches = [...cadre.querySelectorAll('[data-selection]:checked')];
      if (coches.length !== 1) {
        evenement.preventDefault();
        evenement.stopImmediatePropagation();
        signaler('La purge se fait document par document : cochez une seule ligne, puis « Purger… ».');
        return;
      }
      const declencheur = coches[0].closest('tr')?.querySelector('[data-purger]');
      if (!declencheur || declencheur.disabled) {
        evenement.preventDefault();
        evenement.stopImmediatePropagation();
        signaler('Conservation légale : cette pièce ne peut pas être purgée.');
        return;
      }
      preparer(declencheur);
    });
  }
}
