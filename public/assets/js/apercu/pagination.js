/** Dans Documents, les flèches et les onglets de feuille partagent le même index. */
export function paginationVolet(conteneur, total, afficher, signal) {
  const barre = conteneur.closest('[data-details-panneau]')?.querySelector('[data-pagination-volet]');
  if (!barre) return null;
  const precedente = barre.querySelector('[data-action="page-precedente"]');
  const suivante = barre.querySelector('[data-action="page-suivante"]');
  let index = 0;
  function aller(i) {
    if (i < 0 || i >= total) return;
    index = i;
    afficher(i);
    conteneur.parentElement.scrollTop = 0;
    barre.querySelector('[data-pages]').textContent = `Page ${i + 1} / ${total}`;
    precedente.disabled = i === 0;
    suivante.disabled = i === total - 1;
  }
  precedente.addEventListener('click', () => aller(index - 1), { signal });
  suivante.addEventListener('click', () => aller(index + 1), { signal });
  aller(0);
  return aller;
}
