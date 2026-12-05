/**
 * Workflows — gestes de l'écran transposé (lot v5-brancher-admin1).
 *
 * Approuver / refuser une tâche par la route réelle `POST /workflows/transitions`
 * (le jeton CSRF et l'identifiant du document viennent des valeurs du serveur).
 * L'éditeur, le catalogue, l'administration et l'installation de gabarits
 * restent accessibles par l'ancien écran (`?classique=1`).
 */
(() => {
  const valeurs = (() => {
    const noeud = document.getElementById('ged-maquette-valeurs');
    if (!noeud) return {};
    try { return JSON.parse(noeud.textContent || '{}'); } catch { return {}; }
  })();
  const csrf = document.querySelector('meta[name="ged-csrf"]')?.getAttribute('content') || '';
  const principal = document.querySelector('main');
  if (!principal) return;

  const boutons = () => [...principal.querySelectorAll('button')];
  const bouton = (texte) => boutons().find((b) => (b.textContent || '').trim().startsWith(texte));
  const testid = (el, nom) => { if (el && nom && !el.hasAttribute('data-testid')) el.setAttribute('data-testid', nom); };
  const naviguer = (url) => { window.location.assign(url); };

  const poster = (champs) => {
    const formulaire = document.createElement('form');
    formulaire.method = 'post';
    formulaire.action = '/workflows/transitions';
    formulaire.style.display = 'none';
    const ajouter = (nom, valeur) => {
      const champ = document.createElement('input');
      champ.type = 'hidden';
      champ.name = nom;
      champ.value = valeur;
      formulaire.appendChild(champ);
    };
    ajouter('csrf', csrf);
    for (const [nom, valeur] of Object.entries(champs)) ajouter(nom, String(valeur));
    document.body.appendChild(formulaire);
    formulaire.submit();
  };

  const valeurStyle = (el, nom) => (el?.style?.getPropertyValue(nom) || '').trim();

  // ---------------------------------------------------------------- en-tête et onglets
  // « + Nouveau circuit » est un lien de la maquette (pas un bouton) : on le cherche
  // parmi les liens ET les boutons, sinon il garderait `Concepteur.dc.html`.
  const nouveau = [...principal.querySelectorAll('a, button')]
    .find((e) => (e.textContent || '').trim().startsWith('+ Nouveau circuit'));
  testid(nouveau, 'action-ouvrir-creation');
  if (nouveau) {
    nouveau.setAttribute('href', '/workflows?classique=1');
    nouveau.addEventListener('click', (evenement) => {
      evenement.preventDefault();
      naviguer('/workflows?classique=1');
    });
  }

  const tachesReelles = (valeurs.taches || []).length;
  const circuitsReels = (valeurs.circuits || []).length;
  const onglets = [
    ['Mes tâches', '', 'onglet-taches', tachesReelles],
    ['Suivis par moi', '/workflows?classique=1', 'onglet-suivis', tachesReelles],
    ['Circuits', '', 'onglet-circuits', circuitsReels],
  ];
  for (const [libelle, url, id, compte] of onglets) {
    const onglet = boutons().find((b) => (b.textContent || '').trim().startsWith(libelle));
    testid(onglet, id);
    if (onglet) onglet.textContent = libelle + ' (' + compte + ')';
    if (onglet && url !== '') onglet.addEventListener('click', () => naviguer(url));
  }

  // ---------------------------------------------------------------- tâches
  const taches = (valeurs.taches || []);
  const lignesTaches = [...principal.querySelectorAll('div')].filter((d) => {
    const style = d.getAttribute('style') || '';
    return style.includes('display:flex') && style.includes('padding:14px 20px') && d.querySelector('button');
  });

  lignesTaches.forEach((ligne, index) => {
    const tache = taches[index] || {};
    testid(ligne, 'workflow-tache-' + (index + 1));
    const docId = valeurStyle(ligne, '--ged-doc');
    const vers = valeurStyle(ligne, '--ged-vers');
    const versRefus = valeurStyle(ligne, '--ged-vers-refus');

    const lien = ligne.querySelector('a[href="Fiche.dc.html"]');
    if (lien && docId !== '') {
      lien.href = '/documents/' + docId;
      lien.setAttribute('data-testid', 'workflow-document-' + (index + 1));
    }

    const approuver = [...ligne.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === 'Approuver');
    testid(approuver, 'workflow-approuver-' + (index + 1));
    approuver?.addEventListener('click', (evenement) => {
      evenement.preventDefault();
      if (docId !== '' && vers !== '') poster({ document_id: docId, vers });
    });

    const refuser = [...ligne.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === 'Refuser');
    testid(refuser, 'workflow-refuser-' + (index + 1));
    refuser?.addEventListener('click', (evenement) => {
      evenement.preventDefault();
      if (docId !== '' && versRefus !== '') poster({ document_id: docId, vers: versRefus });
    });

    const plus = [...ligne.querySelectorAll('button')].find((b) => (b.getAttribute('aria-label') || '') === 'Plus');
    testid(plus, 'workflow-menu-' + (index + 1));
    plus?.addEventListener('click', () => naviguer('/workflows?classique=1'));
    if (tache.coul) ligne.style.borderLeft = '0';
  });

  // ---------------------------------------------------------------- circuits
  // Seules les LIGNES de circuit de la maquette portent la classe `k-row` : le lien
  // « + Nouveau circuit » ci-dessus ne doit pas recevoir un identifiant de circuit.
  const circuits = [...principal.querySelectorAll('a.k-row[href="Concepteur.dc.html"]')];
  circuits.forEach((lien, index) => {
    testid(lien, 'circuit-' + (index + 1));
    lien.href = '/workflows?classique=1';
    lien.addEventListener('click', (evenement) => {
      evenement.preventDefault();
      naviguer('/workflows?classique=1');
    });
  });

  // ---------------------------------------------------------------- volet de suivi
  const volet = principal.querySelector('aside');
  testid(volet, 'workflow-suivi');
  if (volet) {
    const premiere = taches[0] || {};
    const titreVolet = volet.querySelector('h2');
    if (titreVolet) titreVolet.textContent = premiere.doc || 'Aucune tâche en cours';
    const sousTitre = [...volet.querySelectorAll('div')].find((d) => (d.textContent || '').startsWith('Circuit «'));
    if (sousTitre) sousTitre.textContent = premiere.circuit ? 'Circuit « ' + premiere.circuit + ' »' : 'Aucun circuit à suivre';
    const docId = String((premiere.style || '').match(/--ged-doc:(\d+)/)?.[1] || '');
    const vers = String((premiere.style || '').match(/--ged-vers:([^;]*)/)?.[1] || '');
    const versRefus = String((premiere.style || '').match(/--ged-vers-refus:([^;]*)/)?.[1] || '');
    const commentaire = volet.querySelector('textarea');

    const approuver = [...volet.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === 'Approuver');
    testid(approuver, 'workflow-suivi-approuver');
    approuver?.addEventListener('click', () => {
      if (docId !== '' && vers !== '') poster({ document_id: docId, vers, commentaire: commentaire?.value || '' });
    });

    const refuser = [...volet.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === 'Refuser');
    testid(refuser, 'workflow-suivi-refuser');
    refuser?.addEventListener('click', () => {
      if (docId !== '' && versRefus !== '') poster({ document_id: docId, vers: versRefus, commentaire: commentaire?.value || '' });
    });

    const deleguer = [...volet.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === 'Déléguer');
    testid(deleguer, 'workflow-suivi-deleguer');
    deleguer?.addEventListener('click', () => naviguer('/workflows?classique=1'));
  }

  // Les fonctions absentes du gabarit restent joignables par un lien nommé.
  const retour = document.createElement('a');
  retour.href = '/workflows?classique=1';
  retour.textContent = 'Éditeur et administration des workflows';
  retour.setAttribute('data-testid', 'workflow-lien-classique');
  retour.style.cssText = 'display:inline-block;margin:8px 20px;font-size:13px;color:#0f6cbd';
  principal.appendChild(retour);

  // Le compteur du rail porte la classe lue par les parcours (badge réel du compte).
  for (const badge of document.querySelectorAll('nav.rail a > span:last-child')) {
    if ((badge.textContent || '').trim() !== '') badge.classList.add('compte');
  }

  principal.setAttribute('data-ecran', 'workflows');
})();
