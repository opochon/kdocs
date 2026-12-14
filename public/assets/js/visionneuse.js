// GEDv2 — visionneuse du secteur Recherche & aperçu.
// JS natif, aucun framework. pdf.js est servi LOCALEMENT (`/assets/vendor/pdfjs/`), jamais depuis un CDN.
// Aucune couleur en dur : uniquement les jetons du système visuel (`ged.css`).

const CSS = `
.visionneuse.doc { display: flex; flex-direction: column; align-items: stretch; gap: 0; padding: 0; min-height: 0; overflow: hidden; background: var(--surface-2); }
.visionneuse-barre { display: flex; flex-wrap: nowrap; align-items: center; gap: 6px; padding: 6px 8px; background: var(--surface); border-bottom: 1px solid var(--border); overflow-x: auto; }
.visionneuse-zoom, .visionneuse-page { min-width: 56px; text-align: center; color: var(--text-2); }
.visionneuse-page { margin-left: auto; }
.visionneuse-menu, .visionneuse-aide { position: relative; flex: none; }
.visionneuse-menu > summary, .visionneuse-aide > summary { list-style: none; cursor: pointer; }
.visionneuse-menu > summary::-webkit-details-marker, .visionneuse-aide > summary::-webkit-details-marker { display: none; }
.visionneuse-menu-panneau, .visionneuse-aide-panneau { position: absolute; top: calc(100% + 4px); right: 0; z-index: 8; min-width: 240px; padding: 8px; background: var(--surface); border: 1px solid var(--border); border-radius: var(--r); box-shadow: var(--shadow); }
.visionneuse-aide-panneau { max-width: 300px; font-size: var(--fs-sm); color: var(--text-2); }
.visionneuse-clavier { margin-left: auto; font-size: var(--fs-sm); }
.visionneuse-pages { position: relative; flex: 1; min-height: 0; overflow: auto; padding: 14px; display: flex; flex-direction: column; align-items: center; gap: 14px; background: var(--surface-2); outline: none; }
.visionneuse-pages:focus-visible { outline: 2px solid var(--accent); outline-offset: -2px; }
.visionneuse-feuille { flex: none; position: relative; background: var(--paper); box-shadow: var(--shadow); border-radius: 2px; line-height: 0; }
.visionneuse-feuille-cible { outline: 2px solid var(--accent); outline-offset: 3px; }
.visionneuse-zone { position: absolute; pointer-events: none; background: var(--warn-soft); border: 2px solid var(--warn); border-radius: 2px; box-shadow: 0 0 0 2px var(--paper); z-index: 2; }
.visionneuse-feuille canvas { display: block; max-width: 100%; height: auto; }
.visionneuse-image { display: block; max-width: 100%; box-shadow: var(--shadow); background: var(--paper); transform-origin: center top; }
.visionneuse-message { margin: auto; padding: 18px 20px; border-radius: var(--r); background: var(--warn-soft); color: var(--warn); font-weight: 500; }
.visionneuse-erreur { margin: auto; color: var(--danger); }
.visionneuse-courriel, .courriel { max-width: 860px; width: 100%; background: var(--paper); color: var(--text); border-radius: var(--r); box-shadow: var(--shadow); padding: 20px; line-height: 1.5; }
.courriel-entetes { margin: 0 0 14px; display: grid; grid-template-columns: max-content 1fr; gap: 2px 12px; }
.courriel-entetes dt { color: var(--text-2); font-weight: 600; }
.courriel-entetes dd { margin: 0; }
.courriel-corps { overflow-wrap: anywhere; }
.courriel-pieces { margin-top: 16px; border-top: 1px solid var(--border); padding-top: 10px; }
.courriel-pieces h3 { font-size: var(--fs-sm); color: var(--text-2); margin-bottom: 6px; }
.visionneuse-chargement { margin: auto; display: flex; align-items: center; gap: 8px; }
.visionneuse-ecran { height: 100vh; display: flex; flex-direction: column; background: var(--bg); }
.visionneuse-tete { display: flex; align-items: center; gap: 12px; padding: 10px 16px; background: var(--surface); border-bottom: 1px solid var(--border); }
.visionneuse-tete h1 { font-size: var(--fs-lg); }
.visionneuse-tete [data-action="theme"] { margin-left: auto; }
.visionneuse-ecran .visionneuse.doc { flex: 1; min-height: 0; }
`;

function injecterStyles() {
  if (document.getElementById('visionneuse-styles')) return;
  const style = document.createElement('style');
  style.id = 'visionneuse-styles';
  style.textContent = CSS;
  document.head.appendChild(style);
}
injecterStyles();

const PDF_JS = '/assets/vendor/pdfjs/pdf.min.js';
const PDF_WORKER = '/assets/vendor/pdfjs/pdf.worker.min.js';
let pdfJsPromesse = null;

/** Charge pdf.js à la première visionneuse PDF seulement, puis met en place le worker local. */
function chargerPdfJs() {
  if (window.pdfjsLib) {
    window.pdfjsLib.GlobalWorkerOptions.workerSrc = PDF_WORKER;
    return Promise.resolve(window.pdfjsLib);
  }
  if (!pdfJsPromesse) {
    pdfJsPromesse = new Promise((resoudre, rejeter) => {
      const script = document.createElement('script');
      script.src = PDF_JS;
      script.addEventListener('load', () => {
        window.pdfjsLib.GlobalWorkerOptions.workerSrc = PDF_WORKER;
        resoudre(window.pdfjsLib);
      });
      script.addEventListener('error', () => rejeter(new Error('pdf.js introuvable')));
      document.head.appendChild(script);
    });
  }
  return pdfJsPromesse;
}

class Visionneuse {
  constructor(racine) {
    this.racine = racine;
    // Les écrans maquette posent la barre d'outils HORS de la surface d'aperçu (barre
    // de la maquette). On la cherche dans le `main` qui contient la visionneuse pour
    // brancher les mêmes gestes qu'en autonome, sans dupliquer les contrôles.
    this.portee = racine.closest('main') || racine.parentElement || document;
    this.zone = racine.querySelector('[data-testid="visionneuse-pages"]');
    this.indicateurPage = racine.querySelector('[data-testid="visionneuse-page"]')
      || this.portee.querySelector('[data-testid="visionneuse-page"]');
    this.indicateurZoom = racine.querySelector('[data-testid="visionneuse-zoom"]')
      || this.portee.querySelector('[data-zoom-valeur]')
      || this.portee.querySelector('[data-testid="visionneuse-zoom"]');
    // Indicateur « Page 1 / N » de la barre de l'écran (Fiche, volet Documents).
    this.indicateurExterne = [...this.portee.querySelectorAll('span, button')]
      .find((n) => !racine.contains(n) && /^Page\s+\d+\s*\/\s*\d+$/.test((n.textContent || '').trim())) || null;
    this.src = racine.dataset.src || '';
    this.categorie = racine.dataset.categorie || 'inconnu';
    this.pages = parseInt(racine.dataset.pages, 10) || 1;
    this.titre = racine.dataset.titre || '';
    this.message = racine.dataset.message || '';
    this.edition = racine.querySelector('[data-edition-pages]');
    this.echelle = 1;
    this.rotation = 0;
    this.pageCourante = 1;
    this.documentPdf = null;
    this.image = null;
    this.chaineRendu = Promise.resolve();
    // Promesse de chargement du document : un clic « lu sur la pièce » peut arriver avant
    // que le PDF soit prêt ; il l'ATTEND au lieu de boucler sur un document absent.
    this.chargement = Promise.resolve();
    // Défilement continu par tranches de 50 pages : le premier écran est rendu tout de suite, la
    // suite s'ajoute à l'approche du bas (ou dès qu'une justification vise une page plus loin).
    this.tranche = 50;
    this.pagesRendues = 0;
    this.renduEnCours = false;
    // Le clic « Pourquoi ? » retrouve le moteur par la racine de l'aperçu.
    racine._visionneuse = this;
  }

  demarrer() {
    this.ecouterOutils();
    this.ecouterClavier();
    this.ecouterTactile();
    if (this.categorie === 'message') {
      // Le message .eml est déjà rendu en HTML nettoyé côté serveur : rien à charger.
      this.zone.querySelector('[data-testid="visionneuse-chargement"]')?.remove();
      return;
    }
    if (this.message) {
      this.zone.querySelector('[data-testid="visionneuse-chargement"]')?.remove();
      return;
    }
    if (!this.src) {
      this.afficherErreur('aperçu indisponible : aucun contenu');
      return;
    }
    if (this.categorie === 'pdf') {
      this.chargement = this.chargerPdf()
        .catch(() => this.afficherErreur('aperçu indisponible : lecture du PDF impossible'));
    } else if (this.categorie === 'image') {
      this.chargerImage();
    } else {
      this.afficherErreur('aperçu indisponible : format non pris en charge');
    }
  }

  ecouterOutils() {
    const trouver = (sel) => this.racine.querySelector(sel) || this.portee.querySelector(sel);
    this.paginationVolet = this.racine.closest('[data-details-panneau]')?.querySelector('[data-pagination-volet]');
    this.pagination = this.paginationVolet || this.portee.querySelector('[data-pagination-fiche]');
    if (this.pagination && this.categorie === 'pdf') {
      this.precedente = this.pagination.querySelector('[data-action="page-precedente"]');
      this.suivante = this.pagination.querySelector('[data-action="page-suivante"]');
      this.precedente.addEventListener('click', () => this.allerPage(this.pageCourante - 1));
      this.suivante.addEventListener('click', () => this.allerPage(this.pageCourante + 1));
    }
    if (this.categorie === 'pdf' && (this.pagination || this.racine.closest('.kg-recherche-apercu'))) {
      // Onglet masqué au premier rendu ou volet de recherche redimensionné.
      let largeur = this.zone.clientWidth;
      new ResizeObserver(() => {
        if (!this.zone.clientWidth || largeur === this.zone.clientWidth) return;
        largeur = this.zone.clientWidth;
        if (this.documentPdf) this.chaineRendu = this.chaineRendu.then(() => this.dessinerPdf());
      }).observe(this.zone);
    }
    const zoomAvant = trouver('[data-action="zoom-avant"], [aria-label="Zoom avant"]');
    const zoomArriere = trouver('[data-action="zoom-arriere"], [aria-label="Zoom arrière"]');
    zoomAvant?.addEventListener('click', () => this.zoomer(1.2));
    zoomArriere?.addEventListener('click', () => this.zoomer(1 / 1.2));

    // Écrans maquette : la barre de la maquette porte le zoom mais pas toujours la
    // rotation et le plein écran. On complète la MÊME barre, une seule fois, pour que
    // tous les gestes de la visionneuse existante restent atteignables.
    if (this.racine.closest('[data-testid="ecran-a-traiter"],[data-testid="ecran-document"],[data-testid="ecran-documents"]')) {
      const barre = zoomAvant?.parentElement || null;
      const ajouter = (action, libelle, titre) => {
        if (!barre || trouver(`[data-action="${action}"]`)) return;
        const bouton = document.createElement('button');
        bouton.type = 'button';
        bouton.className = 'k-btn';
        bouton.dataset.action = action;
        bouton.textContent = libelle;
        if (titre) bouton.title = titre;
        barre.appendChild(bouton);
      };
      if (!trouver('[data-action="rotation"], [data-action="pivoter"]')) ajouter('rotation', 'Pivoter', 'Tourner la page d’affichage (R)');
      if (!trouver('[data-action="plein-ecran"]')) ajouter('plein-ecran', 'Plein écran', 'Afficher l’aperçu en plein écran');
    }

    trouver('[data-action="rotation"], [data-action="pivoter"]')?.addEventListener('click', () => this.tourner());
    trouver('[data-action="plein-ecran"]')?.addEventListener('click', () => {
      if (document.fullscreenElement) document.exitFullscreen?.();
      else this.racine.requestFullscreen?.();
    });
    const ajuster = [...this.portee.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === 'Ajuster');
    if (ajuster) {
      ajuster.addEventListener('click', () => {
        this.echelle = 1;
        if (this.indicateurZoom) this.indicateurZoom.textContent = '100 %';
        if (this.documentPdf) this.chaineRendu = this.chaineRendu.then(() => this.dessinerPdf());
        else this.appliquerImage();
      });
    }
  }

  /** Téléphone : pincer avec deux doigts zoome l'aperçu (le défilement à un doigt reste possible). */
  ecouterTactile() {
    let distance = 0;
    this.zone.addEventListener('touchstart', (evenement) => {
      distance = evenement.touches.length === 2 ? this.distanceTouches(evenement.touches) : 0;
    }, { passive: true });
    this.zone.addEventListener('touchmove', (evenement) => {
      if (evenement.touches.length !== 2) return;
      evenement.preventDefault();
      const nouvelle = this.distanceTouches(evenement.touches);
      if (distance > 0 && nouvelle > 0) this.zoomer(nouvelle / distance);
      distance = nouvelle;
    }, { passive: false });
    this.zone.addEventListener('touchend', () => { distance = 0; }, { passive: true });
  }

  distanceTouches(touches) {
    const dx = touches[0].clientX - touches[1].clientX;
    const dy = touches[0].clientY - touches[1].clientY;
    return Math.hypot(dx, dy);
  }

  ecouterClavier() {
    // Le clavier est écouté sur la RACINE, pas seulement sur la zone défilante : le cadre de
    // l'aperçu est lui aussi focalisable (volet Documents), et les touches doivent y répondre.
    // La zone est un descendant : un seul écouteur, aucun double traitement.
    this.racine.addEventListener('keydown', (evenement) => {
      const suivant = ['PageDown', 'ArrowDown', 'ArrowRight', ' '];
      const precedent = ['PageUp', 'ArrowUp', 'ArrowLeft'];
      if (suivant.includes(evenement.key)) {
        evenement.preventDefault();
        this.allerPage(this.pageCourante + 1);
      } else if (precedent.includes(evenement.key)) {
        evenement.preventDefault();
        this.allerPage(this.pageCourante - 1);
      } else if (evenement.key === '+' || evenement.key === '=') {
        evenement.preventDefault();
        this.zoomer(1.2);
      } else if (evenement.key === '-') {
        evenement.preventDefault();
        this.zoomer(1 / 1.2);
      } else if (this.edition && evenement.key.toLowerCase() === 'r') {
        evenement.preventDefault();
        this.edition.querySelector(evenement.shiftKey ? '[data-testid="edition-tourner-180"]' : '[data-testid="edition-tourner-90"]')?.click();
      } else if (this.edition && evenement.key.toLowerCase() === 's') {
        evenement.preventDefault();
        this.edition.querySelector('[data-testid="edition-scinder"]')?.click();
      } else if (evenement.key.toLowerCase() === 'r') {
        evenement.preventDefault();
        this.tourner();
      }
    });
    if (this.paginationVolet) return;
    // Le défilement à la souris tient l'indicateur de page à jour.
    this.zone.addEventListener('scroll', () => {
      const feuilles = [...this.zone.querySelectorAll('[data-page]')];
      let courante = 1;
      for (const feuille of feuilles) {
        if (feuille.offsetTop - this.zone.scrollTop <= this.zone.clientHeight / 2) {
          courante = parseInt(feuille.dataset.page, 10);
        }
      }
      if (courante !== this.pageCourante) {
        this.pageCourante = courante;
        this.majIndicateurPage();
      }
      // Défilement continu : à l'approche du bas, la tranche suivante (50 pages) s'ajoute.
      if (this.zone.scrollTop + this.zone.clientHeight >= this.zone.scrollHeight - 160) {
        this.chaineRendu = this.chaineRendu.then(() => this.rendreTranche());
      }
    }, { passive: true });
  }

  async chargerPdf() {
    const pdfjs = await chargerPdfJs();
    this.documentPdf = await pdfjs.getDocument({ url: this.src }).promise;
    // L’aiguilleur peut avoir remplacé cette visionneuse par un rendu bureautique.
    if (this.paginationVolet && !this.racine.isConnected) return;
    this.pages = this.documentPdf.numPages;
    this.majIndicateurPage();
    this.chaineRendu = this.chaineRendu.then(() => this.dessinerPdf());
  }

  async dessinerPdf() {
    this.zone.replaceChildren();
    if (this.paginationVolet) {
      this.zone.scrollTop = 0;
      await this.ajouterPage(this.pageCourante);
      return;
    }
    this.pagesRendues = 0;
    await this.rendreTranche();
    if (this.pagesRendues === 0) this.majIndicateurPage();
  }

  async ajouterPage(numero) {
    const feuille = document.createElement('section');
    feuille.className = 'visionneuse-feuille';
    feuille.dataset.page = String(numero);
    const canvas = document.createElement('canvas');
    canvas.setAttribute('data-testid', `visionneuse-canvas-${numero}`);
    canvas.setAttribute('aria-label', `Page ${numero} sur ${this.pages}`);
    feuille.appendChild(canvas);
    this.zone.appendChild(feuille);
    await this.dessinerPage(numero, canvas);
    canvas.dataset.rendu = '1';
    if (numero === 1) this.majIndicateurPage();
    if (numero === 1) this.marquerPremierRendu();
  }

  /**
   * Rend la tranche suivante (50 pages) et l'AJOUTE à la suite : le défilement reste continu, sans
   * recharger la page ni perdre la position. Une tranche déjà en cours n'est jamais doublée.
   */
  async rendreTranche() {
    if (this.renduEnCours || this.pagesRendues >= this.pages || !this.documentPdf) return;
    this.renduEnCours = true;
    try {
      const fin = Math.min(this.pages, this.pagesRendues + this.tranche);
      for (let numero = this.pagesRendues + 1; numero <= fin; numero++) {
        await this.ajouterPage(numero);
      }
      this.pagesRendues = fin;
    } finally {
      this.renduEnCours = false;
    }
  }

  /** Rend les tranches nécessaires pour atteindre une page (une justification peut viser la page 73). */
  async rendreJusqua(numero) {
    // Un clic peut précéder la fin du chargement du PDF. On l'attend ; sans document,
    // `rendreTranche` ne progresse pas et l'ancienne boucle tournait sans fin sur des
    // microtâches, gelant l'onglet (reproduit par tests/e2e/traiter-import.spec.ts).
    if (!this.documentPdf) {
      try {
        await this.chargement;
      } catch {
        return;
      }
    }
    while (this.documentPdf && this.pagesRendues < numero && this.pagesRendues < this.pages) {
      if (this.renduEnCours) {
        // Un rendu est déjà en cours (défilement) : lui laisser la main par un timer,
        // jamais par une boucle de microtâches qui affamerait le fil principal.
        await new Promise((resoudre) => setTimeout(resoudre, 25));
        continue;
      }
      const avant = this.pagesRendues;
      await this.rendreTranche();
      if (this.pagesRendues === avant) return;
    }
  }

  async dessinerPage(numero, canvas) {
    const page = await this.documentPdf.getPage(numero);
    const base = page.getViewport({ scale: 1, rotation: this.rotation });
    // Lot v5-chirurgie-1 : ajustement à la LARGEUR UTILE par défaut (comme « Ajuster »).
    // L'ancien plafond de 860 px laissait une page de 300 px dans un aperçu plus large dès que
    // la zone se réduisait à sa largeur intrinsèque. On déduit seulement le rembourrage réel.
    const styleZone = window.getComputedStyle ? getComputedStyle(this.zone) : null;
    const rembourrage = styleZone
      ? (parseFloat(styleZone.paddingLeft) || 0) + (parseFloat(styleZone.paddingRight) || 0)
      : 0;
    const disponible = Math.max(120, this.zone.clientWidth - rembourrage);
    const echelle = (disponible / base.width) * this.echelle;
    const viewport = page.getViewport({ scale: echelle, rotation: this.rotation });
    // Dans un volet étroit, suréchantillonner les petits caractères des scans à taille ajustée.
    const renduFin = this.racine.closest('[data-rendu-fin]') && viewport.width < 800;
    const densite = renduFin ? 2 : Math.min(2, window.devicePixelRatio || 1);
    canvas.width = Math.floor(viewport.width * densite);
    canvas.height = Math.floor(viewport.height * densite);
    // Sur la fiche, suivre le cadre même pendant le recalcul du PDF après rotation.
    const ajustee = this.echelle === 1 && this.racine.closest('[data-corps-fiche]');
    if (ajustee) {
      canvas.parentElement.classList.add('visionneuse-feuille-ajustee');
    } else {
      canvas.style.width = `${Math.floor(viewport.width)}px`;
      canvas.style.height = `${Math.floor(viewport.height)}px`;
    }
    const contexte = canvas.getContext('2d');
    contexte.setTransform(densite, 0, 0, densite, 0, 0);
    await page.render({ canvasContext: contexte, viewport }).promise;
  }

  chargerImage() {
    const image = document.createElement('img');
    image.className = 'visionneuse-image';
    image.setAttribute('data-testid', 'visionneuse-image');
    image.alt = this.titre || 'Aperçu du document';
    // Lot v5-chirurgie-1 : l'image suit aussi la largeur utile du volet, comme les PDF.
    image.style.width = '100%';
    image.style.height = 'auto';
    image.src = this.src;
    image.addEventListener('error', () => this.afficherErreur('aperçu indisponible : image illisible'));
    this.image = image;
    this.zone.replaceChildren(image);
    this.majIndicateurPage();
  }

  async allerPage(numero) {
    const cible = Math.min(this.pages, Math.max(1, numero));
    if (this.paginationVolet) {
      if (!this.racine.isConnected || !this.documentPdf || cible === this.pageCourante) return;
      this.pageCourante = cible;
      this.majIndicateurPage();
      this.chaineRendu = this.chaineRendu.then(() => this.dessinerPdf())
        .catch(() => this.afficherErreur('Lecture de la page impossible'));
      return this.chaineRendu;
    }
    await this.rendreJusqua(cible);
    this.pageCourante = cible;
    this.majIndicateurPage();
    const feuille = this.zone.querySelector(`[data-page="${cible}"]`);
    if (feuille) this.zone.scrollTop = feuille.offsetTop - this.zone.clientTop;
    else if (this.image) this.image.scrollIntoView({ block: 'start' });
  }

  /**
   * Amène l'aperçu sur la zone lue qui justifie un champ : rend la page si elle appartient à une
   * tranche pas encore affichée, la fait défiler au centre, puis pose un rectangle aux coordonnées
   * relatives écrites avec la proposition. Sans coordonnées, seule la page est montrée.
   */
  async allerZone(page, zone) {
    await this.allerPage(page);
    const cible = this.zone.querySelector(`[data-page="${Math.min(this.pages, Math.max(1, page))}"]`);
    if (!cible) return;
    this.zone.querySelectorAll('.visionneuse-zone').forEach((n) => n.remove());
    this.zone.querySelectorAll('.visionneuse-feuille-cible').forEach((n) => n.classList.remove('visionneuse-feuille-cible'));
    if (zone && Number.isFinite(Number(zone.x)) && Number.isFinite(Number(zone.y))
        && Number(zone.largeur) > 0 && Number(zone.hauteur) > 0) {
      const rectangle = document.createElement('div');
      rectangle.className = 'visionneuse-zone';
      rectangle.setAttribute('data-testid', 'apercu-zone');
      rectangle.setAttribute('aria-hidden', 'true');
      rectangle.style.left = `${Math.max(0, Math.min(1, Number(zone.x))) * 100}%`;
      rectangle.style.top = `${Math.max(0, Math.min(1, Number(zone.y))) * 100}%`;
      rectangle.style.width = `${Math.min(1, Number(zone.largeur)) * 100}%`;
      rectangle.style.height = `${Math.min(1, Number(zone.hauteur)) * 100}%`;
      cible.appendChild(rectangle);
    }
    cible.classList.add('visionneuse-feuille-cible');
    this.zone.scrollTop = Math.max(0, cible.offsetTop - 24);
  }

  zoomer(facteur) {
    const avant = this.echelle;
    this.echelle = Math.min(3, Math.max(0.5, Math.round(this.echelle * facteur * 100) / 100));
    if (this.echelle === avant) return;
    if (this.indicateurZoom) this.indicateurZoom.textContent = `${Math.round(this.echelle * 100)} %`;
    if (this.documentPdf) this.chaineRendu = this.chaineRendu.then(() => this.dessinerPdf());
    else this.appliquerImage();
  }

  tourner() {
    this.rotation = (this.rotation + 90) % 360;
    this.racine.dataset.rotation = String(this.rotation);
    if (this.documentPdf) this.chaineRendu = this.chaineRendu.then(() => this.dessinerPdf());
    else this.appliquerImage();
  }

  appliquerImage() {
    if (this.image) this.image.style.transform = `rotate(${this.rotation}deg) scale(${this.echelle})`;
    this.marquerPremierRendu();
  }

  /**
   * Budget de PERCEPTION : la première page réellement affichée, horodatée depuis le début de la
   * navigation (`performance.now()`). C'est le « ~2 s » constaté par Olivier, mesuré ici dans le
   * navigateur, pas côté serveur. Posé une seule fois, sur la racine de la visionneuse.
   */
  marquerPremierRendu() {
    if (this.premierRenduMarque) return;
    this.premierRenduMarque = true;
    const ms = Math.round(performance.now());
    this.racine.dataset.premierRenduMs = String(ms);
    try {
      performance.mark('apercu-premier-rendu');
    } catch {
      // API de mesure absente : l'attribut porte déjà la valeur
    }
  }

  majIndicateurPage() {
    if (this.pagination && this.documentPdf) {
      this.pagination.hidden = false;
      const compteur = `${this.pageCourante} / ${this.pages}`;
      this.pagination.querySelector('[data-pages]').textContent = this.paginationVolet ? 'Page ' + compteur : compteur;
      this.precedente.disabled = this.pageCourante <= 1;
      this.suivante.disabled = this.pageCourante >= this.pages;
    }
    if (this.indicateurPage) this.indicateurPage.textContent = `page ${this.pageCourante} / ${this.pages}`;
    // Indicateurs de la barre de l'écran maquette (Fiche, volet Documents) : même page,
    // même total, sans créer un second contrôle.
    if (this.indicateurExterne) this.indicateurExterne.textContent = `Page ${this.pageCourante} / ${this.pages}`;
    const propre = this.racine.querySelector('.apercu-doc-page, [data-testid="apercu-page"], [data-testid="apercu-pdf-page"]');
    if (propre) propre.textContent = `Page ${this.pageCourante} / ${this.pages}`;
    this.racine.querySelectorAll('[data-edition-page]').forEach((champ) => { champ.value = String(this.pageCourante); });
  }

  afficherErreur(message) {
    const paragraphe = document.createElement('p');
    paragraphe.className = 'visionneuse-erreur';
    paragraphe.setAttribute('data-testid', 'visionneuse-erreur');
    paragraphe.textContent = message;
    this.zone.replaceChildren(paragraphe);
  }
}

document.querySelectorAll('[data-visionneuse]').forEach((racine) => new Visionneuse(racine).demarrer());
