// v5-calque : état de consultation explicite et partageable. Aucune action métier n'est rejouée.
function appliquerEtatUrl() {
  const params = new URLSearchParams(window.location.search);
  const ligne = params.get('ligne');
  if (ligne) {
    const lignes = [...document.querySelectorAll('[data-liste-volet] tr[data-ligne], [data-liste-volet] tr[data-detail], tr[data-partage-ligne]')];
    const cible = ligne === 'premiere' ? lignes[0] : lignes.find((e) => (e.dataset.ligne || e.dataset.id || e.dataset.partageId) === ligne);
    if (cible) cible.click();
    else document.documentElement.dataset.etatUrlErreur = 'ligne introuvable';
  }
  const onglet = params.get('onglet');
  if (onglet) {
    const nom = (texte) => texte.trim().toLocaleLowerCase('fr-CH').normalize('NFD').replace(/\p{Diacritic}/gu, '');
    const cible = [...document.querySelectorAll('[role="tab"]')].find((e) =>
      nom(e.textContent) === nom(onglet) || (e instanceof HTMLAnchorElement && new URL(e.href).searchParams.get('onglet') === onglet));
    if (cible && cible.getAttribute('aria-selected') !== 'true') cible.click();
    else if (cible) return;
    else document.documentElement.dataset.etatUrlErreur = 'onglet introuvable';
  }
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', appliquerEtatUrl, { once: true });
else appliquerEtatUrl();
