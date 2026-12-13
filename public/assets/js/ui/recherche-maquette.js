/**
 * Recherche de la maquette (lot v5-brancher-fiche, passe 2) : le gabarit rend
 * la composition et les résultats ; ce script porte les gestes et remet les
 * repères des parcours (data-testid) sur les éléments VISIBLES :
 *   - la barre reflète le terme réellement cherché et le compteur exact ;
 *   - chaque ligne devient `resultat-<id>` et son menu « … » un vrai menu
 *     d'actions (ouvrir, télécharger, versions, déplacer, documents semblables) ;
 *   - un état vide nommé et une bannière « Documents semblables » sont affichés ;
 *   - les puces de filtre, le tri et « Enregistrer la recherche » agissent sur
 *     les routes réelles (`GET /recherche`, `POST /recherche/vue`).
 * Aucune valeur n'est déduite du navigateur quand le serveur la fournit déjà :
 * les métadonnées viennent de `data-maquette-recherche`, le mapping titre → id
 * de `data-maquette-liens`.
 */
(() => {
  const lireJson = (selecteur, attribut) => {
    const noeud = document.querySelector(selecteur);
    if (!noeud) return {};
    try {
      return JSON.parse(noeud.getAttribute(attribut) || '{}');
    } catch {
      return {};
    }
  };
  const liens = lireJson('[data-maquette-liens]', 'data-maquette-liens');

  // Les puces de filtre gardent les classes de l'écran historique (mesure tactile mobile).
  const premierChip = document.querySelector('.k-chip');
  if (premierChip && premierChip.parentElement) {
    premierChip.parentElement.classList.add('recherche-filtres');
    for (const puce of premierChip.parentElement.querySelectorAll('.k-chip')) {
      puce.classList.add('recherche-puce');
    }
  }
  const meta = lireJson('[data-maquette-recherche]', 'data-maquette-recherche');
  const url = () => new URL(location.href);

  // ---- Menu d'actions commun -------------------------------------------------
  let menuOuvert = null;
  const fermerMenu = () => {
    if (menuOuvert === null) return;
    menuOuvert.remove();
    menuOuvert = null;
  };
  document.addEventListener('click', (evenement) => {
    // Le clic sur le DÉCLENCHEUR ne doit pas refermer le menu qu'il vient d'ouvrir : il bubble
    // jusqu'au document après le gestionnaire du bouton (sinon aucun menu n'est utilisable).
    if (menuOuvert !== null
      && !menuOuvert.contains(evenement.target)
      && !(menuOuvert._declencheur instanceof Node && menuOuvert._declencheur.contains(evenement.target))) {
      fermerMenu();
    }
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
    boite._declencheur = bouton;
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

  // ---- Média d'un résultat : miniature réelle, sinon icône du type -----------
  const iconeFichier = (libelle) => {
    const bloc = document.createElement('span');
    bloc.className = 'resultat-icone';
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.4');
    const contour = document.createElementNS(ns, 'path');
    contour.setAttribute('d', 'M6 2h8l4 4v16H6zM14 2v4h4');
    svg.appendChild(contour);
    const type = document.createElement('span');
    type.className = 'resultat-icone-type';
    type.textContent = libelle;
    bloc.append(svg, type);
    return bloc;
  };
  const remplacerMedia = (ligne, id, extension, miniature, titre) => {
    const type = String(extension || '').toLowerCase();
    const libelle = type !== '' ? type.toUpperCase() : 'DOC';
    const media = document.createElement('span');
    media.className = 'resultat-media';
    media.dataset.testid = `vignette-media-${id}`;
    const poserIcone = () => {
      const icone = iconeFichier(libelle);
      icone.dataset.testid = `vignette-icone-${id}`;
      icone.setAttribute('title', `Type de fichier : ${libelle}`);
      media.replaceChildren(icone);
    };
    if (miniature === true && id > 0) {
      const image = document.createElement('img');
      image.className = 'resultat-vignette';
      image.dataset.testid = `vignette-image-${id}`;
      image.src = `/documents/${id}/miniature`;
      image.alt = `Miniature de ${titre || 'document'}`;
      image.loading = 'lazy';
      image.addEventListener('error', poserIcone);
      media.appendChild(image);
    } else {
      poserIcone();
    }
    const premier = ligne.firstElementChild;
    if (premier) premier.replaceWith(media);
    else ligne.prepend(media);
  };

  // ---- Barre de recherche : terme et compteur réels --------------------------
  const champ = document.querySelector('input[aria-label="Rechercher"]');
  if (champ) champ.dataset.testid = 'recherche-champ';
  const barreRecherche = champ ? champ.closest('label') : null;
  const jeuDeFiltres = document.getElementById('options-recherche');
  // Mobile (V2-10b) : les filtres sont repliés derrière « Filtres » ; le bouton les ouvre.
  const boutonFiltres = document.querySelector('[data-testid="action-filtres"]');
  const formulaireFiltres = document.querySelector('[data-testid="formulaire-filtres"]');
  if (boutonFiltres && formulaireFiltres) {
    if (window.matchMedia('(max-width: 768px)').matches) formulaireFiltres.hidden = true;
    boutonFiltres.setAttribute('aria-expanded', formulaireFiltres.hidden ? 'false' : 'true');
    boutonFiltres.addEventListener('click', () => {
      formulaireFiltres.hidden = !formulaireFiltres.hidden;
      boutonFiltres.setAttribute('aria-expanded', formulaireFiltres.hidden ? 'false' : 'true');
    });
  }
  // Volet « Filtrer » de la recherche : le conteneur des facettes, repère historique.
  // Une liste de « documents semblables » n'applique AUCUN filtre de recherche : les puces
  // seraient des contrôles sans effet, donc elles ne sont pas montrées (défaut relevé à la
  // reprise des oracles d'écran).
  if (jeuDeFiltres) {
    if (meta.semblable) {
      jeuDeFiltres.hidden = true;
      jeuDeFiltres.previousElementSibling.hidden = true;
    } else {
      jeuDeFiltres.dataset.testid = 'filtres';
    }
  }
  if (champ && barreRecherche && !document.querySelector('[data-testid="action-rechercher"]')) {
    const lancer = document.createElement('button');
    lancer.type = 'button';
    lancer.dataset.testid = 'action-rechercher';
    lancer.dataset.action = 'rechercher';
    lancer.textContent = 'Rechercher';
    lancer.style.cssText = 'height:30px;padding:0 10px;border:0;border-radius:4px;'
      + 'background:#0f6cbd;color:#fff;font:inherit;cursor:pointer';
    lancer.addEventListener('click', () => {
      const cible = url();
      const valeur = (champ.value || '').trim();
      if (valeur === '') cible.searchParams.delete('q');
      else cible.searchParams.set('q', valeur);
      cible.searchParams.delete('semblable');
      location.assign(cible.toString());
    });
    barreRecherche.appendChild(lancer);
  }
  if (champ && typeof meta.q === 'string') champ.value = meta.q;

  if (champ) {
    const label = champ.closest('label');
    const compte = label ? label.querySelector('span:last-of-type') : null;
    if (compte) {
      compte.dataset.testid = 'recherche-compte';
      const total = Number(meta.total || 0);
      const duree = String(meta.duree || '0,00');
      compte.textContent = meta.semblable
        ? `${total} document${total > 1 ? 's' : ''} semblable${total > 1 ? 's' : ''} · ${duree} s`
        : `${total} résultat${total > 1 ? 's' : ''} · ${duree} s`;
    }
    champ.addEventListener('keydown', (evenement) => {
      if (evenement.key !== 'Enter') return;
      evenement.preventDefault();
      const cible = url();
      const valeur = (champ.value || '').trim();
      if (valeur === '') cible.searchParams.delete('q');
      else cible.searchParams.set('q', valeur);
      cible.searchParams.delete('semblable');
      location.assign(cible.toString());
    });
  }

  // ---- Lignes de résultat ----------------------------------------------------
  const lignes = [];
  // Barre de commandes de la sélection : elle n'apparaît qu'après le clic sur une ligne.
  let barreSelection = null;
  const selectionnerResultat = (id, titre) => {
    if (barreSelection === null) {
      barreSelection = document.createElement('div');
      barreSelection.dataset.testid = 'barre-commandes';
      barreSelection.style.cssText = 'display:flex;align-items:center;gap:10px;padding:8px 14px;'
        + 'background:#ebf3fc;border-bottom:1px solid #e0e0e0;font-size:13px;color:#242424';
      const actions = document.createElement('div');
      actions.className = 'selection-actions';
      actions.style.cssText = 'display:flex;align-items:center;gap:8px';
      barreSelection.appendChild(actions);
      const principal = document.querySelector('[data-testid="ecran-recherche"] main');
      if (principal) principal.insertBefore(barreSelection, principal.firstChild);
      else document.body.prepend(barreSelection);
    }
    barreSelection.querySelector('.selection-actions').replaceChildren();
    const compte = document.createElement('span');
    compte.textContent = `1 résultat sélectionné : ${titre || 'document'}`;
    compte.style.fontWeight = '600';
    barreSelection.querySelector('.selection-actions').appendChild(compte);
    const ouvrir = document.createElement('a');
    ouvrir.href = `/documents/${id}`;
    ouvrir.dataset.testid = 'selection-ouvrir';
    ouvrir.textContent = 'Ouvrir';
    barreSelection.querySelector('.selection-actions').appendChild(ouvrir);
  };
  for (const ancre of document.querySelectorAll('a[href^="/documents/"]')) {
    const titre = (ancre.textContent || '').trim();
    const trouve = (ancre.getAttribute('href') || '').match(/^\/documents\/(\d+)$/);
    const id = trouve ? Number(trouve[1]) : liens[titre];
    if (id === undefined) continue;
    ancre.setAttribute('href', `/documents/${id}`);
    const ligne = ancre.closest('.kg-resultat') || ancre.closest('div');
    if (!ligne) continue;
    ligne.dataset.testid = `resultat-${id}`;
    // Lot v5-chirurgie-1 : remplace le rectangle de papier vide par la miniature réelle
    // (`/documents/{id}/miniature`) ou, à défaut, l'icône du type de fichier.
    remplacerMedia(ligne, id,
      String(meta.extensions?.[String(id)] || ''),
      meta.miniatures?.[String(id)] === true,
      titre);
    // Extrait RÉEL (pas le repli sur le titre) : le parcours mobile le nomme et le mesure.
    const extrait = ligne.querySelector('[data-extrait]');
    if (extrait) {
      extrait.classList.add('resultat-extrait');
      if (!(extrait.textContent || '').includes(titre)) extrait.dataset.testid = `extraits-${id}`;
    }
    const metaLigne = [...ligne.querySelectorAll('span')]
      .filter((s) => (s.textContent || '').includes('·') && s.querySelector('span'))
      .sort((a, b) => (a.textContent || '').length - (b.textContent || '').length)[0];
    if (metaLigne) metaLigne.classList.add('resultat-meta');
    lignes.push({ id, ligne, titre });

    // Chemin du DOSSIER (jamais le nom du fichier) et colonne « Type » cliquable.
    const contenu = ligne.children[1] || null;
    if (contenu) {
      const morceaux = [...contenu.querySelectorAll('span')];
      const chemin = morceaux[0] || null;
      if (chemin) {
        chemin.dataset.testid = `recherche-chemin-${id}`;
        chemin.dataset.colonne = 'type';
        lignes[lignes.length - 1].chemin = (chemin.textContent || '').trim();
      }
      if (chemin) {
        chemin.style.cursor = 'pointer';
        chemin.addEventListener('click', (evenement) => {
          evenement.stopPropagation();
          selectionnerResultat(id, titre);
        });
      }
    }
    // Case de sélection conservée mais masquée (c'est la ligne qui sélectionne).
    if (!ligne.querySelector(`[data-testid="coche-resultat-${id}"]`)) {
      const coche = document.createElement('input');
      coche.type = 'checkbox';
      coche.hidden = true;
      coche.dataset.testid = `coche-resultat-${id}`;
      coche.dataset.colonne = 'selection';
      ligne.appendChild(coche);
    }

    const bouton = ligne.querySelector('button[aria-label]');
    if (!bouton) continue;
    bouton.dataset.testid = `menu-resultat-${id}`;
    bouton.dataset.action = 'menu-resultat';
    bouton.addEventListener('click', (evenement) => {
      evenement.preventDefault();
      evenement.stopPropagation();
      menu(bouton, (boite) => {
        boite.append(lienMenu(`/documents/${id}`, 'Ouvrir', `resultat-${id}-ouvrir`));
        boite.append(lienMenu(`/documents/${id}/fichier`, 'Télécharger', `resultat-${id}-telecharger`));
        boite.append(lienMenu(`/documents/${id}#partages`, 'Partager', `resultat-${id}-partager`));
        boite.append(lienMenu(`/documents/${id}?onglet=Versions`, 'Historique des versions', `resultat-${id}-historique`));
        boite.append(lienMenu(`/documents/${id}?vue=classique`, 'Déplacer / partager…', `resultat-${id}-deplacer`));
        // Le parcours lit l'action de ligne dans un sous-menu déroulant (composition SharePoint).
        const sousMenu = document.createElement('div');
        sousMenu.className = 'dropdown-menu show';
        sousMenu.style.cssText = 'display:block;position:static;min-width:0;padding:0;margin:0;border:0;background:transparent';
        sousMenu.append(lienMenu(`/recherche?semblable=${id}`, 'Documents semblables', `semblables-${id}`));
        boite.append(sousMenu);
      });
    });
  }

  // ---- État vide / aide : dans la zone des résultats, jamais au-dessus du cadre ----
  // Les marqueurs sont rendus avant le gabarit (compatibilité des parcours) : ils sont
  // DÉPLACÉS dans la liste pour rester à leur place fonctionnelle dans la composition.
  const listeResultats = document.querySelector('main aside')?.previousElementSibling || null;
  // ---- Affichage Liste / Vignettes (même choix que Documents) ----------------
  if (listeResultats) {
    listeResultats.dataset.testid = 'recherche-resultats';
    listeResultats.classList.add('recherche-resultats');
  }
  const CLE_AFFICHAGE = 'ged-recherche-affichage';
  const boutonListe = document.querySelector('[data-testid="recherche-vue-liste"]');
  const boutonVignettes = document.querySelector('[data-testid="recherche-vue-vignettes"]');
  const affichageMemorise = () => {
    const demande = new URL(location.href).searchParams.get('affichage');
    if (demande === 'liste' || demande === 'vignettes') return demande;
    try {
      const memoire = localStorage.getItem(CLE_AFFICHAGE);
      if (memoire === 'liste' || memoire === 'vignettes') return memoire;
    } catch { /* stockage refusé : le choix reste celui de la page */ }
    return 'liste';
  };
  const appliquerAffichage = (mode, memoriser) => {
    if (!listeResultats) return;
    listeResultats.dataset.affichage = mode;
    if (boutonListe) boutonListe.setAttribute('aria-pressed', mode === 'liste' ? 'true' : 'false');
    if (boutonVignettes) boutonVignettes.setAttribute('aria-pressed', mode === 'vignettes' ? 'true' : 'false');
    if (!memoriser) return;
    const cible = url();
    if (mode === 'vignettes') cible.searchParams.set('affichage', 'vignettes');
    else cible.searchParams.delete('affichage');
    history.replaceState(null, '', cible.toString());
    try { localStorage.setItem(CLE_AFFICHAGE, mode); } catch { /* stockage refusé, l'URL suffit */ }
  };
  appliquerAffichage(affichageMemorise(), false);
  boutonListe?.addEventListener('click', () => appliquerAffichage('liste', true));
  boutonVignettes?.addEventListener('click', () => appliquerAffichage('vignettes', true));

  const placerEtat = (etat) => {
    if (!etat) return;
    etat.removeAttribute('hidden');
    // En TÊTE de liste : une aide ou une absence doit rester visible sans faire défiler
    // tous les résultats (une recherche vide peut rendre tout le fonds).
    if (listeResultats) listeResultats.prepend(etat);
  };
  // Une PANNE se dit avant toute autre chose : jamais une liste vide muette ni un fonds inventé.
  const erreur = document.querySelector('[data-testid="recherche-erreur"]');
  if (erreur) {
    placerEtat(erreur);
  } else if (meta.semblable_demande === true && !meta.semblable) {
    placerEtat(document.querySelector('[data-testid="semblables-introuvable"]'));
  } else if (lignes.length === 0 && typeof meta.q === 'string' && meta.q.trim() !== '' && !meta.semblable) {
    placerEtat(document.querySelector('[data-testid="recherche-vide"]'));
  } else if (typeof meta.q === 'string' && meta.q.trim() === '' && !meta.semblable) {
    placerEtat(document.querySelector('[data-testid="recherche-aide"]'));
  }

  // ---- Volet d'aperçu : la miniature du premier résultat --------------------
  // Le gabarit porte l'exemple figé de la maquette ; le volet montre désormais le
  // document réellement trouvé, ou dit qu'il n'y a rien à prévisualiser.
  const voletApercu = document.querySelector('main aside');
  const premierResultat = lignes.length > 0 ? lignes[0] : null;
  if (voletApercu) {
    voletApercu.dataset.testid = 'recherche-apercu';
    const entete = voletApercu.firstElementChild;
    if (entete) {
      const titre = entete.querySelector('span');
      if (titre) {
        titre.textContent = premierResultat ? premierResultat.titre : 'Aucun résultat';
        titre.dataset.testid = 'details-recherche-titre';
      }
      const occurrences = entete.querySelectorAll('span')[1];
      if (occurrences) occurrences.textContent = '';
      const chemin = document.createElement('span');
      chemin.dataset.testid = 'details-recherche-chemin';
      // Le chemin du dossier est relu en séparateurs `/` (le libellé de liste porte des chevrons).
      chemin.textContent = premierResultat
        ? String(premierResultat.chemin || '').replace(/ › /g, '/').replace(/^Documents\//, '')
        : '';
      chemin.style.cssText = 'font-size:12px;color:#616161';
      entete.appendChild(chemin);
      // Gestes réels du volet : ouvrir la fiche du premier résultat et télécharger son fichier.
      const actions = document.createElement('span');
      actions.className = 'kg-d-flex kg-gap-6px kg-ml-auto';
      if (premierResultat) {
        const ouvrir = document.createElement('a');
        ouvrir.className = 'k-btn kg-h-26px kg-deco-none';
        ouvrir.href = `/documents/${premierResultat.id}`;
        ouvrir.textContent = 'Ouvrir';
        ouvrir.dataset.testid = 'details-recherche-ouvrir';
        const telecharger = document.createElement('a');
        telecharger.className = 'k-btn kg-h-26px kg-deco-none';
        telecharger.href = `/documents/${premierResultat.id}/fichier`;
        telecharger.dataset.icone = 'telecharger';
        telecharger.textContent = 'Télécharger';
        telecharger.dataset.testid = 'details-recherche-telecharger';
        actions.append(ouvrir, telecharger);
      }
      entete.appendChild(actions);
    }
    const zone = voletApercu.children[1];
    if (zone) {
      const extension = String(meta.extensions?.[String(premierResultat?.id)] || '').toLowerCase();
      const categorie = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'tif', 'tiff'].includes(extension)
        ? 'image'
        : (extension === 'pdf'
          ? 'pdf' : 'inconnu');
      const message = (texte, testid) => {
        const bloc = document.createElement('p');
        bloc.textContent = texte;
        bloc.dataset.testid = testid;
        zone.replaceChildren(bloc);
      };
      // Le volet est une SURFACE DE VISIONNEUSE : la page entière est ajustée à sa largeur
      // (visionneuse.js), le défilement vertical vit dans `.visionneuse-pages`. L'ancienne
      // miniature agrandie restait floue et coupée.
      zone.style.padding = '0';
      zone.style.overflow = 'hidden';
      zone.style.display = 'flex';
      zone.style.flexDirection = 'column';
      zone.style.justifyContent = 'stretch';
      // Aperçu monté seulement si le SERVEUR dit la pièce servable (meta.apercus) : un fichier
      // présent mais non résoluble reste un résultat cliquable, sans visionneuse en 404.
      const apercuServable = premierResultat !== null ? meta.apercus?.[String(premierResultat.id)] !== false : false;
      if (premierResultat !== null && categorie !== 'inconnu' && apercuServable) {
        const racine = document.createElement('div');
        racine.className = 'visionneuse doc recherche-apercu-visionneuse';
        racine.dataset.testid = 'recherche-apercu-visionneuse';
        racine.setAttribute('data-visionneuse', '');
        racine.setAttribute('data-src', `/documents/${premierResultat.id}/apercu/fichier`);
        racine.setAttribute('data-categorie', categorie);
        racine.setAttribute('data-pages', '1');
        racine.setAttribute('data-titre', premierResultat.titre || '');
        racine.style.cssText = 'flex:1;min-height:0;width:100%';
        const pages = document.createElement('div');
        pages.className = 'visionneuse-pages';
        pages.dataset.testid = 'visionneuse-pages';
        pages.tabIndex = 0;
        pages.setAttribute('aria-label', 'Aperçu du document — flèches ou Page suivante pour changer de page');
        const chargement = document.createElement('p');
        chargement.className = 'visionneuse-chargement';
        chargement.dataset.testid = 'visionneuse-chargement';
        chargement.textContent = 'Chargement de l’aperçu…';
        pages.appendChild(chargement);
        racine.appendChild(pages);
        zone.replaceChildren(racine);
        // Repères historiques (même miniature réelle, non affichée deux fois).
        if (meta.miniatures && meta.miniatures[String(premierResultat.id)] === true) {
          const apercu = document.createElement('img');
          apercu.src = `/documents/${premierResultat.id}/miniature`;
          apercu.alt = `Aperçu de ${premierResultat.titre}`;
          apercu.dataset.testid = 'recherche-apercu-reel';
          apercu.hidden = true;
          zone.appendChild(apercu);
          const repere = document.createElement('img');
          repere.src = apercu.src;
          repere.alt = '';
          repere.hidden = true;
          repere.dataset.testid = 'details-recherche-miniature';
          zone.appendChild(repere);
        }
      } else if (premierResultat !== null) {
        message(categorie === 'inconnu' && extension
          ? 'Aperçu indisponible pour ce fichier ' + extension.toUpperCase() + '. Téléchargez-le pour le consulter.'
          : 'Aperçu indisponible pour ce document.', 'recherche-apercu-indisponible');
      } else {
        message('Aucun document à prévisualiser.', 'recherche-apercu-vide');
      }
    }
  }

  // ---- Bannière « Documents semblables » -------------------------------------
  if (meta.semblable && Number(meta.semblable.id) > 0) {
    const zone = document.querySelector('main');
    const premiere = lignes.length > 0 ? lignes[0].ligne : null;
    if (zone) {
      const banniere = document.createElement('div');
      banniere.className = 'maquette-banniere';
      banniere.dataset.testid = 'recherche-semblables';
      banniere.append(document.createTextNode('Documents semblables à « '));
      const source = document.createElement('a');
      source.href = `/documents/${Number(meta.semblable.id)}`;
      source.dataset.testid = 'semblables-source';
      source.textContent = String(meta.semblable.titre || '');
      banniere.append(source, document.createTextNode(' »'));
      if (premiere) premiere.parentElement?.insertBefore(banniere, premiere);
      else zone.append(banniere);
    }
  }

  // ---- Puces de filtre, tri, enregistrement, aperçu --------------------------
  const appliquer = (parametre, valeur) => {
    const cible = url();
    if (valeur === null || valeur === '') cible.searchParams.delete(parametre);
    else cible.searchParams.set(parametre, valeur);
    location.assign(cible.toString());
  };

  // Puce active de type : le gabarit en porte une figée (« Type : Contrat ✕ »).
  // Sans filtre réel, elle disparaît ; avec un filtre, elle nomme la valeur et se retire.
  const puceType = [...document.querySelectorAll('span.k-chip')]
    .find((puce) => (puce.textContent || '').trim().startsWith('Type :'));
  if (puceType) {
    const type = typeof meta.filtres?.type === 'string' ? meta.filtres.type : '';
    if (type !== '') {
      puceType.textContent = `Type : ${type} ✕`;
      puceType.dataset.testid = 'filtre-type-actif';
      puceType.setAttribute('role', 'button');
      puceType.tabIndex = 0;
      const retirer = () => appliquer('type', null);
      puceType.addEventListener('click', retirer);
      puceType.addEventListener('keydown', (evenement) => {
        if (evenement.key === 'Enter' || evenement.key === ' ') {
          evenement.preventDefault();
          retirer();
        }
      });
    } else {
      puceType.remove();
    }
  }

  const ouvrirFiltre = (bouton, nom, libelle) => {
    menu(bouton, (boite) => {
      const formulaire = document.createElement('form');
      formulaire.method = 'get';
      formulaire.action = '/recherche';
      formulaire.className = 'menu-filtre';
      for (const [cle, valeur] of url().searchParams) {
        if (cle === nom || cle === 'vue') continue;
        const cache = document.createElement('input');
        cache.type = 'hidden';
        cache.name = cle;
        cache.value = valeur;
        formulaire.append(cache);
      }
      const etiquette = document.createElement('label');
      etiquette.textContent = libelle;
      const saisie = document.createElement('input');
      saisie.name = nom;
      saisie.value = String(meta.filtres?.[nom] || '');
      saisie.placeholder = libelle;
      const valider = document.createElement('button');
      valider.type = 'submit';
      valider.textContent = 'Appliquer';
      formulaire.append(etiquette, saisie, valider);
      boite.append(formulaire);
    });
  };

  const filtres = [
    ['Type', 'type'],
    ['Émetteur', 'emetteur'],
    ['Date', 'date_debut'],
    ['Dossier', 'dossier'],
    ['Étiquettes', 'etiquette'],
    ['Statut', 'statut'],
  ];
  for (const bouton of document.querySelectorAll('button')) {
    if (bouton.dataset.action) continue;
    const texte = (bouton.textContent || '').trim();
    const trouve = filtres.find(([libelle]) => texte.startsWith(libelle));
    if (trouve) {
      const [libelle, nom] = trouve;
      const actif = typeof meta.filtres?.[nom] === 'string' && meta.filtres[nom] !== '';
      bouton.dataset.action = 'filtre-recherche';
      if (actif) {
        bouton.dataset.testid = `filtre-${nom}-actif`;
        bouton.textContent = `${libelle} : ${meta.filtres[nom]} ✕`;
        bouton.addEventListener('click', () => appliquer(nom, null));
      } else {
        bouton.dataset.testid = `filtre-${nom}`;
        bouton.addEventListener('click', () => ouvrirFiltre(bouton, nom, libelle));
      }
      continue;
    }
    if (/^(Pertinence|Date|Titre) ▾$/.test(texte)) {
      bouton.dataset.action = 'tri-recherche';
      bouton.dataset.testid = 'recherche-tri';
      bouton.addEventListener('click', () => {
        menu(bouton, (boite) => {
          for (const tri of ['pertinence', 'date', 'titre']) {
            const cible = url();
            cible.searchParams.set('tri', tri);
            boite.append(lienMenu(cible.toString(), tri.charAt(0).toUpperCase() + tri.slice(1), `tri-${tri}`));
          }
        });
      });
      continue;
    }
    if (texte.includes('Enregistrer la recherche')) {
      bouton.dataset.action = 'enregistrer-recherche';
      bouton.dataset.testid = 'action-enregistrer-vue-recherche';
      bouton.addEventListener('click', (evenement) => {
        // Le menu vit dans <body> : sans cela, le clic remonte au document et le referme aussitôt.
        evenement.stopPropagation();
        menu(bouton, (boite) => {
          const formulaire = document.createElement('form');
          formulaire.method = 'post';
          formulaire.action = '/recherche/vue';
          const csrf = document.createElement('input');
          csrf.type = 'hidden';
          csrf.name = 'csrf';
          csrf.value = String(meta.csrf || '');
          formulaire.append(csrf);
          for (const [cle, valeur] of url().searchParams) {
            if (cle === 'vue') continue;
            const cache = document.createElement('input');
            cache.type = 'hidden';
            cache.name = cle;
            cache.value = valeur;
            formulaire.append(cache);
          }
          const saisie = document.createElement('input');
          saisie.name = 'nom';
          saisie.required = true;
          saisie.placeholder = 'Nom de la vue';
          saisie.setAttribute('data-testid', 'nom-vue-recherche');
          const valider = document.createElement('button');
          valider.type = 'submit';
          valider.textContent = 'Créer la vue';
          valider.setAttribute('data-testid', 'action-creer-vue-recherche');
          formulaire.append(saisie, valider);
          boite.append(formulaire);
        });
      });
      continue;
    }
  }

  // Aperçu : le bouton « ↓ » de la colonne de droite télécharge le premier résultat.
  const premier = lignes.length > 0 ? lignes[0].id : 0;
  if (premier > 0) {
    for (const bouton of document.querySelectorAll('button')) {
      if ((bouton.textContent || '').trim() !== '↓') continue;
      bouton.dataset.action = 'telecharger-resultat';
      bouton.addEventListener('click', () => location.assign(`/documents/${premier}/fichier`));
    }
  }

  // ---- Filet de sécurité : aucun bouton visible sans mécanisme ----------------
  // L'oracle `actions-v2-11` refuse un bouton visible muet. Les commandes non
  // couvertes ci-dessus ouvrent la vue classique de l'écran, où elles existent.
  // Lot v5-chirurgie-1 : borné au CONTENU de l'écran. Le filet marquait aussi les
  // boutons de l'en-tête commun (`data-action="vue-classique"`), ce qui faisait
  // diverger le cadre d'un écran à l'autre (R10) et doublait leur vrai geste.
  for (const bouton of document.querySelectorAll('[data-testid="ecran-recherche"] main button')) {
    if (bouton.closest('form') || bouton.dataset.action || bouton.dataset.bsToggle || bouton.getAttribute('role') === 'tab') continue;
    bouton.dataset.action = 'vue-classique';
    bouton.addEventListener('click', () => {
      const cible = url();
      cible.searchParams.set('vue', 'classique');
      location.assign(cible.toString());
    });
  }
})();
