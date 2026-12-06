/* Lot v5-brancher-reste — gestes réels de l'écran Application.
   Les cartes d'état et les tâches viennent du serveur ; seules « État et version »
   est rendue ici, les autres sections gardent l'écran complet réel
   (`?classique=1`). Aucune version ni tâche de la maquette n'est affichée.

   Lot v5-e2e-admin : les repères des parcours (section-1..8, cartes, tâches) sont
   reposés sur les éléments VISIBLES du gabarit, sans changer sa composition. Les
   entrées de section continuent de mener aux sections réelles de l'écran complet. */
(function () {
  'use strict';
  const data = JSON.parse(document.getElementById('ged-maquette-valeurs')?.textContent || '{}');
  const meta = data._meta || {};
  const csrf = meta.csrf || document.querySelector('meta[name="ged-csrf"]')?.content || '';
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  const texte = (el, valeur) => { if (el) el.textContent = valeur == null ? '' : String(valeur); };
  document.documentElement.dataset.maquetteApplication = 'reel';

  // Cadre commun : les compteurs du rail sont neutralisés par le vérificateur R10.
  document.querySelectorAll('nav.rail a span').forEach((badge) => { if ((badge.textContent || '').trim() !== '') badge.classList.add('compte'); });

  // Sections : chacune mène à la source réelle ; les autres gardent l'écran complet.
  const nav = $('nav[aria-label="Sections"]');
  // Le repère `section-N` et l'état actif sont posés sur l'entrée VISIBLE (maquette).
  const sections = nav ? $$('button', nav) : [];
  const cibles = (meta.sections || []).map((section, i) => (i === 0 ? '/application' : '/application?classique=1#' + (section[1] || '')));
  sections.forEach((bouton, i) => {
    bouton.setAttribute('data-testid', 'section-' + (i + 1));
    bouton.setAttribute('data-cible', cibles[i] || '/application?classique=1');
    bouton.classList.toggle('active', i === 0);
    if (i === 0) bouton.setAttribute('aria-current', 'true');
    bouton.style.cursor = 'pointer';
    // Repère de mécanisme : `data-action` nomme le geste réel branché ci-dessous.
    bouton.setAttribute('data-action', 'section');
    bouton.addEventListener('click', () => { location.href = cibles[i] || '/application?classique=1'; });
  });

  // Menu « … » de l'écran : les fonctions de l'écran APPLICATION complet que la maquette
  // n'avait pas dans sa navigation (courrier, traitements, vues, journaux, comptes…). Elles
  // restent accessibles d'un clic, avec les mêmes testids que l'écran historique.
  if (nav && !$('[data-testid="application-menu-plus"]')) {
    const fonctions = [
      ['lien-courrier', '/courrier', 'Administration du courrier'],
      ['lien-taches', '/taches', 'Suivi des traitements'],
      ['lien-vues', '/vues', 'Vues enregistrées'],
      ['lien-journaux', '/journaux', 'Journal d’audit'],
      ['lien-corbeille', '/corbeille', 'Corbeille'],
      ['lien-metadonnees', '/metadonnees', 'Métadonnées'],
      ['lien-depot', '/depot-fileserver', 'Dépôt fichier'],
      ['lien-sources', '/sources-distantes', 'Sources distantes'],
      ['lien-permissions', '/permissions', 'Règles de permission'],
      ['lien-comptes', '/administration/comptes', 'Comptes'],
      ['lien-groupes', '/administration/groupes', 'Groupes'],
      ['lien-roles', '/administration/roles', 'Rôles'],
      ['application-vue-classique', '/application?classique=1', 'Vue classique de l’application'],
    ];
    const menu = document.createElement('div');
    menu.className = 'dropdown mt-2';
    const bouton = document.createElement('button');
    bouton.type = 'button';
    bouton.className = 'btn btn-sm btn-outline-secondary';
    bouton.setAttribute('data-bs-toggle', 'dropdown');
    bouton.setAttribute('aria-expanded', 'false');
    bouton.setAttribute('aria-label', 'Plus de fonctions');
    bouton.setAttribute('data-testid', 'application-menu-plus');
    bouton.textContent = '…';
    const liste = document.createElement('ul');
    liste.className = 'dropdown-menu';
    fonctions.forEach(([id, href, libelle]) => {
      const li = document.createElement('li');
      const lien = document.createElement('a');
      lien.className = 'dropdown-item';
      lien.href = href;
      lien.setAttribute('data-testid', id);
      lien.textContent = libelle;
      li.appendChild(lien);
      liste.appendChild(li);
    });
    menu.appendChild(bouton);
    menu.appendChild(liste);
    nav.appendChild(menu);
  }

  // Cartes de statut : six cartes réelles, la première porte le build déployé.
  const titres = $$('main h2');
  const titreEtat = titres.find((h) => (h.textContent || '').trim() === 'État et version');
  const grille = titreEtat?.nextElementSibling;
  if (grille) {
    [...grille.children].forEach((carte, i) => {
      if (!(carte instanceof HTMLElement)) return;
      carte.classList.add('application-etat-carte');
      if (i === 0) {
        const valeur = carte.querySelector('div[style*="font-size:18px"]');
        if (valeur) valeur.setAttribute('data-testid', 'application-build');
      }
    });
  }

  // Tableau des tâches planifiées : les lignes et leurs boutons « Lancer » gardent
  // les repères historiques des parcours (tache-planifiee-N / tache-lancer-N).
  const titreTaches = titres.find((h) => (h.textContent || '').trim() === 'Tâches planifiées');
  const conteneurTaches = titreTaches?.nextElementSibling;
  if (conteneurTaches) {
    conteneurTaches.setAttribute('data-testid', 'application-taches');
    [...conteneurTaches.children].forEach((ligne, i) => {
      if (!(ligne instanceof HTMLElement)) return;
      ligne.setAttribute('data-testid', 'tache-planifiee-' + (i + 1));
      const bouton = ligne.querySelector('button');
      if (bouton) bouton.setAttribute('data-testid', 'tache-lancer-' + (i + 1));
    });
  }

  // Ligne « Mise à jour » : version et état RÉELS.
  // Ingestion — v5-courrier-oauth : accès à l'administration du courrier.
  const sectionsCourrier = document.querySelector('nav[aria-label="Sections"]');
  if (sectionsCourrier) {
    const lien = document.createElement('a');
    lien.href = '/courrier';
    lien.className = 'btn btn-outline-secondary';
    lien.dataset.testid = 'lien-courrier';
    lien.textContent = 'Courrier';
    sectionsCourrier.appendChild(lien);
  }

  const ligne = $$('span').find((el) => (el.textContent || '').indexOf('Version installée') !== -1);
  if (ligne && meta.mise_a_jour) {
    const petit = $('span', ligne);
    if (petit) texte(petit, meta.mise_a_jour);
    else texte(ligne, meta.mise_a_jour);
  }

  // Vérifier / Notes de version : l'écran complet porte le diagnostic et l'historique.
  ['verifier', 'notes-de-version'].forEach((id) => {
    const bouton = $(`[data-testid="${id}"]`);
    if (bouton) {
      bouton.setAttribute('data-action', id);
      bouton.addEventListener('click', () => { location.href = meta.classique_url || '/application?classique=1'; });
    }
  });

  // « Lancer » d'une tâche : route réelle et méthode réelle (POST sous CSRF).
  const actions = meta.taches_actions || [];
  $$('[data-testid^="tache-lancer-"]').forEach((bouton, i) => {
    const action = actions[i];
    if (!action || !action.action) return;
    bouton.setAttribute('data-action', 'lancer');
    bouton.addEventListener('click', () => {
      if (String(action.methode).toLowerCase() === 'post') {
        const form = document.createElement('form');
        form.method = 'post'; form.action = action.action;
        const jeton = document.createElement('input'); jeton.type = 'hidden'; jeton.name = 'csrf'; jeton.value = csrf;
        const confirmation = document.createElement('input'); confirmation.type = 'hidden'; confirmation.name = 'confirmation'; confirmation.value = '1';
        form.appendChild(jeton); form.appendChild(confirmation); document.body.appendChild(form); form.submit();
      } else {
        location.href = action.action;
      }
    });
  });

  // ---------------------------------------------------------------- rattrapage PDF/A
  // Ligne « Copies d'archivage PDF/A-2b » de l'ancien écran, perdue à la bascule : même état
  // réel, mêmes routes POST (lancer / tranche / relancer), même CSRF. Le résultat d'une tranche
  // revient sur CET écran (`?pdfa=<id>`), où l'avancement est relu.
  const pdfa = meta.pdfa;
  const principal = $('[data-testid="ecran-application"] main') || $('[data-testid="ecran-application"]');
  if (principal && !$('[data-testid="pdfa-rattrapage"]')) {
    const carte = document.createElement('div');
    carte.setAttribute('data-testid', 'pdfa-rattrapage');
    carte.style.cssText = 'margin:12px 0;padding:12px 14px;border:1px solid #e0e0e0;border-radius:6px;'
      + 'display:flex;flex-direction:column;gap:6px;font-size:13px;color:#242424';
    const titre = document.createElement('strong');
    titre.textContent = 'Copies d’archivage PDF/A-2b';
    titre.style.cssText = 'font-size:12px;font-weight:600;color:#616161';
    carte.appendChild(titre);

    const ligneEtat = document.createElement('div');
    ligneEtat.style.cssText = 'display:flex;align-items:center;gap:10px;flex-wrap:wrap';
    carte.appendChild(ligneEtat);

    const formulaire = (action, libelle, testid) => {
      const form = document.createElement('form');
      form.method = 'post';
      form.action = action;
      form.style.cssText = 'margin:0';
      const jeton = document.createElement('input');
      jeton.type = 'hidden';
      jeton.name = 'csrf';
      jeton.value = String(csrf || '');
      form.appendChild(jeton);
      const bouton = document.createElement('button');
      bouton.type = 'submit';
      bouton.setAttribute('data-testid', testid);
      bouton.setAttribute('data-action', testid);
      bouton.textContent = libelle;
      bouton.style.cssText = 'height:32px;padding:0 10px;border:1px solid #d1d1d1;border-radius:4px;'
        + 'background:#fff;font:inherit;cursor:pointer';
      form.appendChild(bouton);
      return form;
    };

    if (pdfa && pdfa.etat === 'en_cours') {
      const progression = document.createElement('progress');
      progression.setAttribute('data-testid', 'pdfa-barre');
      progression.max = Math.max(1, Number(pdfa.total) || 1);
      progression.value = Number(pdfa.traite) || 0;
      ligneEtat.appendChild(progression);
      const chiffres = document.createElement('strong');
      chiffres.setAttribute('data-testid', 'pdfa-progression');
      chiffres.textContent = `${Number(pdfa.traite) || 0} / ${Number(pdfa.total) || 0}`;
      ligneEtat.appendChild(chiffres);
      const reprise = document.createElement('span');
      reprise.textContent = '· reprise possible après une coupure';
      reprise.style.color = '#616161';
      ligneEtat.appendChild(reprise);
      ligneEtat.appendChild(formulaire(String(meta.pdfa_url || '/application/pdfa-rattrapage') + '/' + Number(pdfa.id) + '/tranche',
        'Traiter la tranche suivante', 'pdfa-tranche'));
    } else if (pdfa && pdfa.etat === 'termine') {
      const progression = document.createElement('progress');
      progression.setAttribute('data-testid', 'pdfa-barre');
      progression.max = Math.max(1, Number(pdfa.total) || 1);
      progression.value = Math.max(1, Number(pdfa.total) || 1);
      ligneEtat.appendChild(progression);
      const termine = document.createElement('span');
      termine.setAttribute('data-testid', 'pdfa-terminee');
      termine.textContent = 'terminée';
      termine.style.cssText = 'font-size:12px;background:#f1faf1;color:#0e700e;border-radius:8px;padding:1px 8px';
      ligneEtat.appendChild(termine);
      const chiffres = document.createElement('strong');
      chiffres.setAttribute('data-testid', 'pdfa-progression');
      chiffres.textContent = `${Number(pdfa.traite) || 0} / ${Number(pdfa.total) || 0}`;
      ligneEtat.appendChild(chiffres);
      const parcourus = document.createElement('span');
      parcourus.textContent = '· documents parcourus';
      parcourus.style.color = '#616161';
      ligneEtat.appendChild(parcourus);
      ligneEtat.appendChild(formulaire(String(meta.pdfa_url || '/application/pdfa-rattrapage'), 'Relancer', 'pdfa-lancer'));
    } else {
      ligneEtat.appendChild(formulaire(String(meta.pdfa_url || '/application/pdfa-rattrapage'), 'Lancer le rattrapage', 'pdfa-lancer'));
      if (pdfa && pdfa.erreur) {
        const erreur = document.createElement('span');
        erreur.textContent = 'Échec : ' + String(pdfa.erreur);
        erreur.style.color = '#b10e1c';
        ligneEtat.appendChild(erreur);
      }
    }
    if (pdfa && Number(pdfa.reprises) > 0) {
      const reprises = document.createElement('span');
      reprises.setAttribute('data-testid', 'pdfa-reprises');
      reprises.textContent = `${Number(pdfa.reprises)} copie(s) reprise(s) sans toucher aux originaux`;
      reprises.style.color = '#0e700e';
      carte.appendChild(reprises);
    }
    principal.appendChild(carte);
  }
})();
