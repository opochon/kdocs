/**
 * Cadre commun des écrans maquette (lot v5-brancher-fiche).
 *
 * Les composants Entete/Rail générés portent la structure de la maquette mais
 * pas les repères du cadre historique attendus par la vérification d'interface
 * (`header.top`, `nav.rail[data-testid="menu"]`). Ce script pose ces repères sur
 * les éléments RÉELS déjà rendus : aucun doublon, aucune structure inventée.
 */
(() => {
  // Chargé par `Ecran::scripts()` pour tous les écrans maquette ; certains écrans peuvent
  // le déclarer en plus. Le second passage ne doit ni doubler les écouteurs ni rejouer les
  // boucles : le repère est idempotent.
  if (document.documentElement.dataset.cadreMaquette === '1') return;
  document.documentElement.dataset.cadreMaquette = '1';

  const entete = document.querySelector('header.top, header[data-testid="entete"], header[data-testid="entete-commun"]');
  if (entete && !entete.classList.contains('top')) entete.classList.add('top');

  const rail = document.querySelector('nav.rail');
  if (rail && !rail.hasAttribute('data-testid')) rail.setAttribute('data-testid', 'menu');

  // L'état actif du rail maquette est posé en style inline par le gabarit. On le déplace
  // sur `aria-current="page"` (même rendu via fluent-ged.css) pour que le cadre commun soit
  // identique d'un écran à l'autre (R10) sans perdre le repère visuel de la page courante.
  for (const lien of rail ? rail.querySelectorAll('a') : []) {
    const style = lien.getAttribute('style') || '';
    if (!style.includes('background:#ebebeb')) continue;
    lien.setAttribute('aria-current', 'page');
    lien.setAttribute('style', style
      .replaceAll('background:#ebebeb;', '')
      .replaceAll('font-weight:600;', '')
      .replaceAll('box-shadow:inset 3px 0 #0f6cbd;', ''));
  }

  // Groupe Administration : ouvert dès que l'écran courant en fait partie, sans clic. Le lien
  // courant porte le repère (aria-current) et reste la seule entrée active visible ; le résumé
  // ne le duplique pas. L'adresse sert de repli si le serveur n'a pas marqué l'entrée.
  const groupeAdministration = rail ? rail.querySelector('details.kg-rail__admin') : null;
  if (groupeAdministration) {
    const liensAdmin = [...groupeAdministration.querySelectorAll('a')];
    const chemin = window.location.pathname.replace(/\/+$/, '') || '/';
    const actifAdmin = liensAdmin.find((lien) => lien.getAttribute('aria-current') === 'page')
      || liensAdmin.find((lien) => {
        const href = (lien.getAttribute('href') || '').replace(/\/+$/, '');
        return href !== '' && (chemin === href || chemin.startsWith(href + '/'));
      });
    if (actifAdmin) {
      groupeAdministration.open = true;
      actifAdmin.setAttribute('aria-current', 'page');
      const resume = groupeAdministration.querySelector('summary');
      if (resume) resume.removeAttribute('aria-current');
    }
  }

  // Compteur du rail : la maquette rend le badge sans classe ; les parcours et les budgets le
  // lisent par `.compte`, comme le rail historique. Même valeur, même place, aucun doublon.
  for (const badge of rail ? rail.querySelectorAll('a > span:last-child') : []) {
    if ((badge.textContent || '').trim() !== '') badge.classList.add('compte');
  }

  // La barre de recherche garde les classes du cadre commun (masquage de « Ctrl K » sur
  // téléphone, invite courte) sans modifier la structure de la maquette.
  const recherche = entete?.querySelector('form[role="search"]');
  if (recherche && !recherche.classList.contains('recherche-globale')) {
    recherche.classList.add('recherche-globale');
  }
  const champ = recherche?.querySelector('input[name="q"], input');
  if (champ && !champ.hasAttribute('data-invite-courte')) {
    champ.setAttribute('data-invite-courte', 'Rechercher');
  }
  if (champ) {
    const compact = window.matchMedia('(max-width: 900px)');
    const adapterInvite = () => {
      champ.placeholder = compact.matches ? champ.dataset.inviteCourte : champ.getAttribute('aria-label');
    };
    adapterInvite();
    compact.addEventListener('change', adapterInvite);
  }
  for (const raccourci of recherche ? recherche.querySelectorAll('span') : []) {
    if ((raccourci.textContent || '').trim() === 'Ctrl K') raccourci.classList.add('kbd');
  }
})();

for (const commande of document.querySelectorAll('[data-action="deplier-mobile"]')) {
  commande.addEventListener('click', () => {
    commande.setAttribute('aria-expanded', String(commande.getAttribute('aria-expanded') !== 'true'));
  });
}
