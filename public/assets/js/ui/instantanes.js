/**
 * Instantanés : compteur de sélection des changements et des fichiers. Aucun état métier ici — les
 * boutons restent des formulaires POST sous CSRF ; le script ne fait qu'activer/désactiver le geste
 * quand la sélection est vide, et affiche son nombre.
 */
(function () {
  'use strict';

  var formulaires = [
    { form: 'form-restaurer-selection', bouton: '[data-testid="instantanes-restaurer-selection-bouton"]' },
    { form: 'form-restaurer-fichiers', bouton: '[data-testid="instantanes-restaurer-fichiers-bouton"]' }
  ];

  formulaires.forEach(function (definition) {
    var form = document.getElementById(definition.form);
    if (!form) return;
    var bouton = form.querySelector(definition.bouton);
    var compteur = form.querySelector('[data-selection-nombre]');
    if (!bouton) return;

    function maj() {
      var coches = document.querySelectorAll('input[type="checkbox"][form="' + definition.form + '"]:checked');
      var nombre = coches.length;
      if (compteur) compteur.textContent = String(nombre);
      bouton.disabled = nombre === 0;
    }

    document.addEventListener('change', function (evenement) {
      var cible = evenement.target;
      if (cible instanceof HTMLInputElement && cible.type === 'checkbox' && cible.getAttribute('form') === definition.form) {
        maj();
      }
    });
    maj();
  });
})();
