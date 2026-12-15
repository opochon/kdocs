/**
 * Menu contextuel UNIQUE de K-GED (lot dc-contextuel).
 *
 * Un seul composant, chargé par le cadre commun (pied.twig), réutilisé sur :
 *   - les lignes et vignettes de Documents (dossiers ET documents) ;
 *   - les nœuds de la Bibliothèque (arbre) ;
 *   - les lignes de Recherche, la file À traiter, la Corbeille, Partagés avec moi ;
 *   - le fond vide de la liste Documents (Nouveau dossier, Importer, Coller, Actualiser).
 *
 * Le clic droit sur un objet ouvre NOTRE menu et empêche celui du navigateur ; la touche Menu
 * et Maj+F10 l'ouvrent au clavier. Flèches, Début/Fin, Échap et Tab sont pris en charge, et le
 * focus est rendu à l'objet à la fermeture. Le serveur (`GET /explorateur/menu`) décide des
 * entrées et des raisons de désactivation ; ce module ne fait qu'afficher et appeler les routes
 * réelles de la GED (aucune action inventée).
 */
(() => {
  if (window.__gedMenuContextuel) return;
  window.__gedMenuContextuel = true;

  const SELECTEUR_OBJET = '[data-ged-id], [data-ligne-arbre], .ligne-dossier, .tuile-dossier, '
    + '.kg-resultat[data-testid^="resultat-"], [data-testid^="file-item-"], '
    + '[data-testid^="corbeille-document-"], [data-testid="ecran-partages"] .k-row';
  const SELECTEUR_FOCUS = SELECTEUR_OBJET;

  let menuOuvert = null;
  let donneesMenu = null;
  let declencheurMenu = null;
  let dernierDeclencheur = null;
  let compteurOuverture = 0;
  let ouvertureClavierAt = 0;

  const texte = (valeur) => (valeur === null || valeur === undefined ? '' : String(valeur));
  const estDocuments = () => Boolean(document.querySelector('[data-testid="ecran-documents"]'));

  function contexteEcran() {
    if (document.querySelector('[data-testid="ecran-recherche"]')) return 'recherche';
    if (document.querySelector('[data-testid="ecran-a-traiter"]')) return 'atraiter';
    if (document.querySelector('[data-testid="ecran-corbeille"]')) return 'corbeille';
    if (document.querySelector('[data-testid="ecran-partages"]')) return 'partages';
    return 'documents';
  }

  /** Identifiants cochés de Documents, seulement si l'objet visé fait partie de la sélection. */
  function idsSelection(docEl, id) {
    if (!estDocuments()) return [id];
    const cases = [...document.querySelectorAll('input[data-case]:checked')]
      .map((c) => Number(c.dataset.case || c.value || 0))
      .filter((n) => n > 0);
    if (cases.length > 1) {
      const coche = docEl.querySelector('input[type="checkbox"]');
      if (coche && coche.checked) return [...new Set(cases)];
    }
    return [id];
  }

  function identifiantDocument(el) {
    const m = (el.getAttribute('data-testid') || '').match(/^resultat-(\d+)$/);
    if (m) return Number(m[1]);
    const ancre = el.querySelector('a[href^="/documents/"]');
    if (ancre) {
      const t = (ancre.getAttribute('href') || '').match(/^\/documents\/(\d+)/);
      if (t) return Number(t[1]);
    }
    return 0;
  }

  function resoudreCible(element) {
    if (!(element instanceof Element)) return null;
    if (element.closest('[data-testid="menu-contextuel"], dialog')) return null;

    const docEl = element.closest('[data-ged-id]');
    if (docEl) {
      const id = Number(docEl.dataset.gedId || 0);
      if (id > 0) {
        const ids = idsSelection(docEl, id);
        return { type: 'document', ids, sourceEl: docEl, multi: ids.length > 1 };
      }
    }

    const dossierEl = element.closest('[data-ligne-arbre], .ligne-dossier, .tuile-dossier');
    if (dossierEl) {
      return {
        type: 'dossier',
        dossier: dossierEl.getAttribute('data-chemin') || dossierEl.dataset.chemin || '',
        sourceId: Number(dossierEl.getAttribute('data-source-id') || 1) || 1,
        sourceEl: dossierEl,
      };
    }

    const resultat = element.closest('.kg-resultat[data-testid^="resultat-"]');
    if (resultat && !resultat.closest('aside')) {
      const id = identifiantDocument(resultat);
      if (id > 0) return { type: 'document', ids: [id], sourceEl: resultat, contexte: 'recherche' };
    }

    const fileEl = element.closest('[data-testid^="file-item-"]');
    if (fileEl) {
      const m = (fileEl.getAttribute('data-testid') || '').match(/(\d+)$/);
      const id = Number(fileEl.dataset.id || (m ? m[1] : 0));
      if (id > 0) return { type: 'document', ids: [id], sourceEl: fileEl, contexte: 'atraiter' };
    }

    const corbeilleEl = element.closest('[data-testid^="corbeille-document-"]');
    if (corbeilleEl) {
      const m = (corbeilleEl.getAttribute('data-testid') || '').match(/(\d+)$/);
      const id = Number(corbeilleEl.dataset.id || (m ? m[1] : 0));
      if (id > 0) return { type: 'corbeille', ids: [id], sourceEl: corbeilleEl };
    }

    const partageEl = element.closest('[data-testid="ecran-partages"] .k-row');
    if (partageEl) {
      const ancre = partageEl.querySelector('a[href^="/documents/"]');
      const t = ancre ? (ancre.getAttribute('href') || '').match(/^\/documents\/(\d+)/) : null;
      if (t) return { type: 'document', ids: [Number(t[1])], sourceEl: partageEl, contexte: 'partages' };
    }

    if (estDocuments()) {
      const zone = element.closest('[role="grid"], .kg-tiles-grid, [data-testid="explorateur-vide"]');
      if (zone && !element.closest('tr, .k-row, .kg-tile, [data-ged-id], [data-ligne-arbre], .ligne-dossier, .tuile-dossier, button, a, input, select, textarea, label, [role="treeitem"]')) {
        const dossier = new URL(location.href).searchParams.get('dossier') || '';
        return { type: 'fond', dossier, sourceEl: zone };
      }
    }

    return null;
  }

  /* ------------------------------------------------------------------ jeton CSRF et requêtes */

  async function jeton() {
    const reponse = await fetch('/explorateur/jeton', {
      credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store',
    });
    if (!reponse.ok) throw new Error('jeton de sécurité indisponible');
    const donnees = await reponse.json();
    if (!donnees || typeof donnees.csrf !== 'string' || donnees.csrf === '') {
      throw new Error('jeton de sécurité absent');
    }
    return donnees.csrf;
  }

  async function requetePost(url, parametres) {
    const csrf = await jeton();
    const corps = new URLSearchParams();
    for (const [cle, valeur] of parametres || []) corps.append(cle, texte(valeur));
    const reponse = await fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
        'X-CSRF-Token': csrf,
      },
      body: corps.toString(),
    });
    const genre = reponse.headers.get('content-type') || '';
    const donnees = genre.includes('application/json') ? await reponse.json().catch(() => null) : null;
    if (!reponse.ok) {
      const cause = donnees && donnees.cause ? donnees.cause : 'refus ' + reponse.status;
      throw new Error(cause);
    }
    return donnees;
  }

  /* ------------------------------------------------------------------ retour nommé et dialogues */

  function afficherErreur(message, testid = 'menu-contextuel-erreur', lien = '', libelleLien = '') {
    const alerte = document.createElement('div');
    alerte.className = 'kg-menu-contextuel__erreur';
    alerte.setAttribute('role', 'alert');
    alerte.setAttribute('data-testid', testid);
    const span = document.createElement('span');
    span.textContent = message;
    alerte.appendChild(span);
    if (lien && libelleLien) {
      const a = document.createElement('a');
      a.href = lien;
      a.className = 'kg-menu-contextuel__erreur-lien';
      a.textContent = libelleLien;
      alerte.appendChild(a);
    }
    document.body.appendChild(alerte);
  }

  function ouvrirDialogue(dialogue) {
    if (typeof dialogue.showModal === 'function') {
      if (!dialogue.open) dialogue.showModal();
    } else {
      dialogue.setAttribute('open', '');
    }
    dialogue.addEventListener('close', () => dialogue.remove());
    return dialogue;
  }

  function dialogueBase(testid, titre) {
    const dialogue = document.createElement('dialog');
    dialogue.className = 'kg-dialogue kg-dialogue--menu';
    dialogue.setAttribute('data-testid', testid);
    const formulaire = document.createElement('form');
    formulaire.className = 'kg-d-flex kg-dir-column kg-gap-12px kg-m-0';
    const heading = document.createElement('h2');
    heading.className = 'kg-dialogue__titre kg-m-0 kg-fs-16px kg-fw-600';
    heading.textContent = titre;
    formulaire.appendChild(heading);
    dialogue.appendChild(formulaire);
    document.body.appendChild(dialogue);
    ouvrirDialogue(dialogue);
    return { dialogue, formulaire };
  }

  function actionsDialogue(formulaire, testidAnnuler, testidValider, libelleValider = 'Valider') {
    const actions = document.createElement('div');
    actions.className = 'kg-dialogue__actions kg-d-flex kg-gap-8px';
    const annuler = document.createElement('button');
    annuler.type = 'button';
    annuler.className = 'k-btn';
    annuler.setAttribute('data-testid', testidAnnuler);
    annuler.textContent = 'Annuler';
    const valider = document.createElement('button');
    valider.type = 'submit';
    valider.className = 'k-btn k-pri';
    valider.setAttribute('data-testid', testidValider);
    valider.textContent = libelleValider;
    actions.append(annuler, valider);
    formulaire.appendChild(actions);
    return { annuler, valider };
  }

  function zoneErreur(formulaire) {
    const zone = document.createElement('p');
    zone.className = 'kg-dialogue__erreur kg-m-0';
    zone.setAttribute('role', 'alert');
    zone.hidden = true;
    formulaire.appendChild(zone);
    return (message) => {
      zone.textContent = message;
      zone.hidden = false;
    };
  }

  function ouvrirDialogueRenommer(cible) {
    const { dialogue, formulaire } = dialogueBase('dialogue-renommer', 'Renommer');
    const etiquette = document.createElement('label');
    etiquette.className = 'kg-dialogue__champ kg-d-flex kg-dir-column kg-gap-8px';
    etiquette.textContent = 'Nouveau nom';
    const champ = document.createElement('input');
    champ.type = 'text';
    champ.className = 'kg-champ-menu';
    champ.setAttribute('data-testid', 'dialogue-renommer-champ');
    champ.autocomplete = 'off';
    champ.value = cible.valeur || '';
    etiquette.appendChild(champ);
    formulaire.appendChild(etiquette);
    const { annuler, valider } = actionsDialogue(formulaire, 'dialogue-renommer-annuler', 'dialogue-renommer-valider', 'Renommer');
    const erreur = zoneErreur(formulaire);
    annuler.addEventListener('click', () => dialogue.close());
    formulaire.addEventListener('submit', async (evenement) => {
      evenement.preventDefault();
      const nom = champ.value.trim();
      if (nom === '') {
        champ.setAttribute('aria-invalid', 'true');
        erreur('Le nom est requis.');
        champ.focus();
        return;
      }
      valider.disabled = true;
      try {
        const parametres = cible.type === 'dossier'
          ? [['type', 'dossier'], ['dossier', cible.dossier], ['nom', nom]]
          : [['id', cible.id], ['nom', nom]];
        if (cible.type === 'dossier' && Number(cible.sourceId) > 1) {
          parametres.push(['source', String(cible.sourceId)]);
        }
        await requetePost('/explorateur/renommer', parametres);
        dialogue.close();
        location.reload();
      } catch (e) {
        erreur('Renommage impossible : ' + (e instanceof Error ? e.message : String(e)));
        valider.disabled = false;
        champ.focus();
      }
    });
    champ.focus();
    champ.select();
  }

  function ouvrirDialogueNouveauDossier(dossierCible, sourceId = 1) {
    const { dialogue, formulaire } = dialogueBase('dossier-dialogue', 'Nouveau dossier');
    const chemin = texte(dossierCible);
    const sourceChoisie = Number(sourceId) || 1;
    const contexte = document.createElement('p');
    contexte.className = 'kg-fs-12px kg-c-var-kg-text-2 kg-m-0';
    contexte.textContent = 'Dans « ' + (chemin === '' ? 'Documents (racine)' : chemin) + ' »';
    formulaire.appendChild(contexte);
    const etiquette = document.createElement('label');
    etiquette.className = 'kg-dialogue__champ kg-d-flex kg-dir-column kg-gap-8px';
    etiquette.textContent = 'Nom';
    const champ = document.createElement('input');
    champ.type = 'text';
    champ.name = 'nom';
    champ.className = 'kg-champ-menu';
    champ.setAttribute('data-testid', 'dossier-nom');
    champ.autocomplete = 'off';
    etiquette.appendChild(champ);
    formulaire.appendChild(etiquette);
    const { annuler, valider } = actionsDialogue(formulaire, 'dossier-annuler', 'dossier-creer', 'Créer');
    const erreur = zoneErreur(formulaire);
    annuler.addEventListener('click', () => dialogue.close());
    formulaire.addEventListener('submit', async (evenement) => {
      evenement.preventDefault();
      const nom = champ.value.trim();
      if (nom === '') {
        champ.setAttribute('aria-invalid', 'true');
        erreur('Le nom du dossier est requis.');
        champ.focus();
        return;
      }
      valider.disabled = true;
      try {
        const parametres = [['dossier', chemin], ['nom', nom]];
        if (sourceChoisie > 1) parametres.push(['source', String(sourceChoisie)]);
        await requetePost('/explorateur/dossier', parametres);
        dialogue.close();
        location.reload();
      } catch (e) {
        erreur('Création du dossier impossible : ' + (e instanceof Error ? e.message : String(e)));
        valider.disabled = false;
        champ.focus();
      }
    });
    champ.focus();
  }

  /** Sélecteur de dossier (arbre) dans un <dialog> : Déplacer vers… / Copier vers…. */
  function ouvrirSelecteurDossier(operation, titre, cible) {
    const { dialogue, formulaire } = dialogueBase('dialogue-selection-dossier', titre);
    const zone = document.createElement('div');
    zone.className = 'kg-arbre-selection';
    zone.setAttribute('role', 'tree');
    zone.setAttribute('aria-label', 'Choisir un dossier');
    const chargement = document.createElement('p');
    chargement.className = 'kg-fs-13px kg-c-var-kg-text-2 kg-m-0';
    chargement.textContent = 'Chargement des dossiers…';
    zone.appendChild(chargement);
    formulaire.appendChild(zone);
    const { annuler, valider } = actionsDialogue(formulaire, 'dialogue-dossier-annuler', 'dialogue-dossier-valider', operation === 'deplacer' ? 'Déplacer ici' : 'Copier ici');
    const erreur = zoneErreur(formulaire);
    valider.disabled = true;
    let selection = null;
    annuler.addEventListener('click', () => dialogue.close());

    const sourceDossier = cible.type === 'dossier' ? texte(cible.dossier) : '';
    const estExclu = (chemin) => sourceDossier !== ''
      && (chemin === sourceDossier || chemin.startsWith(sourceDossier + '/'));

    const selectionner = (bouton, chemin) => {
      for (const autre of zone.querySelectorAll('.kg-arbre-selection__choix--actif')) {
        autre.classList.remove('kg-arbre-selection__choix--actif');
        autre.setAttribute('aria-selected', 'false');
      }
      bouton.classList.add('kg-arbre-selection__choix--actif');
      bouton.setAttribute('aria-selected', 'true');
      selection = chemin;
      valider.disabled = false;
    };

    const construireArbre = (liste) => {
      const racine = { chemin: '', libelle: 'Documents (racine)', enfants: new Map() };
      for (const d of liste) {
        const chemin = texte(d.chemin);
        if (chemin === '') continue;
        const segments = chemin.split('/').filter(Boolean);
        let noeud = racine;
        let courant = '';
        for (const segment of segments) {
          courant = courant === '' ? segment : courant + '/' + segment;
          if (!noeud.enfants.has(segment)) {
            noeud.enfants.set(segment, { chemin: courant, libelle: segment, enfants: new Map() });
          }
          noeud = noeud.enfants.get(segment);
        }
        noeud.libelle = texte(d.libelle) || noeud.libelle;
      }
      const rendre = (noeud, parent, racineArbre) => {
        if (estExclu(noeud.chemin)) return;
        const item = document.createElement('li');
        item.setAttribute('role', 'none');
        const bouton = document.createElement('button');
        bouton.type = 'button';
        bouton.setAttribute('role', 'treeitem');
        bouton.className = 'kg-arbre-selection__choix';
        bouton.setAttribute('aria-selected', 'false');
        bouton.dataset.chemin = noeud.chemin;
        bouton.setAttribute('data-testid', 'choix-dossier-' + (noeud.chemin === '' ? 'racine' : noeud.chemin.replace(/\//g, '-')));
        bouton.textContent = noeud.libelle;
        bouton.addEventListener('click', () => selectionner(bouton, noeud.chemin));
        item.appendChild(bouton);
        if (noeud.enfants.size > 0) {
          const branche = document.createElement('ul');
          branche.className = 'kg-arbre-selection__branche';
          branche.setAttribute('role', 'group');
          for (const enfant of noeud.enfants.values()) rendre(enfant, branche, racineArbre);
          item.appendChild(branche);
        }
        parent.appendChild(item);
      };
      zone.replaceChildren();
      const arbre = document.createElement('ul');
      arbre.className = 'kg-arbre-selection__branche';
      arbre.setAttribute('role', 'group');
      rendre(racine, arbre, racine);
      zone.appendChild(arbre);
    };

    fetch('/explorateur/dossiers', { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' })
      .then(async (reponse) => {
        const donnees = await reponse.json().catch(() => null);
        if (!reponse.ok || !donnees || !Array.isArray(donnees.dossiers)) {
          throw new Error(donnees && donnees.cause ? donnees.cause : 'liste des dossiers indisponible');
        }
        construireArbre(donnees.dossiers);
        const premier = zone.querySelector('.kg-arbre-selection__choix');
        if (premier) premier.focus();
      })
      .catch((e) => {
        zone.replaceChildren();
        erreur('Dossiers indisponibles : ' + (e instanceof Error ? e.message : String(e)));
      });

    formulaire.addEventListener('submit', async (evenement) => {
      evenement.preventDefault();
      if (selection === null) return;
      valider.disabled = true;
      try {
        const parametres = [];
        if (cible.type === 'dossier') {
          parametres.push(['dossier', cible.dossier]);
          if (Number(cible.sourceId) > 1) parametres.push(['source', String(cible.sourceId)]);
        } else {
          for (const id of cible.ids || []) parametres.push(['ids[]', id]);
        }
        parametres.push(['cible', selection]);
        await requetePost(operation === 'deplacer' ? '/explorateur/deplacer' : '/explorateur/copier', parametres);
        dialogue.close();
        location.reload();
      } catch (e) {
        erreur((operation === 'deplacer' ? 'Déplacement impossible : ' : 'Copie impossible : ')
          + (e instanceof Error ? e.message : String(e)));
        valider.disabled = false;
      }
    });
  }

  function ouvrirDialogueProprietes(cible, donnees) {
    const estDossier = donnees.type === 'dossier';
    const { dialogue, formulaire } = dialogueBase('dialogue-proprietes', 'Propriétés');
    const conteneur = document.createElement('div');
    conteneur.setAttribute('data-testid', estDossier ? 'proprietes-dossier' : 'proprietes-document');
    conteneur.className = 'kg-d-flex kg-dir-column kg-gap-8px';
    const attente = document.createElement('p');
    attente.className = 'kg-fs-13px kg-c-var-kg-text-2 kg-m-0';
    attente.textContent = 'Lecture des propriétés…';
    conteneur.appendChild(attente);
    formulaire.appendChild(conteneur);
    const actions = document.createElement('div');
    actions.className = 'kg-dialogue__actions kg-d-flex kg-gap-8px';
    const fermer = document.createElement('button');
    fermer.type = 'button';
    fermer.className = 'k-btn';
    fermer.setAttribute('data-testid', 'proprietes-fermer');
    fermer.textContent = 'Fermer';
    fermer.addEventListener('click', () => dialogue.close());
    actions.appendChild(fermer);
    formulaire.appendChild(actions);

    const parametres = new URLSearchParams();
    if (estDossier) {
      parametres.set('dossier', texte(donnees.dossier));
    } else {
      const objet = (donnees.objets && donnees.objets[0]) || {};
      parametres.set('document', texte(objet.id));
      if (donnees.type === 'corbeille') parametres.set('corbeille', '1');
    }
    fetch('/explorateur/proprietes?' + parametres.toString(), {
      credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store',
    })
      .then(async (reponse) => {
        const resultat = await reponse.json().catch(() => null);
        if (!reponse.ok || !resultat) {
          throw new Error(resultat && resultat.cause ? resultat.cause : 'propriétés indisponibles');
        }
        const liste = document.createElement('dl');
        liste.className = 'kg-proprietes-liste';
        for (const ligne of resultat.lignes || []) {
          const terme = document.createElement('dt');
          terme.className = 'kg-proprietes-terme';
          terme.textContent = ligne.libelle;
          const valeur = document.createElement('dd');
          valeur.className = 'kg-proprietes-valeur' + (ligne.mono ? ' kg-proprietes-valeur--mono' : '');
          valeur.setAttribute('data-testid', 'proprietes-' + ligne.cle);
          valeur.textContent = ligne.valeur;
          liste.append(terme, valeur);
        }
        conteneur.replaceChildren(liste);
      })
      .catch((e) => {
        const p = document.createElement('p');
        p.className = 'kg-dialogue__erreur kg-m-0';
        p.setAttribute('role', 'alert');
        p.textContent = 'Propriétés indisponibles : ' + (e instanceof Error ? e.message : String(e));
        conteneur.replaceChildren(p);
      });
  }

  /* ------------------------------------------------------------------ actions réelles */

  function choisirEtDeposer(dossier, sourceId = '') {
    if (!window.GedDepot || typeof window.GedDepot.deposer !== 'function') {
      location.assign('/deposer');
      return;
    }
    const source = Number(sourceId) > 1 ? String(sourceId) : '';
    const champ = document.createElement('input');
    champ.type = 'file';
    champ.multiple = true;
    champ.hidden = true;
    document.body.appendChild(champ);
    champ.addEventListener('change', () => {
      const fichiers = [...(champ.files || [])];
      champ.remove();
      if (fichiers.length > 0) {
        window.GedDepot.deposer(fichiers, { dossier: texte(dossier), source });
      }
    });
    champ.click();
  }

  async function collerPressePapiers(dossier, sourceId = '') {
    const source = Number(sourceId) > 1 ? String(sourceId) : '';
    if (!navigator.clipboard || typeof navigator.clipboard.read !== 'function') {
      afficherErreur('Presse-papiers non accessible dans ce navigateur : impossible de coller ici.');
      return;
    }
    try {
      const elements = await navigator.clipboard.read();
      const fichiers = [];
      let index = 0;
      for (const element of elements) {
        for (const type of element.types || []) {
          if (type.startsWith('text/html')) continue;
          const blob = await element.getType(type);
          const extension = (type.split('/')[1] || 'bin').replace(/[^a-z0-9]/gi, '') || 'bin';
          fichiers.push(new File([blob], 'colle-' + Date.now() + '-' + (++index) + '.' + extension, { type }));
        }
      }
      if (fichiers.length === 0) {
        afficherErreur('Le presse-papiers ne contient aucun fichier à coller.');
        return;
      }
      if (!window.GedDepot || typeof window.GedDepot.deposer !== 'function') {
        afficherErreur('Le dépôt de fichiers est indisponible sur cet écran.');
        return;
      }
      window.GedDepot.deposer(fichiers, { dossier: texte(dossier), source });
    } catch (e) {
      afficherErreur('Coller impossible : ' + (e instanceof Error ? e.message : String(e)));
    }
  }

  async function agir(entree, donnees) {
    const objets = Array.isArray(donnees.objets) ? donnees.objets : [];
    const ids = objets.map((o) => Number(o.id || 0)).filter((n) => n > 0);
    const premier = objets[0] || {};
    const dossier = texte(donnees.dossier || premier.dossier || '');
    const code = entree.code || '';

    try {
      switch (code) {
        case 'edition': {
          const edition = entree.edition || {};
          if (edition.agent_appaire) {
            location.assign(edition.lien || '');
          } else {
            afficherErreur('L’agent K-Docs n’est pas installé ou appairé sur ce compte : ouvrez « Réglages › Appareils reliés » pour ouvrir le document dans Word ou Excel.',
              'menu-contextuel-agent-absent', '/reglages/appareils', 'Installer l’agent');
          }
          return;
        }
        case 'partager': {
          if (ids.length > 0 && typeof window.ouvrirDialoguePartager === 'function') {
            window.ouvrirDialoguePartager(ids[0], texte(premier.titre));
          } else if (ids.length > 0) {
            location.assign('/documents/' + ids[0] + '#partages');
          }
          return;
        }
        case 'copier_lien': {
          if (ids.length > 0) {
            const lien = location.origin + '/documents/' + ids[0];
            try {
              await navigator.clipboard.writeText(lien);
            } catch {
              const zone = document.createElement('textarea');
              zone.value = lien;
              document.body.appendChild(zone);
              zone.select();
              document.execCommand('copy');
              zone.remove();
            }
          }
          return;
        }
        case 'renommer':
          ouvrirDialogueRenommer({ type: 'document', id: ids[0], valeur: texte(premier.titre) });
          return;
        case 'renommer_dossier': {
          const brut = texte(donnees.dossier);
          const morceaux = brut.split('/').filter(Boolean);
          ouvrirDialogueRenommer({
            type: 'dossier', dossier: brut, sourceId: Number(donnees.source_id || 1) || 1,
            valeur: morceaux.length ? morceaux[morceaux.length - 1] : '',
          });
          return;
        }
        case 'deplacer':
          ouvrirSelecteurDossier('deplacer', 'Déplacer vers…', { type: 'document', ids });
          return;
        case 'copier_vers':
          ouvrirSelecteurDossier('copier', 'Copier vers…', { type: 'document', ids });
          return;
        case 'deplacer_dossier':
          ouvrirSelecteurDossier('deplacer', 'Déplacer vers…', {
            type: 'dossier', dossier: texte(donnees.dossier), sourceId: Number(donnees.source_id || 1) || 1,
          });
          return;
        case 'copier_dossier':
          ouvrirSelecteurDossier('copier', 'Copier vers…', {
            type: 'dossier', dossier: texte(donnees.dossier), sourceId: Number(donnees.source_id || 1) || 1,
          });
          return;
        case 'cloner': {
          const parametres = ids.map((id) => ['ids[]', id]);
          await requetePost('/explorateur/cloner', parametres);
          location.reload();
          return;
        }
        case 'proprietes':
        case 'proprietes_dossier':
          ouvrirDialogueProprietes({ corbeille: donnees.type === 'corbeille' }, donnees);
          return;
        case 'corbeille': {
          const parametres = ids.map((id) => ['ids[]', id]);
          await requetePost('/explorateur/supprimer', parametres);
          location.reload();
          return;
        }
        case 'corbeille_dossier': {
          const parametres = [['dossier', texte(donnees.dossier)]];
          if (Number(donnees.source_id) > 1) parametres.push(['source', String(donnees.source_id)]);
          await requetePost('/explorateur/supprimer', parametres);
          location.reload();
          return;
        }
        case 'restaurer': {
          if (ids.length > 0) {
            await requetePost('/corbeille/' + ids[0] + '/restaurer', []);
            location.reload();
          }
          return;
        }
        case 'nouveau_dossier':
          ouvrirDialogueNouveauDossier(
            donnees.type === 'dossier' ? texte(donnees.dossier) : dossier,
            Number(donnees.source_id || 1) || 1,
          );
          return;
        case 'importer':
        case 'importer_ici':
          choisirEtDeposer(
            donnees.type === 'dossier' ? texte(donnees.dossier) : dossier,
            Number(donnees.source_id || 1),
          );
          return;
        case 'coller':
          await collerPressePapiers(dossier, Number(donnees.source_id || 1));
          return;
        case 'actualiser':
          location.reload();
          return;
        default:
          if (entree.href) location.assign(entree.href);
      }
    } catch (e) {
      afficherErreur('Action impossible : ' + (e instanceof Error ? e.message : String(e)));
    }
  }

  /* ------------------------------------------------------------------ rendu et clavier du menu */

  function positionner(boite, point) {
    const largeur = boite.offsetWidth;
    const hauteur = boite.offsetHeight;
    const x = Number.isFinite(point && point.x) ? point.x : 8;
    const y = Number.isFinite(point && point.y) ? point.y : 8;
    boite.style.left = Math.max(8, Math.min(x, window.innerWidth - largeur - 8)) + 'px';
    boite.style.top = Math.max(8, Math.min(y, window.innerHeight - hauteur - 8)) + 'px';
  }

  function fermerMenu(restaurerFocus) {
    if (!menuOuvert) return;
    ouvertureClavierAt = 0;
    const aRestaurer = declencheurMenu || dernierDeclencheur;
    menuOuvert.remove();
    menuOuvert = null;
    donneesMenu = null;
    declencheurMenu = null;
    if (restaurerFocus && aRestaurer instanceof HTMLElement && aRestaurer.isConnected) {
      aRestaurer.focus();
    }
  }

  function entreesFocusables(boite) {
    return [...boite.querySelectorAll('button[role="menuitem"]:not([disabled])')];
  }

  function gererClavierMenu(evenement) {
    if (!menuOuvert) return;
    const items = entreesFocusables(menuOuvert);
    const courant = items.indexOf(document.activeElement);
    if (evenement.key === 'Escape') {
      evenement.preventDefault();
      fermerMenu(true);
      return;
    }
    if (evenement.key === 'ArrowDown') {
      evenement.preventDefault();
      const suivant = items[(courant + 1) % items.length] || menuOuvert;
      suivant.focus();
      return;
    }
    if (evenement.key === 'ArrowUp') {
      evenement.preventDefault();
      const precedent = items[(courant - 1 + items.length) % items.length] || menuOuvert;
      precedent.focus();
      return;
    }
    if (evenement.key === 'Home') {
      evenement.preventDefault();
      (items[0] || menuOuvert).focus();
      return;
    }
    if (evenement.key === 'End') {
      evenement.preventDefault();
      (items[items.length - 1] || menuOuvert).focus();
      return;
    }
    if (evenement.key === 'Tab') {
      fermerMenu(false);
    }
  }

  function afficherMenu(donnees, point) {
    fermerMenu(false);
    const boite = document.createElement('div');
    boite.className = 'kg-menu-contextuel';
    boite.setAttribute('role', 'menu');
    boite.setAttribute('aria-label', texte(donnees.titreMenu) || 'Menu contextuel');
    boite.setAttribute('data-testid', 'menu-contextuel');
    boite.tabIndex = -1;

    if (donnees.titreMenu) {
      const titre = document.createElement('div');
      titre.className = 'kg-menu-contextuel__titre';
      titre.setAttribute('data-testid', 'menu-contextuel-titre');
      titre.textContent = donnees.titreMenu;
      boite.appendChild(titre);
    }

    for (const entree of donnees.entrees || []) {
      if (entree.separateur) {
        const sep = document.createElement('div');
        sep.className = 'kg-menu-contextuel__sep';
        sep.setAttribute('role', 'separator');
        boite.appendChild(sep);
        continue;
      }
      const item = document.createElement('button');
      item.type = 'button';
      item.setAttribute('role', 'menuitem');
      item.className = 'kg-menu-contextuel__entree' + (entree.danger ? ' kg-menu-contextuel__entree--danger' : '');
      item.setAttribute('data-testid', entree.testid || ('menu-contextuel-' + entree.code));
      item.dataset.code = entree.code || '';
      const libelle = document.createElement('span');
      libelle.className = 'kg-menu-contextuel__libelle';
      libelle.textContent = texte(entree.libelle);
      item.appendChild(libelle);

      if (entree.actif === false) {
        item.disabled = true;
        item.setAttribute('aria-disabled', 'true');
        if (entree.raison) {
          const raison = document.createElement('span');
          raison.className = 'kg-menu-contextuel__raison';
          raison.textContent = entree.raison;
          item.appendChild(raison);
          item.title = entree.raison;
        }
      } else {
        item.addEventListener('click', (evenement) => {
          evenement.preventDefault();
          const copie = { ...entree };
          const copieDonnees = donnees;
          fermerMenu(true);
          agir(copie, copieDonnees);
        });
      }
      boite.appendChild(item);
    }

    if (donnees.type === 'fond') {
      const coller = boite.querySelector('[data-testid="menu-contextuel-coller"]');
      if (coller && !coller.disabled && !(navigator.clipboard && typeof navigator.clipboard.read === 'function')) {
        coller.disabled = true;
        coller.setAttribute('aria-disabled', 'true');
        const raison = document.createElement('span');
        raison.className = 'kg-menu-contextuel__raison';
        raison.textContent = 'Presse-papiers non accessible dans ce navigateur';
        coller.appendChild(raison);
        coller.title = raison.textContent;
      }
    }

    document.body.appendChild(boite);
    const pointComplet = Object.assign({}, point || {}, { declencheur: (point && point.declencheur) || dernierDeclencheur });
    positionner(boite, pointComplet);
    menuOuvert = boite;
    donneesMenu = donnees;
    declencheurMenu = pointComplet.declencheur || dernierDeclencheur;
    boite.addEventListener('keydown', gererClavierMenu);
    const premier = entreesFocusables(boite)[0];
    (premier || boite).focus();
  }

  async function ouvrirMenuContextuel(cible, point) {
    fermerMenu(false);
    dernierDeclencheur = cible.sourceEl || document.activeElement;
    const jetonOuverture = ++compteurOuverture;
    const parametres = new URLSearchParams();
    parametres.set('contexte', cible.contexte || contexteEcran());
    parametres.set('type', cible.type);
    if (cible.type === 'document' || cible.type === 'corbeille') {
      parametres.set('ids', (cible.ids || []).join(','));
    } else {
      parametres.set('dossier', texte(cible.dossier));
      if (Number(cible.sourceId) > 1) parametres.set('source', String(cible.sourceId));
    }
    try {
      const reponse = await fetch('/explorateur/menu?' + parametres.toString(), {
        credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store',
      });
      const donnees = await reponse.json().catch(() => null);
      if (jetonOuverture !== compteurOuverture) return;
      if (!reponse.ok || !donnees) {
        throw new Error(donnees && donnees.cause ? donnees.cause : 'menu indisponible (' + reponse.status + ')');
      }
      afficherMenu(donnees, Object.assign({}, point, { declencheur: dernierDeclencheur }));
    } catch (e) {
      if (jetonOuverture !== compteurOuverture) return;
      afficherMenu({
        type: cible.type,
        titreMenu: '',
        objets: [],
        entrees: [{
          code: '', libelle: 'Menu indisponible : ' + (e instanceof Error ? e.message : String(e)),
          testid: 'menu-contextuel-erreur-entree', actif: false, raison: '', href: '', danger: false,
        }],
      }, Object.assign({}, point, { declencheur: dernierDeclencheur }));
    }
  }

  /* ------------------------------------------------------------------ événements globaux */

  window.addEventListener('contextmenu', (evenement) => {
    const cible = resoudreCible(evenement.target);
    if (!cible) return;
    evenement.preventDefault();
    // Maj+F10 peut émettre un contextmenu synthétique juste après le keydown : on ne l'utilise
    // qu'une fois, et un clic droit réel ultérieur n'est jamais avalé.
    if (ouvertureClavierAt > 0 && Date.now() - ouvertureClavierAt < 400) {
      ouvertureClavierAt = 0;
      return;
    }
    ouvrirMenuContextuel(cible, {
      x: evenement.clientX, y: evenement.clientY, declencheur: cible.sourceEl,
    });
  }, true);

  window.addEventListener('keydown', (evenement) => {
    if (menuOuvert && menuOuvert.contains(evenement.target)) return;
    if (evenement.key === 'Escape' && menuOuvert) {
      evenement.preventDefault();
      fermerMenu(true);
      return;
    }
    const estToucheMenu = evenement.key === 'ContextMenu';
    const estMajF10 = evenement.shiftKey && (evenement.key === 'F10' || evenement.code === 'F10');
    if (!estToucheMenu && !estMajF10) return;
    const actif = document.activeElement;
    const source = evenement.target instanceof Element ? evenement.target : actif;
    const cible = resoudreCible(source) || (actif instanceof Element ? resoudreCible(actif) : null);
    if (!cible) return;
    evenement.preventDefault();
    ouvertureClavierAt = Date.now();
    const element = cible.sourceEl;
    const rect = element && typeof element.getBoundingClientRect === 'function'
      ? element.getBoundingClientRect() : null;
    ouvrirMenuContextuel(cible, {
      x: rect ? rect.left : 8,
      y: rect ? rect.bottom + 2 : 8,
      declencheur: element,
    });
  }, true);

  document.addEventListener('click', (evenement) => {
    if (menuOuvert && !menuOuvert.contains(evenement.target)) fermerMenu(false);
  }, true);

  window.addEventListener('resize', () => {
    if (menuOuvert) fermerMenu(false);
  });

  /* ------------------------------------------------------------------ objets focusables (clavier) */

  function rendreFocusables(racine) {
    if (!racine || typeof racine.querySelectorAll !== 'function') return;
    for (const el of racine.querySelectorAll(SELECTEUR_FOCUS)) {
      if (!el.hasAttribute('tabindex')) el.setAttribute('tabindex', '0');
    }
  }

  rendreFocusables(document);
  if (document.body) {
    new MutationObserver((mutations) => {
      for (const mutation of mutations) {
        for (const noeud of mutation.addedNodes) {
          if (!(noeud instanceof Element)) continue;
          if (noeud.matches(SELECTEUR_FOCUS) && !noeud.hasAttribute('tabindex')) noeud.setAttribute('tabindex', '0');
          rendreFocusables(noeud);
        }
      }
    }).observe(document.body, { childList: true, subtree: true });
  }
})();
