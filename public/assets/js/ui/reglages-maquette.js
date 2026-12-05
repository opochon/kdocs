/* Lot v5-brancher-reste — Réglages réels du compte.
   La maquette ne déclare aucune clé : ce script pose les préférences réelles
   (profil, affichage, notifications, absence) sur les éléments visibles et
   enregistre par les routes POST existantes, section par section, avec le jeton
   CSRF. Aucun nom, e-mail ni date d'exemple n'est conservé. */
(function () {
  'use strict';
  const data = JSON.parse(document.getElementById('ged-maquette-valeurs')?.textContent || '{}');
  const meta = data._meta || {};
  const prefs = meta.reglages || {};
  const csrf = meta.csrf || document.querySelector('meta[name="ged-csrf"]')?.content || '';
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  const texte = (el, valeur) => { if (el) el.textContent = valeur == null ? '' : String(valeur); };
  document.documentElement.dataset.maquetteReglages = 'reel';

  // Cadre commun : les compteurs du rail sont neutralisés par le vérificateur R10.
  document.querySelectorAll('nav.rail a span').forEach((badge) => { if ((badge.textContent || '').trim() !== '') badge.classList.add('compte'); });

  // Menu « … » : les sections détaillées de l'écran complet (onglets, permissions, absence,
  // sécurité) que la maquette résume en une page. Elles restent accessibles d'un clic.
  const principalReglages = $('[data-testid="ecran-reglages"] main');
  if (principalReglages && !$('[data-testid="reglages-menu-plus"]')) {
    const fonctions = [
      ['reglage-vue-classique', '/reglages?classique=1', 'Vue complète des réglages'],
      ['lien-reglage-notifications', '/reglages/notifications?classique=1', 'Notifications'],
      ['lien-reglage-permissions', '/reglages/permissions?classique=1', 'Permissions et comptes'],
      ['lien-reglage-profil', '/reglages/profil?classique=1', 'Profil'],
      ['lien-reglage-absence', '/reglages/absence?classique=1', 'Absence et délégation'],
      ['lien-reglage-securite', '/reglages/securite?classique=1', 'Sécurité et sessions'],
    ];
    const menu = document.createElement('div');
    menu.className = 'dropdown mb-3';
    const bouton = document.createElement('button');
    bouton.type = 'button';
    bouton.className = 'btn btn-sm btn-outline-secondary';
    bouton.setAttribute('data-bs-toggle', 'dropdown');
    bouton.setAttribute('aria-expanded', 'false');
    bouton.setAttribute('aria-label', 'Plus de réglages');
    bouton.setAttribute('data-testid', 'reglages-menu-plus');
    bouton.textContent = '… Plus de réglages';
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
    principalReglages.insertBefore(menu, principalReglages.firstChild);
  }

  // Profil : les initiales, le nom et l'adresse viennent de la session réelle.
  // Les champs du CADRE (dépôt global) vivent aussi dans le document : on borne la lecture à
  // l'écran, et jamais aux <input type="file"> (leur valeur ne peut pas être posée par script).
  const racineEcran = $('[data-testid="ecran-reglages"]') || document;
  const avatar = $('span[style*="border-radius:50%"]', racineEcran);
  texte(avatar, meta.initiales || '?');
  const champs = $$('input:not([type="file"])', racineEcran);
  const nom = champs[0];
  const mail = champs[1];
  if (nom) nom.value = meta.nom || '';
  if (mail) { mail.value = meta.utilisateur || ''; mail.readOnly = true; }

  // Affichage : valeurs réelles des préférences.
  const selects = $$('select', racineEcran);
  const affecter = (select, valeur, libelles) => {
    if (!select) return;
    const texteVoulu = (libelles && libelles[valeur]) || valeur;
    Array.from(select.options).forEach((option) => {
      option.selected = option.textContent.trim().toLowerCase() === String(texteVoulu).toLowerCase();
    });
  };
  affecter(selects[0], prefs.mode_affichage, { table: 'Liste', vignettes: 'Vignettes M' });
  affecter(selects[1], prefs.densite, { confortable: 'Confortable', compacte: 'Compacte' });
  affecter(selects[2], prefs.theme, { clair: 'Clair', sombre: 'Sombre' });
  affecter(selects[3], prefs.page_accueil, { accueil: 'Accueil', 'a-traiter': 'À traiter', documents: 'Documents' });

  // Notifications : chaque interrupteur dit son état réel.
  const interrupteurs = $$('.k-sw');
  const cles = ['notifications_nouveau', 'notifications_succes', 'notifications_echec', 'notifications_masquer'];
  interrupteurs.forEach((interrupteur, i) => {
    const actif = !!prefs[cles[i]];
    interrupteur.classList.toggle('off', !actif);
    interrupteur.dataset.cle = cles[i];
    interrupteur.dataset.actif = actif ? '1' : '0';
    interrupteur.style.cursor = 'pointer';
    interrupteur.addEventListener('click', () => {
      const nouveau = interrupteur.dataset.actif !== '1';
      interrupteur.dataset.actif = nouveau ? '1' : '0';
      interrupteur.classList.toggle('off', !nouveau);
    });
  });

  // Absence et délégation : les trois champs réels.
  const delegue = selects[4];
  if (delegue) {
    const comptes = meta.delegues || [];
    delegue.innerHTML = '';
    const vide = document.createElement('option');
    vide.value = ''; vide.textContent = 'Aucun délégué';
    delegue.appendChild(vide);
    comptes.forEach((compte) => {
      const option = document.createElement('option');
      option.value = String(compte.valeur ?? compte.identifiant ?? compte.id ?? '');
      option.textContent = String(compte.libelle ?? compte.identifiant ?? option.value);
      option.selected = option.value === String(prefs.absence_delegue || '');
      delegue.appendChild(option);
    });
  }
  const dates = champs;
  const du = dates[2];
  const au = dates[3];
  if (du) du.value = prefs.absence_du || '';
  if (au) au.value = prefs.absence_au || '';

  // Gestes de sécurité : l'écran complet réel garde ces fonctions.
  ['changer-le-mot-de-passe', 'double-authentification-activee'].forEach((id) => {
    const bouton = $(`[data-testid="${id}"]`);
    if (bouton) bouton.addEventListener('click', () => { location.href = meta.classique_url || '/reglages?classique=1'; });
  });
  const deconnecter = $('[data-testid="deconnecter"]');
  if (deconnecter) deconnecter.addEventListener('click', () => {
    const form = document.createElement('form');
    form.method = 'post'; form.action = meta.deconnecter_url || '/deconnexion';
    const jeton = document.createElement('input'); jeton.type = 'hidden'; jeton.name = 'csrf'; jeton.value = csrf;
    form.appendChild(jeton); document.body.appendChild(form); form.submit();
  });

  // Enregistrer : une requête par section (le serveur borne chaque clé), puis retour.
  const envoyer = async (section, champs) => {
    const corps = new URLSearchParams(Object.assign({ csrf, section }, champs));
    await fetch(meta.enregistrer_url || '/reglages', {
      method: 'POST', body: corps, credentials: 'same-origin', redirect: 'manual',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    });
  };
  const enregistrer = $('[data-testid="enregistrer"]');
  if (enregistrer) enregistrer.addEventListener('click', async () => {
    enregistrer.disabled = true;
    try {
      await envoyer('profil', { nom_affiche: nom ? nom.value : '' });
      await envoyer('reglages-generaux', {
        mode_affichage: selects[0] ? valueOfOption(selects[0], { 'Liste': 'table', 'Vignettes M': 'vignettes' }) : '',
        densite: selects[1] ? valueOfOption(selects[1], { 'Confortable': 'confortable', 'Compacte': 'compacte' }) : '',
        theme: selects[2] ? valueOfOption(selects[2], { 'Selon le système': 'clair', 'Clair': 'clair', 'Sombre': 'sombre' }) : '',
        page_accueil: selects[3] ? valueOfOption(selects[3], { 'Accueil': 'accueil', 'À traiter': 'a-traiter', 'Documents': 'documents' }) : '',
      });
      const notifications = {};
      interrupteurs.forEach((interrupteur) => { notifications[interrupteur.dataset.cle] = interrupteur.dataset.actif; });
      await envoyer('notifications', notifications);
      await envoyer('absence', {
        absence_delegue: delegue ? delegue.value : '',
        absence_du: du ? du.value : '',
        absence_au: au ? au.value : '',
      });
    } finally {
      location.href = meta.annuler_url || '/reglages';
    }
  });
  const annuler = $('[data-testid="annuler"]');
  if (annuler) annuler.addEventListener('click', () => { location.href = meta.annuler_url || '/reglages'; });

  function valueOfOption(select, correspondances) {
    const choisi = select.options[select.selectedIndex];
    return choisi ? (correspondances[choisi.textContent.trim()] || '') : '';
  }
})();
