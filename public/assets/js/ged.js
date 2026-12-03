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
  const valider = () => {
    if (!formulaireValidation || formulaireValidation.dataset.doc === '0') return;
    // Sans proposition, le type part vide : le refus se NOMME et se voit (jamais un faux type rangé à Entrée).
    const type = formulaireValidation.querySelector('[name="type"]');
    if (type && String(type.value).trim() === '') {
      type.focus();
      if (typeof type.reportValidity === 'function') type.reportValidity();
      return;
    }
    if (typeof formulaireValidation.requestSubmit === 'function') formulaireValidation.requestSubmit();
    else formulaireValidation.submit();
  };
  document.querySelector('[data-action="suivant"]')?.addEventListener('click', suivant);
  document.querySelector('[data-action="valider"]')?.addEventListener('click', valider);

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
    const saisie = e.target instanceof HTMLElement && e.target.matches('input, select, textarea');
    if (saisie) return;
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
const champFichier = document.querySelector('[data-testid="champ-photo"]');
if (champFichier instanceof HTMLInputElement) {
  const choisir = (photo) => {
    if (photo) champFichier.setAttribute('capture', 'environment');
    else champFichier.removeAttribute('capture');
    champFichier.click();
  };
  document.querySelector('[data-action="photo"]')?.addEventListener('click', () => choisir(true));
  document.querySelector('[data-action="fichiers"]')?.addEventListener('click', () => choisir(false));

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
if (formulaireMasse) {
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


// Coque K-Time : menu réductible, avec le même choix au prochain écran.
const menuBascule = document.querySelector('[data-action="menu"]');
const synchroniserMenu = () => {
  const ouvert = document.documentElement.dataset.menu !== 'reduit';
  menuBascule?.setAttribute('aria-expanded', String(ouvert));
  menuBascule?.setAttribute('aria-label', ouvert ? 'Réduire le menu' : 'Déployer le menu');
};
synchroniserMenu();
menuBascule?.addEventListener('click', () => {
  const etat = document.documentElement.dataset.menu === 'reduit' ? 'ouvert' : 'reduit';
  document.documentElement.dataset.menu = etat;
  try { localStorage.setItem('ged-menu', etat); } catch { /* choix de confort non persistant */ }
  synchroniserMenu();
});

// Arbre : le séparateur partage la largeur du panneau, sans ascenseur horizontal.
document.querySelectorAll('.separateur-arbre').forEach((poignee) => {
  const hote = poignee.parentElement;
  const panneau = document.getElementById(poignee.getAttribute('aria-controls'));
  if (!hote || !panneau) return;
  const regler = (valeur) => {
    const maximum = Math.min(480, Math.max(200, hote.clientWidth * 0.4));
    const largeur = Math.round(Math.min(maximum, Math.max(200, valeur)));
    hote.style.setProperty('--arbre-largeur', `${largeur}px`);
    poignee.setAttribute('aria-valuenow', String(largeur));
    try { localStorage.setItem('ged-arbre-largeur', String(largeur)); } catch { /* confort du poste */ }
  };
  try { const valeur = Number(localStorage.getItem('ged-arbre-largeur')); if (valeur) regler(valeur); } catch { /* confort du poste */ }
  poignee.addEventListener('keydown', (e) => {
    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return;
    e.preventDefault();
    regler(e.key === 'Home' ? 200 : e.key === 'End' ? 480 : panneau.getBoundingClientRect().width + (e.key === 'ArrowRight' ? 24 : -24));
  });
  poignee.addEventListener('pointerdown', (e) => {
    e.preventDefault(); const depart = e.clientX; const largeur = panneau.getBoundingClientRect().width;
    poignee.setPointerCapture(e.pointerId);
    const bouger = (ev) => regler(largeur + ev.clientX - depart);
    const terminer = () => { poignee.removeEventListener('pointermove', bouger); poignee.removeEventListener('pointerup', terminer); poignee.removeEventListener('pointercancel', terminer); };
    poignee.addEventListener('pointermove', bouger); poignee.addEventListener('pointerup', terminer); poignee.addEventListener('pointercancel', terminer);
  });
});
// Le texte tronqué d'une cellule se lit intégralement au survol, dans toutes les listes.
document.querySelectorAll('.table :is(th,td)').forEach((cellule) => {
  if (!cellule.hasAttribute('title')) cellule.title = cellule.textContent.trim();
});

// L’aperçu se superpose à droite : toutes les colonnes gardent leur largeur.
const bibliotheque = document.querySelector('[data-bibliotheque]');
if (bibliotheque) {
  const panneau = bibliotheque.querySelector('.panneau-detail');
  const choisi = new URLSearchParams(location.search).has('doc');
  if (panneau && matchMedia('(min-width: 769px)').matches) {
    panneau.hidden = !choisi;
    if (choisi) panneau.setAttribute('aria-label', 'Aperçu du document sélectionné');
  }
}

// Un référentiel par onglet ; une réponse POST retrouve le même panneau.
document.querySelectorAll('[data-onglets-persistants]').forEach((zone) => {
  const cle = `ged-onglet-${zone.dataset.ongletsPersistants}`;
  const boutons = [...zone.querySelectorAll(':scope > .onglets [role="tab"]')];
  const activer = (cible) => boutons.forEach((bouton) => {
    const actif = bouton.getAttribute('aria-controls') === cible;
    bouton.setAttribute('aria-selected', String(actif));
    const panneau = document.getElementById(bouton.getAttribute('aria-controls'));
    if (panneau) panneau.hidden = !actif;
  });
  let choix = boutons[0]?.getAttribute('aria-controls');
  try { const ancien = sessionStorage.getItem(cle); if (boutons.some((b) => b.getAttribute('aria-controls') === ancien)) choix = ancien; } catch { /* stockage de confort */ }
  activer(choix);
  boutons.forEach((bouton) => bouton.addEventListener('click', () => {
    const cible = bouton.getAttribute('aria-controls'); activer(cible);
    try { sessionStorage.setItem(cle, cible); } catch { /* stockage de confort */ }
  }));
});
