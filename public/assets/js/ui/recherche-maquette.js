/**
 * Recherche transposée (lot v5-brancher-fiche) : la barre de recherche de la
 * maquette n'est pas un formulaire ; Entrée soumet la requête réelle à
 * `/recherche`, avec le filtre Type déjà posé dans l'URL.
 */
(() => {
  // Les titres de résultats du gabarit pointent « Fiche.dc.html » : on leur rend la route réelle
  // de leur document (identifiant fourni par le serveur avec les valeurs rendues).
  let liens = {};
  try {
    liens = JSON.parse(document.querySelector('[data-maquette-liens]')?.dataset.maquetteLiens || '{}');
  } catch {
    liens = {};
  }
  for (const ancre of document.querySelectorAll('a[href$=".dc.html"]')) {
    const identifiant = liens[(ancre.textContent || '').trim()];
    if (identifiant !== undefined) ancre.setAttribute('href', `/documents/${identifiant}`);
  }

  const champ = document.querySelector('input[aria-label="Rechercher"]');
  if (!champ) return;

  champ.addEventListener('keydown', (evenement) => {
    if (evenement.key !== 'Enter') return;
    evenement.preventDefault();
    const url = new URL(location.href);
    const valeur = (champ.value || '').trim();
    if (valeur === '') url.searchParams.delete('q');
    else url.searchParams.set('q', valeur);
    location.assign(url.toString());
  });
})();
