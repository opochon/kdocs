/**
 * Partages transposés (lot v5-brancher-fiche) : les onglets « Avec moi »,
 * « Par moi » et « Liens publics » changent la source côté serveur
 * (`?onglet=…`) ; ce script ne fait que porter le geste.
 */
(() => {
  // Lien réel de chaque ligne : le gabarit porte « Fiche.dc.html », le serveur fournit la
  // correspondance titre → document.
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

  const onglets = {
    'avec moi': 'avec-moi',
    'par moi': 'par-moi',
    'liens publics': 'liens-publics',
  };

  for (const bouton of document.querySelectorAll('[role="tablist"] button, [role="tab"]')) {
    bouton.addEventListener('click', () => {
      const texte = (bouton.textContent || '').trim().toLowerCase();
      for (const [libelle, onglet] of Object.entries(onglets)) {
        if (!texte.startsWith(libelle)) continue;
        const url = new URL(location.href);
        url.searchParams.set('onglet', onglet);
        url.searchParams.delete('partageur');
        location.assign(url.toString());
        return;
      }
    });
  }
})();
