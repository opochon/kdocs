/**
 * Rendu tableur .xlsx/.xls/.ods/.csv avec SheetJS Community Edition 0.20.3 (distribution officielle
 * cdn.sheetjs.com, Apache-2.0), vendue localement. Un onglet par feuille ; le HTML produit par
 * `sheet_to_html` est ASSAINI avant insertion (aucun script, aucun gestionnaire d'événement).
 */
import { paginationVolet } from './pagination.js';
import { briqueGlobale } from './chargeur.js';
import { el, vider } from '../explorateur/utils.js';

let xlsx = null;

async function briques() {
  if (xlsx) return xlsx;
  xlsx = await briqueGlobale('/assets/vendor/sheetjs/xlsx.full.min.js', 'XLSX');
  return xlsx;
}

export async function afficher(conteneur, fiche, { signal } = {}) {
  const bibliotheque = await briques();
  const reponse = await fetch(fiche.rendu.url, { signal, credentials: 'same-origin' });
  if (!reponse.ok) throw new Error(await cause(reponse));
  const donnees = new Uint8Array(await reponse.arrayBuffer());
  if (signal?.aborted) throw new DOMException('abandon', 'AbortError');

  const classeur = bibliotheque.read(donnees, { type: 'array', cellDates: true });
  const feuilles = classeur.SheetNames || [];
  if (feuilles.length === 0) throw new Error('classeur sans feuille lisible');

  const onglets = el('ul', { class: 'nav nav-pills nav-sm mb-2 gap-1', 'data-testid': 'apercu-feuilles' });
  const corps = el('div', { class: 'table-responsive', 'data-testid': 'apercu-tableur' });
  conteneur.append(onglets, corps);

  const boutons = [];
  function montrer(nom) {
    boutons.forEach((b, i) => {
      b.className = `nav-link btn btn-sm ${feuilles[i] === nom ? 'active' : 'btn-outline-secondary'}`;
      b.setAttribute('aria-current', feuilles[i] === nom ? 'page' : 'false');
    });
    vider(corps);
    const feuille = classeur.Sheets[nom];
    const html = bibliotheque.utils.sheet_to_html(feuille, { id: 'tableur-table', editable: false });
    const table = assainirTable(html);
    table.classList.add('table', 'table-sm', 'table-bordered', 'table-striped', 'align-middle', 'mb-0');
    corps.append(table);
  }

  feuilles.forEach((nom, index) => {
    const bouton = el('button', {
      type: 'button', class: 'nav-link btn btn-sm btn-outline-secondary',
      'data-testid': `apercu-feuille-${index}`, text: nom,
    });
    bouton.addEventListener('click', () => aller ? aller(index) : montrer(nom));
    boutons.push(bouton);
    onglets.append(el('li', { class: 'nav-item' }, bouton));
  });
  const aller = paginationVolet(conteneur, feuilles.length, (index) => montrer(feuilles[index]), signal);
  if (!aller) montrer(feuilles[0]);

  return () => {
    onglets.remove();
    corps.remove();
  };
}

const BALISES = new Set(['TABLE', 'THEAD', 'TBODY', 'TFOOT', 'TR', 'TD', 'TH', 'B', 'I', 'U', 'STRONG', 'EM', 'BR', 'SPAN']);
const ATTRIBUTS = new Set(['colspan', 'rowspan', 'class', 'id']);

/** Assainit le tableau rendu par SheetJS : liste blanche de balises et d'attributs. */
function assainirTable(html) {
  const documentParse = new DOMParser().parseFromString(html, 'text/html');
  const source = documentParse.querySelector('table');
  const cible = document.createElement('table');
  if (!source) return cible;
  for (const attribut of ['id']) {
    if (source.hasAttribute(attribut)) cible.setAttribute(attribut, source.getAttribute(attribut));
  }
  copier(source, cible);
  return cible;
}

function copier(source, cible) {
  for (const enfant of source.childNodes) {
    if (enfant.nodeType === Node.TEXT_NODE) {
      cible.append(document.createTextNode(enfant.textContent || ''));
      continue;
    }
    if (enfant.nodeType !== Node.ELEMENT_NODE) continue;
    const balise = enfant.tagName.toUpperCase();
    if (!BALISES.has(balise)) continue;
    const noeud = document.createElement(balise.toLowerCase());
    for (const attribut of enfant.attributes) {
      if (ATTRIBUTS.has(attribut.name.toLowerCase())) noeud.setAttribute(attribut.name, attribut.value);
    }
    copier(enfant, noeud);
    cible.append(noeud);
  }
}

async function cause(reponse) {
  try {
    const donnees = await reponse.json();
    return donnees && donnees.cause ? `aperçu indisponible : ${donnees.cause}` : `aperçu indisponible (HTTP ${reponse.status})`;
  } catch (erreur) {
    return `aperçu indisponible (HTTP ${reponse.status})`;
  }
}
