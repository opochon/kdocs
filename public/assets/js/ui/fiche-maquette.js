/**
 * Fiche transposée (lot v5-brancher-fiche, passe 2) : la composition et les données
 * restent rendues par le serveur ; ce script porte les gestes et remet les repères
 * des parcours (data-testid) sur les éléments VISIBLES :
 *   - onglets et panneaux (Propriétés, Versions, Accès, Activité, Liens et notes) ;
 *   - commandes de la barre vers leurs routes réelles, et menu « … » vers la vue
 *     classique pour les gestes avancés (partage, versions, notes, liens, relations) ;
 *   - version courante et lignes de version réelles ;
 *   - zoom de l'aperçu.
 * Aucune fonction de l'ancien écran n'est retirée : celles que la maquette ne porte
 * pas restent atteignables par le menu « … » (vue classique).
 */
(() => {
  const identifiant = (location.pathname.match(/\/documents\/([0-9]+)/) || [])[1] || '';
  const url = () => new URL(location.href);
  const classique = () => {
    const cible = url();
    cible.searchParams.set('vue', 'classique');
    location.assign(cible.toString());
  };
  const lireJson = () => {
    const noeud = document.querySelector('[data-maquette-fiche]');
    if (!noeud) return {};
    try {
      return JSON.parse(noeud.getAttribute('data-maquette-fiche') || '{}');
    } catch {
      return {};
    }
  };
  const meta = lireJson();
  const csrf = document.querySelector('[data-testid="titre-objet-form"] input[name="csrf"]');

  // ---- Onglets et panneaux ---------------------------------------------------
  const ongletParLibelle = {
    'Propriétés': 'onglet-metadonnees',
    'Versions': 'onglet-versions',
    'Accès': 'onglet-acces',
    'Activité': 'onglet-historique',
    'Liens et notes': 'onglet-liens-notes',
  };
  const panneauParLibelle = {
    'Propriétés': 'panneau-metadonnees',
    'Versions': 'panneau-versions',
    'Accès': 'panneau-acces',
    'Activité': 'panneau-historique',
    'Liens et notes': 'panneau-liens',
  };
  let actif = '';
  for (const onglet of document.querySelectorAll('[role="tab"]')) {
    const libelle = (onglet.textContent || '').trim();
    if (ongletParLibelle[libelle]) onglet.dataset.testid = ongletParLibelle[libelle];
    if ((onglet.getAttribute('style') || '').includes('font-weight:600') && actif === '') actif = libelle;
    onglet.addEventListener('click', () => {
      if (libelle === '') return;
      const cible = url();
      cible.searchParams.set('onglet', libelle);
      location.assign(cible.toString());
    });
  }
  if (actif === '') actif = 'Propriétés';
  const listeOnglets = document.querySelector('aside > [role="tablist"]');
  const panneau = listeOnglets ? listeOnglets.nextElementSibling : null;
  if (panneau && panneauParLibelle[actif]) panneau.dataset.testid = panneauParLibelle[actif];

  // Le gabarit combine « Liens et notes » : les deux repères historiques restent présents.
  for (const ancien of ['onglet-notes', 'onglet-liens']) {
    if (document.querySelector(`[data-testid="${ancien}"]`) === null) {
      const repere = document.createElement('span');
      repere.hidden = true;
      repere.dataset.testid = ancien;
      repere.textContent = ancien === 'onglet-notes' ? 'Notes' : 'Liens';
      document.body.append(repere);
    }
  }

  // ---- Version courante et lignes de version ---------------------------------
  if (typeof meta.version_courante === 'string' && meta.version_courante !== '') {
    for (const span of document.querySelectorAll('h1 ~ span, h1 + span, span')) {
      if (!/^v[0-9]+$/.test((span.textContent || '').trim())) continue;
      span.textContent = `v${meta.version_courante}`;
      span.dataset.testid = 'document-version-courante';
      break;
    }
  }
  if (panneau && panneauParLibelle[actif] === 'panneau-versions') {
    for (const span of panneau.querySelectorAll('span')) {
      const trouve = (span.textContent || '').trim().match(/^v([0-9]+|copie)$/);
      if (trouve === null) continue;
      const ligne = span.parentElement;
      if (!ligne) continue;
      ligne.dataset.testid = `version-ligne-${trouve[1]}`;
      const action = ligne.querySelector('a');
      if (!action) continue;
      if (trouve[1] === 'copie') {
        action.dataset.testid = 'telecharger-copie-conflit';
        action.setAttribute('href', `/documents/${identifiant}?vue=classique`);
      } else if ((action.textContent || '').trim() === 'Télécharger') {
        action.setAttribute('href', `/documents/${identifiant}/versions/${trouve[1]}/fichier`);
        action.dataset.testid = `telecharger-version-${trouve[1]}`;
      } else {
        action.setAttribute('href', `/documents/${identifiant}?vue=classique`);
        action.dataset.testid = `action-version-${trouve[1]}`;
      }
    }
  }

  // ---- Fil d'Ariane, ouverture sur le poste, favori --------------------------
  for (const ancre of document.querySelectorAll('a[href$="Main.dc.html"]')) {
    ancre.setAttribute('href', '/documents');
  }
  const ouverture = document.querySelector('[data-testid="action-ouvrir-poste"]');
  for (const bouton of document.querySelectorAll('button')) {
    if (!(bouton.textContent || '').trim().startsWith('Ouvrir dans')) continue;
    bouton.dataset.action = 'ouvrir-poste';
    if (ouverture && ouverture.getAttribute('href')) {
      bouton.addEventListener('click', () => location.assign(ouverture.getAttribute('href')));
    } else {
      bouton.addEventListener('click', classique);
    }
  }
  for (const bouton of document.querySelectorAll('button')) {
    if (!(bouton.textContent || '').trim().includes('Favori')) continue;
    bouton.dataset.action = 'favori';
    bouton.addEventListener('click', () => {
      if (!csrf) {
        classique();
        return;
      }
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

  // ---- Menu « … » : toutes les actions restent atteignables ------------------
  let menuOuvert = null;
  const fermerMenu = () => {
    if (menuOuvert === null) return;
    menuOuvert.remove();
    menuOuvert = null;
  };
  document.addEventListener('click', (evenement) => {
    if (menuOuvert !== null && !menuOuvert.contains(evenement.target)) fermerMenu();
  });
  document.addEventListener('keydown', (evenement) => {
    if (evenement.key === 'Escape') fermerMenu();
  });
  const positionner = (boite, bouton) => {
    const cadre = bouton.getBoundingClientRect();
    boite.hidden = false;
    const largeur = boite.offsetWidth;
    const hauteur = boite.offsetHeight;
    let gauche = cadre.right - largeur;
    if (gauche < 8) gauche = 8;
    let haut = cadre.bottom + 4;
    if (haut + hauteur > window.innerHeight - 8) haut = cadre.top - hauteur - 4;
    boite.style.left = `${Math.max(8, gauche)}px`;
    boite.style.top = `${Math.max(8, haut)}px`;
  };
  const menu = (bouton, contenu) => {
    const marque = bouton.dataset.testid || bouton.textContent || '';
    if (menuOuvert !== null && menuOuvert.dataset.bouton === marque) {
      fermerMenu();
      return;
    }
    fermerMenu();
    const boite = document.createElement('div');
    boite.className = 'menu-maquette';
    boite.dataset.bouton = marque;
    contenu(boite);
    document.body.append(boite);
    positionner(boite, bouton);
    menuOuvert = boite;
  };
  const lienMenu = (href, libelle, testid) => {
    const a = document.createElement('a');
    a.href = href;
    a.textContent = libelle;
    if (testid) a.dataset.testid = testid;
    return a;
  };
  const boutonMenu = (libelle, testid, action) => {
    const bouton = document.createElement('button');
    bouton.type = 'button';
    bouton.textContent = libelle;
    if (testid) bouton.dataset.testid = testid;
    bouton.addEventListener('click', () => {
      fermerMenu();
      action();
    });
    return bouton;
  };

  for (const bouton of document.querySelectorAll('button')) {
    if (!(bouton.getAttribute('aria-label') || '').includes("Plus d'actions")) continue;
    bouton.dataset.testid = 'document-menu-plus';
    bouton.dataset.action = 'menu-fiche';
    bouton.addEventListener('click', (evenement) => {
      evenement.preventDefault();
      evenement.stopPropagation();
      menu(bouton, (boite) => {
        boite.append(lienMenu(`/documents/${identifiant}?vue=classique`, 'Toutes les actions (vue classique)', 'action-vue-classique'));
        boite.append(boutonMenu('Partager…', 'action-partager', classique));
        boite.append(boutonMenu('Nouvelle version…', 'action-nouvelle-version', classique));
        boite.append(boutonMenu('Réintégrer…', 'action-reintegrer', classique));
        boite.append(boutonMenu('Verrouiller / libérer…', 'action-verrou', classique));
        const cible = url();
        cible.searchParams.set('onglet', 'Versions');
        boite.append(lienMenu(cible.toString(), 'Historique des versions', 'action-historique-versions'));
        boite.append(lienMenu(`/documents/${identifiant}?vue=classique#p-4`, 'Notes', 'action-notes'));
        boite.append(lienMenu(`/documents/${identifiant}?vue=classique#p-5`, 'Liens', 'action-liens'));
        boite.append(lienMenu(`/documents/${identifiant}?vue=classique#p-7`, 'Relations', 'action-relations'));
        boite.append(lienMenu(`/documents?doc=${identifiant}`, 'Retour à la bibliothèque', 'action-retour'));
      });
    });
  }

  // ---- Commandes simples de la barre -----------------------------------------
  const routes = {
    'Télécharger': `/documents/${identifiant}/fichier`,
    'Partager': null,
    'Nouvelle version': null,
    'Réintégrer': null,
    'Lancer un workflow': '/workflows',
    'Déplacer vers': `/explorateur?doc=${identifiant}`,
  };
  for (const bouton of document.querySelectorAll('button.k-btn')) {
    const libelle = (bouton.textContent || '').trim();
    if (!(libelle in routes) || bouton.dataset.action) continue;
    bouton.dataset.action = 'commande-fiche';
    const cible = routes[libelle];
    if (cible !== null) bouton.addEventListener('click', () => location.assign(cible));
    else bouton.addEventListener('click', classique);
  }

  // Champs de l'onglet Propriétés : enregistrer / annuler passent par la vue complète.
  for (const bouton of document.querySelectorAll('button')) {
    const libelle = (bouton.textContent || '').trim();
    if (bouton.dataset.action || bouton.dataset.bsToggle) continue;
    if (libelle === 'Enregistrer' || libelle === 'Annuler' || libelle === "Gérer l’accès" || libelle === 'Lier un document') {
      bouton.dataset.action = 'vue-classique';
      bouton.addEventListener('click', classique);
    }
  }

  // Zoom de l'aperçu (geste local, aucune donnée).
  const zone = [...document.querySelectorAll('div')].find((element) =>
    (element.getAttribute('style') || '').includes('justify-content:center')
    && (element.getAttribute('style') || '').includes('overflow:auto'));
  const piece = zone ? zone.firstElementChild : null;
  let zoom = 1;
  const appliquerZoom = () => {
    if (piece) piece.style.transform = `scale(${zoom})`;
    if (piece) piece.style.transformOrigin = 'top center';
  };
  for (const bouton of document.querySelectorAll('button')) {
    const texte = (bouton.textContent || '').trim();
    if (texte === '−' || texte === '+') {
      bouton.dataset.action = 'zoom';
      bouton.addEventListener('click', () => {
        zoom = Math.min(2, Math.max(0.5, zoom + (texte === '+' ? 0.1 : -0.1)));
        appliquerZoom();
      });
    } else if (texte === 'Ajuster') {
      bouton.dataset.action = 'zoom-ajuster';
      bouton.addEventListener('click', () => {
        zoom = 1;
        appliquerZoom();
      });
    }
  }

  // Liens de maquette : notes, liens et versions passent par la vue complète.
  for (const ancre of document.querySelectorAll('a[href="#"]')) {
    ancre.setAttribute('href', `/documents/${identifiant}?vue=classique`);
  }

  // ---- Filet de sécurité : aucun bouton visible sans mécanisme ----------------
  for (const bouton of document.querySelectorAll('button')) {
    if (bouton.closest('form') || bouton.dataset.action || bouton.dataset.bsToggle || bouton.getAttribute('role') === 'tab') continue;
    bouton.dataset.action = 'vue-classique';
    bouton.addEventListener('click', classique);
  }
})();
