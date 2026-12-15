/**
 * Dépôt GLOBAL de fichiers (lot v3-depot-partout) — modèle OneDrive / SharePoint.
 *
 * Une seule couche, chargée par layout.twig sur TOUS les écrans authentifiés :
 *   - glisser un fichier au-dessus de la fenêtre ouvre un voile qui nomme la destination :
 *       · Documents, dans un dossier  → le fichier va DANS ce dossier (route existante POST /deposer,
 *         destination=dossier) ;
 *       · fiche d'un document         → nouvelle version de CE document (route existante
 *         POST /documents/{id}/versions), après confirmation ;
 *       · tout autre écran            → file d'ingestion « À classer » (destination=ingestion) ;
 *   - bouton « + Nouveau » de l'en-tête commun : charger des fichiers ou un dossier (webkitdirectory) ;
 *   - panneau d'envois en bas à droite, conservé entre les écrans par sessionStorage (try/catch) ;
 *   - doublon (empreinte déjà connue) : choix explicite Nouvelle version / Garder les deux / Ignorer,
 *     jamais d'écrasement silencieux.
 *
 * Aucune nouvelle voie d'écriture : le serveur revalide permission, ACL du dossier et destination.
 * Les zones de dépôt locales existantes (Documents, Dépôt fichier) ne sont PAS capturées : la couche
 * s'efface devant elles, et Documents lui délègue son envoi via `window.GedDepot.deposer`.
 */

const $ = (sel) => document.querySelector(sel);
const CLE_STOCKAGE = 'ged-depot-envois';
const MAX_ENVOIS = 20;
/** Durée pendant laquelle un envoi terminé reste affiché d'un écran à l'autre. */
const DUREE_SUIVI_MS = 3 * 60 * 1000;

const voile = $('[data-depot-voile]');
const voileDestination = $('[data-depot-voile-destination]');
const voileDetail = $('[data-depot-voile-detail]');
const panneau = $('[data-depot-panneau]');
const panneauListe = $('[data-depot-liste]');
const panneauEtat = $('[data-depot-panneau-etat]');
const champFichiers = $('[data-depot-champ]');
const champDossier = $('[data-depot-champ-dossier]');
const boiteVersion = $('[data-depot-confirmation]');
const boiteDoublon = $('[data-depot-doublon]');
const boiteHomonyme = $('[data-depot-homonyme]');

/** État local : jeton CSRF à usage unique, contexte de l'écran, envois affichés. */
let csrf = '';
let contexteMemoire = null;   // { cle, valeur, expire }
let panneauFerme = false;
let enCours = 0;
/** @type {Array<{id:string, nom:string, statut:string, detail:string, lien:string, progression:number, quand:number}>} */
let envois = [];

/* ------------------------------------------------------------------ stockage de session */

function chargerEnvois() {
  try {
    const brut = sessionStorage.getItem(CLE_STOCKAGE);
    if (!brut) return [];
    const lus = JSON.parse(brut);
    if (!Array.isArray(lus)) return [];
    // Un envoi terminé ne suit l'utilisateur que quelques minutes d'écran en écran : au-delà, il est
    // purgé (le bilan reste dans À traiter / les journaux). Sans cela le panneau revenait sur chaque page.
    const limite = Date.now() - DUREE_SUIVI_MS;
    return lus.filter((e) => e && typeof e === 'object' && typeof e.id === 'string'
      && (e.statut === 'en_cours' || e.statut === 'attente' || (typeof e.quand === 'number' && e.quand >= limite))).map((e) => {
      // Un envoi encore « en cours » a été interrompu par une navigation : on le NOMME, on ne le cache pas.
      if (e.statut === 'en_cours' || e.statut === 'attente') {
        return { ...e, statut: 'interrompu', detail: 'Envoi interrompu par la navigation' };
      }
      return e;
    });
  } catch {
    return [];   // stockage refusé ou contenu illisible : le panneau repart vide, jamais une erreur
  }
}

function sauverEnvois() {
  try {
    sessionStorage.setItem(CLE_STOCKAGE, JSON.stringify(envois.slice(-MAX_ENVOIS)));
  } catch { /* navigation privée ou quota : le panneau vit pour cette page seulement */ }
}

/* ------------------------------------------------------------------ panneau d'envois */

const LIBELLES = {
  attente: 'En attente', en_cours: 'En cours…', recu: 'Reçu', doublon: 'Doublon',
  homonyme: 'Homonyme',
  erreur: 'Échec', refuse: 'Refusé', ignore: 'Ignoré', interrompu: 'Interrompu',
};

function rendrePanneau() {
  if (!panneau || !panneauListe) return;
  panneauListe.replaceChildren();
  const recents = envois.slice(-MAX_ENVOIS);
  if (recents.length === 0) {
    panneau.hidden = true;
    return;
  }
  for (const envoi of recents) {
    const li = document.createElement('li');
    li.className = 'depot-envoi';
    li.dataset.statut = envoi.statut;
    li.dataset.testid = 'depot-envoi';

    const nom = document.createElement('span');
    nom.className = 'depot-envoi-nom';
    nom.textContent = envoi.nom;
    nom.title = envoi.nom;

    const statut = document.createElement('span');
    statut.className = 'depot-envoi-statut';
    statut.textContent = LIBELLES[envoi.statut] || envoi.statut;

    const detail = document.createElement('span');
    detail.className = 'depot-envoi-detail';
    detail.textContent = envoi.detail || '';

    li.append(nom, statut, detail);

    if (typeof envoi.progression === 'number' && envoi.statut === 'en_cours') {
      const barre = document.createElement('progress');
      barre.max = 100;
      barre.value = Math.max(0, Math.min(100, Math.round(envoi.progression)));
      barre.dataset.testid = 'depot-envoi-progression';
      li.append(barre);
    }
    if (typeof envoi.lien === 'string' && envoi.lien.startsWith('/')) {
      const lien = document.createElement('a');
      lien.href = envoi.lien;
      lien.className = 'depot-envoi-lien';
      lien.textContent = 'Ouvrir le document';
      lien.dataset.testid = 'depot-envoi-lien';
      li.append(lien);
    }
    panneauListe.append(li);
  }
  if (panneauEtat) {
    const actifs = envois.filter((e) => e.statut === 'en_cours').length;
    panneauEtat.textContent = actifs > 0 ? `${actifs} en cours` : `${recents.length} envoi${recents.length > 1 ? 's' : ''}`;
  }
  panneau.hidden = panneauFerme;
}

function nouvelEnvoi(nom) {
  const envoi = {
    id: `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`,
    nom, statut: 'attente', detail: 'Prêt à envoyer', lien: '', progression: 0, quand: Date.now(),
  };
  envois.push(envoi);
  panneauFerme = false;
  enCours += 1;
  rendrePanneau();
  sauverEnvois();

  return envoi;
}

function majEnvoi(envoi, changement) {
  Object.assign(envoi, changement);
  if (envoi.statut !== 'en_cours') enCours = Math.max(0, enCours - 1);
  rendrePanneau();
  sauverEnvois();
}

/* ------------------------------------------------------------------ jeton CSRF (usage unique) */

async function jeton() {
  if (csrf !== '') return csrf;
  const reponse = await fetch('/explorateur/jeton', {
    credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store',
  });
  if (!reponse.ok) throw new Error('jeton de sécurité indisponible');
  const donnees = await reponse.json();
  if (!donnees || typeof donnees.csrf !== 'string' || donnees.csrf === '') {
    throw new Error('jeton de sécurité absent');
  }
  csrf = donnees.csrf;
  return csrf;
}

/** Le jeton est consommé par CHAQUE mutation : on en redemande un avant l'envoi suivant. */
function oublierJeton() {
  csrf = '';
}

/* ------------------------------------------------------------------ contexte de l'écran */

function contexteDetecte() {
  const source = new URL(location.href).searchParams.get('source') || '';
  const fiche = document.querySelector('[data-document-id]:not([data-document-id=""])');
  if (fiche) {
    return { document: String(fiche.dataset.documentId || ''), dossier: '', source };
  }
  const documents = document.querySelector('[data-documents]');
  if (documents) {
    const dossier = String(documents.dataset.dossier || '');
    return { document: '', dossier, source };
  }
  return { document: '', dossier: '', source };
}

async function demanderContexte(forcage) {
  const sourceUrl = new URL(location.href).searchParams.get('source') || '';
  const detecte = forcage && (typeof forcage.dossier === 'string' || forcage.document)
    ? {
      dossier: typeof forcage.dossier === 'string' ? forcage.dossier : '',
      document: String(forcage.document || ''),
      source: String(forcage.source ?? sourceUrl),
    }
    : contexteDetecte();
  const cle = JSON.stringify(detecte);
  if (contexteMemoire && contexteMemoire.cle === cle && contexteMemoire.expire > Date.now()) {
    return contexteMemoire.valeur;
  }
  const parametres = new URLSearchParams();
  if (detecte.dossier) parametres.set('dossier', detecte.dossier);
  if (detecte.document) parametres.set('document', detecte.document);
  if (detecte.source && Number(detecte.source) > 1) parametres.set('source', detecte.source);
  try {
    const reponse = await fetch('/depot/contexte?' + parametres.toString(), {
      credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store',
    });
    const donnees = await reponse.json();
    if (!reponse.ok || !donnees || typeof donnees.type !== 'string') {
      throw new Error((donnees && donnees.cause) || `contexte indisponible (HTTP ${reponse.status})`);
    }
    contexteMemoire = { cle, valeur: donnees, expire: Date.now() + 5000 };
    return donnees;
  } catch (erreur) {
    return {
      type: 'ingestion', dossier: '', document: null, autorise: false,
      libelle: 'Dépôt indisponible', cause: erreur instanceof Error ? erreur.message : 'contexte indisponible',
    };
  }
}

/* ------------------------------------------------------------------ voile */

function aDesFichiers(evenement) {
  return Boolean(evenement.dataTransfer)
    && [...(evenement.dataTransfer.types || [])].includes('Files');
}

/** Une zone de dépôt LOCALE garde la main : la couche globale ne la capture jamais. */
function zoneLocale(evenement) {
  return Boolean(evenement.target && evenement.target.closest
    && evenement.target.closest('[data-depot-zone], [data-depot-local]'));
}

function montrerVoile(contexte, chargement) {
  if (!voile) return;
  voile.hidden = false;
  if (chargement) {
    if (voileDestination) voileDestination.textContent = 'Calcul de la destination…';
    if (voileDetail) voileDetail.textContent = 'Déposez pour envoyer';
    voile.removeAttribute('data-refus');
    return;
  }
  const autorise = Boolean(contexte && contexte.autorise);
  if (voileDestination) {
    voileDestination.textContent = autorise
      ? contexte.libelle
      : 'Dépôt non autorisé ici';
  }
  if (voileDetail) {
    voileDetail.textContent = autorise
      ? 'Déposez pour envoyer'
      : (contexte.cause || 'vos droits ne couvrent pas cette destination');
  }
  if (autorise) voile.removeAttribute('data-refus'); else voile.setAttribute('data-refus', '');
}

function cacherVoile() {
  if (voile) voile.hidden = true;
}

/* ------------------------------------------------------------------ boîtes de dialogue */

function confirmerVersion(fichiers, document) {
  return new Promise((resolve) => {
    if (!boiteVersion) { resolve(false); return; }
    const nom = fichiers.length === 1 ? fichiers[0].name : `${fichiers.length} fichiers`;
    const champFichier = boiteVersion.querySelector('[data-depot-confirmation-fichier]');
    const champTitre = boiteVersion.querySelector('[data-depot-confirmation-titre-doc]');
    if (champFichier) champFichier.textContent = nom;
    if (champTitre) champTitre.textContent = document.titre;
    boiteVersion.returnValue = 'non';
    const fin = () => {
      boiteVersion.removeEventListener('close', fin);
      resolve(boiteVersion.returnValue === 'oui');
    };
    boiteVersion.addEventListener('close', fin);
    boiteVersion.showModal();
  });
}

function demanderDoublon(fichier, resultat) {
  return new Promise((resolve) => {
    if (!boiteDoublon) { resolve('ignorer'); return; }
    const texte = boiteDoublon.querySelector('[data-depot-doublon-texte]');
    const titre = resultat && resultat.document && resultat.document.titre;
    const original = (resultat && resultat.document) || {};
    const lieu = String(original.dossier || '').split('/').filter(Boolean).join(' › ') || 'Documents';
    if (texte) {
      texte.textContent = !titre
        ? `« ${fichier.name} » est déjà en cours de traitement dans la GED. Rien n’est écrasé.`
        : (original.meme_dossier
          ? `« ${fichier.name} » est déjà dans ce dossier, sous le nom « ${titre} ». Rien n’est écrasé.`
          : `Le même fichier existe déjà dans « ${lieu} », sous le nom « ${titre} ». Vous pouvez l’ouvrir là-bas ou l’ajouter aussi ici.`);
    }
    const boutonGarder = boiteDoublon.querySelector('[data-depot-doublon-choix="garder"]');
    if (boutonGarder) boutonGarder.textContent = original.meme_dossier || !titre ? 'Garder les deux' : 'Ajouter aussi ici';
    const boutonOuvrir = boiteDoublon.querySelector('[data-depot-doublon-choix="ouvrir"]');
    if (boutonOuvrir) boutonOuvrir.disabled = !(resultat && resultat.document && resultat.document.id);
    const boutons = [...boiteDoublon.querySelectorAll('[data-depot-doublon-choix]')];
    let resolu = false;
    const terminer = (choix) => {
      if (resolu) return;
      resolu = true;
      for (const bouton of boutons) bouton.removeEventListener('click', surClic);
      boiteDoublon.removeEventListener('close', surFermeture);
      resolve(choix);
    };
    const surClic = (evenement) => {
      const choix = evenement.currentTarget.getAttribute('data-depot-doublon-choix') || 'ignorer';
      boiteDoublon.close();
      terminer(choix);
    };
    // Échap ou fermeture par le navigateur : la pièce est IGNORÉE (aucun écrasement, aucun blocage).
    const surFermeture = () => terminer('ignorer');
    for (const bouton of boutons) bouton.addEventListener('click', surClic);
    boiteDoublon.addEventListener('close', surFermeture);
    boiteDoublon.showModal();
  });
}

/**
 * Même nom, contenu différent dans le dossier visé (cas de l'Excel retravaillé et redéposé).
 * Aucun fichier n'est écrasé : Nouvelle version (historique conservé), Garder les deux, ou Annuler.
 */
function demanderHomonyme(fichier, resultat) {
  return new Promise((resolve) => {
    if (!boiteHomonyme) { resolve('annuler'); return; }
    const texte = boiteHomonyme.querySelector('[data-depot-homonyme-texte]');
    const original = (resultat && resultat.document) || {};
    const titre = String(original.titre || fichier.name);
    if (texte) {
      texte.textContent = `Un fichier « ${fichier.name} » existe déjà dans ce dossier sous le nom « ${titre} », `
        + 'mais son contenu a changé. En faire une nouvelle version conserve l’ancienne ; « Garder les deux » '
        + 'crée un second document.';
    }
    const boutons = [...boiteHomonyme.querySelectorAll('[data-depot-homonyme-choix]')];
    let resolu = false;
    const terminer = (choix) => {
      if (resolu) return;
      resolu = true;
      for (const bouton of boutons) bouton.removeEventListener('click', surClic);
      boiteHomonyme.removeEventListener('close', surFermeture);
      resolve(choix);
    };
    const surClic = (evenement) => {
      const choix = evenement.currentTarget.getAttribute('data-depot-homonyme-choix') || 'annuler';
      boiteHomonyme.close();
      terminer(choix);
    };
    const surFermeture = () => terminer('annuler');
    for (const bouton of boutons) bouton.addEventListener('click', surClic);
    boiteHomonyme.addEventListener('close', surFermeture);
    boiteHomonyme.showModal();
  });
}

/* ------------------------------------------------------------------ transport HTTP */

async function posterJson(url, donnees, progression) {
  const jetonCourant = await jeton();
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open('POST', url);
    xhr.setRequestHeader('X-CSRF-Token', jetonCourant);
    xhr.setRequestHeader('X-Ged-Reponse', 'json');
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.upload.addEventListener('progress', (evenement) => {
      if (evenement.lengthComputable && progression) progression((evenement.loaded / evenement.total) * 100);
    });
    xhr.addEventListener('load', () => {
      let corps = null;
      try { corps = JSON.parse(xhr.responseText); } catch { corps = null; }
      if (xhr.status >= 200 && xhr.status < 300 && corps) { resolve(corps); return; }
      const cause = corps && corps.cause ? corps.cause : `dépôt refusé (HTTP ${xhr.status})`;
      reject(new Error(cause));
    });
    xhr.addEventListener('error', () => reject(new Error('dépôt interrompu : le serveur n’a pas répondu')));
    xhr.addEventListener('abort', () => reject(new Error('dépôt annulé')));
    xhr.send(donnees);
  });
}

async function posterVersion(documentId, fichier, progression) {
  const jetonCourant = await jeton();
  return new Promise((resolve, reject) => {
    const donnees = new FormData();
    donnees.append('fichier', fichier, fichier.name);
    const xhr = new XMLHttpRequest();
    xhr.open('POST', `/documents/${documentId}/versions`);
    xhr.setRequestHeader('X-CSRF-Token', jetonCourant);
    xhr.upload.addEventListener('progress', (evenement) => {
      if (evenement.lengthComputable && progression) progression((evenement.loaded / evenement.total) * 100);
    });
    xhr.addEventListener('load', () => {
      const url = new URL(xhr.responseURL || `/documents/${documentId}`, location.origin);
      const succes = url.searchParams.get('version_succes');
      const erreur = url.searchParams.get('version_erreur');
      if (xhr.status >= 200 && xhr.status < 400 && succes) {
        resolve({ version: Number(succes), document: Number(documentId) });
        return;
      }
      reject(new Error(erreur || `la nouvelle version n’a pas été enregistrée (HTTP ${xhr.status})`));
    });
    xhr.addEventListener('error', () => reject(new Error('dépôt interrompu : le serveur n’a pas répondu')));
    xhr.send(donnees);
  });
}

/* ------------------------------------------------------------------ envois */

function nomAvecArborescence(fichier) {
  // webkitdirectory : le chemin relatif est porté par le fichier, le serveur recrée les sous-dossiers.
  return fichier.webkitRelativePath && fichier.webkitRelativePath !== '' ? fichier.webkitRelativePath : fichier.name;
}

async function envoyerDansFile(fichier, contexte, envoi, doublon = 'refuser') {
  envoi.statut = 'en_cours';
  envoi.detail = 'Envoi…';
  envoi.progression = 0;
  rendrePanneau();
  const donnees = new FormData();
  donnees.append('fichiers[]', fichier, fichier.name);
  // Chemin relatif SÉPARÉ : le nom multipart peut être réduit au basename par le navigateur.
  donnees.append('chemins[]', nomAvecArborescence(fichier));
  donnees.append('destination', contexte.type === 'dossier' ? 'dossier' : 'ingestion');
  donnees.append('dossier', contexte.dossier || '');
  donnees.append('doublon', doublon);
  if (Number(contexte.source_id) > 1) donnees.append('source', String(contexte.source_id));
  try {
    const reponse = await posterJson('/deposer', donnees, (pourcent) => {
      envoi.progression = pourcent;
      envoi.detail = `Envoi… ${Math.round(pourcent)} %`;
      rendrePanneau();
    });
    oublierJeton();
    // Bilan consultable dès la fin de l'envoi (le panneau de droite de la maquette).
    // Le bilan sert aux LOTS. Un fichier seul a deja son resultat dans « Envois » (et sa boite de choix s'il est connu).
    const seulDoublon = reponse.bilan && Number(reponse.bilan.recus) <= 1; // un fichier seul : la file « Envois » suffit
    if (reponse.import_id && reponse.bilan && !seulDoublon) afficherBilanImport(reponse.import_id, reponse.bilan, contexte);
    const resultat = (reponse.resultats && reponse.resultats[0]) || {};
    if (resultat.statut === 'doublon') {
      envoi.statut = 'doublon';
      envoi.detail = resultat.document && resultat.document.titre
        ? `Déjà dans la GED : « ${resultat.document.titre} »`
        : 'Déjà en cours de traitement dans la GED';
      rendrePanneau();
      const choix = await demanderDoublon(fichier, resultat);
      // Contenu IDENTIQUE : une nouvelle version ne changerait rien. On ouvre l'original (rien n'est importé).
      if (choix === 'ouvrir' && resultat.document && resultat.document.id) {
        majEnvoi(envoi, { statut: 'ignore', detail: 'Déjà dans la GED : ouverture de l’original', progression: 100 });
        window.location.assign(`/documents/${Number(resultat.document.id)}`);
        return;
      }
      if (choix === 'garder') {
        await envoyerDansFile(fichier, contexte, envoi, 'garder');
        return;
      }
      majEnvoi(envoi, { statut: 'ignore', detail: 'Ignoré : le document existant est conservé', progression: 100 });
      return;
    }
    if (resultat.statut === 'homonyme') {
      envoi.statut = 'homonyme';
      envoi.detail = resultat.document && resultat.document.titre
        ? `Même nom qu’un document existant : « ${resultat.document.titre} »`
        : 'Un fichier de ce nom existe déjà dans ce dossier';
      rendrePanneau();
      const choix = await demanderHomonyme(fichier, resultat);
      if (choix === 'version' && resultat.document && resultat.document.id) {
        // Le flux de version existant archive l'ancien contenu et écrit l'auteur : rien n'est écrasé.
        await envoyerVersion(fichier, resultat.document, envoi);
        return;
      }
      if (choix === 'garder') {
        // Second document, nom suffixé par le Socle : l'ancien reste intact.
        await envoyerDansFile(fichier, contexte, envoi, 'garder');
        return;
      }
      majEnvoi(envoi, { statut: 'ignore', detail: 'Annulé : le document existant est conservé', progression: 100 });
      return;
    }
    if (resultat.statut === 'recu') {
      if (resultat.document && resultat.document.id) {
        majEnvoi(envoi, {
          statut: 'recu', progression: 100,
          detail: resultat.dossier ? `Déposé dans « ${resultat.dossier} »` : 'Ajouté à la file « À classer »',
          lien: `/documents/${resultat.document.id}`,
        });
      } else {
        majEnvoi(envoi, {
          statut: 'recu', progression: 100,
          detail: 'Ajouté à la file « À classer » — lecture en cours',
        });
      }
      return;
    }
    majEnvoi(envoi, {
      statut: 'erreur', progression: 100,
      detail: resultat.erreur || 'le fichier n’a pas pu être déposé',
    });
  } catch (erreur) {
    oublierJeton();
    majEnvoi(envoi, {
      statut: 'refuse', progression: 100,
      detail: erreur instanceof Error ? erreur.message : 'dépôt refusé',
    });
  }
}

async function envoyerVersion(fichier, document, envoi) {
  envoi.statut = 'en_cours';
  envoi.detail = 'Envoi de la nouvelle version…';
  envoi.progression = 0;
  rendrePanneau();
  try {
    const resultat = await posterVersion(document.id, fichier, (pourcent) => {
      envoi.progression = pourcent;
      envoi.detail = `Envoi… ${Math.round(pourcent)} %`;
      rendrePanneau();
    });
    oublierJeton();
    majEnvoi(envoi, {
      statut: 'recu', progression: 100,
      detail: `Nouvelle version v${resultat.version} de « ${document.titre} »`,
      lien: `/documents/${document.id}`,
    });
  } catch (erreur) {
    oublierJeton();
    majEnvoi(envoi, {
      statut: 'refuse', progression: 100,
      detail: erreur instanceof Error ? erreur.message : 'version refusée',
    });
  }
}

/** Construit un nœud avec ses attributs et ses enfants (jamais de HTML concaténé). */
function noeud(balise, attributs = {}, enfants = []) {
  const el = document.createElement(balise);
  for (const [cle, valeur] of Object.entries(attributs)) {
    if (cle === 'text') el.textContent = String(valeur);
    else if (cle === 'class') el.className = String(valeur);
    else if (cle === 'dataset') Object.assign(el.dataset, valeur);
    else if (valeur !== null && valeur !== undefined) el.setAttribute(cle, String(valeur));
  }
  for (const enfant of enfants) el.append(enfant);
  return el;
}

/**
 * Panneau « Import terminé » (mission v5-traiter-import) : N reçus, N classés, N à vérifier,
 * N doublons ; accès direct à la file filtrée, doublons avec « Voir l’original / Importer quand
 * même / Ignorer », classés avec leur dossier. Le bilan complet reste dans Mes imports.
 */
function afficherBilanImport(importId, bilan, contexte) {
  if (!importId || !bilan) return;
  document.querySelectorAll('.depot-bilan').forEach((n) => n.remove());
  const csrf = document.querySelector('input[name="csrf"]')?.value || '';
  const lignes = Array.isArray(bilan.lignes) ? bilan.lignes : [];
  const aVerifier = lignes.filter((l) => l.genre === 'a_verifier');
  const doublons = lignes.filter((l) => l.genre === 'doublon');
  const classes = lignes.filter((l) => l.genre === 'classe');

  const kpi = (n, libelle, genre) => noeud('div', { class: `kpi ${genre}` }, [
    noeud('div', { class: 'valeur', text: n }), noeud('div', { class: 'libelle', text: libelle }),
  ]);
  const fermer = noeud('button', { class: 'k-btn', type: 'button',
    'data-testid': 'bilan-import-fermer', 'aria-label': 'Fermer le bilan', text: '✕' });
  fermer.addEventListener('click', () => aside.remove());

  const aside = noeud('aside', { class: 'bilan-import depot-bilan', 'data-testid': 'bilan-import',
    'aria-label': 'Bilan de l’import' }, [
    noeud('div', { class: 'bilan-import-tete' }, [
      noeud('div', {}, [
        noeud('h2', { text: 'Import terminé' }),
        noeud('p', { class: 'kg-c-var-kg-text-2', text: `${bilan.contexte || contexte?.libelle || 'Dépôt'} · ${bilan.recu_le || ''} · ${bilan.recus} fichier${bilan.recus > 1 ? 's' : ''}` }),
      ]),
      fermer,
    ]),
    noeud('div', { class: 'bilan-import-kpi', 'data-testid': 'bilan-import-compteurs' }, [
      kpi(bilan.recus, 'reçus', 'neutre'), kpi(bilan.classes, 'classés', 'ok'),
      kpi(bilan.a_verifier, 'à vérifier', 'warn'), kpi(bilan.doublons, 'doublon' + (bilan.doublons > 1 ? 's' : ''), 'doublon'),
    ]),
  ]);

  const sectionVerif = noeud('section', { class: 'bilan-import-section' }, [
    noeud('div', { class: 'kg-d-flex kg-items-center kg-gap-8px' }, [
      noeud('h3', { text: `À vérifier (${aVerifier.length})` }),
      aVerifier.length > 0 ? noeud('a', { class: 'k-btn k-pri kg-ml-auto',
        href: `/a-traiter?import=${importId}`, 'data-testid': 'bilan-verifier-tout', text: `Vérifier les ${aVerifier.length}` }) : '',
    ]),
  ]);
  if (aVerifier.length === 0) sectionVerif.append(noeud('p', { class: 'kg-c-var-kg-text-2', text: 'Aucune pièce à vérifier dans cet import.' }));
  for (const ligne of aVerifier) {
    sectionVerif.append(noeud('a', { class: 'bilan-ligne-item', href: `/a-traiter?import=${importId}&doc=${ligne.document?.id || 0}`,
      'data-testid': `bilan-a-verifier-${ligne.index}` }, [
      noeud('span', { class: 'bilan-vignette', 'aria-hidden': 'true', text: '▤' }),
      noeud('span', { class: 'min-w-0' }, [
        noeud('strong', { text: ligne.nom }), noeud('span', { class: 'cause', text: ligne.detail }),
      ]),
      noeud('span', { 'aria-hidden': 'true', text: '›' }),
    ]));
  }
  aside.append(sectionVerif);

  if (doublons.length > 0) {
    const sectionDoublon = noeud('section', { class: 'bilan-import-section' }, [noeud('h3', { text: `Doublon${doublons.length > 1 ? 's' : ''} (${doublons.length})` })]);
    for (const ligne of doublons) {
      const actions = noeud('div', { class: 'actions' });
      if (ligne.document?.id) {
        actions.append(noeud('a', { class: 'k-btn', href: `/documents/${ligne.document.id}`,
          'data-testid': `bilan-doublon-voir-${ligne.index}`, text: 'Voir l’original' }));
      }
      const formulaire = noeud('form', { method: 'post', action: `/imports/${importId}/doublon`, class: 'm-0' });
      if (csrf) formulaire.append(noeud('input', { type: 'hidden', name: 'csrf', value: csrf }));
      formulaire.append(noeud('input', { type: 'hidden', name: 'ligne', value: ligne.index }));
      formulaire.append(noeud('button', { class: 'k-btn', type: 'submit', name: 'action', value: 'importer',
        'data-testid': `bilan-doublon-importer-${ligne.index}`, text: 'Importer quand même' }));
      formulaire.append(noeud('button', { class: 'k-btn', type: 'submit', name: 'action', value: 'ignorer',
        'data-testid': `bilan-doublon-ignorer-${ligne.index}`, text: 'Ignorer' }));
      actions.append(formulaire);
      sectionDoublon.append(noeud('div', { class: 'bilan-doublon', 'data-testid': `bilan-doublon-${ligne.index}` }, [
        noeud('p', { text: `${ligne.nom} est identique à ${ligne.document?.titre || 'une pièce déjà classée'}.` }),
        actions,
      ]));
    }
    aside.append(sectionDoublon);
  }

  const details = noeud('details', { class: 'bilan-import-section' }, [
    noeud('summary', {}, [noeud('h3', { class: 'bilan-import-titre-repli', text: `Classés (${classes.length})` })]),
    noeud('ul', { class: 'bilan-classes' }, classes.length === 0
      ? [noeud('li', { class: 'kg-c-var-kg-text-2', text: 'Aucune pièce classée dans cet import.' })]
      : classes.map((ligne) => noeud('li', { 'data-testid': `bilan-classe-${ligne.index}` }, [
        noeud('span', { class: 'ok', 'aria-hidden': 'true', text: '✓' }),
        noeud('span', { class: 'nom', text: ligne.nom }),
        ligne.document?.id ? noeud('a', { href: `/documents/${ligne.document.id}`, text: ligne.dossier_lisible }) : '',
      ]))),
  ]);
  details.open = true;
  aside.append(details);
  aside.append(noeud('p', { class: 'bilan-import-pied' }, [
    noeud('a', { href: `/imports?import=${importId}`, 'data-testid': 'bilan-import-lien', text: 'Ce bilan reste disponible dans Accueil › Mes imports.' }),
  ]));
  document.body.append(aside);
}

/**
 * Envoie un LOT en une seule requête : un seul bilan, donc des compteurs justes (N reçus, N classés,
 * N à vérifier, N doublons). La file d'ingestion reçoit les fichiers ensemble ; le serveur crée UN
 * import et rend son bilan vivant.
 */
async function envoyerLot(liste, contexte) {
  const envoi = nouvelEnvoi(`${liste.length} fichiers`);
  envoi.statut = 'en_cours';
  envoi.detail = `Envoi de ${liste.length} fichiers…`;
  envoi.progression = 0;
  rendrePanneau();
  const donnees = new FormData();
  for (const fichier of liste) {
    donnees.append('fichiers[]', fichier, fichier.name);
    donnees.append('chemins[]', nomAvecArborescence(fichier));
  }
  donnees.append('destination', contexte.type === 'dossier' ? 'dossier' : 'ingestion');
  donnees.append('dossier', contexte.dossier || '');
  donnees.append('doublon', 'refuser');
  if (Number(contexte.source_id) > 1) donnees.append('source', String(contexte.source_id));
  donnees.append('contexte', contexte.libelle || 'Dépôt');
  try {
    const reponse = await posterJson('/deposer', donnees, (pourcent) => {
      envoi.progression = pourcent;
      envoi.detail = `Envoi… ${Math.round(pourcent)} %`;
      rendrePanneau();
    });
    oublierJeton();
    const resultats = Array.isArray(reponse.resultats) ? reponse.resultats : [];
    const recus = resultats.filter((r) => r.statut === 'recu').length;
    const doublons = resultats.filter((r) => r.statut === 'doublon').length;
    const erreurs = resultats.filter((r) => r.statut === 'erreur').length;
    majEnvoi(envoi, {
      statut: recus > 0 ? 'recu' : (doublons > 0 ? 'doublon' : 'erreur'), progression: 100,
      detail: `${recus} reçu(s)${doublons ? ` · ${doublons} doublon(s)` : ''}${erreurs ? ` · ${erreurs} en erreur` : ''}`,
    });
    afficherBilanImport(reponse.import_id, reponse.bilan, contexte);
  } catch (erreur) {
    oublierJeton();
    majEnvoi(envoi, { statut: 'refuse', progression: 100, detail: erreur instanceof Error ? erreur.message : 'dépôt refusé' });
  }
}

async function traiter(fichiers, forcage) {
  const liste = [...(fichiers || [])].filter((f) => f && f.size > 0);
  if (liste.length === 0) return;
  const contexte = await demanderContexte(forcage);
  if (!contexte.autorise) {
    const envoi = nouvelEnvoi(liste.length === 1 ? liste[0].name : `${liste.length} fichiers`);
    majEnvoi(envoi, {
      statut: 'refuse', progression: 100,
      detail: contexte.cause || 'dépôt non autorisé ici',
    });
    return;
  }

  if (contexte.type === 'version' && contexte.document) {
    const confirme = await confirmerVersion(liste, contexte.document);
    if (!confirme) return;
    for (const fichier of liste) {
      const envoi = nouvelEnvoi(fichier.name);
      await envoyerVersion(fichier, contexte.document, envoi);
    }
    return;
  }

  // Un glisser-déposer de plusieurs fichiers = UN import et UN bilan (compteurs justes).
  if (liste.length > 1) {
    await envoyerLot(liste, contexte);
    return;
  }
  for (const fichier of liste) {
    const envoi = nouvelEnvoi(nomAvecArborescence(fichier));
    await envoyerDansFile(fichier, contexte, envoi);
  }
}

/* ------------------------------------------------------------------ boutons et entrées */

function choisirFichiers() {
  if (champFichiers) champFichiers.click();
}

function choisirDossier() {
  if (champDossier) champDossier.click();
}

function brancher() {
  // Le voile se ferme a TOUT lacher (phase de capture : meme si un ecran arrete la propagation) et a toute fin de glisser.
  document.addEventListener('drop', cacherVoile, true);
  document.addEventListener('dragend', cacherVoile, true);
  // Voile de glisser-déposer : jamais sur une zone locale qui a son propre comportement.
  document.addEventListener('dragenter', (evenement) => {
    if (!aDesFichiers(evenement) || zoneLocale(evenement)) return;
    evenement.preventDefault();
    montrerVoile(contexteMemoire ? contexteMemoire.valeur : null, true);
    demanderContexte().then((contexte) => { if (voile && !voile.hidden) montrerVoile(contexte, false); });
  });
  document.addEventListener('dragover', (evenement) => {
    if (!aDesFichiers(evenement) || zoneLocale(evenement)) return;
    evenement.preventDefault();
    if (contexteMemoire) montrerVoile(contexteMemoire.valeur, false);
  });
  document.addEventListener('dragleave', (evenement) => {
    if (!evenement.relatedTarget) cacherVoile();
  });
  document.addEventListener('drop', (evenement) => {
    if (!aDesFichiers(evenement) || zoneLocale(evenement)) return;
    evenement.preventDefault();
    cacherVoile();
    traiter([...evenement.dataTransfer.files]).catch(() => {
      // `traiter` nomme déjà les échecs par fichier dans le panneau ; ce garde-fou évite une erreur console.
    });
  });

  if (champFichiers) {
    champFichiers.addEventListener('change', () => {
      const liste = [...champFichiers.files];
      champFichiers.value = '';
      traiter(liste).catch(() => {});
    });
  }
  if (champDossier) {
    champDossier.addEventListener('change', () => {
      const liste = [...champDossier.files];
      champDossier.value = '';
      traiter(liste).catch(() => {});
    });
  }
  for (const bouton of document.querySelectorAll('[data-depot-choisir]')) {
    bouton.addEventListener('click', () => {
      if (bouton.getAttribute('data-depot-choisir') === 'dossier') choisirDossier();
      else choisirFichiers();
    });
  }
  const fermer = $('[data-depot-panneau-fermer]');
  if (fermer) {
    // Fermer = « vu » : les envois terminés sont oubliés pour toute la session (pas seulement cette
    // page). Un envoi encore en cours reste suivi et rouvrira le panneau à l'écran suivant.
    fermer.addEventListener('click', () => {
      envois = envois.filter((e) => e.statut === 'en_cours' || e.statut === 'attente');
      sauverEnvois();
      panneauFerme = true;
      rendrePanneau();
    });
  }
}

/* ------------------------------------------------------------------ API partagée */

envois = chargerEnvois();
brancher();
rendrePanneau();
sauverEnvois();   // les envois interrompus par la navigation sont désormais nommés tels quels

window.GedDepot = {
  /**
   * Point d'entrée pour un écran qui a SON geste de dépôt (Documents) : mêmes destinations, mêmes
   * doublons, même panneau, mais le dossier courant est fourni explicitement (navigation interne).
   * @param {File[]} fichiers
   * @param {{dossier?: string, document?: string|number}} [options]
   */
  deposer(fichiers, options = {}) {
    return traiter(fichiers, options);
  },
  contexte: demanderContexte,
};
