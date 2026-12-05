/* Lot v5-brancher-reste — Concepteur : le circuit réel, pas l'exemple de la maquette.
   La maquette ne déclare aucune clé : ce script remplace le titre, le canevas
   d'exemple et le volet par le nom, les étapes et le nombre de règles du circuit
   réel. Les gestes d'édition (publier, tester, supprimer une étape) restent dans
   l'éditeur complet `?classique=1`, jamais simulés ici. */
(function () {
  'use strict';
  const data = JSON.parse(document.getElementById('ged-maquette-valeurs')?.textContent || '{}');
  const meta = data._meta || {};
  const circuit = meta.circuit || {};
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  const texte = (el, valeur) => { if (el) el.textContent = valeur == null ? '' : String(valeur); };
  document.documentElement.dataset.maquetteConcepteur = 'reel';

  // Cadre commun : les compteurs du rail sont neutralisés par le vérificateur R10.
  document.querySelectorAll('nav.rail a span').forEach((badge) => { if ((badge.textContent || '').trim() !== '') badge.classList.add('compte'); });

  if (meta.erreur) {
    const h1 = $('h1');
    if (h1) texte(h1, 'Concepteur de circuit');
    const zone = $('main');
    if (zone) {
      const avis = document.createElement('div');
      avis.setAttribute('data-testid', 'concepteur-erreur');
      avis.style.cssText = 'margin:16px 20px;padding:12px 14px;border:1px solid #f1bbbc;border-radius:6px;background:#fdf3f4;color:#b10e1c;font-size:13px';
      avis.textContent = meta.erreur;
      zone.insertBefore(avis, zone.firstChild);
    }
  }

  // En-tête : nom réel du circuit et état réel.
  const h1 = $('h1');
  if (h1 && circuit.nom) {
    texte(h1, circuit.nom);
    const badge = $('span', h1);
    if (badge) texte(badge, circuit.actif ? 'actif' : 'brouillon');
  }

  // Lien « Workflows › Circuits » réel.
  const fil = $('[data-testid="workflows"]');
  if (fil) { fil.href = meta.workflows_url || '/workflows'; }

  // Gestes : tout ce qui modifie le circuit passe par l'éditeur complet.
  const editeur = meta.editeur_url || '/workflows?classique=1';
  ['annuler', 'tester-sur-un-document', 'publier', 'supprimer-letape'].forEach((id) => {
    const bouton = $(`[data-testid="${id}"]`);
    if (!bouton) return;
    bouton.addEventListener('click', () => {
      location.href = id === 'annuler' ? (meta.workflows_url || '/workflows') : editeur;
    });
  });
  $$('[data-testid="zoom-arriere"], [data-testid="100"], [data-testid="zoom-avant"], [data-testid="ajuster"]').forEach((bouton) => {
    bouton.addEventListener('click', () => { location.href = editeur; });
  });

  // Canevas : l'exemple de la maquette est remplacé par les étapes réelles.
  const canevas = $$('main div').find((el) => (el.getAttribute('style') || '').indexOf('radial-gradient') !== -1);
  if (canevas) {
    canevas.innerHTML = '';
    canevas.style.background = '#fafafa';
    canevas.style.display = 'flex';
    canevas.style.flexDirection = 'column';
    canevas.style.gap = '8px';
    canevas.style.padding = '16px';
    const titre = document.createElement('div');
    titre.style.cssText = 'font-size:12px;font-weight:600;color:#616161';
    titre.textContent = 'Étapes du circuit (' + (meta.noeuds || []).length + ')';
    canevas.appendChild(titre);
    (meta.noeuds || []).forEach((noeud) => {
      const carte = document.createElement('div');
      carte.className = 'k-pal';
      carte.setAttribute('data-testid', 'concepteur-noeud-' + (noeud.id || ''));
      carte.style.cursor = 'default';
      carte.textContent = (noeud.nom || noeud.id || 'Étape') + ' · ' + (noeud.genre || noeud.type || '');
      canevas.appendChild(carte);
    });
    if ((meta.noeuds || []).length === 0) {
      const vide = document.createElement('div');
      vide.style.cssText = 'font-size:13px;color:#616161';
      vide.textContent = 'Aucune étape dessinée. Ouvrez l’éditeur complet pour construire le circuit.';
      canevas.appendChild(vide);
    }
  }

  // Volet de droite : plus aucun champ d'exemple, un résumé réel et le lien d'édition.
  const volet = $('aside');
  if (volet) {
    volet.innerHTML = '';
    const titre = document.createElement('h2');
    titre.style.cssText = 'margin:0;font-size:16px;font-weight:600';
    titre.textContent = circuit.nom || 'Circuit';
    volet.appendChild(titre);
    const resume = document.createElement('div');
    resume.style.cssText = 'font-size:13px;color:#424242;display:flex;flex-direction:column;gap:6px';
    resume.innerHTML = '<span>Gabarit : <b>' + echapper(circuit.gabarit || '—') + '</b></span>'
      + '<span>État : <b>' + (circuit.actif ? 'actif' : 'brouillon') + '</b></span>'
      + '<span>Étapes : <b>' + (meta.noeuds || []).length + '</b> · liens : <b>' + (meta.liens || 0) + '</b></span>'
      + '<span>Règles associées : <b>' + (circuit.regles || 0) + '</b></span>';
    volet.appendChild(resume);
    const lien = document.createElement('a');
    lien.className = 'k-btn k-pri';
    lien.style.cssText = 'align-self:flex-start;text-decoration:none';
    lien.href = editeur;
    lien.setAttribute('data-testid', 'concepteur-editeur-complet');
    lien.textContent = 'Ouvrir l’éditeur complet';
    volet.appendChild(lien);
  }

  function echapper(valeur) {
    return String(valeur).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }
})();
