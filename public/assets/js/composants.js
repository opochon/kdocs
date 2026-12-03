// Comportements des composants Bootstrap, partages par tous les ecrans.
function initialiser() {
  if (!window.bootstrap) return;
  document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(element => {
    bootstrap.Tooltip.getOrCreateInstance(element, {container: 'body'});
  });
  document.querySelectorAll('[data-auto-open].offcanvas').forEach(element => bootstrap.Offcanvas.getOrCreateInstance(element, {backdrop:false,scroll:true}).show());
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
document.querySelectorAll('button[data-ged-selection]').forEach(bouton => {
  bouton.addEventListener('click', () => {
    const champ = document.getElementById(bouton.dataset.gedSelection);
    if (!(champ instanceof HTMLInputElement)) return;
    const selectionne = champ.type === 'checkbox' ? (champ.checked = !champ.checked) : !(champ.disabled = !champ.disabled);
    bouton.setAttribute('aria-pressed', String(selectionne));
    bouton.closest('tr')?.classList.toggle('table-active', selectionne);
    champ.dispatchEvent(new Event('change', {bubbles:true}));
  });
});

document.addEventListener('change', () => document.querySelectorAll('button[data-ged-selection]').forEach(bouton => {const champ=document.getElementById(bouton.dataset.gedSelection);if(champ?.type==='checkbox'){bouton.setAttribute('aria-pressed', String(champ.checked));bouton.closest('tr')?.classList.toggle('table-active',champ.checked);}}));
document.querySelectorAll('[data-ged-progress]').forEach(element => { const maximum=Math.max(1,Number(element.dataset.gedMaximum)||1); const pourcentage=Math.max(0,Math.min(100,(Number(element.dataset.gedProgress)||0)/maximum*100)); const barre=element.querySelector('.progress-bar'); if(barre) barre.style.width=pourcentage+'%'; });
