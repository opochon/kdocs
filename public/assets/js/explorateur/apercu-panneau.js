/**
 * Panneau d'aperçu de droite : fiche résumée du document (métadonnées, miniature, lien d'aperçu),
 * puis aiguilleur de rendu. La requête de fiche est annulée si l'on change de document. Le panneau est
 * redimensionnable à la souris et au clavier ; sa largeur est mémorisée dans le navigateur.
 */
import { appelJson } from './api.js';
import { afficher, arreter } from '../apercu/aiguilleur.js';
import { el, vider, formatDate, formatMontant, libelleStatut, message } from './utils.js';

export function creerPanneau({ panneau, contenu, entete, api }) {
  let controleur = null;
  let courant = null;
  let largeur = Number(localStorage.getItem('ged-explorateur-largeur') || 0);

  if (largeur >= 320) {
    panneau.style.flex = '0 0 auto';
    panneau.style.width = `${largeur}px`;
  }

  function redimensionner(poignee) {
    let depart = 0;
    let largeurDepart = 0;
    poignee.addEventListener('pointerdown', (evenement) => {
      depart = evenement.clientX;
      largeurDepart = panneau.getBoundingClientRect().width;
      poignee.setPointerCapture(evenement.pointerId);
      document.body.style.userSelect = 'none';
    });
    poignee.addEventListener('pointermove', (evenement) => {
      if (!poignee.hasPointerCapture(evenement.pointerId)) return;
      const delta = depart - evenement.clientX;
      appliquer(largeurDepart + delta);
    });
    poignee.addEventListener('pointerup', (evenement) => {
      poignee.releasePointerCapture(evenement.pointerId);
      document.body.style.userSelect = '';
      localStorage.setItem('ged-explorateur-largeur', String(Math.round(panneau.getBoundingClientRect().width)));
    });
    poignee.addEventListener('keydown', (evenement) => {
      if (evenement.key !== 'ArrowLeft' && evenement.key !== 'ArrowRight') return;
      evenement.preventDefault();
      appliquer(panneau.getBoundingClientRect().width + (evenement.key === 'ArrowLeft' ? 40 : -40));
      localStorage.setItem('ged-explorateur-largeur', String(Math.round(panneau.getBoundingClientRect().width)));
    });
  }

  function appliquer(valeur) {
    const max = Math.max(360, window.innerWidth - 420);
    const largeurVoulue = Math.max(320, Math.min(max, valeur));
    panneau.style.flex = '0 0 auto';
    panneau.style.width = `${Math.round(largeurVoulue)}px`;
  }

  async function montrer(id) {
    if (controleur) controleur.abort();
    controleur = new AbortController();
    if (typeof courant === 'function') { courant(); courant = null; }
    arreter();
    vider(entete);
    message(contenu, 'Chargement de l’aperçu…', 'apercu-chargement');
    entete.append(el('div', { class: 'placeholder-glow' }, [
      el('span', { class: 'placeholder col-8 d-block mb-1' }),
      el('span', { class: 'placeholder col-5 d-block' }),
    ]));

    try {
      const fiche = await appelJson(api, `/document/${id}`, {}, controleur.signal);
      if (controleur.signal.aborted) return;
      rendreEntete(entete, fiche);
      vider(contenu);
      courant = await afficher(contenu, fiche);
    } catch (erreur) {
      if (erreur.name === 'AbortError') return;
      vider(entete);
      message(contenu, erreur.message || 'aperçu indisponible', 'apercu-erreur');
    }
  }

  function rendreEntete(zone, fiche) {
    vider(zone);
    zone.append(el('div', { class: 'd-flex align-items-start justify-content-between gap-2' }, [
      el('div', { class: 'min-w-0' }, [
        el('h2', { class: 'h6 mb-1 text-truncate', 'data-testid': 'apercu-fiche-titre', text: fiche.titre || fiche.nom }),
        el('p', { class: 'small text-body-secondary mb-1', 'data-testid': 'apercu-fiche-resume', text: resume(fiche) }),
      ]),
      el('a', {
        class: 'btn btn-sm btn-outline-secondary flex-shrink-0', href: fiche.rendu.apercu,
        target: '_blank', rel: 'noopener', 'data-testid': 'apercu-ouvrir', text: 'Ouvrir',
      }),
    ]));
    const meta = el('div', { class: 'd-flex flex-wrap gap-1 mb-2' });
    if (fiche.type) meta.append(el('span', { class: 'badge text-bg-light', text: fiche.type }));
    if (fiche.statut) meta.append(el('span', { class: 'badge text-bg-light', text: libelleStatut(fiche.statut) }));
    for (const etiquette of fiche.etiquettes || []) meta.append(el('span', { class: 'badge text-bg-secondary', text: etiquette }));
    zone.append(meta);
    const liens = el('div', { class: 'd-flex gap-2 small' }, [
      el('a', { href: fiche.rendu.url, target: '_blank', rel: 'noopener', class: 'link-secondary', 'data-testid': 'apercu-lien', text: 'Aperçu direct' }),
      el('a', { href: fiche.rendu.fichier, class: 'link-secondary', 'data-testid': 'apercu-telecharger', text: 'Télécharger' }),
    ]);
    zone.append(liens);
  }

  function resume(fiche) {
    return [fiche.emetteur, formatDate(fiche.date), fiche.montant !== null ? formatMontant(fiche.montant) : '']
      .filter(Boolean).join(' · ');
  }

  return { montrer, redimensionner, arreter: () => { if (controleur) controleur.abort(); arreter(); } };
}
