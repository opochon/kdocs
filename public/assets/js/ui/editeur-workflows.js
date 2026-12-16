/**
 * Éditeur visuel des règles et des workflows (schéma gauche → droite).
 * Aucune bibliothèque externe ; réutilise le modèle GEDv2 (AdaptateurGraphe, ReglesClassement, DepotWorkflows).
 */
(() => {
  const LIBELLES_OPERATEURS = {
    egal: 'Égal à',
    different: 'Différent de',
    contient: 'Contient',
    superieur: 'Supérieur à',
    superieur_ou_egal: 'Supérieur ou égal à',
    inferieur: 'Inférieur à',
    inferieur_ou_egal: 'Inférieur ou égal à',
    dans: 'Dans la liste',
    non_vide: 'Non vide',
  };

  const LIBELLES_CHAMPS_CONDITION = {
    type: 'Type de document',
    emetteur: 'Émetteur',
    titre: 'Titre',
    montant: 'Montant',
    date: 'Date',
    etiquette: 'Étiquette',
    etiquettes: 'Étiquettes',
    texte: 'Texte',
    delai_echeance_jours: "Délai d'échéance (jours)",
  };

  const LIBELLES_ACTIONS = {
    poser: 'Poser un champ / ranger',
    etiqueter: 'Étiqueter',
    demander_validation: 'Lancer un circuit de validation',
    assigner: 'Assigner',
    notifier: 'Notifier',
    appeler_jonction: 'Appeler une jonction',
  };

  const LIBELLES_ALGORITHMES = {
    MATCH_ALL: 'Tous les mots',
    MATCH_ANY: 'Au moins un mot',
    MATCH_LITERAL: 'Expression exacte',
    MATCH_REGEX: 'Expression régulière',
    MATCH_FUZZY: 'Approximatif',
  };

  const LIBELLES_CHAMPS_CLASSEMENT = {
    dossier: 'Ranger dans un dossier',
    type: 'Définir le type',
    emetteur: 'Définir l’émetteur',
    etiquettes: 'Gérer une étiquette',
  };

  function el(tag, attrs = {}, children = []) {
    const node = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs)) {
      if (v === null || v === undefined || v === false) continue;
      if (k === 'className') node.className = String(v);
      else if (k === 'textContent') node.textContent = String(v);
      else if (k === 'disabled' && v === true) node.disabled = true;
      else if (k === 'checked' && v === true) node.checked = true;
      else if (k.startsWith('on') && typeof v === 'function') node.addEventListener(k.slice(2).toLowerCase(), v);
      else node.setAttribute(k, String(v));
    }
    for (const child of Array.isArray(children) ? children : [children]) {
      if (child === null || child === undefined) continue;
      node.appendChild(typeof child === 'string' ? document.createTextNode(child) : child);
    }
    return node;
  }

  function flecheSvg() {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('class', 'kg-editeur-fleche');
    svg.setAttribute('viewBox', '0 0 24 16');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.8');
    svg.setAttribute('aria-hidden', 'true');
    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    path.setAttribute('d', 'M2 8h18M15 3l5 5-5 5');
    svg.appendChild(path);
    return svg;
  }

  function selectElement(options, valeur, attrs = {}) {
    const s = el('select', { className: 'kg-editeur-saisie', ...attrs });
    for (const [val, label] of Object.entries(options)) {
      const opt = el('option', { value: val, textContent: label });
      if (String(val) === String(valeur ?? '')) opt.selected = true;
      s.appendChild(opt);
    }
    return s;
  }

  function majCsrf(nouveau) {
    if (!nouveau) return;
    const hidden = document.getElementById('editeur-csrf');
    if (hidden) hidden.value = nouveau;
    const meta = document.querySelector('meta[name="ged-csrf"]');
    if (meta) meta.setAttribute('content', nouveau);
    document.querySelectorAll('input[name="csrf"]').forEach((inp) => { inp.value = nouveau; });
  }

  function lireCsrf() {
    return document.getElementById('editeur-csrf')?.value
      || document.querySelector('meta[name="ged-csrf"]')?.getAttribute('content')
      || '';
  }

  // ------------------------------------------------------------------ Éditeur principal (/workflows/circuits/{id}/editeur)
  const racine = document.querySelector('[data-testid="workflows-editeur"]');
  if (racine) {
    const donneesEl = document.getElementById('editeur-donnees');
    let donnees = {};
    try { donnees = JSON.parse(donneesEl?.textContent || '{}'); } catch { donnees = {}; }

    const peutGerer = racine.getAttribute('data-peut-gerer') === '1';
    const peutAdministrer = racine.getAttribute('data-peut-administrer') === '1' || peutGerer;
    const statutEl = document.getElementById('editeur-statut');
    const selecteurCircuit = document.getElementById('editeur-selecteur-circuit');
    if (selecteurCircuit) {
      selecteurCircuit.addEventListener('change', () => {
        window.location.assign(`/workflows/circuits/${selecteurCircuit.value}/editeur`);
      });
    }

    const afficherStatut = (msg, ok = true) => {
      if (!statutEl) return;
      statutEl.textContent = msg;
      statutEl.className = 'kg-editeur-statut ' + (ok ? 'kg-editeur-statut--ok' : 'kg-editeur-statut--err');
    };

    const graphe = donnees.graphe || { nom: 'Circuit', gabarit: null, actif: true, noeuds: [], liens: [] };
    const cheminEssai = new Set(donnees.essai?.chemin || []);
    const champsPosables = donnees.champs_posables || ['titre', 'type', 'emetteur', 'date', 'montant', 'statut'];
    const declencheursOptions = donnees.declencheurs || { document_depose: 'Document déposé', document_modifie: 'Document mis à jour', echeance: 'Échéance planifiée' };

    const indexNoeuds = () => {
      const map = new Map();
      for (const n of graphe.noeuds || []) map.set(n.id, n);
      return map;
    };

    const extraireChaines = () => {
      const map = indexNoeuds();
      const sortants = new Map();
      for (const l of graphe.liens || []) {
        if (!sortants.has(l.de)) sortants.set(l.de, []);
        sortants.get(l.de).push(l);
      }
      const chaines = [];
      for (const n of graphe.noeuds || []) {
        if (n.genre !== 'declencheur') continue;
        const noeuds = [n];
        const vus = new Set([n.id]);
        let cur = n.id;
        while ((sortants.get(cur) || []).length > 0) {
          const lien = sortants.get(cur)[0];
          const suiv = map.get(lien.vers);
          if (!suiv || vus.has(suiv.id)) break;
          vus.add(suiv.id);
          noeuds.push(suiv);
          cur = suiv.id;
        }
        chaines.push(noeuds);
      }
      return chaines;
    };

    const etatsCircuit = () => (graphe.noeuds || []).filter((n) => n.genre === 'etat');

    const prochainId = (prefix) => {
      const existants = new Set((graphe.noeuds || []).map((n) => n.id).concat((graphe.liens || []).map((l) => l.id)));
      let i = 1;
      while (existants.has(`${prefix}${i}`)) i++;
      return `${prefix}${i}`;
    };

    const insererApres = (noeudPrecedent, nouveauNoeud) => {
      graphe.noeuds.push(nouveauNoeud);
      const lienSortant = (graphe.liens || []).find((l) => l.de === noeudPrecedent.id);
      if (lienSortant) {
        const ancienVers = lienSortant.vers;
        lienSortant.vers = nouveauNoeud.id;
        graphe.liens.push({ id: prochainId('l_'), de: nouveauNoeud.id, vers: ancienVers, sortie: 'default' });
      } else {
        graphe.liens.push({ id: prochainId('l_'), de: noeudPrecedent.id, vers: nouveauNoeud.id, sortie: 'default' });
      }
      rendreTout();
    };

    const retirerNoeudRegle = (noeudId) => {
      const entrant = (graphe.liens || []).find((l) => l.vers === noeudId);
      const sortant = (graphe.liens || []).find((l) => l.de === noeudId);
      graphe.liens = (graphe.liens || []).filter((l) => l.de !== noeudId && l.vers !== noeudId);
      if (entrant && sortant) {
        graphe.liens.push({ id: prochainId('l_'), de: entrant.de, vers: sortant.vers, sortie: 'default' });
      }
      graphe.noeuds = (graphe.noeuds || []).filter((n) => n.id !== noeudId);
      rendreTout();
    };

    const retirerChaine = (chaineNoeuds) => {
      const ids = new Set(chaineNoeuds.map((n) => n.id));
      graphe.noeuds = (graphe.noeuds || []).filter((n) => !ids.has(n.id));
      graphe.liens = (graphe.liens || []).filter((l) => !ids.has(l.de) && !ids.has(l.vers));
      rendreTout();
    };

    const decrireDestinationChaine = (actions) => {
      if (!actions.length) return 'Aucune action définie';
      const derniere = actions[actions.length - 1];
      const cfg = derniere.config || {};
      if (cfg.type === 'demander_validation' || cfg.type === 'assigner') {
        const cible = cfg.vers ? `état « ${cfg.vers} »` : 'état initial';
        const role = cfg.assigne ? ` (${cfg.assigne})` : '';
        return `Circuit « ${cfg.circuit || 'courant'} » → ${cible}${role}`;
      }
      if (cfg.type === 'poser') return `${cfg.champ || 'champ'} = ${cfg.valeur ?? ''}`;
      if (cfg.type === 'etiqueter') return `Étiquette « ${cfg.etiquette || ''} »`;
      if (cfg.type === 'notifier') return `Notifier ${cfg.destinataire || 'responsable'}`;
      if (cfg.type === 'appeler_jonction') return `Jonction « ${cfg.cible || ''} »`;
      return cfg.type || 'Action';
    };

    const rendreNoeudCondition = (noeud, idx) => {
      const cfg = noeud.config || (noeud.config = { champ: 'emetteur', operateur: 'egal', valeur: '' });
      const selectChamp = selectElement(LIBELLES_CHAMPS_CONDITION, cfg.champ || 'emetteur', {
        disabled: !peutGerer,
        'data-testid': `condition-champ-${noeud.id}`,
        'aria-label': 'Champ de la condition',
      });
      selectChamp.addEventListener('change', () => {
        cfg.champ = selectChamp.value;
        noeud.type = `condition_${cfg.champ}`;
      });

      const selectOp = selectElement(LIBELLES_OPERATEURS, cfg.operateur || 'egal', {
        disabled: !peutGerer,
        'data-testid': `condition-operateur-${noeud.id}`,
        'aria-label': 'Opérateur de la condition',
      });
      selectOp.addEventListener('change', () => { cfg.operateur = selectOp.value; });

      const inputVal = el('input', {
        className: 'kg-editeur-saisie',
        type: (cfg.champ === 'montant' || cfg.champ === 'delai_echeance_jours') ? 'number' : (cfg.champ === 'date' ? 'date' : 'text'),
        value: cfg.valeur ?? '',
        disabled: !peutGerer,
        'data-testid': `condition-valeur-${noeud.id}`,
        'aria-label': 'Valeur de la condition',
      });
      inputVal.addEventListener('input', () => {
        cfg.valeur = (cfg.champ === 'montant' || cfg.champ === 'delai_echeance_jours') && inputVal.value !== ''
          ? Number(inputVal.value) : inputVal.value;
      });

      return el('article', {
        className: 'kg-editeur-noeud kg-editeur-noeud--condition' + (cheminEssai.has(noeud.id) ? ' kg-editeur-noeud--actif' : ''),
        'data-testid': `editeur-noeud-${noeud.id}`,
      }, [
        el('div', { className: 'kg-editeur-noeud-tete' }, [
          el('span', { textContent: `Condition ${idx + 1}` }),
          peutGerer ? el('button', {
            type: 'button',
            className: 'kg-btn kg-btn--sm',
            textContent: '×',
            'aria-label': 'Retirer cette condition',
            'data-testid': `retirer-noeud-${noeud.id}`,
            onClick: () => retirerNoeudRegle(noeud.id),
          }) : null,
        ]),
        el('label', { className: 'kg-editeur-champ' }, ['Champ', selectChamp]),
        el('label', { className: 'kg-editeur-champ' }, ['Opérateur', selectOp]),
        el('label', { className: 'kg-editeur-champ' }, ['Valeur', inputVal]),
      ]);
    };

    const rendreNoeudAction = (noeud, idx, nbActions, onDestinationChange) => {
      const cfg = noeud.config || (noeud.config = { type: 'etiqueter', etiquette: '' });
      const corps = el('div', { className: 'kg-d-flex kg-dir-column kg-gap-6px' });

      const remplirChampsAction = () => {
        corps.innerHTML = '';
        const type = cfg.type || 'poser';
        if (type === 'poser') {
          const optsChamps = {};
          for (const c of champsPosables) optsChamps[c] = c;
          const sel = selectElement(optsChamps, cfg.champ || champsPosables[0], { disabled: !peutGerer, 'data-testid': `action-champ-${noeud.id}` });
          sel.addEventListener('change', () => { cfg.champ = sel.value; onDestinationChange(); });
          const inp = el('input', { className: 'kg-editeur-saisie', value: cfg.valeur ?? '', disabled: !peutGerer, 'data-testid': `action-valeur-${noeud.id}` });
          inp.addEventListener('input', () => { cfg.valeur = inp.value; onDestinationChange(); });
          corps.append(el('label', { className: 'kg-editeur-champ' }, ['Champ', sel]), el('label', { className: 'kg-editeur-champ' }, ['Valeur', inp]));
        } else if (type === 'etiqueter') {
          const inp = el('input', { className: 'kg-editeur-saisie', value: cfg.etiquette || '', disabled: !peutGerer, 'data-testid': `action-etiquette-${noeud.id}` });
          inp.addEventListener('input', () => { cfg.etiquette = inp.value; onDestinationChange(); });
          corps.append(el('label', { className: 'kg-editeur-champ' }, ['Étiquette', inp]));
        } else if (type === 'demander_validation' || type === 'assigner') {
          const inpCircuit = el('input', { className: 'kg-editeur-saisie', value: cfg.circuit || graphe.gabarit || graphe.nom || '', disabled: !peutGerer, 'data-testid': `action-circuit-${noeud.id}` });
          inpCircuit.addEventListener('input', () => { cfg.circuit = inpCircuit.value; onDestinationChange(); });
          const etatsOpts = { '': '(état initial)' };
          for (const e of etatsCircuit()) {
            const nomEtat = e.config?.nom || '';
            if (nomEtat) etatsOpts[nomEtat] = e.config?.libelle || nomEtat;
          }
          const selVers = selectElement(etatsOpts, cfg.vers || '', { disabled: !peutGerer, 'data-testid': `action-vers-${noeud.id}` });
          selVers.addEventListener('change', () => { cfg.vers = selVers.value; onDestinationChange(); });
          const inpAssigne = el('input', { className: 'kg-editeur-saisie', value: cfg.assigne || '', disabled: !peutGerer, 'data-testid': `action-assigne-${noeud.id}` });
          inpAssigne.addEventListener('input', () => { cfg.assigne = inpAssigne.value; onDestinationChange(); });
          corps.append(
            el('label', { className: 'kg-editeur-champ' }, ['Circuit', inpCircuit]),
            el('label', { className: 'kg-editeur-champ' }, ['État visé', selVers]),
            el('label', { className: 'kg-editeur-champ' }, ['Rôle assigné', inpAssigne]),
          );
        } else if (type === 'notifier') {
          const inpDest = el('input', { className: 'kg-editeur-saisie', value: cfg.destinataire || 'responsable', disabled: !peutGerer });
          inpDest.addEventListener('input', () => { cfg.destinataire = inpDest.value; onDestinationChange(); });
          const inpMsg = el('input', { className: 'kg-editeur-saisie', value: cfg.message || '', disabled: !peutGerer });
          inpMsg.addEventListener('input', () => { cfg.message = inpMsg.value; onDestinationChange(); });
          corps.append(el('label', { className: 'kg-editeur-champ' }, ['Destinataire', inpDest]), el('label', { className: 'kg-editeur-champ' }, ['Message', inpMsg]));
        } else if (type === 'appeler_jonction') {
          const inpCible = el('input', { className: 'kg-editeur-saisie', value: cfg.cible || '', disabled: !peutGerer });
          inpCible.addEventListener('input', () => { cfg.cible = inpCible.value; onDestinationChange(); });
          corps.append(el('label', { className: 'kg-editeur-champ' }, ['Jonction', inpCible]));
        }
      };

      const selectType = selectElement(LIBELLES_ACTIONS, cfg.type || 'poser', {
        disabled: !peutGerer,
        'data-testid': `action-type-${noeud.id}`,
        'aria-label': "Type d'action",
      });
      selectType.addEventListener('change', () => {
        cfg.type = selectType.value;
        noeud.type = `action_${cfg.type}`;
        remplirChampsAction();
        onDestinationChange();
      });
      remplirChampsAction();

      return el('article', {
        className: 'kg-editeur-noeud kg-editeur-noeud--action' + (cheminEssai.has(noeud.id) ? ' kg-editeur-noeud--actif' : ''),
        'data-testid': `editeur-noeud-${noeud.id}`,
      }, [
        el('div', { className: 'kg-editeur-noeud-tete' }, [
          el('span', { textContent: `Action ${idx + 1}` }),
          (peutGerer && nbActions > 1) ? el('button', {
            type: 'button',
            className: 'kg-btn kg-btn--sm',
            textContent: '×',
            'aria-label': 'Retirer cette action',
            'data-testid': `retirer-noeud-${noeud.id}`,
            onClick: () => retirerNoeudRegle(noeud.id),
          }) : null,
        ]),
        el('label', { className: 'kg-editeur-champ' }, ['Action', selectType]),
        corps,
      ]);
    };

    const rendreChaines = () => {
      const conteneur = document.getElementById('editeur-canevas');
      if (!conteneur) return;
      conteneur.innerHTML = '';
      const chaines = extraireChaines();
      if (!chaines.length) {
        conteneur.appendChild(el('p', { className: 'kg-muted kg-m-0', textContent: 'Aucune règle définie sur ce circuit. Ajoutez une règle pour commencer.', 'data-testid': 'editeur-aucune-regle' }));
        return;
      }

      chaines.forEach((noeudsChaine, index) => {
        const declencheur = noeudsChaine[0];
        const cfgDecl = declencheur.config || (declencheur.config = { evenement: 'document_depose' });
        const statut = cfgDecl.statut || '';
        const estProposee = statut === 'proposee';
        const estVeille = cfgDecl.actif === false;

        const conditions = noeudsChaine.filter((n) => n.genre === 'condition');
        const actions = noeudsChaine.filter((n) => n.genre === 'action');

        const ligne = el('div', {
          className: 'kg-editeur-chaine' + (estProposee ? ' kg-editeur-chaine--proposee' : '') + (estVeille ? ' kg-editeur-chaine--veille' : ''),
          'data-testid': `editeur-chaine-${index}`,
        });

        const destTexte = el('div', { className: 'kg-editeur-noeud-titre', 'data-testid': `editeur-destination-${index}`, textContent: decrireDestinationChaine(actions) });
        const majDestination = () => { destTexte.textContent = decrireDestinationChaine(actions); };

        // 1. Nœud Déclencheur
        const inpNom = el('input', {
          className: 'kg-editeur-saisie',
          value: declencheur.nom || '',
          disabled: !peutGerer,
          'data-testid': `regle-nom-${index}`,
          'aria-label': 'Nom de la règle',
        });
        inpNom.addEventListener('input', () => { declencheur.nom = inpNom.value; });

        const selEvt = selectElement(declencheursOptions, cfgDecl.evenement || 'document_depose', {
          disabled: !peutGerer,
          'data-testid': `regle-declencheur-${index}`,
          'aria-label': 'Déclencheur',
        });
        selEvt.addEventListener('change', () => { cfgDecl.evenement = selEvt.value; });

        const btnsDecl = [];
        if (peutGerer) {
          btnsDecl.push(el('button', {
            type: 'button',
            className: 'kg-btn kg-btn--sm',
            textContent: '+ Condition',
            'data-testid': `ajouter-condition-${index}`,
            onClick: () => insererApres(declencheur, {
              id: prochainId('c_'),
              genre: 'condition',
              type: 'condition_emetteur',
              nom: 'Nouvelle condition',
              x: 240,
              y: 40 + index * 190,
              config: { champ: 'emetteur', operateur: 'egal', valeur: '' },
            }),
          }));
          btnsDecl.push(el('button', {
            type: 'button',
            className: 'kg-btn kg-btn--sm',
            textContent: '+ Action',
            'data-testid': `ajouter-action-${index}`,
            onClick: () => insererApres(noeudsChaine[noeudsChaine.length - 1], {
              id: prochainId('a_'),
              genre: 'action',
              type: 'action_etiqueter',
              nom: 'Étiqueter',
              x: 460,
              y: 40 + index * 190,
              config: { type: 'etiqueter', etiquette: '' },
            }),
          }));
          if (estProposee) {
            btnsDecl.push(el('button', {
              type: 'button',
              className: 'kg-btn kg-btn--pri kg-btn--sm',
              textContent: 'Valider',
              'data-testid': `editeur-valider-regle-${index}`,
              onClick: () => {
                cfgDecl.statut = 'validee';
                cfgDecl.actif = true;
                rendreChaines();
                afficherStatut('Règle validée — cliquez sur Enregistrer pour persister.', true);
              },
            }));
            btnsDecl.push(el('button', {
              type: 'button',
              className: 'kg-btn kg-btn--sm',
              textContent: 'Refuser',
              'data-testid': `editeur-refuser-regle-${index}`,
              onClick: () => {
                cfgDecl.statut = 'refusee';
                cfgDecl.actif = false;
                rendreChaines();
                afficherStatut('Règle refusée (mise en veille) — cliquez sur Enregistrer.', true);
              },
            }));
          }
        }

        ligne.appendChild(el('article', {
          className: 'kg-editeur-noeud kg-editeur-noeud--declencheur' + (cheminEssai.has(declencheur.id) ? ' kg-editeur-noeud--actif' : ''),
          'data-testid': `editeur-noeud-${declencheur.id}`,
        }, [
          el('div', { className: 'kg-editeur-noeud-tete' }, [
            el('span', { textContent: 'Déclencheur' }),
            estProposee ? el('span', { className: 'kg-badge kg-badge--warn', textContent: 'Proposée' }) : null,
            peutGerer ? el('button', {
              type: 'button',
              className: 'kg-btn kg-btn--sm',
              textContent: '×',
              'aria-label': 'Retirer cette règle',
              'data-testid': `retirer-regle-${index}`,
              onClick: () => retirerChaine(noeudsChaine),
            }) : null,
          ]),
          el('label', { className: 'kg-editeur-champ' }, ['Nom', inpNom]),
          el('label', { className: 'kg-editeur-champ' }, ['Événement', selEvt]),
          btnsDecl.length ? el('div', { className: 'kg-editeur-noeud-actions' }, btnsDecl) : null,
        ]));

        // 2. Conditions
        conditions.forEach((cond, cIdx) => {
          ligne.appendChild(flecheSvg());
          ligne.appendChild(rendreNoeudCondition(cond, cIdx));
        });

        // 3. Actions
        actions.forEach((act, aIdx) => {
          ligne.appendChild(flecheSvg());
          ligne.appendChild(rendreNoeudAction(act, aIdx, actions.length, majDestination));
        });

        // 4. Destination finale
        ligne.appendChild(flecheSvg());
        ligne.appendChild(el('article', {
          className: 'kg-editeur-noeud kg-editeur-noeud--destination',
          'data-testid': `editeur-noeud-destination-${index}`,
        }, [
          el('div', { className: 'kg-editeur-noeud-tete' }, [el('span', { textContent: 'Destination finale' })]),
          destTexte,
          el('div', { className: 'kg-muted', textContent: estVeille ? 'En veille' : (estProposee ? 'En attente de validation' : 'Active') }),
        ]));

        conteneur.appendChild(ligne);
      });
    };

    const rendreEtatsEtTransitions = () => {
      const contEtats = document.getElementById('editeur-etats');
      const contTrans = document.getElementById('editeur-transitions');
      if (!contEtats || !contTrans) return;
      contEtats.innerHTML = '';
      contTrans.innerHTML = '';

      const etats = etatsCircuit();
      etats.forEach((etat, idx) => {
        if (idx > 0) contEtats.appendChild(flecheSvg());
        const cfg = etat.config || (etat.config = { nom: '', libelle: '', initial: false, final: false });
        const inpNom = el('input', { className: 'kg-editeur-saisie', value: cfg.nom || '', disabled: !peutGerer, 'data-testid': `etat-nom-${idx}` });
        inpNom.addEventListener('input', () => { cfg.nom = inpNom.value; });
        const inpLib = el('input', { className: 'kg-editeur-saisie', value: cfg.libelle || '', disabled: !peutGerer, 'data-testid': `etat-libelle-${idx}` });
        inpLib.addEventListener('input', () => { cfg.libelle = inpLib.value; etat.nom = inpLib.value; });

        const chkInit = el('input', { type: 'checkbox', checked: !!cfg.initial, disabled: !peutGerer });
        chkInit.addEventListener('change', () => { cfg.initial = chkInit.checked; });
        const chkFin = el('input', { type: 'checkbox', checked: !!cfg.final, disabled: !peutGerer });
        chkFin.addEventListener('change', () => { cfg.final = chkFin.checked; });

        contEtats.appendChild(el('article', {
          className: 'kg-editeur-noeud kg-editeur-noeud--etat' + (cheminEssai.has(etat.id) ? ' kg-editeur-noeud--actif' : ''),
          'data-testid': `editeur-etat-${cfg.nom || etat.id}`,
        }, [
          el('div', { className: 'kg-editeur-noeud-tete' }, [
            el('span', { textContent: 'État' }),
            peutGerer ? el('button', {
              type: 'button',
              className: 'kg-btn kg-btn--sm',
              textContent: '×',
              'aria-label': 'Retirer cet état',
              onClick: () => {
                graphe.noeuds = (graphe.noeuds || []).filter((n) => n.id !== etat.id);
                graphe.liens = (graphe.liens || []).filter((l) => l.de !== etat.id && l.vers !== etat.id);
                rendreEtatsEtTransitions();
              },
            }) : null,
          ]),
          el('label', { className: 'kg-editeur-champ' }, ['Libellé', inpLib]),
          el('label', { className: 'kg-editeur-champ' }, ['Identifiant', inpNom]),
          el('div', { className: 'kg-d-flex kg-gap-8px' }, [
            el('label', { className: 'kg-d-flex kg-items-center kg-gap-4px' }, [chkInit, 'Initial']),
            el('label', { className: 'kg-d-flex kg-items-center kg-gap-4px' }, [chkFin, 'Final']),
          ]),
        ]));
      });

      const etatIds = new Set(etats.map((e) => e.id));
      const transitions = (graphe.liens || []).filter((l) => etatIds.has(l.de) && etatIds.has(l.vers));
      const optsEtats = {};
      for (const e of etats) optsEtats[e.id] = e.config?.libelle || e.config?.nom || e.id;

      transitions.forEach((tr, idx) => {
        const selDe = selectElement(optsEtats, tr.de, { disabled: !peutGerer, 'aria-label': 'État de départ' });
        selDe.addEventListener('change', () => { tr.de = selDe.value; });
        const selVers = selectElement(optsEtats, tr.vers, { disabled: !peutGerer, 'aria-label': 'État cible' });
        selVers.addEventListener('change', () => { tr.vers = selVers.value; });
        const inpLib = el('input', { className: 'kg-editeur-saisie', value: tr.libelle || '', placeholder: 'Libellé', disabled: !peutGerer });

        inpLib.addEventListener('input', () => { tr.libelle = inpLib.value; });

        // Contraintes portées par la transition : l'acteur nommé et l'assigné suivant sont
        // enregistrés dans le dessin, et la condition (ex. montant > 1000) est évaluée par le moteur.
        const inpActeur = el('input', {
          className: 'kg-editeur-saisie', value: tr.acteur || '',
          placeholder: 'ex. catherine, systeme', disabled: !peutGerer,
          'data-testid': `transition-acteur-${idx}`,
        });
        inpActeur.addEventListener('input', () => {
          const v = inpActeur.value.trim();
          if (v) tr.acteur = v; else delete tr.acteur;
        });
        const inpAssigne = el('input', {
          className: 'kg-editeur-saisie', value: tr.assigne || '',
          placeholder: 'ex. stephane', disabled: !peutGerer,
          'data-testid': `transition-assigne-${idx}`,
        });
        inpAssigne.addEventListener('input', () => {
          // Une valeur vide est explicite : l'instance n'est plus assignée à l'étape suivante.
          tr.assigne = inpAssigne.value.trim();
        });
        const inpNotifier = el('input', {
          className: 'kg-editeur-saisie', value: tr.notifier || '',
          placeholder: 'destinataire', disabled: !peutGerer,
          'data-testid': `transition-notifier-${idx}`,
        });
        inpNotifier.addEventListener('input', () => {
          const v = inpNotifier.value.trim();
          if (v) tr.notifier = v; else delete tr.notifier;
        });

        const condition = Array.isArray(tr.conditions) && tr.conditions.length ? tr.conditions[0] : null;
        const selChampCond = selectElement(
          { '': 'Sans condition', montant: 'Montant', type: 'Type', emetteur: 'Émetteur' },
          condition?.champ || '',
          { disabled: !peutGerer, 'data-testid': `transition-condition-champ-${idx}` },
        );
        const selOpCond = selectElement(
          { egal: '=', superieur: '>', superieur_ou_egal: '≥', inferieur: '<', inferieur_ou_egal: '≤' },
          condition?.operateur || 'egal',
          { disabled: !peutGerer, 'data-testid': `transition-condition-operateur-${idx}` },
        );
        const inpValCond = el('input', {
          className: 'kg-editeur-saisie',
          value: condition && condition.valeur !== undefined ? String(condition.valeur) : '',
          placeholder: 'valeur (ex. 1000)', disabled: !peutGerer,
          'data-testid': `transition-condition-valeur-${idx}`,
        });
        const majCondition = () => {
          if (!selChampCond.value) {
            delete tr.conditions;
            return;
          }
          tr.conditions = [{ champ: selChampCond.value, operateur: selOpCond.value, valeur: inpValCond.value }];
        };
        selChampCond.addEventListener('change', majCondition);
        selOpCond.addEventListener('change', majCondition);
        inpValCond.addEventListener('input', majCondition);

        contTrans.appendChild(el('div', {
          className: 'kg-editeur-transition kg-d-flex kg-wrap-wrap kg-items-center kg-gap-8px',
          'data-testid': `editeur-transition-${idx}`,
        }, [
          selDe,
          flecheSvg(),
          selVers,
          inpLib,
          el('label', { className: 'kg-editeur-champ' }, ['Acteur autorisé', inpActeur]),
          el('label', { className: 'kg-editeur-champ' }, ['Assigné après', inpAssigne]),
          el('label', { className: 'kg-editeur-champ' }, ['Condition', el('div', { className: 'kg-d-flex kg-gap-4px' }, [
            selChampCond, selOpCond, inpValCond,
          ])]),
          el('label', { className: 'kg-editeur-champ' }, ['Notifier', inpNotifier]),
          peutGerer ? el('button', {
            type: 'button',
            className: 'kg-btn kg-btn--sm',
            textContent: 'Retirer',
            onClick: () => {
              graphe.liens = (graphe.liens || []).filter((l) => l !== tr);
              rendreEtatsEtTransitions();
            },
          }) : null,
        ]));
      });

      if (peutGerer && etats.length >= 2) {
        contTrans.appendChild(el('div', {}, [
          el('button', {
            type: 'button',
            className: 'kg-btn kg-btn--sm',
            textContent: '+ Ajouter une transition',
            'data-testid': 'editeur-ajouter-transition',
            onClick: () => {
              graphe.liens.push({
                id: prochainId('t_'),
                de: etats[0].id,
                vers: etats[etats.length - 1].id,
                sortie: 'default',
                libelle: 'Valider',
                permission: 'workflow.transition.' + (etats[etats.length - 1].config?.nom || 'valide'),
                acteur: '',
                assigne: '',
                notifier: '',
              });
              rendreEtatsEtTransitions();
            },
          }),
        ]));
      }
    };

    const rendreClassement = () => {
      const cont = document.getElementById('editeur-classement');
      if (!cont) return;
      const regles = donnees.regles_classement || [];
      if (!regles.length) return;
      cont.innerHTML = '';

      regles.forEach((r) => {
        const estProposee = !!r.proposee || r.statut === 'proposee';
        const ligne = el('div', {
          className: 'kg-editeur-chaine' + (estProposee ? ' kg-editeur-chaine--proposee' : '') + (!r.actif && !estProposee ? ' kg-editeur-chaine--veille' : ''),
          'data-testid': `editeur-classement-${r.id}`,
        });

        const inpEmetteur = el('input', {
          className: 'kg-editeur-saisie',
          value: r.emetteur || '',
          placeholder: 'Tous les émetteurs',
          disabled: !peutAdministrer,
          'data-testid': `classement-emetteur-${r.id}`,
        });
        inpEmetteur.addEventListener('input', () => { r.emetteur = inpEmetteur.value; });

        const inpMotif = el('input', {
          className: 'kg-editeur-saisie',
          value: r.motif || '',
          placeholder: 'Motif texte',
          disabled: !peutAdministrer,
          'data-testid': `classement-motif-${r.id}`,
        });
        inpMotif.addEventListener('input', () => { r.motif = inpMotif.value; });

        const selAlgo = selectElement(LIBELLES_ALGORITHMES, r.algorithme || 'MATCH_LITERAL', {
          disabled: !peutAdministrer,
          'data-testid': `classement-algo-${r.id}`,
        });
        selAlgo.addEventListener('change', () => { r.algorithme = selAlgo.value; });

        const selChamp = selectElement(LIBELLES_CHAMPS_CLASSEMENT, r.champ || 'dossier', {
          disabled: !peutAdministrer,
          'data-testid': `classement-champ-${r.id}`,
        });
        selChamp.addEventListener('change', () => { r.champ = selChamp.value; });

        const inpValeur = el('input', {
          className: 'kg-editeur-saisie',
          value: r.valeur || '',
          placeholder: 'ex. dossier/{année}',
          disabled: !peutAdministrer,
          'data-testid': `classement-valeur-${r.id}`,
        });
        inpValeur.addEventListener('input', () => { r.valeur = inpValeur.value; });

        const envoyerClassement = async (action) => {
          const csrf = lireCsrf();
          const body = new URLSearchParams({
            csrf,
            id: r.id,
            action,
            emetteur: r.emetteur || '',
            motif: r.motif || '',
            algorithme: r.algorithme || 'MATCH_LITERAL',
            champ: r.champ || 'dossier',
            valeur: r.valeur || '',
            action_etiquette: r.action || 'ajouter',
          });
          const rep = await fetch(donnees.urls?.regle_classement || '/metadonnees/regle-classement', {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-CSRF-Token': csrf },
            body,
          });
          const res = await rep.json().catch(() => ({ ok: false, cause: 'Réponse invalide' }));
          if (res.csrf) majCsrf(res.csrf);
          if (!rep.ok || !res.ok) {
            afficherStatut(res.cause || 'Échec de l’enregistrement', false);
            return;
          }
          if (action === 'valider') { r.proposee = false; r.statut = 'validee'; r.actif = true; rendreClassement(); }
          if (action === 'refuser') { r.proposee = false; r.statut = 'refusee'; r.actif = false; rendreClassement(); }
          afficherStatut(`Règle de rangement « ${r.id} » enregistrée.`, true);
        };

        // Déclencheur
        ligne.appendChild(el('article', { className: 'kg-editeur-noeud kg-editeur-noeud--declencheur' }, [
          el('div', { className: 'kg-editeur-noeud-tete' }, [
            el('span', { textContent: 'Déclencheur' }),
            estProposee ? el('span', { className: 'kg-badge kg-badge--warn', textContent: 'Proposée', 'data-testid': `editeur-badge-proposee-${r.id}` }) : null,
          ]),
          el('div', { className: 'kg-editeur-noeud-titre', textContent: 'Pièce arrivée / classée' }),
          el('div', { className: 'kg-muted', textContent: r.auteur || 'système' }),
        ]));

        // Condition
        ligne.appendChild(flecheSvg());
        ligne.appendChild(el('article', { className: 'kg-editeur-noeud kg-editeur-noeud--condition' }, [
          el('div', { className: 'kg-editeur-noeud-tete' }, [el('span', { textContent: 'Conditions' })]),
          el('label', { className: 'kg-editeur-champ' }, ['Émetteur', inpEmetteur]),
          el('label', { className: 'kg-editeur-champ' }, ['Motif', inpMotif]),
          el('label', { className: 'kg-editeur-champ' }, ['Correspondance', selAlgo]),
        ]));

        // Action
        ligne.appendChild(flecheSvg());
        ligne.appendChild(el('article', { className: 'kg-editeur-noeud kg-editeur-noeud--action' }, [
          el('div', { className: 'kg-editeur-noeud-tete' }, [el('span', { textContent: 'Action' })]),
          el('label', { className: 'kg-editeur-champ' }, ['Effet', selChamp]),
        ]));

        // Destination finale
        ligne.appendChild(flecheSvg());
        ligne.appendChild(el('article', { className: 'kg-editeur-noeud kg-editeur-noeud--destination' }, [
          el('div', { className: 'kg-editeur-noeud-tete' }, [el('span', { textContent: 'Destination finale' })]),
          el('label', { className: 'kg-editeur-champ' }, ['Cible (ex. dossier/{année})', inpValeur]),
          peutAdministrer ? el('div', { className: 'kg-editeur-noeud-actions' }, [
            el('button', {
              type: 'button',
              className: 'kg-btn kg-btn--pri kg-btn--sm',
              textContent: 'Enregistrer',
              'data-testid': `classement-enregistrer-${r.id}`,
              onClick: () => envoyerClassement('modifier'),
            }),
            estProposee ? el('button', {
              type: 'button',
              className: 'kg-btn kg-btn--sm',
              textContent: 'Valider',
              'data-testid': `editeur-valider-classement-${r.id}`,
              onClick: () => envoyerClassement('valider'),
            }) : null,
            estProposee ? el('button', {
              type: 'button',
              className: 'kg-btn kg-btn--sm',
              textContent: 'Refuser',
              'data-testid': `editeur-refuser-classement-${r.id}`,
              onClick: () => envoyerClassement('refuser'),
            }) : null,
          ]) : null,
        ]));

        cont.appendChild(ligne);
      });
    };

    const rendreTout = () => {
      rendreChaines();
      rendreEtatsEtTransitions();
      rendreClassement();
    };

    if (peutGerer) {
      document.getElementById('editeur-ajouter-regle')?.addEventListener('click', () => {
        const y = 40 + extraireChaines().length * 190;
        const idDecl = prochainId('r_t_');
        const idAct = prochainId('r_a_');
        graphe.noeuds.push(
          { id: idDecl, genre: 'declencheur', type: 'declencheur', nom: 'Nouvelle règle', x: 40, y, config: { evenement: 'document_depose' } },
          { id: idAct, genre: 'action', type: 'action_etiqueter', nom: 'Étiqueter', x: 260, y, config: { type: 'etiqueter', etiquette: 'À classer' } },
        );
        graphe.liens.push({ id: prochainId('l_'), de: idDecl, vers: idAct, sortie: 'default' });
        rendreTout();
      });

      document.getElementById('editeur-ajouter-etat')?.addEventListener('click', () => {
        const n = etatsCircuit().length;
        graphe.noeuds.push({
          id: prochainId('e_'),
          genre: 'etat',
          type: 'etat',
          nom: `État ${n + 1}`,
          x: 40 + n * 210,
          y: 300,
          config: { nom: `etat_${n + 1}`, libelle: `État ${n + 1}`, initial: n === 0, final: false },
        });
        rendreEtatsEtTransitions();
      });

      document.getElementById('editeur-enregistrer')?.addEventListener('click', async () => {
        const csrf = lireCsrf();
        const url = donnees.urls?.enregistrer || `/workflows/circuits/${donnees.meta?.circuit_id || 0}`;
        try {
          const rep = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify({ csrf, graphe }),
          });
          const res = await rep.json().catch(() => ({ ok: false, cause: 'Réponse invalide' }));
          if (res.csrf) majCsrf(res.csrf);
          if (!rep.ok || !res.ok) {
            afficherStatut(res.cause || 'Erreur lors de l’enregistrement', false);
            return;
          }
          afficherStatut(`Circuit enregistré (${res.regles ?? 0} règle(s), ${res.en_veille ?? 0} en veille).`, true);
        } catch (err) {
          afficherStatut('Erreur réseau : ' + (err?.message || 'inconnue'), false);
        }
      });
    }

    rendreTout();
  }

  // ------------------------------------------------------------------ Schéma sur /workflows/admin/{id}
  const schemaAdmin = document.getElementById('editeur-workflow-schema');
  if (schemaAdmin) {
    let wf = {};
    try { wf = JSON.parse(document.getElementById('editeur-workflow-donnees')?.textContent || '{}'); } catch { wf = {}; }
    const triggers = Array.isArray(wf.triggers) ? wf.triggers : [];
    const actions = Array.isArray(wf.actions) ? wf.actions : [];
    const hiddenTriggers = document.getElementById('edition-triggers-json');
    const hiddenActions = document.getElementById('edition-actions-json');

    const syncHidden = () => {
      if (hiddenTriggers) hiddenTriggers.value = JSON.stringify(triggers);
      if (hiddenActions) hiddenActions.value = JSON.stringify(actions);
    };

    const rendreWorkflowSchema = () => {
      schemaAdmin.innerHTML = '';
      const ligne = el('div', { className: 'kg-editeur-chaine', 'data-testid': 'editeur-workflow-chaine' });
      const trg = triggers[0] || (triggers[0] = { type: 2 });
      const act = actions[0] || (actions[0] = { type: 1, assign_title: '' });

      const selDecl = selectElement({ '1': 'Consommation', '2': 'Document ajouté', '3': 'Document mis à jour', '4': 'Planifié' }, String(trg.type || 2), { 'data-testid': 'wf-schema-declencheur' });
      selDecl.addEventListener('change', () => { trg.type = Number(selDecl.value); syncHidden(); });

      const inpFiltre = el('input', { className: 'kg-editeur-saisie', value: trg.filter_filename || trg.filter_path || '', placeholder: 'ex. *facture*', 'data-testid': 'wf-schema-filtre' });
      inpFiltre.addEventListener('input', () => { trg.filter_filename = inpFiltre.value; syncHidden(); });

      const selAction = selectElement({ '1': 'Affecter un champ', '2': 'Retirer un champ', '3': 'Envoyer un courriel', '4': 'Appeler un webhook' }, String(act.type || 1), { 'data-testid': 'wf-schema-action' });
      selAction.addEventListener('change', () => { act.type = Number(selAction.value); syncHidden(); });

      const inpDossier = el('input', {
        className: 'kg-editeur-saisie',
        value: act.assign_storage_path || act.assign_title || '',
        placeholder: 'ex. dossier/{année}',
        'data-testid': 'wf-schema-destination',
      });
      inpDossier.addEventListener('input', () => {
        if (act.assign_storage_path !== undefined || String(inpDossier.value).includes('/')) {
          act.assign_storage_path = inpDossier.value;
        } else {
          act.assign_title = inpDossier.value;
        }
        syncHidden();
      });

      ligne.append(
        el('article', { className: 'kg-editeur-noeud kg-editeur-noeud--declencheur' }, [
          el('div', { className: 'kg-editeur-noeud-tete' }, [el('span', { textContent: 'Déclencheur' })]),
          el('label', { className: 'kg-editeur-champ' }, ['Événement', selDecl]),
        ]),
        flecheSvg(),
        el('article', { className: 'kg-editeur-noeud kg-editeur-noeud--condition' }, [
          el('div', { className: 'kg-editeur-noeud-tete' }, [el('span', { textContent: 'Condition / Filtre' })]),
          el('label', { className: 'kg-editeur-champ' }, ['Motif fichier', inpFiltre]),
        ]),
        flecheSvg(),
        el('article', { className: 'kg-editeur-noeud kg-editeur-noeud--action' }, [
          el('div', { className: 'kg-editeur-noeud-tete' }, [el('span', { textContent: 'Action' })]),
          el('label', { className: 'kg-editeur-champ' }, ['Effet', selAction]),
        ]),
        flecheSvg(),
        el('article', { className: 'kg-editeur-noeud kg-editeur-noeud--destination' }, [
          el('div', { className: 'kg-editeur-noeud-tete' }, [el('span', { textContent: 'Destination finale' })]),
          el('label', { className: 'kg-editeur-champ' }, ['Dossier / valeur', inpDossier]),
        ]),
      );
      schemaAdmin.appendChild(ligne);
      syncHidden();
    };

    rendreWorkflowSchema();
  }
})();
