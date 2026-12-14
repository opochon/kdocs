/* Lot v5-brancher-reste — gestes réels de l'écran Archives.
   La liste et le volet viennent des justificatifs PDF/A réels ; ce script branche
   les onglets, la recherche par numéro et les actions de la fiche sur les routes
   existantes. Aucune empreinte ni date n'est inventée. */
(function () {
  'use strict';
  const data = JSON.parse(document.getElementById('ged-maquette-valeurs')?.textContent || '{}');
  const meta = data._meta || {};
  const selection = meta.selection || null;
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  const texte = (el, valeur) => { if (el) el.textContent = valeur == null ? '' : String(valeur); };
  document.documentElement.dataset.maquetteArchives = 'reel';

  // Repères historiques de l'écran Archives (liste, état vide) et geste « Vérifier l'intégrité »,
  // perdus à la bascule : l'écran maquette n'affiche que « Retrouver ». La vérification reste
  // la route POST existante ; son RÉSULTAT est rendu par l'écran complet (retour `?verification=`).
  const enteteListe = $('[data-testid="ecran-archives"] main div[style*="grid-template-columns:140px"]');
  if (enteteListe) {
    // Le repère porte le CONTENEUR (en-tête + lignes + état vide), comme la liste historique.
    const zoneListe = enteteListe.parentElement;
    if (zoneListe) zoneListe.setAttribute('data-testid', 'archives-liste');
    const lignes = Array.isArray(data.arch) ? data.arch : [];
    if (zoneListe && lignes.length === 0 && !$('[data-testid="archives-vide"]')) {
      const vide = document.createElement('div');
      vide.setAttribute('data-testid', 'archives-vide');
      vide.style.cssText = 'padding:18px 20px;color:#616161;font-size:13px';
      vide.textContent = 'Aucun document scellé : les justificatifs PDF/A apparaîtront ici.';
      zoneListe.appendChild(vide);
    }
  }

  const retrouverEntete = $('[data-testid="retrouver"]');
  if (retrouverEntete && !$('[data-testid="archives-verifier"]')) {
    const style = document.createElement('style');
    style.textContent = '@media (max-width:600px){[data-testid="archives-verifier"]{min-height:44px}}';
    document.head.appendChild(style);
    const formulaire = document.createElement('form');
    formulaire.method = 'post';
    formulaire.action = String(meta.verifier_url || '/archives/verifier');
    formulaire.style.cssText = 'display:inline-flex;margin:0';
    const jeton = document.createElement('input');
    jeton.type = 'hidden';
    jeton.name = 'csrf';
    jeton.value = String(meta.csrf || '');
    formulaire.appendChild(jeton);
    const verifier = document.createElement('button');
    verifier.type = 'submit';
    verifier.className = 'k-btn';
    verifier.setAttribute('data-testid', 'archives-verifier');
    verifier.textContent = 'Vérifier l’intégrité';
    verifier.style.cssText = 'border:1px solid #d1d1d1;background:#fff;border-radius:4px;padding:0 10px;height:36px;font:inherit;cursor:pointer';
    formulaire.appendChild(verifier);
    retrouverEntete.insertAdjacentElement('afterend', formulaire);
  }

  // Cadre commun : les compteurs du rail sont neutralisés par le vérificateur R10.
  document.querySelectorAll('nav.rail a > span:last-child').forEach((badge) => { if ((badge.textContent || '').trim() !== '') badge.classList.add('compte'); });

  // Onglets : documents / échéances / paquets, mêmes sources que l'ancien écran.
  const onglets = $$('[role="tablist"] button');
  const cibles = ['/archives?onglet=documents', '/archives?onglet=echeances', '/archives?onglet=paquets'];
  onglets.forEach((bouton, i) => {
    const compteurs = [meta.documents, meta.echeances, meta.paquets];
    if (compteurs[i] !== undefined) {
      const prefixe = (bouton.textContent || '').replace(/\s*\(\d[^)]*\)\s*$/, '');
      texte(bouton, prefixe + ' (' + compteurs[i] + ')');
    }
    bouton.addEventListener('click', () => { location.href = cibles[i] || '/archives'; });
  });

  // Recherche par numéro d'archive (le filtre réel est `n`), jamais une valeur figée.
  const champ = $('input[aria-label="Numéro d’archive"]') || $('input[aria-label="Numéro d\'archive"]');
  if (champ) {
    champ.value = meta.recherche || '';
    champ.addEventListener('keydown', (e) => { if (e.key === 'Enter') rechercher(); });
  }
  const rechercher = () => { location.href = '/archives?n=' + encodeURIComponent(champ ? champ.value : ''); };
  const retrouver = $('[data-testid="retrouver"]');
  if (retrouver) retrouver.addEventListener('click', rechercher);

  // Barre de commandes : les gestes avancés restent sur l'ancien écran complet.
  const classique = '/archives?classique=1';
  ['regles-de-conservation', 'creer-un-paquet-darchive'].forEach((id) => {
    const bouton = $(`[data-testid="${id}"]`);
    if (bouton) bouton.addEventListener('click', () => { location.href = classique; });
  });

  // Volet : fiche du justificatif réellement sélectionné.
  const volet = $('[data-testid="ecran-archives"] aside');
  if (volet) {
    if (!selection) {
      volet.style.display = 'none';
    } else {
      texte($('h2', volet), selection.titre || '—');
      const numero = $('div[style*="Consolas"]', volet);
      texte(numero, selection.numero || '—');
      const paires = $$('div[style*="grid-template-columns:130px"] span', volet);
      const valeurs = [selection.format || '—', selection.empreinte || '—', selection.regle || '—', selection.echeance || '—', selection.gel || 'non'];
      paires.forEach((el, i) => { if (i % 2 === 1 && valeurs[(i - 1) / 2] !== undefined) texte(el, valeurs[(i - 1) / 2]); });
      const lien = selection.document_id > 0 ? '/documents/' + selection.document_id : classique;
      const actions = {
        'ouvrir': lien,
        'certificat-dintegrite': lien + (lien.indexOf('?') === -1 ? '?' : '&') + 'onglet=activite',
        'gel-juridique': classique,
      };
      Object.entries(actions).forEach(([id, url]) => {
        const bouton = $(`[data-testid="${id}"]`);
        if (bouton) bouton.addEventListener('click', () => { location.href = url; });
      });
    }
  }

  // Lot v5-destruction : le quatrième onglet « À détruire » n'est ajouté qu'à l'administration.
  // La route /archives?onglet=destruction revérifie le droit et sert l'écran complet (proposition,
  // confirmation, gel juridique, procès-verbal PDF). Aucun HTML de maquette n'est modifié.
  if (meta.destruction && !$('[data-testid="archives-onglet-destruction"]')) {
    const barre = $('[role="tablist"]');
    if (barre) {
      const lien = document.createElement('a');
      lien.className = 'k-tab';
      lien.href = '/archives?onglet=destruction';
      lien.dataset.testid = 'archives-onglet-destruction';
      lien.textContent = 'À détruire';
      barre.appendChild(lien);
    }
  }

  // Lot v5-destruction (passe correcteur) : la case « tout sélectionner » et le bouton de destruction
  // suivent la sélection réelle du formulaire (les pièces sous gel restent hors sélection). Le
  // consentement est porté par la case `name="confirmation"`, jamais par un champ caché toujours vrai.
  const ongletDestruction = $('[data-testid="destruction-onglet"]');
  if (ongletDestruction) {
    const cases = () => $$('input[name="ids[]"]', ongletDestruction).filter((c) => !c.disabled);
    const tout = $('[data-tout]', ongletDestruction);
    const bouton = $('[data-testid="destruction-ouvrir"]', ongletDestruction);
    const majSelection = () => {
      const liste = cases();
      const choisis = liste.filter((c) => c.checked).length;
      if (tout) {
        tout.checked = liste.length > 0 && choisis === liste.length;
        tout.indeterminate = choisis > 0 && choisis < liste.length;
      }
      if (bouton) bouton.disabled = choisis === 0;
    };
    if (tout) {
      tout.addEventListener('change', () => {
        cases().forEach((c) => { c.checked = tout.checked; });
        majSelection();
      });
    }
    cases().forEach((c) => c.addEventListener('change', majSelection));
    majSelection();
    // Dialogue natif : le bouton ouvre <dialog> une fois la sélection confirmée ; aucun Bootstrap.
    const dialogue = $('[data-testid="modal-destruction"]', ongletDestruction);
    if (dialogue && bouton) {
      bouton.addEventListener('click', () => {
        if (typeof dialogue.showModal === 'function') {
          if (!dialogue.open) dialogue.showModal();
        } else {
          dialogue.setAttribute('open', '');
        }
      });
      $$('[data-fermer-dialogue]', dialogue).forEach((fermer) => {
        fermer.addEventListener('click', () => {
          if (typeof dialogue.close === 'function') dialogue.close();
          else dialogue.removeAttribute('open');
        });
      });
      dialogue.addEventListener('click', (evenement) => {
        if (evenement.target === dialogue) {
          if (typeof dialogue.close === 'function') dialogue.close();
          else dialogue.removeAttribute('open');
        }
      });
    }
  }

  // Le texte de l'etat vide est pose ici, apres le garde-fou : la phrase du gabarit est une
  // valeur de repli de la maquette et serait neutralisee.
  const videExistant = $('[data-testid="archives-vide"]');
  if (videExistant !== null && (Array.isArray(data.arch) ? data.arch : []).length === 0) {
    videExistant.textContent = 'Aucun document scellé : les justificatifs PDF/A apparaîtront ici.';
  }
})();
