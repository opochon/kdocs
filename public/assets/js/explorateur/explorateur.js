/**
 * Explorateur de documents — point d'entrée du module ES (aucun framework).
 *
 * Assemble l'arbre paresseux, la liste paginée, les facettes, la recherche débouncée et le panneau
 * d'aperçu. Toutes les données viennent des points d'entrée JSON `/explorateur/*` ; l'interface ne lit
 * jamais le fonds et ne recompte jamais un total. Chaque élément actionnable porte un `data-testid`.
 */
import { appelJson } from './api.js';
import { creerArbre } from './arbre.js';
import { creerFacettes } from './facettes.js';
import { creerListe } from './liste.js';
import { creerPanneau } from './apercu-panneau.js';
import { creerRecherche } from './recherche.js';
import { message, texte } from './utils.js';

const racine = document.querySelector('[data-explorateur]');
if (racine) demarrer(racine);

function demarrer(hote) {
  const api = hote.dataset.apiBase || '/explorateur';
  const etat = {
    dossier: '',
    q: '',
    type: null,
    filtres: { emetteur: null, annee: null, statut: null, etiquette: null },
    page: 1,
    taille: Number(hote.dataset.taille || 50),
    tri: 'date_desc',
    mode: 'liste',
  };
  let controleur = null;
  let derniereDonnees = null;
  let panneau = null;

  const q = (selecteur) => hote.querySelector(selecteur);
  const listeRacine = q('[data-explorateur-liste]');
  const compte = q('[data-explorateur-compte]');
  const pageLabel = q('[data-explorateur-page]');
  const precedent = q('[data-explorateur-precedent]');
  const suivant = q('[data-explorateur-suivant]');
  const dossierActif = q('[data-explorateur-dossier-actif]');

  const liste = creerListe({
    racine: listeRacine,
    surSelection: (id) => { if (panneau) panneau.montrer(id); },
  });
  panneau = creerPanneau({
    panneau: q('[data-explorateur-apercu]'),
    entete: q('[data-explorateur-apercu-entete]'),
    contenu: q('[data-explorateur-apercu-contenu]'),
    api,
  });
  panneau.redimensionner(q('[data-explorateur-redimension]'));

  const facettes = creerFacettes({
    racine: q('[data-explorateur-facettes]'),
    surFiltre: (cle, valeur) => {
      if (cle === 'type') {
        etat.type = etat.type !== null && String(etat.type) === String(valeur) ? null : String(valeur);
      } else {
        const cleEtat = cle === 'etiquettes' ? 'etiquette' : cle;
        etat.filtres[cleEtat] = etat.filtres[cleEtat] !== null && String(etat.filtres[cleEtat]) === String(valeur)
          ? null : (cle === 'annee' ? Number(valeur) : String(valeur));
      }
      etat.page = 1;
      rafraichir();
    },
    surEffacer: () => {
      etat.type = null;
      etat.filtres = { emetteur: null, annee: null, statut: null, etiquette: null };
      etat.page = 1;
      rafraichir();
    },
  });

  const arbre = creerArbre({
    racine: q('[data-explorateur-arbre]'),
    categories: q('[data-explorateur-categories]'),
    api,
    surDossier: (chemin) => {
      etat.dossier = chemin;
      etat.page = 1;
      if (dossierActif) texte(dossierActif, chemin || 'Tous les dossiers');
      arbre.chargerCategories(chemin).catch(() => {});
      rafraichir();
    },
    surCategorie: (valeur) => {
      etat.type = etat.type !== null && String(etat.type) === String(valeur) ? null : String(valeur);
      etat.page = 1;
      rafraichir();
    },
  });

  const recherche = creerRecherche({
    champ: q('[data-explorateur-recherche]'),
    surRecherche: (valeur) => { etat.q = valeur; etat.page = 1; rafraichir(); },
  });

  async function rafraichir() {
    if (controleur) controleur.abort();
    controleur = new AbortController();
    try {
      const donnees = await appelJson(api, '/liste', {
        dossier: etat.dossier,
        q: etat.q,
        type: etat.type,
        emetteur: etat.filtres.emetteur,
        annee: etat.filtres.annee,
        statut: etat.filtres.statut,
        etiquette: etat.filtres.etiquette,
        page: etat.page,
        taille: etat.taille,
        tri: etat.tri,
      }, controleur.signal);
      derniereDonnees = donnees;
      etat.page = donnees.page;
      liste.rendre(donnees, etat);
      facettes.rendre(donnees.facettes, etat);
      if (compte) texte(compte, `${donnees.total} document${donnees.total > 1 ? 's' : ''}`);
      if (pageLabel) texte(pageLabel, `Page ${donnees.page} / ${donnees.pages}`);
      if (precedent) precedent.disabled = donnees.page <= 1;
      if (suivant) suivant.disabled = donnees.page >= donnees.pages;
      hote.dataset.mode = donnees.mode || 'liste';
    } catch (erreur) {
      if (erreur.name === 'AbortError') return;
      if (listeRacine) {
        message(listeRacine, erreur.message || 'liste indisponible', 'explorateur-erreur');
      }
    }
  }

  if (precedent) precedent.addEventListener('click', () => { etat.page = Math.max(1, etat.page - 1); rafraichir(); });
  if (suivant) suivant.addEventListener('click', () => { etat.page += 1; rafraichir(); });

  const tri = q('[data-explorateur-tri]');
  if (tri) tri.addEventListener('change', () => { etat.tri = tri.value; etat.page = 1; rafraichir(); });

  const boutonListe = q('[data-explorateur-vue-liste]');
  const boutonGrille = q('[data-explorateur-vue-grille]');
  function mode(modeVoulu) {
    etat.mode = modeVoulu;
    liste.setMode(modeVoulu);
    if (boutonListe) boutonListe.classList.toggle('active', modeVoulu === 'liste');
    if (boutonGrille) boutonGrille.classList.toggle('active', modeVoulu === 'grille');
    if (derniereDonnees) liste.rendre(derniereDonnees, etat);
  }
  if (boutonListe) boutonListe.addEventListener('click', () => mode('liste'));
  if (boutonGrille) boutonGrille.addEventListener('click', () => mode('grille'));

  const raccourci = (evenement) => {
    if (evenement.key === '/' && document.activeElement !== q('[data-explorateur-recherche]')) {
      evenement.preventDefault();
      q('[data-explorateur-recherche]')?.focus();
    }
  };
  document.addEventListener('keydown', raccourci);
  window.addEventListener('beforeunload', () => { panneau.arreter(); recherche.arreter(); });

  arbre.initialiser().catch((erreur) => {
    if (q('[data-explorateur-arbre]')) message(q('[data-explorateur-arbre]'), erreur.message || 'arbre indisponible', 'arbre-erreur');
  });
  arbre.chargerCategories().catch(() => {});
  rafraichir();
}
