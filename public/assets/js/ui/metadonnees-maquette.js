/** Métadonnées — navigation et actions de la nomenclature. */
(() => {
  const valeurs = (() => {
    const noeud = document.getElementById('ged-maquette-valeurs');
    if (!noeud) return {};
    try { return JSON.parse(noeud.textContent || '{}'); } catch { return {}; }
  })();
  const csrf = document.querySelector('meta[name="ged-csrf"]')?.getAttribute('content') || '';
  const principal = document.querySelector('main');
  if (!principal) return;

  const boutons = () => [...principal.querySelectorAll('button')];
  const bouton = (texte) => boutons().find((b) => (b.textContent || '').trim().startsWith(texte));
  const testid = (el, nom) => { if (el && nom && !el.hasAttribute('data-testid')) el.setAttribute('data-testid', nom); };

  const poster = (action, champs = {}) => {
    const formulaire = document.createElement('form');
    formulaire.method = 'post';
    formulaire.action = action;
    formulaire.style.display = 'none';
    const ajouter = (nom, valeur) => {
      const champ = document.createElement('input');
      champ.type = 'hidden';
      champ.name = nom;
      champ.value = valeur;
      formulaire.appendChild(champ);
    };
    ajouter('csrf', csrf);
    for (const [nom, valeur] of Object.entries(champs)) ajouter(nom, String(valeur));
    document.body.appendChild(formulaire);
    formulaire.submit();
  };

  const naviguer = (url) => { window.location.assign(url); };
  const typeCourant = () => {
    const nom = String(valeurs.cur?.nom || '');
    return (valeurs.types || []).find((t) => t.nom === nom) || null;
  };
  const idCourant = () => {
    const url = String(typeCourant()?.pick || '');
    const trouve = url.match(/[?&]type=(\d+)/);
    return trouve ? Number(trouve[1]) : 0;
  };

  // ---------------------------------------------------------------- barre de titre
  const exporter = bouton('Exporter la définition');
  testid(exporter, 'action-exporter-definition');
  exporter?.addEventListener('click', () => poster('/metadonnees/definition', { action: 'exporter' }));

  const importer = bouton('Importer');
  testid(importer, 'action-importer-definition');
  importer?.addEventListener('click', () => poster('/metadonnees/definition', { action: 'importer' }));

  // ---------------------------------------------------------------- onglets
  const onglets = [
    ['Types de document', '/metadonnees?onglet=types'],
    ['Listes de valeurs', '/metadonnees?onglet=listes'],
    ['Étiquettes', '/metadonnees?onglet=etiquettes'],
    ['Émetteurs', '/metadonnees?onglet=emetteurs'],
    ['Règles de rangement', '/metadonnees?onglet=regles'],
    ['Correspondances', '/metadonnees?onglet=correspondances'],
    ['Règles de classement', '/metadonnees?onglet=regles-classement'],
  ];
  const typesReels = (valeurs.types || []).length;
  for (const [libelle, url] of onglets) {
    const onglet = boutons().find((b) => (b.textContent || '').trim().startsWith(libelle));
    if (onglet && libelle === 'Types de document') onglet.textContent = 'Types de document (' + typesReels + ')';
    const id = libelle.startsWith('Types') ? 'onglet-types' : libelle.startsWith('Listes') ? 'onglet-listes'
      : libelle.startsWith('Étiquettes') ? 'onglet-etiquettes'
      : libelle.startsWith('Émetteurs') ? 'onglet-emetteurs'
      : libelle.startsWith('Correspondances') ? 'onglet-correspondances'
      : libelle.startsWith('Règles de classement') ? 'onglet-regles-classement' : 'onglet-regles';
    testid(onglet, id);
    // Le repère de parcours `onglet-<famille>` prime sur l'identifiant généré du gabarit : sans
    // cela le bouton « Listes de valeurs (6) » gardait `listes-de-valeurs-6` et restait introuvable.
    if (onglet) onglet.setAttribute('data-testid', id);
    if (onglet && !onglet.hasAttribute('aria-current')) onglet.addEventListener('click', () => naviguer(url));
  }

  // ---------------------------------------------------------------- liste des types
  for (const bouton of principal.querySelectorAll('[aria-haspopup="dialog"][aria-controls]')) {
    const panneau = document.getElementById(bouton.getAttribute('aria-controls'));
    bouton.addEventListener('click', () => panneau.showModal());
  }
  principal.querySelector('.kg-meta-choix')?.addEventListener('change', (e) => naviguer(e.target.value));

  const filtre = principal.querySelector('input[placeholder="Filtrer"]');
  testid(filtre, 'filtre-types');
  // Les types vivent dans le volet de GAUCHE : restreindre à cette zone évite qu'un type nommé
  // « Correspondance » capture le clic de l'onglet « Correspondances » (collision de préfixe).
  const zoneTypes = principal.querySelector('[data-testid="table-types"]');
  const lignesTypes = zoneTypes?.querySelectorAll('button') || [];
  filtre?.addEventListener('input', () => {
    const terme = filtre.value.trim().toLowerCase();
    for (const ligne of lignesTypes) {
      if (!ligne.textContent) continue;
      const visible = ligne.textContent.toLowerCase().includes(terme);
      ligne.style.display = visible ? '' : 'none';
    }
  });

  const types = [...(valeurs.types || [])];
  lignesTypes.forEach((b, index) => {
    const type = types[index];
    if (!type) return;
    testid(b, 'type-' + (index + 1));
    b.addEventListener('click', () => naviguer(type.pick));
  });

  // ---------------------------------------------------------------- détail du type
  const renommer = principal.querySelector('.kg-meta-fiche') && bouton('Renommer');
  testid(renommer, 'action-renommer-type');
  renommer?.addEventListener('click', () => {
    const id = idCourant();
    if (id <= 0) return;
    const nom = window.prompt('Nouveau nom du type « ' + (valeurs.cur?.nom || '') + ' »', String(valeurs.cur?.nom || ''));
    if (nom && nom.trim() !== '') poster('/metadonnees/type', { action: 'renommer', id, nom: nom.trim(), origine: 'maquette' });
  });

  const desactiver = principal.querySelector('.kg-meta-fiche') && bouton('Désactiver');
  testid(desactiver, 'action-basculer-type');
  desactiver?.addEventListener('click', () => {
    const id = idCourant();
    if (id > 0) poster('/metadonnees/type', { action: 'desactiver', id, origine: 'maquette' });
  });

  principal.querySelector('[aria-controls="creation-champ"]')?.setAttribute('data-testid', 'action-ouvrir-champ');

  // Menu de chaque champ.
  [...principal.querySelectorAll('button[aria-label="Plus"]')].forEach((plus, index) => {
    testid(plus, 'champ-' + (index + 1) + '-menu');
    plus.addEventListener('click', () => {
      const id = idCourant();
      naviguer('/metadonnees?classique=1&onglet=types' + (id > 0 ? '&type=' + id : ''));
    });
  });

  // Le compteur du rail porte la classe lue par les parcours (badge réel du compte).
  for (const badge of document.querySelectorAll('nav.rail a > span:last-child')) {
    if ((badge.textContent || '').trim() !== '') badge.classList.add('compte');
  }

  principal.setAttribute('data-ecran', 'metadonnees');
})();
