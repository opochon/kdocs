/**
 * Composition « liste + aperçu + propriétés » (lot v3-apercu) — modèle SharePoint / M-Files.
 *
 * Contrat de balisage (aucune donnée métier ici) :
 *   [data-liste-apercu]              racine ; data-panneau-cle (mémorisation), data-total (file entière)
 *   [data-selection-ligne]           ligne sélectionnable ; data-doc (ou data-id), data-href (a-traiter)
 *   [data-zone-apercu]               volet central remplacé par le fragment `?volet=1`
 *   [data-zone-proposition]          volet de droite remplacé par le fragment `?volet=1`
 *   [data-apercu-contenu]            hôte de l'aiguilleur (recherche)
 *   [data-liste-defilante]           conteneur qui défile ; [data-suite] = sentinelle de page suivante
 *   [data-poignee="gauche|droite"]   poignée de largeur, mémorisée dans localStorage
 *
 * Aucun rechargement de page à la sélection : le fragment HTML (a-traiter) ou la fiche JSON
 * (recherche) est chargé puis échangé ; l'historique suit avec pushState. Le document suivant est
 * préchargé pour tenir le budget de 400 ms. Toute panne est nommée à l'écran, jamais un cadre muet.
 */
import { initialiser as initialiserVisionneuse, precharger as prechargerVisionneuse, prechargementPret as apercuPretVisionneuse } from '../visionneuse.js';
import { precharger as prechargerPdf, prechargementPret as apercuPretPdf } from '../apercu/pdf.js';
import { afficher as afficherApercu, arreter as arreterApercu } from '../apercu/aiguilleur.js';

const PAGES = 50;

/** Lecture tolérante du stockage local : un navigateur qui refuse ne casse pas l'écran. */
function lireStockage(cle) {
  try {
    const brut = localStorage.getItem(cle);
    if (!brut) return null;
    const valeur = JSON.parse(brut);
    return valeur && typeof valeur === 'object' && !Array.isArray(valeur) ? valeur : null;
  } catch (erreur) {
    return null;
  }
}

function ecrireStockage(cle, valeur) {
  try {
    localStorage.setItem(cle, JSON.stringify(valeur));
  } catch (erreur) {
    // Stockage plein ou désactivé : la largeur vaut pour la session, le rendu reste correct.
  }
}

function idDe(ligne) {
  return String(ligne.dataset.doc || ligne.dataset.id || '');
}

function urlAvec(url, parametres) {
  const resultat = new URL(url, window.location.origin);
  for (const [cle, valeur] of Object.entries(parametres)) resultat.searchParams.set(cle, String(valeur));
  return resultat;
}

function message(zone, texte, testid = 'apercu-message') {
  if (!zone) return;
  const alerte = document.createElement('div');
  alerte.className = 'alert alert-secondary mb-0';
  alerte.setAttribute('role', 'status');
  alerte.setAttribute('data-testid', testid);
  alerte.textContent = texte;
  zone.replaceChildren(alerte);
}

// ---------------------------------------------------------------------------------------------
// 1. Poignées de largeur : trois colonnes seulement, deux séparateurs posés en absolu.
// ---------------------------------------------------------------------------------------------
function installerPoignees(racine, cle) {
  const gauche = racine.querySelector('[data-poignee="gauche"]');
  const droite = racine.querySelector('[data-poignee="droite"]');
  if (!gauche && !droite) return;

  const memo = lireStockage(`ged-ui:${cle}`) || {};
  let largeurGauche = Number(memo.gauche) || 0;
  let largeurDroite = Number(memo.droite) || 0;

  const borner = () => {
    const total = Math.max(720, racine.getBoundingClientRect().width);
    const minG = 250;
    const minD = 300;
    const maxG = Math.max(minG, Math.min(560, total - minD - 320));
    const maxD = Math.max(minD, Math.min(560, total - minG - 320));
    return { minG, maxG, minD, maxD };
  };

  const appliquer = () => {
    const { minG, maxG, minD, maxD } = borner();
    if (largeurGauche > 0) largeurGauche = Math.min(maxG, Math.max(minG, largeurGauche));
    if (largeurDroite > 0) largeurDroite = Math.min(maxD, Math.max(minD, largeurDroite));
    if (largeurGauche > 0) racine.style.setProperty('--col-gauche', `${Math.round(largeurGauche)}px`);
    if (largeurDroite > 0) racine.style.setProperty('--col-droite', `${Math.round(largeurDroite)}px`);
  };

  const memoriser = () => ecrireStockage(`ged-ui:${cle}`, {
    gauche: Math.round(largeurGauche || 0),
    droite: Math.round(largeurDroite || 0),
  });

  const glisser = (poignee, sens) => {
    if (!poignee) return;
    let depart = 0;
    let valeurDepart = 0;
    poignee.addEventListener('pointerdown', (evenement) => {
      depart = evenement.clientX;
      valeurDepart = sens === 'gauche'
        ? (largeurGauche || racine.getBoundingClientRect().width * 0.24)
        : (largeurDroite || racine.getBoundingClientRect().width * 0.28);
      poignee.setPointerCapture(evenement.pointerId);
      document.body.style.userSelect = 'none';
    });
    poignee.addEventListener('pointermove', (evenement) => {
      if (!poignee.hasPointerCapture(evenement.pointerId)) return;
      const delta = sens === 'gauche' ? evenement.clientX - depart : depart - evenement.clientX;
      if (sens === 'gauche') largeurGauche = valeurDepart + delta;
      else largeurDroite = valeurDepart + delta;
      appliquer();
    });
    const fin = (evenement) => {
      if (poignee.hasPointerCapture(evenement.pointerId)) poignee.releasePointerCapture(evenement.pointerId);
      document.body.style.userSelect = '';
      memoriser();
    };
    poignee.addEventListener('pointerup', fin);
    poignee.addEventListener('pointercancel', fin);
    poignee.addEventListener('keydown', (evenement) => {
      if (evenement.key !== 'ArrowLeft' && evenement.key !== 'ArrowRight') return;
      evenement.preventDefault();
      const pas = evenement.key === 'ArrowRight' ? 24 : -24;
      if (sens === 'gauche') largeurGauche = (largeurGauche || 320) + pas;
      else largeurDroite = (largeurDroite || 360) - pas;
      appliquer();
      memoriser();
    });
  };

  glisser(gauche, 'gauche');
  glisser(droite, 'droite');
  appliquer();
  window.addEventListener('resize', appliquer);
}

// ---------------------------------------------------------------------------------------------
// 2. Sélection, aperçu, historique, préchargement du suivant.
// ---------------------------------------------------------------------------------------------
function installerSelection(racine) {
  const mode = racine.dataset.apercu === 'aiguilleur' ? 'aiguilleur' : 'fragment';
  const api = racine.dataset.apiUrl || '/explorateur';
  const precharges = new Map();
  // Jeton de génération : une réponse lente ne remplace jamais l'aperçu d'une sélection plus récente.
  let generation = 0;
  let courant = '';

  const lignes = () => [...racine.querySelectorAll('[data-selection-ligne]')];
  const ligneDe = (id) => lignes().find((ligne) => idDe(ligne) === String(id)) || null;
  const indexDe = (id) => lignes().findIndex((ligne) => idDe(ligne) === String(id));

  const urlVolet = (id) => urlAvec(racine.dataset.voletUrl || '/a-traiter', { doc: id, volet: 1 });
  const urlFiche = (id) => urlAvec(api, {}).toString().replace(/\/$/, '') + `/document/${encodeURIComponent(id)}`;
  const terme = () => new URL(window.location.href).searchParams.get('q') || '';

  const marquer = (id) => {
    for (const ligne of lignes()) {
      const actif = idDe(ligne) === String(id);
      ligne.setAttribute('aria-selected', actif ? 'true' : 'false');
      ligne.toggleAttribute('data-courant', actif);
      const lien = ligne.querySelector('[data-testid^="file-item-"]');
      if (lien) {
        if (actif) lien.setAttribute('aria-current', 'true');
        else lien.removeAttribute('aria-current');
      }
    }
  };

  const urlHistorique = (id) => {
    const ligne = ligneDe(id);
    if (mode === 'fragment' && ligne?.dataset.href) return ligne.dataset.href;
    const url = new URL(window.location.href);
    url.searchParams.set('doc', String(id));
    return `${url.pathname}${url.search}`;
  };

  const remplacerFragment = (texte) => {
    const documentParse = new DOMParser().parseFromString(texte, 'text/html');
    const apercu = documentParse.querySelector('[data-zone-apercu]');
    const proposition = documentParse.querySelector('[data-zone-proposition]');
    if (!apercu || !proposition) throw new Error('fragment de volet incomplet');
    racine.querySelector('[data-zone-apercu]')?.replaceWith(apercu);
    racine.querySelector('[data-zone-proposition]')?.replaceWith(proposition);
    initialiserVisionneuse(racine);
    return apercu;
  };

  const chargerFragment = async (id) => {
    let promesse = precharges.get(String(id));
    if (!promesse) {
      promesse = fetch(urlVolet(id), { credentials: 'same-origin', headers: { Accept: 'text/html' } })
        .then((reponse) => {
          if (!reponse.ok) throw new Error(`aperçu indisponible (HTTP ${reponse.status})`);
          return reponse.text();
        });
      precharges.set(String(id), promesse);
    }
    return promesse;
  };

  const chargerFiche = async (id) => {
    let promesse = precharges.get(String(id));
    if (!promesse) {
      promesse = fetch(urlFiche(id), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then((reponse) => {
          if (!reponse.ok) throw new Error(`aperçu indisponible (HTTP ${reponse.status})`);
          return reponse.json();
        });
      precharges.set(String(id), promesse);
    }
    return promesse;
  };

  const remplirDetails = (ligne, fiche = null) => {
    const volet = racine.querySelector('[data-volet-details]');
    if (!volet) return;
    const valeur = (nom, defaut = '') => {
      if (fiche && fiche[nom] !== undefined && fiche[nom] !== null) return fiche[nom];
      return ligne?.getAttribute(`data-${nom}`) || defaut;
    };
    const poser = (nom, texte) => {
      const cible = volet.querySelector(`[data-details-${nom}]`);
      if (cible) cible.textContent = texte;
    };
    const dateLisible = (valeur) => /^\d{4}-\d{2}-\d{2}/.test(String(valeur))
      ? `${String(valeur).slice(8, 10)}.${String(valeur).slice(5, 7)}.${String(valeur).slice(0, 4)}`
      : String(valeur);
    const titre = valeur('titre') || fiche?.nom || 'Document';
    poser('titre', titre);
    poser('type', valeur('type') || '—');
    poser('emetteur', valeur('emetteur') || '—');
    poser('date', dateLisible(valeur('date') || '—'));
    const montant = valeur('montant', '');
    poser('montant', montant === '' || montant === null ? '—'
      : (typeof montant === 'number' ? `${montant.toFixed(2).replace('.', ',')} CHF` : montant));
    const chemin = valeur('chemin') || '';
    poser('chemin', valeur('dossier') || (chemin.includes('/') ? chemin.slice(0, chemin.lastIndexOf('/')) : 'Racine du fonds'));
    poser('chemin-complet', chemin || '—');
    const id = fiche?.id || ligne?.getAttribute('data-id') || idDe(ligne || { dataset: {} });
    for (const lien of volet.querySelectorAll('[data-details-lien]')) {
      const gabarit = lien.getAttribute('data-gabarit') || '#';
      lien.setAttribute('href', id ? gabarit.replaceAll('{id}', encodeURIComponent(id))
        .replaceAll('{dossier}', encodeURIComponent(valeur('dossier'))) : '#');
      if (id) lien.removeAttribute('aria-disabled');
      else lien.setAttribute('aria-disabled', 'true');
    }
    const miniature = volet.querySelector('[data-details-miniature]');
    if (miniature instanceof HTMLImageElement) {
      miniature.hidden = true;
      miniature.onload = () => { miniature.hidden = false; };
      miniature.onerror = () => { miniature.hidden = true; };
      if (id) miniature.src = `/documents/${encodeURIComponent(id)}/miniature`;
      else miniature.removeAttribute('src');
    }
    const vide = volet.querySelector('[data-details-vide]');
    const plein = volet.querySelector('[data-details-plein]');
    if (vide) vide.hidden = true;
    if (plein) plein.hidden = false;
  };

  const chargerAiguilleur = async (id, jeton) => {
    const fiche = await chargerFiche(id);
    if (jeton !== generation) return;
    const zone = racine.querySelector('[data-apercu-contenu]');
    const apercu = racine.querySelector('[data-testid="apercu"]');
    if (!zone || !apercu) throw new Error('zone d’aperçu absente');
    const vide = racine.querySelector('[data-apercu-vide]');
    if (vide) vide.hidden = true;
    apercu.hidden = false;
    apercu.dataset.src = fiche.rendu?.url || '';
    apercu.dataset.categorie = fiche.rendu?.moteur === 'pdf' ? 'pdf'
      : (fiche.rendu?.moteur === 'image' ? 'image' : (fiche.rendu?.moteur || 'inconnu'));
    apercu.dataset.pages = String(fiche.pages || 1);
    apercu.dataset.titre = fiche.titre || '';
    const entete = racine.querySelector('[data-apercu-titre]');
    if (entete) entete.textContent = fiche.titre ? `· ${fiche.titre}` : '';
    await afficherApercu(zone, { ...fiche, recherche: terme() });
    remplirDetails(ligneDe(id), fiche);
  };

  const charger = async (id) => {
    if (!id || String(id) === courant) return;
    courant = String(id);
    racine.dataset.doc = courant;
    const jeton = ++generation;
    marquer(id);
    const zone = racine.querySelector('[data-zone-apercu]');
    try {
      if (mode === 'fragment') {
        const texte = await chargerFragment(id);
        if (jeton !== generation) return;
        remplacerFragment(texte);
        // La promesse est consommée : une nouvelle sélection ne relit pas un HTML périmé.
        precharges.delete(String(id));
      } else {
        await chargerAiguilleur(id, jeton);
        if (jeton !== generation) return;
        precharges.delete(String(id));
      }
      precharger(indexDe(id) + 1);
    } catch (erreur) {
      if (erreur?.name === 'AbortError' || jeton !== generation) return;
      const cible = racine.querySelector('[data-apercu-contenu]') || zone;
      message(cible, erreur?.message || 'aperçu indisponible', 'apercu-erreur');
    }
  };

  const precharger = (index) => {
    const ligne = lignes()[index];
    if (!ligne) return;
    const id = idDe(ligne);
    if (!id || precharges.has(id)) return;
    if (mode === 'fragment') {
      const promesse = chargerFragment(id).catch(() => null);
      precharges.set(id, promesse);
      // Chauffe aussi les octets de l'aperçu (le serveur les a déjà en cache disque).
      promesse.then((texte) => {
        if (!texte) return;
        const fragment = new DOMParser().parseFromString(texte, 'text/html');
        const src = fragment.querySelector('[data-visionneuse]')?.getAttribute('data-src');
        if (src) {
          // PDF.js lit le fichier à l'avance : la flèche n'a plus qu'à peindre la page.
          prechargerVisionneuse(src);
          fetch(src, { credentials: 'same-origin', cache: 'force-cache' }).catch(() => {});
        }
      });
    } else {
      const promesse = chargerFiche(id)
        .then((fiche) => {
          if (fiche?.rendu?.url) {
            // PDF.js analyse le PDF suivant pendant la lecture courante : la flèche ne paie plus la
            // lecture complète du fichier.
            if (fiche.rendu.moteur === 'pdf') prechargerPdf(fiche.rendu.url);
            fetch(fiche.rendu.url, { credentials: 'same-origin', cache: 'force-cache' }).catch(() => {});
          }
          return fiche;
        })
        .catch(() => null);
      precharges.set(id, promesse);
    }
  };

  const selectionner = (id, { pousser = true } = {}) => {
    const ligne = ligneDe(id);
    if (!ligne) return;
    if (pousser) history.pushState({ doc: String(id) }, '', urlHistorique(id));
    charger(id).catch(() => {});
  };

  const suivant = () => {
    const index = indexDe(courant);
    const ligne = lignes()[index + 1];
    if (ligne) selectionner(idDe(ligne));
  };
  const precedent = () => {
    const index = indexDe(courant);
    const ligne = lignes()[index - 1];
    if (ligne) selectionner(idDe(ligne));
  };

  racine.addEventListener('click', (evenement) => {
    if (!(evenement.target instanceof Element)) return;
    const ligne = evenement.target.closest('[data-selection-ligne]');
    if (!ligne || !racine.contains(ligne)) return;

    // Le TITRE d'une ligne est un lien vers la pièce : dans le modèle « liste + aperçu », il
    // SÉLECTIONNE (aperçu immédiat par pushState) au lieu de recharger la page ou d'ouvrir la fiche.
    // Les clics modifiés (Ctrl/Cmd/Shift, bouton du milieu) gardent la navigation native ; le menu
    // « … » et le volet de détails offrent toujours « Ouvrir ».
    const lienPrincipal = evenement.target.closest('a[data-lien-principal]');
    if (lienPrincipal && ligne.contains(lienPrincipal)) {
      if (evenement.button !== 0 || evenement.ctrlKey || evenement.metaKey || evenement.shiftKey || evenement.altKey) return;
      evenement.preventDefault();
      selectionner(idDe(ligne));
      return;
    }

    if (evenement.target.closest('a, button, input, select, textarea, label, .dropdown-menu')) return;
    evenement.preventDefault();
    selectionner(idDe(ligne));
  });

  racine.addEventListener('change', (evenement) => {
    if (!(evenement.target instanceof HTMLElement) || !evenement.target.matches('[data-selection-case]')) return;
    if (!evenement.target.checked) return;
    const ligne = evenement.target.closest('[data-selection-ligne]');
    if (ligne) selectionner(idDe(ligne));
  });

  document.addEventListener('keydown', (evenement) => {
    if (evenement.defaultPrevented || evenement.altKey || evenement.ctrlKey || evenement.metaKey) return;
    // Les champs et la visionneuse gardent leurs flèches. Après un clic sur le titre, le focus est
    // sur le lien DANS la ligne : les flèches doivent continuer à changer de pièce (le `<details>`
    // ouvert de la file ne doit donc pas les neutraliser).
    if (evenement.target instanceof Element
      && evenement.target.closest('input, select, textarea, [contenteditable="true"], [data-zone-apercu]')) return;
    if (evenement.target instanceof Element && !evenement.target.closest('[data-selection-ligne]')
      && evenement.target.closest('details[open]')) return;
    if (evenement.key === 'ArrowDown') { evenement.preventDefault(); suivant(); }
    if (evenement.key === 'ArrowUp') { evenement.preventDefault(); precedent(); }
  });

  window.addEventListener('popstate', () => {
    const id = new URL(window.location.href).searchParams.get('doc') || '';
    if (id && ligneDe(id)) {
      charger(id).catch(() => {});
      return;
    }
    if (mode === 'aiguilleur') {
      arreterApercu();
      courant = '';
      const zone = racine.querySelector('[data-apercu-contenu]');
      if (zone) zone.replaceChildren();
      const vide = racine.querySelector('[data-apercu-vide]');
      if (vide) vide.hidden = false;
      const apercu = racine.querySelector('[data-testid="apercu"]');
      if (apercu) apercu.hidden = true;
    } else {
      const premiere = lignes()[0];
      if (premiere) charger(idDe(premiere)).catch(() => {});
    }
  });

  // État initial : le serveur a déjà rendu la pièce courante (a-traiter) ou l'URL porte `doc`.
  const initial = new URL(window.location.href).searchParams.get('doc') || racine.dataset.doc || '';
  courant = String(initial || '');
  if (mode === 'aiguilleur' && !initial) {
    courant = '';
  } else if (initial) {
    marquer(initial);
    if (mode === 'aiguilleur') {
      const jetonInitial = ++generation;
      chargerAiguilleur(initial, jetonInitial).catch((erreur) => {
        if (jetonInitial !== generation) return;
        const cible = racine.querySelector('[data-apercu-contenu]');
        message(cible, erreur?.message || 'aperçu indisponible', 'apercu-erreur');
      });
    }
  }
  precharger(indexDe(initial) + 1);

  // API d'observation (tests d'écran) : sélection programmée et état du préchargement de l'aperçu.
  window.gedListeApercu = {
    selectionner,
    suivant,
    precedent,
    apercuPret: () => (mode === 'aiguilleur' ? apercuPretPdf() : apercuPretVisionneuse()),
  };
}

// ---------------------------------------------------------------------------------------------
// 3. Défilement continu : pages de 50 chargées quand on approche du bas.
// ---------------------------------------------------------------------------------------------
function installerDefilement(racine) {
  const conteneur = racine.querySelector('[data-liste-defilante]');
  const sentinelle = racine.querySelector('[data-suite]');
  if (!conteneur || !sentinelle) return;
  let chargement = false;
  let termine = false;

  const nombre = () => racine.querySelectorAll('[data-selection-ligne]').length;
  const total = () => Number(racine.dataset.total || 0);

  const ajouter = (documentParse) => {
    if (racine.dataset.apercu === 'aiguilleur') {
      const cible = conteneur.querySelector('[data-resultats-lignes]') || conteneur;
      const nouveaux = [...documentParse.querySelectorAll('[data-selection-ligne]')];
      for (const ligne of nouveaux) cible.append(ligne);
      return nouveaux.length;
    }
    const tbody = conteneur.querySelector('tbody[data-lignes]');
    const nouveaux = [...documentParse.querySelectorAll('tbody[data-lignes] tr')];
    for (const ligne of nouveaux) tbody?.append(ligne);
    return nouveaux.length;
  };

  const chargerPlus = async () => {
    if (chargement || termine) return;
    if (total() > 0 && nombre() >= total()) { termine = true; sentinelle.hidden = true; return; }
    chargement = true;
    sentinelle.hidden = false;
    try {
      const url = new URL(window.location.href);
      url.searchParams.set('liste', '1');
      url.searchParams.set('decalage', String(nombre()));
      url.searchParams.set('limite', String(PAGES));
      url.searchParams.delete('doc');
      const reponse = await fetch(`${url.pathname}${url.search}`, { credentials: 'same-origin', headers: { Accept: 'text/html' } });
      if (!reponse.ok) throw new Error(`suite indisponible (HTTP ${reponse.status})`);
      const ajoutes = ajouter(new DOMParser().parseFromString(await reponse.text(), 'text/html'));
      if (ajoutes === 0) { termine = true; sentinelle.hidden = true; }
    } catch (erreur) {
      // La panne se nomme dans la sentinelle ; la liste déjà affichée reste utilisable.
      sentinelle.hidden = false;
      sentinelle.textContent = `Suite non chargée : ${erreur?.message || 'serveur injoignable'}`;
      termine = true;
    } finally {
      chargement = false;
    }
  };

  conteneur.addEventListener('scroll', () => {
    if (conteneur.scrollTop + conteneur.clientHeight >= conteneur.scrollHeight - 240) chargerPlus();
  }, { passive: true });

  if ('IntersectionObserver' in window) {
    const observateur = new IntersectionObserver((entrees) => {
      if (entrees.some((entree) => entree.isIntersecting)) chargerPlus();
    }, { root: conteneur, rootMargin: '240px' });
    observateur.observe(sentinelle);
  }
}

// ---------------------------------------------------------------------------------------------
// 4. Dossier proposé : il suit les champs éditables, sans changer la logique de validation.
// ---------------------------------------------------------------------------------------------
function installerRangement(racine) {
  const champs = '[data-testid="champ-type"], [data-testid="champ-emetteur"], [data-testid="champ-date"]';

  const actualiser = () => {
    const proposition = racine.querySelector('[data-zone-proposition]');
    const cible = proposition?.querySelector('[data-testid="chemin-rangement"]');
    if (!proposition || !cible) return;
    const valeur = (testid) => {
      const champ = proposition.querySelector(`[data-testid="${testid}"]`);
      return champ instanceof HTMLInputElement || champ instanceof HTMLSelectElement ? champ.value : '';
    };
    // Même nomenclature que le serveur : année de la date, type (espaces remplacés par « _ »),
    // puis émetteur. Aucun autre caractère n'est retiré ici, pour ne pas diverger du rangement réel.
    const date = valeur('champ-date');
    const type = valeur('champ-type');
    const emetteur = valeur('champ-emetteur');
    const segments = [];
    if (date.length >= 4) segments.push(date.slice(0, 4));
    segments.push(type ? type.replaceAll(' ', '_') : 'À_classer');
    if (emetteur) segments.push(emetteur.replaceAll(' ', '_'));
    cible.textContent = `${segments.join('/')}/`;
  };

  const ecouter = (evenement) => {
    if (!(evenement.target instanceof Element) || !evenement.target.matches(champs)) return;
    actualiser();
  };
  racine.addEventListener('input', ecouter);
  racine.addEventListener('change', ecouter);
}

for (const racine of document.querySelectorAll('[data-liste-apercu]')) {
  installerPoignees(racine, racine.dataset.panneauCle || 'liste');
  installerSelection(racine);
  installerRangement(racine);
  installerDefilement(racine);
}
