/**
 * Dépôt surveillé — gestes de l'écran transposé (lot v5-brancher-admin1).
 *
 * Suspendre / reprendre la veille, ouvrir le réglage d'une source, enregistrer
 * la source et tester maintenant. Les gestes absents du gabarit (relevé complet,
 * vérification de la garantie, export, journal détaillé) restent accessibles par
 * les boutons ajoutés ici et par l'ancien écran (`?classique=1`).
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
  const poster = (action, champs = {}) => {
    const formulaire = document.createElement('form');
    formulaire.method = 'post';
    formulaire.action = action;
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

  const sources = Array.isArray(valeurs.sources) ? valeurs.sources : [];
  const premiereSource = sources[0] || {};
  // La ligne sélectionnée porte la surbrillance de la maquette ; à défaut, la première.
  const sourceChoisie = sources.find((s) => String(s.style || '').includes('#ebf3fc')) || premiereSource;
  const idChoisi = String(sourceChoisie.style || '').match(/--ged-source:([^;]*)/)?.[1] || '';
  const veilleActive = String(premiereSource.style || '').includes('--ged-veille:1');
  const statut = [...principal.querySelectorAll('span')].find((s) => (s.textContent || '').includes('Veille active')
    || (s.textContent || '').includes('Veille suspendue'));
  if (statut) {
    statut.textContent = (veilleActive ? '● Veille active' : '● Veille suspendue')
      + ' · dernier passage ' + String(premiereSource.dernier || '—');
  }

  // ---------------------------------------------------------------- messages d'état
  const parametres = new URL(window.location.href).searchParams;
  const erreur = parametres.get('erreur');
  const fait = parametres.get('fait');
  if (erreur || fait) {
    const message = document.createElement('div');
    message.setAttribute('role', erreur ? 'alert' : 'status');
    message.setAttribute('data-testid', erreur ? 'depot-fileserver-erreur' : 'depot-fileserver-message');
    message.textContent = erreur || ({
      scanner: 'Relevé terminé.', verifier: 'Garantie vérifiée.', exporter: 'Arborescence classique exportée.',
      deposer: 'Fichier(s) déposé(s).', source: 'Source enregistrée.', 'veille-suspendue': 'Veille suspendue.',
      'veille-reprise': 'Veille reprise.',
    }[fait] || fait);
    message.style.cssText = 'margin:10px 20px;padding:8px 12px;border-radius:4px;font-size:13px;'
      + (erreur ? 'background:#fdf3f4;color:#b10e1c' : 'background:#f1faf1;color:#0e700e');
    principal.prepend(message);
  }

  // ---------------------------------------------------------------- barre de titre
  const suspendre = bouton('Suspendre');
  testid(suspendre, 'depot-veille-basculer');
  suspendre?.addEventListener('click', () => poster('/depot-fileserver/veille', {
    action: veilleActive ? 'suspendre' : 'reprendre',
  }));

  const nouvelleSource = bouton('+ Source');
  testid(nouvelleSource, 'depot-source-nouvelle');
  nouvelleSource?.addEventListener('click', () => {
    principal.querySelector('aside input')?.focus();
  });

  // Les fonctions de l'ancien écran absentes du gabarit restent atteignables.
  const barre = suspendre?.parentElement || principal.firstElementChild;
  const ajouterAction = (libelle, id, geste) => {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'k-btn';
    b.textContent = libelle;
    b.setAttribute('data-testid', id);
    b.addEventListener('click', geste);
    (barre || principal).appendChild(b);
  };
  ajouterAction('Relever maintenant', 'depot-fileserver-scanner', () => poster('/depot-fileserver/scanner', { confirmation: '1' }));
  ajouterAction('Vérifier la garantie', 'depot-fileserver-verifier', () => poster('/depot-fileserver/verifier', { confirmation: '1' }));
  ajouterAction('Exporter', 'depot-fileserver-exporter', () => poster('/depot-fileserver/exporter', { confirmation: '1' }));
  ajouterAction('Ancien écran', 'depot-fileserver-classique', () => naviguer('/depot-fileserver?classique=1'));

  // ---------------------------------------------------------------- sources et reçus
  const lignesSources = [...principal.querySelectorAll('.k-row')].filter((l) => l.style.getPropertyValue('--ged-source'));
  lignesSources.forEach((ligne, index) => {
    const id = ligne.style.getPropertyValue('--ged-source').trim() || String(index + 1);
    testid(ligne, 'depot-source-' + id);
    ligne.style.cursor = 'pointer';
    ligne.addEventListener('click', () => naviguer('/depot-fileserver?source=' + encodeURIComponent(id)));
  });

  const tableRecus = [...principal.querySelectorAll('.k-row')].find((l) => !l.style.getPropertyValue('--ged-source'));
  testid(tableRecus?.parentElement, 'depot-derniers');

  // ---------------------------------------------------------------- volet de réglage
  const volet = principal.querySelector('aside');
  if (volet) {
    // Le contrat ne porte pas le détail du volet : on affiche au moins le nom et le
    // dossier RÉELS de la source sélectionnée, jamais des valeurs de maquette.
    if (sourceChoisie.nom) {
      const titre = volet.querySelector('h2');
      if (titre) titre.textContent = 'Source « ' + sourceChoisie.nom + ' »';
    }
    const dossier = volet.querySelector('input');
    if (dossier && sourceChoisie.chemin) dossier.value = String(sourceChoisie.chemin);

    const enregistrer = [...volet.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === 'Enregistrer');
    testid(enregistrer, 'depot-source-enregistrer');
    enregistrer?.addEventListener('click', () => {
      // Les autres champs du volet restent ceux de la maquette (le contrat ne les
      // expose pas). Enregistrer ces valeurs inventées écraserait la vraie source :
      // on mène donc au formulaire réel de la source sélectionnée.
      naviguer('/depot-fileserver?classique=1'
        + (idChoisi !== '' ? '&source=' + encodeURIComponent(idChoisi) : ''));
    });

    const tester = [...volet.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === 'Tester maintenant');
    testid(tester, 'depot-fileserver-tester');
    tester?.addEventListener('click', () => poster('/depot-fileserver/scanner', { confirmation: '1' }));
  }

  // Le compteur du rail porte la classe lue par les parcours (badge réel du compte).
  // Ingestion — v5-courrier-oauth : accéder aux comptes depuis l'adresse de dépôt.
  const voletCourrier = principal.querySelector('aside');
  if (voletCourrier) {
    const lien = document.createElement('a');
    lien.href = '/courrier';
    lien.className = 'btn btn-outline-secondary';
    lien.dataset.testid = 'depot-courrier-oauth';
    lien.textContent = 'Adresse e-mail · Microsoft 365 / Gmail';
    voletCourrier.appendChild(lien);
  }

  for (const badge of document.querySelectorAll('nav.rail a > span:last-child')) {
    if ((badge.textContent || '').trim() !== '') badge.classList.add('compte');
  }

  principal.setAttribute('data-ecran', 'depot-fileserver');
})();
