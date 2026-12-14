#!/usr/bin/env node
/**
 * Vérificateur ALGORITHMIQUE des règles d'affichage « façon Microsoft » (SharePoint / M-Files), sur l'écran
 * RENDU (mesures du DOM dans Chromium), pas sur le gabarit. Aucun jugement : chaque règle est une mesure.
 *
 *   node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /metadonnees,/a-traiter [--captures var/ui]
 *   identifiants : GED_UI_COMPTE / GED_UI_MOT_DE_PASSE (défaut : compte synthétique de tests/e2e/preparer-ecrans.php)
 *
 * Règles :
 *   R1 champ-bouton    : un formulaire court (1 champ texte) a ses boutons SUR LA LIGNE du champ, collés (écart ≤ 8 px).
 *   R2 ligne-chargee   : une ligne de liste ne porte ni champ de saisie ni plus de 2 boutons, et ses boutons ne
 *                        passent pas à la ligne : les actions vont dans la barre de commandes, un menu « … »
 *                        ou le volet de détails.
 *   R3 vide            : une carte ou un volet de plus de 240 px n'est pas vide à plus de 55 %.
 *   R4 chevauchement   : deux cartes/volets voisins ne se recouvrent pas ; une carte ne déborde pas horizontalement.
 *   R5 primaire-unique : au plus UN bouton primaire par formulaire ou barre d'actions.
 *   R6 bouton-perdu    : un bouton isolé n'est pas posé seul sur sa ligne en dessous d'un bloc de texte large
 *                        (il appartient à une barre de commandes ou à un pied de formulaire aligné).
 *   R7 chargement      : après networkidle + 1,5 s, aucun texte visible « Chargement… » / « Chargement... ».
 *   R8 cellule-coupee  : dans un td/th visible, un texte de moins de 16 caractères n'est pas coupé
 *                        (scrollWidth > clientWidth) ; seul le Nom long peut l'être, avec title=.
 *   R9 rail-commun     : tout écran authentifié porte le rail commun de layout.twig
 *                        (nav.rail[data-testid="menu"]) ; son absence est un écart.
 *   R10 cadre-identique : l'en-tête et le menu ont la même structure, les mêmes libellés et les mêmes
 *                        destinations sur toutes les routes mesurées (état actif et compteurs neutralisés).
 *   R11 cadre-obligatoire : exactement un en-tête commun visible, un menu commun visible et un main ;
 *                        aucun écran n'est exempté.
 *   R12 débordement    : le conteneur principal ou un volet ne déborde pas horizontalement
 *                        (scrollWidth > clientWidth), sauf zone à défilement volontaire.
 *   R13 chevauchement  : deux lignes de l'arbre ne se recouvrent pas ([data-ligne-arbre]).
 * Sortie : rapport JSON (stdout et --sortie), `duree_ms` = navigation → load par écran (sans les
 * attentes de stabilisation), code de sortie = nombre d'écarts (0 = conforme).
 */
import { pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';
import { mkdirSync, writeFileSync } from 'node:fs';

const require = createRequire(import.meta.url);
let chromium;
try { ({ chromium } = require('playwright')); } catch { ({ chromium } = require('@playwright/test')); }

const args = Object.fromEntries(process.argv.slice(2).reduce((acc, a, i, t) => (a.startsWith('--') ? [...acc, [a.slice(2), t[i + 1] && !t[i + 1].startsWith('--') ? t[i + 1] : '1']] : acc), []));
const base = (args.base || 'http://127.0.0.1:8871').replace(/\/$/, '');
// Largeur de fenêtre : la mission « 0 écart à 1280 et 1440 » se mesure aux deux largeurs.
const largeur = Number(args.largeur || 1440) || 1440;
const ecrans = (args.ecrans || '/tableau-de-bord,/a-traiter,/bibliotheque,/recherche,/metadonnees,/reglages,/application,/journaux,/corbeille,/workflows,/archives,/comptes,/groupes,/roles,/permissions')
  .split(',').map((e) => e.trim()).filter(Boolean);
const compte = process.env.GED_UI_COMPTE || 'testeur@gedv2.test';
const motDePasse = process.env.GED_UI_MOT_DE_PASSE || 'MotDePasse-Test-2026!';
const captures = args.captures || '';

export function mesurer() {
  const visible = (el) => { const r = el.getBoundingClientRect(); const s = getComputedStyle(el); return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none'; };
  const nom = (el) => {
    const t = el.getAttribute('data-testid'); if (t) return `[data-testid="${t}"]`;
    const id = el.id ? `#${el.id}` : '';
    const cls = [...el.classList].slice(0, 2).map((c) => `.${c}`).join('');
    const txt = (el.innerText || el.value || el.getAttribute('placeholder') || '').trim().replace(/\s+/g, ' ').slice(0, 40);
    return `${el.tagName.toLowerCase()}${id}${cls}${txt ? ` « ${txt} »` : ''}`;
  };
  const champsTexte = 'input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=file]):not([type=submit]):not([type=button]), select, textarea';
  const boutons = 'button, .btn, input[type=submit], input[type=button]';
  const ecarts = [];
  const zone = document.querySelector('main, .contenu') || document.body;

  // R1 : formulaire court -> boutons collés au champ, sur sa ligne.
  for (const f of zone.querySelectorAll('form')) {
    if (!visible(f) || f.closest('thead, .top, .recherche-globale')) continue;
    const champs = [...f.querySelectorAll(champsTexte)].filter(visible).filter((c) => !c.closest('label.case'));
    const bts = [...f.querySelectorAll(boutons)].filter(visible);
    if (champs.length !== 1 || bts.length === 0 || bts.length > 3) continue;
    const c = champs[0].getBoundingClientRect();
    for (const b of bts) {
      const r = b.getBoundingClientRect();
      const memeLigne = r.top < c.bottom - 4 && r.bottom > c.top + 4;
      const ecart = r.left - c.right;
      const parmiVoisins = bts.some((o) => o !== b && Math.abs(o.getBoundingClientRect().right - r.left) <= 8 && Math.abs(o.getBoundingClientRect().top - r.top) < 6);
      if (!memeLigne || (ecart > 8 && !parmiVoisins)) {
        ecarts.push({ regle: 'R1 champ-bouton', element: nom(b), champ: nom(champs[0]),
          detail: memeLigne ? `bouton à ${Math.round(ecart)} px du champ` : 'bouton sous le champ (pas sur sa ligne)' });
      }
    }
  }
  // R2 : lignes de liste chargées.
  for (const tr of zone.querySelectorAll('tbody tr')) {
    if (!visible(tr)) continue;
    const saisies = [...tr.querySelectorAll('input[type=text], input:not([type]), input[type=search], textarea')].filter(visible);
    const bts = [...tr.querySelectorAll(boutons)].filter(visible);
    const lignes = new Set(bts.map((b) => Math.round(b.getBoundingClientRect().top / 6)));
    if (saisies.length > 0 || bts.length > 2 || lignes.size > 1) {
      ecarts.push({ regle: 'R2 ligne-chargee', element: nom(tr.querySelector('td') || tr),
        detail: `${saisies.length} champ(s), ${bts.length} bouton(s), ${lignes.size} ligne(s) de boutons dans la ligne de liste` });
    }
  }
  // R3 / R4 : cartes et volets.
  const boites = [...zone.querySelectorAll('.card, .carte, .volet')].filter(visible);
  for (const b of boites) {
    const r = b.getBoundingClientRect();
    if (r.height > 240 && getComputedStyle(b).overflowY !== 'auto') {
      let bas = r.top;
      for (const e of b.querySelectorAll('*')) { if (visible(e) && e.children.length === 0) bas = Math.max(bas, e.getBoundingClientRect().bottom); }
      const vide = r.bottom - bas;
      if (vide / r.height > 0.55 && vide > 200) ecarts.push({ regle: 'R3 vide', element: nom(b), detail: `${Math.round(vide)} px vides sur ${Math.round(r.height)} px` });
    }
    if (b.scrollWidth > b.clientWidth + 4 && getComputedStyle(b).overflowX !== 'auto') {
      ecarts.push({ regle: 'R4 chevauchement', element: nom(b), detail: `déborde de ${b.scrollWidth - b.clientWidth} px en largeur` });
    }
  }
  for (let i = 0; i < boites.length; i++) {
    for (let j = i + 1; j < boites.length; j++) {
      if (boites[i].contains(boites[j]) || boites[j].contains(boites[i])) continue;
      const a = boites[i].getBoundingClientRect(); const b = boites[j].getBoundingClientRect();
      const recouvre = Math.min(a.right, b.right) - Math.max(a.left, b.left) > 4 && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 4;
      if (recouvre) ecarts.push({ regle: 'R4 chevauchement', element: nom(boites[i]), detail: `recouvre ${nom(boites[j])}` });
    }
  }
  // R5 : un seul primaire par formulaire / barre.
  for (const c of zone.querySelectorAll('form, .actions, .barre-commandes, .pied-validation, .card-header, .page-tete')) {
    const p = [...c.querySelectorAll('.btn-primary, .btn.primaire')].filter(visible).filter((b) => b.closest('form, .actions, .barre-commandes, .pied-validation, .card-header, .page-tete') === c);
    if (p.length > 1) ecarts.push({ regle: 'R5 primaire-unique', element: nom(c), detail: `${p.length} boutons primaires : ${p.map(nom).join(', ')}` });
  }
  // R6 : bouton seul sur sa ligne sous un bloc large, dans une carte (hors barres et pieds prévus pour).
  for (const b of zone.querySelectorAll(boutons)) {
    if (!visible(b) || b.closest('.actions, .barre-commandes, .pied-validation, .card-header, .volet-tete, thead, tbody, .input-group, .btn-group, .page-tete, nav')) continue;
    const r = b.getBoundingClientRect();
    const voisins = [...(b.parentElement?.children || [])].filter((e) => e !== b && visible(e));
    const memeLigne = voisins.filter((e) => { const o = e.getBoundingClientRect(); return o.top < r.bottom - 4 && o.bottom > r.top + 4; });
    const carte = b.closest('.card, .carte, .volet');
    if (carte && memeLigne.length === 0 && r.width < carte.getBoundingClientRect().width * 0.4) {
      const prec = b.previousElementSibling;
      if (prec && visible(prec) && prec.getBoundingClientRect().width > r.width * 3) {
        ecarts.push({ regle: 'R6 bouton-perdu', element: nom(b), detail: `seul sur sa ligne sous ${nom(prec)}` });
      }
    }
  }
  // R7 : un libellé de chargement ne reste pas visible après la stabilisation réseau (networkidle + 1,5 s).
  const chargement = /^Chargement(?:\u2026|\.\.\.)?$/;
  for (const el of document.querySelectorAll('*')) {
    if (el.children.length > 0 || !visible(el)) continue;
    const texte = (el.textContent || '').trim();
    if (chargement.test(texte)) {
      ecarts.push({ regle: 'R7 chargement-persistant', element: nom(el),
        detail: `« ${texte} » encore visible après networkidle + 1,5 s` });
    }
  }
  // R8 : une valeur courte ne se coupe pas ; seul un Nom long peut être ellipsé (avec title= au survol).
  for (const cellule of zone.querySelectorAll('td, th')) {
    if (!visible(cellule)) continue;
    // Le texte d'une ICÔNE (SVG) n'est pas une valeur de colonne : on mesure le texte réel de la cellule.
    const clone = cellule.cloneNode(true);
    clone.querySelectorAll('svg, .sr, .visually-hidden').forEach((n) => n.remove());
    const texte = (clone.textContent || '').trim().replace(/\s+/g, ' ');
    if (texte.length === 0 || texte.length >= 16) continue;
    if (cellule.scrollWidth > cellule.clientWidth + 1) {
      ecarts.push({ regle: 'R8 cellule-tronquee', element: nom(cellule),
        detail: `« ${texte} » coupé (${cellule.scrollWidth} px dans ${cellule.clientWidth} px)` });
    }
  }
  // R9 : le rail commun de layout.twig est présent et visible sur tout écran authentifié.
  const rail = document.querySelector('nav.rail[data-testid="menu"]');
  if (!rail || !visible(rail)) {
    ecarts.push({ regle: 'R9 rail-commun', element: rail ? nom(rail) : 'nav.rail[data-testid="menu"]',
      detail: 'rail commun de layout.twig absent ou invisible' });
  }
  // R11 : un cadre complet et UNIQUE. Aucun nom de route n'est exempté.
  for (const selecteur of ['header.top', 'nav.rail[data-testid="menu"]', 'main']) {
    const elements = [...document.querySelectorAll(selecteur)];
    if (elements.length !== 1 || !visible(elements[0])) ecarts.push({
      regle: 'R11 cadre-obligatoire', element: selecteur,
      detail: `${elements.length} élément(s), cadre commun absent, dupliqué ou invisible`,
    });
  }
  // R12 : aucun débordement horizontal du conteneur principal ni d'un volet. Une zone qui défile
  // volontairement (`overflow-x: auto`) est exclue ; sinon `scrollWidth > clientWidth` prouve qu'un
  // contenu sort de sa colonne (le défaut vu par Olivier sur les noms de dossier longs).
  const volets = [...new Set([zone, ...zone.querySelectorAll('.app-docs, [data-volet], .liste-hote, .rail, .details, [data-arbre]')])]
    .filter((el) => el && visible(el));
  for (const volet of volets) {
    const style = getComputedStyle(volet);
    if (style.overflowX === 'auto' || style.overflowX === 'scroll') continue;
    if (volet.scrollWidth > volet.clientWidth + 2) {
      ecarts.push({ regle: 'R12 debordement-horizontal', element: nom(volet),
        detail: `contenu de ${volet.scrollWidth} px dans ${volet.clientWidth} px` });
    }
  }
  // R13 : deux LIGNES de l'arbre ne se recouvrent pas. On mesure les lignes explicites
  // (`[data-ligne-arbre]`, un span par ligne) ; à défaut, les nœuds de l'arbre qui ne contiennent pas
  // l'autre. Un chevauchement vertical ET horizontal de plus de 4 px est un vrai recouvrement.
  let lignesArbre = [...document.querySelectorAll('[data-arbre] [data-ligne-arbre]')].filter(visible);
  if (lignesArbre.length === 0) {
    lignesArbre = [...document.querySelectorAll('[data-arbre] [data-chemin]')].filter(visible);
  }
  for (let i = 0; i < lignesArbre.length; i++) {
    for (let j = i + 1; j < lignesArbre.length; j++) {
      const a = lignesArbre[i]; const b = lignesArbre[j];
      if (a.contains(b) || b.contains(a)) continue;
      const ra = a.getBoundingClientRect(); const rb = b.getBoundingClientRect();
      const vertical = Math.min(ra.bottom, rb.bottom) - Math.max(ra.top, rb.top);
      const horizontal = Math.min(ra.right, rb.right) - Math.max(ra.left, rb.left);
      if (vertical > 4 && horizontal > 4) {
        ecarts.push({ regle: 'R13 chevauchement-arbre', element: nom(a),
          detail: `recouvre ${nom(b)} (${Math.round(vertical)} px x ${Math.round(horizontal)} px)` });
      }
    }
  }
  return ecarts;
}

// Les compteurs, la page active et l'ouverture du groupe Administration varient ; la structure,
// les destinations et les commandes restent identiques.
export function signatureCadre() {
  const signature = (selecteur) => {
    const original = document.querySelector(selecteur);
    if (!original) return null;
    const copie = original.cloneNode(true);
    // Le menu COMMUN est le même partout ; une rubrique qu'UN écran ajoute sous le menu (la
    // « Bibliothèque » de Documents, lot v4-documents-fluent) n'appartient pas au cadre commun et
    // n'est donc pas comparée. On la retire de la copie mesurée, jamais du DOM affiché.
    if (selecteur.includes('nav.rail')) {
      copie.querySelectorAll('[data-rail-biblio], [data-poignee], .rail-biblio').forEach((n) => n.remove());
      // Le groupe Administration est ouvert sur les écrans d'administration et replié ailleurs :
      // cet état de navigation ne change pas le cadre, on le normalise dans la copie mesurée.
      copie.querySelectorAll('details.kg-rail__admin').forEach((n) => n.removeAttribute('open'));
    }
    for (const n of [copie, ...copie.querySelectorAll('*')]) {
      n.removeAttribute('aria-current');
      n.removeAttribute('nonce');
      if (n.classList.contains('compte')) n.textContent = '{compteur}';
    }
    const proprietes = ['display', 'fontFamily', 'fontSize', 'height', 'gap', 'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft'];
    // Les styles du menu actif diffèrent légitimement ; la géométrie/typo des éléments reste commune.
    // L'en-tête, lui, ne connaît aucune variante par écran, couleurs comprises.
    if (selecteur === 'header.top') proprietes.push('color', 'backgroundColor', 'borderColor');
    // Même périmètre pour la géométrie : la rubrique propre à un écran n'est pas mesurée, sinon
    // Documents (seul écran qui pose sa « Bibliothèque » sous le menu) ferait échouer R10.
    const mesures = [...original.querySelectorAll('*')]
      .filter((n) => !(selecteur.includes('nav.rail') && n.closest('[data-rail-biblio], .rail-biblio, [data-poignee]')));
    // Pour la même raison, les styles calculés se lisent avec le groupe Administration ouvert
    // partout, puis l'état réel de la page est restauré (aucun rendu ne survient entre-temps).
    const detailsAdmin = selecteur.includes('nav.rail') ? original.querySelector('details.kg-rail__admin') : null;
    const adminOuvert = detailsAdmin ? detailsAdmin.open : null;
    if (detailsAdmin) detailsAdmin.open = true;
    const styles = [original, ...mesures].map((n) => {
      const style = getComputedStyle(n);
      return Object.fromEntries(proprietes.map((p) => [p, style[p]]));
    });
    if (detailsAdmin) detailsAdmin.open = adminOuvert;
    return JSON.stringify({ html: copie.outerHTML.replace(/>\s+</g, '><').trim(), styles });
  };
  return { entete: signature('header.top'), menu: signature('nav.rail[data-testid="menu"]') };
}

export function comparerCadres(reference, courant) {
  return ['entete', 'menu'].filter((cle) => reference[cle] !== courant[cle]).map((cle) => ({
    regle: 'R10 cadre-identique', element: cle,
    detail: `${cle} différent du cadre de référence (structure, libellés ou destinations)`,
  }));
}

async function executer() {
const navigateur = await chromium.launch();
const page = await navigateur.newPage({ viewport: { width: largeur, height: 900 } });
await page.goto(`${base}/connexion`);
await page.getByTestId('identifiant-connexion').fill(compte);
await page.getByTestId('mot-de-passe-connexion').fill(motDePasse);
await page.getByTestId('action-connexion').click();
await page.waitForLoadState('load');
const rapport = { base, date: new Date().toISOString(), ecrans: {} };
let total = 0;
let cadreReference = null;
if (captures) mkdirSync(captures, { recursive: true });
for (const e of ecrans) {
  try {
    const debut = Date.now();
    const r = await page.goto(base + e, { waitUntil: 'load', timeout: 20000 });
    // Durée de RENDU de l'écran, mesurée jusqu'à l'événement `load` : c'est la grandeur du seuil de
    // temps (les attentes de stabilisation ci-dessous ne comptent pas, sinon 1,5 s serait inatteignable).
    const dureeMs = Date.now() - debut;
    // Mesure APRÈS la stabilisation réseau : une capture prise pendant « Chargement… » ne prouve rien.
    // Précondition obligatoire : si le réseau ne se stabilise pas, la mesure est en échec, jamais verte.
    await page.waitForLoadState('networkidle', { timeout: 60000 });
    // Les accueils à widgets chargent leur contenu par UNE requête JSON par widget : on mesure
    // l'écran COMPOSÉ, pas l'état « Chargement… » (les règles R1..R6 portent sur le contenu vivant).
    // `data-widget-charge` passe à 1 (rendu) ou 2 (panne nommée) : on attend que TOUS soient sortis
    // de l'état 0, sans jamais attendre indéfiniment un widget en panne.
    await page.waitForFunction(() => [...document.querySelectorAll('.widget[data-widget]')]
      .every((w) => w.dataset.widgetCharge === '1' || w.dataset.widgetCharge === '2'),
      null, { timeout: 15000 });
    // Les vignettes sont des IMAGES : la mesure attend qu'elles soient chargées (pas un cadre vide).
    await page.waitForFunction(() => [...document.images].every((img) => img.complete), null, { timeout: 3000 }).catch(() => {});
    await page.waitForTimeout(1500);
    const ecarts = await page.evaluate(mesurer);
    const cadre = await page.evaluate(signatureCadre);
    if (cadreReference) ecarts.push(...comparerCadres(cadreReference, cadre));
    else if (cadre.entete && cadre.menu) cadreReference = cadre;
    if (!r || r.status() >= 400) ecarts.push({ regle: 'HTTP', element: e, detail: `réponse ${r?.status() ?? 0}` });
    // `duree_ms` (branche) : la navigation -> load, grandeur du seuil de temps ; `ecarts` restent ceux d'amont.
    rapport.ecrans[e] = { statut: r?.status() ?? 0, duree_ms: dureeMs, ecarts };
    total += ecarts.length;
    if (captures) await page.screenshot({ path: `${captures}/${e.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') || 'accueil'}.png`, fullPage: true });
  } catch (err) {
    // Une mesure impossible n'est JAMAIS « 0 écart » : le code de sortie du vérificateur est le nombre
    // d'écarts, et une absence d'erreur ne vaut pas validation (règle de la porte qualité). L'écart
    // porte la cause nommée, pour que `tools/recette/seuils.php` et le lecteur la voient.
    const cause = String(err).slice(0, 200);
    rapport.ecrans[e] = { statut: 0, erreur: cause, ecarts: [{ regle: 'MESURE impossible', element: e, detail: cause }] };
    total += 1;
  }
}
await navigateur.close();
rapport.total = total;
const texte = JSON.stringify(rapport, null, 2);
if (args.sortie) writeFileSync(args.sortie, texte);
console.log(texte);
for (const [e, r] of Object.entries(rapport.ecrans)) console.error(`${String(r.ecarts.length).padStart(3)} écart(s)  ${e}${r.erreur ? `  ERREUR ${r.erreur}` : ''}`);
console.error(`TOTAL ${total}`);
process.exitCode = Math.min(total, 250);
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) await executer();
