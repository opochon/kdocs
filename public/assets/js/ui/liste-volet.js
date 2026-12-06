// K-GED — liste + volet de détails, sans dépendance (modèle SharePoint / M-Files).
//
// Contrat de balisage (aucune donnée métier ici) :
//   [data-liste-volet]                 racine de l'écran
//   tr[data-ligne="<id>"]              ligne sélectionnable, data-actif="0|1" et data-titre-volet
//   [data-selection]                   case/radio de sélection de la ligne
//   [data-action-selection="…"]        bouton de la barre, désactivé tant qu'aucune ligne n'est choisie
//   [data-form-selection]              formulaire d'action sur la sélection ; ses champs
//                                      [data-remplir="id"] et [data-remplir="actif-inverse"] sont remplis
//   [data-volet] / [data-volet-contenu] / [data-volet-titre] / [data-volet-vide] / [data-volet-fermer]
//   template[data-volet-modele="<id>"]           détail d'une ligne
//   template[data-volet-modele="<id>-modifier"]  formulaire d'édition d'une ligne
//   template[data-volet-modele="creation"]       formulaire de création
//   [data-volet-ouvrir="<id|creation>"]          ouvre le volet ; data-volet-mode="modifier" ouvre l'édition
//   [data-filtre-liste]                          filtre côté client sur le texte visible des lignes
//   [data-volet][hidden]                         volet fermé au chargement ; son parent reçoit la
//                                                classe .volet-ouvert quand il est affiché
//
// L'état de sélection n'est jamais une donnée métier : il ne vit que dans le DOM. Les mutations
// passent par les formulaires POST déjà protégés par CSRF et par la garde centrale.

const racines = [...document.querySelectorAll('[data-liste-volet]')];

for (const racine of racines) {
  const volet = racine.querySelector('[data-volet]');
  const contenu = volet?.querySelector('[data-volet-contenu]');
  if (!volet || !contenu) continue;

  const titre = volet.querySelector('[data-volet-titre]');
  const vide = contenu.querySelector('[data-volet-vide]');
  const lignes = [...racine.querySelectorAll('tr[data-ligne]')];
  const actionsSelection = [...racine.querySelectorAll('[data-action-selection]')];
  const formulairesSelection = [...racine.querySelectorAll('[data-form-selection]')];
  const filtres = [...racine.querySelectorAll('[data-filtre-liste]')];
  let selection = null;

  // Le volet suit l'état réel : ouvert, la grille lui réserve sa colonne ; fermé, la liste prend
  // toute la largeur (sinon une colonne morte de 360 px reste à droite). Le balisage peut poser
  // `hidden` au chargement ; on synchronise la classe dans les deux sens.
  const conteneurVolet = volet.parentElement;
  const etatVolet = (ouvert) => {
    volet.hidden = !ouvert;
    conteneurVolet?.classList.toggle('volet-ouvert', ouvert);
  };
  etatVolet(!volet.hidden);

  const modele = (id, mode = 'details') => {
    const suffixe = mode === 'modifier' ? '-modifier' : '';
    return racine.querySelector(`template[data-volet-modele="${String(id)}${suffixe}"]`);
  };

  const debloquer = (ligne) => {
    actionsSelection.forEach((bouton) => {
      bouton.disabled = !ligne;
      if (ligne && bouton.dataset.actionSelection === 'basculer') {
        bouton.textContent = ligne.dataset.actif === '1'
          ? (bouton.dataset.libelleActif || 'Désactiver')
          : (bouton.dataset.libelleInactif || 'Réactiver');
      }
    });
    formulairesSelection.forEach((formulaire) => {
      if (ligne?.dataset.urlSelection) formulaire.setAttribute('action', ligne.dataset.urlSelection);
      formulaire.querySelectorAll('[data-remplir]').forEach((champ) => {
        if (champ.dataset.remplir === 'actif-inverse') {
          champ.value = ligne?.dataset.actif === '1' ? '0' : '1';
        } else {
          // `data-ligne` est l'identité de la ligne ; un data-* homonyme du champ reste prioritaire.
          champ.value = ligne?.dataset[champ.dataset.remplir] ?? ligne?.dataset.ligne ?? '';
        }
      });
    });
  };

  const titreLigne = (ligne) => ligne.dataset.titreVolet
    || ligne.querySelector('[data-titre-ligne]')?.textContent?.trim()
    || 'Détails';

  const eloigner = () => {
    lignes.forEach((ligne) => {
      ligne.setAttribute('aria-selected', 'false');
      const choix = ligne.querySelector('[data-selection]');
      if (choix) choix.checked = false;
    });
    selection = null;
    debloquer(null);
  };

  const afficher = (id, mode = 'details') => {
    const ligne = lignes.find((l) => l.dataset.ligne === String(id));
    if (!ligne) return;
    selection = ligne;
    lignes.forEach((l) => {
      l.setAttribute('aria-selected', String(l === ligne));
      // Cases de sélection : une seule ligne à la fois, comme le volet de détails.
      const coche = l.querySelector('[data-selection]');
      if (coche) coche.checked = l === ligne;
    });
    const source = modele(id, mode);
    contenu.replaceChildren();
    if (source) contenu.append(source.content.cloneNode(true));
    if (titre) titre.textContent = mode === 'modifier' ? `Modifier · ${titreLigne(ligne)}` : titreLigne(ligne);
    debloquer(ligne);
    etatVolet(true);
    contenu.querySelector('input:not([type="hidden"]), select, textarea')?.focus({ preventScroll: true });
  };

  const créer = () => {
    const source = modele('creation');
    eloigner();
    contenu.replaceChildren();
    if (source) contenu.append(source.content.cloneNode(true));
    if (titre) titre.textContent = 'Nouveau';
    etatVolet(true);
    contenu.querySelector('input:not([type="hidden"]), select, textarea')?.focus({ preventScroll: true });
  };

  const fermer = () => {
    eloigner();
    if (vide) {
      contenu.replaceChildren(vide);
      vide.hidden = false;
    } else {
      contenu.replaceChildren();
    }
    if (titre) titre.textContent = 'Détails';
    etatVolet(false);
  };

  lignes.forEach((ligne) => {
    const id = ligne.dataset.ligne;
    ligne.addEventListener('click', (evenement) => {
      // Les gestes de la ligne (menu « … », formulaire, case) gardent leur comportement.
      if (evenement.target.closest('button, a, input, select, label, form, .dropdown-menu')) return;
      afficher(id);
    });
    ligne.querySelector('[data-selection]')?.addEventListener('change', (evenement) => {
      if (evenement.target.checked) afficher(id);
      else if (selection === ligne) fermer();
    });
  });

  racine.querySelectorAll('[data-volet-ouvrir]').forEach((declencheur) => {
    declencheur.addEventListener('click', (evenement) => {
      evenement.preventDefault();
      const cible = declencheur.dataset.voletOuvrir;
      if (cible === 'creation') créer();
      else afficher(cible, declencheur.dataset.voletMode === 'modifier' ? 'modifier' : 'details');
    });
  });

  // Lot v5-e2e-admin : une route peut demander l'ouverture DIRECTE du volet
  // (`?volet=creation` depuis « Inviter une personne », ou `?volet=<id>`),
  // pour que le geste de la maquette n'exige pas un second clic.
  const voletDemande = new URLSearchParams(window.location.search).get('volet');
  if (voletDemande === 'creation') créer();
  else if (voletDemande) afficher(voletDemande);

  // Les boutons d'un modèle cloné (Modifier, Annuler) ne sont pas présents au chargement :
  // délégation sur le contenu du volet, sans réattacher un écouteur par ouverture.
  contenu.addEventListener('click', (evenement) => {
    const ouvrir = evenement.target.closest('[data-volet-ouvrir]');
    if (ouvrir) {
      const cible = ouvrir.dataset.voletOuvrir;
      if (cible === 'creation') créer();
      else afficher(cible, ouvrir.dataset.voletMode === 'modifier' ? 'modifier' : 'details');
      return;
    }
    if (evenement.target.closest('[data-volet-fermer]')) fermer();
  });

  actionsSelection.forEach((bouton) => {
    if (bouton.dataset.actionSelection !== 'modifier') return;
    bouton.addEventListener('click', () => {
      if (selection) afficher(selection.dataset.ligne, 'modifier');
    });
  });

  volet.querySelector('[data-volet-fermer]')?.addEventListener('click', fermer);
  document.addEventListener('keydown', (evenement) => {
    if (evenement.key === 'Escape' && !volet.hidden) fermer();
  });

  filtres.forEach((filtre) => {
    filtre.addEventListener('input', () => {
      const terme = filtre.value.trim().toLocaleLowerCase('fr');
      lignes.forEach((ligne) => {
        ligne.hidden = terme !== '' && !ligne.textContent.toLocaleLowerCase('fr').includes(terme);
      });
      const visibles = lignes.filter((ligne) => !ligne.hidden);
      if (selection && selection.hidden) fermer();
      const videListe = racine.querySelector('[data-liste-vide]');
      if (videListe) videListe.hidden = visibles.length !== 0;
    });
  });
}

// =============================================================================================
// Écrans de LISTES (lot v2-listes) : colonnes mémorisées, barre de sélection, volet de détails.
//
// Contrat ADDITIF, inerte ailleurs : n'agit que sur les écrans qui portent [data-colonnes-liste]
// ou [data-liste-selection]. Les écrans d'administration gardent leur contrat [data-liste-volet]
// ci-dessus, sans changement de comportement.
// =============================================================================================

const utilisateur = document.body?.getAttribute('data-utilisateur') || 'anonyme';

/** Lit un objet JSON du stockage local ; un stockage absent ou corrompu rend un objet vide. */
function lireStockage(cle) {
  try {
    const brut = localStorage.getItem(cle);
    if (!brut) return {};
    const valeur = JSON.parse(brut);
    return valeur && typeof valeur === 'object' && !Array.isArray(valeur) ? valeur : {};
  } catch (e) {
    return {};
  }
}

/** Écrit sans jamais interrompre l'écran : le choix reste valable pour la session même si le stockage refuse. */
function ecrireStockage(cle, valeur) {
  try {
    localStorage.setItem(cle, JSON.stringify(valeur));
  } catch (e) {
    // Stockage plein ou désactivé : le rendu courant reste correct, le prochain repart des colonnes par défaut.
  }
}

/** Remplit un volet de détails depuis les attributs `data-*` de la ligne choisie. */
function afficherDetails(volet, ligne) {
  const vide = volet.querySelector('[data-details-vide]');
  const plein = volet.querySelector('[data-details-plein]');
  if (!plein || !ligne) return;
  const valeur = (nom) => ligne.getAttribute(`data-${nom}`) || '';
  const champs = ['titre', 'type', 'emetteur', 'date', 'montant'];
  for (const nom of champs) {
    const cible = volet.querySelector(`[data-details-${nom}]`);
    if (cible) cible.textContent = valeur(nom) || '—';
  }
  // Le volet montre le DOSSIER (chemin parent) et le FICHIER (chemin complet) séparément.
  const dossier = volet.querySelector('[data-details-chemin]');
  if (dossier) dossier.textContent = valeur('chemin') || valeur('dossier') || 'Racine du fonds';
  const complet = volet.querySelector('[data-details-chemin-complet]');
  if (complet) complet.textContent = valeur('chemin') || '—';
  const occurrences = volet.querySelector('[data-details-occurrences]');
  if (occurrences) {
    const nombre = Number.parseInt(valeur('occurrences'), 10) || 0;
    occurrences.textContent = `${nombre} occurrence${nombre > 1 ? 's' : ''}`;
  }
  const id = ligne.getAttribute('data-id') || '';
  // Aperçu du résultat : le gabarit a rendu les segments RÉELS (termes surlignés) ; on clone ce
  // papier dans le volet, sans réinventer ni assainir du HTML côté client.
  const apercu = volet.querySelector('[data-details-apercu]');
  const modeleApercu = id ? document.querySelector(`template[data-apercu-modele="${CSS.escape(id)}"]`) : null;
  if (apercu && modeleApercu) {
    apercu.replaceChildren(modeleApercu.content.cloneNode(true));
  }
  for (const lien of volet.querySelectorAll('[data-details-lien]')) {
    const gabarit = lien.getAttribute('data-gabarit') || '#';
    lien.setAttribute('href', id
      ? gabarit.replaceAll('{id}', encodeURIComponent(id)).replaceAll('{dossier}', encodeURIComponent(valeur('dossier')))
      : '#');
    if (id) lien.removeAttribute('aria-disabled');
    else lien.setAttribute('aria-disabled', 'true');
  }
  // Miniature de première page : la route peut répondre 404 quand la vignette n'a pas été fabriquée ;
  // l'image reste alors masquée, sans jamais casser le volet ni afficher une image brisée.
  const miniature = volet.querySelector('[data-details-miniature]');
  if (miniature instanceof HTMLImageElement) {
    miniature.hidden = true;
    miniature.onload = () => { miniature.hidden = false; };
    miniature.onerror = () => { miniature.hidden = true; };
    if (id) miniature.src = `/documents/${encodeURIComponent(id)}/miniature`;
    else miniature.removeAttribute('src');
  }
  if (vide) vide.hidden = true;
  plein.hidden = false;
}

// ---------------------------------------------------------------------------------------------
// 1. Choix des colonnes affichées (menu « Colonnes »).
// ---------------------------------------------------------------------------------------------
for (const zone of document.querySelectorAll('[data-colonnes-liste]')) {
  const ecran = zone.getAttribute('data-colonnes-liste') || 'liste';
  // Documents rend ses cellules dynamiquement et applique son profil à chaque page du dossier.
  if (zone.closest('[data-documents]')) continue;
  const menu = document.querySelector(`[data-colonnes-menu="${ecran}"]`);
  if (!menu) continue;
  const cases = [...menu.querySelectorAll('[data-colonne-case]')];
  const cle = `ged-colonnes:${utilisateur}:${ecran}`;

  const appliquer = (etat) => {
    for (const c of cases) {
      const nom = c.getAttribute('data-colonne-case');
      const visible = etat[nom] !== false;
      c.checked = visible;
      for (const el of zone.querySelectorAll(`[data-colonne="${nom}"]`)) {
        if (visible) el.removeAttribute('hidden');
        else el.setAttribute('hidden', '');
      }
    }
  };

  // État de départ = ce que le gabarit a rendu (colonne Dossier masquée sans choix explicite) ;
  // un choix mémorisé le remplace clé par clé.
  const defaut = {};
  for (const c of cases) defaut[c.getAttribute('data-colonne-case')] = c.checked;
  const memorise = lireStockage(cle);
  appliquer({ ...defaut, ...memorise });

  menu.addEventListener('change', (e) => {
    if (!(e.target instanceof HTMLElement) || !e.target.matches('[data-colonne-case]')) return;
    const etat = {};
    for (const c of cases) etat[c.getAttribute('data-colonne-case')] = c.checked;
    appliquer(etat);
    ecrireStockage(cle, etat);
  });

  menu.querySelector('[data-colonnes-tout]')?.addEventListener('click', () => {
    const etat = {};
    for (const c of cases) etat[c.getAttribute('data-colonne-case')] = true;
    appliquer(etat);
    ecrireStockage(cle, etat);
  });
}

// ---------------------------------------------------------------------------------------------
// 2 et 3. Sélection des lignes et volet de détails.
// ---------------------------------------------------------------------------------------------
for (const zone of document.querySelectorAll('[data-liste-selection]')) {
  const cases = () => [...zone.querySelectorAll('[data-selection-case]')];
  const barre = zone.querySelector('[data-actions-selection]');
  const nombre = zone.querySelector('[data-selection-nombre]');
  const actions = [...zone.querySelectorAll('[data-action-selection]')];
  const lignes = [...zone.querySelectorAll('[data-selection-ligne]')];
  const valeur = (c) => c.value || c.getAttribute('data-id') || '';
  let ligneActive = null;

  const maj = () => {
    const choisis = cases().filter((c) => c.checked);
    const premier = choisis[0] || ligneActive;
    const nombreChoisi = choisis.length || (ligneActive ? 1 : 0);
    if (barre) barre.hidden = nombreChoisi === 0;
    if (nombre) {
      nombre.textContent = nombreChoisi === 0 ? ''
        : `${nombreChoisi} document${nombreChoisi > 1 ? 's' : ''} sélectionné${nombreChoisi > 1 ? 's' : ''}`;
    }
    for (const a of actions) {
      const gabarit = a.getAttribute('data-gabarit') || '#';
      const id = premier ? valeur(premier) : '';
      const dossier = premier?.getAttribute('data-dossier') || '';
      a.setAttribute('href', id
        ? gabarit.replaceAll('{id}', encodeURIComponent(id)).replaceAll('{dossier}', encodeURIComponent(dossier))
        : '#');
      if (id) a.removeAttribute('aria-disabled');
      else a.setAttribute('aria-disabled', 'true');
    }
    for (const ligne of lignes) {
      const c = ligne.querySelector('[data-selection-case]');
      ligne.setAttribute('aria-selected', c?.checked || ligne === ligneActive ? 'true' : 'false');
    }
  };

  // La ligne est le geste principal (SharePoint) : un clic sélectionne sans case visible, met à jour
  // la barre de sélection et ouvre l'aperçu. Les cases restent dans le DOM pour le contrat de testids.
  const selectionner = (ligne) => {
    if (ligneActive && ligneActive !== ligne) {
      const ancienne = ligneActive.querySelector('[data-selection-case]');
      if (ancienne) ancienne.checked = false;
    }
    ligneActive = ligne;
    for (const autre of zone.querySelectorAll('.resultat-apercu')) autre.classList.remove('resultat-apercu');
    const c = ligne.querySelector('[data-selection-case]');
    if (c) c.checked = true;
    maj();
  };

  zone.addEventListener('change', (e) => {
    if (!(e.target instanceof HTMLElement)) return;
    if (e.target.matches('[data-selection-case]')) {
      ligneActive = e.target.closest('[data-selection-ligne]');
      maj();
    }
    // La case « toute la page » est pilotée par ged.js : on répercute son état au tour suivant.
    if (e.target.matches('[data-selection-tout]')) setTimeout(maj, 0);
  });

  const volet = document.querySelector('[data-volet-details]');
  for (const ligne of lignes) {
    ligne.addEventListener('click', (e) => {
      if (!(e.target instanceof Element)) return;
      // Un geste propre (lien, case, menu, champ) garde son comportement natif.
      if (e.target.closest('a, button, input, select, textarea, label, .dropdown-menu')) return;
      if (ligne.hasAttribute('data-ligne-navigue')) {
        const lien = ligne.querySelector('[data-lien-principal]');
        if (lien instanceof HTMLAnchorElement) window.location.href = lien.href;
        return;
      }
      selectionner(ligne);
      if (volet) afficherDetails(volet, ligne);
    });
  }

  const annuler = () => {
    cases().forEach((c) => { c.checked = false; });
    zone.querySelectorAll('[data-selection-tout]').forEach((c) => { c.checked = false; c.indeterminate = false; });
    ligneActive = null;
    maj();
  };
  zone.querySelector('[data-selection-annuler]')?.addEventListener('click', annuler);
  // Le navigateur peut restaurer les cases (retour arrière) : toute arrivée repart sans sélection.
  window.addEventListener('pageshow', annuler);
  annuler();

  maj();
}

// ---------------------------------------------------------------------------------------------
// Bouton « Nouveau … » de la barre de commandes : amène au volet de création déjà visible.
// ---------------------------------------------------------------------------------------------
for (const bouton of document.querySelectorAll('[data-ouvrir-volet]')) {
  bouton.addEventListener('click', () => {
    const cible = document.querySelector(bouton.getAttribute('data-ouvrir-volet') || '');
    if (!cible) return;
    cible.scrollIntoView({ block: 'nearest' });
    cible.focus?.();
  });
}

// ---------------------------------------------------------------------------------------------
// Lien profond vers un onglet de la fiche (`/documents/{id}#p-6`) : le menu de ligne « Partager » et
// « Historique des versions » ouvrent LEUR onglet, au lieu de laisser la fiche sur Propriétés.
// ---------------------------------------------------------------------------------------------
function activerOngletDepuisHash() {
  const hash = window.location.hash;
  if (!hash || hash.length < 2) return;
  // `getElementById` plutôt qu'un sélecteur : une ancre comme #2026 n'est pas un sélecteur CSS
  // valide et ferait échouer `querySelector` sur toutes les pages (le module est global).
  const cible = document.getElementById(hash.slice(1));
  const bloc = cible?.closest('[data-onglets]');
  if (!cible || !bloc) return;
  const onglet = [...bloc.querySelectorAll('[role="tab"]')]
    .find((o) => o.getAttribute('aria-controls') === cible.id);
  if (onglet instanceof HTMLElement) onglet.click();
  cible.scrollIntoView({ block: 'nearest' });
}
activerOngletDepuisHash();
window.addEventListener('hashchange', activerOngletDepuisHash);

// ---------------------------------------------------------------------------------------------
// Action de ligne qui vise un bloc replié (`[data-ouvrir-details]`) : elle l'OUVRE. Sans cela, le
// lien « Voir les transitions » d'un circuit changeait l'ancre sans rien montrer (ancre morte).
// ---------------------------------------------------------------------------------------------
for (const lien of document.querySelectorAll('[data-ouvrir-details]')) {
  lien.addEventListener('click', (e) => {
    const cible = document.getElementById(lien.getAttribute('data-ouvrir-details') || '');
    if (!(cible instanceof HTMLDetailsElement)) return;
    e.preventDefault();
    cible.open = true;
    cible.scrollIntoView({ block: 'nearest' });
    history.replaceState(null, '', `#${cible.id}`);
  });
}

// ---------------------------------------------------------------------------------------------
// Partages : la ligne choisie alimente la barre de commandes (Ouvrir, Télécharger, Ajouter à Mon
// espace, Masquer). Aucune case : le clic sur la ligne sélectionne, comme dans SharePoint.
// ---------------------------------------------------------------------------------------------
for (const racine of document.querySelectorAll('[data-partages]')) {
  const lignes = [...racine.querySelectorAll('[data-partage-ligne]')];
  const actions = [...racine.querySelectorAll('[data-partage-action]')];
  const favori = racine.querySelector('[data-partage-favori]');
  let active = null;

  const maj = () => {
    const id = active?.getAttribute('data-document') || '';
    for (const action of actions) {
      if (action instanceof HTMLAnchorElement) {
        const gabarit = action.getAttribute('data-gabarit') || '#';
        action.setAttribute('href', id ? gabarit.replaceAll('{id}', encodeURIComponent(id)) : '#');
      }
      if (id) action.removeAttribute('aria-disabled');
      else action.setAttribute('aria-disabled', 'true');
    }
    if (favori instanceof HTMLFormElement) {
      favori.setAttribute('action', id ? `/documents/${encodeURIComponent(id)}/favori` : '#');
      const bouton = favori.querySelector('[data-partage-action="ajouter"]');
      if (bouton) {
        bouton.disabled = id === '';
        if (id) bouton.removeAttribute('aria-disabled');
        else bouton.setAttribute('aria-disabled', 'true');
      }
    }
    for (const ligne of lignes) {
      ligne.setAttribute('aria-selected', ligne === active ? 'true' : 'false');
    }
  };

  for (const ligne of lignes) {
    ligne.addEventListener('click', (e) => {
      if (!(e.target instanceof Element)) return;
      if (e.target.closest('a, button, input, label, form, .dropdown-menu')) return;
      active = ligne;
      maj();
    });
  }

  racine.querySelector('[data-partage-action="masquer"]')?.addEventListener('click', () => {
    if (!active) return;
    active.hidden = true;
    active = null;
    maj();
  });

  maj();
}
