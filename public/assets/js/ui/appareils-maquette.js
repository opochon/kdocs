// « Outils du poste » : le bouton Copier recopie la commande d'appairage affichée, jamais un
// exemple. Le presse-papiers moderne est préféré ; le repli local couvre les navigateurs qui le
// refusent. Aucune dépendance, aucun style posé ici.
(() => {
  const bouton = document.querySelector('[data-testid="appairage-copier"]');
  if (!bouton) return;

  const cible = document.getElementById(bouton.getAttribute('data-copier-commande') || 'appareils-commande');
  if (!cible) return;

  const copier = async (texte) => {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      await navigator.clipboard.writeText(texte);
      return;
    }
    const zone = document.createElement('textarea');
    zone.value = texte;
    zone.setAttribute('readonly', '');
    zone.style.position = 'fixed';
    zone.style.opacity = '0';
    document.body.appendChild(zone);
    zone.select();
    document.execCommand('copy');
    zone.remove();
  };

  bouton.addEventListener('click', async () => {
    const texte = (cible.textContent || '').trim();
    if (texte === '') return;
    const libelle = bouton.textContent;
    try {
      await copier(texte);
      bouton.textContent = 'Copié';
    } catch {
      bouton.textContent = 'Copie impossible';
    }
    window.setTimeout(() => { bouton.textContent = libelle; }, 1500);
  });
})();
