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
  document.querySelectorAll('nav.rail a > span:last-child').forEach((badge) => { if ((badge.textContent || '').trim() !== '') badge.classList.add('compte'); });

  // Lot v5-e2e-admin : la maquette montre les réglages principaux ; les fonctions
  // complètes (affichage, profil, notifications, sécurité, absence, permissions,
  // vues) restent accessibles par le menu « … » de l'écran, qui ouvre l'écran
  // complet réel à la section demandée. Aucune fonction n'est retirée.
  const titreReglages = $('[data-testid="ecran-reglages"] main h1');
  if (titreReglages && !$('[data-testid="reglages-plus"]')) {
    const plus = document.createElement('details');
    // Menu « … » discret, aligné à droite du titre : il n'ajoute pas de ligne à la composition.
    plus.style.position = 'absolute';
    plus.style.top = '0';
    plus.style.right = '0';
    plus.style.display = 'inline-block';
    if (titreReglages.parentElement) titreReglages.parentElement.style.position = 'relative';
    plus.innerHTML = '<summary data-testid="reglages-plus" aria-label="Autres réglages" title="Autres réglages" '
      + 'style="list-style:none;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;'
      + 'width:32px;height:32px;border:1px solid #d1d1d1;border-radius:4px;background:#fff;font-size:18px;color:#242424">…</summary>'
      + '<div style="position:absolute;left:0;top:34px;z-index:1000;min-width:260px;padding:6px;background:#fff;'
      + 'border:1px solid #d1d1d1;border-radius:6px;box-shadow:0 6px 18px rgba(0,0,0,.18);display:flex;flex-direction:column">'
      + '<a href="/reglages/reglages-generaux" data-testid="reglage-lien-reglages-generaux" style="padding:8px 10px;border-radius:4px;text-decoration:none;color:#242424">Affichage complet</a>'
      + '<a href="/reglages/profil" data-testid="reglage-lien-profil" style="padding:8px 10px;border-radius:4px;text-decoration:none;color:#242424">Profil</a>'
      + '<a href="/reglages/notifications" data-testid="reglage-lien-notifications" style="padding:8px 10px;border-radius:4px;text-decoration:none;color:#242424">Notifications</a>'
      + '<a href="/reglages/securite" data-testid="reglage-lien-securite" style="padding:8px 10px;border-radius:4px;text-decoration:none;color:#242424">Sécurité et sessions</a>'
      + '<a href="/reglages/absence" data-testid="reglage-lien-absence" style="padding:8px 10px;border-radius:4px;text-decoration:none;color:#242424">Absence et délégation</a>'
      + '<a href="/reglages/permissions" data-testid="reglage-lien-permissions" style="padding:8px 10px;border-radius:4px;text-decoration:none;color:#242424">Mes permissions</a>'
      + '<a href="/reglages/vues" data-testid="reglage-lien-vues" style="padding:8px 10px;border-radius:4px;text-decoration:none;color:#242424">Vues enregistrées</a>'
      + '</div>';
    titreReglages.insertAdjacentElement('afterend', plus);
  }

  // Le formulaire réel vit dans le contenu de l'écran : le champ de recherche globale
  // de l'en-tête ne doit jamais recevoir le nom du compte (bug de ciblage corrigé).
  const zone = $('[data-testid="ecran-reglages"] main')
    || $('[data-testid="ecran-reglages"]');

  // Profil : les initiales, le nom et l'adresse viennent de la session réelle.
  // Recherche et dépôt vivent dans le CADRE : on borne la lecture au contenu de l'écran,
  // et jamais aux <input type="file"> (leur valeur ne peut pas être posée par script).
  const avatar = $('span[style*="border-radius:50%"]', zone);
  texte(avatar, meta.initiales || '?');
  const champs = $$('input:not([type="file"]):not([type="hidden"])', zone);
  const nom = $('[data-testid="reglage-nom-affiche"]', zone);
  const mail = $('[data-testid="reglage-email"]', zone);
  if (nom) nom.value = meta.nom || '';
  if (mail) { mail.value = meta.utilisateur || ''; mail.readOnly = true; }

  // Affichage : valeurs réelles des préférences.
  const selects = $$('select', zone);
  const affecter = (select, valeur, libelles) => {
    if (!select) return;
    const texteVoulu = (libelles && libelles[valeur]) || valeur;
    Array.from(select.options).forEach((option) => {
      option.selected = option.value === String(valeur)
        || option.textContent.trim().toLowerCase() === String(texteVoulu).toLowerCase();
    });
  };
  const parNom = (n) => $(`select[name="${n}"]`, zone);
  affecter(parNom('mode_affichage'), prefs.mode_affichage, { table: 'Liste', vignettes: 'Vignettes M' });
  affecter(parNom('densite'), prefs.densite, { confortable: 'Confortable', compacte: 'Compacte' });
  affecter(parNom('theme'), prefs.theme, { clair: 'Clair', sombre: 'Sombre' });
  affecter(parNom('page_accueil'), prefs.page_accueil, { accueil: 'Accueil', 'a-traiter': 'À traiter', documents: 'Documents' });

  // Notifications : chaque interrupteur dit son état réel.
  const interrupteurs = $$('.k-sw', zone);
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
  const delegue = parNom('absence_delegue');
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
  const du = $('[data-testid="reglage-absence-du"]', zone);
  const au = $('[data-testid="reglage-absence-au"]', zone);
  if (du) du.value = prefs.absence_du || '';
  if (au) au.value = prefs.absence_au || '';

  // Gestes de sécurité : l'écran complet réel garde ces fonctions.
  ['changer-le-mot-de-passe', 'double-authentification-activee'].forEach((id) => {
    const bouton = $(`[data-testid="${id}"]`);
    if (bouton) bouton.addEventListener('click', () => { location.href = meta.classique_url || '/reglages'; });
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
