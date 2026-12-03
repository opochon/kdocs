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

export function creerFacettes({ racine, surFiltre, surEffacer }) {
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
      for (const entree of valeurs) {
        const valeur = entree.valeur;
        const actif = estActif(cle, valeur, etat);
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
