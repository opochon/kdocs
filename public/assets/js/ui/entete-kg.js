/**
 * En-tête commun des écrans maquette : notifications natives et dialogues.
 * Aucun Bootstrap, aucun style posé par le script : les classes viennent de kg.css.
 */
(() => {
  'use strict';

  // ---- Retour de fiche : contexte de l'écran d'origine ---------------------------------------
  // Tout lien vers une fiche `/documents/<id>` mémorise l'écran quitté (URL + filtres + position
  // de défilement). Documents enrichit ensuite ce même contexte avec sa sélection vivante ; les
  // autres écrans (Recherche, À traiter, suggestions Ctrl K) sont couverts par ce filet commun.
  const cleOrigineFiche = 'ged:fiche:origine';
  const defilementPage = () => {
    const zones = document.querySelectorAll('[role="grid"], [data-testid="recherche-resultats"], [data-testid="file-a-traiter"]');
    for (const zone of zones) {
      if (!(zone instanceof HTMLElement)) continue;
      const style = getComputedStyle(zone);
      if (zone.scrollHeight > zone.clientHeight + 1 && /auto|scroll/.test(style.overflowY)) {
        return Math.round(zone.scrollTop || 0);
      }
    }
    return Math.round(window.scrollY || document.scrollingElement?.scrollTop || 0);
  };
  const memoriserOrigine = (id) => {
    if (!id) return;
    const cible = new URL(window.location.href);
    cible.searchParams.set('defilement', String(defilementPage()));
    try {
      sessionStorage.setItem(cleOrigineFiche, JSON.stringify({
        id: Number(id),
        url: cible.pathname + cible.search,
      }));
    } catch { /* stockage indisponible : la fiche retombe sur la bibliothèque */ }
  };
  document.addEventListener('click', (evenement) => {
    if (evenement.defaultPrevented || evenement.button !== 0 || evenement.metaKey
      || evenement.ctrlKey || evenement.shiftKey || evenement.altKey) return;
    const cible = evenement.target instanceof Element ? evenement.target.closest('a[href]') : null;
    if (!cible || cible.getAttribute('target') === '_blank') return;
    try {
      const adresse = new URL(cible.getAttribute('href') || '', window.location.href);
      if (adresse.origin !== window.location.origin) return;
      const trouve = adresse.pathname.match(/^\/documents\/(\d+)$/);
      if (trouve) memoriserOrigine(Number(trouve[1]));
    } catch { /* lien illisible : rien à mémoriser */ }
  }, true);
  const defilementInitial = Number(new URL(window.location.href).searchParams.get('defilement') || 0);
  if (Number.isFinite(defilementInitial) && defilementInitial > 0) {
    const appliquerDefilement = () => {
      let applique = false;
      for (const zone of document.querySelectorAll('[role="grid"], [data-testid="recherche-resultats"], [data-testid="file-a-traiter"]')) {
        if (!(zone instanceof HTMLElement)) continue;
        if (zone.scrollHeight > zone.clientHeight + 1) {
          zone.scrollTop = Math.min(defilementInitial, zone.scrollHeight);
          applique = true;
          break;
        }
      }
      if (!applique && Math.abs(window.scrollY - defilementInitial) > 1) window.scrollTo(0, defilementInitial);
    };
    appliquerDefilement();
    requestAnimationFrame(appliquerDefilement);
    window.setTimeout(appliquerDefilement, 80);
  }

  const notifications = document.querySelector('[data-action="notifications"]');
  const panneau = document.getElementById('notifications-communes');
  if (notifications && panneau) {
    const fermer = () => {
      panneau.hidden = true;
      notifications.setAttribute('aria-expanded', 'false');
    };
    notifications.addEventListener('click', (evenement) => {
      evenement.stopPropagation();
      const ouvert = panneau.hidden;
      panneau.hidden = !ouvert;
      notifications.setAttribute('aria-expanded', ouvert ? 'true' : 'false');
    });
    document.addEventListener('click', (evenement) => {
      if (panneau.hidden) return;
      if (panneau.contains(evenement.target) || notifications === evenement.target) return;
      fermer();
    });
    document.addEventListener('keydown', (evenement) => {
      if (evenement.key === 'Escape' && !panneau.hidden) {
        fermer();
        notifications.focus();
      }
    });
    panneau.querySelector('[data-action="notifications-fermer"]')?.addEventListener('click', fermer);
  }

  // Les menus natifs (details) se referment quand on choisit une entrée ou quand on clique ailleurs.
  for (const menu of document.querySelectorAll('details.kg-menu')) {
    menu.addEventListener('click', (evenement) => {
      if (evenement.target.closest('a, button:not(summary)')) menu.open = false;
    });
  }
  document.addEventListener('click', (evenement) => {
    for (const menu of document.querySelectorAll('details.kg-menu[open]')) {
      if (!menu.contains(evenement.target)) menu.open = false;
    }
  });

  // ---- Autocomplétion de la recherche globale ------------------------------------------------
  // Le serveur rend les N premiers résultats RÉELS, dans le même périmètre de droits que
  // `/recherche` (aucun titre inventé, aucune fuite d'un document non lisible). Choisir une
  // suggestion ouvre le document ; « Voir tous les résultats » lance la recherche.
  const formulaireRecherche = document.querySelector('[data-testid="recherche-globale"]');
  const champGlobal = formulaireRecherche?.querySelector('input[name="q"]');
  if (formulaireRecherche && champGlobal) {
    const liste = document.createElement('div');
    liste.className = 'kg-suggestions';
    liste.id = 'suggestions-globales';
    liste.setAttribute('role', 'listbox');
    liste.setAttribute('aria-label', 'Suggestions de recherche');
    liste.dataset.testid = 'suggestions-globales';
    liste.hidden = true;
    formulaireRecherche.appendChild(liste);
    champGlobal.setAttribute('role', 'combobox');
    champGlobal.setAttribute('aria-autocomplete', 'list');
    champGlobal.setAttribute('aria-expanded', 'false');
    champGlobal.setAttribute('aria-controls', liste.id);

    let suggestions = [];
    let actif = -1;
    let minuterie = 0;
    let requete = 0;

    const fermer = () => {
      liste.hidden = true;
      champGlobal.setAttribute('aria-expanded', 'false');
      champGlobal.removeAttribute('aria-activedescendant');
      actif = -1;
    };
    const choisir = (index) => {
      const it = suggestions[index];
      if (!it) return;
      memoriserOrigine(Number(it.id));
      window.location.assign('/documents/' + Number(it.id));
    };
    const surligner = (index) => {
      actif = index;
      for (const option of liste.querySelectorAll('[role="option"]')) {
        const choisi = Number(option.dataset.index) === actif;
        option.setAttribute('aria-selected', choisi ? 'true' : 'false');
        if (choisi) champGlobal.setAttribute('aria-activedescendant', option.id);
      }
      const choisi = liste.querySelector('[role="option"][aria-selected="true"]');
      if (choisi) choisi.scrollIntoView({ block: 'nearest' });
    };
    const dessiner = () => {
      liste.replaceChildren();
      suggestions.forEach((it, index) => {
        const option = document.createElement('button');
        option.type = 'button';
        option.className = 'kg-suggestion';
        option.id = 'suggestion-globale-' + index;
        option.dataset.index = String(index);
        option.dataset.testid = 'suggestion-' + Number(it.id);
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', 'false');
        const titre = document.createElement('span');
        titre.className = 'kg-suggestion__titre';
        titre.textContent = String(it.titre || '');
        const meta = document.createElement('span');
        meta.className = 'kg-suggestion__meta';
        meta.textContent = [it.type, it.emetteur, it.date].filter((v) => typeof v === 'string' && v !== '').join(' · ');
        option.append(titre, meta);
        if (it.champ) {
          const champ = document.createElement('span');
          champ.className = 'kg-suggestion__champ';
          champ.textContent = 'Correspond dans : ' + it.champ;
          option.append(champ);
        }
        option.addEventListener('mousedown', (evenement) => evenement.preventDefault());
        option.addEventListener('click', () => choisir(index));
        option.addEventListener('mousemove', () => surligner(index));
        liste.appendChild(option);
      });
      const tout = document.createElement('button');
      tout.type = 'button';
      tout.className = 'kg-suggestion kg-suggestion--tout';
      tout.dataset.testid = 'suggestions-tout';
      tout.textContent = 'Voir tous les résultats';
      tout.addEventListener('mousedown', (evenement) => evenement.preventDefault());
      tout.addEventListener('click', () => {
        window.location.assign('/recherche?q=' + encodeURIComponent(champGlobal.value.trim()));
      });
      liste.appendChild(tout);
      liste.hidden = false;
      champGlobal.setAttribute('aria-expanded', 'true');
    };
    const charger = async () => {
      const q = champGlobal.value.trim();
      if (q.length < 2) {
        fermer();
        return;
      }
      const mien = ++requete;
      try {
        const reponse = await fetch('/api/v1/recherche/suggestions?q=' + encodeURIComponent(q), {
          headers: { Accept: 'application/json' },
        });
        if (!reponse.ok || mien !== requete) return;
        const donnees = await reponse.json();
        if (mien !== requete) return;
        suggestions = Array.isArray(donnees.suggestions) ? donnees.suggestions : [];
        if (suggestions.length === 0) {
          fermer();
          return;
        }
        actif = -1;
        dessiner();
      } catch {
        fermer();
      }
    };

    champGlobal.addEventListener('input', () => {
      window.clearTimeout(minuterie);
      minuterie = window.setTimeout(charger, 180);
    });
    champGlobal.addEventListener('keydown', (evenement) => {
      if (liste.hidden) return;
      const options = suggestions.length;
      if (evenement.key === 'ArrowDown') {
        evenement.preventDefault();
        surligner((actif + 1) % options);
      } else if (evenement.key === 'ArrowUp') {
        evenement.preventDefault();
        surligner((actif - 1 + options) % options);
      } else if (evenement.key === 'Enter' && actif >= 0) {
        evenement.preventDefault();
        choisir(actif);
      } else if (evenement.key === 'Escape') {
        fermer();
      }
    });
    champGlobal.addEventListener('blur', () => {
      window.setTimeout(() => {
        if (!formulaireRecherche.contains(document.activeElement)) fermer();
      }, 120);
    });
    formulaireRecherche.addEventListener('submit', fermer);
    document.addEventListener('click', (evenement) => {
      if (!formulaireRecherche.contains(evenement.target)) fermer();
    });
  }

  // ---- Dialogue « Nouveau dossier » commun ------------------------------------------------
  // Le menu « Dépôt rapide » y mène sur TOUS les écrans : dans Documents, le dossier courant
  // est le parent ; ailleurs, le dialogue demande où créer (champ « Dossier parent »).
  const jetonCsrf = () => {
    const metaCsrf = document.querySelector('meta[name="ged-csrf"]');
    if (metaCsrf && (metaCsrf.getAttribute('content') || '') !== '') {
      return Promise.resolve(metaCsrf.getAttribute('content') || '');
    }
    const porteur = document.querySelector('[data-csrf]');
    if (porteur && (porteur.getAttribute('data-csrf') || '') !== '') {
      return Promise.resolve(porteur.getAttribute('data-csrf') || '');
    }
    return fetch('/explorateur/jeton', {
      credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store',
    }).then((reponse) => {
      if (!reponse.ok) throw new Error('jeton de sécurité indisponible');
      return reponse.json();
    }).then((donnees) => {
      if (!donnees || typeof donnees.csrf !== 'string' || donnees.csrf === '') {
        throw new Error('jeton de sécurité absent');
      }
      return donnees.csrf;
    });
  };

  const ouvrirDialogueDossier = (options = {}) => {
    const dossierConnu = String(options.dossier || '').replace(/^\/+|\/+$/g, '');
    const demanderDossier = Boolean(options.demanderDossier);
    const existant = document.querySelector('[data-testid="dossier-dialogue"]');
    if (existant) existant.remove();

    const dialogue = document.createElement('dialog');
    dialogue.className = 'kg-dialogue';
    dialogue.setAttribute('data-testid', 'dossier-dialogue');
    dialogue.setAttribute('aria-labelledby', 'dossier-dialogue-titre');

    const formulaire = document.createElement('form');
    formulaire.className = 'kg-d-flex kg-dir-column kg-gap-12px kg-m-0';
    formulaire.setAttribute('data-dossier-formulaire', '');

    const titre = document.createElement('h2');
    titre.id = 'dossier-dialogue-titre';
    titre.className = 'kg-m-0 kg-fs-16px kg-fw-600';
    titre.textContent = 'Nouveau dossier';

    const champParent = document.createElement('input');
    champParent.name = 'dossier';
    champParent.autocomplete = 'off';
    champParent.placeholder = 'p. ex. 2026/Facture — vide pour la racine';
    champParent.value = dossierConnu;
    champParent.setAttribute('data-testid', 'dossier-parent');
    const ligneParent = document.createElement('label');
    ligneParent.className = 'k-f';
    ligneParent.hidden = !demanderDossier;
    ligneParent.append('Dossier parent', champParent);

    const champNom = document.createElement('input');
    champNom.name = 'nom';
    champNom.required = true;
    champNom.autocomplete = 'off';
    champNom.setAttribute('data-testid', 'dossier-nom');
    const ligneNom = document.createElement('label');
    ligneNom.className = 'k-f';
    ligneNom.append('Nom du dossier', champNom);

    const erreur = document.createElement('p');
    erreur.className = 'kg-m-0 kg-fs-13px kg-c-var-kg-danger-2';
    erreur.setAttribute('role', 'alert');
    erreur.hidden = true;

    const actions = document.createElement('div');
    actions.className = 'kg-d-flex kg-gap-8px kg-justify-flex-end';
    const annuler = document.createElement('button');
    annuler.type = 'button';
    annuler.className = 'k-btn';
    annuler.setAttribute('data-testid', 'dossier-annuler');
    annuler.textContent = 'Annuler';
    const creer = document.createElement('button');
    creer.type = 'submit';
    creer.className = 'k-btn k-pri';
    creer.setAttribute('data-testid', 'dossier-creer');
    creer.textContent = 'Créer';
    actions.append(annuler, creer);

    formulaire.append(titre, ligneParent, ligneNom, erreur, actions);
    dialogue.appendChild(formulaire);
    document.body.appendChild(dialogue);

    const fermer = () => {
      if (dialogue.isConnected) dialogue.remove();
    };
    annuler.addEventListener('click', fermer);
    dialogue.addEventListener('click', (evenement) => {
      if (evenement.target === dialogue) fermer();
    });
    dialogue.addEventListener('close', fermer);
    dialogue.addEventListener('cancel', fermer);
    if (typeof dialogue.showModal === 'function') dialogue.showModal();
    else dialogue.setAttribute('open', '');
    champNom.focus();

    formulaire.addEventListener('submit', async (evenement) => {
      evenement.preventDefault();
      const nom = champNom.value.trim();
      const parent = (demanderDossier ? champParent.value : dossierConnu)
        .trim().replace(/^\/+|\/+$/g, '');
      if (nom === '') {
        champNom.setAttribute('aria-invalid', 'true');
        champNom.focus();
        return;
      }
      creer.disabled = true;
      erreur.hidden = true;
      try {
        const csrf = await jetonCsrf();
        const reponse = await fetch('/explorateur/dossier', {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
            'X-CSRF-Token': csrf,
            Accept: 'application/json',
          },
          body: new URLSearchParams({ dossier: parent, nom }).toString(),
        });
        if (!reponse.ok) {
          const corps = await reponse.json().catch(() => ({}));
          throw new Error((corps && corps.cause) || `HTTP ${reponse.status}`);
        }
        const surDocuments = Boolean(document.querySelector('[data-testid="ecran-documents"]'));
        fermer();
        if (surDocuments) {
          window.location.reload();
        } else {
          window.location.assign('/documents' + (parent !== '' ? '?dossier=' + encodeURIComponent(parent) : ''));
        }
      } catch (cause) {
        erreur.textContent = 'Création du dossier impossible : '
          + (cause instanceof Error ? cause.message : String(cause));
        erreur.hidden = false;
      } finally {
        creer.disabled = false;
      }
    });
  };

  window.GedDossier = { ouvrir: ouvrirDialogueDossier };

  document.addEventListener('click', (evenement) => {
    const cible = evenement.target instanceof Element
      ? evenement.target.closest('[data-testid="cadre-nouveau-dossier"]') : null;
    if (!cible) return;
    evenement.preventDefault();
    const ecranDocuments = document.querySelector('[data-testid="ecran-documents"]');
    const dossier = ecranDocuments
      ? (ecranDocuments.getAttribute('data-dossier')
        || new URLSearchParams(window.location.search).get('dossier') || '')
      : '';
    ouvrirDialogueDossier({ dossier, demanderDossier: !ecranDocuments });
  });
})();
