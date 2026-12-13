/**
 * Gestes de l'écran À traiter de la maquette (lot v5-brancher-traiter).
 *
 * Le gabarit porte les données, les routes et les data-testid ; ce
 * fichier porte les GESTES, jamais le balisage :
 *   - filtres (Tous, Factures, …) et pièces de la file : navigation par `data-url` ;
 *   - sélection de lignes : compteur de la commande « Valider la sélection » ;
 *   - validation d'une pièce, validation de lot (formulaires réels + CSRF) ;
 *   - clavier : ↓↑ naviguer, → / S passer, Entrée valider (hors saisie) ;
 *   - « Pourquoi ? » : amener l'aperçu sur la page et surligner la zone lue.
 *
 * Aucune donnée n'est inventée : une justification sans coordonnées nomme son
 * absence au lieu de dessiner une position fausse.
 */

document.documentElement.dataset.gedJs = '1';

const racine = document.querySelector('[data-testid="ecran-a-traiter"]');
if (racine) {
  const $ = (sel, r = document) => r.querySelector(sel);
  const $$ = (sel, r = document) => [...r.querySelectorAll(sel)];

  /**
   * Premier champ qui EMPÊCHE la validation, dans l'ordre où l'utilisateur le rencontre. Les deux
   * exceptions explicites (émetteur inconnu, sans date) lèvent leur champ obligatoire : c'est le
   * serveur qui les accepte et les trace, jamais une bulle du navigateur.
   */
  const premierChampManquant = (formulaire) => {
    const exception = (testid) => {
      const case_ = formulaire.querySelector('[data-testid="' + testid + '"]');
      return case_ instanceof HTMLInputElement && case_.checked;
    };
    const champ = (testid) => {
      const element = formulaire.querySelector('[data-testid="' + testid + '"]');
      return element instanceof HTMLInputElement || element instanceof HTMLSelectElement ? element : null;
    };
    const type = champ('champ-type');
    if (type && type.value.trim() === '') return type;
    const emetteur = champ('champ-emetteur');
    if (emetteur && emetteur.value.trim() === '' && !exception('exception-emetteur-inconnu')) return emetteur;
    const date = champ('champ-date');
    if (date && date.value.trim() === '' && !exception('exception-sans-date')) return date;

    return null;
  };

  // Le résumé porte l'état du contrôle, comme la ligne compacte de l'ancien écran mobile.
  const resume = $('[data-testid="resume-proposition"]');
  if (resume && !/à contrôler/i.test(resume.textContent || '')) {
    resume.textContent = (resume.textContent || '').trim() + ' · à contrôler';
  }

  // Geste conservé de l'écran historique : « Corriger » ramène au premier champ de la proposition.
  const formulaireValidation = $('[data-testid="formulaire-validation"]');
  if (formulaireValidation && !$('[data-testid="action-corriger"]')) {
    const corriger = document.createElement('button');
    corriger.type = 'button';
    corriger.className = 'k-btn';
    corriger.dataset.testid = 'action-corriger';
    corriger.textContent = 'Corriger';
    corriger.addEventListener('click', () => {
      // Constat 8 : « Corriger » amenait au TYPE et le volet défilait jusqu'en bas, cachant
      // « Valider ». On ouvre directement le premier champ qui BLOQUE la validation, sans perdre
      // les boutons (rendus collants juste après).
      const incomplet = premierChampManquant(formulaireValidation);
      if (incomplet instanceof HTMLElement) {
        incomplet.focus({ preventScroll: false });
        incomplet.scrollIntoView({ block: 'center', behavior: 'smooth' });
      }
    });
    formulaireValidation.prepend(corriger);

    // Barre d'actions COLLANTE en haut du volet : après une correction, « Valider et suivant » reste
    // visible quel que soit le défilement (exigence d'Olivier : jamais besoin de défiler).
    const actions = formulaireValidation.querySelector('.kg-atraiter-actions');
    // Sur téléphone (≤ 900 px), la feuille de style FIXE déjà la barre en bas de l'écran : un style posé ici
    // l'emporterait et la renverrait sous la pièce, hors de l'écran (parcours mobile iPhone 13).
    if (actions instanceof HTMLElement && !window.matchMedia('(max-width: 900px)').matches) {
      actions.style.cssText += ';position:sticky;top:0;z-index:2;background:var(--kg-surface,#fff);'
        + 'padding:6px 0;border-bottom:1px solid var(--kg-border,#e0e0e0)';
    }

    // Validation en FRANÇAIS, jamais la bulle native du navigateur : on nomme le champ qui manque,
    // on l'ouvre et on laisse l'utilisateur cocher l'exception quand elle existe.
    formulaireValidation.setAttribute('novalidate', '');
    formulaireValidation.addEventListener('submit', (evenement) => {
      const manquant = premierChampManquant(formulaireValidation);
      if (manquant === null) return;
      evenement.preventDefault();
      const refus = formulaireValidation.querySelector('[data-testid="refus-validation"]');
      if (refus instanceof HTMLElement) {
        refus.textContent = manquant.dataset.testid === 'champ-emetteur'
          ? 'Indiquez l’émetteur, ou cochez « Émetteur inconnu » juste en dessous.'
          : (manquant.dataset.testid === 'champ-date'
            ? 'Indiquez la date du document, ou cochez « Sans date » juste en dessous.'
            : 'Choisissez un type avant de valider.');
        refus.hidden = false;
      }
      manquant.focus();
      manquant.scrollIntoView({ block: 'center', behavior: 'smooth' });
    });
  }

  // Au téléphone, la file est un compteur replié (comme l'ancien écran), pas une colonne fixe.
  const blocFile = $('[data-testid="bloc-file"]');
  const fileListe = $('[data-testid="file-a-traiter"]');
  if (blocFile && fileListe && window.matchMedia('(max-width: 768px)').matches) {
    const repli = document.createElement('button');
    repli.type = 'button';
    repli.dataset.testid = 'file-repli';
    const nombre = fileListe.querySelectorAll('[data-testid^="file-item-"]').length;
    repli.textContent = 'File (' + nombre + ')';
    repli.style.cssText = 'display:block;width:100%;padding:10px 12px;background:#f5f5f5;border:0;border-bottom:1px solid #e0e0e0;text-align:left;font-weight:600';
    fileListe.hidden = true;
    repli.addEventListener('click', () => { fileListe.hidden = !fileListe.hidden; });
    blocFile.prepend(repli);
  }

  // Le gabarit ferme la rangée avant le volet de classement (le volet sort du corps).
  // On le remet dans la rangée liste + aperçu + classement, comme la maquette le dessine.
  const main = racine.querySelector('main');
  if (main && main.children.length >= 4) {
    const rangee = main.children[1];
    const separateur = main.children[2];
    const volet = main.children[3];
    if (rangee instanceof HTMLElement && separateur instanceof HTMLElement
      && volet instanceof HTMLElement && volet.matches('aside')) {
      rangee.append(separateur, volet);
      // La rangée tient dans la fenêtre ; c'est le volet qui défile, jamais la page.
      const conteneur = main.parentElement;
      if (conteneur instanceof HTMLElement) {
        conteneur.style.height = '100%';
        conteneur.style.minHeight = '0';
        conteneur.style.overflow = 'hidden';
      }
      main.style.height = '100%';
      main.style.maxHeight = '100%';
      main.style.minHeight = '0';
      main.style.overflow = 'hidden';
      rangee.style.minHeight = '0';
      rangee.style.overflow = 'hidden';
      volet.style.height = '100%';
      volet.style.boxSizing = 'border-box';
    }
  }

  const navigation = (url) => {
    if (typeof url === 'string' && url !== '') window.location.assign(url);
  };

  for (const filtre of $$('[data-testid^="filtre-a-traiter-"]')) {
    filtre.setAttribute('data-action', 'filtre-a-traiter');
    filtre.addEventListener('click', () => navigation(filtre.dataset.url || ''));
  }

  const formulaire = $('[data-testid="formulaire-validation"]');
  const formulaireLot = $('[data-testid="formulaire-validation-lot"]');
  const commandeLot = $('[data-testid="action-valider-lot"]');
  if (commandeLot) commandeLot.setAttribute('data-action', 'valider-lot');

  for (const ligne of $$('[data-testid^="file-item-"]')) {
    ligne.addEventListener('click', () => navigation(ligne.dataset.url || ''));
  }
  // La file de gauche doit montrer la pièce OUVERTE (constat 8 : `?doc=139` ouvert mais invisible
  // dans la liste). `block: nearest` ne déplace que le conteneur qui défile, pas la page.
  const ligneCourante = $('[data-testid^="file-item-"][aria-current="true"]');
  if (ligneCourante) {
    requestAnimationFrame(() => ligneCourante.scrollIntoView({ block: 'nearest' }));
  }

  const cases = $$('[data-testid^="selection-lot-"]');
  const majSelection = () => {
    const nombre = cases.filter((c) => c.checked).length;
    if (commandeLot) {
      commandeLot.textContent = `Valider la sélection (${nombre})`;
      commandeLot.disabled = nombre === 0;
    }
  };
  for (const c of cases) {
    c.addEventListener('click', (e) => e.stopPropagation());
    c.addEventListener('change', majSelection);
  }
  majSelection();

  if (commandeLot) {
    commandeLot.addEventListener('click', () => {
      if (!formulaireLot || cases.every((c) => !c.checked)) return;
      if (typeof formulaireLot.requestSubmit === 'function') formulaireLot.requestSubmit();
      else formulaireLot.submit();
    });
  }

  const passer = $('[data-testid="action-passer"]');
  if (passer) {
    passer.addEventListener('click', () => navigation(passer.dataset.url || ''));
  }
  const ecarter = $('[data-testid="action-ecarter"]');
  if (ecarter) {
    ecarter.addEventListener('click', () => navigation('/a-traiter'));
  }

  const valider = () => {
    if (!formulaire || formulaire.dataset.doc === '0' || !formulaire.getAttribute('action')) return;
    if (typeof formulaire.requestSubmit === 'function') formulaire.requestSubmit();
    else formulaire.submit();
  };
  const suivant = () => {
    if (!formulaire) return;
    navigation(formulaire.dataset.suivantUrl || '/a-traiter');
  };

  document.addEventListener('keydown', (evenement) => {
    const cible = evenement.target;
    // La touche Entrée appartient au contrôle qui a le focus, notamment dans le menu du compte.
    if (evenement.defaultPrevented || evenement.isComposing || evenement.repeat && evenement.key === 'Enter') return;
    if (cible instanceof Element && cible.closest('input, select, textarea, button, summary, a, [contenteditable]')) return;
    if (evenement.key === 'ArrowRight' || evenement.key === 's' || evenement.key === 'S') {
      evenement.preventDefault();
      suivant();
      return;
    }
    if (evenement.key === 'ArrowDown' || evenement.key === 'ArrowUp') {
      const lignes = $$('[data-testid^="file-item-"]');
      const courante = lignes.findIndex((l) => l.getAttribute('aria-current') === 'true');
      const delta = evenement.key === 'ArrowDown' ? 1 : -1;
      const cibleLigne = lignes[Math.max(0, Math.min(lignes.length - 1, courante + delta))];
      if (cibleLigne) {
        evenement.preventDefault();
        navigation(cibleLigne.dataset.url || '');
      }
      return;
    }
    if (evenement.key === 'Enter') {
      evenement.preventDefault();
      valider();
    }
  });

  // « Pourquoi ? » : la zone lue est écrite avec la proposition ; on la pose sur l'aperçu.
  let zone = null;
  const apercu = $('[data-testid="apercu"]');
  for (const bouton of $$('[data-testid^="justification-"]')) {
    bouton.addEventListener('click', () => {
      if (!apercu) return;
      let coordonnees = null;
      try {
        coordonnees = bouton.dataset.zone ? JSON.parse(bouton.dataset.zone) : null;
      } catch {
        coordonnees = null;
      }
      apercu.scrollIntoView({ block: 'center', behavior: 'smooth' });
      // La visionneuse réelle sait atteindre la page et poser le rectangle du passage lu
      // (coordonnées normalisées écrites avec la proposition). C'est le surlignage de VRAI
      // passage ; les coordonnées en pixels ne servent plus qu'aux anciens rendus.
      const visionneuse = apercu._visionneuse;
      if (visionneuse && typeof visionneuse.allerZone === 'function') {
        delete apercu.dataset.sansZone;
        const page = Math.max(1, Number(bouton.dataset.page || coordonnees?.page || 1));
        if (!coordonnees || typeof coordonnees !== 'object') {
          apercu.dataset.sansZone = '1';
          // `allerZone(page, null)` retire un éventuel surlignage précédent et amène la
          // bonne page : une justification non localisée ne laisse pas la zone d'une autre.
          visionneuse.allerZone(page, null).catch(() => {});
          return;
        }
        visionneuse.allerZone(page, coordonnees).catch(() => {});
        return;
      }
      if (!coordonnees || typeof coordonnees !== 'object') {
        apercu.dataset.sansZone = '1';
        if (zone) zone.remove();
        zone = null;
        return;
      }
      delete apercu.dataset.sansZone;
      apercu.style.position = 'relative';
      if (!zone) {
        zone = document.createElement('span');
        zone.setAttribute('data-testid', 'apercu-zone');
        zone.setAttribute('aria-hidden', 'true');
        apercu.appendChild(zone);
      }
      const x = Number(coordonnees.x ?? coordonnees.left ?? 0);
      const y = Number(coordonnees.y ?? coordonnees.top ?? 0);
      const largeur = Math.max(6, Number(coordonnees.w ?? coordonnees.width ?? 40));
      const hauteur = Math.max(4, Number(coordonnees.h ?? coordonnees.height ?? 24));
      zone.style.cssText = `position:absolute;left:${x}px;top:${y}px;width:${largeur}px;height:${hauteur}px;`
        + 'border:2px solid #0f6cbd;background:rgba(15,108,189,.14);border-radius:2px;pointer-events:none;z-index:3';
    });
  }

  // Zoom, rotation et plein écran : quand la visionneuse réelle est posée, c'est elle qui
  // les pilote (pages rendues par pdf.js). Le geste local ne sert plus qu'aux anciens rendus.
  if (apercu && !apercu.hasAttribute('data-visionneuse')) {
    let echelle = 1;
    let rotation = 0;
    const piece = apercu.firstElementChild instanceof HTMLElement ? apercu.firstElementChild : null;
    const appliquerPiece = () => {
      if (!piece) return;
      piece.style.transformOrigin = 'top center';
      piece.style.transform = `rotate(${rotation}deg) scale(${echelle})`;
    };
    const zoom = (delta) => {
      echelle = Math.max(0.5, Math.min(2, Math.round((echelle + delta) * 10) / 10));
      const affichage = $('[data-zoom-valeur]');
      if (affichage) affichage.textContent = `${Math.round(echelle * 100)} %`;
      appliquerPiece();
    };
    $('[data-action="zoom-avant"]')?.addEventListener('click', () => zoom(0.1));
    $('[data-action="zoom-arriere"]')?.addEventListener('click', () => zoom(-0.1));
    $('[data-action="pivoter"]')?.addEventListener('click', () => { rotation = (rotation + 90) % 360; appliquerPiece(); });
    $('[data-action="plein-ecran"]')?.addEventListener('click', () => {
      if (document.fullscreenElement) document.exitFullscreen?.();
      else apercu.requestFullscreen?.();
    });
  }

  // Édition des pages : le panneau (routes réelles de rotation, scission, fusion, retrait,
  // annulation) n'apparaît que sur le lien « Éditer les pages » (?edition=1).
  const parametres = new URLSearchParams(window.location.search);
  if (parametres.get('edition') === '1') {
    const panneau = $('[data-edition-pages]');
    if (panneau) panneau.hidden = false;
    const succes = parametres.get('edition_succes');
    const message = $('[data-edition-succes]');
    if (succes && message) {
      message.textContent = 'Geste « ' + succes + ' » appliqué.';
      message.hidden = false;
    }
  }
}
