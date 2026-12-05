/* Lot v5-brancher-reste — gestes réels de l'écran Application.
   Les cartes d'état et les tâches viennent du serveur ; seules « État et version »
   est rendue ici, les autres sections gardent l'écran complet réel
   (`?classique=1`). Aucune version ni tâche de la maquette n'est affichée. */
(function () {
  'use strict';
  const data = JSON.parse(document.getElementById('ged-maquette-valeurs')?.textContent || '{}');
  const meta = data._meta || {};
  const csrf = meta.csrf || document.querySelector('meta[name="ged-csrf"]')?.content || '';
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  const texte = (el, valeur) => { if (el) el.textContent = valeur == null ? '' : String(valeur); };
  document.documentElement.dataset.maquetteApplication = 'reel';

  // Cadre commun : les compteurs du rail sont neutralisés par le vérificateur R10.
  document.querySelectorAll('nav.rail a span').forEach((badge) => { if ((badge.textContent || '').trim() !== '') badge.classList.add('compte'); });

  // Sections : chacune mène à la source réelle ; les autres gardent l'écran complet.
  const sections = $$('nav[aria-label="Sections"] button');
  const cibles = (meta.sections || []).map((section, i) => (i === 0 ? '/application' : '/application?classique=1#' + (section[1] || '')));
  sections.forEach((bouton, i) => {
    bouton.style.cursor = 'pointer';
    bouton.addEventListener('click', () => { location.href = cibles[i] || '/application?classique=1'; });
  });

  // Ligne « Mise à jour » : version et état RÉELS.
  const ligne = $$('span').find((el) => (el.textContent || '').indexOf('Version installée') !== -1);
  if (ligne && meta.mise_a_jour) {
    const petit = $('span', ligne);
    if (petit) texte(petit, meta.mise_a_jour);
    else texte(ligne, meta.mise_a_jour);
  }

  // Vérifier / Notes de version : l'écran complet porte le diagnostic et l'historique.
  ['verifier', 'notes-de-version'].forEach((id) => {
    const bouton = $(`[data-testid="${id}"]`);
    if (bouton) bouton.addEventListener('click', () => { location.href = meta.classique_url || '/application?classique=1'; });
  });

  // « Lancer » d'une tâche : route réelle et méthode réelle (POST sous CSRF).
  const actions = meta.taches_actions || [];
  $$('[data-testid="lancer"]').forEach((bouton, i) => {
    const action = actions[i];
    if (!action || !action.action) return;
    bouton.addEventListener('click', () => {
      if (String(action.methode).toLowerCase() === 'post') {
        const form = document.createElement('form');
        form.method = 'post'; form.action = action.action;
        const jeton = document.createElement('input'); jeton.type = 'hidden'; jeton.name = 'csrf'; jeton.value = csrf;
        const confirmation = document.createElement('input'); confirmation.type = 'hidden'; confirmation.name = 'confirmation'; confirmation.value = '1';
        form.appendChild(jeton); form.appendChild(confirmation); document.body.appendChild(form); form.submit();
      } else {
        location.href = action.action;
      }
    });
  });
})();
