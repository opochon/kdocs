/**
 * Personnes — gestes de l'écran maquette (lot v5-brancher-admin1).
 *
 * Onglets réels (Personnes / Groupes / Rôles / Matrice), sélection d'une ligne,
 * volet de détail alimenté par la ligne, et bascule d'état par la route POST
 * existante. Les formulaires complets restent dans l'ancien écran (`?classique=1`).
 */
(() => {
  const valeurs = (() => {
    const noeud = document.getElementById('ged-maquette-valeurs');
    if (!noeud) return {};
    try { return JSON.parse(noeud.textContent || '{}'); } catch { return {}; }
  })();
  const meta = valeurs._meta || {};
  const details = meta.details || {};
  const csrf = document.querySelector('meta[name="ged-csrf"]')?.getAttribute('content') || '';
  const principal = document.querySelector('main');
  if (!principal) return;

  const boutons = () => [...principal.querySelectorAll('button')];
  const bouton = (texte) => boutons().find((b) => (b.textContent || '').trim().startsWith(texte));
  // Lot v5-e2e-admin : un repère historique s'ajoute SANS retirer le repère de la
  // maquette. L'ancien identifiant reste porté par un enfant transparent, donc les
  // deux sélecteurs (ancien parcours et nouveau gabarit) désignent le même geste.
  const testid = (el, nom) => {
    if (!el || !nom) return;
    const existant = el.getAttribute('data-testid');
    if (existant === nom) return;
    if (existant && !el.matches('input, select, textarea, img')) {
      let alias = Array.from(el.children).find((enfant) => enfant.getAttribute('data-testid') === existant);
      if (!alias) {
        alias = document.createElement('span');
        alias.setAttribute('data-testid', existant);
        while (el.firstChild) alias.appendChild(el.firstChild);
        el.appendChild(alias);
      }
    }
    el.setAttribute('data-testid', nom);
  };
  const naviguer = (url) => { window.location.assign(url); };

  const poster = (champs) => {
    const formulaire = document.createElement('form');
    formulaire.method = 'post';
    formulaire.action = '/administration/comptes';
    formulaire.style.display = 'none';
    const ajouter = (nom, valeur) => {
      const champ = document.createElement('input');
      champ.type = 'hidden';
      champ.name = nom;
      champ.value = valeur;
      formulaire.appendChild(champ);
    };
    ajouter('csrf', csrf);
    for (const [nom, valeur] of Object.entries(champs)) ajouter(nom, String(valeur));
    document.body.appendChild(formulaire);
    formulaire.submit();
  };

  // ---------------------------------------------------------------- onglets
  const onglets = [
    ['Personnes', '/administration/comptes'],
    ['Groupes', '/administration/groupes'],
    ['Rôles', '/administration/roles'],
    ['Annuaire', '/administration/annuaire'],
    ['Matrice des permissions', '/administration/comptes?onglet=matrice'],
  ];
  for (const [libelle, url] of onglets) {
    const onglet = boutons().find((b) => (b.textContent || '').trim().startsWith(libelle));
    // Repères historiques de la navigation d'administration (`menu-comptes`, `menu-groupes`,
    // `menu-roles`) : les parcours ouvrent les sections par ces noms depuis toujours.
    const id = libelle === 'Personnes' ? 'menu-comptes' : libelle === 'Groupes' ? 'menu-groupes'
      : libelle === 'Rôles' ? 'menu-roles' : libelle === 'Annuaire' ? 'menu-annuaire' : 'menu-permissions';
    testid(onglet, id);
    if (onglet) onglet.addEventListener('click', () => naviguer(url));
  }

  // ---------------------------------------------------------------- barre de commandes
  const inviter = bouton('+ Inviter une personne');
  testid(inviter, 'action-nouveau-compte');
  // « Inviter » ouvre DIRECTEMENT le formulaire réel de l'écran complet : la même
  // destination qu'avant la bascule, avec le volet de création déjà déplié.
  inviter?.addEventListener('click', () => {
    const boite = document.querySelector('[data-testid="volet-creation-compte"]');
    if (boite) {
      boite.open = true;
      boite.scrollIntoView({ block: 'nearest' });
    }
  });

  const modifier = bouton('Modifier');
  testid(modifier, 'action-modifier-compte');
  modifier?.addEventListener('click', () => naviguer('/administration/comptes?classique=1'));

  const reinitialiser = bouton('Réinitialiser le mot de passe');
  testid(reinitialiser, 'action-reinitialiser-mot-de-passe');
  reinitialiser?.addEventListener('click', () => naviguer('/administration/comptes?classique=1'));

  const desactiver = bouton('Désactiver');
  testid(desactiver, 'action-desactiver-compte');
  desactiver?.addEventListener('click', () => {
    const coche = principal.querySelector('input[type="checkbox"]:checked');
    const ligne = coche?.closest('.k-row');
    if (!ligne) return;
    const id = (ligne.dataset.id || '').trim();
    const actif = (ligne.dataset.actif || '').trim() === '1';
    if (id !== '') poster({ action: 'basculer', id, actif: actif ? '0' : '1' });
  });

  // ---------------------------------------------------------------- liste et volet
  const lignes = [...principal.querySelectorAll('.k-row')];
  const volet = principal.querySelector('aside');
  testid(volet, 'volet-compte');
  // Volet FERMÉ au chargement (la liste occupe toute la largeur) ; la sélection d'une ligne l'ouvre.
  if (volet) volet.style.display = 'none';
  principal.querySelector('[data-testid="volet-compte-fermer"]')?.addEventListener('click', () => {
    choisir(null);
  });

  const remplirVolet = (ligne) => {
    if (!volet) return;
    const id = ligne.dataset.id;
    const detail = details[id];
    if (!detail) return;
    volet.hidden = false;
    volet.dataset.compteId = id;
    volet.style.display = '';
    const identite = volet.querySelector('[data-testid="volet-compte-initiales"]').nextElementSibling;
    identite.firstElementChild.textContent = detail.nom;
    identite.lastElementChild.textContent = detail.mail;
    const groupes = volet.querySelector('[data-groupes]');
    const ajouter = groupes.querySelector('button');
    groupes.replaceChildren();
    detail.groupes.forEach((nom, index) => {
      const groupe = document.createElement('button');
      groupe.type = 'button';
      groupe.className = 'k-btn';
      groupe.textContent = nom;
      groupe.dataset.groupe = '';
      testid(groupe, 'compte-groupe-' + (index + 1));
      groupe.addEventListener('click', () => naviguer('/administration/comptes?classique=1'));
      groupes.append(groupe);
    });
    if (!detail.groupes.length) groupes.append('Aucun groupe');
    groupes.append(ajouter);
    const select = volet.querySelector('select');
    select.querySelector('[data-actuel]')?.remove();
    select.value = detail.role_code;
    if (select.selectedIndex === -1) {
      const actuel = new Option(detail.role_libelle, detail.role_code, true, true);
      actuel.dataset.actuel = '';
      select.add(actuel);
    }
    const securite = volet.querySelector('[data-securite]');
    const avatar = volet.querySelector('[data-testid="volet-compte-initiales"]');
    if (avatar) {
      avatar.textContent = detail.ini || '—';
      const jetons = { '#0f6cbd': 'accent', '#c4314b': 'danger-2', '#038387': 'teal', '#8764b8': 'purple', '#ca5010': 'orange', '#8a8886': 'text-2' };
      avatar.className = 'kg-avatar--l kg-bg-var-kg-' + (jetons[detail.coul] || 'text-2');
    }
    if (securite) securite.textContent = detail.securite || 'non configuré';
    const acces = volet.querySelector('[data-acces]');
    if (acces) {
      acces.innerHTML = '';
      const liste = Array.isArray(detail.acces) ? detail.acces : [];
      if (liste.length === 0) {
        const dossier = document.createElement('span'); dossier.textContent = 'Aucun accès indiqué';
        const droit = document.createElement('span'); droit.textContent = '—';
        acces.append(dossier, droit);
      } else {
        liste.forEach((entree) => {
          const dossier = document.createElement('span'); dossier.textContent = entree.dossier || '—';
          const droit = document.createElement('span'); droit.textContent = entree.droit || '—';
          acces.append(dossier, droit);
        });
      }
    }
  };

  const choisir = active => {
    for (const ligne of lignes) {
      const selection = ligne === active;
      ligne.classList.toggle('kg-row--sel', selection);
      ligne.setAttribute('aria-selected', String(selection));
      const caseCompte = ligne.querySelector('input[type="checkbox"]');
      if (caseCompte) caseCompte.checked = selection;
    }
    for (const action of [modifier, reinitialiser, desactiver]) {
      if (action) action.disabled = !active;
    }
    if (desactiver) (desactiver.firstElementChild || desactiver).textContent =
      active?.dataset.actif === '0' ? 'Réactiver' : 'Désactiver';
    if (active) {
      remplirVolet(active);
      if (matchMedia('(max-width: 1100px)').matches) volet?.scrollIntoView({ block: 'nearest' });
    } else if (volet) volet.style.display = 'none';
  };

  lignes.forEach((ligne, index) => {
    const id = (ligne.dataset.id || '').trim() || String(index + 1);
    testid(ligne, 'compte-' + id);
    ligne.setAttribute('data-ligne', id);
    ligne.classList.add('kg-cursor-pointer');
    const coche = ligne.querySelector('input[type="checkbox"]');
    testid(coche, 'selection-compte-' + id);
    const lien = ligne.querySelector('span:nth-of-type(2)');
    testid(lien, 'compte-nom-' + id);
    const etat = [...ligne.children].at(-1);
    testid(etat, 'compte-etat-' + id);
    ligne.addEventListener('click', (evenement) => {
      if (!coche) return;
      choisir(evenement.target === coche && !coche.checked ? null : ligne);
    });
  });

  const filtre = principal.querySelector('input[placeholder="Filtrer les personnes"]');
  testid(filtre, 'filtre-comptes');
  filtre?.addEventListener('input', () => {
    choisir(null);
    const terme = filtre.value.trim().toLowerCase();
    for (const ligne of lignes) ligne.style.display = (ligne.textContent || '').toLowerCase().includes(terme) ? '' : 'none';
    principal.querySelector('[data-personnes-vide]').hidden = lignes.some(ligne => !ligne.style.display);
  });

  // Les formulaires d'édition complets (rôle, invitation) restent dans l'ancien écran.
  const enregistrer = bouton('Enregistrer');
  testid(enregistrer, 'action-enregistrer-compte');
  enregistrer?.addEventListener('click', () => naviguer('/administration/comptes?classique=1'));

  // « + Ajouter » un groupe et « Annuler » sont les gestes du volet de la maquette :
  // ils mènent au formulaire réel du compte, jamais à une écriture inventée.
  const ajouterGroupe = bouton('+ Ajouter');
  testid(ajouterGroupe, 'action-ajouter-groupe');
  ajouterGroupe?.addEventListener('click', () => naviguer('/administration/comptes?classique=1'));

  const annuler = bouton('Annuler');
  testid(annuler, 'action-annuler-compte');
  annuler?.addEventListener('click', () => naviguer('/administration/comptes'));

  // Le compteur du rail porte la classe lue par les parcours (badge réel du compte).
  for (const badge of document.querySelectorAll('nav.rail a > span:last-child')) {
    if ((badge.textContent || '').trim() !== '') badge.classList.add('compte');
  }

  principal.setAttribute('data-ecran', 'personnes');
})();
