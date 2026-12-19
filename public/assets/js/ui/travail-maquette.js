/**
 * Liste unique « À traiter » : gestes communs à l'accueil et à la page /a-traiter.
 *
 *  - filtres en puces Tout / À classer / À approuver (compteurs rendus par le serveur) ;
 *  - Valider / Corriger un classement, Approuver / Refuser une étape (motif obligatoire) ;
 *  - clic sur une ligne de l'accueil : aperçu et correction DANS le panneau, sans quitter la page.
 *
 * Aucun littéral de donnée : tout vient du DOM rendu par le serveur (`data-*`, `meta.types`).
 */
(() => {
  const racine = document.querySelector('[data-testid="ecran-accueil"], [data-testid="ecran-a-traiter"]');
  if (!racine) return;

  const $ = (selecteur, portee = document) => portee.querySelector(selecteur);
  const $$ = (selecteur, portee = document) => [...portee.querySelectorAll(selecteur)];
  const texte = (valeur) => (valeur === null || valeur === undefined ? '' : String(valeur));
  const jeton = () => document.querySelector('meta[name="ged-csrf"]')?.getAttribute('content') || '';

  const poster = (url, champs) => fetch(url, {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/x-www-form-urlencoded',
      'X-CSRF-Token': jeton(),
      'X-Ged-Reponse': 'json',
    },
    body: new URLSearchParams({ csrf: jeton(), ...champs }).toString(),
    credentials: 'same-origin',
    redirect: 'follow',
  });

  const cause = async (reponse) => {
    try {
      const donnees = await reponse.json();
      if (donnees && typeof donnees.cause === 'string' && donnees.cause !== '') return donnees.cause;
      if (donnees && donnees.erreur && typeof donnees.erreur.cause === 'string') return donnees.erreur.cause;
    } catch { /* réponse non JSON : le statut est nommé ci-dessous */ }
    return `action refusée (${reponse.status})`;
  };

  const montrerErreur = (documentId, message) => {
    const zone = racine.querySelector(`[data-testid="travail-erreur-${documentId}"]`);
    if (!zone) return;
    zone.textContent = message;
    zone.hidden = message === '';
  };

  // ---------------------------------------------------------------- filtres Tout / À classer / À approuver
  const listes = $$('[data-testid="accueil-travail-liste"], [data-testid="file-a-traiter"]', racine);
  const appliquerFiltre = (famille) => {
    for (const liste of listes) {
      for (const ligne of $$('[data-famille]', liste)) {
        ligne.hidden = famille !== 'tout' && ligne.getAttribute('data-famille') !== famille;
      }
    }
    for (const bouton of $$('[data-filtre-travail]', racine)) {
      const actif = bouton.getAttribute('data-filtre-travail') === famille;
      bouton.classList.toggle('kg-chip--actif', actif);
      bouton.setAttribute('aria-pressed', String(actif));
    }
  };
  for (const bouton of $$('[data-filtre-travail]', racine)) {
    bouton.addEventListener('click', () => appliquerFiltre(bouton.getAttribute('data-filtre-travail') || 'tout'));
  }

  // ---------------------------------------------------------------- aperçu et correction (accueil)
  const panneau = $('[data-testid="accueil-apercu-panel"]', racine);
  const zoneApercu = $('[data-testid="accueil-apercu-zone"]', racine);
  const blocCorrection = $('[data-testid="accueil-correction"]', racine);

  const ligneDepuis = (element) => {
    if (!element) return null;
    return element.closest('[data-document]') || null;
  };
  const lienDepuis = (ligne) => (ligne ? $('a[data-testid^="accueil-document-"]', ligne) : null);

  const afficherApercu = (ligne, avecCorrection) => {
    if (!panneau || !zoneApercu || !ligne) return;
    const lien = lienDepuis(ligne);
    if (!lien) return;
    panneau.hidden = false;
    panneau.dataset.document = lien.getAttribute('data-testid')?.replace('accueil-document-', '') || '';
    panneau.dataset.validerUrl = lien.getAttribute('data-valider-url') || '';
    const titre = $('[data-testid="accueil-apercu-titre"]', panneau);
    if (titre) titre.textContent = lien.getAttribute('data-titre') || '';
    const meta = $('[data-testid="accueil-apercu-meta"]', panneau);
    if (meta) {
      const morceaux = [
        lien.getAttribute('data-emetteur') || '',
        lien.getAttribute('data-date') || '',
        lien.getAttribute('data-type') || '',
        lien.getAttribute('data-montant') || '',
        lien.getAttribute('data-dossier') || '',
      ].filter((v) => v !== '' && v !== '—');
      meta.textContent = morceaux.join(' · ');
    }
    const fiche = $('[data-testid="accueil-apercu-fiche"]', panneau);
    if (fiche) {
      fiche.setAttribute('href', lien.getAttribute('href') || '/a-traiter');
      fiche.textContent = 'Ouvrir la fiche';
    }

    const url = lien.getAttribute('data-apercu-url') || '';
    const categorie = lien.getAttribute('data-apercu-categorie') || '';
    const pages = parseInt(lien.getAttribute('data-apercu-pages') || '1', 10) || 1;
    zoneApercu.replaceChildren();
    if (url === '') {
      const absence = document.createElement('p');
      absence.className = 'kg-fs-12px kg-c-var-kg-text-2';
      absence.setAttribute('data-testid', 'accueil-apercu-indisponible');
      absence.textContent = 'Aperçu indisponible pour ce format.';
      zoneApercu.append(absence);
    } else if (categorie === 'image') {
      const image = document.createElement('img');
      image.className = 'visionneuse-image';
      image.setAttribute('data-testid', 'accueil-apercu-image');
      image.alt = `Aperçu de ${lien.getAttribute('data-titre') || 'document'}`;
      image.src = url;
      image.addEventListener('error', () => {
        const absence = document.createElement('p');
        absence.className = 'kg-fs-12px kg-c-var-kg-text-2';
        absence.setAttribute('data-testid', 'accueil-apercu-indisponible');
        absence.textContent = 'Aperçu indisponible : image illisible.';
        zoneApercu.replaceChildren(absence);
      });
      zoneApercu.append(image);
    } else {
      const visionneuse = document.createElement('div');
      visionneuse.className = 'apercu-doc visionneuse doc';
      visionneuse.setAttribute('data-visionneuse', '');
      visionneuse.setAttribute('data-testid', 'accueil-apercu-visionneuse');
      visionneuse.setAttribute('data-src', url);
      visionneuse.setAttribute('data-categorie', categorie || 'pdf');
      visionneuse.setAttribute('data-pages', String(pages));
      visionneuse.setAttribute('data-titre', lien.getAttribute('data-titre') || '');
      visionneuse.setAttribute('data-message', '');
      const lu = document.createElement('span');
      lu.className = 'apercu-doc-lu';
      lu.setAttribute('data-testid', 'visionneuse-page');
      lu.textContent = `page 1 / ${pages}`;
      const zone = document.createElement('div');
      zone.className = 'apercu-doc-pages visionneuse-pages';
      zone.setAttribute('data-testid', 'visionneuse-pages');
      zone.tabIndex = 0;
      const chargement = document.createElement('p');
      chargement.className = 'apercu-doc-chargement visionneuse-chargement';
      chargement.textContent = 'Chargement de l’aperçu…';
      zone.append(chargement);
      visionneuse.append(lu, zone);
      zoneApercu.append(visionneuse);
      if (typeof window.gedInitialiserVisionneuses === 'function') {
        window.gedInitialiserVisionneuses(zoneApercu);
      }
    }

    if (blocCorrection) {
      if (!avecCorrection) {
        blocCorrection.hidden = true;
      } else {
        remplirCorrection(lien);
        blocCorrection.hidden = false;
      }
    }
  };

  const remplirCorrection = (lien) => {
    if (!blocCorrection) return;
    const valeurs = {
      type: lien.getAttribute('data-champs-type') || '',
      emetteur: lien.getAttribute('data-champs-emetteur') || '',
      date: lien.getAttribute('data-champs-date') || '',
      montant: lien.getAttribute('data-champs-montant') || '',
      dossier: lien.getAttribute('data-champs-dossier') || '',
      titre: lien.getAttribute('data-champs-titre') || '',
    };
    const select = $('[data-champ-correction="type"]', blocCorrection);
    if (select) {
      const valeur = valeurs.type;
      if (valeur !== '' && ![...select.options].some((option) => option.value === valeur)) {
        const option = document.createElement('option');
        option.value = valeur;
        option.textContent = valeur;
        select.append(option);
      }
      select.value = valeur;
    }
    for (const champ of $$('[data-champ-correction]', blocCorrection)) {
      const nom = champ.getAttribute('data-champ-correction');
      if (nom && nom !== 'type' && champ instanceof HTMLInputElement) {
        champ.value = valeurs[nom] || '';
      }
    }
    const erreur = $('[data-testid="accueil-correction-erreur"]', blocCorrection);
    if (erreur) { erreur.textContent = ''; erreur.hidden = true; }
  };

  if (panneau) {
    $('[data-testid="accueil-apercu-fermer"]', panneau)?.addEventListener('click', () => {
      panneau.hidden = true;
      if (blocCorrection) blocCorrection.hidden = true;
    });
    $('[data-testid="accueil-correction-annuler"]', panneau)?.addEventListener('click', () => {
      if (blocCorrection) blocCorrection.hidden = true;
    });
    $('[data-travail-action="correction-valider"]', panneau)?.addEventListener('click', async () => {
      if (!blocCorrection) return;
      const url = panneau.dataset.validerUrl || '';
      if (url === '') return;
      const valeurs = {};
      for (const champ of $$('[data-champ-correction]', blocCorrection)) {
        const nom = champ.getAttribute('data-champ-correction');
        if (nom) valeurs[nom] = champ.value;
      }
      const erreur = $('[data-testid="accueil-correction-erreur"]', panneau);
      try {
        const reponse = await poster(url, valeurs);
        if (!reponse.ok) throw new Error(await cause(reponse));
        window.location.reload();
      } catch (e) {
        if (erreur) { erreur.textContent = e instanceof Error ? e.message : String(e); erreur.hidden = false; }
      }
    });
  }

  for (const lien of $$('a[data-testid^="accueil-document-"]', racine)) {
    lien.addEventListener('click', (evenement) => {
      if (evenement.ctrlKey || evenement.metaKey || evenement.shiftKey || evenement.altKey) return;
      evenement.preventDefault();
      afficherApercu(ligneDepuis(lien), false);
    });
  }

  // ---------------------------------------------------------------- actions Valider / Corriger / Approuver / Refuser
  for (const bouton of $$('[data-travail-action]', racine)) {
    bouton.addEventListener('click', async (evenement) => {
      const action = bouton.getAttribute('data-travail-action') || '';
      const documentId = bouton.getAttribute('data-document') || '';
      const ligne = ligneDepuis(bouton) || bouton.closest('[data-famille]');
      if (action === 'corriger') {
        evenement.preventDefault();
        const lien = ligne ? lienDepuis(ligne) : null;
        if (lien) afficherApercu(ligne, true);
        return;
      }
      if (action === 'refuser') {
        evenement.preventDefault();
        const bloc = racine.querySelector(`[data-testid="travail-refus-form-${documentId}"]`);
        if (bloc) {
          bloc.hidden = false;
          montrerErreur(documentId, '');
          $('input', bloc)?.focus();
        }
        return;
      }
      if (action === 'refus-annuler') {
        evenement.preventDefault();
        const bloc = racine.querySelector(`[data-testid="travail-refus-form-${documentId}"]`);
        if (bloc) {
          bloc.hidden = true;
          const champ = $('input', bloc);
          if (champ) champ.value = '';
        }
        montrerErreur(documentId, '');
        return;
      }
      if (action === 'refus-confirmer') {
        evenement.preventDefault();
        const bloc = racine.querySelector(`[data-testid="travail-refus-form-${documentId}"]`);
        const champ = bloc ? $('input', bloc) : null;
        const motif = champ ? champ.value.trim() : '';
        if (motif === '') {
          montrerErreur(documentId, 'Le motif du refus est obligatoire.');
          champ?.focus();
          return;
        }
        montrerErreur(documentId, '');
        const vers = bouton.getAttribute('data-vers-refus') || '';
        if (vers === '') return;
        try {
          const reponse = await poster('/workflows/transitions', {
            document_id: documentId, vers, refus: '1', motif,
          });
          if (!reponse.ok) throw new Error(await cause(reponse));
          window.location.reload();
        } catch (e) {
          montrerErreur(documentId, e instanceof Error ? e.message : String(e));
        }
        return;
      }
      if (action === 'approuver') {
        evenement.preventDefault();
        montrerErreur(documentId, '');
        const vers = bouton.getAttribute('data-vers') || '';
        if (vers === '') return;
        try {
          const reponse = await poster('/workflows/transitions', { document_id: documentId, vers });
          if (!reponse.ok) throw new Error(await cause(reponse));
          window.location.reload();
        } catch (e) {
          montrerErreur(documentId, e instanceof Error ? e.message : String(e));
        }
        return;
      }
      if (action === 'valider') {
        evenement.preventDefault();
        montrerErreur(documentId, '');
        const lien = ligne ? lienDepuis(ligne) : null;
        const url = bouton.getAttribute('data-url') || (lien ? lien.getAttribute('data-valider-url') : '') || '';
        if (url === '') return;
        const champs = lien ? {
          type: lien.getAttribute('data-champs-type') || '',
          emetteur: lien.getAttribute('data-champs-emetteur') || '',
          date: lien.getAttribute('data-champs-date') || '',
          montant: lien.getAttribute('data-champs-montant') || '',
          dossier: lien.getAttribute('data-champs-dossier') || '',
          titre: lien.getAttribute('data-champs-titre') || '',
        } : {};
        try {
          const reponse = await poster(url, champs);
          if (!reponse.ok) throw new Error(await cause(reponse));
          window.location.reload();
        } catch (e) {
          montrerErreur(documentId, e instanceof Error ? e.message : String(e));
        }
      }
    });
  }
})();
