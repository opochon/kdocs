/**
 * Partages de la maquette (lot v5-brancher-fiche, passe 2) : les onglets changent la
 * source côté serveur (`?onglet=…`) ; ce script porte les gestes et remet les
 * repères des parcours (data-testid) sur les éléments VISIBLES :
 *   - compteurs réels des onglets et lien de chaque ligne ;
 *   - menu « … » de ligne (ouvrir, télécharger, renvoyer, révoquer, masquer) ;
 *   - barre de commandes agissant sur la ligne sélectionnée ;
 *   - filtre par partageur (route réelle `?partageur=`) et retours nommés.
 * Les métadonnées viennent de `data-maquette-partages` ; aucun identifiant n'est
 * déduit du texte du navigateur.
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
  const meta = lireJson('[data-maquette-partages]', 'data-maquette-partages');
  const rows = Array.isArray(meta.rows) ? meta.rows : [];
  const compteurs = meta.compteurs || {};
  const csrf = String(meta.csrf || '');
  const url = () => new URL(location.href);

  // ---- Menu d'actions commun -------------------------------------------------
  let menuOuvert = null;
  let boutonMenu = null;
  const fermerMenu = () => {
    if (menuOuvert === null) return;
    boutonMenu.setAttribute('aria-expanded', 'false');
    boutonMenu = null;
    menuOuvert.remove();
    menuOuvert = null;
  };
  document.addEventListener('click', (evenement) => {
    if (menuOuvert !== null && !menuOuvert.contains(evenement.target)) fermerMenu();
  });
  document.addEventListener('keydown', (evenement) => {
    if (evenement.key === 'Escape' && menuOuvert) {
      boutonMenu.focus();
      fermerMenu();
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
    if (menuOuvert !== null && bouton.getAttribute('aria-expanded') === 'true') {
      fermerMenu();
      return;
    }
    fermerMenu();
    const boite = document.createElement('div');
    boite.className = 'menu-maquette kg-menu__liste kg-partages-menu';
    bouton.setAttribute('aria-expanded', 'true');
    boutonMenu = bouton;
    contenu(boite);
    document.body.append(boite);
    positionner(boite, bouton);
    menuOuvert = boite;
    boite.querySelector('a, button')?.focus({ preventScroll: true });
  };
  const lienMenu = (href, libelle, testid) => {
    const a = document.createElement('a');
    a.href = href;
    a.textContent = libelle;
    if (testid) a.dataset.testid = testid;
    return a;
  };
  const formulairePost = (action, libelle, testid) => {
    const formulaire = document.createElement('form');
    formulaire.method = 'post';
    formulaire.action = action;
    const jeton = document.createElement('input');
    jeton.type = 'hidden';
    jeton.name = 'csrf';
    jeton.value = csrf;
    const bouton = document.createElement('button');
    bouton.type = 'submit';
    bouton.textContent = libelle;
    if (testid) bouton.dataset.testid = testid;
    formulaire.append(jeton, bouton);
    return formulaire;
  };

  // ---- Onglets : compteurs réels et gestes -----------------------------------
  const onglets = {
    'avec moi': 'avec-moi',
    'par moi': 'par-moi',
    'liens publics': 'liens-publics',
  };
  const ongletCourant = ['avec-moi', 'par-moi', 'liens-publics'].includes(String(meta.onglet))
    ? String(meta.onglet)
    : 'avec-moi';
  const boutonsOnglets = [...document.querySelectorAll('[role="tablist"] button.k-tab')];
  for (const bouton of boutonsOnglets) {
    const texte = (bouton.textContent || '').trim().toLowerCase();
    for (const [libelle, onglet] of Object.entries(onglets)) {
      if (!texte.startsWith(libelle)) continue;
      bouton.dataset.testid = `onglet-partages-${onglet}`;
      const nombre = Number(compteurs[onglet] || 0);
      const nom = libelle.charAt(0).toUpperCase() + libelle.slice(1);
      bouton.textContent = `${nom} (${nombre})`;
      const estActif = onglet === ongletCourant;
      bouton.setAttribute('aria-selected', estActif ? 'true' : 'false');
      bouton.setAttribute('tabindex', estActif ? '0' : '-1');
      bouton.classList.toggle('kg-actif', estActif);
      bouton.addEventListener('keydown', (e) => {
        if (!['ArrowLeft', 'ArrowRight'].includes(e.key)) return;
        e.preventDefault();
        const index = boutonsOnglets.indexOf(bouton) + (e.key === 'ArrowRight' ? 1 : -1);
        boutonsOnglets[(index + boutonsOnglets.length) % boutonsOnglets.length].focus();
      });
      bouton.addEventListener('click', () => {
        const cible = url();
        cible.searchParams.set('onglet', onglet);
        cible.searchParams.delete('partageur');
        location.assign(cible.toString());
      });
      break;
    }
  }
  if (ongletCourant === 'par-moi') {
    document.querySelector('main [data-droit]').textContent = 'Droit accordé';
    document.querySelector('main [data-personne]').textContent = 'Partagé avec';
  }

  // ---- Lignes : liens réels, sélection, menu d'actions -----------------------
  // Deux partages peuvent concerner le même document. Conserver la ligne
  // de la source filtrée pour viser le bon destinataire dans le menu.
  const lignes = [];
  document.querySelectorAll('.kg-cols-partages.k-row').forEach((ligne, index) => {
    const infos = rows[index];
    const identifiant = Number(infos?.document);
    const ancre = ligne.querySelector('a');
    if (!ancre || !(identifiant > 0)) return;
    ancre.href = `/documents/${identifiant}`;
    ancre.dataset.testid = `partage-document-${identifiant}`;
    ligne.dataset.testid = `partage-ligne-${identifiant}`;
    lignes.push({ id: identifiant, ligne, infos });
  });

  let selection = null;
  const selectionner = (choix) => {
    selection = choix;
    for (const rangee of lignes) {
      const active = rangee === selection;
      rangee.ligne.classList.toggle('maquette-ligne-selectionnee', active);
      rangee.ligne.classList.toggle('kg-row--sel', active);
    }
    for (const bouton of document.querySelectorAll('[data-partage-commande]')) {
      bouton.disabled = !selection;
      bouton.setAttribute('aria-disabled', String(!selection));
    }
  };
  const masquer = (rangee) => {
    rangee.ligne.style.display = 'none';
    if (selection === rangee) selectionner(null);
  };

  for (const rangee of lignes) {
    for (const bouton of rangee.ligne.querySelectorAll('button')) {
      if (!(bouton.getAttribute('aria-label') || '').includes('actions')) continue;
      bouton.dataset.testid = `menu-partage-${rangee.id}`;
      bouton.dataset.action = 'menu-partage';
      bouton.addEventListener('click', (evenement) => {
        evenement.preventDefault();
        evenement.stopPropagation();
        const infos = rangee.infos;
        menu(bouton, (boite) => {
          boite.append(lienMenu(`/documents/${rangee.id}`, 'Ouvrir', `partage-${rangee.id}-ouvrir`));
          boite.append(lienMenu(`/documents/${rangee.id}/fichier`, 'Télécharger', `partage-${rangee.id}-telecharger`));
          if (infos.onglet === 'par-moi' && infos.courriel === true && Number(infos.id) > 0) {
            boite.append(formulairePost(`/partages-courriels/${Number(infos.id)}/renvoyer`, 'Renvoyer', `partage-${rangee.id}-renvoyer`));
            boite.append(formulairePost(`/partages-courriels/${Number(infos.id)}/revoquer`, 'Révoquer', `partage-${rangee.id}-revoquer`));
          } else {
            const boutonMasquer = document.createElement('button');
            boutonMasquer.type = 'button';
            boutonMasquer.textContent = 'Masquer';
            boutonMasquer.dataset.testid = `partage-${rangee.id}-masquer`;
            boutonMasquer.addEventListener('click', () => {
              fermerMenu();
              masquer(rangee);
            });
            boite.append(boutonMasquer);
          }
          boite.append(lienMenu(`/documents/${rangee.id}?vue=classique`, 'Partager / courriel…', `partage-${rangee.id}-partager`));
        });
      });
    }
    rangee.ligne.tabIndex = 0;
    const basculer = () => selectionner(selection === rangee ? null : rangee);
    rangee.ligne.addEventListener('keydown', e => {
      if (e.target === rangee.ligne && e.key === ' ') {
        e.preventDefault();
        basculer();
      }
    });
    rangee.ligne.addEventListener('click', (evenement) => {
      if (evenement.target.closest('a, button, form, input')) return;
      basculer();
    });
  }

  // ---- Barre de commandes ----------------------------------------------------
  const commandes = [
    ['Ouvrir', 'partages-ouvrir', (id) => location.assign(`/documents/${id}`)],
    ['Télécharger', 'partages-telecharger', (id) => location.assign(`/documents/${id}/fichier`)],
    ['Ajouter à Mon espace', 'partages-ajouter', (id) => {
      const formulaire = document.createElement('form');
      formulaire.method = 'post';
      formulaire.action = `/documents/${id}/favori`;
      const jeton = document.createElement('input');
      jeton.type = 'hidden';
      jeton.name = 'csrf';
      jeton.value = csrf;
      formulaire.append(jeton);
      document.body.append(formulaire);
      formulaire.submit();
    }],
    ['Masquer', 'partages-masquer', () => masquer(selection)],
  ];
  for (const bouton of document.querySelectorAll('.kg-partages-actions .k-btn')) {
    const texte = (bouton.textContent || '').trim();
    const trouve = commandes.find(([libelle]) => texte === libelle);
    if (trouve) {
      const [, testid, action] = trouve;
      bouton.dataset.testid = testid;
      bouton.dataset.action = 'partage-commande';
      bouton.dataset.partageCommande = '1';
      bouton.addEventListener('click', () => {
        if (selection) action(selection.id);
      });
      continue;
    }
    if (texte.startsWith('Filtrer')) {
      const filtre = url().searchParams.get('partageur');
      if (filtre) bouton.textContent = `Filtrer : ${filtre} ▾`;
      bouton.dataset.testid = 'partages-filtre';
      bouton.dataset.action = 'filtre-partages';
      bouton.addEventListener('click', (evenement) => {
        evenement.stopPropagation();
        menu(bouton, (boite) => {
          const base = url();
          base.searchParams.delete('partageur');
          boite.append(lienMenu(base.toString(), 'Tous les partageurs'));
          for (const partageur of (Array.isArray(meta.partageurs) ? meta.partageurs : [])) {
            const lien = url();
            lien.searchParams.set('partageur', String(partageur));
            boite.append(lienMenu(lien.toString(), String(partageur)));
          }
        });
      });
    }
  }
  selectionner(null);

  // ---- État vide et retours nommés -------------------------------------------
  if (lignes.length === 0) {
    const vide = document.querySelector('[data-testid="partages-vide"]');
    // Le marqueur de compatibilité est rendu AVANT le gabarit : sans ce déplacement il
    // s'afficherait au-dessus de l'en-tête commun. Il appartient à la liste des partages.
    const liste = [...document.querySelectorAll('main div')]
      .find((bloc) => /overflow:auto/.test(bloc.getAttribute('style') || '')
        || /kg-overflow-auto/.test(bloc.className || '')) || null;
    if (vide) {
      vide.removeAttribute('hidden');
      vide.setAttribute('style', 'display:block;padding:24px 16px;color:#616161;text-align:center');
      if (liste) liste.append(vide);
    }
  }
  const parametres = url().searchParams;
  if (parametres.get('renvoye') === '1') {
    const avis = document.createElement('div');
    avis.className = 'maquette-flash';
    avis.dataset.testid = 'partages-renvoye';
    avis.textContent = 'Le courriel de partage a été renvoyé.';
    document.body.append(avis);
  }
  if (parametres.get('revoque') === '1') {
    const avis = document.createElement('div');
    avis.className = 'maquette-flash';
    avis.dataset.testid = 'partages-revoque';
    avis.textContent = 'Le partage est révoqué ; le lien ne s’ouvre plus.';
    document.body.append(avis);
  }

  // ---- Filet de sécurité : aucun bouton visible sans mécanisme ----------------
  for (const bouton of document.querySelectorAll('main button')) {
    if (bouton.closest('form') || bouton.dataset.action || bouton.dataset.bsToggle || bouton.getAttribute('role') === 'tab') continue;
    bouton.dataset.action = 'vue-classique';
    bouton.addEventListener('click', () => {
      const destination = url();
      destination.searchParams.set('vue', 'classique');
      location.assign(destination.toString());
    });
  }
})();
