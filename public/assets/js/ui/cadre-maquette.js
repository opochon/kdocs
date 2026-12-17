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

  // Groupe Administration : fermé par défaut, l'ouverture initiale vient du serveur (préférence
  // DU COMPTE). Le script ne force jamais l'ouverture ; il pose le repère courant sur l'entrée
  // (ou sur le résumé quand le groupe est fermé) et mémorise le choix ouvert/fermé de CE compte.
  const groupeAdministration = rail ? rail.querySelector('details.kg-rail__admin') : null;
  const jetonPage = () => document.querySelector('meta[name="ged-csrf"]')?.getAttribute('content') || '';
  let chaineRail = Promise.resolve();
  if (groupeAdministration) {
    const liensAdmin = [...groupeAdministration.querySelectorAll('a')];
    const chemin = window.location.pathname.replace(/\/+$/, '') || '/';
    const actifAdmin = liensAdmin.find((lien) => lien.getAttribute('aria-current') === 'page')
      || liensAdmin.find((lien) => {
        const href = (lien.getAttribute('href') || '').replace(/\/+$/, '');
        return href !== '' && (chemin === href || chemin.startsWith(href + '/'));
      });
    const resumeAdmin = groupeAdministration.querySelector('summary');
    const marquerResume = () => {
      if (!resumeAdmin || !actifAdmin) return;
      if (groupeAdministration.open) resumeAdmin.removeAttribute('aria-current');
      else resumeAdmin.setAttribute('aria-current', 'page');
    };
    if (actifAdmin) {
      actifAdmin.setAttribute('aria-current', 'page');
      marquerResume();
    }
    groupeAdministration.addEventListener('toggle', () => {
      const ouvert = groupeAdministration.open;
      marquerResume();
      chaineRail = chaineRail.then(async () => {
        try {
          const reponse = await fetch('/reglages/rail-administration', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ csrf: jetonPage(), ouvert: ouvert ? '1' : '0' }).toString(),
          });
          const donnees = await reponse.json().catch(() => null);
          if (donnees && typeof donnees.csrf === 'string' && donnees.csrf !== '') {
            document.querySelector('meta[name="ged-csrf"]')?.setAttribute('content', donnees.csrf);
            // Le jeton est à usage unique : les formulaires déjà rendus reprennent le jeton renouvelé,
            // sinon leur envoi suivant (corbeille, reconstruction…) serait refusé.
            for (const champ of document.querySelectorAll('input[name="csrf"]')) champ.value = donnees.csrf;
          }
          if (rail) rail.setAttribute('data-admin-etat', ouvert ? 'ouvert' : 'ferme');
        } catch {
          // réseau coupé : l'état visuel reste celui du clic, la prochaine page repart du serveur.
        }
      });
    });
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
