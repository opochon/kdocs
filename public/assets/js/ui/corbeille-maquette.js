/**
 * Corbeille de la maquette (lot v5-gabarits) : « Restaurer (sélection) ».
 *
 * Le script commun `liste-volet-exploitation.js` restaure une sélection par une
 * boucle de `fetch` puis `location.assign`. Pour UNE seule ligne cochée, on
 * soumet directement son formulaire : la navigation est immédiate et
 * déterministe (même geste, même route POST, même CSRF). Plusieurs lignes
 * restent prises en charge par le script commun.
 */
document.addEventListener('click', (evenement) => {
  const bouton = evenement.target.closest?.('[data-restaurer-selection]');
  if (!bouton) return;
  const hote = document.querySelector('[data-liste-volet]');
  if (!hote) return;
  const coches = [...hote.querySelectorAll('[data-selection]:checked')];
  if (coches.length !== 1) return;
  const ligne = coches[0].closest('tr');
  const formulaire = ligne?.querySelector('form[data-form-restaurer]');
  if (!formulaire) return;
  evenement.preventDefault();
  evenement.stopImmediatePropagation();
  if (typeof formulaire.requestSubmit === 'function') {
    formulaire.requestSubmit();
  } else {
    formulaire.submit();
  }
}, true);
