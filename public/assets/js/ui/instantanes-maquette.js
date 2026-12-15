/* Lot v5-brancher-reste — gestes réels de l'écran Instantanés.
   Le gabarit de la maquette reste la référence visuelle ; ce script branche les onglets, filtres,
   prises d'instantané, restauration et aperçu sur les routes existantes (POST CSRF). Les actions de
   restauration ne s'activent qu'avec une sélection réelle de changements ; aucun secret n'est lu. */
(function () {
  'use strict';
  const data = JSON.parse(document.getElementById('ged-maquette-valeurs')?.textContent || '{}');
  const meta = data._meta || {};
  const csrf = meta.csrf || document.querySelector('meta[name="ged-csrf"]')?.content || '';
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  const texte = (el, valeur) => { if (el) el.textContent = valeur == null ? '' : String(valeur); };
  const parTestId = (id) => $(`[data-testid="${id}"]`);

  document.documentElement.dataset.maquetteInstantanes = 'reel';

  // Cadre commun : les compteurs du rail sont neutralisés par le vérificateur R10.
  document.querySelectorAll('nav.rail a > span:last-child').forEach((badge) => { if ((badge.textContent || '').trim() !== '') badge.classList.add('compte'); });

  // Onglets réels : chaque bouton porte SON URL (calculée par le service, filtres conservés).
  $$('[role="tablist"] button').forEach((bouton) => {
    const url = bouton.dataset.url || '';
    if (url !== '') bouton.addEventListener('click', () => { location.href = url; });
  });

  // Dépliage du journal : une ligne de dépôt regroupe plusieurs traces BRUTES ; le détail reste
  // accessible et n'est jamais réécrit (mêmes libellés techniques que le journal d'audit).
  $$('[data-testid^="instantanes-deplier-"]').forEach((bouton) => {
    bouton.addEventListener('click', () => {
      const cible = document.querySelector(`[data-testid="${bouton.dataset.cible || ''}"]`);
      if (!cible) return;
      const ouvert = !cible.hidden;
      cible.hidden = ouvert;
      bouton.setAttribute('aria-expanded', ouvert ? 'false' : 'true');
    });
  });

  // Puces de filtre d'ACTION : le serveur a déjà posé les libellés et les URL réels.
  $$('.k-chip[data-filtre-action]').forEach((puce) => {
    const url = puce.getAttribute('data-url') || '';
    puce.style.cursor = 'pointer';
    if (url !== '') puce.addEventListener('click', () => { location.href = url; });
  });

  /** Soumission POST réelle avec jeton CSRF (aucune action silencieuse). */
  function poster(action, champs) {
    const form = document.createElement('form');
    form.method = 'post';
    form.action = action;
    const ajouter = (nom, valeur) => {
      const champ = document.createElement('input');
      champ.type = 'hidden';
      champ.name = nom;
      champ.value = valeur == null ? '' : String(valeur);
      form.appendChild(champ);
    };
    ajouter('csrf', csrf);
    Object.entries(champs || {}).forEach(([nom, valeur]) => {
      if (Array.isArray(valeur)) valeur.forEach((v) => ajouter(nom + '[]', v));
      else ajouter(nom, valeur);
    });
    document.body.appendChild(form);
    form.submit();
  }

  // Boutons permanents.
  const prendre = parTestId('prendre-un-instantane');
  if (prendre) prendre.addEventListener('click', () => {
    poster(meta.prendre_url || '/instantanes/prendre', {});
  });
  const reglages = parTestId('reglages');
  if (reglages) reglages.addEventListener('click', () => { location.href = meta.url_instantanes || '/instantanes?onglet=instantanes'; });

  // Sélection des changements : seules les cases cochent (une ligne consultée ne sélectionne pas).
  const cases = $$('.k-row input[type="checkbox"][data-evt]');
  const boutonsActions = $$('[data-action]');
  const parAction = {};
  boutonsActions.forEach((bouton) => { parAction[bouton.dataset.action || ''] = bouton; });

  function selection() {
    return cases.filter((c) => c.checked).map((c) => {
      const ligne = c.closest('[data-ligne-instantane]');
      return {
        id: c.dataset.evt || '',
        chemin: ligne?.dataset.chemin || '',
        dossier: ligne?.dataset.dossier || '',
        action: ligne?.dataset.action || '',
      };
    }).filter((s) => s.id !== '');
  }

  function majSelection() {
    const lignes = selection();
    const nombre = lignes.length;
    const restauSel = parAction['restaurer-selection'];
    if (restauSel) {
      restauSel.disabled = nombre === 0;
      restauSel.title = nombre === 0 ? 'Sélectionnez au moins un changement dans le journal pour restaurer' : '';
      const base = restauSel.dataset.libelle || '↺ Restaurer la sélection';
      texte(restauSel, base + (nombre > 0 ? ` (${nombre})` : ''));
    }
    const raisons = {
      'restaurer-dossier': 'Sélectionnez un changement pour restaurer tout son dossier depuis l’instantané',
      'restaurer-emplacement': 'Sélectionnez au moins un changement pour le restaurer à son emplacement',
      'apercu': 'Sélectionnez un changement pour ouvrir l’aperçu de sa copie disponible',
      'historique': 'Sélectionnez un changement pour filtrer l’historique de ce fichier',
    };
    Object.entries(raisons).forEach(([action, raison]) => {
      const bouton = parAction[action];
      if (!bouton) return;
      bouton.disabled = nombre === 0;
      bouton.title = nombre === 0 ? raison : '';
    });
    const aide = parTestId('instantanes-selection-aide');
    if (aide) {
      texte(aide, nombre === 0
        ? 'Sélectionnez un changement pour activer les actions.'
        : `${nombre} changement${nombre > 1 ? 's' : ''} sélectionné${nombre > 1 ? 's' : ''}.`);
    }
  }
  cases.forEach((c) => c.addEventListener('change', majSelection));
  majSelection();

  boutonsActions.forEach((bouton) => {
    bouton.addEventListener('click', () => {
      const action = bouton.dataset.action || '';
      if (action === 'exporter') {
        location.href = meta.export_url || '/instantanes/rapport.csv';
        return;
      }
      const lignes = selection();
      if (lignes.length === 0) return;
      if (action === 'restaurer-selection' || action === 'restaurer-emplacement') {
        poster(meta.restaurer_url || '/instantanes/restaurer', {
          origine: 'evenements',
          evenements: lignes.map((ligne) => ligne.id),
        });
        return;
      }
      if (action === 'restaurer-dossier') {
        const dossier = lignes[0].dossier;
        if (dossier === '') {
          location.href = (meta.historique_url || '/instantanes')
            + '?onglet=activite&erreur=' + encodeURIComponent('Ce fichier est à la racine : sélectionnez un fichier dans un dossier pour restaurer tout son dossier.');
          return;
        }
        const copieInstantane = (meta.copies || [])[0]?.instantane
          || (meta.instantanes || [])[0]?.id || '';
        if (copieInstantane === '') {
          location.href = (meta.historique_url || '/instantanes')
            + '?onglet=activite&erreur=' + encodeURIComponent('Aucun instantané disponible pour restaurer ce dossier.');
          return;
        }
        poster(meta.restaurer_url || '/instantanes/restaurer', {
          origine: 'instantane',
          instantane: copieInstantane,
          dossier: dossier,
        });
        return;
      }
      if (action === 'apercu') {
        const url = (meta.apercu_url || '/instantanes/apercu') + '?evt=' + encodeURIComponent(lignes[0].id);
        window.open(url, '_blank', 'noopener');
        return;
      }
      if (action === 'historique') {
        const terme = lignes[0].chemin || lignes[0].id;
        location.href = (meta.historique_url || '/instantanes') + '?onglet=activite&texte=' + encodeURIComponent(terme);
      }
    });
  });

  // Volet de droite : l'événement sélectionné (via ?evt=) et ses copies réelles.
  const volet = $('[data-testid="ecran-instantanes"] aside');
  if (volet) {
    const evenement = meta.evenement;
    const titre = $('h2', volet);
    if (evenement) {
      texte(titre, evenement.titre || '—');
      const paires = $$('div[style*="grid-template-columns:90px"] span', volet);
      const valeurs = [evenement.qui || 'compte inconnu', evenement.quand || '—', evenement.par || '—', evenement.dossier || '—', ''];
      paires.forEach((el, i) => { if (i % 2 === 1 && valeurs[(i - 1) / 2] !== undefined) texte(el, valeurs[(i - 1) / 2]); });
    } else {
      texte(titre, 'Aucun événement sélectionné');
    }
    const copies = $$('label', volet);
    const liste = meta.copies || [];
    copies.forEach((label, i) => {
      const copie = liste[i];
      const champ = $('input', label);
      if (!copie) { label.style.display = 'none'; return; }
      if (champ) champ.value = copie.id || '';
      const noeuds = Array.from(label.childNodes).filter((n) => n.nodeType === Node.TEXT_NODE && n.textContent.trim() !== '');
      if (noeuds[0]) noeuds[0].textContent = copie.libelle || copie.date_affichage || copie.id || 'Copie';
    });
  }
})();
