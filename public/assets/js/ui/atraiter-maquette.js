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

  const filtres = $('.kg-atraiter-filtres');
  filtres?.addEventListener('click', () => {
    filtres.setAttribute('aria-expanded', String(filtres.getAttribute('aria-expanded') !== 'true'));
  });

  // Plus de mode « Corriger » : les champs du volet sont directement éditables, préremplis par la
  // proposition. Valider enregistre la proposition telle quelle OU corrigée (le serveur compare).
  const formulaireValidation = $('[data-testid="formulaire-validation"]');
  if (formulaireValidation) {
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

    // Un champ modifié (valeur ≠ proposition d'origine) est marqué « modifié » ; le choix de
    // portée de la correction n'apparaît que s'il y en a au moins un.
    const portee = formulaireValidation.querySelector('[data-testid="portee-correction"]');
    const valeurChamp = (champ) => (champ.value || '').trim();
    const origine = (champ) => (champ instanceof HTMLSelectElement
      ? (champ.querySelector('option[selected]')?.value ?? champ.options[0]?.value ?? '')
      : champ.defaultValue).trim();
    const majModifies = () => {
      let modifie = false;
      for (const etiquette of formulaireValidation.querySelectorAll('label[data-champ]')) {
        const champ = etiquette.querySelector('input, select');
        const marque = etiquette.querySelector('.kg-modifie');
        if (!(champ instanceof HTMLInputElement || champ instanceof HTMLSelectElement) || !marque) continue;
        const change = valeurChamp(champ) !== origine(champ);
        marque.hidden = !change;
        if (change) etiquette.dataset.modifie = '1'; else delete etiquette.dataset.modifie;
        modifie = modifie || change;
      }
      if (portee instanceof HTMLElement) portee.hidden = !modifie;
    };
    formulaireValidation.addEventListener('input', majModifies);
    formulaireValidation.addEventListener('change', majModifies);
    majModifies();

    // Largeur du volet de classement : 420 px au minimum par défaut ; la poignée la règle
    // (souris ou flèches) et le choix est mémorisé par compte.
    const volet = $('aside.volet-proposition');
    const poignee = volet?.previousElementSibling;
    if (volet && poignee instanceof HTMLElement && poignee.classList.contains('k-split')) {
      const MIN = 420;
      const MAX = 720;
      const cle = 'ged-largeurs:' + (document.body?.getAttribute('data-utilisateur') || 'anonyme') + ':a-traiter';
      const lire = () => { try { return JSON.parse(localStorage.getItem(cle) || '{}') || {}; } catch { return {}; } };
      const ecrire = (px) => { try { localStorage.setItem(cle, JSON.stringify({ classement: px })); } catch { /* stockage refusé : largeur de session */ } };
      const appliquer = (px) => {
        const valeur = Math.max(MIN, Math.min(MAX, Math.round(px)));
        volet.style.setProperty('--kg-volet-classement', valeur + 'px');
        poignee.setAttribute('aria-valuenow', String(valeur));
        return valeur;
      };
      poignee.dataset.testid = 'poignee-classement';
      poignee.setAttribute('aria-orientation', 'vertical');
      poignee.setAttribute('aria-valuemin', String(MIN));
      poignee.setAttribute('aria-valuemax', String(MAX));
      poignee.tabIndex = 0;
      const memo = Number(lire().classement);
      appliquer(memo >= MIN ? memo : MIN);
      let depart = null;
      poignee.addEventListener('pointerdown', (e) => {
        depart = { x: e.clientX, largeur: volet.getBoundingClientRect().width };
        poignee.setPointerCapture(e.pointerId);
        e.preventDefault();
      });
      poignee.addEventListener('pointermove', (e) => {
        if (depart) appliquer(depart.largeur - (e.clientX - depart.x));
      });
      const terminer = () => {
        if (!depart) return;
        ecrire(Number(poignee.getAttribute('aria-valuenow')));
        depart = null;
      };
      poignee.addEventListener('pointerup', terminer);
      poignee.addEventListener('pointercancel', terminer);
      poignee.addEventListener('dblclick', () => ecrire(appliquer(MIN)));
      poignee.addEventListener('keydown', (e) => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return;
        e.preventDefault();
        const largeur = Number(poignee.getAttribute('aria-valuenow'));
        ecrire(appliquer(e.key === 'Home' ? MIN : e.key === 'End' ? MAX : largeur + (e.key === 'ArrowLeft' ? 16 : -16)));
      });
    }
  }

  // Au téléphone, la file est un compteur replié (comme l'ancien écran), pas une colonne fixe.
  const blocFile = $('[data-testid="bloc-file"]');
  const fileListe = $('[data-testid="file-a-traiter"]');
  if (blocFile && fileListe) {
    const repli = document.createElement('button');
    repli.type = 'button';
    repli.dataset.testid = 'file-repli';
    const nombre = fileListe.querySelectorAll('[data-testid^="file-item-"]').length;
    repli.textContent = 'File (' + nombre + ')';
    const mobile = window.matchMedia('(max-width: 900px)');
    const afficherFile = (visible) => {
      fileListe.hidden = !visible;
      repli.setAttribute('aria-expanded', String(visible));
    };
    afficherFile(!mobile.matches);
    mobile.addEventListener('change', () => afficherFile(!mobile.matches));
    repli.addEventListener('click', () => afficherFile(fileListe.hidden));
    blocFile.prepend(repli);
  }

  const navigation = (url) => {
    if (typeof url === 'string' && url !== '') window.location.assign(url);
  };

  // Les pastilles filtrent côté serveur (leur URL porte ?filtre=… ou revient à /a-traiter pour
  // « Tous ») ; l'état actif est posé tout de suite pour le retour visuel, puis le serveur le rend.
  for (const filtre of $$('[data-testid^="filtre-a-traiter-"]')) {
    filtre.setAttribute('data-action', 'filtre-a-traiter');
    filtre.addEventListener('click', () => {
      for (const autre of $$('[data-testid^="filtre-a-traiter-"]')) {
        const actif = autre === filtre;
        autre.setAttribute('aria-pressed', String(actif));
        autre.classList.toggle('kg-chip--actif', actif);
      }
      navigation(filtre.dataset.url || '');
    });
  }

  // Les boutons de tri rechargent la file triée par le serveur (leur URL garde filtre et import).
  for (const tri of $$('[data-testid^="tri-a-traiter-"]')) {
    tri.addEventListener('click', () => navigation(tri.dataset.url || ''));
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
