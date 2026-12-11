/**
 * Métadonnées — gestes de l'écran transposé (lot v5-brancher-admin1).
 *
 * Le gabarit généré ne porte aucune logique : ce fichier branche les boutons et
 * liens sur les routes réelles. Les onglets absents de la maquette (listes,
 * étiquettes, règles, correspondances) restent atteignables sur l'ancien écran ;
 * les gestes d'édition (type, champ) y mènent aussi, sans rien retirer.
 */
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
      : libelle.startsWith('Correspondances') ? 'onglet-correspondances'
      : libelle.startsWith('Règles de classement') ? 'onglet-regles-classement' : 'onglet-regles';
    testid(onglet, id);
    // Le repère de parcours `onglet-<famille>` prime sur l'identifiant généré du gabarit : sans
    // cela le bouton « Listes de valeurs (6) » gardait `listes-de-valeurs-6` et restait introuvable.
    if (onglet) onglet.setAttribute('data-testid', id);
    if (onglet && libelle !== 'Types de document') onglet.addEventListener('click', () => naviguer(url));
  }

  // ---------------------------------------------------------------- liste des types
  const nouveauType = bouton('+ Type');
  testid(nouveauType, 'action-ouvrir-nouveau-type');
  nouveauType?.addEventListener('click', () => {
    const nom = window.prompt('Nom du nouveau type de document');
    if (nom && nom.trim() !== '') poster('/metadonnees/type', { action: 'ajouter', nom: nom.trim(), origine: 'maquette' });
  });

  const filtre = principal.querySelector('input[placeholder="Filtrer"]');
  testid(filtre, 'filtre-types');
  // Les types vivent dans le volet de GAUCHE : restreindre à cette zone évite qu'un type nommé
  // « Correspondance » capture le clic de l'onglet « Correspondances » (collision de préfixe).
  const zoneTypes = principal.querySelector('.kg-w-320px') || principal;
  const lignesTypes = [...zoneTypes.querySelectorAll('button')].filter((b) => !b.textContent.match(/^\+|Exporter|Importer|Renommer|Désactiver/));
  filtre?.addEventListener('input', () => {
    const terme = filtre.value.trim().toLowerCase();
    for (const ligne of lignesTypes) {
      if (!ligne.textContent) continue;
      const visible = ligne.textContent.toLowerCase().includes(terme);
      ligne.style.display = visible ? '' : 'none';
    }
  });

  const types = [...(valeurs.types || [])];
  const boutonsTypes = [...zoneTypes.querySelectorAll('button')].filter((b) =>
    types.some((t) => (b.textContent || '').trim().startsWith(t.nom)));
  boutonsTypes.forEach((b, index) => {
    const type = types.find((t) => (b.textContent || '').trim().startsWith(t.nom));
    if (!type) return;
    testid(b, 'type-' + (index + 1));
    b.addEventListener('click', () => naviguer(type.pick));
  });

  // ---------------------------------------------------------------- détail du type
  const renommer = bouton('Renommer');
  testid(renommer, 'action-renommer-type');
  renommer?.addEventListener('click', () => {
    const id = idCourant();
    if (id <= 0) return;
    const nom = window.prompt('Nouveau nom du type « ' + (valeurs.cur?.nom || '') + ' »', String(valeurs.cur?.nom || ''));
    if (nom && nom.trim() !== '') poster('/metadonnees/type', { action: 'renommer', id, nom: nom.trim(), origine: 'maquette' });
  });

  const desactiver = bouton('Désactiver');
  testid(desactiver, 'action-basculer-type');
  desactiver?.addEventListener('click', () => {
    const id = idCourant();
    if (id > 0) poster('/metadonnees/type', { action: 'desactiver', id, origine: 'maquette' });
  });

  const ajouterChamp = bouton('+ Champ');
  testid(ajouterChamp, 'action-ouvrir-champ');
  // Le gabarit porte déjà un repère généré (`champ`) : le repère de parcours prime.
  if (ajouterChamp) ajouterChamp.setAttribute('data-testid', 'action-ouvrir-champ');
  ajouterChamp?.addEventListener('click', () => {
    const id = idCourant();
    // Le formulaire de champ vit dans l'ancien écran (modale) : on y mène sans le retirer.
    naviguer('/metadonnees?classique=1&onglet=types' + (id > 0 ? '&type=' + id : ''));
  });

  // Menu « … » d'une ligne de champ : même destination, l'action reste atteignable.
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
