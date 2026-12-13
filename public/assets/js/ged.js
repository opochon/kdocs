// GEDv2 — comportements communs. JS natif, sans dépendance. Chaque comportement est déclaré par un attribut.

// Marqueur « comportements prêts » : les boutons d'action (Valider, Corriger…) exigent ce module.
document.documentElement.dataset.gedJs = '1';

// Thème clair / sombre, mémorisé par poste (confort, jamais une donnée métier).
document.querySelector('[data-action="theme"]')?.addEventListener('click', () => {
  const racine = document.documentElement;
  const sombre = racine.dataset.theme ? racine.dataset.theme !== 'dark'
    : !matchMedia('(prefers-color-scheme: dark)').matches;
  racine.dataset.theme = sombre ? 'dark' : 'light';
  try { localStorage.setItem('ged-theme', racine.dataset.theme); } catch (e) { /* stockage indisponible */ }
});

// Se déconnecter (menu du compte) : POST protégé par le jeton CSRF de la page (ou du cookie), puis écran de connexion.
document.querySelector('[data-action="deconnecter"]')?.addEventListener('click', async (e) => {
  const bouton = e.currentTarget;
  const jeton = document.querySelector('meta[name="ged-csrf"]')?.getAttribute('content')
    || (document.cookie.match(/(?:^|;\s*)gedv2_csrf=([^;]+)/) || [])[1] || '';
  let reponse = null;
  try {
    reponse = await fetch('/deconnexion', { method: 'POST', credentials: 'same-origin', redirect: 'manual',
      headers: { 'X-CSRF-Token': decodeURIComponent(jeton) } });
  } catch (erreur) { /* réseau coupé : on le dit ci-dessous */ }
  // Succès = redirection 303 (opaque en mode manuel) : la session est fermée côté serveur.
  if (reponse && (reponse.type === 'opaqueredirect' || reponse.ok)) {
    window.location.assign('/connexion');
  } else {
    bouton.textContent = 'Déconnexion refusée : rechargez la page puis réessayez';
  }
});
// Ctrl+K : la recherche, depuis n'importe quel écran.
document.addEventListener('keydown', (e) => {
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
    e.preventDefault();
    document.querySelector('[data-testid="recherche-globale-champ"]')?.focus();
  }
});

// V2-10c : sur téléphone (≤ 480 px), l'invite longue est tronquée. On pose une invite COURTE, entièrement
// visible ; sur ordinateur, la phrase complète revient. Le texte long reste dans `placeholder`, la version
// courte dans `data-invite-courte`.
const champRechercheGlobale = document.querySelector('[data-testid="recherche-globale-champ"]');
if (champRechercheGlobale) {
  const inviteLongue = champRechercheGlobale.getAttribute('placeholder') ?? '';
  const inviteCourte = champRechercheGlobale.dataset.inviteCourte || inviteLongue;
  const appliquerInvite = () => {
    champRechercheGlobale.placeholder = matchMedia('(max-width: 480px)').matches ? inviteCourte : inviteLongue;
  };
  appliquerInvite();
  matchMedia('(max-width: 480px)').addEventListener('change', appliquerInvite);
}

// Sommaire en onglets d'une page à sections (écran Application) : l'onglet de la section LUE est le seul
// allumé. Sans cela, la barre d'onglets n'est qu'une liste de liens qui ne dit jamais où l'on est.
document.querySelectorAll('[data-sommaire]').forEach((sommaire) => {
  const liens = [...sommaire.querySelectorAll('a[href^="#"]')];
  const section = (lien) => document.getElementById(lien.getAttribute('href').slice(1));
  const sections = liens.map(section).filter(Boolean);
  if (sections.length === 0) return;
  const allumer = (lue) => {
    liens.forEach((lien) => {
      const actif = lien.getAttribute('href') === `#${lue.id}`;
      lien.classList.toggle('active', actif);
      if (actif) lien.setAttribute('aria-current', 'true');
      else lien.removeAttribute('aria-current');
    });
  };
  // Le clic allume tout de suite l'onglet visé ; l'observateur prend le relais au défilement.
  // Lot v5-e2e-admin : un choix explicite (clic ou ancre `#s-N`) garde l'allumage tant que SA section
  // est à l'écran. Sans cela, l'observateur allumait la section précédente dont la fin traîne encore en
  // haut du conteneur (`#s-4` pour `#s-5`) : l'entrée allumée dépendait du moment du chargement.
  let choisie = null;
  const allumerChoisie = (lue) => {
    choisie = lue;
    allumer(lue);
  };
  liens.forEach((lien) => lien.addEventListener('click', () => {
    const visee = section(lien);
    if (visee) allumerChoisie(visee);
  }));
  if (!('IntersectionObserver' in window)) return;
  const observateur = new IntersectionObserver((entrees) => {
    const vues = entrees.filter((e) => e.isIntersecting)
      .sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top);
    if (vues.length === 0) return;
    if (choisie !== null && vues.some((e) => e.target === choisie)) return;
    choisie = null;
    allumer(vues[0].target);
  }, { rootMargin: '0px 0px -60% 0px' });
  sections.forEach((s) => observateur.observe(s));
  // Lien direct (#s-3) : l'onglet est allumé avant même le premier défilement.
  const depart = location.hash ? document.getElementById(location.hash.slice(1)) : null;
  if (depart) allumerChoisie(depart);
});

// Onglets accessibles (fiche document).
document.querySelectorAll('[data-onglets]').forEach((bloc) => {
  const onglets = [...bloc.querySelectorAll('[role="tab"]')];
  onglets.forEach((o) => o.addEventListener('click', () => {
    onglets.forEach((x) => {
      const actif = x === o;
      x.setAttribute('aria-selected', String(actif));
      bloc.querySelector('#' + x.getAttribute('aria-controls')).hidden = !actif;
    });
  }));
});

// Barre de commandes de la fiche : « Historique des versions » et « Partager » ouvrent LEUR onglet
// au lieu d'empiler un second jeu d'actions dans l'en-tête.
document.querySelectorAll('[data-onglet-cible]').forEach((bouton) => {
  bouton.addEventListener('click', () => {
    const bloc = document.querySelector('[data-onglets]');
    const cible = document.getElementById(bouton.dataset.ongletCible || '');
    if (!bloc || !cible) return;
    const onglet = [...bloc.querySelectorAll('[role="tab"]')]
      .find((x) => x.getAttribute('aria-controls') === cible.id);
    if (onglet) onglet.click();
    cible.scrollIntoView({ block: 'nearest' });
  });
});

// À traiter : contrôle au clavier. Entrée = valider la pièce courante (POST), → = passer au suivant.
const fileATraiter = document.querySelector('[data-testid="file-a-traiter"]');
const formulaireValidation = document.querySelector('[data-testid="formulaire-validation"]');
if (fileATraiter || formulaireValidation) {
  const suivant = () => {
    const liens = [...document.querySelectorAll('[data-testid="file-a-traiter"] a')];
    const i = liens.findIndex((a) => a.getAttribute('aria-current') === 'true');
    const cible = liens[i + 1] ?? liens[0];
    if (cible) window.location.href = cible.href;
  };
  /** Refus NOMMÉ : la cause exacte est écrite dans la zone de l'écran ET portée par le champ lui-même
   *  (`setCustomValidity`), pour que la bulle du navigateur dise la même chose — jamais « champ requis ». */
  const refuserValidation = (message, champ) => {
    const zone = document.querySelector('[data-testid="refus-validation"]');
    if (zone) {
      zone.hidden = false;
      zone.textContent = message;
    }
    if (champ instanceof HTMLElement) {
      if (champ instanceof HTMLInputElement || champ instanceof HTMLSelectElement) {
        champ.setCustomValidity(message);
        const oublier = () => {
          if (champ instanceof HTMLInputElement || champ instanceof HTMLSelectElement) champ.setCustomValidity('');
        };
        champ.addEventListener('input', oublier, { once: true });
        champ.addEventListener('change', oublier, { once: true });
      }
      champ.scrollIntoView({ block: 'center', behavior: 'smooth' });
      champ.focus();
      if (typeof champ.reportValidity === 'function') champ.reportValidity();
    }
  };
  const valider = () => {
    if (!formulaireValidation || formulaireValidation.dataset.doc === '0') return;
    const zone = document.querySelector('[data-testid="refus-validation"]');
    if (zone) {
      zone.hidden = true;
      zone.textContent = '';
    }
    // Sans proposition, le type part vide : le refus se NOMME et se voit (jamais un faux type rangé à Entrée).
    const type = formulaireValidation.querySelector('[name="type"]');
    if (type && String(type.value).trim() === '') {
      return refuserValidation('Type requis : choisissez un type avant de valider.', type);
    }
    // Garde-fou (lot v4-coherence) : date et émetteur manquants refusent le geste — sauf exception
    // cochée EXPLICITEMENT, que le serveur inscrit au dossier et trace au journal.
    const date = formulaireValidation.querySelector('[name="date"]');
    const sansDate = formulaireValidation.querySelector('[name="sans_date"]');
    if (date && String(date.value).trim() === '' && !(sansDate?.checked)) {
      return refuserValidation('Date requise : saisissez la date du document ou cochez « sans date ».', date);
    }
    const emetteur = formulaireValidation.querySelector('[name="emetteur"]');
    const emetteurInconnu = formulaireValidation.querySelector('[name="emetteur_inconnu"]');
    if (emetteur && String(emetteur.value).trim() === '' && !(emetteurInconnu?.checked)) {
      return refuserValidation('Émetteur requis : saisissez l’émetteur ou cochez « émetteur inconnu ».', emetteur);
    }
    if (typeof formulaireValidation.requestSubmit === 'function') formulaireValidation.requestSubmit();
    else formulaireValidation.submit();
  };
  document.querySelector('[data-action="suivant"]')?.addEventListener('click', suivant);
  document.querySelector('[data-action="valider"]')?.addEventListener('click', valider);

  // « Pourquoi ? » : un clic sur un champ proposé amène l'aperçu sur SA page et surligne SA zone.
  // Sans coordonnées, on va à la page et le refus est nommé (jamais une position inventée).
  document.querySelectorAll('.pourquoi-lien').forEach((bouton) => {
    bouton.addEventListener('click', () => {
      const page = Math.max(1, Number(bouton.dataset.page || 1));
      let zone = null;
      try {
        zone = bouton.dataset.zone ? JSON.parse(bouton.dataset.zone) : null;
      } catch {
        zone = null;
      }
      const racine = document.querySelector('[data-testid="apercu"][data-visionneuse]');
      const moteur = racine && racine._visionneuse;
      if (moteur && typeof moteur.allerZone === 'function') {
        moteur.allerZone(page, zone);
      } else if (racine) {
        racine.scrollIntoView({ block: 'center', behavior: 'smooth' });
      }
      document.querySelectorAll('.pourquoi-lien[aria-current="true"]').forEach((lien) => lien.removeAttribute('aria-current'));
      bouton.setAttribute('aria-current', 'true');
    });
  });

  // « Corriger » (mobile) : amène le pouce au champ Type, sans soumettre.
  document.querySelector('[data-action="corriger"]')?.addEventListener('click', () => {
    const type = document.querySelector('[data-testid="champ-type"]');
    type?.scrollIntoView({ block: 'center', behavior: 'smooth' });
    type?.focus();
  });

  // Téléphone : la file est un compteur repliable (le gabarit reste ouvert sans JS).
  const blocFile = document.querySelector('[data-testid="bloc-file"]');
  if (blocFile instanceof HTMLDetailsElement && matchMedia('(max-width: 768px)').matches) {
    blocFile.open = false;
  }

  document.addEventListener('keydown', (e) => {
    // Laisser Entrée au contrôle actif, notamment dans le menu du compte.
    if (e.defaultPrevented || e.isComposing || (e.repeat && e.key === 'Enter')) return;
    if (e.target instanceof Element && e.target.closest('input, select, textarea, button, summary, a, [contenteditable]')) return;
    if (e.key === 'ArrowRight') { e.preventDefault(); suivant(); }
    if (e.key === 'Enter') { e.preventDefault(); valider(); }
  });

  // Balayage horizontal sur la pièce (hors aperçu, qui a son pincement et son défilement) = pièce suivante.
  const ecran = document.querySelector('[data-testid="ecran-a-traiter"]');
  if (ecran) {
    let depart = null;
    ecran.addEventListener('touchstart', (e) => {
      if (e.target instanceof Element && e.target.closest('[data-visionneuse], .visionneuse, input, select, textarea, details')) {
        depart = null;
        return;
      }
      const t = e.touches[0];
      depart = t ? { x: t.clientX, y: t.clientY } : null;
    }, { passive: true });
    ecran.addEventListener('touchend', (e) => {
      if (!depart) return;
      const t = e.changedTouches[0];
      if (t) {
        const dx = t.clientX - depart.x;
        const dy = t.clientY - depart.y;
        if (Math.abs(dx) > 70 && Math.abs(dx) > Math.abs(dy) * 1.5) suivant();
      }
      depart = null;
    }, { passive: true });
  }
}

// L'arbre du fonds est utile au pouce sans prendre toute la hauteur : replié seulement sur téléphone.
const blocDossiers = document.querySelector('[data-testid="bloc-dossiers"]');
if (blocDossiers instanceof HTMLDetailsElement && matchMedia('(max-width: 768px)').matches) blocDossiers.open = false;

// Recherche (V2-10b) : sur téléphone, les filtres sont repliés derrière le bouton « Filtres » ; ouverts, ils
// tiennent un champ par ligne. Le gabarit est ouvert par défaut (ordinateur complet même sans JS).
document.querySelectorAll('[data-testid="filtres-panneau"]').forEach((panneau) => {
  if (panneau instanceof HTMLDetailsElement && matchMedia('(max-width: 768px)').matches) {
    panneau.open = false;
  }
});

// Déposer (V2-10b) : deux gestes français pilotent le SEUL champ de fichier (capture pour la photo), et la
// liste des fichiers choisis montre leurs vignettes. Le contrôle natif anglais n'est jamais visible.
// Composant UNIQUE de choix de fichier (Déposer, Nouvelle version de la fiche) : chaque bouton
// `data-cible` déclenche SON champ. Aucun sélecteur natif n'est visible.
document.querySelectorAll('[data-action="photo"][data-cible], [data-action="fichiers"][data-cible]').forEach((bouton) => {
  bouton.addEventListener('click', () => {
    const champ = document.getElementById(bouton.dataset.cible || '');
    if (!(champ instanceof HTMLInputElement)) return;
    if (bouton.dataset.action === 'photo') champ.setAttribute('capture', 'environment');
    else champ.removeAttribute('capture');
    champ.click();
  });
});

const champFichier = document.querySelector('[data-testid="champ-photo"]');
if (champFichier instanceof HTMLInputElement) {
  const listeFichiers = document.querySelector('[data-testid="liste-fichiers"]');
  const boutonEnvoyer = document.querySelector('[data-testid="action-envoyer"]');
  // Recette rc1 : « Envoyer » reste désactivé tant qu'aucun fichier n'est choisi (le gabarit le pose
  // désactivé pour le premier rendu, sans JS comme avec JS).
  const majEnvoi = () => {
    if (boutonEnvoyer instanceof HTMLButtonElement) {
      boutonEnvoyer.disabled = (champFichier.files?.length ?? 0) === 0;
    }
  };
  champFichier.addEventListener('change', majEnvoi);
  majEnvoi();
  if (listeFichiers) {
    champFichier.addEventListener('change', () => {
      listeFichiers.replaceChildren();
      for (const fichier of champFichier.files ?? []) {
        const item = document.createElement('li');
        item.className = 'depot-fichier';
        item.setAttribute('data-testid', `fichier-${fichier.name}`);
        const vignette = document.createElement('span');
        vignette.className = 'depot-vignette';
        if (fichier.type.startsWith('image/')) {
          // La CSP de la GED n'autorise que 'self' : ni blob: ni data: pour un <img>. On décode le fichier
          // en mémoire et on le dessine dans un canvas — la vignette ne charge donc aucune URL.
          const canvas = document.createElement('canvas');
          canvas.width = 44;
          canvas.height = 44;
          vignette.appendChild(canvas);
          if (typeof createImageBitmap === 'function') {
            createImageBitmap(fichier).then((bitmap) => {
              const contexte = canvas.getContext('2d');
              const rapport = Math.max(canvas.width / bitmap.width, canvas.height / bitmap.height);
              const largeur = bitmap.width * rapport;
              const hauteur = bitmap.height * rapport;
              contexte.drawImage(bitmap, (canvas.width - largeur) / 2, (canvas.height - hauteur) / 2, largeur, hauteur);
              bitmap.close();
            }).catch(() => { vignette.textContent = 'IMG'; });
          } else {
            vignette.textContent = 'IMG';
          }
        } else {
          vignette.textContent = 'PDF';
        }
        const nom = document.createElement('span');
        nom.className = 'depot-nom';
        nom.textContent = fichier.name;
        const taille = document.createElement('span');
        taille.className = 'depot-taille';
        taille.textContent = fichier.size < 1024 ? `${fichier.size} o` : `${Math.round(fichier.size / 1024)} Ko`;
        item.append(vignette, nom, taille);
        listeFichiers.appendChild(item);
      }
    });
  }
}

// Modification en masse (Bibliothèque, lot ged-parite-masse) : « toute la page » coche les lignes, et
// la confirmation ANNONCE le nombre de documents visés AVANT d'appliquer. Sans JS, le formulaire reste
// utilisable (le serveur compte, exécute par paquets courts et nomme les refus).
const formulaireMasse = document.querySelector('[data-testid="formulaire-masse"]');
// L'écran Documents (bibliothèque unique, module Fluent) tient lui-même sa sélection et sa
// confirmation : deux gestionnaires sur le même formulaire se contrediraient (celui-ci décocherait
// les lignes que l'autre vient de cocher). Le contrat générique reste actif partout ailleurs.
if (formulaireMasse && document.querySelector('[data-documents]') === null) {
  const barreMasse = document.querySelector('[data-testid="barre-masse"]');
  const toutPage = [...document.querySelectorAll('[data-testid="coche-tout-page"], [data-testid="coche-tout-page-entete"]')];
  const toutResultat = document.querySelector('[data-testid="coche-tout-resultat"]');
  const confirmation = formulaireMasse.querySelector('[data-testid="masse-confirmation"]');
  const action = formulaireMasse.querySelector('[data-testid="masse-action"]');
  const cases = () => [...document.querySelectorAll('[data-testid^="coche-doc-"]')];
  const totalFiltre = Number(toutResultat?.dataset.total ?? confirmation?.dataset.total ?? '0');

  const majConfirmation = () => {
    const n = toutResultat?.checked ? totalFiltre : cases().filter((c) => c.checked).length;
    // Recette rc1 : la barre groupée n'apparaît qu'avec au moins une sélection.
    if (barreMasse) barreMasse.hidden = n === 0;
    if (!confirmation) return;
    const libelle = action?.selectedOptions?.[0]?.textContent?.trim() || 'cette action';
    confirmation.textContent = n > 0
      ? `Confirmer : appliquer « ${libelle} » à ${n} document${n > 1 ? 's' : ''}.`
      : 'Sélectionnez des documents, puis une action : le nombre sera annoncé avant d’appliquer.';
    confirmation.dataset.selection = String(n);
  };

  const basculerPage = (coche) => {
    if (!coche) return;
    for (const c of cases()) c.checked = coche.checked;
    for (const autre of toutPage) autre.checked = coche.checked;
    majConfirmation();
  };
  for (const coche of toutPage) coche.addEventListener('change', () => basculerPage(coche));
  toutResultat?.addEventListener('change', () => {
    if (toutResultat.checked) basculerPage({ checked: false });
    majConfirmation();
  });
  document.addEventListener('change', (e) => {
    if (e.target instanceof Element && e.target.matches('[data-testid^="coche-doc-"]')) {
      if (!e.target.checked) for (const coche of toutPage) coche.checked = false;
      majConfirmation();
    }
  });
  action?.addEventListener('change', majConfirmation);
  majConfirmation();
}

// À traiter — sondage léger (recette rc1) : tant que des fichiers sont en cours de lecture, l'écran
// interroge `?etat=1` toutes les 15 s et met à jour LES COMPTEURS, sans recharger la page. Si la file
// change, un bandeau propose d'afficher les nouveaux documents — seul le clic recharge.
const ecranATraiter = document.querySelector('[data-testid="ecran-a-traiter"]');
if (ecranATraiter) {
  const urlSondage = ecranATraiter.dataset.sondageUrl || '/a-traiter?etat=1';
  const fichiersInitiaux = ecranATraiter.dataset.fichiers || '';
  let enCours = Number(ecranATraiter.dataset.enCours || '0');
  let minuteur = null;

  const poserValeur = (testid, n) => {
    const valeur = document.querySelector(`[data-testid="${testid}"] .valeur`);
    if (valeur) valeur.textContent = String(n);
  };
  const afficherNouveaux = (n) => {
    if (n <= 0 || document.querySelector('[data-testid="atraiter-nouveaux"]')) return;
    const bandeau = document.createElement('p');
    bandeau.className = 'alerte ok';
    bandeau.setAttribute('data-testid', 'atraiter-nouveaux');
    const lien = document.createElement('a');
    lien.href = '/a-traiter';
    lien.setAttribute('data-testid', 'atraiter-afficher');
    lien.textContent = 'Afficher';
    bandeau.append(`${n} nouveau${n > 1 ? 'x' : ''} document${n > 1 ? 's' : ''} à contrôler. `, lien);
    ecranATraiter.querySelector('.page-tete')?.after(bandeau);
  };
  const appliquerEtat = (etat) => {
    poserValeur('bilan-auto', etat.auto);
    poserValeur('bilan-a-controler', etat.a_controler);
    poserValeur('bilan-en-cours', etat.en_cours);
    const ligne = document.querySelector('[data-testid="bilan-ligne"]');
    if (ligne) {
      ligne.textContent = `${etat.a_controler} à contrôler · ${etat.auto} classés seuls`
        + (etat.en_cours > 0 ? ` · ${etat.en_cours} en lecture` : '');
    }
    const compteur = document.querySelector('[data-testid="titre-a-traiter-compte"]');
    if (compteur) {
      compteur.textContent = etat.a_controler === 0
        ? 'Aucun document en attente de contrôle'
        : `${etat.a_controler} document${etat.a_controler > 1 ? 's' : ''} attend${etat.a_controler > 1 ? 'ent' : ''} votre contrôle`;
    }
    const fichiers = Array.isArray(etat.fichiers) ? etat.fichiers.join(',') : '';
    if (fichiers !== fichiersInitiaux) {
      const connus = new Set(fichiersInitiaux === '' ? [] : fichiersInitiaux.split(','));
      afficherNouveaux(fichiers === '' ? 0 : fichiers.split(',').filter((id) => !connus.has(id)).length);
    }
  };
  const sonder = async () => {
    try {
      const reponse = await fetch(urlSondage, { headers: { Accept: 'application/json' }, cache: 'no-store' });
      if (!reponse.ok) return;
      const etat = await reponse.json();
      appliquerEtat(etat);
      enCours = Number(etat.en_cours || 0);
      ecranATraiter.dataset.enCours = String(enCours);
      if (enCours === 0) clearInterval(minuteur);
    } catch (e) {
      // Panne passagère du sondage : l'écran reste lisible et le tour suivant réessaie.
      ecranATraiter.dataset.sondageIndisponible = '1';
    }
  };

  if (enCours > 0) minuteur = setInterval(sonder, 15000);
}

