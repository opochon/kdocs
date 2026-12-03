/**
 * Facettes avec comptes : le serveur rend les valeurs et leurs comptes, l'interface ne recompte rien.
 * Cliquer une valeur filtre la liste ; recliquer la retire. Le bouton « Tout effacer » remet les
 * filtres à zéro sans toucher au dossier ni à la recherche.
 */
import { el, vider, slug } from './utils.js';

const LIBELLES = {
  type: 'Catégories', emetteur: 'Émetteurs', annee: 'Années', statut: 'Statuts', etiquettes: 'Étiquettes',
};

const VALEURS_VIDES = {
  type: 'Sans catégorie', emetteur: 'Sans émetteur', annee: 'Sans date', statut: 'Sans statut', etiquettes: '',
};

const VISIBLES = 6;

export function creerFacettes({ racine, surFiltre, surEffacer }) {
  const ouvertes = new Set();
  function rendre(facettes, etat) {
    vider(racine);
    const entete = el('div', { class: 'd-flex align-items-center justify-content-between mb-1' }, [
      el('span', { class: 'fw-semibold small text-uppercase text-body-secondary', text: 'Filtres' }),
      el('button', {
        type: 'button', class: 'btn btn-sm btn-link text-decoration-none p-0', 'data-testid': 'facettes-effacer',
        text: 'Tout effacer',
      }),
    ]);
    entete.lastChild.addEventListener('click', surEffacer);
    racine.append(entete);

    for (const [cle, libelle] of Object.entries(LIBELLES)) {
      const valeurs = facettes?.[cle] || [];
      if (valeurs.length === 0) continue;
      const section = el('section', { class: 'mb-2', 'data-testid': `facette-${cle}` });
      section.append(el('div', { class: 'small fw-semibold mb-1', text: libelle }));
      const liste = el('div', { class: 'd-flex flex-wrap gap-1' });
      // Une famille montre ses valeurs les plus fréquentes ; le reste est replié derrière « + N »
      // (une valeur active reste toujours visible). Sans cela, 60 étiquettes repoussaient la liste hors de l'écran.
      const ouverte = ouvertes.has(cle);
      let cachees = 0;
      valeurs.forEach((entree, rang) => {
        const valeur = entree.valeur;
        const actif = estActif(cle, valeur, etat);
        if (!ouverte && rang >= VISIBLES && !actif) { cachees++; return; }
        const bouton = el('button', {
          type: 'button',
          class: `btn btn-sm ${actif ? 'btn-primary' : 'btn-outline-secondary'}`,
          'data-testid': `facette-${cle}-${slug(String(valeur) || 'vide')}`,
          'data-valeur': String(valeur),
          'aria-pressed': actif ? 'true' : 'false',
          title: `${libelle} : ${affichage(cle, valeur)}`,
        }, [
          el('span', { text: affichage(cle, valeur) }),
          el('span', { class: 'badge text-bg-light ms-1', text: String(entree.compte) }),
        ]);
        bouton.addEventListener('click', () => surFiltre(cle, valeur));
        liste.append(bouton);
      });
      if (cachees > 0 || (ouverte && valeurs.length > VISIBLES)) {
        const plus = el('button', {
          type: 'button', class: 'btn btn-sm btn-link text-decoration-none', 'data-testid': `facette-${cle}-plus`,
          'aria-expanded': ouverte ? 'true' : 'false', text: ouverte ? 'Moins' : `+ ${cachees}`,
        });
        plus.addEventListener('click', () => {
          if (ouverte) { ouvertes.delete(cle); } else { ouvertes.add(cle); }
          rendre(facettes, etat);
        });
        liste.append(plus);
      }
      section.append(liste);
      racine.append(section);
    }
  }

  function estActif(cle, valeur, etat) {
    if (cle === 'type') return etat.type !== null && String(etat.type) === String(valeur);
    if (cle === 'etiquettes') return etat.filtres.etiquette !== null && String(etat.filtres.etiquette) === String(valeur);
    return etat.filtres[cle] !== null && String(etat.filtres[cle]) === String(valeur);
  }

  function affichage(cle, valeur) {
    if (valeur === '' || valeur === null || valeur === 0) return VALEURS_VIDES[cle] || 'Sans valeur';
    if (cle === 'statut') return { valide: 'Validé', a_controler: 'À contrôler', en_cours: 'En cours' }[valeur] || String(valeur);
    return String(valeur);
  }

  return { rendre };
}
