// Filtre client d'une liste simple (types de document, etc.) : aucun état métier, aucun réseau.
const champs = [...document.querySelectorAll('[data-filtre-simple]')];
for (const champ of champs) {
  const nom = champ.dataset.filtreSimple;
  const portee = champ.closest('[data-filtre-cible]')?.querySelectorAll('[data-filtrable]') ?? [];
  const lignes = portee.length ? [...portee] : [...document.querySelectorAll('[data-filtrable="' + nom + '"]')];
  const vide = document.querySelector('[data-liste-vide-simple="' + nom + '"]');
  const appliquer = () => {
    const terme = champ.value.trim().toLocaleLowerCase('fr');
    let visibles = 0;
    for (const ligne of lignes) {
      const montre = terme === '' || (ligne.dataset.filtrable ?? '').includes(terme);
      ligne.hidden = !montre;
      if (montre) visibles += 1;
    }
    if (vide) vide.hidden = visibles !== 0;
  };
  champ.addEventListener('input', appliquer);
  appliquer();
}
