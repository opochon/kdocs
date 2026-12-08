/**
 * En-tête commun des écrans transposés : notifications natives et dialogues.
 * Aucun Bootstrap, aucun style posé par le script : les classes viennent de kg.css.
 */
(() => {
  'use strict';

  const notifications = document.querySelector('[data-action="notifications"]');
  const panneau = document.getElementById('notifications-communes');
  if (notifications && panneau) {
    const fermer = () => {
      panneau.hidden = true;
      notifications.setAttribute('aria-expanded', 'false');
    };
    notifications.addEventListener('click', (evenement) => {
      evenement.stopPropagation();
      const ouvert = panneau.hidden;
      panneau.hidden = !ouvert;
      notifications.setAttribute('aria-expanded', ouvert ? 'true' : 'false');
    });
    document.addEventListener('click', (evenement) => {
      if (panneau.hidden) return;
      if (panneau.contains(evenement.target) || notifications === evenement.target) return;
      fermer();
    });
    document.addEventListener('keydown', (evenement) => {
      if (evenement.key === 'Escape' && !panneau.hidden) {
        fermer();
        notifications.focus();
      }
    });
    panneau.querySelector('[data-action="notifications-fermer"]')?.addEventListener('click', fermer);
  }

  // Les menus natifs (details) se referment quand on choisit une entrée ou quand on clique ailleurs.
  for (const menu of document.querySelectorAll('details.kg-menu')) {
    menu.addEventListener('click', (evenement) => {
      if (evenement.target.closest('a, button:not(summary)')) menu.open = false;
    });
  }
  document.addEventListener('click', (evenement) => {
    for (const menu of document.querySelectorAll('details.kg-menu[open]')) {
      if (!menu.contains(evenement.target)) menu.open = false;
    }
  });

  // Tout bouton `data-fermer-dialogue` ferme le dialogue natif qui le contient.
  for (const bouton of document.querySelectorAll('[data-fermer-dialogue]')) {
    bouton.addEventListener('click', () => {
      const dialogue = bouton.closest('dialog');
      if (dialogue && typeof dialogue.close === 'function') dialogue.close();
      else if (dialogue) dialogue.removeAttribute('open');
    });
  }
})();
