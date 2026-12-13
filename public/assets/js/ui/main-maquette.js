/**
 * Main (Documents) — gestes de l'écran maquette (lot v5-brancher-documents).
 *
 * Le gabarit ne porte aucune logique : ce fichier branche les liens et
 * boutons sur les ROUTES RÉELLES, garde les gestes (arbre, sélection, volet,
 * affichage, menu de ligne) et ajoute les repères `data-testid` attendus par les
 * parcours. Aucune donnée n'est inventée : les identifiants et les adresses de
 * fiche voyagent en attributs `data-ged-*` posés par le serveur.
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

  // Métadonnées hors contrat (lot v5-e2e-documents) : ouvertures informatives, champs
  // personnalisés du document courant et vues réellement enregistrées. Le contrat de la
  // maquette reste exact ; ces valeurs vivent dans un JSON de compatibilité.
  const meta = (() => {
    const noeud = document.getElementById('ged-main-meta');
    if (!noeud) return {};
    try { return JSON.parse(noeud.textContent || '{}'); } catch { return {}; }
  })();

  const url = new URL(window.location.href);
  const dossier = url.searchParams.get('dossier') || '';
  const docId = Number(url.searchParams.get('doc') || 0);

  // Le dépôt global lit ces deux repères pour viser le dossier courant (contrat v3-depot-partout).
  racine.setAttribute('data-documents', '');
  racine.setAttribute('data-dossier', dossier);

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

  /**
   * Dialogue « Nouveau dossier » : nom → POST /explorateur/dossier (jeton CSRF de la page), puis
   * rechargement de l'écran. Un dossier créé par l'écran est indexé : il apparaît dans l'arbre et
   * comme LIGNE de la liste.
   */
  const ouvrirDialogueDossier = (dossierCible = url.searchParams.get('dossier') || '') => {
    const voile = document.createElement('div');
    voile.setAttribute('data-testid', 'dossier-dialogue');
    voile.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.25);display:flex;'
      + 'align-items:center;justify-content:center;z-index:60';
    const carte = document.createElement('form');
    carte.style.cssText = 'background:#fff;border-radius:6px;padding:18px;min-width:320px;'
      + 'display:flex;flex-direction:column;gap:10px;font-size:13px;box-shadow:0 8px 24px rgba(0,0,0,.2)';
    carte.innerHTML = '<strong>Nouveau dossier</strong>'
      + '<label style="display:flex;flex-direction:column;gap:4px">Nom'
      + '<input name="nom" data-testid="dossier-nom" autocomplete="off" '
      + 'style="padding:6px 8px;border:1px solid #d1d1d1;border-radius:4px"></label>'
      + '<div style="display:flex;gap:8px;justify-content:flex-end">'
      + '<button type="button" class="k-btn" data-testid="dossier-annuler">Annuler</button>'
      + '<button type="submit" class="k-btn" data-testid="dossier-creer">Créer</button></div>';
    voile.appendChild(carte);
    document.body.appendChild(voile);
    const champNom = carte.querySelector('[data-testid="dossier-nom"]');
    const fermer = () => voile.remove();
    carte.querySelector('[data-testid="dossier-annuler"]').addEventListener('click', fermer);
    voile.addEventListener('click', (evenement) => {
      if (evenement.target === voile) fermer();
    });
    champNom.focus();
    carte.addEventListener('submit', async (evenement) => {
      evenement.preventDefault();
      const nom = (champNom.value || '').trim();
      if (nom === '') {
        champNom.setAttribute('aria-invalid', 'true');
        return;
      }
      try {
        // Corps FORM-ENCODÉ : le service lit `getParsedBody()`, qui ne décode PAS le JSON (400 sinon).
        const reponse = await fetch('/explorateur/dossier', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
            'X-CSRF-Token': racine.getAttribute('data-csrf') || '',
          },
          body: new URLSearchParams({ dossier: dossierCible, nom }).toString(),
        });
        if (!reponse.ok) {
          const corps = await reponse.json().catch(() => ({}));
          window.alert('Création du dossier impossible : ' + (corps.cause || reponse.status));
          return;
        }
        window.location.reload();
      } catch (erreur) {
        window.alert('Création du dossier impossible : ' + erreur);
      }
    });
  };

  // UN SEUL gestionnaire pour toutes les entrées « Nouveau dossier » (rail et en-tête), par
  // délégation : il fonctionne même si le rail est recomposé après le chargement du script.
  document.addEventListener('click', (evenement) => {
    const bouton = evenement.target.closest('[data-testid="arbre-nouveau-dossier"], [data-testid="cadre-nouveau-dossier"]');
    if (!bouton) return;
    evenement.preventDefault();
    ouvrirDialogueDossier(bouton.closest('[data-ligne-arbre]')?.getAttribute('data-chemin')
      || url.searchParams.get('dossier') || '');
  });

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

  const idDe = (el) => Number(el.dataset.gedId || 0);
  const ficheDe = (el) => el.dataset.gedFiche || '';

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
      plus.setAttribute('data-action', 'arbre-nouveau-dossier');
    }
  }

  const plusDossier = nav ? nav.querySelector('button[aria-label="Nouveau dossier"]') : null;
  if (plusDossier) {
    plusDossier.setAttribute('data-testid', 'arbre-nouveau-dossier');
    plusDossier.setAttribute('data-action', 'arbre-nouveau-dossier');
    // Le geste est porté par la délégation unique posée plus haut (dialogue réel).
  }

  // ---------------------------------------------------------------- menu contextuel GED
  // Un clic droit sur un dossier ou un document ouvre le menu de la GED, jamais celui du
  // navigateur. Les entrées visent les routes réelles ; aucune action n'est un bouton mort.
  let menuContexte = null;
  const fermerMenuContexte = () => {
    if (menuContexte) menuContexte.remove();
    menuContexte = null;
  };
  const ouvrirMenuContexte = (evenement, entrees) => {
    evenement.preventDefault();
    fermerMenuContexte();
    const boite = document.createElement('div');
    boite.dataset.testid = 'menu-contextuel';
    boite.setAttribute('role', 'menu');
    boite.style.cssText = 'position:fixed;z-index:80;min-width:210px;background:#fff;'
      + 'border:1px solid #d1d1d1;border-radius:6px;box-shadow:0 8px 24px rgba(0,0,0,.18);'
      + 'padding:4px;font-size:13px';
    for (const entree of entrees) {
      const item = document.createElement(entree.href ? 'a' : 'button');
      item.setAttribute('role', 'menuitem');
      item.dataset.testid = entree.testid;
      item.textContent = entree.libelle;
      item.style.cssText = 'display:block;width:100%;text-align:left;padding:7px 10px;'
        + 'border:0;background:transparent;color:#242424;text-decoration:none;cursor:pointer';
      item.addEventListener('mouseenter', () => { item.style.background = '#f3f2f1'; });
      item.addEventListener('mouseleave', () => { item.style.background = 'transparent'; });
      if (entree.href) item.href = entree.href;
      if (typeof entree.action === 'function') {
        item.addEventListener('click', () => { fermerMenuContexte(); entree.action(); });
      }
      boite.appendChild(item);
    }
    document.body.appendChild(boite);
    const largeur = boite.offsetWidth;
    const hauteur = boite.offsetHeight;
    boite.style.left = Math.max(8, Math.min(evenement.clientX, window.innerWidth - largeur - 8)) + 'px';
    boite.style.top = Math.max(8, Math.min(evenement.clientY, window.innerHeight - hauteur - 8)) + 'px';
    menuContexte = boite;
  };
  document.addEventListener('click', (evenement) => {
    if (menuContexte && !menuContexte.contains(evenement.target)) fermerMenuContexte();
  });
  document.addEventListener('keydown', (evenement) => {
    if (evenement.key === 'Escape') fermerMenuContexte();
  });
  document.addEventListener('contextmenu', (evenement) => {
    const dossierEl = evenement.target.closest('[data-ligne-arbre]');
    const ligne = evenement.target.closest('[data-ged-id]');
    if (dossierEl && dossierEl.hasAttribute('data-verrouille')) return;
    if (dossierEl) {
      const chemin = dossierEl.getAttribute('data-chemin') || '';
      ouvrirMenuContexte(evenement, [
        { libelle: 'Nouveau sous-dossier', testid: 'menu-contextuel-nouveau-dossier',
          action: () => ouvrirDialogueDossier(chemin) },
        { libelle: 'Ouvrir le dossier', testid: 'menu-contextuel-ouvrir-dossier',
          href: '/documents?dossier=' + encodeURIComponent(chemin) },
        { libelle: 'Renommer le dossier', testid: 'menu-contextuel-renommer-dossier',
          href: '/explorateur?dossier=' + encodeURIComponent(chemin) },
        { libelle: 'Droits du dossier', testid: 'menu-contextuel-droits',
          href: '/explorateur?dossier=' + encodeURIComponent(chemin) + '&droits=1' },
      ]);
      return;
    }
    if (ligne) {
      const id = idDe(ligne);
      if (id < 1) return;
      ouvrirMenuContexte(evenement, [
        { libelle: 'Ouvrir', testid: 'menu-contextuel-ouvrir', href: '/documents/' + id },
        { libelle: 'Renommer', testid: 'menu-contextuel-renommer', href: '/documents/' + id },
        { libelle: 'Déplacer', testid: 'menu-contextuel-deplacer', href: '/documents/' + id },
        { libelle: 'Nouvelle version', testid: 'menu-contextuel-version', href: '/documents/' + id },
        { libelle: 'Télécharger', testid: 'menu-contextuel-telecharger', href: '/documents/' + id + '/fichier' },
        { libelle: 'Copier le lien', testid: 'menu-contextuel-copier',
          action: () => { navigator.clipboard?.writeText(location.origin + '/documents/' + id).catch(() => {}); } },
        { libelle: 'Mettre à la corbeille', testid: 'menu-contextuel-corbeille', href: '/documents/' + id },
      ]);
    }
  });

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
    const nombre = lignes.length || racine.querySelectorAll('.kg-tiles-grid > .kg-tile').length;
    titre.setAttribute('data-testid', 'documents-titre');
    titre.textContent = dossierNom;
    const parent = dossier.includes('/') ? dossier.slice(0, dossier.lastIndexOf('/')) : dossier;
    const sousTitre = document.createElement('p');
    sousTitre.setAttribute('data-testid', 'documents-sous-titre');
    sousTitre.setAttribute('data-droits-dossier', '');
    sousTitre.style.cssText = 'margin:4px 0 0;font-size:14px;color:#616161';
    sousTitre.textContent = nombre + ' document' + (nombre > 1 ? 's' : '')
      + ' · droits hérités de ' + (parent === '' ? 'Documents (racine)' : parent.split('/').pop());
    const compteLisible = document.createElement('span');
    compteLisible.setAttribute('data-testid', 'explorateur-compte');
    compteLisible.style.cssText = 'position:absolute;left:-9999px';
    // Le compteur dit la VÉRITÉ du dossier : ses documents ET ses sous-dossiers (lignes de la
    // liste). « 1 document dans Documents » sans mention du dossier ne renseignait pas l'utilisateur.
    const prefixeCompte = dossier === '' ? '' : dossier + '/';
    const dossiersCompte = new Set();
    for (const noeud of racine.querySelectorAll('[role="treeitem"][data-chemin]')) {
      const cheminCompte = noeud.getAttribute('data-chemin') || '';
      if (cheminCompte === '' || cheminCompte === dossier || !cheminCompte.startsWith(prefixeCompte)) continue;
      const resteCompte = cheminCompte.slice(prefixeCompte.length);
      if (resteCompte !== '' && !resteCompte.includes('/')) dossiersCompte.add(cheminCompte);
    }
    compteLisible.textContent = nombre + ' document' + (nombre > 1 ? 's' : '')
      + ' dans ' + dossierNom
      + (dossiersCompte.size > 0
        ? ' · ' + dossiersCompte.size + ' dossier' + (dossiersCompte.size > 1 ? 's' : '')
        : '');
    sousTitre.appendChild(compteLisible);
    titre.insertAdjacentElement('afterend', sousTitre);
  }

  // ---------------------------------------------------------------- barre de commandes
  const iconeAction = (bouton, testid) => {
    const nom = testid.split('-').pop();
    if (['partager', 'telecharger', 'supprimer'].includes(nom)) bouton.dataset.icone = nom;
  };
  const barre = principal ? principal.querySelector(':scope > [data-barre-documents]') : null;
  const boutons = [...(principal || racine).querySelectorAll('button')];
  const parTexte = (texte) => boutons.find((b) => (b.textContent || '').trim().startsWith(texte));
  const parAria = (aria) => racine.querySelector(`button[aria-label="${aria}"]`);

  const nouveau = parTexte('Nouveau');
  const importer = parTexte('Importer');
  if (barre) {
    barre.setAttribute('data-testid', 'barre-commandes');
    // Contrat de la barre contextuelle (même classe que l'écran historique, `documents.js`) : sans
    // sélection, les actions de sélection ne sont pas affichées. La classe le dit au rendu.
    if (valeurs.noSel) barre.classList.add('sans-selection');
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
      // Repère de mécanisme : l'oracle « aucun bouton visible sans geste » lit cet attribut.
      bouton.setAttribute('data-action', testid);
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
  // Présentation MÉMORISÉE par dossier et par utilisateur (localStorage, try/catch) : la même personne
  // travaille en Liste dans un dossier et en Vignettes dans un autre. La clé porte le compte rendu par
  // le serveur (`data-utilisateur`) et le dossier courant.
  const dossierCourant = url.searchParams.get('dossier') || '';
  const clePresentation = (quoi) => 'ged:' + quoi + ':' + (document.body.dataset.utilisateur || '') + ':' + dossierCourant;
  const lireMemoire = (quoi) => {
    try {
      return localStorage.getItem(clePresentation(quoi));
    } catch {
      return null;
    }
  };
  const ecrireMemoire = (quoi, valeur) => {
    try {
      localStorage.setItem(clePresentation(quoi), valeur);
    } catch {
      // stockage refusé : la présentation reste celle de la session
    }
  };
  const affichageParam = url.searchParams.get('affichage');
  const affichageCourant = valeurs.isTuiles ? 'vignettes' : 'liste';
  if (affichageParam !== null) {
    ecrireMemoire('vue', affichageParam);
  } else {
    const memorise = lireMemoire('vue');
    if (memorise === 'liste' || memorise === 'vignettes') {
      if (memorise !== affichageCourant) naviguer({}, { affichage: memorise });
    }
  }
  affecter(liste, 'documents-vue-liste', () => {
    ecrireMemoire('vue', 'liste');
    naviguer({}, { affichage: 'liste' });
  });
  affecter(vignettes, 'documents-vue-vignettes', () => {
    ecrireMemoire('vue', 'vignettes');
    naviguer({}, { affichage: 'vignettes' });
  });
  if (liste) liste.setAttribute('aria-pressed', valeurs.isListe ? 'true' : 'false');
  if (vignettes) vignettes.setAttribute('aria-pressed', valeurs.isTuiles ? 'true' : 'false');
  // La taille ACTIVE est marquée par la classe `kg-chip--actif` du gabarit de la maquette (le style
  // « font-weight:600 » ne concerne que l'ancien écran) : sans les deux, aria-pressed restait faux.
  const tailleActive = (Array.isArray(valeurs.tailles) ? valeurs.tailles : [])
    .find((taille) => /font-weight:600|kg-chip--actif/.test(taille.style || ''));
  const tailleCourante = ((tailleActive && tailleActive.court) || 'M').toUpperCase();
  racine.setAttribute('data-taille', tailleCourante.toLowerCase());
  const tailleParam = url.searchParams.get('taille');
  if (tailleParam !== null) {
    ecrireMemoire('taille', tailleParam.toLowerCase());
  } else {
    const memorisee = lireMemoire('taille');
    if (memorisee !== null && ['s', 'm', 'l'].includes(memorisee) && memorisee !== tailleCourante.toLowerCase()) {
      naviguer({}, { taille: memorisee.toUpperCase() });
    }
  }
  for (const [court, testid] of [['S', 'documents-taille-s'], ['M', 'documents-taille-m'], ['L', 'documents-taille-l']]) {
    const bouton = boutons.find((b) => (b.textContent || '').trim() === court && b.getAttribute('aria-label'));
    affecter(bouton, testid, () => {
      ecrireMemoire('taille', court.toLowerCase());
      naviguer({}, { taille: court });
    });
    if (bouton) bouton.setAttribute('aria-pressed', court === tailleCourante ? 'true' : 'false');
  }
  const grille = principal ? principal.querySelector('.kg-tiles-grid') : null;
  // Cible du glisser-déposer de l'écran : même repère que l'ancienne liste
  // (`[data-liste-hote]`), le dépôt global reste donc utilisable sur Documents.
  const hoteListe = principal ? principal.querySelector('[role="grid"]') : null;
  if (hoteListe && !hoteListe.hasAttribute('data-liste-hote')) hoteListe.setAttribute('data-liste-hote', '');
  if (grille && valeurs.isTuiles) grille.setAttribute('data-vignettes', '');

  // ---------------------------------------------------------------- volet « Filtrer » / colonnes
  // Le bouton « Filtrer » renvoyait vers la recherche ; la maquette prévoit un VOLET de filtres
  // sur la liste. On y remet le choix des colonnes de la bibliothèque (mémorisé par navigateur),
  // perdu à la bascule. Les cellules rendues portent `data-colonne` pour que le volet agisse.
  const CLE_COLONNES = 'ged-colonnes-dossier';
  const appliquerColonneDossier = (visible) => {
    for (const cellule of racine.querySelectorAll('[data-colonne="dossier"]')) {
      if (visible) cellule.removeAttribute('hidden');
      else cellule.setAttribute('hidden', '');
    }
    const grille = racine.querySelector('[role="grid"]');
    if (grille) grille.classList.toggle('kg-liste--sans-dossier', !visible);
    try { localStorage.setItem(CLE_COLONNES, visible ? '1' : '0'); } catch { /* stockage refusé */ }
  };
  // La colonne « Dossier » est VISIBLE par défaut (ordre d'explorateur : dossier, icône, nom,
  // émetteur, date, type). Le choix de l'utilisateur est mémorisé, jamais imposé.
  let colonneDossierVisible = false;
  try { colonneDossierVisible = localStorage.getItem(CLE_COLONNES) === '1'; } catch { /* défaut visible */ }

  // Applique le choix memorise DES le chargement : sans cela la grille restait sur l'ancienne
  // regle et les colonnes etaient decalees tant que le volet Filtrer n'avait pas ete ouvert.
  appliquerColonneDossier(colonneDossierVisible);

  let panneauFiltres = null;
  const construireFiltres = () => {
    if (panneauFiltres !== null) return panneauFiltres;
    panneauFiltres = document.createElement('div');
    panneauFiltres.setAttribute('data-testid', 'documents-filtres');
    panneauFiltres.style.cssText = 'display:flex;align-items:center;gap:10px;flex-wrap:wrap;'
      + 'padding:8px 14px;border-bottom:1px solid #e0e0e0;background:#fafafa;font-size:13px';
    panneauFiltres.innerHTML = '<span style="color:#616161">Filtrer la liste</span>'
      + '<button type="button" class="k-btn" data-testid="action-colonnes" data-action="colonnes"'
      + ' style="border:1px solid #d1d1d1;background:#fff">Colonnes</button>'
      + '<div data-testid="menu-colonnes" hidden style="position:absolute;z-index:40;margin-top:34px;'
      + 'background:#fff;border:1px solid #e0e0e0;border-radius:4px;padding:8px 12px;'
      + 'box-shadow:0 4px 12px rgba(0,0,0,.12)">'
      + '<label style="display:flex;align-items:center;gap:8px;white-space:nowrap">'
      + '<input type="checkbox" data-testid="colonne-dossier">Dossier</label></div>';
    const declencheur = panneauFiltres.querySelector('[data-testid="action-colonnes"]');
    // Recherche plein texte du DOSSIER : le serveur filtre (`?q=`), la touche Entrée applique.
    // Sans ce champ, l'écran Documents du cadre unique ne savait pas chercher dans le dossier courant.
    // (Inséré APRÈS le innerHTML : un `+=` sur innerHTML aurait détruit l'élément déjà posé.)
    const champRecherche = document.createElement('input');
    champRecherche.type = 'search';
    champRecherche.setAttribute('data-testid', 'explorateur-recherche');
    champRecherche.setAttribute('aria-label', 'Rechercher dans ce dossier');
    champRecherche.placeholder = 'Rechercher dans ce dossier';
    champRecherche.value = url.searchParams.get('q') || '';
    champRecherche.style.cssText = 'font-size:13px;padding:4px 8px;border:1px solid #d1d1d1;border-radius:4px;min-width:220px';
    champRecherche.addEventListener('keydown', (evenement) => {
      if (evenement.key !== 'Enter') return;
      evenement.preventDefault();
      naviguer({}, { q: champRecherche.value.trim() || null, doc: null });
    });
    panneauFiltres.insertBefore(champRecherche, panneauFiltres.firstChild);
    const menu = panneauFiltres.querySelector('[data-testid="menu-colonnes"]');
    const caseDossier = panneauFiltres.querySelector('[data-testid="colonne-dossier"]');
    caseDossier.checked = colonneDossierVisible;
    // hidden seul ne suffit pas : un position:absolute du cadre neutralisait l'attribut et le menu
    // restait posé sur la barre (il interceptait les clics de « Filtrer »). On pilote aussi display.
    declencheur.addEventListener('click', () => {
      menu.hidden = !menu.hidden;
      menu.style.display = menu.hidden ? 'none' : 'block';
    });
    // Échap ferme aussi le menu des services : sans cela il restait ouvert au-dessus de la barre et
    // interceptait les clics des commandes voisines (Filtrer).
    document.addEventListener('keydown', (evenement) => {
      if (evenement.key !== 'Escape' || menu.hidden) return;
      menu.hidden = true;
      menu.style.display = 'none';
      declencheur.focus();
    });
    caseDossier.addEventListener('change', () => {
      colonneDossierVisible = caseDossier.checked;
      appliquerColonneDossier(colonneDossierVisible);
    });
    if (barre && barre.parentElement) barre.parentElement.insertBefore(panneauFiltres, barre.nextSibling);
    else racine.appendChild(panneauFiltres);
    appliquerColonneDossier(colonneDossierVisible);
    return panneauFiltres;
  };

  const filtrer = parAria('Filtrer');
  affecter(filtrer, 'documents-filtrer', () => {
    const premier = panneauFiltres === null;
    const panneau = construireFiltres();
    // Le panneau naît visible : le premier clic l'OUVRE. L'ancien code inversait l'état du panneau
    // fraîchement créé et le cachait aussitôt (parcours « volet de filtres » rouge).
    panneau.hidden = premier ? false : !panneau.hidden;
  });
  const info = parAria('Volet de détails');
  affecter(info, 'documents-info', () => naviguer({}, { details: url.searchParams.get('details') === '0' ? '1' : '0' }));
  const vueMemoisee = [...racine.querySelectorAll('span')].find((span) => (span.textContent || '').trim() === 'vue mémorisée pour ce dossier');
  if (vueMemoisee) vueMemoisee.classList.add('vue-memoisee');

  // Services conservés hors du gabarit : menu « … » à droite de la barre.
  if (barre) {
    const droite = barre.querySelector(':scope > span.kg-ml-auto') || barre;
    droite.classList.add('commandes-vue');
    const service = document.createElement('div');
    service.style.cssText = 'display:inline-flex;align-items:center;gap:2px;margin:0';
    service.innerHTML = '<button type="button" class="k-btn" aria-label="Autres commandes" title="Autres commandes" data-testid="documents-plus" data-action="menu-services" style="width:28px;padding:0;justify-content:center">⋯</button>'
      + '<div data-menu-services hidden style="display:none;position:absolute;right:16px;top:96px;background:#fff;border:1px solid #e0e0e0;border-radius:4px;padding:4px 0;z-index:20;font-size:13px">'
      + '<a href="/deposer" data-testid="documents-charger" style="display:block;padding:6px 14px;text-decoration:none;color:#242424">Charger un fichier…</a>'
      + '<button type="button" data-testid="documents-vues" data-action="vues" style="display:block;width:100%;text-align:left;border:0;background:transparent;padding:6px 14px">Vues enregistrées…</button>'
      + '<a href="/deposer" data-testid="documents-deposer" style="display:block;padding:6px 14px;text-decoration:none;color:#242424">Déposer dans À traiter…</a>'
      + '</div>';
    // Ordre du contrat : Filtrer, « … », (i). Le menu des services se place DONC avant le bouton (i),
    // qui reste au bord droit de la barre.
    if (info && info.parentElement === droite) droite.insertBefore(service, info);
    else droite.appendChild(service);
    const declencheur = service.querySelector('[data-testid="documents-plus"]');
    const menu = service.querySelector('[data-menu-services]');
    // hidden seul ne suffit pas : un position:absolute du cadre neutralisait l'attribut et le menu
    // restait posé sur la barre (il interceptait les clics de « Filtrer »). On pilote aussi display.
    declencheur.addEventListener('click', () => {
      menu.hidden = !menu.hidden;
      menu.style.display = menu.hidden ? 'none' : 'block';
    });
    // Échap ferme aussi le menu des services : sans cela il restait ouvert au-dessus de la barre et
    // interceptait les clics des commandes voisines (Filtrer).
    document.addEventListener('keydown', (evenement) => {
      if (evenement.key !== 'Escape' || menu.hidden) return;
      menu.hidden = true;
      menu.style.display = 'none';
      declencheur.focus();
    });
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
      // Vues réellement enregistrées du fonds : `extra` (marqueur du cadre) ou `meta` (lot
      // v5-e2e-documents), selon le conteneur qui les a posées ; les deux portent la même liste.
      const listeVues = Array.isArray(extra.vues) ? extra.vues : (Array.isArray(meta.vues) ? meta.vues : []);
      for (const v of listeVues) {
        const id = Number(v && v.id);
        const nom = String((v && v.nom) || '').trim();
        if (id < 1 || nom === '') continue;
        lien('/documents?vue=' + id, nom);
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
  // Barre de modification en masse : visible seulement avec une sélection, elle annonce le nombre de
  // documents visés AVANT d'appliquer et reporte la sélection dans le formulaire (documents[]).
  const majMasse = (total) => {
    const barreMasse = document.querySelector('[data-testid="barre-masse"]');
    if (!barreMasse) return;
    barreMasse.hidden = total === 0;
    const formulaire = barreMasse.querySelector('form');
    const action = barreMasse.querySelector('[data-masse-action]');
    const hote = barreMasse.querySelector('[data-masse-documents]');
    const confirmation = barreMasse.querySelector('[data-masse-confirmation]');
    if (!formulaire || !action || !hote || !confirmation) return;
    hote.textContent = '';
    for (const id of selection) {
      if (!id) continue;
      const champ = document.createElement('input');
      champ.type = 'hidden';
      champ.name = 'documents[]';
      champ.value = String(id);
      hote.appendChild(champ);
    }
    for (const champ of barreMasse.querySelectorAll('[data-masse-champ]')) {
      champ.hidden = !champ.getAttribute('data-masse-champ').split(' ').includes(action.value);
    }
    // « Tout le résultat filtré » vise TOUS les documents du filtre courant, pas seulement la page :
    // le serveur recompte depuis les filtres reportés ci-dessous (dossier, vue, type, émetteur…).
    const toutResultat = barreMasse.querySelector('[data-masse-tout-resultat]');
    const filtres = barreMasse.querySelector('[data-masse-filtres]');
    if (filtres && !filtres.hasChildNodes()) {
      for (const cle of ['vue', 'dossier', 'type', 'emetteur', 'de', 'a', 'etiquette', 'champ_cle', 'champ_op', 'champ_valeur']) {
        const valeur = url.searchParams.get(cle);
        if (!valeur) continue;
        const champ = document.createElement('input');
        champ.type = 'hidden';
        champ.name = cle;
        champ.value = valeur;
        filtres.appendChild(champ);
      }
    }
    if (toutResultat && !toutResultat.dataset.masseBranche) {
      toutResultat.dataset.masseBranche = '1';
      toutResultat.addEventListener('change', () => majMasse([...selection].filter(Boolean).length));
    }
    const nombre = toutResultat && toutResultat.checked ? Number(extra.total || total) : total;
    const libelle = (action.selectedOptions[0]?.textContent || 'cette action').trim();
    confirmation.textContent = nombre > 0
      ? 'Confirmer : appliquer « ' + libelle + ' » à ' + nombre + ' document' + (nombre > 1 ? 's' : '') + '.'
      : 'Sélectionnez des documents, puis une action : le nombre sera annoncé avant d’appliquer.';
    if (!action.dataset.masseBranche) {
      action.dataset.masseBranche = '1';
      action.addEventListener('change', () => majMasse([...selection].filter(Boolean).length));
    }
  };
  const afficherSelection = () => {
    const total = [...selection].filter(Boolean).length;
    majMasse(total);
    // Les actions qui touchent la SÉLECTION n'apparaissent qu'avec une sélection (façon SharePoint).
    const commandesLot = document.querySelector('[data-testid="commandes-lot"]');
    if (commandesLot) commandesLot.hidden = total === 0;
    // La barre reste CONTEXTUELLE aussi sans rechargement : la classe suit la sélection vivante.
    if (barre) barre.classList.toggle('sans-selection', total === 0);
    if (total === 0) {
      if (barreSelection && barreSelection.dataset.client === '1') barreSelection.remove();
      barreSelection = null;
      annulerSelection = null;
      return;
    }
    if (!barreSelection) {
      barreSelection = document.createElement('div');
      barreSelection.dataset.client = '1';
      // Deux rangées au plus à 1280 px : compteur + formulaire de masse sur la première, les sept
      // actions de la sélection + « Annuler » sur la seconde. Sans cette compacité, la barre montait à
      // 110 px (trois rangées), mesuré par `explorateur.spec.ts`.
      barreSelection.style.cssText = 'display:flex;flex-wrap:wrap;align-items:center;gap:4px 6px;padding:6px 10px;border-bottom:1px solid #e0e0e0;background:#ebf3fc';
      if (barre && barre.parentElement) barre.parentElement.insertBefore(barreSelection, barre.nextSibling);
      else racine.appendChild(barreSelection);
    }
    barreSelection.setAttribute('data-testid', 'barre-selection');
    barreSelection.setAttribute('data-actions-selection', '');
    barreSelection.innerHTML = '';
    const compte = document.createElement('span');
    compte.setAttribute('data-testid', 'documents-selection');
    compte.style.cssText = 'font-weight:600;font-size:12px;color:#115ea3;padding:0 6px';
    compte.textContent = total + ' document' + (total > 1 ? 's' : '') + ' sélectionné' + (total > 1 ? 's' : '');
    barreSelection.appendChild(compte);
    const confirmation = document.createElement('span');
    confirmation.setAttribute('data-testid', 'masse-confirmation');
    confirmation.style.cssText = 'font-weight:600;font-size:12px;padding:0 6px';
    confirmation.textContent = total + ' document' + (total > 1 ? 's' : '');
    barreSelection.appendChild(confirmation);

    const formulaireMasse = document.createElement('form');
    formulaireMasse.method = 'post';
    formulaireMasse.action = '/bibliotheque/masse';
    formulaireMasse.setAttribute('data-testid', 'barre-masse');
    formulaireMasse.style.cssText = 'display:flex;flex-wrap:wrap;gap:4px;align-items:center;margin:0';
    const csrfMasse = document.querySelector('meta[name="ged-csrf"]');
    const jetonMasse = document.createElement('input');
    jetonMasse.type = 'hidden';
    jetonMasse.name = 'csrf';
    jetonMasse.value = csrfMasse ? (csrfMasse.getAttribute('content') || '') : '';
    formulaireMasse.appendChild(jetonMasse);
    const libellesMasse = { type: 'Changer le type', emetteur: 'Changer l’émetteur', dossier: 'Déplacer vers un dossier', etiquettes_ajouter: 'Ajouter des étiquettes', etiquettes_retirer: 'Retirer des étiquettes' };
    const nommerMasse = () => {
      confirmation.textContent = total + ' document' + (total > 1 ? 's' : '') + ' · ' + (libellesMasse[actionMasse.value] || actionMasse.value);
    };
    const actionMasse = document.createElement('select');
    actionMasse.name = 'action';
    actionMasse.setAttribute('data-testid', 'masse-action');
    actionMasse.className = 'kg-h-28px kg-border-1px-solid-var-kg-border-strong kg-r-4px';
    actionMasse.style.maxWidth = '150px';
    for (const [valeur, libelle] of [['type', 'Changer le type'], ['emetteur', 'Changer l’émetteur'], ['dossier', 'Déplacer vers un dossier'], ['etiquettes_ajouter', 'Ajouter des étiquettes'], ['etiquettes_retirer', 'Retirer des étiquettes']]) {
      const option = document.createElement('option');
      option.value = valeur;
      option.textContent = libelle;
      actionMasse.appendChild(option);
    }
    actionMasse.addEventListener('change', nommerMasse);
    nommerMasse();
    const typeMasse = document.createElement('select');
    typeMasse.name = 'masse_type';
    typeMasse.setAttribute('data-testid', 'masse-type');
    typeMasse.className = 'kg-h-28px kg-border-1px-solid-var-kg-border-strong kg-r-4px';
    typeMasse.style.maxWidth = '170px';
    for (const type of (Array.isArray(meta.types) ? meta.types : [])) {
      const option = document.createElement('option');
      option.value = type;
      option.textContent = type;
      typeMasse.appendChild(option);
    }
    const appliquerMasse = document.createElement('button');
    appliquerMasse.type = 'submit';
    appliquerMasse.className = 'k-btn k-pri kg-h-28px';
    appliquerMasse.setAttribute('data-testid', 'action-appliquer-masse');
    appliquerMasse.textContent = 'Appliquer';
    const champMasse = (nom, testid, placeholder) => {
      const champ = document.createElement('input');
      champ.name = nom;
      champ.setAttribute('data-testid', testid);
      champ.placeholder = placeholder;
      champ.className = 'kg-h-28px kg-border-1px-solid-var-kg-border-strong kg-r-4px kg-p-0-6px';
      champ.hidden = true;
      formulaireMasse.appendChild(champ);
      return champ;
    };
    const etiquettesMasse = champMasse('masse_etiquettes', 'masse-etiquettes', 'Étiquettes (séparées par des virgules)');
    const emetteurMasse = champMasse('masse_emetteur', 'masse-emetteur', 'Émetteur');
    const dossierMasse = champMasse('masse_dossier', 'masse-dossier', 'Année/Type/Émetteur');
    const toutResultat = document.createElement('input');
    toutResultat.type = 'checkbox';
    toutResultat.name = 'tout_resultat';
    toutResultat.value = '1';
    toutResultat.setAttribute('data-testid', 'coche-tout-resultat');
    const libelleTout = document.createElement('label');
    libelleTout.className = 'kg-fs-12px kg-d-flex kg-gap-4px kg-items-center';
    libelleTout.append(toutResultat, document.createTextNode('Tout le résultat filtré'));
    formulaireMasse.append(actionMasse, typeMasse, etiquettesMasse, emetteurMasse, dossierMasse, libelleTout, appliquerMasse);
    const montrerMasse = () => {
      const action = actionMasse.value;
      typeMasse.hidden = action !== 'type';
      etiquettesMasse.hidden = !action.startsWith('etiquettes');
      emetteurMasse.hidden = action !== 'emetteur';
      dossierMasse.hidden = action !== 'dossier';
    };
    actionMasse.addEventListener('change', montrerMasse);
    montrerMasse();
    formulaireMasse.addEventListener('submit', () => {
      for (const ancien of [...formulaireMasse.querySelectorAll('input[name="documents[]"]')]) ancien.remove();
      if (toutResultat.checked) {
        const filtres = new URLSearchParams(window.location.search);
        for (const [nom, valeur] of filtres) {
          if (['page', 'sel', 'doc', 'masse', 'details', 'tab'].includes(nom) || valeur === '') continue;
          const cache = document.createElement('input');
          cache.type = 'hidden';
          cache.name = nom;
          cache.value = valeur;
          formulaireMasse.appendChild(cache);
        }
        return;
      }
      for (const id of selection) {
        if (!id) continue;
        const champ = document.createElement('input');
        champ.type = 'hidden';
        champ.name = 'documents[]';
        champ.value = String(id);
        formulaireMasse.appendChild(champ);
      }
    });
    barreSelection.appendChild(formulaireMasse);
    for (const [label, testid] of [['Ouvrir', 'documents-ouvrir'], ['Partager', 'documents-partager'], ['Télécharger', 'documents-telecharger'], ['Déplacer', 'documents-deplacer'], ['Classer', 'documents-classer'], ['Renommer', 'documents-renommer'], ['Corbeille', 'documents-supprimer']]) {
      const bouton = document.createElement('button');
      bouton.type = 'button';
      bouton.className = 'k-btn';
      // Libellés courts et boutons compacts : la barre de sélection tient en DEUX rangées à 1280 px.
      // « Déplacer vers… » et « Mettre à la corbeille » allongeaient la rangée jusqu'à une troisième.
      bouton.classList.add('kg-btn--sm');
      iconeAction(bouton, testid);
      bouton.textContent = label;
      bouton.setAttribute('data-testid', testid);
      // Renommer ne s'applique qu'à UNE pièce : le refus est visible (bouton désactivé), jamais muet.
      if (testid === 'documents-renommer' && total !== 1) bouton.disabled = true;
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
    annulerSelection.style.cssText = 'margin-left:auto;border:1px solid #0f6cbd;color:#0f6cbd;height:28px;padding:0 8px;font-size:12px';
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
  const enteteGrille = principal ? (principal.querySelector('[role="grid"] > .kg-liste-entete') || principal.querySelector('.kg-liste-entete')) : null;
  if (enteteGrille) {
    enteteGrille.setAttribute('data-testid', 'liste-documents');
    const grilleListe = enteteGrille.parentElement;
    if (grilleListe) {
      grilleListe.setAttribute('data-testid', 'explorateur-liste');
      grilleListe.setAttribute('data-liste-hote', '');
    }
    // Repères de colonnes (l'ancien tableau `th data-colonne` devient une grille) et colonne
    // « Dossier » optionnelle, masquée par défaut comme dans la bibliothèque SharePoint.
    const entetes = [...enteteGrille.querySelectorAll(':scope > span')];
    const colonnes = ['', 'dossier', '', 'titre', 'emetteur', 'date', 'type', 'montant', 'statut', ''];
    entetes.forEach((span, i) => {
      if (colonnes[i]) span.setAttribute('data-colonne', colonnes[i]);
    });
    if (entetes.length > 0 && !enteteGrille.querySelector('[data-colonne="dossier"]')) {
      const dossierEntete = document.createElement('span');
      dossierEntete.setAttribute('data-colonne', 'dossier');
      dossierEntete.setAttribute('hidden', '');
      dossierEntete.textContent = 'Dossier';
      entetes[entetes.length - 1].insertAdjacentElement('beforebegin', dossierEntete);
    }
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
  // Retour depuis le cache navigateur (bfcache) : le DOM restauré peut montrer des cases cochées et
  // une sélection qui n'existent plus côté serveur. La sélection est un état VOLATIL : on la vide.
  window.addEventListener('pageshow', (evenement) => {
    if (!evenement.persisted) {
      return;
    }
    selection.clear();
    for (const ccase of cases) {
      ccase.checked = false;
    }
    const tout = racine.querySelector('[data-selection-tout]');
    if (tout) {
      tout.checked = false;
    }
    if (typeof afficherSelection === 'function') {
      afficherSelection();
    }
  });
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
  // Repères historiques conservés (ligne-<id>, menu-ligne-<id>, ligne-<id>-action) : la vue
  // détaillée n'a pas retiré la grammaire SharePoint de la liste, elle l'a recomposée.
  // Lot v5-edition-poste : « Ouvrir dans Word/Excel/PowerPoint » depuis le menu de ligne. Le lien
  // kdocs:// n'est JAMAIS offert à vide : sans appareil appairé, ou si l'agent ne répond pas, une
  // offre d'installation nommée remplace le lien mort.
  const offrirAgent = (edition, cause) => {
    let zone = document.querySelector('[data-testid="agent-poste-absent"]');
    if (!zone) {
      zone = document.createElement('div');
      zone.setAttribute('data-testid', 'agent-poste-absent');
      zone.setAttribute('role', 'alert');
      zone.className = 'alert alert-info d-flex flex-wrap align-items-center gap-2';
      (document.querySelector('main') || racine).prepend(zone);
    }
    zone.replaceChildren();
    const texte = document.createElement('span');
    texte.textContent = cause === 'muet'
      ? 'L’agent K-Docs ne répond pas sur ce poste. Vérifiez qu’il est démarré, ou réinstallez-le.'
      : 'L’agent K-Docs n’est pas installé ou appairé sur ce compte : ouvrez « Réglages › Appareils reliés ».';
    const lien = document.createElement('a');
    lien.className = 'btn btn-sm btn-primary ms-auto';
    lien.href = '/reglages/appareils';
    lien.dataset.testid = 'agent-poste-installer';
    lien.textContent = 'Installer l’agent';
    zone.append(texte, lien);
    return zone;
  };
  const ouvrirSurPoste = (edition) => {
    let parti = false;
    const marquer = () => { parti = true; };
    window.addEventListener('blur', marquer, { once: true });
    document.addEventListener('visibilitychange', () => { if (document.hidden) parti = true; }, { once: true });
    // Windows remet le lien à l'agent ; la page reste affichée si l'agent est absent.
    window.location.assign(edition.lien);
    window.setTimeout(() => { if (!parti && !document.hidden) offrirAgent(edition, 'muet'); }, 1800);
  };
  const actionsLigne = (id) => {
    const actions = [];
    const edition = extra.editions && extra.editions[id] ? extra.editions[id] : null;
    if (edition && edition.lien) {
      // Repère du lot d'édition (`documents-ouvrir-poste`, un seul bouton par écran) : les parcours
      // d'édition le cliquent tel quel ; les autres actions suivent la grammaire par ligne de v2.
      actions.push([edition.libelle || 'Ouvrir dans Word', 'documents-ouvrir-poste', () => {
        if (extra.agent_appaire === true) {
          ouvrirSurPoste(edition);
        } else {
          offrirAgent(edition);
        }
      }]);
    }
    actions.push(
      ['Ouvrir', `ligne-${id}-ouvrir`, () => { window.location.assign('/documents/' + id); }],
      ['Télécharger', `ligne-${id}-telecharger`, () => { window.location.assign('/documents/' + id + '/fichier'); }],
      ['Partager', `ligne-${id}-partager`, () => { window.location.assign('/documents/' + id + '#partages'); }],
      ['Historique des versions', `ligne-${id}-historique`, () => { window.location.assign('/documents/' + id + '?onglet=Versions'); }],
      ['Déplacer', `ligne-${id}-deplacer`, () => { window.location.assign('/documents/' + id + '?deplacer=1'); }],
      ['Renommer', `ligne-${id}-renommer`, () => { window.location.assign('/documents/' + id + '?renommer=1'); }],
      ['Mettre à la corbeille', `ligne-${id}-supprimer`, () => { window.location.assign('/documents/' + id + '?corbeille=1'); }],
    );
    return actions;
  };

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
    ligne.setAttribute('data-testid', 'ligne-' + id);
    ligne.setAttribute('aria-selected', id === docId ? 'true' : 'false');
    const cellules = [...ligne.children];
    const marques = { 3: 'titre', 4: 'emetteur', 5: 'date', 6: 'type', 7: 'montant', 8: 'statut' };
    for (const [index, colonne] of Object.entries(marques)) {
      if (cellules[index]) cellules[index].setAttribute('data-colonne', colonne);
    }
    const cellNom = cellules[3] || null;
    if (cellNom) {
      // Le repère historique du document reste sur la cellule du nom ; la ligne garde `ligne-<id>`.
      cellNom.setAttribute('data-testid', 'explorateur-document-' + id);
      const lien = document.createElement('a');
      lien.href = '/documents/' + id;
      lien.style.cssText = 'display:flex;flex-direction:column;min-width:0;color:inherit;text-decoration:none';
      lien.append(...cellNom.children);
      lien.addEventListener('click', (evenement) => {
        evenement.preventDefault();
        evenement.stopPropagation();
        naviguer({}, { doc: id, details: '1' });
      });
      cellNom.appendChild(lien);
    }

    ligne.addEventListener('click', (evenement) => {
      if (evenement.target.closest('input,button,a')) return;
      naviguer({}, { doc: id, details: '1' });
    });

    // Ouverture informative (F13) : lue d'une variable CSS technique, jamais d'une clé du contrat.
    let ouverture = null;
    try { ouverture = JSON.parse(ligne.dataset.gedOuvert || ''); } catch { ouverture = null; }
    if (ouverture && cellNom) {
      const badge = document.createElement('span');
      badge.setAttribute('data-testid', 'ouvert-' + id);
      badge.style.cssText = 'font-size:11px;color:#616161;margin-top:2px';
      const quand = /^\d{4}-\d{2}-\d{2}[ T](\d{2}):(\d{2})/.exec(String(ouverture.depuis || ''));
      badge.textContent = (ouverture.abandonnee ? 'Peut-être abandonné — ' : '')
        + 'Ouvert par ' + String(ouverture.auteur || '') + ' sur ' + String(ouverture.poste || '')
        + (quand ? ' depuis ' + quand[1] + ':' + quand[2] : '');
      cellNom.appendChild(badge);
    }

    const menuBouton = ligne.querySelector('button[aria-label="Plus d\'actions"]');
    if (menuBouton) {
      menuBouton.setAttribute('data-testid', 'menu-ligne-' + id);
      menuBouton.setAttribute('data-action', 'menu-ligne');
      // Ancien repère conservé pour les lecteurs d'écran et les parcours existants. Il doit être
      // PORTÉ PAR UN ÉLÉMENT VISIBLE : le parcours d'édition clique `documents-menu-<id>` ; un
      // span hidden ne peut pas recevoir le clic. Le clic sur le span remonte au bouton, qui ouvre
      // le même menu (aucun geste dupliqué).
      const ancien = document.createElement('span');
      ancien.setAttribute('data-testid', 'documents-menu-' + id);
      ancien.dataset.icone = 'plus';
      menuBouton.removeAttribute('data-icone');
      while (menuBouton.firstChild) ancien.appendChild(menuBouton.firstChild);
      menuBouton.appendChild(ancien);
      menuBouton.addEventListener('click', (evenement) => {
        evenement.stopPropagation();
        document.querySelectorAll('[data-menu-ligne-ouvert]').forEach((n) => n.remove());
        const menu = document.createElement('div');
        menu.setAttribute('data-menu-ligne-ouvert', '');
        menu.setAttribute('role', 'menu');
        for (const [label, testid, action] of actionsLigne(id)) {
          const bouton = document.createElement('button');
          bouton.type = 'button';
          bouton.textContent = label;
          bouton.setAttribute('data-testid', testid);
          bouton.setAttribute('data-action', 'ligne-action');
          iconeAction(bouton, testid);
          bouton.addEventListener('click', () => { menu.remove(); action(); });
          menu.appendChild(bouton);
        }
        document.body.appendChild(menu);
        const rect = menuBouton.getBoundingClientRect();
        const bas = window.innerHeight - (window.matchMedia('(max-width: 900px)').matches ? 64 : 8);
        menu.style.left = Math.max(8, rect.right - menu.offsetWidth) + 'px';
        menu.style.top = Math.max(8, Math.min(rect.bottom + 4, bas - menu.offsetHeight)) + 'px';
        setTimeout(() => document.addEventListener('click', () => menu.remove(), { once: true }), 0);
        // Échap ferme le menu (attendu au clavier, comme tout menu contextuel).
        document.addEventListener('keydown', function fermerAuClavier(evenement) {
          if (evenement.key !== 'Escape') return;
          document.removeEventListener('keydown', fermerAuClavier);
          menu.remove();
        });
      });
    }
  }
  appliquerColonneDossier(colonneDossierVisible);

  // Lignes de DOSSIERS : les sous-dossiers du dossier courant sont des LIGNES de la liste, comme dans
  // l'Explorateur/SharePoint (nom cliquable avec title complet, colonne Date PRÉSENTE et VIDE : aucune
  // date n'est inventée). Elles précèdent les pièces et se déduisent de l'arbre déjà chargé.
  const grilleDossiers = racine.querySelector('[role="grid"]');
  const arbreDossiers = racine.querySelector('[role="tree"]');
  const dossierCourantLignes = url.searchParams.get('dossier') || '';
  if (grilleDossiers && arbreDossiers) {
    const prefixeLignes = dossierCourantLignes === '' ? '' : dossierCourantLignes + '/';
    const dossiersVus = new Set();
    // Ordre de l'arbre respecté : les lignes sont insérées en tête de liste, avant la première pièce.
    const fragmentDossiers = document.createDocumentFragment();
    const ancreDossiers = grilleDossiers.children[1] || null;
    for (const noeud of arbreDossiers.querySelectorAll('[role="treeitem"]')) {
      const chemin = noeud.getAttribute('data-chemin') || '';
      if (chemin === '' || chemin === dossierCourantLignes || !chemin.startsWith(prefixeLignes)) continue;
      const reste = chemin.slice(prefixeLignes.length);
      if (reste === '' || reste.includes('/') || dossiersVus.has(chemin)) continue;
      dossiersVus.add(chemin);
      // Libellé LISIBLE fourni par le serveur (`data-libelle`) : le texte du nœud contient aussi le
      // chevron et le compteur (« E2E_Dossier_Bibliotheque0 »), jamais utilisables comme nom.
      const libelle = noeud.getAttribute('data-libelle') || chemin.slice(prefixeLignes.length);
      const ligneDossier = document.createElement('div');
      ligneDossier.className = 'kg-row kg-cols-documents ligne-dossier';
      ligneDossier.setAttribute('data-chemin', chemin);
      ligneDossier.style.cssText += ';display:grid;align-items:center;min-height:44px;padding:0 14px;'
        + 'border-bottom:1px solid #f0f0f0;cursor:pointer';
      const lienDossier = document.createElement('a');
      lienDossier.className = 'nom-lien';
      lienDossier.href = '/documents?dossier=' + encodeURIComponent(chemin);
      lienDossier.title = libelle;
      lienDossier.textContent = libelle;
      const ouvrirDossier = (evenement) => {
        evenement.preventDefault();
        evenement.stopPropagation();
        naviguer({}, { dossier: chemin, doc: null, sel: null, q: null });
      };
      lienDossier.addEventListener('click', ouvrirDossier);
      const dossierParent = document.createElement('span');
      dossierParent.setAttribute('data-colonne', 'dossier');
      dossierParent.className = 'kg-fs-12px kg-c-var-kg-text-2 kg-ws-nowrap kg-overflow-hidden kg-ellipsis-ellipsis';
      dossierParent.textContent = dossierCourantLignes === '' ? '—' : dossierCourantLignes;
      // La colonne « Dossier » a pu être repliée AVANT l'ajout de ces lignes : même état que l'en-tête,
      // sinon la ligne de dossier garde une cellule de trop et tout se décale d'une colonne.
      if (racine.querySelector('[role="grid"]')?.classList.contains('kg-liste--sans-dossier')) dossierParent.hidden = true;
      const nomDossier = document.createElement('span');
      nomDossier.setAttribute('data-colonne', 'titre');
      nomDossier.append(lienDossier);
      const dateDossier = document.createElement('span');
      dateDossier.setAttribute('data-colonne', 'date');
      // Vraie icône de dossier (tracé SVG), pas un emoji : selon la police du poste, « 📁 »
      // s'affichait en carré vide. Même famille visuelle que l'arbre de la bibliothèque.
      const iconeDossier = document.createElement('span');
      iconeDossier.className = 'kg-icone-dossier';
      iconeDossier.innerHTML = '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" '
        + 'stroke="currentColor" stroke-width="1.3" aria-hidden="true">'
        + '<path d="M1.5 4h4.5l1.5 1.5h7v7.5h-13z"/></svg>';
      iconeDossier.setAttribute('aria-hidden', 'true');
      iconeDossier.setAttribute('data-testid', 'icone-dossier');
      const emetteurDossier = document.createElement('span');
      const typeDossier = document.createElement('span');
      typeDossier.className = 'kg-fs-12px kg-c-var-kg-text-2';
      typeDossier.textContent = 'Dossier';
      // Même ordre que l'en-tête : dossier, icône, nom, émetteur, date, type, montant, statut, menu.
      ligneDossier.append(document.createElement('span'), dossierParent, iconeDossier, nomDossier,
        emetteurDossier, dateDossier, typeDossier, document.createElement('span'),
        document.createElement('span'), document.createElement('span'));
      ligneDossier.addEventListener('click', ouvrirDossier);
      fragmentDossiers.appendChild(ligneDossier);
    }
    if (fragmentDossiers.childElementCount > 0) {
      grilleDossiers.insertBefore(fragmentDossiers, ancreDossiers);
    }
  }

  // Tuiles de DOSSIERS (mode Vignettes, 11.12) : mêmes sous-dossiers que les lignes de la Liste, en tête de
  // la grille. Sans elles, un dossier qui ne contient que des sous-dossiers paraissait vide en Vignettes.
  const grilleTuiles = racine.querySelector('.kg-tiles-grid');
  if (grilleTuiles && arbreDossiers) {
    const prefixeTuiles = dossierCourantLignes === '' ? '' : dossierCourantLignes + '/';
    const vus = new Set();
    const fragmentTuiles = document.createDocumentFragment();
    for (const noeud of arbreDossiers.querySelectorAll('[role="treeitem"]')) {
      const chemin = noeud.getAttribute('data-chemin') || '';
      if (chemin === '' || chemin === dossierCourantLignes || !chemin.startsWith(prefixeTuiles)) continue;
      const reste = chemin.slice(prefixeTuiles.length);
      if (reste === '' || reste.includes('/') || vus.has(chemin)) continue;
      vus.add(chemin);
      const libelle = noeud.getAttribute('data-libelle') || reste;
      const compte = Number.parseInt((noeud.lastElementChild && noeud.lastElementChild.textContent) || '', 10);
      const tuile = document.createElement('a');
      tuile.className = 'kg-tile tuile-dossier';
      tuile.href = '/documents?dossier=' + encodeURIComponent(chemin);
      tuile.title = libelle;
      tuile.setAttribute('data-chemin', chemin);
      tuile.setAttribute('data-testid', 'tuile-dossier-' + chemin.replace(/\//g, '-'));
      tuile.innerHTML = '<svg width="56" height="56" viewBox="0 0 16 16" aria-hidden="true"><path d="M1.5 3.5h4.5l1.5 1.5h7v8h-13z" fill="#ffc83d" stroke="#e0a800"/></svg>';
      const nom = document.createElement('span');
      nom.className = 'tuile-dossier-nom';
      nom.textContent = libelle;
      const detail = document.createElement('span');
      detail.className = 'tuile-dossier-compte';
      detail.textContent = Number.isFinite(compte) ? `${compte} document${compte > 1 ? 's' : ''}` : 'Dossier';
      tuile.append(nom, detail);
      tuile.addEventListener('click', (evenement) => {
        evenement.preventDefault();
        naviguer({}, { dossier: chemin, doc: null, sel: null, q: null });
      });
      fragmentTuiles.appendChild(tuile);
    }
    if (fragmentTuiles.childElementCount > 0) grilleTuiles.insertBefore(fragmentTuiles, grilleTuiles.firstChild);
  }

  const vide = racine.querySelector('[role="grid"]');
  const rechercheActive = Boolean(url.searchParams.get('q')?.trim());
  if (vide && lignes.length === 0 && (rechercheActive || !vide.querySelector('.ligne-dossier'))) {
    const message = document.createElement('div');
    message.setAttribute('data-testid', 'explorateur-vide');
    message.className = 'kg-c-var-kg-text-2';
    message.textContent = rechercheActive
      ? 'Aucun document ne correspond à cette recherche.'
      : 'Ce dossier ne contient aucun document.';
    vide.insertBefore(message, vide.querySelector('.ligne-dossier'));
  }

  // ---------------------------------------------------------------- arbre
  const arbre = racine.querySelector('[role="tree"]');
  if (arbre) {
    arbre.setAttribute('data-testid', 'explorateur-arbre');
    // Repères communs de l'arbre (R12/R13, mesures de premier affichage) : le gabarit de la maquette
    // utilise `div[role=treeitem]`, l'ancien écran `fluent-tree-item` ; les deux exposent le même
    // contrat `data-arbre` / `data-chemin` pour que les outils mesurent le même contenu.
    arbre.setAttribute('data-arbre', '');
    const noeuds = [...arbre.querySelectorAll('[role="treeitem"]')];
    for (const noeud of noeuds) {
      const chemin = noeud.dataset.chemin || '';
      noeud.setAttribute('data-id', chemin);
      noeud.setAttribute('data-chemin', chemin);
      // Dossier « Accès réservé » : le compte du service ne peut pas le lire. Il reste visible et
      // nommé, mais aucun clic ni clavier ne l'ouvre (la route refuse aussi, en dernier ressort).
      if (noeud.hasAttribute('data-verrouille')) {
        noeud.setAttribute('aria-disabled', 'true');
        continue;
      }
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
  if (poignees[1]) poignees[1].setAttribute('data-testid', 'poignee-details');

  // Lot v5-documents-arbre : la première poignée règle la largeur du volet Bibliothèque
  // (colonne propre à Documents), jamais celle du rail commun. La largeur est mémorisée
  // par compte dans la même clé que l'écran historique.
  const voletDossiers = racine.querySelector('[data-rail-biblio]');
  const priseDossiers = poignees[0];
  if (voletDossiers && priseDossiers) {
    priseDossiers.setAttribute('data-testid', 'poignee-arbre');
    priseDossiers.setAttribute('role', 'separator');
    priseDossiers.setAttribute('aria-orientation', 'vertical');
    priseDossiers.setAttribute('aria-label', 'Largeur du volet des dossiers');
    priseDossiers.setAttribute('aria-valuemin', '200');
    priseDossiers.setAttribute('aria-valuemax', '560');
    priseDossiers.tabIndex = 0;
    const cle = `ged-largeurs:${document.body?.getAttribute('data-utilisateur') || 'anonyme'}:documents`;
    const lire = () => { try { return JSON.parse(localStorage.getItem(cle) || '{}') || {}; } catch { return {}; } };
    const ecrire = (largeurs) => { try { localStorage.setItem(cle, JSON.stringify(largeurs)); } catch { /* stockage refusé : la largeur reste celle de la session */ } };
    const appliquer = (px) => {
      const valeur = Math.max(200, Math.min(560, Math.round(px)));
      voletDossiers.style.width = `${valeur}px`;
      priseDossiers.setAttribute('aria-valuenow', String(valeur));
      return valeur;
    };
    // Largeur par DÉFAUT du volet Bibliothèque : 228 px (contrat de l'écran Documents). Le
    // double-clic sur la poignée y revient, comme sur la poignée des détails.
    const LARGEUR_DEFAUT = 228;
    const memo = lire();
    appliquer(Number(memo.arbre) >= 200 ? Number(memo.arbre) : LARGEUR_DEFAUT);
    priseDossiers.addEventListener('dblclick', () => {
      ecrire({ ...lire(), arbre: appliquer(LARGEUR_DEFAUT) });
    });
    let depart = null;
    priseDossiers.addEventListener('pointerdown', (e) => {
      depart = { x: e.clientX, largeur: voletDossiers.getBoundingClientRect().width };
      priseDossiers.setPointerCapture(e.pointerId);
      e.preventDefault();
    });
    priseDossiers.addEventListener('pointermove', (e) => {
      if (depart) appliquer(depart.largeur + (e.clientX - depart.x));
    });
    const terminer = () => {
      if (!depart) return;
      ecrire({ ...lire(), arbre: Number(priseDossiers.getAttribute('aria-valuenow')) });
      depart = null;
    };
    priseDossiers.addEventListener('pointerup', terminer);
    priseDossiers.addEventListener('pointercancel', terminer);
    priseDossiers.addEventListener('keydown', (e) => {
      if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return;
      e.preventDefault();
      const largeur = Number(priseDossiers.getAttribute('aria-valuenow'));
      const valeur = e.key === 'Home' ? 200 : e.key === 'End' ? 560
        : largeur + (e.key === 'ArrowRight' ? 16 : -16);
      ecrire({ ...lire(), arbre: appliquer(valeur) });
    });
  }

  // Seconde poignée : largeur du volet de détails (à droite). Mêmes bornes, même
  // mémorisation par compte, même clavier ; le glissement inverse le sens.
  const voletDetails = racine.querySelector('aside[aria-label="Détails"]');
  const priseDetails = poignees[1];
  if (voletDetails && priseDetails && voletDetails !== voletDossiers) {
    priseDetails.setAttribute('data-testid', 'poignee-details');
    priseDetails.setAttribute('role', 'separator');
    priseDetails.setAttribute('aria-orientation', 'vertical');
    priseDetails.setAttribute('aria-label', 'Largeur du volet de détails');
    priseDetails.setAttribute('aria-valuemin', '280');
    priseDetails.setAttribute('aria-valuemax', '560');
    priseDetails.tabIndex = 0;
    const cle = `ged-largeurs:${document.body?.getAttribute('data-utilisateur') || 'anonyme'}:documents`;
    const lire = () => { try { return JSON.parse(localStorage.getItem(cle) || '{}') || {}; } catch { return {}; } };
    const ecrire = (largeurs) => { try { localStorage.setItem(cle, JSON.stringify(largeurs)); } catch { /* stockage refusé : la largeur reste celle de la session */ } };
    const appliquer = (px) => {
      const valeur = Math.max(280, Math.min(560, Math.round(px)));
      voletDetails.style.width = `${valeur}px`;
      priseDetails.setAttribute('aria-valuenow', String(valeur));
      return valeur;
    };
    const memo = lire();
    appliquer(Number(memo.details) >= 280 ? Number(memo.details) : 360);
    let depart = null;
    priseDetails.addEventListener('pointerdown', (e) => {
      depart = { x: e.clientX, largeur: voletDetails.getBoundingClientRect().width };
      priseDetails.setPointerCapture(e.pointerId);
      e.preventDefault();
    });
    priseDetails.addEventListener('pointermove', (e) => {
      if (depart) appliquer(depart.largeur - (e.clientX - depart.x));
    });
    const terminer = () => {
      if (!depart) return;
      ecrire({ ...lire(), details: Number(priseDetails.getAttribute('aria-valuenow')) });
      depart = null;
    };
    priseDetails.addEventListener('pointerup', terminer);
    priseDetails.addEventListener('pointercancel', terminer);
    priseDetails.addEventListener('keydown', (e) => {
      if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return;
      e.preventDefault();
      const largeur = Number(priseDetails.getAttribute('aria-valuenow'));
      const valeur = e.key === 'Home' ? 280 : e.key === 'End' ? 560
        : largeur + (e.key === 'ArrowLeft' ? 16 : -16);
      ecrire({ ...lire(), details: appliquer(valeur) });
    });
  }

  const volet = racine.querySelector('aside[aria-label="Détails"]');
  if (volet) {
    volet.setAttribute('data-volet', 'details');
    volet.setAttribute('data-testid', 'volet-details');
    // Sur smartphone, le volet est un panneau plein écran : il ne s'ouvre que sur demande
    // (`?details=1`, posé par le bouton « Volet de détails »), jamais d'office.
    if (url.searchParams.get('details') === '1') document.body.dataset.voletOuvert = '1';
    const titreVolet = volet.querySelector('[data-details-titre]');
    if (titreVolet) titreVolet.setAttribute('data-testid', 'apercu-fiche-titre');
    // Ne pas ombrer `meta` (métadonnées hors contrat, lues plus bas) avec un élément du volet.
    const ligneMeta = volet.querySelector('[data-details-meta]');
    if (ligneMeta) ligneMeta.setAttribute('data-testid', 'details-meta');
    const fermer = volet.querySelector('button[aria-label="Fermer le volet"]');
    affecter(fermer, 'details-fermer', () => naviguer({}, { details: '0' }));

    const onglets = [...volet.querySelectorAll('button[role="tab"]')];
    const ids = ['apercu', 'proprietes', 'acces', 'versions'];
    const actifs = [valeurs.tabApercu, valeurs.tabProps, valeurs.tabAcces, valeurs.tabVersions];
    const trouve = actifs.findIndex((actif) => actif === true);
    const actifIndex = trouve >= 0 ? trouve : 0;
    // Le panneau de l'onglet courant est le seul rendu : il porte role=tabpanel, un id stable et le
    // lien aria-labelledby ; chaque onglet annonce aria-selected, son tabindex et aria-controls.
    const panneauVolet = volet.querySelector('[data-details-panneau]');
    if (panneauVolet) {
      const idPanneau = panneauVolet.getAttribute('data-testid') || 'panneau-' + ids[actifIndex];
      panneauVolet.setAttribute('role', 'tabpanel');
      panneauVolet.setAttribute('id', idPanneau);
      panneauVolet.setAttribute('aria-labelledby', 'onglet-' + ids[actifIndex]);
    }
    for (const [index, onglet] of onglets.entries()) {
      const id = ids[index] || 'onglet-' + index;
      onglet.setAttribute('data-testid', 'details-onglet-' + id);
      onglet.setAttribute('id', 'onglet-' + id);
      onglet.setAttribute('aria-selected', index === actifIndex ? 'true' : 'false');
      onglet.setAttribute('tabindex', index === actifIndex ? '0' : '-1');
      onglet.setAttribute('aria-controls', 'panneau-' + id);
      onglet.addEventListener('click', () => naviguer({}, { tab: id }));
      // Clavier d'un vrai jeu d'onglets : flèches pour circuler, Home/End pour les bornes. L'onglet
      // actif suit le focus (activation automatique), comme le demande le parcours de recette.
      onglet.addEventListener('keydown', (evenement) => {
        if (!['ArrowRight', 'ArrowLeft', 'Home', 'End'].includes(evenement.key)) {
          return;
        }
        evenement.preventDefault();
        let cible = actifIndex;
        if (evenement.key === 'ArrowRight') cible = (actifIndex + 1) % onglets.length;
        if (evenement.key === 'ArrowLeft') cible = (actifIndex - 1 + onglets.length) % onglets.length;
        if (evenement.key === 'Home') cible = 0;
        if (evenement.key === 'End') cible = onglets.length - 1;
        naviguer({}, { tab: ids[cible] });
      });
    }
    // Après un changement d'onglet au clavier, la page est rechargée : on rend le focus à l'onglet
    // courant pour que la tabulation reparte de là (jamais un focus perdu dans le document).
    const ongletDemande = url.searchParams.get('tab');
    if (ongletDemande !== null) {
      const index = ids.indexOf(ongletDemande);
      const aFocaliser = index >= 0 ? onglets[index] : null;
      if (aFocaliser) aFocaliser.focus();
    }

    // Champs personnalisés du document courant : le volet Propriétés porte le MÊME formulaire
    // que la bibliothèque historique (`POST /documents/champ`, dossier fait foi). Les valeurs
    // viennent des métadonnées hors contrat ; une valeur retirée de la liste reste lisible.
    // Le conteneur défilant EST le panneau de l'onglet actif (les champs sont ses enfants
    // directs) : on lui donne le repère de l'onglet Propriétés quand c'est lui qui est rendu.
    let panneauProps = volet.querySelector('[data-testid="panneau-proprietes"]');
    if (panneauProps === null && valeurs.tabProps) {
      const zoneScroll = volet.querySelector('[data-details-panneau]');
      if (zoneScroll) {
        zoneScroll.setAttribute('data-testid', 'panneau-proprietes');
        panneauProps = zoneScroll;
      }
    }
    const champs = Array.isArray(meta.champs) ? meta.champs : [];
    if (panneauProps && champs.length > 0 && docId > 0 && document.querySelector('[data-testid="formulaire-champs"]') === null) {
      const formulaire = document.createElement('form');
      formulaire.method = 'post';
      formulaire.action = '/documents/champ';
      formulaire.setAttribute('data-testid', 'formulaire-champs');
      formulaire.style.cssText = 'display:flex;flex-direction:column;gap:8px;border-top:1px solid #e0e0e0;padding-top:10px';
      const csrfMeta = document.querySelector('meta[name="ged-csrf"]');
      const ajouterCache = (nom, valeur) => {
        const cache = document.createElement('input');
        cache.type = 'hidden';
        cache.name = nom;
        cache.value = valeur;
        formulaire.appendChild(cache);
      };
      ajouterCache('csrf', csrfMeta ? csrfMeta.getAttribute('content') || '' : '');
      ajouterCache('doc', String(docId));
      const titreChamps = document.createElement('div');
      titreChamps.textContent = 'Champs personnalisés';
      titreChamps.style.cssText = 'font-size:12px;font-weight:600;color:#616161';
      formulaire.appendChild(titreChamps);

      for (const champ of champs) {
        const cle = String(champ.cle || '');
        if (cle === '') continue;
        const libelle = document.createElement('label');
        libelle.style.cssText = 'display:flex;flex-direction:column;gap:4px;font-size:12px;color:#616161';
        libelle.htmlFor = 'champ-' + cle;
        libelle.appendChild(document.createTextNode(String(champ.nom || cle) + (champ.nature === 'montant' ? ' (CHF)' : ' ')));
        if (champ.obligatoire) {
          const obligatoire = document.createElement('span');
          obligatoire.setAttribute('data-testid', 'saisie-champ-' + cle + '-obligatoire');
          obligatoire.textContent = 'obligatoire';
          obligatoire.style.cssText = 'font-size:11px;background:#fff4ce;color:#bc4b09;border-radius:8px;padding:0 6px';
          libelle.appendChild(obligatoire);
        }
        let control;
        if (champ.nature === 'liste') {
          control = document.createElement('select');
          const vide = document.createElement('option');
          vide.value = '';
          vide.textContent = '—';
          control.appendChild(vide);
          const options = Array.isArray(champ.options) ? champ.options.map(String) : [];
          for (const option of options) {
            const item = document.createElement('option');
            item.value = option;
            item.textContent = option;
            if (String(champ.valeur ?? '') === option) item.selected = true;
            control.appendChild(item);
          }
          if (champ.valeur !== null && champ.valeur !== undefined && String(champ.valeur) !== ''
            && !options.includes(String(champ.valeur))) {
            const retiree = document.createElement('option');
            retiree.value = String(champ.valeur);
            retiree.textContent = String(champ.valeur) + ' (valeur retirée)';
            retiree.selected = true;
            retiree.setAttribute('data-testid', 'saisie-champ-' + cle + '-retiree');
            control.appendChild(retiree);
          }
        } else if (champ.nature === 'booleen') {
          control = document.createElement('select');
          for (const [valeur, texte] of [['', '—'], ['oui', 'Oui'], ['non', 'Non']]) {
            const item = document.createElement('option');
            item.value = valeur;
            item.textContent = texte;
            if ((valeur === 'oui' && champ.valeur === true) || (valeur === 'non' && champ.valeur === false)) item.selected = true;
            control.appendChild(item);
          }
        } else {
          control = document.createElement('input');
          control.type = champ.nature === 'date' ? 'date' : (champ.nature === 'nombre' || champ.nature === 'montant' ? 'number' : 'text');
          if (champ.nature === 'montant') control.step = '0.01';
          else if (champ.nature === 'nombre') control.step = 'any';
          control.value = champ.valeur === null || champ.valeur === undefined ? '' : String(champ.valeur);
        }
        control.id = 'champ-' + cle;
        control.name = 'champ[' + cle + ']';
        control.setAttribute('data-testid', 'saisie-champ-' + cle);
        control.style.cssText = 'height:32px;border:1px solid #d1d1d1;border-bottom-color:#616161;border-radius:4px;padding:0 8px;font:inherit;font-size:14px;color:#242424';
        libelle.appendChild(control);
        formulaire.appendChild(libelle);
      }

      const enregistrer = document.createElement('button');
      enregistrer.type = 'submit';
      enregistrer.setAttribute('data-testid', 'action-enregistrer-champs');
      enregistrer.textContent = 'Enregistrer';
      enregistrer.style.cssText = 'align-self:flex-start;height:32px;padding:0 12px;border:0;border-radius:4px;background:#0f6cbd;color:#fff;font:inherit;cursor:pointer';
      formulaire.appendChild(enregistrer);
      panneauProps.appendChild(formulaire);
    }

    // Aperçu RÉEL : le serveur a déjà posé la visionneuse du document (Ged\Apercu) ou, quand le
    // format n'est pas rendable, un repli qui NOMME l'absence (`apercu-repli`). Ce repli n'est
    // jamais remplacé : la CSP de l'application interdit tout cadre (`frame-ancestors 'none'`),
    // donc un iframe d'aperçu ne produirait qu'une erreur de console et une zone morte. Pour un
    // ancien rendu sans visionneuse ni repli, on nomme l'absence et « Ouvrir en plein écran »
    // laisse le serveur rendre le fichier (il nomme alors la cause réelle, ex. outil absent).
    if (docId > 0) {
      const apercu = volet.querySelector('[data-details-apercu]');
      const visionneuse = apercu ? apercu.querySelector('[data-visionneuse]') : null;
      const repli = apercu ? apercu.querySelector('[data-testid="apercu-repli"]') : null;
      if (apercu && !visionneuse && !repli) {
        const message = document.createElement('p');
        message.setAttribute('data-testid', 'apercu-message');
        message.style.cssText = 'margin:0;padding:12px;color:#616161;font-size:13px';
        message.textContent = 'Aperçu indisponible dans ce volet : utilisez « Ouvrir en plein écran » '
          + '(le serveur nomme la cause si le fichier ne peut pas être rendu).';
        apercu.replaceChildren(message);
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
      fiche.setAttribute('data-testid', 'ouvrir-fiche');
      fiche.className = 'k-btn';
      fiche.style.cssText = 'border:1px solid #d1d1d1;text-decoration:none;color:#242424';
      fiche.textContent = 'Ouvrir la fiche';
      // Ancien repère conservé (lecteurs d'écran et parcours antérieurs).
      const ancienFiche = document.createElement('span');
      ancienFiche.setAttribute('data-testid', 'details-ouvrir-fiche');
      ancienFiche.hidden = true;
      fiche.appendChild(ancienFiche);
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
    } else if (docId > 0 && valeurs.cur) {
      // Onglet Aperçu : le volet porte déjà le document courant ; les métadonnées mesurables
      // (titre, type, date, statut) restent lisibles pour les parcours, comme dans l'ancien volet.
      const cour = valeurs.cur;
      const dl = document.createElement('dl');
      dl.setAttribute('data-testid', 'apercu-meta');
      dl.style.cssText = 'position:absolute;left:-9999px';
      for (const [terme, valeur] of [
        ['Titre', cour.titre], ['Type', cour.type], ['Date', cour.date], ['Statut', cour.statut],
      ]) {
        const dt = document.createElement('dt');
        dt.textContent = terme;
        const dd = document.createElement('dd');
        dd.textContent = valeur == null ? '' : String(valeur);
        dl.append(dt, dd);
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
    // « Dossier » : un vrai dialogue (nom → POST /explorateur/dossier), puis rechargement. Le dossier
    // créé par l'écran est INDEXÉ : il apparaît dans l'arbre ET comme ligne de la liste.
    menu.querySelector('[data-testid="documents-nouveau-dossier"]').addEventListener('click', (evenement) => {
      evenement.preventDefault();
      ouvrirDialogueDossier();
    });
  }

  // ---------------------------------------------------------------- commandes de la bibliothèque
  // Partager : copie l'adresse du dossier courant (lien réel, jamais un exemple).
  const copier = document.querySelector('[data-testid="partager-copier"]');
  if (copier) {
    copier.addEventListener('click', async () => {
      const texte = window.location.href;
      try {
        if (navigator.clipboard && navigator.clipboard.writeText) await navigator.clipboard.writeText(texte);
        else {
          const zone = document.createElement('textarea');
          zone.value = texte;
          document.body.appendChild(zone);
          zone.select();
          document.execCommand('copy');
          zone.remove();
        }
        copier.textContent = 'Lien copié';
      } catch {
        copier.textContent = 'Copie impossible';
      }
    });
  }

  // Les commandes de la bibliothèque (renommer, déplacer, corbeille) répondent en JSON :
  // le formulaire est envoyé sans quitter l'écran, puis la liste réelle est rechargée.
  for (const formulaire of document.querySelectorAll('form[action^="/explorateur/"]')) {
    formulaire.addEventListener('submit', async (evenement) => {
      evenement.preventDefault();
      const bouton = formulaire.querySelector('button[type="submit"]');
      if (bouton) bouton.disabled = true;
      try {
        const reponse = await fetch(formulaire.getAttribute('action'), {
          method: 'POST',
          body: new FormData(formulaire),
          headers: { 'X-Ged-Reponse': 'json' },
        });
        if (!reponse.ok) throw new Error('refus ' + reponse.status);
        window.location.reload();
      } catch (erreur) {
        const message = document.createElement('p');
        message.className = 'kg-c-var-kg-danger-2 kg-fs-12px kg-m-0';
        message.textContent = 'Commande refusée : ' + erreur.message;
        formulaire.appendChild(message);
        if (bouton) bouton.disabled = false;
      }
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
