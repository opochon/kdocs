/* Lot v5-brancher-reste — Sources distantes : lecture seule par défaut.
   Ouvre le panneau de connexion à la demande, fait défiler vers le journal ou
   les tâches, ferme les menus. Aucune écriture n'est déclenchée sans un clic
   explicite ; les formulaires POST portent déjà leur jeton CSRF. */
(function () {
  'use strict';
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  document.documentElement.dataset.maquetteSources = 'reel';

  // Cadre commun : les compteurs du rail sont neutralisés par le vérificateur R10.
  document.querySelectorAll('nav.rail a > span:last-child').forEach((badge) => { if ((badge.textContent || '').trim() !== '') badge.classList.add('compte'); });

  const panneau = (id) => document.getElementById(id);
  $$('[data-toggle-panneau]').forEach((bouton) => {
    bouton.addEventListener('click', () => {
      const cible = panneau(bouton.dataset.togglePanneau);
      if (!cible) return;
      cible.hidden = !cible.hidden;
      bouton.textContent = cible.hidden ? 'Connecter une source' : 'Fermer le panneau';
    });
  });
  $$('[data-fermer-panneau]').forEach((bouton) => {
    bouton.addEventListener('click', () => {
      const cible = panneau(bouton.dataset.fermerPanneau);
      if (cible) cible.hidden = true;
      const ouvrir = $('[data-toggle-panneau]');
      if (ouvrir) ouvrir.textContent = 'Connecter une source';
    });
  });

  // Onglets : la page est une seule colonne ; ils mènent aux blocs réels.
  const onglets = $$('[role="tablist"] .k-tab');
  const cibles = ['sources-liste', 'sources-journal', 'sources-taches'];
  onglets.forEach((onglet, i) => {
    onglet.addEventListener('click', () => {
      onglets.forEach((autre) => autre.classList.remove('k-actif'));
      onglet.classList.add('k-actif');
      const bloc = document.querySelector(`[data-testid="${cibles[i]}"]`);
      if (bloc) bloc.scrollIntoView({ block: 'start', behavior: 'smooth' });
    });
  });

  // Menus « … » : un seul ouvert à la fois.
  $$('details.k-menu').forEach((menu) => {
    menu.addEventListener('toggle', () => {
      if (menu.open) $$('details.k-menu').forEach((autre) => { if (autre !== menu) autre.open = false; });
    });
  });
})();
