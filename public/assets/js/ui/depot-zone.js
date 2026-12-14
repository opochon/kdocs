/**
 * Zone de dépôt de l'écran « Dépôt fichier » : glisser-déposer, bouton « Parcourir », file des envois
 * et progression réelle de l'envoi (XHR). Le fichier est déposé dans le dossier SURVEILLÉ ; le scan
 * suivant l'empreinte. Aucun écrasement : le serveur suffixe un nom déjà présent.
 */

const formulaire = document.querySelector('[data-depot-zone]');
if (formulaire) {
  const $ = (sel) => formulaire.querySelector(sel);
  const zone = $('[data-depot-zone-cible]');
  const champ = $('[data-depot-fichiers]');
  const parcourir = $('[data-depot-parcourir]');
  const envoyer = $('[data-depot-envoyer]');
  const liste = $('[data-depot-file]');
  const progression = $('[data-depot-progression]');
  const etat = $('[data-depot-etat]');
  const message = $('[data-depot-message]');
  /** @type {File[]} */
  let choix = [];

  function taille(octets) {
    if (octets < 1024) return `${octets} o`;
    if (octets < 1048576) return `${Math.round(octets / 102.4) / 10} Ko`;
    return `${Math.round(octets / 104857.6) / 10} Mo`;
  }

  function rendre() {
    liste.replaceChildren();
    choix.forEach((fichier, index) => {
      const li = document.createElement('li');
      li.className = 'kg-d-flex kg-items-center kg-gap-8px kg-p-4px-0 kg-border-b-1px-solid-var-kg-border-soft';
      const nom = document.createElement('span');
      nom.className = 'kg-flex-1 kg-overflow-hidden kg-ellipsis-ellipsis kg-ws-nowrap';
      nom.textContent = fichier.name;
      const poids = document.createElement('span');
      poids.className = 'kg-c-var-kg-text-2 kg-fs-12px kg-ws-nowrap';
      poids.textContent = taille(fichier.size);
      const statut = document.createElement('span');
      statut.className = 'kg-badge kg-badge--muted kg-ws-nowrap';
      statut.textContent = 'En attente';
      statut.dataset.depotStatut = String(index);
      const retirer = document.createElement('button');
      retirer.type = 'button';
      retirer.className = 'k-btn kg-p-0-8px kg-fs-12px';
      retirer.textContent = 'Retirer';
      retirer.setAttribute('aria-label', `Retirer ${fichier.name}`);
      retirer.addEventListener('click', () => {
        choix = choix.filter((_, i) => i !== index);
        rendre();
      });
      li.append(nom, poids, statut, retirer);
      liste.append(li);
    });
    envoyer.disabled = choix.length === 0;
    if (etat) etat.textContent = choix.length === 0 ? 'Aucun fichier choisi' : `${choix.length} fichier(s) prêt(s) à déposer`;
  }

  function ajouter(fichiers) {
    for (const fichier of fichiers) {
      if (!choix.some((f) => f.name === fichier.name && f.size === fichier.size && f.lastModified === fichier.lastModified)) {
        choix.push(fichier);
      }
    }
    rendre();
  }

  parcourir.addEventListener('click', () => champ.click());
  champ.addEventListener('change', () => {
    ajouter([...champ.files]);
    champ.value = '';
  });

  zone.addEventListener('click', (e) => {
    if (e.target.closest('button')) return;
    champ.click();
  });
  zone.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); champ.click(); }
  });
  for (const evenement of ['dragenter', 'dragover']) {
    zone.addEventListener(evenement, (e) => {
      e.preventDefault();
      zone.classList.add('kg-border-1px-solid-var-kg-accent');
    });
  }
  for (const evenement of ['dragleave', 'drop']) {
    zone.addEventListener(evenement, (e) => {
      e.preventDefault();
      zone.classList.remove('kg-border-1px-solid-var-kg-accent');
    });
  }
  zone.addEventListener('drop', (e) => {
    if (e.dataTransfer && e.dataTransfer.files) ajouter([...e.dataTransfer.files]);
  });

  formulaire.addEventListener('submit', (e) => {
    e.preventDefault();
    if (choix.length === 0) return;
    const donnees = new FormData();
    const csrf = formulaire.querySelector('input[name="csrf"]');
    if (csrf) donnees.append('csrf', csrf.value);
    // Les champs cachés portent le mode d'écran (`classique=1`) : le POST doit revenir au même écran.
    for (const cache of formulaire.querySelectorAll('input[type="hidden"]')) {
      if (cache.name && cache.name !== 'csrf') donnees.append(cache.name, cache.value);
    }
    for (const fichier of choix) donnees.append('fichiers[]', fichier);
    for (const statut of liste.querySelectorAll('[data-depot-statut]')) statut.textContent = 'Envoi…';
    envoyer.disabled = true;
    progression.hidden = false;
    progression.value = 0;
    if (message) { message.hidden = true; message.textContent = ''; }
    const xhr = new XMLHttpRequest();
    xhr.open('POST', formulaire.action);
    xhr.upload.addEventListener('progress', (evt) => {
      if (evt.lengthComputable) progression.value = Math.round((evt.loaded / evt.total) * 100);
    });
    xhr.addEventListener('load', () => {
      if (xhr.status >= 200 && xhr.status < 400) {
        for (const statut of liste.querySelectorAll('[data-depot-statut]')) statut.textContent = 'Reçu';
        progression.value = 100;
        location.assign(xhr.responseURL || '/depot-fileserver');
        return;
      }
      echec(`Dépôt refusé (HTTP ${xhr.status}).`);
    });
    xhr.addEventListener('error', () => echec('Dépôt interrompu : le serveur n’a pas répondu.'));
    xhr.send(donnees);
  });

  function echec(texte) {
    envoyer.disabled = false;
    progression.hidden = true;
    if (!message) return;
    message.hidden = false;
    message.textContent = texte;
    for (const statut of liste.querySelectorAll('[data-depot-statut]')) statut.textContent = 'Échec';
  }

  rendre();
}
