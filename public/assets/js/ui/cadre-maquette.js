/**
 * Cadre commun des écrans transposés (lot v5-brancher-fiche).
 *
 * Les composants Entete/Rail générés portent la structure de la maquette mais
 * pas les repères du cadre historique attendus par la vérification d'interface
 * (`header.top`, `nav.rail[data-testid="menu"]`). Ce script pose ces repères sur
 * les éléments RÉELS déjà rendus : aucun doublon, aucune structure inventée.
 */
(() => {
  const entete = document.querySelector('header');
  if (entete && !entete.classList.contains('top')) entete.classList.add('top');

  const rail = document.querySelector('nav.rail');
  if (rail && !rail.hasAttribute('data-testid')) rail.setAttribute('data-testid', 'menu');

  // L'état actif du rail transposé est posé en style inline par le gabarit généré. On le déplace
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
})();
