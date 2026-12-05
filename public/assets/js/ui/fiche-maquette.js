/**
 * Fiche transposée (lot v5-brancher-fiche) : les gestes que le gabarit de la
 * maquette ne porte pas (onglets, commandes de la barre). La composition et les
 * données restent rendues par le serveur ; ce script ne fait que naviguer vers
 * les routes réelles, jamais un href de maquette.
 */
(() => {
  const identifiant = (location.pathname.match(/\/documents\/([0-9]+)/) || [])[1] || '';

  // Onglets (Propriétés, Versions, Accès, Activité, Liens et notes) : la section
  // active est rendue côté serveur, le clic recharge l'écran sur le bon onglet.
  for (const onglet of document.querySelectorAll('[role="tab"]')) {
    onglet.addEventListener('click', () => {
      const libelle = (onglet.textContent || '').trim();
      if (libelle === '') return;
      const url = new URL(location.href);
      url.searchParams.set('onglet', libelle);
      location.assign(url.toString());
    });
  }

  // Fil d'Ariane : les liens de maquette ramènent à la bibliothèque réelle.
  for (const ancre of document.querySelectorAll('a[href$="Main.dc.html"]')) {
    ancre.setAttribute('href', '/documents');
  }

  if (identifiant === '') return;

  // « Ouvrir dans Word » : le lien réel (kdocs://) est fourni par le serveur quand le compte peut
  // modifier le document et que le format est dans la liste blanche.
  const ouverture = document.querySelector('[data-testid="action-ouvrir-poste"]');
  if (ouverture && ouverture.getAttribute('href')) {
    for (const bouton of document.querySelectorAll('button')) {
      if ((bouton.textContent || '').trim().startsWith('Ouvrir dans')) {
        bouton.addEventListener('click', () => location.assign(ouverture.getAttribute('href')));
      }
    }
  }

  // Favori : geste POST réel, avec le jeton CSRF du formulaire de compatibilité rendu par le serveur.
  const csrf = document.querySelector('[data-testid="titre-objet-form"] input[name="csrf"]');
  for (const bouton of document.querySelectorAll('button')) {
    if (!(bouton.textContent || '').trim().includes('Favori')) continue;
    bouton.addEventListener('click', () => {
      if (!csrf) return;
      const formulaire = document.createElement('form');
      formulaire.method = 'post';
      formulaire.action = `/documents/${identifiant}/favori`;
      const jeton = document.createElement('input');
      jeton.type = 'hidden';
      jeton.name = 'csrf';
      jeton.value = csrf.value;
      formulaire.append(jeton);
      document.body.append(formulaire);
      formulaire.submit();
    });
  }

  // Commandes de la barre : chacune aboutit sur sa route réelle.
  const routes = {
    'Télécharger': `/documents/${identifiant}/fichier`,
    'Lancer un workflow': '/workflows',
    'Déplacer vers': `/explorateur?doc=${identifiant}`,
  };
  for (const bouton of document.querySelectorAll('button')) {
    const libelle = (bouton.textContent || '').trim();
    const cible = routes[libelle];
    if (cible === undefined) continue;
    bouton.addEventListener('click', () => location.assign(cible));
  }
})();
