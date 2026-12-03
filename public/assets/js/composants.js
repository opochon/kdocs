// Comportements des composants Bootstrap, partages par tous les ecrans.
function initialiser() {
  if (!window.bootstrap) return;
  document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(element => {
    bootstrap.Tooltip.getOrCreateInstance(element, {container: 'body'});
  });
  const cible = document.getElementById(location.hash.slice(1));
  if (cible?.classList.contains('tab-pane')) {
    const onglet = document.querySelector(`[data-bs-toggle="tab"][data-bs-target="#${CSS.escape(cible.id)}"]`);
    if (onglet) bootstrap.Tab.getOrCreateInstance(onglet).show();
  }
  document.querySelectorAll('[data-bs-toggle="tab"]').forEach(onglet => {
    onglet.addEventListener('shown.bs.tab', () => history.replaceState(null, '', onglet.dataset.bsTarget));
  });
}
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialiser);
else initialiser();
// Selection de lignes : les donnees soumises restent hors des cellules de la liste.
document.querySelectorAll('[data-selection]').forEach(bouton => {
  bouton.addEventListener('click', () => {
    const champ = document.getElementById(bouton.dataset.selection);
    if (!(champ instanceof HTMLInputElement)) return;
    champ.disabled = !champ.disabled;
    bouton.setAttribute('aria-pressed', String(!champ.disabled));
    bouton.closest('tr')?.classList.toggle('table-active', !champ.disabled);
  });
});
