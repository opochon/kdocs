// K-GED — composition SharePoint fine des écrans de listes (v2-listes).
//
// Trois comportements, tous déclaratifs (aucun écran ne code sa mécanique) :
//   1. choix des colonnes affichées, mémorisé PAR UTILISATEUR dans localStorage (try/catch : un
//      stockage indisponible ne casse jamais l'écran) ;
//   2. sélection de lignes : la barre d'actions de la page n'apparaît qu'avec une sélection et ses
//      liens visent le premier document choisi ;
//   3. volet de détails : le clic sur une ligne remplit le volet (propriétés + liens) sans recharger.
//
// Aucun style en dur, aucune couleur : le module ne fait que poser `hidden`, `aria-selected` et des
// attributs `href`. Il ne s'active que sur les écrans qui portent ses attributs.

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
  if (dossier) dossier.textContent = valeur('dossier') || 'Racine du fonds';
  const complet = volet.querySelector('[data-details-chemin-complet]');
  if (complet) complet.textContent = valeur('chemin') || '—';
  const id = ligne.getAttribute('data-id') || '';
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
  const valeur = (c) => c.value || c.getAttribute('data-id') || '';

  const maj = () => {
    const choisis = cases().filter((c) => c.checked);
    if (barre) barre.hidden = choisis.length === 0;
    if (nombre) {
      nombre.textContent = choisis.length === 0 ? ''
        : `${choisis.length} document${choisis.length > 1 ? 's' : ''} sélectionné${choisis.length > 1 ? 's' : ''}`;
    }
    const premier = choisis[0];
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
    for (const ligne of zone.querySelectorAll('[data-selection-ligne]')) {
      const c = ligne.querySelector('[data-selection-case]');
      ligne.setAttribute('aria-selected', c?.checked ? 'true' : 'false');
    }
  };

  zone.addEventListener('change', (e) => {
    if (!(e.target instanceof HTMLElement)) return;
    if (e.target.matches('[data-selection-case]')) maj();
    // La case « toute la page » est pilotée par ged.js : on répercute son état au tour suivant.
    if (e.target.matches('[data-selection-tout]')) setTimeout(maj, 0);
  });

  const volet = document.querySelector('[data-volet-details]');
  for (const ligne of zone.querySelectorAll('[data-selection-ligne]')) {
    ligne.addEventListener('click', (e) => {
      if (!(e.target instanceof Element)) return;
      // Un geste propre (lien, case, menu, champ) garde son comportement natif.
      if (e.target.closest('a, button, input, select, textarea, label, .dropdown-menu')) return;
      if (ligne.hasAttribute('data-ligne-navigue')) {
        const lien = ligne.querySelector('[data-lien-principal]');
        if (lien instanceof HTMLAnchorElement) window.location.href = lien.href;
        return;
      }
      const c = ligne.querySelector('[data-selection-case]');
      if (c) {
        c.checked = !c.checked;
        maj();
      }
      if (volet) afficherDetails(volet, ligne);
    });
  }

  // Une ligne déjà sélectionnée par le serveur (première de la page) ouvre son volet sans clic.
  const deja = zone.querySelector('[data-selection-case]:checked');
  if (deja && volet) {
    const ligne = deja.closest('[data-selection-ligne]');
    if (ligne) afficherDetails(volet, ligne);
  }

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
  const cible = document.querySelector(hash);
  const bloc = cible?.closest('[data-onglets]');
  if (!cible || !bloc) return;
  const onglet = [...bloc.querySelectorAll('[role="tab"]')]
    .find((o) => o.getAttribute('aria-controls') === cible.id);
  if (onglet instanceof HTMLElement) onglet.click();
  cible.scrollIntoView({ block: 'nearest' });
}
activerOngletDepuisHash();
window.addEventListener('hashchange', activerOngletDepuisHash);
