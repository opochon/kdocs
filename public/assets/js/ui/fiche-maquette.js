/**
 * Fiche maquette (lot v5-brancher-fiche, passe 2) : la composition et les données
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
  // Repère lu par la couche de dépôt globale : déposer sur la fiche = nouvelle version du document.
  const principal = document.querySelector('main');
  if (principal && identifiant !== '') principal.setAttribute('data-document-id', identifiant);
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
  const csrf = document.querySelector('[data-testid="nom-fichier-form"] input[name="csrf"]');
  // Retour à l'écran d'origine : l'URL locale transmise par `?retour=`, sinon le contexte posé par
  // l'écran appelant dans sessionStorage (dossier, filtres, sélection, défilement). Seule une URL
  // locale sans `//` ni caractère de contrôle est acceptée ; sinon la bibliothèque du document.
  const retourLocal = (valeur) => {
    const texte = typeof valeur === 'string' ? valeur.trim() : '';
    if (texte === '' || !texte.startsWith('/') || texte.startsWith('//')) return '';
    if (/[\u0000-\u001f\u007f\\]/.test(texte)) return '';
    try {
      const u = new URL(texte, location.origin);
      if (u.origin !== location.origin) return '';
    } catch { return ''; }
    return texte;
  };
  const retourOrigine = () => {
    const direct = retourLocal(new URLSearchParams(location.search).get('retour'));
    if (direct !== '') return direct;
    try {
      const brut = sessionStorage.getItem('ged:fiche:origine');
      const origine = brut ? JSON.parse(brut) : null;
      if (origine && Number(origine.id) === Number(identifiant)) {
        const url = retourLocal(origine.url);
        if (url !== '') return url;
      }
    } catch { /* sessionStorage indisponible : repli sur la bibliothèque */ }
    return identifiant !== '' ? `/documents?doc=${identifiant}` : '/documents';
  };
  const urlRetour = retourOrigine();
  const boutonRetour = document.querySelector('[data-testid="fiche-retour"]');
  if (boutonRetour) boutonRetour.setAttribute('href', urlRetour);
  // Le parcours mobile nomme le geste « action-telecharger » : la fiche maquette porte le même bouton.
  const boutonTelecharger = document.querySelector('[data-testid="telecharger"]');
  if (boutonTelecharger) boutonTelecharger.setAttribute('data-testid', 'action-telecharger');

  // Dépôt global : la fiche est la destination « nouvelle version » de CE document.
  const racineFiche = document.querySelector('[data-testid="ecran-document"]');
  if (racineFiche && identifiant !== '') racineFiche.setAttribute('data-document-id', identifiant);

  // ---- Données réelles de l'en-tête et de l'onglet Propriétés ----------------
  // Le gabarit porte encore les textes de la maquette : le fournisseur expose les
  // valeurs réelles dans data-maquette-fiche et ce script les pose sur les éléments VISIBLES.
  // Les gabarits ne sont jamais retouchés à la main.
  const valeurOuTiret = (valeur) => {
    if (Array.isArray(valeur)) return valeur.length ? valeur.join(', ') : '—';
    const texte = (valeur === null || valeur === undefined) ? '' : String(valeur).trim();
    return texte !== '' ? texte : '—';
  };
  const enfantsTexte = (parent, texte) =>
    [...parent.children].find((enfant) => (enfant.textContent || '').trim() === texte) || null;

  if (typeof meta.titre === 'string' && meta.titre.trim() !== '') {
    const titre = document.querySelector('main h1');
    if (titre) titre.textContent = meta.titre;
    document.title = `${meta.titre} · K-GED`;

    // Aperçu réel : la miniature du document remplace la page de papier de la maquette.
    const zoneApercu = [...document.querySelectorAll('main div')].find((bloc) => {
      const style = bloc.getAttribute('style') || '';
      return style.includes('justify-content:center') && style.includes('overflow:auto');
    });
    // Le serveur a déjà posé l'aperçu réel (visionneuse Ged\Apercu) ou son repli titre/type :
    // on ne le remplace pas par une miniature. La miniature ne sert qu'aux anciens rendus.
    const apercuServeur = zoneApercu
      && (zoneApercu.querySelector('[data-visionneuse]') || zoneApercu.querySelector('[data-testid="apercu-repli"]'));
    if (zoneApercu && identifiant !== '' && !apercuServeur) {
      const indisponible = () => {
        const message = document.createElement('p');
        message.textContent = 'Aperçu indisponible pour ce document.';
        message.dataset.testid = 'apercu-fiche-indisponible';
        zoneApercu.replaceChildren(message);
      };
      if (meta.miniature === true) {
        const apercu = document.createElement('img');
        apercu.src = `/documents/${identifiant}/miniature`;
        apercu.alt = `Aperçu de ${meta.titre}`;
        apercu.dataset.testid = 'apercu-fiche-reel';
        // La miniature réelle est bornée à la zone d'aperçu.
        apercu.style.maxWidth = '100%';
        apercu.style.height = 'auto';
        apercu.addEventListener('error', indisponible);
        zoneApercu.replaceChildren(apercu);
      } else {
        // Pas de vignette en cache : on ne demande pas une image qui rendrait un 404.
        indisponible();
      }
    }

    // Fil d'Ariane : les segments viennent du dossier réel du document.
    const premierLien = document.querySelector('main a[href$="Main.dc.html"]');
    const fil = premierLien ? premierLien.parentElement : null;
    if (fil) {
      const dossier = (meta.dossier && meta.dossier !== '—') ? String(meta.dossier) : '';
      const parties = ['Documents'].concat(dossier !== '' ? dossier.split('/') : []);
      fil.textContent = '';
      parties.forEach((partie, index) => {
        if (index > 0) fil.append('›');
        const lien = document.createElement('a');
        lien.href = '/documents';
        lien.textContent = partie;
        fil.append(lien);
      });
    }

    // Statut et extraction réels : les pastilles figées disparaissent ou disent la vérité.
    for (const pastille of document.querySelectorAll('main div > span')) {
      const texte = (pastille.textContent || '').trim();
      if (texte === 'Validé' && meta.statut !== 'valide') {
        pastille.remove();
        continue;
      }
      if (texte.startsWith('Extrait par')) {
        const extraction = meta.extraction || {};
        if (extraction.active === true) {
          const par = extraction.par ? `Extrait par ${extraction.par}` : 'Extrait';
          pastille.textContent = extraction.jusqu_a ? `${par} jusqu’à ${extraction.jusqu_a}` : par;
        } else {
          pastille.remove();
        }
      }
    }

    // Onglet Propriétés : un champ = une valeur réelle (ou « — », jamais la maquette).
    const valeursChamps = {
      'Titre': valeurOuTiret(meta.titre),
      'Type': valeurOuTiret(meta.type),
      'Date': valeurOuTiret(meta.date),
      'Émetteur': valeurOuTiret(meta.emetteur),
      'Montant': valeurOuTiret(meta.montant),
      'Échéance': valeurOuTiret(meta.echeance),
      'Étiquettes': valeurOuTiret(meta.etiquettes),
    };
    for (const label of document.querySelectorAll('label.k-f')) {
      const libelle = (label.textContent || '').trim();
      const champ = label.querySelector('input');
      if (champ && Object.prototype.hasOwnProperty.call(valeursChamps, libelle)) {
        champ.value = valeursChamps[libelle];
      }
    }

    // Paires libellé / valeur (Dossier, Fichier, N° d'archive, Empreinte).
    const valeursPaires = {
      'Dossier': valeurOuTiret(meta.dossier_lisible),
      'Fichier': valeurOuTiret(meta.fichier),
      'N° d’archive': valeurOuTiret(meta.asn),
      'Empreinte': valeurOuTiret(meta.empreinte),
    };
    for (const bloc of document.querySelectorAll('main div')) {
      if (!(bloc.getAttribute('style') || '').includes('grid-template-columns:auto 1fr')) continue;
      const spans = [...bloc.children].filter((enfant) => enfant.tagName === 'SPAN');
      for (let index = 0; index + 1 < spans.length; index += 2) {
        const libelle = (spans[index].textContent || '').trim();
        if (Object.prototype.hasOwnProperty.call(valeursPaires, libelle)) {
          spans[index + 1].textContent = valeursPaires[libelle];
        }
      }
    }

    // Accès : « Droits hérités du dossier » nomme le dossier réel.
    for (const fort of document.querySelectorAll('main strong')) {
      if ((fort.parentElement?.textContent || '').includes('Droits hérités du dossier')) {
        fort.textContent = valeurOuTiret(meta.dossier_lisible);
      }
    }

    // Liens et notes réels de l'onglet « Liens et notes ».
    const panneauLiens = [...document.querySelectorAll('aside div')]
      .find((bloc) => (bloc.textContent || '').trim() === 'Documents liés')?.parentElement;
    if (panneauLiens) {
      const libelleLiens = enfantsTexte(panneauLiens, 'Documents liés');
      const libelleNotes = enfantsTexte(panneauLiens, 'Notes');
      if (libelleLiens) {
        for (const ancre of [...panneauLiens.children].filter((enfant) => enfant.tagName === 'A')) ancre.remove();
        let position = libelleLiens;
        for (const lien of (Array.isArray(meta.liens) ? meta.liens : [])) {
          if (!lien || typeof lien.url !== 'string' || lien.url === '') continue;
          const ancre = document.createElement('a');
          ancre.href = lien.url;
          ancre.textContent = (lien.titre || '').trim() || 'Document lié';
          ancre.dataset.testid = 'document-lien-reel';
          position.after(ancre);
          position = ancre;
        }
        if (position === libelleLiens) {
          const vide = document.createElement('span');
          vide.textContent = 'Aucun document lié.';
          position.after(vide);
        }
      }
      if (libelleNotes) {
        let suivant = libelleNotes.nextElementSibling;
        while (suivant !== null && suivant.getAttribute('data-testid') !== 'fiche-actions') {
          const apres = suivant.nextElementSibling;
          suivant.remove();
          suivant = apres;
        }
        const notes = Array.isArray(meta.notes) ? meta.notes : [];
        if (notes.length === 0) {
          const vide = document.createElement('span');
          vide.textContent = 'Aucune note.';
          libelleNotes.after(vide);
        }
        for (const note of notes) {
          if (!note) continue;
          const bloc = document.createElement('div');
          bloc.className = 'k-note';
          const auteur = (note.auteur || '').trim();
          const quand = (note.quand || '').trim();
          bloc.textContent = `${(note.texte || '').trim()}${auteur !== '' ? ' — ' + auteur : ''}${quand !== '' && quand !== '—' ? ', ' + quand : ''}`;
          libelleNotes.after(bloc);
        }
      }
    }
  }

  const corps = document.querySelector('[data-corps-fiche]');
  const bascule = document.querySelector('[data-bascule]');
  const menuMobile = document.querySelector('[data-menu-fiche]');
  if (corps && bascule && menuMobile) {
    const afficher = vue => {
      corps.dataset.corpsFiche = vue;
      for (const bouton of bascule.children) {
        bouton.setAttribute('aria-pressed', String(bouton.dataset.vue === vue));
      }
      if (vue === 'apercu') window.dispatchEvent(new Event('resize'));
    };
    afficher(new URLSearchParams(location.search).has('onglet') ? 'proprietes' : 'apercu');
    bascule.addEventListener('click', e => {
      if (e.target.dataset.vue) afficher(e.target.dataset.vue);
    });
    const fermer = () => menuMobile.setAttribute('aria-expanded', 'false');
    menuMobile.addEventListener('click', () => menuMobile.setAttribute('aria-expanded', String(menuMobile.getAttribute('aria-expanded') !== 'true')));
    document.addEventListener('click', e => {
      if (!menuMobile.contains(e.target)) fermer();
    });
    document.addEventListener('keydown', e => {
      if (e.key === 'Escape' && menuMobile.getAttribute('aria-expanded') === 'true') {
        fermer();
        menuMobile.focus();
      }
    });
    document.querySelector('[data-commandes-fiche]').addEventListener('click', e => {
      if (matchMedia('(max-width: 900px)').matches && e.target.closest('button')?.textContent.trim() === 'Nouvelle version') afficher('proprietes');
    }, true);
  }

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
  // L'onglet actif vient de l'URL (`?onglet=Versions`) : le gabarit de la maquette marque l'onglet par une
  // CLASSE, pas par un style en ligne — la détection sur `font-weight:600` ne voyait rien et le
  // panneau restait étiqueté « métadonnées » même sur l'onglet Versions.
  let actif = '';
  const ongletDemande = new URLSearchParams(window.location.search).get('onglet') || '';
  if (panneauParLibelle[ongletDemande]) actif = ongletDemande;
  for (const onglet of document.querySelectorAll('[role="tab"]')) {
    const libelle = (onglet.textContent || '').trim();
    if (ongletParLibelle[libelle]) onglet.dataset.testid = ongletParLibelle[libelle];
    onglet.setAttribute('aria-selected', String(libelle === (actif || 'Propriétés')));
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

  const autres = document.querySelector('#autres-onglets');
  if (autres) {
    const bouton = autres.previousElementSibling;
    autres.addEventListener('beforetoggle', e => {
      if (e.newState !== 'open') return;
      const cadre = bouton.getBoundingClientRect();
      autres.style.top = `${cadre.bottom}px`;
      autres.style.right = `${innerWidth - cadre.right}px`;
    });
    autres.addEventListener('click', () => {
      autres.hidePopover();
      const actions = document.querySelector('[data-testid="fiche-actions"]');
      if (actions) actions.open = true;
    });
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
      const versionCourante = typeof meta.version_courante === 'string' ? meta.version_courante : '';
      if (trouve[1] === 'copie') {
        action.dataset.testid = 'telecharger-copie-conflit';
        action.setAttribute('href', `/documents/${identifiant}?vue=classique`);
      } else if ((action.textContent || '').trim() === 'Télécharger' || trouve[1] === versionCourante) {
        action.setAttribute('href', `/documents/${identifiant}/versions/${trouve[1]}/fichier`);
        action.dataset.testid = `telecharger-version-${trouve[1]}`;
        if ((action.textContent || '').trim() !== 'Télécharger') action.textContent = 'Télécharger';
      } else {
        action.setAttribute('href', `/documents/${identifiant}?vue=classique`);
        action.dataset.testid = `action-version-${trouve[1]}`;
      }
      // Menu « … » de la ligne : le geste RESTAURER est un vrai POST (même route que l'ancien
      // écran), avec le jeton de la page. Jamais sur la version COURANTE : la restaurer sur
      // elle-même ne ferait que dupliquer le contenu courant.
      if (trouve[1] !== 'copie' && trouve[1] !== versionCourante
        && !ligne.querySelector('[data-testid^="version-menu-"]')) {
        const menuVersion = document.createElement('details');
        menuVersion.className = 'kg-menu kg-menu--ligne';
        const resume = document.createElement('summary');
        resume.className = 'k-btn kg-h-26px kg-p-0-6px';
        resume.dataset.testid = `version-menu-${trouve[1]}`;
        resume.textContent = '…';
        const liste = document.createElement('div');
        liste.className = 'kg-menu__liste';
        const formulaire = document.createElement('form');
        formulaire.method = 'post';
        formulaire.action = `/documents/${identifiant}/versions/${trouve[1]}/restaurer`;
        formulaire.className = 'kg-m-0';
        const jeton = document.createElement('input');
        jeton.type = 'hidden'; jeton.name = 'csrf'; jeton.value = csrf ? csrf.value : '';
        const restaurer = document.createElement('button');
        restaurer.type = 'submit';
        restaurer.dataset.testid = `restaurer-version-${trouve[1]}`;
        restaurer.textContent = `Restaurer v${trouve[1]}`;
        formulaire.append(jeton, restaurer);
        liste.append(formulaire);
        menuVersion.append(resume, liste);
        ligne.append(menuVersion);
      }
    }
  }

  // Copies de secours : VISIBLES dans Versions (le marqueur de compatibilité est masqué).
  // Le lecteur les voit ; seul un compte qui peut modifier reçoit le geste de récupération.
  if (panneau && panneauParLibelle[actif] === 'panneau-versions'
    && Array.isArray(meta.secours) && meta.secours.length > 0) {
    for (const ancien of document.querySelectorAll(
      '[data-testid="secours-copie"], [data-testid="secours-recuperer-form"], [data-testid="secours-recuperer"]')) {
      ancien.remove();
    }
    for (const copie of meta.secours) {
      if (!copie || typeof copie !== 'object') continue;
      const bloc = document.createElement('div');
      bloc.dataset.testid = 'secours-copie';
      bloc.style.cssText = 'display:flex;flex-direction:column;gap:6px;padding:8px 0;'
        + 'border-top:1px solid #e0e0e0;font-size:13px;color:#242424';
      const appareil = String(copie.appareil || copie.poste || '');
      const quand = String(copie.quand || '').slice(0, 16).replace('T', ' ');
      const titre = document.createElement('span');
      titre.textContent = `Copie de secours — ${appareil}${quand !== '' ? ' · ' + quand : ''}`;
      titre.style.fontWeight = '600';
      bloc.appendChild(titre);
      if (meta.peut_modifier === true) {
        const formulaire = document.createElement('form');
        formulaire.method = 'post';
        formulaire.action = `/documents/${identifiant}/secours/recuperer`;
        formulaire.dataset.testid = 'secours-recuperer-form';
        formulaire.style.cssText = 'display:flex;align-items:center;gap:8px';
        const csrfChamp = document.createElement('input');
        csrfChamp.type = 'hidden';
        csrfChamp.name = 'csrf';
        csrfChamp.value = csrf ? (csrf.value || '') : '';
        // L'identifiant de la copie : sans lui, le serveur répond « copie de secours : introuvable »
        // (défaut relevé par le parcours Édition du 09.12).
        const copieChamp = document.createElement('input');
        copieChamp.type = 'hidden';
        copieChamp.name = 'copie';
        copieChamp.value = String(copie.id || '');
        const confirmer = document.createElement('label');
        confirmer.style.cssText = 'display:flex;align-items:center;gap:4px';
        const caseAConfirmer = document.createElement('input');
        caseAConfirmer.type = 'checkbox';
        caseAConfirmer.name = 'confirmer';
        caseAConfirmer.value = '1';
        caseAConfirmer.required = true;
        caseAConfirmer.dataset.testid = 'secours-confirmer';
        confirmer.append(caseAConfirmer, document.createTextNode('Je confirme'));
        const bouton = document.createElement('button');
        bouton.type = 'submit';
        bouton.dataset.testid = 'secours-recuperer';
        bouton.textContent = 'Récupérer la copie';
        formulaire.append(csrfChamp, copieChamp, confirmer, bouton);
        bloc.appendChild(formulaire);
      }
      panneau.appendChild(bloc);
    }
  }

  // ---- Fil d'Ariane, ouverture sur le poste, favori --------------------------
  for (const ancre of document.querySelectorAll('a[href$="Main.dc.html"]')) {
    ancre.setAttribute('href', '/documents');
  }
  const ouverture = document.querySelector('[data-testid="action-ouvrir-poste"]');
  // Lot v5-zero-factice : le libellé et l'action dépendent du TYPE du fichier. Le serveur
  // (FournisseurFiche / Ged\Edition) dit « Ouvrir dans Word|Excel|PowerPoint » + lien kdocs://
  // pour un format éditable, sinon « Ouvrir » + aperçu. Le gabarit n'est pas retouché.
  const ouvertureMeta = meta.ouverture && typeof meta.ouverture === 'object' ? meta.ouverture : {};

  // Lot v5-edition-poste : pas de lien mort. Sans appareil appairé, ou si l'agent ne répond pas,
  // la fiche le dit et propose l'installation (Réglages › Appareils reliés).
  const offrirAgentFiche = () => {
    let zone = document.querySelector('[data-testid="agent-fiche-absent"]');
    if (!zone) {
      zone = document.createElement('div');
      zone.setAttribute('data-testid', 'agent-fiche-absent');
      zone.setAttribute('role', 'alert');
      zone.className = 'kg-alerte kg-alerte--info kg-d-flex kg-wrap-wrap kg-items-center kg-gap-8px';
      const titre = document.querySelector('main h1');
      if (titre && titre.parentElement) titre.parentElement.append(zone); else principal?.prepend(zone);
    }
    zone.replaceChildren();
    const texte = document.createElement('span');
    texte.textContent = ouvertureMeta.message
      || 'L’agent K-Docs n’est pas installé ou appairé sur ce compte : ouvrez « Réglages › Appareils reliés ».';
    const lien = document.createElement('a');
    lien.className = 'k-btn k-pri kg-fs-12px kg-ml-auto';
    lien.href = typeof ouvertureMeta.installer === 'string' && ouvertureMeta.installer !== ''
      ? ouvertureMeta.installer : '/reglages/appareils';
    lien.dataset.testid = 'agent-fiche-installer';
    lien.textContent = 'Installer l’agent';
    zone.append(texte, lien);
  };
  const ouvrirSurPosteFiche = (lien) => {
    let parti = false;
    window.addEventListener('blur', () => { parti = true; }, { once: true });
    document.addEventListener('visibilitychange', () => { if (document.hidden) parti = true; }, { once: true });
    location.assign(lien);
    window.setTimeout(() => {
      if (!parti && !document.hidden) {
        ouvertureMeta.message = 'L’agent K-Docs ne répond pas sur ce poste. Vérifiez qu’il est démarré, ou réinstallez-le.';
        offrirAgentFiche();
      }
    }, 1800);
  };

  for (const bouton of document.querySelectorAll('button')) {
    const libelle = (bouton.textContent || '').trim();
    const dansPoste = libelle.startsWith('Ouvrir dans');
    if (!dansPoste && libelle !== 'Ouvrir') continue;
    const poste = typeof ouvertureMeta.poste === 'boolean' ? ouvertureMeta.poste : dansPoste;
    const lien = (typeof ouvertureMeta.lien === 'string' && ouvertureMeta.lien !== '')
      ? ouvertureMeta.lien
      : (ouverture && ouverture.getAttribute('href')) || '';
    if (typeof ouvertureMeta.libelle === 'string' && ouvertureMeta.libelle.trim() !== '') {
      bouton.textContent = ouvertureMeta.libelle;
    }
    bouton.dataset.action = poste ? 'ouvrir-poste' : 'ouvrir-apercu';
    // Le geste est toujours intercepté : même si l'élément devient un lien (repli classique),
    // aucun `kdocs://` mort n'est suivi quand l'agent manque.
    const auClic = (action) => (evenement) => {
      evenement.preventDefault();
      action();
    };
    if (poste && ouvertureMeta.agent === false) {
      bouton.addEventListener('click', auClic(offrirAgentFiche));
    } else if (poste && lien !== '') {
      bouton.addEventListener('click', auClic(() => ouvrirSurPosteFiche(lien)));
    } else if (lien !== '') {
      bouton.addEventListener('click', auClic(() => location.assign(lien)));
    } else {
      bouton.addEventListener('click', classique);
    }
  }

  // Badge VISIBLE « Ouvert par X sur POSTE depuis HH:MM » : le serveur le rend dans
  // data-maquette-fiche (ouverture_active), le gabarit n'est pas retouché.
  const active = meta.ouverture_active && typeof meta.ouverture_active === 'object' ? meta.ouverture_active : null;
  if (active && String(active.auteur || '') !== '' && !document.querySelector('[data-testid="document-ouverture-visible"]')) {
    const heure = (String(active.depuis || '').match(/\b(\d{2}):(\d{2})/) || [])[0] || '';
    const badge = document.createElement('span');
    badge.className = 'kg-badge kg-badge--warn';
    badge.setAttribute('data-testid', 'document-ouverture-visible');
    badge.textContent = (active.abandonnee ? 'Peut-être abandonné — ' : '')
      + 'Ouvert par ' + String(active.auteur) + ' sur ' + String(active.poste)
      + (heure ? ' depuis ' + heure : '');
    const titre = document.querySelector('main h1');
    if (titre) titre.after(badge);
  }

  // Conflit visible : une version parallèle est signalée, jamais muette.
  if (Array.isArray(meta.conflits) && meta.conflits.length > 0
      && !document.querySelector('[data-testid="fiche-conflit-visible"]')) {
    const premier = meta.conflits[0] || {};
    const alerte = document.createElement('div');
    alerte.className = 'kg-alerte kg-alerte--erreur kg-d-flex kg-wrap-wrap kg-items-center kg-gap-8px';
    alerte.setAttribute('role', 'alert');
    alerte.setAttribute('data-testid', 'fiche-conflit-visible');
    const texte = document.createElement('span');
    texte.textContent = 'Version parallèle à comparer'
      + (premier.auteur ? ' — déposée par ' + String(premier.auteur) : '')
      + (premier.quand ? ' le ' + String(premier.quand) : '') + '.';
    const lien = document.createElement('a');
    lien.className = 'k-btn kg-fs-12px kg-ml-auto kg-border-1px-solid-var-kg-danger kg-c-var-kg-danger';
    lien.href = '/documents/' + identifiant + '/conflit';
    lien.dataset.testid = 'fiche-conflit-ouvrir';
    lien.textContent = 'Comparer';
    alerte.append(texte, lien);
    const titre = document.querySelector('main h1');
    if (titre && titre.parentElement) titre.parentElement.after(alerte);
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
    if (testid === 'action-partager') bouton.dataset.icone = 'partager';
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
        const confirmation = document.createElement('label');
        confirmation.style.cssText = 'display:flex;align-items:center;gap:6px;padding:4px 8px;font-size:13px';
        const caseSceller = document.createElement('input');
        caseSceller.type = 'checkbox';
        caseSceller.setAttribute('data-testid', 'document-confirmer-scellement');
        confirmation.append(caseSceller, document.createTextNode('Je confirme le scellement (horodatage)'));
        boite.append(confirmation);
        const sceller = document.createElement('button');
        sceller.type = 'button';
        sceller.textContent = 'Sceller (horodatage)';
        sceller.setAttribute('data-testid', 'document-sceller');
        sceller.addEventListener('click', () => {
          fermerMenu();
          const formulaire = document.createElement('form');
          formulaire.method = 'post';
          formulaire.action = `/documents/${identifiant}/sceller`;
          const jeton = document.createElement('input');
          jeton.type = 'hidden';
          jeton.name = 'csrf';
          jeton.value = csrf ? csrf.value : '';
          formulaire.appendChild(jeton);
          document.body.appendChild(formulaire);
          formulaire.submit();
        });
        boite.append(sceller);
        const cible = url();
        cible.searchParams.set('onglet', 'Versions');
        boite.append(lienMenu(cible.toString(), 'Historique des versions', 'action-historique-versions'));
        boite.append(lienMenu(`/documents/${identifiant}?vue=classique#p-4`, 'Notes', 'action-notes'));
        boite.append(lienMenu(`/documents/${identifiant}?vue=classique#p-5`, 'Liens', 'action-liens'));
        boite.append(lienMenu(`/documents/${identifiant}?vue=classique#p-7`, 'Relations', 'action-relations'));
        boite.append(lienMenu(urlRetour, 'Retour à la bibliothèque', 'action-retour'));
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
    // Un document SCELLE n'offre plus de nouvelle version (le serveur refuse de toute façon).
    if (libelle === 'Nouvelle version' && meta.archivage && meta.archivage.scelle === true) {
      bouton.remove();
      continue;
    }
    // Repère historique du geste (le même que celui du menu « … »).
    if (libelle === 'Nouvelle version') {
      bouton.dataset.testid = 'action-nouvelle-version';
      // Repère de la fiche historique, posé sur l'enveloppe VISIBLE du bouton (pas dans un volet fermé).
      if (bouton.parentElement && !bouton.parentElement.hasAttribute('data-nouvelle-version')) {
        const enveloppe = document.createElement('span');
        enveloppe.setAttribute('data-nouvelle-version', '');
        enveloppe.setAttribute('data-testid', 'document-nouvelle-version');
        bouton.parentElement.insertBefore(enveloppe, bouton);
        enveloppe.appendChild(bouton);
      }
    }
    const cible = routes[libelle];
    if (cible !== null) bouton.addEventListener('click', () => location.assign(cible));
    else if (libelle === 'Nouvelle version') {
      bouton.addEventListener('click', () => {
        // Le bouton « Nouvelle version » OUVRE le formulaire réel de dépôt et l'amène à l'écran.
        // Avant, il basculait vers `?vue=classique` : sur la fiche maquette, rien ne semblait se
        // passer (constat 2 de la recette). Le geste reste le même formulaire, jamais un second.
        const dialogue = document.querySelector('[data-testid="dialogue-nouvelle-version"]');
        if (dialogue instanceof HTMLDetailsElement || dialogue instanceof HTMLElement) {
          if (dialogue instanceof HTMLDetailsElement) dialogue.open = true;
          dialogue.setAttribute('open', '');
          dialogue.scrollIntoView({ block: 'center', behavior: 'smooth' });
          const champ = dialogue.querySelector('input[type="file"]');
          if (champ instanceof HTMLElement) champ.focus({ preventScroll: true });
          return;
        }
        // Le bloc « Plus d'actions » vit dans l'onglet Propriétés : depuis un autre onglet, on y
        // revient au lieu de basculer sur l'ancien écran.
        const cible = url();
        cible.searchParams.set('onglet', 'Propriétés');
        location.assign(cible.toString());
      });
    }
    else bouton.addEventListener('click', classique);
  }

  // Actions avancées de la vue complète.
  for (const bouton of document.querySelectorAll('button')) {
    const libelle = (bouton.textContent || '').trim();
    if (bouton.dataset.action || bouton.dataset.bsToggle) continue;
    if (libelle === "Gérer l’accès" || libelle === 'Lier un document') {
      bouton.dataset.action = 'vue-classique';
      bouton.addEventListener('click', classique);
    }
  }

  // Zoom de l'aperçu (geste local, aucune donnée). Quand le serveur a posé la visionneuse
  // réelle, c'est elle qui zoome les pages : on ne transforme pas son conteneur.
  const zone = document.querySelector('[data-outils-fiche]')?.nextElementSibling || [...document.querySelectorAll('div')].find((element) =>
    (element.getAttribute('style') || '').includes('justify-content:center')
    && (element.getAttribute('style') || '').includes('overflow:auto'));
  const visionneuseServeur = zone ? zone.querySelector('[data-visionneuse]') : null;
  const piece = zone && !visionneuseServeur ? zone.firstElementChild : null;
  let zoom = 1;
  const appliquerZoom = () => {
    if (piece) piece.style.transform = `scale(${zoom})`;
    if (piece) piece.style.transformOrigin = 'top center';
  };
  if (!visionneuseServeur) {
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
  }

  // Liens de maquette : notes, liens et versions passent par la vue complète.
  for (const ancre of document.querySelectorAll('a[href="#"]')) {
    ancre.setAttribute('href', `/documents/${identifiant}?vue=classique`);
  }

  // ---- Filet de sécurité : aucun bouton visible sans mécanisme ----------------
  // Les commandes de l'en-tête commun (recherche, notifications, compte) ne sont pas
  // des gestes de la fiche : les marquer ici changerait le cadre commun (R10).
  for (const bouton of document.querySelectorAll('button')) {
    if (bouton.closest('header, form') || bouton.dataset.action || bouton.dataset.bsToggle || bouton.getAttribute('role') === 'tab') continue;
    bouton.dataset.action = 'vue-classique';
    bouton.addEventListener('click', classique);
  }
})();
