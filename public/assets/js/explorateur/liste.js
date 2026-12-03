/**
 * Liste des documents : mode liste ou grille, vignettes, sélection au clavier (flèches, Home/End,
 * Entrée et Espace ouvrent l'aperçu). Le serveur pagine et trie ; l'interface ne trie jamais elle-même.
 */
import { el, vider, formatDate, formatMontant, libelleStatut } from './utils.js';

export function creerListe({ racine, surSelection }) {
  let documents = [];
  let actif = -1;
  let mode = 'liste';

  function rendre(donnees, etat) {
    documents = donnees.documents || [];
    actif = -1;
    vider(racine);
    if (documents.length === 0) {
      racine.append(el('div', {
        class: 'alert alert-light border text-center', 'data-testid': 'explorateur-vide',
        text: 'Aucun document ne correspond à cette sélection.',
      }));
      return;
    }
    if (mode === 'grille') {
      const grille = el('div', { class: 'row row-cols-2 row-cols-md-3 g-2', 'data-testid': 'explorateur-grille' });
      documents.forEach((doc, index) => grille.append(carte(doc, index, etat)));
      racine.append(grille);
    } else {
      const liste = el('div', {
        class: 'list-group', role: 'listbox', 'aria-label': 'Documents',
        'data-testid': 'explorateur-liste',
      });
      documents.forEach((doc, index) => liste.append(ligne(doc, index, etat)));
      racine.append(liste);
    }
    const zone = racine.querySelector('[data-testid^="explorateur-"]');
    if (zone) {
      zone.tabIndex = 0;
      zone.addEventListener('keydown', clavier);
      zone.addEventListener('focus', () => { if (actif < 0) selectionner(0); });
    }
  }

  function ligne(doc, index, etat) {
    const bouton = el('button', {
      type: 'button', class: 'list-group-item list-group-item-action d-flex align-items-center gap-2 py-2',
      role: 'option', 'aria-selected': 'false', 'data-testid': `explorateur-document-${doc.id}`,
      'data-id': String(doc.id), 'data-index': String(index), id: `explorateur-doc-${doc.id}`,
    }, [
      vignette(doc),
      el('span', { class: 'flex-grow-1 min-w-0' }, [
        el('span', { class: 'd-block fw-semibold text-truncate', text: doc.titre || doc.nom }),
        el('span', { class: 'd-block small text-body-secondary text-truncate', text: resume(doc) }),
      ]),
      el('span', { class: 'badge text-bg-light flex-shrink-0', text: libelleStatut(doc.statut) }),
    ]);
    bouton.addEventListener('click', () => { selectionner(index); surSelection(doc.id); });
    return bouton;
  }

  function carte(doc, index) {
    const bouton = el('button', {
      type: 'button', class: 'btn btn-light border text-start h-100 w-100 p-2',
      role: 'option', 'aria-selected': 'false', 'data-testid': `explorateur-document-${doc.id}`,
      'data-id': String(doc.id), 'data-index': String(index), id: `explorateur-doc-${doc.id}`,
    }, [
      el('span', { class: 'ratio ratio-4x3 bg-body-secondary rounded mb-2 overflow-hidden d-block' }, [vignette(doc, true)]),
      el('span', { class: 'd-block fw-semibold text-truncate small', text: doc.titre || doc.nom }),
      el('span', { class: 'd-block small text-body-secondary text-truncate', text: resume(doc) }),
    ]);
    bouton.addEventListener('click', () => { selectionner(index); surSelection(doc.id); });
    return bouton;
  }

  function vignette(doc, grande = false) {
    const image = el('img', {
      src: doc.miniature, alt: '', loading: 'lazy', class: grande
        ? 'w-100 h-100 object-fit-cover'
        : 'rounded object-fit-cover flex-shrink-0 bg-body-secondary',
      style: grande ? '' : 'width:48px;height:48px',
    });
    image.addEventListener('error', () => { image.classList.add('opacity-0'); }, { once: true });
    return image;
  }

  function resume(doc) {
    const parties = [doc.type, doc.emetteur, formatDate(doc.date)];
    if (doc.montant !== null && doc.montant !== undefined) parties.push(formatMontant(doc.montant));
    return parties.filter(Boolean).join(' · ');
  }

  function selectionner(index) {
    if (documents.length === 0) return;
    actif = Math.max(0, Math.min(documents.length - 1, index));
    const options = racine.querySelectorAll('[role="option"]');
    options.forEach((option, i) => {
      option.classList.toggle('active', i === actif);
      option.setAttribute('aria-selected', i === actif ? 'true' : 'false');
    });
    const courant = options[actif];
    if (courant) {
      courant.scrollIntoView({ block: 'nearest' });
      const zone = racine.querySelector('[data-testid^="explorateur-"]');
      if (zone) zone.setAttribute('aria-activedescendant', courant.id);
    }
  }

  function clavier(evenement) {
    if (documents.length === 0) return;
    if (['ArrowDown', 'ArrowUp', 'Home', 'End', 'Enter', ' ', 'Spacebar'].includes(evenement.key)) {
      evenement.preventDefault();
    }
    if (evenement.key === 'ArrowDown') selectionner(actif + 1);
    else if (evenement.key === 'ArrowUp') selectionner(actif - 1);
    else if (evenement.key === 'Home') selectionner(0);
    else if (evenement.key === 'End') selectionner(documents.length - 1);
    else if (evenement.key === 'Enter' || evenement.key === ' ' || evenement.key === 'Spacebar') {
      const doc = documents[actif];
      if (doc) surSelection(doc.id);
    }
  }

  function setMode(nouveau) {
    mode = nouveau === 'grille' ? 'grille' : 'liste';
  }

  function focus() {
    const zone = racine.querySelector('[data-testid^="explorateur-"]');
    if (zone) zone.focus();
  }

  return { rendre, selectionner, setMode, focus, get mode() { return mode; } };
}
