// v5-calque : état de consultation explicite et partageable. Aucune action métier n'est rejouée.
function appliquerEtatUrl() {
  const params = new URLSearchParams(window.location.search);
  const ligne = params.get('ligne');
  if (ligne) {
    const lignes = [...document.querySelectorAll('[data-liste-volet] tr[data-ligne], [data-liste-volet] tr[data-detail], tr[data-partage-ligne]')];
    const cible = ligne === 'premiere' ? lignes[0] : lignes.find((e) =>
      (e.dataset.ligne || e.dataset.id || e.dataset.partageId) === ligne || e.dataset.titreVolet === ligne);
    if (cible) cible.click();
    else document.documentElement.dataset.etatUrlErreur = 'ligne introuvable';
  }
  const coches = params.get('coches');
  if (coches) {
    const ids = coches.split(',');
    const cases = [...document.querySelectorAll('input[type="checkbox"][data-selection]')];
    if (ids.some((id) => !/^[1-9]\d*$/.test(id) || !cases.some((c) => c.value === id))) {
      document.documentElement.dataset.etatUrlErreur = 'sélection introuvable';
    } else {
      for (const c of cases) {
        const choisie = ids.includes(c.value);
        if (c.checked !== choisie) { c.checked = choisie; c.dispatchEvent(new Event('change', { bubbles: true })); }
      }
    }
  }
  const onglet = params.get('onglet');
  if (onglet) {
    const nom = (texte) => texte.trim().toLocaleLowerCase('fr-CH').normalize('NFD').replace(/\p{Diacritic}/gu, '');
    const cible = [...document.querySelectorAll('[role="tab"], .nav-tabs a.nav-link')].find((e) =>
      nom(e.textContent) === nom(onglet) || (e instanceof HTMLAnchorElement && new URL(e.href).searchParams.get('onglet') === onglet));
    if (!cible) document.documentElement.dataset.etatUrlErreur = 'onglet introuvable';
    else if (cible.getAttribute('aria-selected') !== 'true' && cible.getAttribute('aria-current') !== 'page') cible.click();
  }
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', appliquerEtatUrl, { once: true });
else appliquerEtatUrl();
