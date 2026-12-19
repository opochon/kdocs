/**
 * Accueil — gestes de l'écran maquette (lot v5-brancher-accueil2).
 *
 * Le gabarit `templates/maquette/pages/Accueil.twig` porte la composition et les libellés de la
 * maquette validée ; il se modifie directement. Ce script branche les gestes que la maquette
 * exposait sans destination :
 *
 *   - prénom, date du jour, compteurs réels (aucun littéral de la maquette ne reste à l'écran) ;
 *   - KPI cliquables vers la liste réelle (mêmes repères que l'ancien widget « État du fonds ») ;
 *   - file « À classer » : sélection à la souris et au clavier, aperçu réel, formulaire de validation
 *     avec CSRF, exceptions tracées (« sans date », « émetteur inconnu ») et « Passer » ;
 *   - transitions réelles des workflows (approuver / refuser / ouvrir) ;
 *   - récents ouvrables, « Tout voir » vers les écrans réels ;
 *   - « Modifier la page » : la personnalisation EXISTANTE des widgets (disposition serveur par
 *     utilisateur, ajout/retrait, rétablissement par défaut), appliquée aux cartes de la maquette.
 *
 * Aucune requête de contenu n'est faite au chargement : toutes les valeurs sont déjà dans la page
 * (`#ged-maquette-valeurs`), comme le veut le budget v3-perf.
 */
(() => {
  const valeurs = (() => {
    const noeud = document.getElementById('ged-maquette-valeurs');
    if (!noeud) return {};
    try { return JSON.parse(noeud.textContent || '{}'); } catch { return {}; }
  })();
  const meta = valeurs.meta || {};
  const principal = document.querySelector('main');
  if (!principal) return;

  const jeton = () => document.querySelector('meta[name="ged-csrf"]')?.getAttribute('content') || '';
  const memoriserJeton = (valeur) => {
    if (typeof valeur === 'string' && valeur !== '') {
      document.querySelector('meta[name="ged-csrf"]')?.setAttribute('content', valeur);
    }
  };
  const texte = (valeur) => (valeur === null || valeur === undefined ? '' : String(valeur));
  const testid = (el, nom) => { if (el && nom) el.setAttribute('data-testid', nom); };
  const carte = (titre) => [...principal.querySelectorAll('section.k-card')]
    .find((section) => (section.querySelector('h2')?.textContent || '').trim() === titre) || null;

  const poster = (action, champs, accept = 'application/json') => fetch(action, {
    method: 'POST',
    headers: { Accept: accept, 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ csrf: jeton(), ...champs }).toString(),
    credentials: 'same-origin',
    redirect: 'follow',
  });

  // ---------------------------------------------------------------- en-tête de page
  const titre = principal.querySelector('h1');
  if (titre && texte(meta.prenom) !== '') {
    titre.textContent = `Bonjour ${meta.prenom}`;
  }
  const sousTitre = titre?.nextElementSibling;
  if (sousTitre && texte(meta.date) !== '') {
    sousTitre.textContent = `${meta.date} · ${texte(meta.resume)}`;
  }
  if (meta.valide === true) {
    const confirme = document.createElement('p');
    confirme.setAttribute('role', 'status');
    confirme.setAttribute('data-testid', 'accueil-valide');
    confirme.style.cssText = 'margin:0;color:#0e700e;font-size:13px';
    confirme.textContent = 'Document validé.';
    titre?.parentElement?.parentElement?.insertAdjacentElement('afterend', confirme);
  }

  // ---------------------------------------------------------------- KPI cliquables
  const kpis = [...principal.querySelectorAll('a.k-card')].filter((lien) => lien.querySelector('span'));
  (meta.kpi || []).forEach((kpi, index) => {
    const lien = kpis[index];
    if (!lien) return;
    if (texte(kpi.href) !== '') lien.setAttribute('href', kpi.href);
    testid(lien, kpi.testid);
  });

  // ---------------------------------------------------------------- repères des cartes
  const cartes = meta.cartes || {};
  Object.entries(cartes).forEach(([titreCarte, id]) => {
    const section = carte(titreCarte);
    if (!section) return;
    // Le gabarit porte déjà le repère sémantique de la carte (accueil-a-traiter, accueil-derniers…) :
    // la personnalisation ajoute le repère du widget sans écraser le premier.
    if (!section.hasAttribute('data-testid')) section.setAttribute('data-testid', `widget-${id}`);
    section.setAttribute('data-widget', id);
    // Contenu rendu par le serveur : le repère de l'ancien widget (chargement terminé) reste vrai.
    section.setAttribute('data-widget-charge', '1');
  });

  // ---------------------------------------------------------------- file « À classer »
  const sectionAClasser = carte('À classer');
  const documents = meta.aclasser || [];
  let courant = 0;

  const imageApercu = (piece) => {
    if (!sectionAClasser) return;
    const formulaire = sectionAClasser.querySelector('form');
    const grille = formulaire?.parentElement;
    const zone = grille?.children?.[1];
    if (!zone) return;
    const page = document.createElement('div');
    page.style.cssText = 'width:100%;aspect-ratio:1/1.414;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.18);'
      + 'box-sizing:border-box;display:flex;flex-direction:column;overflow:hidden';
    if (piece && texte(piece.miniature) !== '') {
      const img = document.createElement('img');
      img.src = piece.miniature;
      img.alt = `Aperçu de ${piece.titre}`;
      img.setAttribute('data-testid', 'accueil-apercu');
      img.style.cssText = 'width:100%;height:100%;object-fit:contain;background:#fff';
      img.addEventListener('error', () => {
        const vide = document.createElement('p');
        vide.setAttribute('data-testid', 'accueil-apercu-indisponible');
        vide.style.cssText = 'margin:0;padding:14px;font-size:12px;color:#616161';
        vide.textContent = 'Aperçu indisponible pour ce format.';
        page.replaceChildren(vide);
      });
      page.append(img);
    } else {
      const vide = document.createElement('p');
      vide.setAttribute('data-testid', 'accueil-apercu-indisponible');
      vide.style.cssText = 'margin:0;padding:14px;font-size:12px;color:#616161';
      vide.textContent = piece ? 'Aperçu indisponible pour ce format.' : 'Sélectionnez une pièce pour voir l’aperçu.';
      page.append(vide);
    }
    zone.replaceChildren(page);
  };

  const champCache = (formulaire, nom, valeur) => {
    const champ = formulaire.querySelector(`input[type="hidden"][name="${nom}"]`) || document.createElement('input');
    champ.type = 'hidden';
    champ.name = nom;
    champ.value = texte(valeur);
    formulaire.append(champ);
    return champ;
  };

  /** Remplit le formulaire du gabarit avec les valeurs RÉELLES de la pièce sélectionnée. */
  const appliquerCourant = (index) => {
    const piece = documents[index];
    if (!sectionAClasser || !piece) {
      // File vide : le formulaire de la maquette ne garde AUCUN littéral (confiance, champs, gestes).
      const vide = sectionAClasser?.querySelector('form');
      vide?.querySelectorAll('input:not([type="hidden"]),select').forEach((champ) => { champ.value = ''; });
      const confiance = vide?.querySelector('div');
      if (confiance && (confiance.textContent || '').includes('Proposition')) {
        confiance.textContent = 'Proposition · confiance —';
      }
      vide?.querySelectorAll('button').forEach((bouton) => { bouton.disabled = true; });
      imageApercu(null);
      return;
    }
    courant = index;
    const formulaire = sectionAClasser.querySelector('form');
    if (!formulaire) return;
    formulaire.setAttribute('method', 'post');
    formulaire.setAttribute('action', piece.action);
    formulaire.querySelectorAll('[data-accueil-champ]').forEach((noeud) => noeud.remove());
    formulaire.querySelectorAll('input[name="emetteur_inconnu"],input[name="sans_date"]').forEach((noeud) => noeud.closest('label')?.remove());

    champCache(formulaire, 'csrf', jeton());
    champCache(formulaire, 'retour', '/tableau-de-bord');
    champCache(formulaire, 'titre', piece.titre);
    champCache(formulaire, 'montant', piece.montant);

    const select = formulaire.querySelector('select');
    if (select) {
      select.name = 'type';
      select.required = true;
      testid(select, `widget-type-${piece.id}`);
      select.replaceChildren();
      const vide = document.createElement('option');
      vide.value = '';
      vide.textContent = '— choisir un type —';
      vide.selected = texte(piece.type) === '';
      select.append(vide);
      (meta.types || []).forEach((type) => {
        const option = document.createElement('option');
        option.value = type;
        option.textContent = type;
        option.selected = type === piece.type;
        select.append(option);
      });
      if (piece.type !== '' && !(meta.types || []).includes(piece.type)) {
        const option = document.createElement('option');
        option.value = piece.type;
        option.textContent = piece.type;
        option.selected = true;
        select.append(option);
      }
    }

    const champs = [...formulaire.querySelectorAll('input:not([type="hidden"])')];
    const emetteur = champs[0];
    if (emetteur) {
      emetteur.name = 'emetteur';
      emetteur.value = texte(piece.emetteur);
      testid(emetteur, `widget-emetteur-${piece.id}`);
    }
    const date = champs[1];
    if (date) {
      date.name = 'date';
      // Vider AVANT de changer le type : une valeur JJ.MM.AAAA sur un champ date ferait un avertissement.
      date.value = '';
      date.type = 'date';
      date.value = texte(piece.date);
      testid(date, `widget-date-${piece.id}`);
    }

    // Exceptions EXPLICITES : elles vivent dans le `.meta.json` et sont tracées au journal.
    const ancrage = date?.closest('label') || formulaire.lastElementChild;
    const exception = (nom, libelle, testId) => {
      const label = document.createElement('label');
      label.setAttribute('data-accueil-champ', nom);
      label.className = 'kg-d-flex kg-items-center kg-gap-8px kg-fs-12px';
      label.style.cssText = 'display:flex;align-items:center;gap:8px;font-size:12px;color:#616161';
      const boite = document.createElement('input');
      boite.type = 'checkbox';
      boite.className = 'kg-m-0';
      boite.name = nom;
      boite.value = '1';
      boite.setAttribute('data-testid', testId);
      boite.style.cssText = 'flex:none;width:16px;height:16px;margin:0';
      const libelleNoeud = document.createElement('span');
      libelleNoeud.className = 'kg-fs-12px';
      libelleNoeud.textContent = libelle;
      label.append(boite, libelleNoeud);
      ancrage?.insertAdjacentElement('afterend', label);
      return boite;
    };
    const sansDate = exception('sans_date', 'Sans date (exception tracée au journal)', `widget-sans-date-${piece.id}`);
    exception('emetteur_inconnu', 'Émetteur inconnu (exception tracée au journal)', `widget-emetteur-inconnu-${piece.id}`);

    const refus = formulaire.querySelector('[data-testid^="widget-refus-"]') || document.createElement('p');
    refus.setAttribute('role', 'alert');
    refus.setAttribute('data-testid', `widget-refus-${piece.id}`);
    refus.style.cssText = 'margin:0;color:#c4314b;font-size:12px';
    refus.hidden = true;
    refus.textContent = '';
    formulaire.querySelector('[data-accueil-champ="refus"]')?.remove();
    refus.setAttribute('data-accueil-champ', 'refus');
    (formulaire.querySelector('[style*="margin-top:auto"]') || formulaire.lastElementChild)
      ?.insertAdjacentElement('beforebegin', refus);

    const valider = formulaire.querySelector('button[data-testid="accueil-valider"],button[data-testid^="widget-valider-"]');
    if (valider) {
      valider.type = 'submit';
      testid(valider, `widget-valider-${piece.id}`);
    }
    formulaire.querySelector('button[data-testid="accueil-passer"]')?.setAttribute('type', 'button');

    // Garde-fou côté écran AVANT l'aller-retour ; le serveur tranche de toute façon (422 nommée).
    formulaire.onsubmit = (evenement) => {
      if (!select || String(select.value).trim() === '') {
        evenement.preventDefault();
        refus.hidden = false;
        refus.textContent = 'Type requis : choisissez un type avant de valider.';
        select?.focus();
        return;
      }
      if (date && String(date.value).trim() === '' && !sansDate?.checked) {
        evenement.preventDefault();
        refus.hidden = false;
        refus.textContent = 'Date requise : saisissez la date du document ou cochez « sans date ».';
        date.focus();
        return;
      }
      if (emetteur && String(emetteur.value).trim() === '' && !formulaire.querySelector('input[name="emetteur_inconnu"]')?.checked) {
        evenement.preventDefault();
        refus.hidden = false;
        refus.textContent = 'Émetteur requis : cochez « émetteur inconnu » pour valider sans émetteur.';
        formulaire.querySelector('input[name="emetteur_inconnu"]')?.focus();
      }
    };

    const confiance = formulaire.querySelector('div');
    if (confiance && (confiance.textContent || '').includes('Proposition')) {
      confiance.textContent = `Proposition · confiance ${piece.confiance === null || piece.confiance === undefined ? '—' : `${piece.confiance} %`}`;
    }

    imageApercu(piece);
    [...(sectionAClasser.querySelectorAll('button.k-it') || [])].forEach((ligne, position) => {
      ligne.removeAttribute('aria-current');
      ligne.style.background = 'transparent';
      ligne.style.boxShadow = 'none';
      if (position === index) {
        ligne.setAttribute('aria-current', 'true');
        ligne.style.background = '#ebf3fc';
        ligne.style.boxShadow = 'inset 3px 0 #0f6cbd';
      }
    });
  };

  const lignes = [...(sectionAClasser?.querySelectorAll('button.k-it') || [])];
  lignes.forEach((ligne, index) => {
    const piece = documents[index];
    if (!piece) return;
    ligne.setAttribute('data-doc', String(piece.id));
    ligne.setAttribute('data-testid', `accueil-document-${piece.id}`);
    ligne.addEventListener('click', () => appliquerCourant(index));
  });
  if (sectionAClasser) {
    const liste = lignes[0]?.parentElement;
    liste?.setAttribute('tabindex', '0');
    liste?.setAttribute('role', 'listbox');
    liste?.setAttribute('aria-label', 'Documents à classer');
    // La zone de la maquette a une hauteur bornée : la file défile DANS la carte au lieu d'allonger
    // la page (20 pièces = 900 px de liste sinon).
    if (liste) { liste.style.maxHeight = '360px'; liste.style.overflowY = 'auto'; }
    liste?.addEventListener('keydown', (evenement) => {
      if (evenement.key !== 'ArrowDown' && evenement.key !== 'ArrowUp') return;
      if (lignes.length === 0) return;
      evenement.preventDefault();
      const suivant = evenement.key === 'ArrowDown'
        ? Math.min(lignes.length - 1, courant + 1)
        : Math.max(0, courant - 1);
      lignes[suivant].focus();
      appliquerCourant(suivant);
    });
    formulairePasser(sectionAClasser, () => {
      if (documents[courant + 1]) {
        appliquerCourant(courant + 1);
        lignes[courant]?.focus();
        return;
      }
      window.location.assign('/a-traiter');
    });
  }

  /** Message d'état vide DANS la carte (jamais un bloc vide muet). */
  const etatVide = (section, testId, libelle) => {
    // Le gabarit serveur a déjà posé ce message vide : ne pas le doubler.
    if (!section || section.querySelector(`[data-testid="${testId}"]`)) return;
    const message = document.createElement('p');
    message.setAttribute('data-testid', testId);
    message.style.cssText = 'margin:0;padding:14px 16px;color:#616161;font-size:13px';
    message.textContent = libelle;
    section.append(message);
  };

  // Le badge de la maquette (« 12 ») est un compteur : il porte le nombre RÉEL de la file.
  if (sectionAClasser) {
    const entete = sectionAClasser.querySelector('h2')?.nextElementSibling;
    if (entete) entete.textContent = texte((meta.a_traiter || {}).nombre ?? documents.length); // même source que les lignes
  }
  if (documents.length === 0) {
    etatVide(sectionAClasser, 'accueil-a-classer-vide', 'Aucun document en attente de classement.');
  }
  if ((meta.taches || []).length === 0) {
    etatVide(carte('Mes validations'), 'accueil-taches-vide', 'Aucune étape ne vous attend.');
  }
  if ((meta.recents || []).length === 0) {
    etatVide(carte('Récents'), 'accueil-recents-vide', 'Aucun document récemment consulté.');
  }
  if ((valeurs.activite || []).length === 0) {
    etatVide(carte('Activité'), 'accueil-activite-vide', 'Aucune activité enregistrée à votre nom.');
  }

  appliquerCourant(0);

  function formulairePasser(section, action) {
    const bouton = section.querySelector('button[data-testid="accueil-passer"]');
    if (!bouton) return;
    bouton.setAttribute('type', 'button');
    bouton.addEventListener('click', action);
  }

  // ---------------------------------------------------------------- « Tout voir »
  ['accueil.tout-voir', 'accueil.tout-voir-2', 'accueil.tout-voir-3'].forEach((cle) => {
    const geste = (valeurs.gestes || {})[cle] || {};
    if (texte(geste.href) === '') return;
    const lien = principal.querySelector(`[data-testid="${geste.testid}"]`);
    if (lien) lien.setAttribute('href', geste.href);
  });

  // ---------------------------------------------------------------- tâches de workflow
  // Le gabarit rend déjà chaque ligne (icône, titre, émetteur, date, étape, demandeur) : le script ne
  // fait que brancher Valider / Refuser (motif obligatoire) sur la route réelle du moteur.
  const sectionTaches = carte('Mes validations');
  if (sectionTaches) {
    sectionTaches.querySelectorAll('.kg-validation').forEach((bloc) => {
      const document_ = bloc.getAttribute('data-document') || '';
      const erreur = bloc.querySelector('[data-testid="accueil-workflow-erreur"]');
      const formulaire = bloc.querySelector('form.kg-validation-refus');
      const montrerErreur = (message) => {
        if (!erreur) return;
        erreur.textContent = message;
        erreur.hidden = message === '';
      };
      const transition = (vers, motif, refus) => {
        if (vers === '') return Promise.resolve();
        const champs = { document_id: document_, vers };
        if (refus) { champs.refus = '1'; champs.motif = motif; }
        return poster('/workflows/transitions', champs)
          .then((reponse) => {
            if (!reponse.ok) throw new Error(`refus du workflow (${reponse.status})`);
            window.location.reload();
          })
          .catch((e) => montrerErreur(`Transition impossible : ${e.message}`));
      };
      bloc.querySelector('[data-action="valider"]')?.addEventListener('click', () => {
        montrerErreur('');
        transition(bloc.getAttribute('data-vers') || '', '', false);
      });
      bloc.querySelector('[data-action="refuser"]')?.addEventListener('click', () => {
        montrerErreur('');
        if (formulaire) { formulaire.hidden = false; formulaire.querySelector('input')?.focus(); }
      });
      bloc.querySelector('[data-action="annuler-refus"]')?.addEventListener('click', () => {
        if (formulaire) formulaire.hidden = true;
      });
      formulaire?.addEventListener('submit', (evenement) => {
        evenement.preventDefault();
        const motif = (formulaire.querySelector('input')?.value || '').trim();
        if (motif === '') { montrerErreur('Le motif du refus est obligatoire.'); return; }
        transition(bloc.getAttribute('data-vers-refus') || '', motif, true);
      });
    });
  }

  // ---------------------------------------------------------------- récents
  const sectionRecents = carte('Récents');
  if (sectionRecents) {
    const liens = [...sectionRecents.querySelectorAll(':scope > div a')];
    liens.forEach((lien, index) => {
      const recent = (meta.recents || [])[index];
      if (!recent) return;
      lien.setAttribute('href', recent.href);
      lien.setAttribute('data-testid', `recent-document-${recent.id}`);
      const vignette = lien.querySelector('span');
      if (vignette && texte(recent.miniature) !== '') {
        const img = document.createElement('img');
        img.src = recent.miniature;
        img.alt = `Aperçu de ${recent.titre}`;
        img.style.cssText = 'width:62%;aspect-ratio:1/1.414;object-fit:contain;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.18)';
        img.addEventListener('error', () => img.remove());
        vignette.replaceChildren(img);
      }
    });
  }

  // ---------------------------------------------------------------- personnalisation des widgets
  const boutonModifier = principal.querySelector('[data-testid="bouton-modifier-page"]');
  const optionsWidget = principal.querySelector('[data-testid="accueil-options-widget"]');

  // Barre de commandes de l'ancien accueil : la maquette validée n'y porte que « Modifier la page »,
  // mais l'écran précédent donnait aussi un accès direct aux imports. On le remet à côté (aucune
  // fonction perdue), avec sa destination réelle venue du fournisseur — jamais un lien de maquette.
  const lienSecondaire = (href, libelle, nom) => {
    if (!boutonModifier || !href) return;
    // Le serveur peut déjà rendre ce lien (accueil en Twig direct) : jamais de doublon.
    if (document.querySelector(`[data-testid="${nom}"]`)) return;
    const lien = document.createElement('a');
    lien.setAttribute('href', href);
    lien.className = 'k-btn';
    lien.style.cssText = 'text-decoration:none;color:#242424';
    lien.textContent = libelle;
    testid(lien, nom);
    boutonModifier.before(lien);
  };
  lienSecondaire(texte(meta.mes_imports), 'Mes imports', 'tb-mes-imports');

  let disposition = (meta.widgets || []).map((w) => ({ id: String(w.id), taille: String(w.taille), reduit: false }));
  const panneau = construirePanneau();

  function construirePanneau() {
    const catalogue = meta.catalogue || [];
    const boite = document.createElement('section');
    boite.className = 'k-card';
    boite.setAttribute('data-testid', 'catalogue-widgets');
    boite.style.cssText = 'display:none;margin:0;padding:14px 16px;gap:10px';
    const entete = document.createElement('div');
    entete.style.cssText = 'display:flex;align-items:center;gap:8px';
    const titrePanneau = document.createElement('h2');
    titrePanneau.textContent = 'Personnaliser la page';
    const fermer = document.createElement('button');
    fermer.type = 'button';
    fermer.className = 'k-btn';
    fermer.style.cssText = 'margin-left:auto;height:28px';
    fermer.textContent = 'Fermer';
    testid(fermer, 'catalogue-fermer');
    fermer.addEventListener('click', () => { boite.style.display = 'none'; boutonModifier?.setAttribute('aria-expanded', 'false'); });
    entete.append(titrePanneau, fermer);
    const liste = document.createElement('div');
    liste.style.cssText = 'display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:8px';
    catalogue.forEach((widget) => {
      const item = document.createElement('div');
      item.style.cssText = 'display:flex;align-items:center;gap:8px;border:1px solid #f0f0f0;border-radius:6px;padding:8px';
      const choix = document.createElement('input');
      choix.type = 'checkbox';
      choix.setAttribute('data-catalogue-widget', String(widget.id));
      choix.setAttribute('data-testid', `catalogue-ajouter-${widget.id}`);
      choix.style.cssText = 'flex:none;width:16px;height:16px;margin:0';
      const libelle = document.createElement('label');
      libelle.style.cssText = 'display:flex;flex-direction:column;gap:2px;font-size:13px;min-width:0';
      const nom = document.createElement('strong');
      nom.textContent = String(widget.titre);
      const description = document.createElement('span');
      description.style.cssText = 'color:#616161;font-size:12px';
      description.textContent = String(widget.description);
      libelle.append(nom, description);
      const retirer = document.createElement('button');
      retirer.type = 'button';
      retirer.className = 'k-btn';
      retirer.style.cssText = 'margin-left:auto;height:26px;font-size:12px';
      retirer.textContent = 'Retirer';
      testid(retirer, `widget-${widget.id}-retirer`);
      retirer.addEventListener('click', () => basculer(String(widget.id), false));
      choix.addEventListener('change', () => basculer(String(widget.id), choix.checked));
      item.append(choix, libelle, retirer);
      liste.append(item);
    });
    const actions = document.createElement('div');
    actions.style.cssText = 'display:flex;gap:8px;align-items:center';
    const retablir = document.createElement('button');
    retablir.type = 'button';
    retablir.className = 'k-btn';
    retablir.textContent = 'Rétablir par défaut';
    testid(retablir, 'bouton-retablir-page');
    retablir.addEventListener('click', () => enregistrer({ action: 'reinitialiser' }));
    const etat = document.createElement('span');
    etat.setAttribute('role', 'status');
    etat.setAttribute('data-testid', 'catalogue-etat');
    etat.style.cssText = 'font-size:12px;color:#616161';
    actions.append(retablir, etat);
    boite.append(entete, liste, actions);
    principal.append(boite);
    return boite;
  }

  function appliquerDisposition() {
    const presents = new Set(disposition.map((w) => w.id));
    Object.entries(meta.cartes || {}).forEach(([titreCarte, id]) => {
      const section = carte(titreCarte);
      if (!section) return;
      section.style.display = presents.has(String(id)) ? '' : 'none';
    });
    panneau.querySelectorAll('[data-catalogue-widget]').forEach((choix) => {
      choix.checked = presents.has(String(choix.getAttribute('data-catalogue-widget')));
    });
  }

  async function basculer(id, present) {
    const existant = disposition.find((w) => w.id === id);
    if (present && !existant) {
      const definition = (meta.catalogue || []).find((w) => String(w.id) === id);
      disposition.push({ id, taille: String(definition?.tailles?.[0] || '1-2'), reduit: false });
    } else if (!present && existant) {
      disposition = disposition.filter((w) => w.id !== id);
    } else {
      return;
    }
    appliquerDisposition();
    await enregistrer({ widgets: JSON.stringify(disposition) });
  }

  async function enregistrer(champs) {
    const etat = panneau.querySelector('[data-testid="catalogue-etat"]');
    try {
      const reponse = await poster(texte(meta.disposition_url), champs);
      const donnees = await reponse.json().catch(() => null);
      if (!reponse.ok || !donnees || donnees.ok !== true) {
        throw new Error(donnees?.erreur?.cause || `enregistrement refusé (${reponse.status})`);
      }
      memoriserJeton(donnees.csrf);
      if (champs.action === 'reinitialiser') {
        // La page par défaut dépend du rôle : elle est relue par le serveur, jamais devinée ici.
        window.location.reload();
        return;
      }
      disposition = (donnees.widgets || []).map((w) => ({ id: String(w.id), taille: String(w.taille), reduit: false }));
      appliquerDisposition();
      if (etat) etat.textContent = 'Page enregistrée.';
    } catch (erreur) {
      if (etat) etat.textContent = `Personnalisation impossible : ${erreur.message}`;
    }
  }

  if (boutonModifier) {
    boutonModifier.setAttribute('aria-expanded', 'false');
    boutonModifier.addEventListener('click', () => {
      // Le bouton OUVRE la personnalisation (le panneau se referme par « Fermer »), comme avant.
      panneau.style.display = '';
      boutonModifier.setAttribute('aria-expanded', 'true');
      panneau.scrollIntoView({ block: 'nearest' });
    });
  }
  if (optionsWidget) {
    optionsWidget.addEventListener('click', () => {
      panneau.style.display = '';
      boutonModifier?.setAttribute('aria-expanded', 'true');
      panneau.scrollIntoView({ block: 'nearest' });
    });
  }
  appliquerDisposition();
})();
