/**
 * Mon espace — gestes de l'écran maquette (lot v5-brancher-accueil2).
 *
 * Le gabarit `templates/maquette/pages/MonEspace.twig` garde la composition de la maquette validée.
 * Ce script branche les gestes que la maquette exposait sans destination :
 *
 *   - chaque favori s'ouvre sur sa fiche (`/documents/<id>`) et son étoile le retire RÉELLEMENT
 *     (POST `/favoris/<id>/retirer` avec CSRF, ligne retirée sans quitter l'écran) ;
 *   - chaque vue enregistrée s'ouvre sur la bibliothèque filtrée (`/documents?vue=<id>`) ;
 *     « + Nouvelle vue » mène à l'écran des vues enregistrées ;
 *   - chaque document récent s'ouvre sur sa fiche ;
 *   - « Modifier la page » : la personnalisation EXISTANTE des widgets (disposition serveur par
 *     utilisateur), appliquée aux trois cartes de la maquette.
 *
 * Aucune requête de contenu au chargement : tout est déjà dans `#ged-maquette-valeurs`.
 */
(() => {
  const valeurs = (() => {
    const noeud = document.getElementById('ged-maquette-valeurs');
    if (!noeud) return {};
    try { return JSON.parse(noeud.textContent || '{}'); } catch { return {}; }
  })();
  const meta = valeurs.meta || {};
  const principal = document.querySelector('main');
  if (!principal) return;

  const texte = (valeur) => (valeur === null || valeur === undefined ? '' : String(valeur));
  const testid = (el, nom) => { if (el && nom) el.setAttribute('data-testid', nom); };
  const jeton = () => document.querySelector('meta[name="ged-csrf"]')?.getAttribute('content') || '';
  const memoriserJeton = (valeur) => {
    if (typeof valeur === 'string' && valeur !== '') {
      document.querySelector('meta[name="ged-csrf"]')?.setAttribute('content', valeur);
    }
  };
  const carte = (titre) => [...principal.querySelectorAll('section.k-card')]
    .find((section) => (section.querySelector('h2')?.textContent || '').trim() === titre) || null;

  // ---------------------------------------------------------------- repères des cartes
  Object.entries(meta.cartes || {}).forEach(([titreCarte, id]) => {
    const section = carte(titreCarte);
    if (!section) return;
    section.setAttribute('data-testid', `widget-${id}`);
    section.setAttribute('data-widget', id);
    // Contenu rendu par le serveur : le repère de l'ancien widget (chargement terminé) reste vrai.
    section.setAttribute('data-widget-charge', '1');
  });

  // ---------------------------------------------------------------- favoris
  const sectionFavoris = carte('Favoris');
  if (sectionFavoris) {
    const lignes = [...sectionFavoris.querySelectorAll(':scope > div.k-row')];
    lignes.forEach((ligne, index) => {
      const favori = (meta.favoris || [])[index];
      if (!favori) return;
      ligne.setAttribute('data-testid', `favori-document-${favori.id}`);
      const lien = ligne.querySelector('a');
      if (lien) {
        lien.setAttribute('href', favori.href);
        lien.setAttribute('data-testid', `favori-ouvrir-${favori.id}`);
        // Un titre de favori reste LISIBLE en entier (exigence du lot espace personnel) : il revient
        // à la ligne au lieu d'être coupé par une ellipse. Le titre complet reste aussi dans title=.
        lien.style.whiteSpace = 'normal';
        lien.style.overflowWrap = 'anywhere';
        lien.style.textOverflow = 'clip';
        lien.style.overflow = 'visible';
        lien.style.lineHeight = '17px';
      }
      const etoile = ligne.querySelector('button');
      if (!etoile) return;
      testid(etoile, `favori-retirer-${favori.id}`);
      etoile.setAttribute('aria-label', `Retirer ${favori.titre} des favoris`);
      etoile.setAttribute('type', 'button');
      etoile.addEventListener('click', async () => {
        etoile.disabled = true;
        try {
          const reponse = await fetch(favori.retirer, {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ csrf: jeton() }).toString(),
            credentials: 'same-origin',
          });
          const donnees = await reponse.json().catch(() => null);
          if (!reponse.ok || !donnees || donnees.ok !== true) {
            throw new Error(donnees?.erreur?.cause || `retrait refusé (${reponse.status})`);
          }
          memoriserJeton(donnees.csrf);
          ligne.remove();
          if ([...sectionFavoris.querySelectorAll(':scope > div.k-row')].length === 0) {
            const vide = document.createElement('p');
            vide.setAttribute('data-testid', 'favoris-vide');
            vide.style.cssText = 'margin:0;padding:14px 16px;color:#616161;font-size:13px';
            vide.textContent = 'Ajoutez un favori depuis la fiche d’un document.';
            sectionFavoris.append(vide);
          }
        } catch (erreur) {
          const message = document.createElement('p');
          message.setAttribute('role', 'alert');
          message.setAttribute('data-testid', 'favori-retirer-erreur');
          message.style.cssText = 'margin:0;padding:8px 16px;color:#c4314b;font-size:12px';
          message.textContent = `Retrait du favori impossible : ${erreur.message}`;
          sectionFavoris.append(message);
        }
      });
    });
  }

  // ---------------------------------------------------------------- vues enregistrées
  const sectionVues = carte('Mes vues enregistrées');
  if (sectionVues) {
    const liens = [...sectionVues.querySelectorAll(':scope > a.k-row, :scope > a')];
    liens.forEach((lien, index) => {
      const vue = (meta.vues || [])[index];
      if (!vue) return;
      lien.setAttribute('href', vue.href);
      lien.setAttribute('data-testid', `vue-${vue.id}`);
      lien.setAttribute('title', `Ouvrir la vue ${vue.nom}`);
    });
    const nouvelle = sectionVues.querySelector('button');
    if (nouvelle) {
      nouvelle.setAttribute('aria-expanded', 'false');
      nouvelle.addEventListener('click', () => window.location.assign(texte(meta.nouvelle_vue) || '/vues'));
    }
  }

  // ---------------------------------------------------------------- récents
  // Une miniature peut être valide mais entièrement blanche ou transparente.
  function apercuBlanc(img) {
    const toile = document.createElement('canvas');
    toile.width = toile.height = 64;
    const contexte = toile.getContext('2d');
    if (!contexte) return false;
    contexte.fillStyle = '#fff';
    contexte.fillRect(0, 0, 64, 64);
    contexte.drawImage(img, 0, 0, 64, 64);
    return contexte.getImageData(0, 0, 64, 64).data.every(canal => canal >= 250);
  }

  const sectionRecents = carte('Mes documents récents');
  if (sectionRecents) {
    const liens = [...sectionRecents.querySelectorAll(':scope > div a')];
    liens.forEach((lien, index) => {
      const recent = (meta.recents || [])[index];
      if (!recent) return;
      lien.setAttribute('href', recent.href);
      lien.setAttribute('data-testid', `recent-document-${recent.id}`);
      const vignette = lien.querySelector('span');
      if (!vignette) return;
      const format = vignette.querySelector('strong');
      if (format && recent.extension) {
        format.textContent = recent.extension;
        vignette.dataset.format = recent.extension;
      }
      if (texte(recent.miniature) !== '') {
        const img = document.createElement('img');
        img.alt = `Aperçu de ${recent.titre}`;
        // Conserver le format visible tant que la miniature n’est pas chargée.
        img.addEventListener('load', () => {
          if (apercuBlanc(img)) return;
          vignette.querySelector('svg')?.replaceWith(img);
        });
        img.src = recent.miniature;
      }
    });
  }

  // Les deux listes ont une hauteur bornée dans la maquette : elles défilent DANS leur carte au lieu
  // d'allonger la page quand un utilisateur a beaucoup de favoris ou de vues.
  for (const section of [sectionFavoris, sectionVues]) {
    if (!section) continue;
    section.style.maxHeight = '420px';
    section.style.overflowY = 'auto';
  }

  const etatVide = (section, testId, libelle) => {
    if (!section) return;
    const message = document.createElement('p');
    message.setAttribute('data-testid', testId);
    message.style.cssText = 'margin:0;padding:14px 16px;color:#616161;font-size:13px';
    message.textContent = libelle;
    section.append(message);
  };
  if ((meta.favoris || []).length === 0) {
    etatVide(sectionFavoris, 'favoris-vide', 'Ajoutez un favori depuis la fiche d’un document.');
  }
  if ((meta.vues || []).length === 0) {
    etatVide(sectionVues, 'vues-vide', 'Créez une vue pour retrouver vos recherches.');
  }
  if ((meta.recents || []).length === 0) {
    etatVide(sectionRecents, 'recents-vide', 'Aucun document récent pour le moment.');
  }

  // ---------------------------------------------------------------- personnalisation
  const boutonModifier = principal.querySelector('[data-testid="bouton-modifier-page"]');

  // Barre de commandes de l'ancien « Mon espace » : la maquette validée n'y porte que « Modifier la
  // page » (+ « Nouvelle vue » dans la carte des vues), mais l'écran précédent offrait aussi la
  // bibliothèque et les liens partagés. On les remet à côté (aucune fonction perdue), destinations
  // réelles du fournisseur.
  const lienSecondaire = (href, libelle, nom) => {
    if (!boutonModifier || !href) return;
    const lien = document.createElement('a');
    lien.setAttribute('href', href);
    lien.className = 'k-btn';
    lien.style.textDecoration = 'none';
    lien.textContent = libelle;
    testid(lien, nom);
    boutonModifier.before(lien);
  };
  lienSecondaire(texte(meta.bibliotheque), 'Bibliothèque', 'espace-lien-bibliotheque');
  lienSecondaire(texte(meta.liens_partages), 'Liens partagés', 'espace-lien-partages');

  let disposition = (meta.widgets || []).map((w) => ({ id: String(w.id), taille: String(w.taille), reduit: false }));
  const panneau = construirePanneau();

  function construirePanneau() {
    const boite = document.createElement('section');
    boite.className = 'k-card';
    boite.setAttribute('data-testid', 'catalogue-widgets');
    boite.style.cssText = 'display:none;margin:0;padding:14px 16px;gap:10px';
    const entete = document.createElement('div');
    entete.style.cssText = 'display:flex;align-items:center;gap:8px';
    const titre = document.createElement('h2');
    titre.textContent = 'Personnaliser la page';
    const fermer = document.createElement('button');
    fermer.type = 'button';
    fermer.className = 'k-btn';
    fermer.style.cssText = 'margin-left:auto;height:28px';
    fermer.textContent = 'Fermer';
    testid(fermer, 'catalogue-fermer');
    fermer.addEventListener('click', () => { boite.style.display = 'none'; boutonModifier?.setAttribute('aria-expanded', 'false'); });
    entete.append(titre, fermer);
    const liste = document.createElement('div');
    liste.style.cssText = 'display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:8px';
    (meta.catalogue || []).forEach((widget) => {
      const item = document.createElement('div');
      item.style.cssText = 'display:flex;align-items:center;gap:8px;border:1px solid #f0f0f0;border-radius:6px;padding:8px';
      const choix = document.createElement('input');
      choix.type = 'checkbox';
      choix.setAttribute('data-catalogue-widget', String(widget.id));
      choix.setAttribute('data-testid', `catalogue-ajouter-${widget.id}`);
      choix.style.cssText = 'flex:none;width:16px;height:16px;margin:0';
      const libelle = document.createElement('label');
      libelle.style.cssText = 'display:flex;flex-direction:column;gap:2px;font-size:13px;min-width:0';
      const nom = document.createElement('strong');
      nom.textContent = String(widget.titre);
      const description = document.createElement('span');
      description.style.cssText = 'color:#616161;font-size:12px';
      description.textContent = String(widget.description);
      libelle.append(nom, description);
      const retirer = document.createElement('button');
      retirer.type = 'button';
      retirer.className = 'k-btn';
      retirer.style.cssText = 'margin-left:auto;height:26px;font-size:12px';
      retirer.textContent = 'Retirer';
      testid(retirer, `widget-${widget.id}-retirer`);
      retirer.addEventListener('click', () => basculer(String(widget.id), false));
      choix.addEventListener('change', () => basculer(String(widget.id), choix.checked));
      item.append(choix, libelle, retirer);
      liste.append(item);
    });
    const actions = document.createElement('div');
    actions.style.cssText = 'display:flex;gap:8px;align-items:center';
    const retablir = document.createElement('button');
    retablir.type = 'button';
    retablir.className = 'k-btn';
    retablir.textContent = 'Rétablir par défaut';
    testid(retablir, 'bouton-retablir-page');
    retablir.addEventListener('click', () => enregistrer({ action: 'reinitialiser' }));
    const etat = document.createElement('span');
    etat.setAttribute('role', 'status');
    etat.setAttribute('data-testid', 'catalogue-etat');
    etat.style.cssText = 'font-size:12px;color:#616161';
    actions.append(retablir, etat);
    boite.append(entete, liste, actions);
    principal.append(boite);
    return boite;
  }

  function appliquerDisposition() {
    const presents = new Set(disposition.map((w) => w.id));
    Object.entries(meta.cartes || {}).forEach(([titreCarte, id]) => {
      const section = carte(titreCarte);
      if (!section) return;
      section.style.display = presents.has(String(id)) ? '' : 'none';
    });
    panneau.querySelectorAll('[data-catalogue-widget]').forEach((choix) => {
      choix.checked = presents.has(String(choix.getAttribute('data-catalogue-widget')));
    });
  }

  async function basculer(id, present) {
    const existant = disposition.find((w) => w.id === id);
    if (present && !existant) {
      const definition = (meta.catalogue || []).find((w) => String(w.id) === id);
      disposition.push({ id, taille: String(definition?.tailles?.[0] || '1-2'), reduit: false });
    } else if (!present && existant) {
      disposition = disposition.filter((w) => w.id !== id);
    } else {
      return;
    }
    appliquerDisposition();
    await enregistrer({ widgets: JSON.stringify(disposition) });
  }

  async function enregistrer(champs) {
    const etat = panneau.querySelector('[data-testid="catalogue-etat"]');
    try {
      const reponse = await fetch(texte(meta.disposition_url), {
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ csrf: jeton(), ...champs }).toString(),
        credentials: 'same-origin',
      });
      const donnees = await reponse.json().catch(() => null);
      if (!reponse.ok || !donnees || donnees.ok !== true) {
        throw new Error(donnees?.erreur?.cause || `enregistrement refusé (${reponse.status})`);
      }
      memoriserJeton(donnees.csrf);
      if (champs.action === 'reinitialiser') {
        window.location.reload();
        return;
      }
      disposition = (donnees.widgets || []).map((w) => ({ id: String(w.id), taille: String(w.taille), reduit: false }));
      appliquerDisposition();
      if (etat) etat.textContent = 'Page enregistrée.';
    } catch (erreur) {
      if (etat) etat.textContent = `Personnalisation impossible : ${erreur.message}`;
    }
  }

  if (boutonModifier) {
    boutonModifier.setAttribute('aria-expanded', 'false');
    boutonModifier.addEventListener('click', () => {
      // Le bouton OUVRE la personnalisation (le panneau se referme par « Fermer »), comme avant.
      panneau.style.display = '';
      boutonModifier.setAttribute('aria-expanded', 'true');
      panneau.scrollIntoView({ block: 'nearest' });
    });
  }
  appliquerDisposition();
})();
