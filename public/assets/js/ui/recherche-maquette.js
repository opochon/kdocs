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

  const meta = lireJson('[data-maquette-recherche]', 'data-maquette-recherche');
  const url = () => new URL(location.href);
  // Sur téléphone (ou petit écran), il n'y a pas de double-clic : le titre reste le geste
  // d'ouverture de la fiche. Sur ordinateur, le clic simple sélectionne et ne navigue jamais.
  const estTactile = () => window.matchMedia('(pointer: coarse)').matches || window.innerWidth <= 900;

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
    if (evenement.key === 'Escape') {
      fermerMenu();
      document.querySelectorAll('details.k-menu[open]').forEach((detailMenu) => { detailMenu.open = false; });
    }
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

  // La recherche de l’en-tête conserve les critères et le tri de la liste.
  const champ = document.querySelector('[data-testid="recherche-globale-champ"]');
  const formulaireFiltres = document.getElementById('formulaire-filtres');
  for (const formulaire of [champ.form, formulaireFiltres]) {
    formulaire.addEventListener('submit', (evenement) => {
      evenement.preventDefault();
      const cible = url();
      const terme = champ.value.trim();
      if (terme) cible.searchParams.set('q', terme);
      else cible.searchParams.delete('q');
      cible.searchParams.delete('semblable');
      if (formulaire === formulaireFiltres) {
        const type = formulaire.elements.namedItem('type').value;
        if (type) cible.searchParams.set('type', type);
        else cible.searchParams.delete('type');
      }
      location.assign(cible.toString());
    });
  }
  const boutonFiltres = document.querySelector('[data-testid="action-filtres"]');
  const panneau = document.getElementById('panneau-filtres');
  const mobile = matchMedia('(max-width: 900px)');
  const afficherFiltres = (ouvert) => {
    panneau.hidden = !ouvert;
    boutonFiltres.setAttribute('aria-expanded', String(ouvert));
  };
  if (meta.semblable) {
    afficherFiltres(false);
    boutonFiltres.hidden = true;
    const total = Number(meta.total || 0);
    const pluriel = total > 1 ? 's' : '';
    document.querySelector('[data-testid="recherche-compte"]').textContent =
      `${total} document${pluriel} semblable${pluriel}`;
  } else {
    panneau.dataset.testid = 'filtres';
    afficherFiltres(!mobile.matches);
    mobile.addEventListener('change', () => afficherFiltres(!mobile.matches));
    boutonFiltres.addEventListener('click', () => afficherFiltres(panneau.hidden));
  }

  // ---- Lignes de résultat ----------------------------------------------------
  const lignes = [];
  let apercuCourantId = null;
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
  const selectionner = (id, titre) => {
    if (!id) return;
    for (const resultat of lignes) {
      resultat.ligne.setAttribute('aria-selected', resultat.id === id ? 'true' : 'false');
    }
    const choisi = lignes.find((resultat) => resultat.id === id);
    if (choisi && apercuCourantId !== id) afficherApercu(choisi);
    selectionnerResultat(id, titre);
  };
  for (const ligne of document.querySelectorAll('.kg-resultat')) {
    const ancre = ligne.querySelector('a[href^="/documents/"]');
    if (!ancre) continue;
    const titre = (ancre.textContent || '').trim();
    const trouve = (ancre.getAttribute('href') || '').match(/^\/documents\/(\d+)$/);
    const idTestid = Number((ligne.dataset.testid || '').replace(/^resultat-/, ''));
    const id = trouve ? Number(trouve[1]) : (Number.isFinite(idTestid) && idTestid > 0 ? idTestid : liens[titre]);
    if (id === undefined || !Number.isFinite(Number(id)) || Number(id) <= 0) continue;
    const identifiant = Number(id);
    ancre.setAttribute('href', `/documents/${identifiant}`);
    ligne.dataset.testid = `resultat-${identifiant}`;
    ligne.setAttribute('role', 'option');
    ligne.setAttribute('tabindex', '0');
    if (!ligne.hasAttribute('aria-selected')) ligne.setAttribute('aria-selected', 'false');
    // Lot v5-chirurgie-1 : remplace le rectangle de papier vide par la miniature réelle
    // (`/documents/{id}/miniature`) ou, à défaut, l'icône du type de fichier.
    remplacerMedia(ligne, identifiant,
      String(meta.extensions?.[String(identifiant)] || ''),
      meta.miniatures?.[String(identifiant)] === true,
      titre);
    // Extrait RÉEL (pas le repli sur le titre) : le parcours mobile le nomme et le mesure.
    const extrait = ligne.querySelector('[data-extrait]');
    if (extrait) {
      extrait.classList.add('resultat-extrait');
      if (!(extrait.textContent || '').includes(titre)) extrait.dataset.testid = `extraits-${identifiant}`;
    }
    const metaLigne = ligne.querySelector('.resultat-meta');
    const chemin = metaLigne ? metaLigne.querySelector('[data-chemin-resultat]')?.textContent.trim() || '' : '';
    if (metaLigne) {
      metaLigne.dataset.testid = `recherche-chemin-${identifiant}`;
      metaLigne.dataset.colonne = 'type';
      metaLigne.title = chemin;
    }
    lignes.push({ id: identifiant, ligne, titre, chemin });
    // Case de sélection conservée mais masquée (c'est la ligne qui sélectionne).
    if (!ligne.querySelector(`[data-testid="coche-resultat-${identifiant}"]`)) {
      const coche = document.createElement('input');
      coche.type = 'checkbox';
      coche.hidden = true;
      coche.dataset.testid = `coche-resultat-${identifiant}`;
      coche.dataset.colonne = 'selection';
      ligne.appendChild(coche);
    }
    // Clic simple : sélectionne la ligne et met à jour l'aperçu de CETTE ligne. Le lien du titre
    // ne capte plus le clic simple sur ordinateur (double-clic ou Entrée ouvre la fiche) ; sur
    // téléphone, où le double-clic n'existe pas, le titre reste le geste d'ouverture.
    ligne.addEventListener('click', (evenement) => {
      if (evenement.target.closest('details.k-menu, button, form')) return;
      const lien = evenement.target.closest('a');
      if (lien) {
        if (evenement.detail === 0) return; // activation clavier : le lien navigue
        if (estTactile()) return;
        evenement.preventDefault();
      }
      selectionner(identifiant, titre);
      if (!estTactile()) {
        try { ligne.focus({ preventScroll: true }); } catch { /* focus refusé : la sélection reste posée */ }
      }
    });
    ligne.addEventListener('dblclick', (evenement) => {
      if (evenement.target.closest('details.k-menu, button, form')) return;
      evenement.preventDefault();
      window.location.assign(`/documents/${identifiant}`);
    });
    ligne.addEventListener('keydown', (evenement) => {
      if (evenement.target !== ligne) return;
      if (evenement.key === 'Enter') {
        evenement.preventDefault();
        window.location.assign(`/documents/${identifiant}`);
      } else if (evenement.key === ' ') {
        evenement.preventDefault();
        selectionner(identifiant, titre);
      }
    });
  }
  // Menus « … » natifs (<details class="k-menu">) : un seul ouvert à la fois, refermé au clic
  // extérieur ou sur Échap. Les entrées réelles (liens, formulaires, copie de lien) sont dans
  // le gabarit, dans la feuille de style unique kg.css.
  for (const detailMenu of document.querySelectorAll('details.k-menu')) {
    detailMenu.addEventListener('toggle', () => {
      if (!detailMenu.open) return;
      document.querySelectorAll('details.k-menu[open]').forEach((autre) => {
        if (autre !== detailMenu) autre.open = false;
      });
      const listeMenu = detailMenu.querySelector('.k-menu-liste');
      if (listeMenu) listeMenu.scrollIntoView({ block: 'nearest' });
    });
  }
  document.addEventListener('click', (evenement) => {
    for (const detailMenu of document.querySelectorAll('details.k-menu[open]')) {
      if (!detailMenu.contains(evenement.target)) detailMenu.open = false;
    }
  });

  // ---- Copier le lien d'un résultat ------------------------------------------
  const annonce = document.querySelector('[data-testid="recherche-annonce"]');
  const annoncer = (texte) => {
    if (annonce) annonce.textContent = texte;
  };
  const copierTexte = async (texte) => {
    try {
      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(texte);
        return true;
      }
    } catch {
      // Permission refusée : repli par sélection d'un champ temporaire.
    }
    const champCopie = document.createElement('textarea');
    champCopie.value = texte;
    champCopie.setAttribute('readonly', '');
    champCopie.style.position = 'fixed';
    champCopie.style.opacity = '0';
    document.body.appendChild(champCopie);
    champCopie.select();
    let copie = false;
    try { copie = document.execCommand('copy'); } catch { copie = false; }
    champCopie.remove();
    return copie;
  };
  for (const bouton of document.querySelectorAll('[data-copier-lien]')) {
    bouton.addEventListener('click', async (evenement) => {
      evenement.preventDefault();
      evenement.stopPropagation();
      const chemin = bouton.getAttribute('data-copier-lien') || '';
      const lien = new URL(chemin, location.origin).toString();
      const copie = await copierTexte(lien);
      annoncer(copie ? `Lien copié : ${lien}` : `Copie automatique impossible : ${lien}`);
      const detailMenu = bouton.closest('details.k-menu');
      if (detailMenu) detailMenu.open = false;
    });
  }

  // ---- Recherches récentes : sous le champ quand il est vide ou focalisé ------
  const champRecherche = document.querySelector('[data-testid="recherche-globale-champ"]');
  const recentes = document.querySelector('[data-testid="recherches-recentes"]');
  if (champRecherche && recentes) {
    const majRecentes = () => {
      recentes.hidden = champRecherche.value.trim() !== '';
    };
    champRecherche.addEventListener('focus', () => { recentes.hidden = false; });
    champRecherche.addEventListener('input', majRecentes);
    champRecherche.addEventListener('keydown', (evenement) => {
      if (evenement.key === 'Escape') recentes.hidden = true;
    });
    document.addEventListener('click', (evenement) => {
      if (!recentes.hidden && !recentes.contains(evenement.target) && evenement.target !== champRecherche) {
        recentes.hidden = true;
      }
    });
    majRecentes();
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

  // ---- Volet d'aperçu : le document de la ligne SÉLECTIONNÉE -----------------
  // Le gabarit porte l'exemple figé de la maquette ; le volet montre désormais le
  // document réellement sélectionné, ou dit qu'il n'y a rien à prévisualiser.
  const voletApercu = document.querySelector('main aside');
  const premierResultat = lignes.length > 0 ? lignes[0] : null;
  function afficherApercu(resultat) {
    if (!voletApercu || !resultat) return;
    voletApercu.dataset.testid = 'recherche-apercu';
    const entete = voletApercu.firstElementChild;
    if (entete) {
      const titre = document.createElement('span');
      titre.className = 'kg-fw-600 kg-flex-1 kg-minw-0 kg-ws-nowrap kg-overflow-hidden kg-ellipsis-ellipsis';
      titre.textContent = resultat.titre;
      titre.dataset.testid = 'details-recherche-titre';
      const chemin = document.createElement('span');
      chemin.dataset.testid = 'details-recherche-chemin';
      // Le chemin du dossier est relu en séparateurs `/` (le libellé de liste porte des chevrons).
      chemin.title = resultat.chemin.replace(/ › /g, '/').replace(/^Documents\//, '');
      chemin.textContent = chemin.title.replaceAll('_', ' ');
      // Gestes réels du volet : ouvrir la fiche du résultat sélectionné et télécharger son fichier.
      const actions = document.createElement('span');
      actions.className = 'kg-d-flex kg-gap-6px kg-ml-auto';
      const ouvrir = document.createElement('a');
      ouvrir.className = 'k-btn kg-h-26px kg-deco-none';
      ouvrir.href = `/documents/${resultat.id}`;
      ouvrir.textContent = 'Ouvrir';
      ouvrir.dataset.testid = 'details-recherche-ouvrir';
      const telecharger = document.createElement('a');
      telecharger.className = 'k-btn kg-h-26px kg-deco-none';
      telecharger.href = `/documents/${resultat.id}/fichier`;
      telecharger.dataset.icone = 'telecharger';
      telecharger.textContent = 'Télécharger';
      telecharger.dataset.testid = 'details-recherche-telecharger';
      actions.append(ouvrir, telecharger);
      entete.replaceChildren(titre, chemin, actions);
    }
    const zone = voletApercu.lastElementChild;
    if (!zone) return;
    const extension = String(meta.extensions?.[String(resultat.id)] || '').toLowerCase();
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
    const apercuServable = meta.apercus?.[String(resultat.id)] !== false;
    if (categorie !== 'inconnu' && apercuServable) {
      const racine = document.createElement('div');
      racine.className = 'visionneuse doc recherche-apercu-visionneuse';
      racine.dataset.testid = 'recherche-apercu-visionneuse';
      racine.setAttribute('data-visionneuse', '');
      racine.setAttribute('data-src', `/documents/${resultat.id}/apercu/fichier`);
      racine.setAttribute('data-categorie', categorie);
      racine.setAttribute('data-pages', '1');
      racine.setAttribute('data-titre', resultat.titre || '');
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
      racine.append(document.getElementById('outils-apercu').content.cloneNode(true), pages);
      zone.replaceChildren(racine);
      // Repères historiques (même miniature réelle, non affichée deux fois).
      if (meta.miniatures && meta.miniatures[String(resultat.id)] === true) {
        const apercu = document.createElement('img');
        apercu.src = `/documents/${resultat.id}/miniature`;
        apercu.alt = `Aperçu de ${resultat.titre}`;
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
      // Après le premier rendu (visionneuse.js initialise les éléments présents au chargement),
      // la sélection d'une autre ligne monte une nouvelle visionneuse par l'API exposée.
      if (typeof window.GedVisionneuse?.initialiser === 'function') {
        window.GedVisionneuse.initialiser(racine);
      }
    } else {
      message(categorie === 'inconnu' && extension
        ? 'Aperçu indisponible pour ce fichier ' + extension.toUpperCase() + '. Téléchargez-le pour le consulter.'
        : 'Aperçu indisponible pour ce document.', 'recherche-apercu-indisponible');
    }
    apercuCourantId = resultat.id;
  }
  if (voletApercu) {
    voletApercu.dataset.testid = 'recherche-apercu';
    if (premierResultat) afficherApercu(premierResultat);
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
  for (const bouton of document.querySelectorAll('.recherche-commandes button')) {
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
      const tri = url().searchParams.get('tri');
      if (tri === 'titre' || tri === 'date') bouton.textContent = tri === 'titre' ? 'Titre ▾' : 'Date ▾';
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

  const nombreFiltres = panneau.querySelectorAll('[data-testid$="-actif"]').length;
  if (nombreFiltres) boutonFiltres.textContent = `Filtres (${nombreFiltres})`;

  // La largeur est bornée par le CSS pour conserver une liste lisible.
  if (voletApercu && premierResultat) {
    const separateur = document.createElement('div');
    separateur.className = 'recherche-separateur';
    separateur.tabIndex = 0;
    separateur.setAttribute('role', 'separator');
    separateur.setAttribute('aria-label', 'Largeur de l’aperçu');
    separateur.setAttribute('aria-orientation', 'vertical');
    voletApercu.before(separateur);
    const redimensionner = (largeur) => {
      const pourcentage = largeur / voletApercu.parentElement.clientWidth * 100;
      voletApercu.style.width = `${pourcentage}%`;
    };
    separateur.addEventListener('pointerdown', (e) => separateur.setPointerCapture(e.pointerId));
    separateur.addEventListener('pointermove', (e) => {
      if (separateur.hasPointerCapture(e.pointerId)) {
        redimensionner(voletApercu.getBoundingClientRect().right - e.clientX);
      }
    });
    separateur.addEventListener('keydown', (e) => {
      if (!['ArrowLeft', 'ArrowRight'].includes(e.key)) return;
      e.preventDefault();
      redimensionner(voletApercu.offsetWidth + (e.key === 'ArrowLeft' ? 32 : -32));
    });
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
