/**
 * Arbre à chargement PARESSEUX : seuls les enfants du nœud ouvert sont demandés au serveur. Deux
 * familles de nœuds : les dossiers du fonds (chemin réel) et les catégories (colonne `type`).
 */
import { appelJson } from './api.js';
import { el, vider, message } from './utils.js';

export function creerArbre({ racine, categories, api, surDossier, surCategorie }) {
  const ouverts = new Set();

  function ligne(conteneur, noeud, profondeur, type) {
    const item = el('li', { class: 'list-group-item list-group-item-action border-0 py-1 px-0' });
    const rangee = el('div', { class: 'd-flex align-items-center gap-1' });
    const bouton = el('button', {
      type: 'button',
      class: 'btn btn-sm btn-link text-start text-decoration-none flex-grow-1 py-0 px-1',
      'data-testid': type === 'dossier' ? 'arbre-dossier' : 'arbre-categorie',
      'data-chemin': noeud.chemin || '',
      'data-type': type,
      title: noeud.chemin || noeud.valeur,
    }, [
      el('span', { class: 'text-truncate d-inline-block align-middle', style: 'max-width: 12rem', text: noeud.libelle || noeud.nom || noeud.valeur }),
      el('span', { class: 'badge text-bg-light ms-1', 'data-testid': 'arbre-compte', text: String(noeud.compte ?? 0) }),
    ]);
    if (type === 'dossier') {
      bouton.addEventListener('click', () => surDossier(noeud.chemin));
    } else {
      bouton.addEventListener('click', () => surCategorie(noeud.valeur));
    }
    rangee.append(bouton);
    item.append(rangee);
    conteneur.append(item);

    if (type !== 'dossier') return;
    const enfants = el('ul', { class: 'list-unstyled ps-3 mb-0' });
    item.append(enfants);
    const cle = noeud.chemin;
    const chevron = el('button', {
      type: 'button', class: 'btn btn-sm btn-link text-decoration-none py-0 px-1',
      'aria-label': `Ouvrir ${noeud.libelle || noeud.nom}`, 'data-testid': 'arbre-ouvrir',
      text: ouverts.has(cle) ? '▾' : '▸',
    });
    rangee.prepend(chevron);
    chevron.addEventListener('click', async (evenement) => {
      evenement.stopPropagation();
      if (ouverts.has(cle)) {
        ouverts.delete(cle);
        vider(enfants);
        chevron.textContent = '▸';
        return;
      }
      ouverts.add(cle);
      chevron.textContent = '▾';
      await charger(enfants, cle);
    });
    if (ouverts.has(cle)) {
      charger(enfants, cle).catch(() => {});
    }
  }

  async function charger(conteneur, chemin) {
    vider(conteneur);
    conteneur.append(el('li', { class: 'small text-body-secondary ps-2', text: 'Chargement…' }));
    try {
      const donnees = await appelJson(api, '/arbre', { dossier: chemin });
      vider(conteneur);
      for (const enfant of donnees.enfants || []) ligne(conteneur, enfant, (chemin.match(/\//g) || []).length + 1, 'dossier');
      if ((donnees.enfants || []).length === 0) {
        conteneur.append(el('li', {
          class: 'small text-body-secondary ps-2', 'data-testid': 'arbre-vide', text: 'Aucun sous-dossier',
        }));
      }
    } catch (erreur) {
      if (erreur.name === 'AbortError') return;
      vider(conteneur);
      message(conteneur, erreur.message || 'arbre indisponible', 'arbre-erreur');
    }
  }

  async function initialiser() {
    vider(racine);
    const liste = el('ul', { class: 'list-unstyled mb-0', 'data-testid': 'arbre-dossiers' });
    racine.append(liste);
    await charger(liste, '');
  }

  async function chargerCategories(dossier = '') {
    const zone = categories;
    if (!zone) return;
    vider(zone);
    zone.append(el('p', { class: 'small text-body-secondary mb-1', text: 'Chargement…' }));
    try {
      const donnees = await appelJson(api, '/categories', { dossier });
      vider(zone);
      const liste = el('ul', { class: 'list-unstyled mb-0', 'data-testid': 'arbre-liste-categories' });
      zone.append(liste);
      for (const categorie of donnees.categories || []) {
        ligne(liste, categorie, 0, 'categorie');
      }
      if ((donnees.categories || []).length === 0) {
        zone.append(el('p', { class: 'small text-body-secondary mb-0', text: 'Aucune catégorie' }));
      }
    } catch (erreur) {
      if (erreur.name === 'AbortError') return;
      vider(zone);
      message(zone, erreur.message || 'catégories indisponibles', 'arbre-categories-erreur');
    }
  }

  return { initialiser, chargerCategories };
}
