/**
 * Mesure de la DOUBLE UI (lot v5-double-ui-1) : ce qui reste joignable seulement par le chemin
 * classique, lu dans le DOM rendu et non dans les gabarits.
 *
 * Ce module est partagé par l'outil de mesure (`mesurer-double-ui.mjs`) et par la garde
 * (`tests/e2e/double-ui.spec.ts`) : une seule définition de l'écran, du snapshot et de la clé
 * d'action, donc aucune divergence possible entre le rapport et le garde-cliquet.
 *
 * Aucun testid, aucune route n'est modifié ici : on lit.
 */

import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';

/** Écrans du Registre (`templates/maquette/pages`), avec leur URL par défaut et leur URL classique. */
export function ecrans(prep) {
  const doc = prep.a_classer?.id ?? 1;
  const facture = prep.facture?.id ?? 9010;
  const circuit = prep.circuit ?? 1;
  const conflit = prep.conflit?.document && prep.conflit?.conflit
    ? `/documents/${prep.conflit.document}/conflit/${prep.conflit.conflit}`
    : null;
  const importUrl = prep.import?.import ? `/imports?import=${prep.import.import}` : '/imports';
  const recherche = '/recherche?q=contrat%20maintenance&type=Contrat';

  return [
    { ecran: 'Accueil', defaut: '/tableau-de-bord', classique: null,
      note: 'Gabarit transposé unique ; aucun chemin classique exposé par la route.' },
    { ecran: 'ATraiter', defaut: '/a-traiter', classique: `/a-traiter?doc=${doc}&edition=1`,
      note: 'La bascule est refusée dès que `?edition` est présent (visionneuse d’édition).' },
    { ecran: 'Application', defaut: '/application', classique: '/application?classique=1',
      note: 'Sections de configuration, reconstruction et PDF/A gardées en classique.' },
    { ecran: 'Archives', defaut: '/archives', classique: '/archives?classique=1',
      note: 'Liste, volet et gestes avancés (vérification, durées, destruction) en classique.' },
    { ecran: 'BilanImport', defaut: importUrl, classique: null,
      note: 'Aucun commutateur classique : la route rend le gabarit transposé ou son repli.' },
    { ecran: 'Concepteur', defaut: `/workflows/circuits/${circuit}/editeur`,
      classique: `/workflows/circuits/${circuit}/editeur?classique=1`,
      note: 'Éditeur graphique complet (chemin calculé, essai à blanc) en classique.' },
    { ecran: 'Conflit', defaut: conflit, classique: null,
      note: 'Aucun commutateur classique ; le gabarit transposé et son repli partagent la route.' },
    { ecran: 'Corbeille', defaut: '/corbeille', classique: null,
      note: 'Aucun commutateur classique.' },
    { ecran: 'DepotSurveille', defaut: '/depot-fileserver', classique: '/depot-fileserver?classique=1',
      note: 'Relevé, garantie, export et journal de l’ancien écran en classique.' },
    { ecran: 'Fiche', defaut: `/documents/${facture}`, classique: `/documents/${facture}?vue=classique`,
      note: '`?vue=classique` rend l’ancienne fiche complète (actions avancées).' },
    { ecran: 'Instantanes', defaut: '/instantanes', classique: '/instantanes?classique=1',
      note: 'Rétention, planification, audit et restauration en classique.' },
    { ecran: 'Journaux', defaut: '/journaux', classique: null,
      note: 'Aucun commutateur classique.' },
    { ecran: 'Main', defaut: `/documents?doc=${facture}`, classique: `/explorateur?doc=${facture}`,
      note: '`/explorateur` garde l’ancien écran ; `/documents` rend le gabarit transposé.' },
    { ecran: 'MatricePermissions', defaut: '/administration/matrice', classique: null,
      note: 'Ancienne matrice seulement en repli (bascule inactive) ; aucun commutateur par URL.' },
    { ecran: 'Metadonnees', defaut: '/metadonnees', classique: '/metadonnees?classique=1',
      note: 'Listes, étiquettes et règles de l’ancien écran en classique.' },
    { ecran: 'MonEspace', defaut: '/favoris', classique: null,
      note: 'Aucun commutateur classique.' },
    { ecran: 'Partages', defaut: '/partages-avec-moi', classique: '/partages-avec-moi?vue=classique',
      note: '`?vue=classique` garde l’ancien écran complet.' },
    { ecran: 'Personnes', defaut: '/administration/comptes', classique: '/administration/comptes?classique=1',
      note: 'Volets et formulaires de l’ancien écran en classique.' },
    { ecran: 'Pieces', defaut: '/documents?ecran=pieces', classique: null,
      note: 'Aucun commutateur classique.' },
    { ecran: 'Recherche', defaut: recherche, classique: `${recherche}&vue=classique`,
      note: '`?vue=classique` garde les filtres à formulaire et l’enregistrement de vue.' },
    { ecran: 'Reglages', defaut: '/reglages', classique: '/reglages?classique=1',
      note: 'Sécurité et sections absentes de la maquette en classique.' },
    { ecran: 'SourcesDistantes', defaut: '/sources-distantes', classique: null,
      note: 'Page composée ; aucune bascule classique par URL.' },
    { ecran: 'Workflows', defaut: '/workflows', classique: '/workflows?classique=1',
      note: 'Éditeur, catalogue, administration et journal en classique.' },
    { ecran: 'AppareilsRelies', defaut: '/reglages/appareils', classique: null,
      note: 'Page composée ; l’ancien écran n’est que le repli (mobile ou gabarit absent).' },
  ];
}

/**
 * Snapshot du DOM rendu. Fonction AUTONOME (passée à `page.evaluate`) : elle ne doit rien
 * capturer de son contexte Node.
 */
export function instantane() {
  const visible = (el) => {
    const r = el.getBoundingClientRect();
    const s = getComputedStyle(el);
    // Les repères d'accessibilité posés à `left:-9999px` ne sont pas des boutons visibles.
    return r.width > 0 && r.height > 0 && r.right > 0 && r.bottom > 0 && r.left > -1000
      && s.visibility !== 'hidden' && s.display !== 'none';
  };
  const texte = (el) => (el.innerText || el.value || el.getAttribute('aria-label') || '')
    .replace(/\s+/g, ' ').trim().slice(0, 90);
  const description = (el) => {
    const attrs = {};
    for (const a of el.attributes) {
      if (a.name.startsWith('data-') || a.name === 'id' || a.name === 'name' || a.name === 'type'
        || a.name === 'href' || a.name === 'action' || a.name === 'method') {
        attrs[a.name] = a.value;
      }
    }
    const estForm = el.tagName.toLowerCase() === 'form';
    // Formulaire ANCÊTRE d'un bouton : un bouton `type=submit` n'a ni méthode ni action propres,
    // sa destination est celle du formulaire. Lire ce contexte évite d'inventer une URL.
    const formAncetre = estForm ? null : el.closest('form');
    return {
      tag: el.tagName.toLowerCase(),
      testid: el.getAttribute('data-testid'),
      // `el.id` est MASQUÉ par un champ nommé « id » dans un formulaire (accès nommé HTML) :
      // on lit toujours l'attribut.
      id: el.getAttribute('id') || null,
      role: el.getAttribute('role') || null,
      dans_tablist: el.closest('[role="tablist"], .nav-tabs') !== null,
      texte: texte(el),
      visible: visible(el),
      attrs,
      // Destination portée par le formulaire ancêtre (bouton submit), sans invention.
      formulaire: formAncetre === null ? null : {
        methode: (formAncetre.getAttribute('method') || 'get').toUpperCase(),
        action: formAncetre.getAttribute('action') ?? '',
        testid: formAncetre.getAttribute('data-testid'),
      },
      champs: estForm
        ? [...el.querySelectorAll('input[name], select[name], textarea[name]')]
          .map((c) => c.getAttribute('name')).filter(Boolean)
        : undefined,
    };
  };

  const testids = [...document.querySelectorAll('[data-testid]')].map((el) => ({
    testid: el.getAttribute('data-testid'),
    tag: el.tagName.toLowerCase(),
    visible: visible(el),
    texte: texte(el),
  }));

  const formulaires = [...document.querySelectorAll('form')].map((f) => ({
    methode: (f.getAttribute('method') || 'get').toUpperCase(),
    action: f.getAttribute('action') ?? '',
    testid: f.getAttribute('data-testid'),
    visible: visible(f),
    texte: texte(f),
    champs: [...f.querySelectorAll('input[name], select[name], textarea[name]')]
      .map((c) => c.getAttribute('name')).filter(Boolean),
  }));

  const boutonsMorts = [];
  const selecteurBouton = 'button, [role="button"], input[type="submit"], input[type="button"], a.btn, a[role="button"], a:not([href])';
  for (const el of document.querySelectorAll(selecteurBouton)) {
    if (!visible(el)) continue;
    const dansForm = el.closest('form') !== null;
    const actionJs = el.closest('[data-action]') !== null || el.hasAttribute('data-action');
    const href = el.tagName.toLowerCase() === 'a' ? el.getAttribute('href') : null;
    if (dansForm || actionJs || (href !== null && href !== '' && href !== '#')) continue;
    boutonsMorts.push(description(el));
  }

  // Les actions de l'ÉCRAN, pas le cadre commun : on ne compte ni l'en-tête, ni le rail, ni le
  // pied. Le volet de détails est HORS de `<main>` sur plusieurs écrans : il fait partie de
  // l'écran et doit donc être mesuré.
  const interactifs = [];
  const selecteur = 'form, button, [role="button"], [role="tab"], input[type="submit"], input[type="button"], a[data-testid], [data-action]';
  for (const el of document.querySelectorAll(selecteur)) {
    if (el.closest('header, nav.rail, footer')) continue;
    interactifs.push(description(el));
  }

  return {
    url: location.pathname + location.search,
    titre: document.title,
    testids,
    formulaires,
    boutonsMorts,
    interactifs,
    // Scripts réellement chargés par CE rendu (y compris modules importés dynamiquement) :
    // la couverture JS se juge sur les scripts de l'écran, pas sur tout le dépôt.
    ressources: performance.getEntriesByType('resource')
      .map((e) => e.name).filter((n) => /\.js(?:[?#]|$)/.test(n)),
  };
}

/** Normalise une valeur variable (identifiant, jeton) pour que la garde soit stable d’un fonds à l’autre. */
export function normaliser(valeur) {
  return String(valeur)
    .replace(/[a-f0-9]{8,}/gi, '{jeton}')
    .replace(/\d+/g, '{n}')
    .replace(/\s+/g, ' ')
    .trim();
}

/** Clé stable d’une action du DOM : testid d’abord, sinon action déclarée, route, identifiant ou libellé. */
export function cleAction(element) {
  const tag = (element.tag || element.tagName || '').toLowerCase();
  const testid = element.testid ?? element.getAttribute?.('data-testid') ?? null;
  if (tag === 'form') {
    const methode = (element.methode || element.attrs?.method
      || element.getAttribute?.('method') || 'get').toUpperCase();
    const action = element.action ?? element.attrs?.action ?? element.getAttribute?.('action') ?? '';
    const champs = (element.champs || []).slice(0, 4).join(',');
    const signature = element.testid || element.id || champs;
    return `form:${methode} ${action === '' ? '(action absente)' : normaliser(action)}`
      + (signature ? ` [${normaliser(signature)}]` : '');
  }
  if (testid) return `geste:testid:${normaliser(testid)}`;
  const dataAction = element.attrs?.['data-action'] ?? element.getAttribute?.('data-action');
  if (dataAction) return `geste:action:${normaliser(dataAction)}`;
  if (element.id) return `geste:id:${normaliser(element.id)}`;
  const href = element.attrs?.href ?? element.getAttribute?.('href');
  if (href && href !== '#' && !href.startsWith('javascript:')) return `lien:${normaliser(href)}`;
  const nom = element.attrs?.name ?? element.getAttribute?.('name');
  if (nom) return `geste:name:${normaliser(nom)}`;
  const libelle = element.texte ?? (element.innerText || '').trim();
  return `geste:texte:${normaliser(libelle)}`;
}

/** Gestes JS qui ne font que changer la vue (pas une mutation) : méthode GET, sans invention. */
const ACTIONS_LECTURE = new Set([
  'zoom-avant', 'zoom-arriere', 'rotation', 'plein-ecran', 'theme', 'dialogue', 'onglet',
  'menu-plus', 'menu-version', 'ajuster', 'fermer-reglages', 'recherche-vue-vignettes',
  'recherche-vue-liste', 'suivant', 'corriger', 'fichiers', 'photo', 'filtrer', 'filtre',
]);

/** Empreinte courte et déterministe (djb2) : uniquement pour désambiguïser un identifiant trop long. */
function empreinte(texte) {
  let h = 5381;
  for (let i = 0; i < texte.length; i++) h = (((h << 5) + h) ^ texte.charCodeAt(i)) >>> 0;
  return h.toString(16).padStart(8, '0');
}

/**
 * Identifiant stable d'une action : dérivé de l'écran et de la clé normalisée, jamais d'un compteur
 * d'ordre. Rejouer la mesure rend donc exactement les mêmes identifiants.
 */
export function identifiantAction(ecran, cle) {
  const slug = (valeur) => String(valeur)
    .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
    .toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
  const partieEcran = slug(ecran);
  let partieCle = slug(cle);
  if (partieCle.length > 80) {
    partieCle = `${partieCle.slice(0, 70)}-${empreinte(cle)}`;
  }
  return `${partieEcran}--${partieCle}`;
}

/** État d'une action d'après sa présence dans les deux UI mesurées. */
export function etatPresence(web, mobile) {
  if (web && mobile) return 'partagee';
  if (web) return 'web seulement';
  if (mobile) return 'mobile seulement';
  return 'absente';
}

/**
 * Destination HTTP portée par le DOM de l'action, sans invention :
 *   - formulaire : sa méthode et son action ;
 *   - lien : GET et son href ;
 *   - bouton `data-url` : GET et cette URL (navigation) ;
 *   - bouton submit : la méthode et l'action du formulaire ancêtre ;
 *   - geste JS sans destination : la méthode se déduit du geste (lecture vs mutation) et l'URL est
 *     celle de l'écran sur lequel il s'exécute.
 *
 * @returns {{methode: string, url: string|null, porte: 'form'|'lien'|'formulaire'|'geste'}}
 */
export function destinationAction(element, pageUrl) {
  const tag = (element.tag || '').toLowerCase();
  const attrs = element.attrs || {};
  // Le contrat ne connaît que GET et POST. Un formulaire HTML `method="dialog"` ne fait aucune
  // requête HTTP : il ferme un dialogue. On le porte en POST (soumission de formulaire), sans URL,
  // et la permission reste portée par le gabarit.
  const methodeHttp = (valeur) => {
    const methode = String(valeur || 'GET').toUpperCase();
    return methode === 'GET' || methode === 'POST' ? methode : 'POST';
  };
  if (tag === 'form') {
    const brute = element.action ?? attrs.action ?? '';
    const bruteMethode = (element.methode || attrs.method || 'GET').toUpperCase();
    const http = bruteMethode === 'GET' || bruteMethode === 'POST';
    return {
      methode: methodeHttp(bruteMethode),
      url: brute === '' ? null : normaliser(brute),
      porte: http ? 'form' : 'geste',
    };
  }
  const href = attrs.href;
  if (href && href !== '#' && !href.startsWith('javascript:')) {
    return { methode: 'GET', url: normaliser(href), porte: 'lien' };
  }
  const dataUrl = attrs['data-url'];
  if (dataUrl) {
    return { methode: 'GET', url: normaliser(dataUrl), porte: 'lien' };
  }
  if (element.formulaire && (element.formulaire.action || '').trim() !== '') {
    return {
      methode: methodeHttp(element.formulaire.methode),
      url: normaliser(element.formulaire.action),
      porte: 'formulaire',
    };
  }
  const dataAction = attrs['data-action'] || '';
  const lecture = ACTIONS_LECTURE.has(dataAction) || element.role === 'tab' || element.dans_tablist;
  return {
    methode: lecture ? 'GET' : 'POST',
    url: pageUrl ? normaliser(pageUrl) : null,
    porte: 'geste',
  };
}

/**
 * Union des actions des deux UI d'un écran, avec leur présence de part et d'autre.
 * Une action vue dans une seule UI n'est pas inventée dans l'autre : son booléen reste faux.
 *
 * @returns {Array<{cle: string, element: object, web: boolean, mobile: boolean, etat: string}>}
 */
export function actionsParUi(web, mobile) {
  const indexer = (snapshot) => {
    const vues = new Map();
    for (const element of snapshot?.interactifs || []) {
      const cle = cleAction(element);
      if (!vues.has(cle)) vues.set(cle, element);
    }
    return vues;
  };
  const dansWeb = indexer(web);
  const dansMobile = indexer(mobile);
  const cles = [...new Set([...dansWeb.keys(), ...dansMobile.keys()])]
    .sort((a, b) => a.localeCompare(b));
  return cles.map((cle) => {
    const webPresent = dansWeb.has(cle);
    const mobilePresent = dansMobile.has(cle);
    return {
      cle,
      element: dansWeb.get(cle) ?? dansMobile.get(cle),
      web: webPresent,
      mobile: mobilePresent,
      etat: etatPresence(webPresent, mobilePresent),
    };
  });
}

/**
 * Index du JS de l'application, lu une fois : sert à dire qu'une action « classique » est déjà
 * produite par le script du rendu par défaut (même testid posé à l'exécution, même `data-action`,
 * même route), donc qu'elle n'est PAS une fonction restée au classique.
 *
 * @param {string} racine racine du dépôt
 * @param {(chemin: string) => string} [lire] lecteur injectable (tests)
 * @returns {Array<{fichier: string, contenu: string}>}
 */
export function indexerJs(racine, lire) {
  const base = join(racine, 'public', 'assets', 'js');
  const fichiers = [];
  const parcourir = (dossier) => {
    for (const nom of readdirSync(dossier)) {
      const chemin = join(dossier, nom);
      if (statSync(chemin).isDirectory()) parcourir(chemin);
      else if (chemin.endsWith('.js')) {
        fichiers.push({ fichier: relative(racine, chemin).replace(/\\/g, '/'),
          contenu: lire ? lire(chemin) : readFileSync(chemin, 'utf8') });
      }
    }
  };
  parcourir(base);
  return fichiers;
}

/** Cherche la trace d’une action dans le JS de l’application ; rend le fichier ou `null`. */
export function couvertureJs(action, index = []) {
  const brut = action.testid || '';
  const stable = action.cle || '';
  let aChercher = [];
  if (brut !== '') {
    aChercher.push(brut);
    // Testid dynamique (`documents-supprimer`, `menu-compte-3`…) : le préfixe stable suffit.
    const base = brut.replace(/-\d+$/, '-');
    if (base !== brut && base.length >= 6) aChercher.push(base);
  } else if (stable.startsWith('geste:action:')) {
    aChercher.push(stable.slice('geste:action:'.length));
  } else if (stable.startsWith('geste:texte:')) {
    aChercher.push(stable.slice('geste:texte:'.length));
  } else if (stable.startsWith('form:')) {
    // « form:POST /administration/comptes [action,id,…] » : la route seule est cherchable.
    const corps = stable.slice('form:'.length).replace(/^[A-Z]+ /, '');
    const action2 = corps.split(' [')[0].trim();
    if (action2 !== '' && action2 !== '(action absente)') aChercher.push(action2.replace(/\{n\}/g, ''));
  }
  aChercher = aChercher.map((v) => v.trim()).filter((v) => v.length >= 4);
  for (const { fichier, contenu } of index) {
    if (aChercher.some((v) => contenu.includes(v))) return fichier;
  }
  return null;
}

/**
 * Cherche la trace d'un BOUTON MORT (ni form, ni data-action, ni href) dans le JS chargé par le
 * défaut : testid, attribut data-*, libellé, ou comportement Bootstrap/cadre. Rend le fichier
 * (ou « Bootstrap 5 ») sinon `null` : le bouton est alors réellement sans handler.
 */
export function couvertureBouton(bouton, index = []) {
  const attrs = bouton.attrs || {};
  if (attrs['data-bs-toggle']) return 'Bootstrap 5 (data-bs-toggle)';
  if (bouton.role === 'tab' || attrs.role === 'tab' || bouton.dans_tablist) {
    const onglets = index.find((j) => j.contenu.includes('tablist') || j.contenu.includes('role="tab"'));
    if (onglets) return onglets.fichier;
  }
  const valeurs = [];
  if (bouton.testid) {
    valeurs.push(bouton.testid);
    // Préfixes stables : `type-1` → `type-`, `restaurer-tout-le-dossier-au-03-12-18-00` →
    // `restaurer-tout-le-dossier`. Un testid dynamique est reconnu par son préfixe littéral.
    const morceaux = bouton.testid.split('-');
    for (let n = 2; n <= morceaux.length; n++) {
      const prefixe = morceaux.slice(0, n).join('-');
      if (prefixe.length >= 4) valeurs.push(prefixe, prefixe + '-');
    }
  }
  for (const [nom, valeur] of Object.entries(attrs)) {
    if (!nom.startsWith('data-') || nom === 'data-bs-toggle') continue;
    // Un attribut booléen (`data-restaurer-selection`) vaut "" : c'est SON NOM que lit le JS.
    valeurs.push(String(valeur).length >= 4 ? String(valeur) : nom);
  }
  if (bouton.texte) {
    const texte = bouton.texte;
    valeurs.push(texte, texte.replace(/\s*\(.*$/, ''), texte.replace(/\s+—.*$/, ''));
    const mots = texte.split(/\s+/).slice(0, 2).join(' ');
    if (mots.length >= 4) valeurs.push(mots);
  }
  const cherchees = valeurs.map((v) => v.trim()).filter((v) => v.length >= 4);
  for (const { fichier, contenu } of index) {
    if (cherchees.some((v) => contenu.includes(v))) return fichier;
  }
  return null;
}

/**
 * Actions présentes en classique et absentes du rendu par défaut (comparaison normalisée).
 * `couvert_js` nomme le script qui produit déjà l'action dans le rendu par défaut : ces actions
 * ne sont pas des fonctions restées au classique (elles sont seulement injectées à l'exécution).
 */
export function actionsSeulementClassiques(defaut, classique, index = []) {
  const clesDefaut = new Set(defaut.interactifs.map(cleAction));
  const vues = new Map();
  for (const element of classique.interactifs) {
    const cle = cleAction(element);
    if (clesDefaut.has(cle) || vues.has(cle)) continue;
    const action = { cle, ...element };
    action.couvert_js = couvertureJs(action, index);
    vues.set(cle, action);
  }
  return [...vues.values()].sort((a, b) => a.cle.localeCompare(b.cle));
}

/** Testids présents en classique et absents du défaut (valeur brute, ordre alphabétique). */
export function testidsSeulementClassiques(defaut, classique) {
  const presents = new Set(defaut.testids.map((t) => t.testid));
  const vus = new Map();
  for (const t of classique.testids) {
    if (presents.has(t.testid) || vus.has(t.testid)) continue;
    vus.set(t.testid, t);
  }
  return [...vus.values()].sort((a, b) => a.testid.localeCompare(b.testid));
}

/** Formulaires présents en classique et absents du défaut (méthode + action). */
export function formulairesSeulementClassiques(defaut, classique) {
  const cles = new Set(defaut.formulaires.map((f) => `${f.methode} ${normaliser(f.action)}`));
  const vus = new Map();
  for (const f of classique.formulaires) {
    const cle = `${f.methode} ${normaliser(f.action)}`;
    if (cles.has(cle) || vus.has(cle)) continue;
    vus.set(cle, f);
  }
  return [...vus.values()];
}
