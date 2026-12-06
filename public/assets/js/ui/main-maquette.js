/**
 * Main (Documents) — gestes de l'écran transposé de la maquette (lot v5-brancher-documents).
 *
 * Le gabarit généré ne porte aucune logique : ce fichier branche les liens et
 * boutons sur les ROUTES RÉELLES, garde les gestes (arbre, sélection, volet,
 * affichage, menu de ligne) et ajoute les repères `data-testid` attendus par les
 * parcours. Aucune donnée n'est inventée : les identifiants et les adresses de
 * fiche voyagent dans les valeurs du fournisseur (`--ged-id`, `--ged-fiche`).
 */
(() => {
  const racine = document.querySelector('[data-testid="ecran-documents"]') || document.querySelector('body > div');
  if (!racine) return;

  const valeurs = (() => {
    const noeud = document.getElementById('ged-maquette-valeurs');
    if (!noeud) return {};
    try { return JSON.parse(noeud.textContent || '{}'); } catch { return {}; }
  })();
  // Données hors contrat (vues réelles, ouvertures d'édition), posées par la route.
  const extra = (() => {
    const noeud = document.getElementById('ged-maquette-extra');
    if (!noeud) return {};
    try { return JSON.parse(noeud.textContent || '{}'); } catch { return {}; }
  })();

  const url = new URL(window.location.href);
  const dossier = url.searchParams.get('dossier') || '';
  const docId = Number(url.searchParams.get('doc') || 0);

  // Vignette réelle : si la miniature n'existe pas pour ce document, on montre son titre
  // et son type réels au lieu d'un cadre cassé (jamais la pièce de démonstration).
  const replierVignette = (image) => {
    const boite = document.createElement('span');
    boite.setAttribute('data-testid', 'vignette-repli');
    boite.style.cssText = 'display:flex;flex-direction:column;gap:3px;padding:12px;text-align:left;background:#fff;color:#242424';
    const titre = document.createElement('strong');
    titre.textContent = image.dataset.titre || 'Document';
    const type = document.createElement('span');
    type.textContent = image.dataset.type || '';
    type.style.cssText = 'font-size:12px;color:#616161';
    boite.append(titre, type);
    image.replaceWith(boite);
  };
  for (const image of racine.querySelectorAll('img[data-testid="vignette-document"]')) {
    if (image.complete && image.naturalWidth === 0) replierVignette(image);
    else image.addEventListener('error', () => replierVignette(image), { once: true });
  }

  const poser = (el, nom, valeur = '') => {
    if (!el) return;
    if (nom && !el.hasAttribute('data-testid')) el.setAttribute('data-testid', nom);
    if (valeur !== '') el.setAttribute('class', valeur);
  };

  const naviguer = (mutations, remplacements = {}) => {
    const cible = new URL(window.location.href);
    for (const [cle, valeur] of Object.entries(mutations)) {
      if (valeur === null || valeur === '' || valeur === false) cible.searchParams.delete(cle);
      else cible.searchParams.set(cle, String(valeur));
    }
    for (const [cle, valeur] of Object.entries(remplacements)) {
      if (valeur === null || valeur === '') cible.searchParams.delete(cle);
      else cible.searchParams.set(cle, String(valeur));
    }
    window.location.assign(cible.toString());
  };

  const valeurStyle = (el, nom) => {
    if (!el) return '';
    return (el.style && el.style.getPropertyValue(nom)) || '';
  };

  const idDe = (el) => Number(valeurStyle(el, '--ged-id') || 0);
  const ficheDe = (el) => decodeURIComponent(valeurStyle(el, '--ged-fiche') || '');

  // ---------------------------------------------------------------- cadre / en-tête
  racine.setAttribute('data-testid', 'ecran-documents');
  const entete = racine.querySelector('header');
  if (entete) {
    entete.classList.add('top');
    entete.setAttribute('data-testid', 'entete');
    const recherche = entete.querySelector('input[aria-label]');
    if (recherche) {
      recherche.setAttribute('data-testid', 'recherche-globale-champ');
      recherche.addEventListener('keydown', (evenement) => {
        if (evenement.key === 'Enter') {
          const q = recherche.value.trim();
          if (q !== '') window.location.assign('/recherche?q=' + encodeURIComponent(q));
        }
      });
    }
  }
  document.addEventListener('keydown', (evenement) => {
    if ((evenement.ctrlKey || evenement.metaKey) && evenement.key.toLowerCase() === 'k') {
      evenement.preventDefault();
      const champ = document.querySelector('[data-testid="recherche-globale-champ"]');
      if (champ) champ.focus();
    }
  });

  // ---------------------------------------------------------------- menu de gauche
  // Lot v5-socle-bascule : le rail commun (composants/Rail.twig) porte déjà son
  // data-testid, son aria-current et l'arbre ; il ne faut ni le réordonner ni
  // retirer son premier <div> (ce serait l'arbre). L'ancien traitement ne
  // s'applique donc qu'à un rail de page qui n'est pas encore le composant.
  const nav = racine.querySelector('nav[aria-label="Menu principal"]');
  if (nav && !nav.classList.contains('rail')) {
    nav.classList.add('rail');
    nav.setAttribute('data-testid', 'menu');
    const groupe = nav.querySelector(':scope > div');
    const liens = [...nav.querySelectorAll('a')];
    const testids = {
      '/tableau-de-bord': 'menu-tableau-de-bord', '/a-traiter': 'menu-a-traiter',
      '/documents': 'menu-explorateur', '/recherche': 'menu-recherche',
      '/partages-avec-moi': 'menu-partages', '/favoris': 'menu-favoris',
      '/workflows': 'menu-workflows', '/corbeille': 'menu-corbeille',
      '/metadonnees': 'menu-metadonnees',
    };
    for (const lien of liens) {
      const href = lien.getAttribute('href') || '';
      const testid = testids[href] || (href.includes('metadonnees') ? 'menu-administration' : '');
      if (testid) lien.setAttribute('data-testid', testid);
      if (href === '/documents') lien.setAttribute('aria-current', 'page');
      else lien.removeAttribute('aria-current');
    }
    if (groupe) {
      // Le parcours du cadre lit les entrées comme enfants directs du rail ; elles restent
      // EN TÊTE du rail (la bibliothèque vient dessous), dans l'ordre de la maquette.
      const enteteMenu = document.createDocumentFragment();
      for (const lien of liens) enteteMenu.appendChild(lien);
      groupe.remove();
      nav.prepend(enteteMenu);
    }
    const administration = liens.find((lien) => (lien.textContent || '').includes('Administration'));
    if (administration) administration.setAttribute('data-testid', 'menu-administration');
    const plus = nav.querySelector('button[aria-label="Nouveau dossier"]');
    if (plus) {
      plus.setAttribute('data-testid', 'arbre-nouveau-dossier');
      // La création de dossier reste portée par l'écran historique : le bouton y mène.
      plus.setAttribute('data-action', 'arbre-nouveau-dossier');
      plus.addEventListener('click', () => window.location.assign('/explorateur'));
    }
  }

  const plusDossier = nav ? nav.querySelector('button[aria-label="Nouveau dossier"]') : null;
  if (plusDossier) {
    plusDossier.setAttribute('data-testid', 'arbre-nouveau-dossier');
    // La création de dossier reste portée par l'écran historique : le bouton y mène.
    plusDossier.setAttribute('data-action', 'arbre-nouveau-dossier');
    plusDossier.addEventListener('click', () => window.location.assign('/explorateur'));
  }

  // ---------------------------------------------------------------- fil d'Ariane / titre
  const principal = racine.querySelector('main');
  // Le dépôt global (couche commune) lit ces deux attributs pour viser le dossier courant.
  if (!racine.hasAttribute('data-documents')) racine.setAttribute('data-documents', '');
  racine.setAttribute('data-dossier', dossier);
  const bandeauTitre = principal ? principal.querySelector(':scope > div') : null;
  const fil = bandeauTitre ? bandeauTitre.querySelector(':scope > div') : null;
  if (fil) {
    fil.setAttribute('data-fil', '');
    fil.setAttribute('data-testid', 'documents-fil');
    const morceaux = dossier.split('/').filter(Boolean);
    fil.innerHTML = '';
    let chemin = '';
    if (morceaux.length === 0) {
      const actuel = document.createElement('span');
      actuel.className = 'actuel';
      actuel.style.cssText = 'color:#242424;font-weight:600';
      actuel.textContent = 'Documents';
      fil.appendChild(actuel);
    } else {
      const racineLien = document.createElement('a');
      racineLien.href = '/documents';
      racineLien.textContent = 'Documents';
      fil.appendChild(racineLien);
    }
    for (const morceau of morceaux) {
      chemin = chemin === '' ? morceau : chemin + '/' + morceau;
      const separateur = document.createElement('span');
      separateur.setAttribute('aria-hidden', 'true');
      separateur.textContent = '›';
      fil.appendChild(separateur);
      if (chemin === dossier) {
        const actuel = document.createElement('span');
        actuel.className = 'actuel';
        actuel.style.cssText = 'color:#242424;font-weight:600';
        actuel.textContent = morceau;
        fil.appendChild(actuel);
      } else {
        const lien = document.createElement('a');
        lien.href = '/documents?dossier=' + encodeURIComponent(chemin);
        lien.textContent = morceau;
        fil.appendChild(lien);
      }
    }
  }

  const titre = principal ? principal.querySelector('h1') : null;
  const lignes = [...racine.querySelectorAll('.k-row')];
  const dossierNom = dossier === '' ? 'Documents' : dossier.split('/').pop();
  if (titre) {
    titre.setAttribute('data-testid', 'documents-titre');
    titre.textContent = dossierNom;
    const parent = dossier.includes('/') ? dossier.slice(0, dossier.lastIndexOf('/')) : dossier;
    const sousTitre = document.createElement('p');
    sousTitre.setAttribute('data-testid', 'documents-sous-titre');
    sousTitre.setAttribute('data-droits-dossier', '');
    sousTitre.style.cssText = 'margin:4px 0 0;font-size:14px;color:#616161';
    sousTitre.textContent = lignes.length + ' document' + (lignes.length > 1 ? 's' : '')
      + ' · droits hérités de ' + (parent === '' ? 'Documents (racine)' : parent.split('/').pop());
    const compteLisible = document.createElement('span');
    compteLisible.setAttribute('data-testid', 'explorateur-compte');
    compteLisible.style.cssText = 'position:absolute;left:-9999px';
    compteLisible.textContent = lignes.length + ' document' + (lignes.length > 1 ? 's' : '') + ' dans ' + dossierNom;
    sousTitre.appendChild(compteLisible);
    titre.insertAdjacentElement('afterend', sousTitre);
  }

  // ---------------------------------------------------------------- barre de commandes
  const barre = principal ? principal.querySelector(':scope > div:nth-of-type(2)') : null;
  const boutons = [...(principal || racine).querySelectorAll('button')];
  const parTexte = (texte) => boutons.find((b) => (b.textContent || '').trim().startsWith(texte));
  const parAria = (aria) => racine.querySelector(`button[aria-label="${aria}"]`);

  const nouveau = parTexte('Nouveau');
  const importer = parTexte('Importer');
  if (barre) {
    barre.setAttribute('data-testid', 'barre-commandes');
    const actions = document.createElement('div');
    actions.className = 'commandes-actions';
    actions.style.cssText = 'display:flex;align-items:center;gap:2px';
    if (nouveau) actions.appendChild(nouveau);
    if (importer) actions.appendChild(importer);
    barre.insertBefore(actions, barre.firstChild);
  }
  const affecter = (bouton, testid, action) => {
    if (!bouton) return;
    bouton.setAttribute('data-testid', testid);
    bouton.classList.add('btn');
    if (action) {
      bouton.dataset.action = testid;
      bouton.addEventListener('click', (evenement) => {
        evenement.preventDefault();
        action();
      });
    }
  };
  affecter(nouveau, 'documents-nouveau', () => naviguer({}, { nouveau: '1' }));
  affecter(importer, 'documents-importer', () => window.location.assign('/deposer'));

  const liste = parTexte('Liste');
  const vignettes = parTexte('Vignettes');
  affecter(liste, 'documents-vue-liste', () => naviguer({}, { affichage: 'liste' }));
  affecter(vignettes, 'documents-vue-vignettes', () => naviguer({}, { affichage: 'vignettes' }));
  if (liste) liste.setAttribute('aria-pressed', valeurs.isListe ? 'true' : 'false');
  if (vignettes) vignettes.setAttribute('aria-pressed', valeurs.isTuiles ? 'true' : 'false');
  const tailleActive = (Array.isArray(valeurs.tailles) ? valeurs.tailles : [])
    .find((taille) => /font-weight:600/.test(taille.style || ''));
  const tailleCourante = (tailleActive && tailleActive.court) || 'M';
  racine.setAttribute('data-taille', tailleCourante.toLowerCase());
  for (const [court, testid] of [['S', 'documents-taille-s'], ['M', 'documents-taille-m'], ['L', 'documents-taille-l']]) {
    const bouton = boutons.find((b) => (b.textContent || '').trim() === court && b.getAttribute('aria-label'));
    affecter(bouton, testid, () => naviguer({}, { taille: court }));
    if (bouton) bouton.setAttribute('aria-pressed', court === tailleCourante ? 'true' : 'false');
  }
  const grille = principal ? principal.querySelector('div[style*="grid-template-columns:repeat(auto-fill"]') : null;
  // Cible du glisser-déposer de l'écran : même repère que l'ancienne liste
  // (`[data-liste-hote]`), le dépôt global reste donc utilisable sur Documents.
  const hoteListe = principal ? principal.querySelector('[role="grid"]') : null;
  if (hoteListe && !hoteListe.hasAttribute('data-liste-hote')) hoteListe.setAttribute('data-liste-hote', '');
  if (grille && valeurs.isTuiles) grille.setAttribute('data-vignettes', '');

  const filtrer = parAria('Filtrer');
  affecter(filtrer, 'documents-filtrer', () => {
    window.location.assign('/recherche' + (dossier !== '' ? '?dossier=' + encodeURIComponent(dossier) : ''));
  });
  const info = parAria('Volet de détails');
  affecter(info, 'documents-info', () => naviguer({}, { details: url.searchParams.get('details') === '0' ? '1' : '0' }));
  const vueMemoisee = [...racine.querySelectorAll('span')].find((span) => (span.textContent || '').trim() === 'vue mémorisée pour ce dossier');
  if (vueMemoisee) vueMemoisee.classList.add('vue-memoisee');

  // Services conservés hors du gabarit : menu « … » à droite de la barre.
  if (barre) {
    const droite = barre.querySelector(':scope > span[style*="margin-left:auto"]') || barre;
    const service = document.createElement('div');
    service.style.cssText = 'display:inline-flex;align-items:center;gap:2px;margin:0 4px';
    service.innerHTML = '<button type="button" class="k-btn" aria-label="Autres commandes" title="Autres commandes" data-testid="documents-plus" data-action="menu-services" style="width:32px;padding:0;justify-content:center">⋯</button>'
      + '<div data-menu-services hidden style="position:absolute;right:16px;top:96px;background:#fff;border:1px solid #e0e0e0;border-radius:4px;padding:4px 0;z-index:20;font-size:13px">'
      + '<a href="/deposer" data-testid="documents-charger" style="display:block;padding:6px 14px;text-decoration:none;color:#242424">Charger un fichier…</a>'
      + '<button type="button" data-testid="documents-vues" style="display:block;width:100%;text-align:left;border:0;background:transparent;padding:6px 14px">Vues enregistrées…</button>'
      + '<a href="/deposer" data-testid="documents-deposer" style="display:block;padding:6px 14px;text-decoration:none;color:#242424">Déposer dans À traiter…</a>'
      + '</div>';
    droite.appendChild(service);
    const declencheur = service.querySelector('[data-testid="documents-plus"]');
    const menu = service.querySelector('[data-menu-services]');
    declencheur.addEventListener('click', () => { menu.hidden = !menu.hidden; });
    const ouvrirVues = () => {
      document.querySelectorAll('[data-testid="vues"][data-client="1"]').forEach((n) => n.remove());
      const vues = document.createElement('div');
      vues.dataset.client = '1';
      vues.setAttribute('data-testid', 'vues');
      const cadre = declencheur.getBoundingClientRect();
      vues.style.cssText = `position:absolute;right:${Math.max(8, window.innerWidth - cadre.right)}px;`
        + `top:${cadre.bottom + 6}px;background:#fff;border:1px solid #e0e0e0;border-radius:4px;`
        + 'padding:6px 0;z-index:21;font-size:13px';
      const lien = (href, nom) => {
        const a = document.createElement('a');
        a.href = href;
        a.textContent = nom;
        a.style.cssText = 'display:block;padding:6px 14px;text-decoration:none;color:#242424';
        vues.appendChild(a);
      };
      lien('/documents', 'Tous les documents');
      for (const v of Array.isArray(extra.vues) ? extra.vues : []) {
        lien('/documents?vue=' + encodeURIComponent(String(v.id)), String(v.nom));
      }
      menu.hidden = true;
      document.body.appendChild(vues);
      setTimeout(() => document.addEventListener('click', (evenement) => {
        if (!vues.contains(evenement.target)) vues.remove();
      }, { once: true }), 0);
    };
    service.querySelector('[data-testid="documents-vues"]').addEventListener('click', (evenement) => {
      evenement.stopPropagation();
      ouvrirVues();
    });
    // Retour de « Enregistrer la recherche » : la vue active est nommée dans le panneau.
    if (url.searchParams.get('vue')) setTimeout(ouvrirVues, 0);
  }

  // ---------------------------------------------------------------- sélection
  const selectionIds = (url.searchParams.get('sel') || '').split(',').map(Number).filter(Boolean);
  const selection = new Set(selectionIds);
  let barreSelection = null;
  let annulerSelection = null;
  const afficherSelection = () => {
    const total = [...selection].filter(Boolean).length;
    if (total === 0) {
      if (barreSelection && barreSelection.dataset.client === '1') barreSelection.remove();
      barreSelection = null;
      annulerSelection = null;
      return;
    }
    if (!barreSelection) {
      barreSelection = document.createElement('div');
      barreSelection.dataset.client = '1';
      barreSelection.style.cssText = 'display:flex;flex-wrap:wrap;align-items:center;gap:6px;padding:8px 14px;border-bottom:1px solid #e0e0e0;background:#ebf3fc';
      if (barre && barre.parentElement) barre.parentElement.insertBefore(barreSelection, barre.nextSibling);
      else racine.appendChild(barreSelection);
    }
    barreSelection.setAttribute('data-testid', 'barre-selection');
    barreSelection.setAttribute('data-actions-selection', '');
    barreSelection.innerHTML = '';
    const compte = document.createElement('span');
    compte.setAttribute('data-testid', 'documents-selection');
    compte.style.cssText = 'font-weight:600;color:#115ea3;padding:0 8px';
    compte.textContent = total + ' document' + (total > 1 ? 's' : '') + ' sélectionné' + (total > 1 ? 's' : '');
    barreSelection.appendChild(compte);
    for (const [label, testid] of [['Ouvrir', 'documents-ouvrir'], ['Partager', 'documents-partager'], ['Télécharger', 'documents-telecharger'], ['Déplacer vers…', 'documents-deplacer'], ['Classer…', 'documents-classer'], ['Mettre à la corbeille', 'documents-supprimer']]) {
      const bouton = document.createElement('button');
      bouton.type = 'button';
      bouton.className = 'k-btn';
      bouton.textContent = label;
      bouton.setAttribute('data-testid', testid);
      bouton.addEventListener('click', () => {
        const premier = [...selection][0];
        if (premier) window.location.assign('/documents/' + premier);
      });
      barreSelection.appendChild(bouton);
    }
    annulerSelection = document.createElement('button');
    annulerSelection.type = 'button';
    annulerSelection.className = 'k-btn';
    annulerSelection.textContent = 'Annuler la sélection';
    annulerSelection.setAttribute('data-testid', 'selection-annuler');
    annulerSelection.setAttribute('data-selection-annuler', '');
    annulerSelection.style.cssText = 'margin-left:auto;border:1px solid #0f6cbd;color:#0f6cbd';
    annulerSelection.addEventListener('click', () => {
      selection.clear();
      for (const ccase of cases) ccase.checked = false;
      const tout = racine.querySelector('[data-selection-tout]');
      if (tout) tout.checked = false;
      afficherSelection();
    });
    barreSelection.appendChild(annulerSelection);
  };
  const cases = [...racine.querySelectorAll('.k-row input[type="checkbox"]')];
  for (const [index, ccase] of cases.entries()) {
    const ligne = ccase.closest('.k-row') || ccase.closest('div');
    const id = idDe(ligne) || index + 1;
    ccase.value = String(id);
    ccase.setAttribute('data-case', String(id));
    ccase.setAttribute('data-testid', 'coche-doc-' + id);
    ccase.addEventListener('click', (evenement) => evenement.stopPropagation());
    ccase.addEventListener('change', () => {
      if (ccase.checked) selection.add(id); else selection.delete(id);
      afficherSelection();
    });
  }
  // Case « tout sélectionner » ajoutée dans l'en-tête de la grille (le gabarit n'en porte pas).
  const enteteGrille = principal ? principal.querySelector('[role="grid"] > div') : null;
  if (enteteGrille) {
    enteteGrille.setAttribute('data-testid', 'explorateur-liste');
    const premiere = enteteGrille.querySelector('span');
    if (premiere) {
      const tout = document.createElement('input');
      tout.type = 'checkbox';
      tout.setAttribute('aria-label', 'Sélectionner tous les éléments affichés');
      tout.setAttribute('data-selection-tout', '');
      tout.setAttribute('data-testid', 'documents-selection-tout');
      tout.style.cssText = 'width:16px;height:16px;margin:0';
      tout.addEventListener('change', () => {
        for (const ccase of cases) {
          ccase.checked = tout.checked;
          const id = Number(ccase.value);
          if (tout.checked) selection.add(id); else selection.delete(id);
        }
        afficherSelection();
      });
      premiere.appendChild(tout);
    }
  }
  const compteSelection = [...racine.querySelectorAll('span')].find((s) => /document\(s\) sélectionné/.test(s.textContent || ''));
  if (compteSelection) {
    compteSelection.setAttribute('data-testid', 'documents-selection');
    barreSelection = compteSelection.parentElement;
    if (barreSelection) {
      barreSelection.setAttribute('data-testid', 'barre-selection');
      barreSelection.setAttribute('data-actions-selection', '');
    }
    annulerSelection = parTexte('Annuler la sélection') || null;
    if (annulerSelection) {
      annulerSelection.setAttribute('data-testid', 'selection-annuler');
      annulerSelection.setAttribute('data-selection-annuler', '');
      annulerSelection.addEventListener('click', () => {
        selection.clear();
        for (const ccase of cases) ccase.checked = false;
        afficherSelection();
      });
    }
  }
  if (selection.size > 0) afficherSelection();

  // ---------------------------------------------------------------- lignes : fiche, menu, actions
  const actionsLigne = (id) => [
    ['Ouvrir', 'documents-ouvrir', () => { window.location.assign('/documents/' + id); }],
    ['Partager', 'documents-partager', () => { window.location.assign('/documents/' + id + '#partages'); }],
    ['Télécharger', 'documents-telecharger', () => { window.location.assign('/documents/' + id + '/fichier'); }],
    ['Déplacer vers…', 'documents-deplacer', () => { window.location.assign('/documents/' + id + '?deplacer=1'); }],
    ['Classer…', 'documents-classer', () => { window.location.assign('/a-traiter?doc=' + id); }],
    ['Renommer', 'documents-renommer', () => { window.location.assign('/documents/' + id + '?renommer=1'); }],
    ['Mettre à la corbeille', 'documents-supprimer', () => { window.location.assign('/documents/' + id + '?corbeille=1'); }],
  ];

  // Ouverture réelle (édition depuis le poste) : même repère `ouvert-<id>` que l'ancienne liste.
  const ouvertures = new Map();
  for (const [identifiant, ouverture] of Object.entries(extra.ouvertures || {})) {
    const id = Number(identifiant);
    if (id > 0 && ouverture) ouvertures.set(id, ouverture);
  }

  for (const ligne of lignes) {
    const id = idDe(ligne);
    if (!id) continue;
    ligne.setAttribute('data-id', String(id));
    ligne.setAttribute('data-testid', 'explorateur-document-' + id);
    ligne.setAttribute('aria-selected', id === docId ? 'true' : 'false');
    const ouverture = ouvertures.get(id);
    if (ouverture && ligne.children[3]) {
      const heure = String(ouverture.depuis || '').match(/\b(\d{2}:\d{2})/)?.[1] || '';
      const marque = document.createElement('span');
      marque.setAttribute('data-testid', 'ouvert-' + id);
      marque.textContent = (ouverture.abandonnee ? 'Peut-être abandonné — ' : '')
        + 'Ouvert par ' + String(ouverture.auteur || '') + ' sur ' + String(ouverture.poste || '')
        + (heure ? ' depuis ' + heure : '');
      marque.style.cssText = 'display:inline-block;margin-top:3px;font-size:11px;line-height:16px;'
        + 'padding:0 6px;border-radius:8px;background:#fff4ce;color:#7a4f01';
      ligne.children[3].append(marque);
    }
    ligne.addEventListener('click', (evenement) => {
      if (evenement.target.closest('input,button,a')) return;
      naviguer({}, { doc: id, details: '1' });
    });
    const menuBouton = ligne.querySelector('button[aria-label="Plus d\'actions"]');
    if (menuBouton) {
      menuBouton.setAttribute('data-testid', 'documents-menu-' + id);
      menuBouton.setAttribute('data-action', 'menu-ligne-' + id);
      menuBouton.addEventListener('click', (evenement) => {
        evenement.stopPropagation();
        document.querySelectorAll('[data-menu-ligne-ouvert]').forEach((n) => n.remove());
        const menu = document.createElement('div');
        menu.setAttribute('data-menu-ligne-ouvert', '');
        menu.setAttribute('role', 'menu');
        menu.style.cssText = 'position:absolute;background:#fff;border:1px solid #e0e0e0;border-radius:4px;padding:4px 0;z-index:30;font-size:13px;box-shadow:0 4px 12px rgba(0,0,0,.12)';
        const rect = menuBouton.getBoundingClientRect();
        menu.style.left = Math.max(8, rect.left - 180) + 'px';
        menu.style.top = (rect.bottom + window.scrollY + 4) + 'px';
        for (const [label, testid, action] of actionsLigne(id)) {
          const bouton = document.createElement('button');
          bouton.type = 'button';
          bouton.textContent = label;
          bouton.setAttribute('data-testid', testid);
          bouton.style.cssText = 'display:block;width:100%;text-align:left;border:0;background:transparent;padding:6px 14px;font:inherit;color:#242424';
          bouton.addEventListener('click', () => { menu.remove(); action(); });
          menu.appendChild(bouton);
        }
        document.body.appendChild(menu);
        setTimeout(() => document.addEventListener('click', () => menu.remove(), { once: true }), 0);
      });
    }
  }

  const vide = racine.querySelector('[role="grid"]');
  if (vide && lignes.length === 0) {
    const message = document.createElement('div');
    message.setAttribute('data-testid', 'explorateur-vide');
    message.style.cssText = 'margin:20px;padding:20px;border:1px solid #e0e0e0;border-radius:6px;color:#616161';
    message.textContent = 'Ce dossier ne contient aucun document.';
    vide.appendChild(message);
  }

  // ---------------------------------------------------------------- arbre
  const arbre = racine.querySelector('[role="tree"]');
  if (arbre) {
    arbre.setAttribute('data-testid', 'explorateur-arbre');
    // Repères communs de l'arbre (R12/R13, mesures de premier affichage) : le gabarit transposé
    // utilise `div[role=treeitem]`, l'ancien écran `fluent-tree-item` ; les deux exposent le même
    // contrat `data-arbre` / `data-chemin` pour que les outils mesurent le même contenu.
    arbre.setAttribute('data-arbre', '');
    const noeuds = [...arbre.querySelectorAll('[role="treeitem"]')];
    for (const noeud of noeuds) {
      const chemin = decodeURIComponent(valeurStyle(noeud, '--ged-chemin') || '');
      noeud.setAttribute('data-id', chemin);
      noeud.setAttribute('data-chemin', chemin);
      noeud.addEventListener('click', (evenement) => {
        if (evenement.target.closest('button')) return;
        naviguer({}, { dossier: chemin, doc: null, sel: null });
      });
      const chevron = noeud.querySelector('button[aria-label="Déplier"]');
      if (chevron) {
        chevron.setAttribute('data-action', 'deplier');
        chevron.addEventListener('click', (evenement) => {
          evenement.stopPropagation();
          const ouverts = new Set((url.searchParams.get('ouvert') || '').split(',').filter(Boolean));
          if (ouverts.has(chemin)) ouverts.delete(chemin); else ouverts.add(chemin);
          naviguer({}, { ouvert: [...ouverts].join(',') || null });
        });
      }
    }
    if (noeuds.length === 0) {
      const message = document.createElement('p');
      message.setAttribute('data-testid', 'arbre-vide');
      message.textContent = 'Aucun dossier';
      arbre.appendChild(message);
    }
  }

  // ---------------------------------------------------------------- volets / détails
  const poignees = racine.querySelectorAll('.k-split');
  if (poignees[0]) poignees[0].setAttribute('data-testid', 'poignee-arbre');
  if (poignees[1]) poignees[1].setAttribute('data-testid', 'poignee-details');

  const volet = racine.querySelector('aside[aria-label="Détails"]');
  if (volet) {
    volet.setAttribute('data-volet', 'details');
    volet.setAttribute('data-testid', 'volet-details');
    const titreVolet = volet.querySelector('div[style*="font-weight:600"]');
    if (titreVolet) titreVolet.setAttribute('data-testid', 'apercu-fiche-titre');
    const meta = volet.querySelector('div[style*="font-size:12px"]');
    if (meta) meta.setAttribute('data-testid', 'details-meta');
    const fermer = volet.querySelector('button[aria-label="Fermer le volet"]');
    affecter(fermer, 'details-fermer', () => naviguer({}, { details: '0' }));

    const onglets = [...volet.querySelectorAll('button[role="tab"]')];
    const ids = ['apercu', 'proprietes', 'acces', 'versions'];
    for (const [index, onglet] of onglets.entries()) {
      const id = ids[index] || 'onglet-' + index;
      onglet.setAttribute('data-testid', 'details-onglet-' + id);
      onglet.addEventListener('click', () => naviguer({}, { tab: id }));
    }

    const panneaux = [...volet.querySelectorAll('div[style*="flex:1;overflow:auto"] > div')];
    for (const [index, panneau] of panneaux.entries()) {
      if (!panneau.getAttribute('data-testid')) panneau.setAttribute('data-testid', 'panneau-' + (ids[index] || index));
    }

    // Aperçu RÉEL : le serveur a déjà posé la visionneuse du document (Ged\Apercu). On ne
    // remplace plus son contenu ; l'iframe ne reste que pour un ancien rendu sans visionneuse.
    if (docId > 0) {
      const apercu = volet.querySelector('div[style*="border:1px solid #e0e0e0"]');
      const visionneuse = apercu ? apercu.querySelector('[data-visionneuse]') : null;
      if (apercu && !visionneuse) {
        apercu.innerHTML = '';
        const cadre = document.createElement('iframe');
        cadre.setAttribute('data-testid', 'apercu-pdf');
        cadre.setAttribute('title', 'Aperçu du document');
        cadre.src = '/documents/' + docId + '/apercu/fichier';
        cadre.style.cssText = 'width:100%;min-height:420px;border:0;background:#fff';
        apercu.appendChild(cadre);
      }
      const ouvrir = parTexte('Ouvrir en plein écran');
      if (visionneuse) {
        // La barre de la visionneuse porte déjà zoom, rotation, page et plein écran :
        // les deux boutons de la maquette feraient doublon.
        if (ouvrir) ouvrir.style.display = 'none';
      } else {
        affecter(ouvrir, 'apercu-plein-ecran', () => window.open('/documents/' + docId + '/apercu', '_blank'));
      }
      const page = [...volet.querySelectorAll('button')].find((b) => /^Page \d/.test((b.textContent || '').trim()));
      if (page && visionneuse) page.style.display = 'none';
      else if (page) page.setAttribute('data-testid', 'apercu-page');
      const fiche = document.createElement('a');
      fiche.href = '/documents/' + docId;
      fiche.setAttribute('data-testid', 'details-ouvrir-fiche');
      fiche.className = 'k-btn';
      fiche.style.cssText = 'border:1px solid #d1d1d1;text-decoration:none;color:#242424';
      fiche.textContent = 'Ouvrir la fiche';
      if (ouvrir && ouvrir.parentElement) ouvrir.parentElement.appendChild(fiche);
      else volet.appendChild(fiche);
    }

    const props = [...volet.querySelectorAll('label')];
    if (props.length > 0) {
      const dl = document.createElement('dl');
      dl.setAttribute('data-testid', 'apercu-meta');
      dl.style.cssText = 'position:absolute;left:-9999px';
      for (const label of props) {
        const input = label.querySelector('input');
        const terme = document.createElement('dt');
        terme.textContent = (label.textContent || '').replace((input && input.value) || '', '').trim();
        const valeur = document.createElement('dd');
        valeur.textContent = input ? input.value : '';
        dl.appendChild(terme);
        dl.appendChild(valeur);
      }
      volet.appendChild(dl);
    }

    const enregistrer = parTexte('Enregistrer');
    affecter(enregistrer, 'proprietes-enregistrer', () => window.location.assign('/documents/' + docId));
    const annulerProps = parTexte('Annuler');
    affecter(annulerProps, 'proprietes-annuler', () => naviguer({}, { tab: 'apercu' }));

    const arreter = parTexte("Arrêter l'héritage");
    affecter(arreter, 'acces-arreter-heritage', () => window.location.assign('/documents/' + docId + '#acces'));
    const accorder = parTexte("+ Accorder l'accès");
    affecter(accorder, 'acces-accorder', () => window.location.assign('/documents/' + docId + '#acces'));
    const verifier = parTexte("Vérifier l'accès d'une personne");
    affecter(verifier, 'acces-verifier', () => window.location.assign('/documents/' + docId + '#acces'));

    const liensVersions = [...volet.querySelectorAll('a[href="#"]')];
    const versions = Array.isArray(valeurs.versions) ? valeurs.versions : [];
    for (const [index, lien] of liensVersions.entries()) {
      const version = versions[index];
      if (!version) continue;
      lien.href = version.url || ('/documents/' + docId + '?version=' + encodeURIComponent(version.n || ''));
      lien.setAttribute('data-testid', 'version-' + (version.n || index));
    }
  }

  // ---------------------------------------------------------------- vues / tailles
  for (const bouton of racine.querySelectorAll('button[aria-label="Petites icônes"], button[aria-label="Aperçus moyens"], button[aria-label="Grands aperçus"]')) {
    const court = (bouton.textContent || '').trim();
    bouton.setAttribute('data-testid', 'documents-taille-' + court.toLowerCase());
    bouton.addEventListener('click', () => naviguer({}, { taille: court }));
  }

  // ---------------------------------------------------------------- navigation « Nouveau »
  if (url.searchParams.get('nouveau') === '1') {
    const menu = document.createElement('div');
    menu.setAttribute('data-testid', 'documents-nouveau-menu');
    menu.style.cssText = 'position:fixed;left:24px;top:120px;background:#fff;border:1px solid #e0e0e0;border-radius:4px;padding:6px 0;z-index:40;font-size:13px;box-shadow:0 4px 12px rgba(0,0,0,.12)';
    menu.innerHTML = '<a href="#" data-testid="documents-nouveau-dossier" style="display:block;padding:6px 14px;text-decoration:none;color:#242424">Dossier</a>'
      + '<a href="#" data-testid="documents-nouveau-fichiers" style="display:block;padding:6px 14px;text-decoration:none;color:#242424">Charger des fichiers</a>';
    document.body.appendChild(menu);
    menu.querySelector('[data-testid="documents-nouveau-fichiers"]').addEventListener('click', (evenement) => {
      evenement.preventDefault();
      window.location.assign('/deposer');
    });
  }

  // Fermer le menu de service au clic ailleurs.
  document.addEventListener('click', (evenement) => {
    const services = document.querySelector('[data-menu-services]');
    if (services && !evenement.target.closest('[data-testid="documents-plus"]') && !evenement.target.closest('[data-menu-services]')) {
      services.hidden = true;
    }
  });
})();
