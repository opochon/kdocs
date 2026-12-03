// Sonde commune au CLI et aux e2e : aucune correction du DOM pendant la mesure.
function mesurerRegles() {
  const root = document.querySelector('main') || document.body;
  const visible = e => { const r=e.getBoundingClientRect(), s=getComputedStyle(e); return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.opacity !== '0'; };
  const all = (s, r = root) => [...r.querySelectorAll(s)].filter(visible);
  const rect = e => e.getBoundingClientRect();
  const issues = [];
  const id = e => e.dataset.testid || e.getAttribute('id') || e.tagName.toLowerCase();
  const fail = (rule, e, detail) => issues.push({ rule, element: id(e), detail });
  for (const f of all('form')) {
    const fields = all('input:not([type=hidden]):not([type=checkbox]):not([type=radio]),select', f);
    const buttons = all('button[type=submit],button:not([type])', f);
    if (fields.length === 1 && buttons.length && !f.querySelector('textarea,input[type=checkbox],input[type=radio]')) {
      const field = fields[0], button = buttons[0];
      const a = rect(field), b = rect(button);
      if (!field.closest('.input-group') || field.closest('.input-group') !== button.closest('.input-group') || Math.abs(a.right - b.left) > 1 || Math.abs(a.top - b.top) > 1)
        fail('R1', f, 'champ/action : input-group requis et ecart horizontal nul');
    }
  }
  for (const e of all('tbody input:not([type=hidden]),tbody select,tbody textarea,tbody button,tbody .btn')) {
    if (e.matches('input,select,textarea') || e.textContent.trim()) fail('R2', e, 'controle ou bouton texte dans une ligne');
    else if (!e.title && !e.getAttribute('aria-label')) fail('R2', e, 'icone sans libelle accessible');
  }
  for (const row of all('tbody tr')) {
    const columns = [...row.cells].filter(c => c.querySelector('button,.btn'));
    if (columns.length > 1) fail('R2', row, 'plusieurs colonnes actions');
  }
  for (const card of all('.card')) {
    const primaries = all('.btn-primary', card).filter(b => b.closest('.card') === card);
    if (primaries.length > 1) fail('R3', card, `${primaries.length} boutons primaires`);
    for (const b of primaries) {
      const bar = b.closest('.btn-toolbar,.card-footer,.input-group');
      if (bar && rect(bar).right - parseFloat(getComputedStyle(bar).paddingRight) - parseFloat(getComputedStyle(bar).borderRightWidth) - rect(b).right > 2) fail('R3', b, 'primaire avant une autre action ou pas a droite');
    }
  }
  const radii = all('.btn').map(e => Math.max(...['borderTopLeftRadius','borderTopRightRadius','borderBottomLeftRadius','borderBottomRightRadius'].map(k => parseFloat(getComputedStyle(e)[k])))).filter(r=>r>0);
  if (radii.length && Math.max(...radii) - Math.min(...radii) > 1) fail('R3', root, 'rayons des boutons differents');
  const heights = all('.btn').map(e => rect(e).height);
  if (heights.length && Math.max(...heights) - Math.min(...heights) > 1) fail('R3', root, 'hauteurs de boutons differentes');
  if (!all('.card').length) fail('R4', root, 'aucune carte pour les blocs de cet ecran');
  const headers = all('.card-header');
  if (headers.length) {
    const h = rect(headers[0]).height, fs = getComputedStyle(headers[0]).fontSize;
    for (const e of headers) if (Math.abs(rect(e).height - h) > 1 || getComputedStyle(e).fontSize !== fs)
      fail('R4', e, 'hauteur ou police differente des autres en-tetes');
  }
  for (const e of all('h2,h3')) if (!e.closest('.card-header,.modal-header,.offcanvas-header')) fail('R4', e, 'titre de section hors en-tete de carte');
  for (const card of all('.card')) if (!card.querySelector('.card-header')) fail('R4', card, 'carte sans en-tete');
  for (const th of all('thead th')) {
    const cs = getComputedStyle(th), line = parseFloat(cs.lineHeight);
    const contentHeight = rect(th).height - parseFloat(cs.paddingTop) - parseFloat(cs.paddingBottom) - parseFloat(cs.borderBottomWidth) - parseFloat(cs.borderTopWidth);
    if (cs.whiteSpace !== 'nowrap' || contentHeight > line + 2 || !th.title) fail('R5', th, 'en-tete : une ligne, title et text-nowrap requis');
  }
  for (const e of all('input:not([type=hidden]),select')) {
    const name = e.name || '', type = e.type || '';
    const max = /^(date|datetime-local|number|color)$/.test(type) || /^(couleur|code|cle|nombre|limite)$/.test(name) ? 180 : /(^|_)nom$|^libelle$/.test(name) ? 340 : Infinity;
    if (rect(e).width > max + 1) fail('R6', e, `largeur ${Math.round(rect(e).width)} > ${max}px`);
  }
  for (const e of all('.card-header p,.page-tete .titre > .text-body-secondary,.card > p:not([role])')) fail('R7', e, 'explication a presenter en aide avec tooltip');
  for (const e of all('input[type=checkbox],input[type=radio]')) {
    const label = e.closest('label') || (e.id && root.querySelector(`label[for="${CSS.escape(e.id)}"]`));
    if (!label || !e.form || (label !== e.parentElement && Math.abs(rect(label).left - rect(e).right) > 8)) fail('R7', e, 'case hors formulaire ou eloignee de son libelle');
  }
  const bodies = all('.card-body');
  const paddings = bodies.map(e => {const s=getComputedStyle(e);return [s.paddingTop,s.paddingRight,s.paddingBottom,s.paddingLeft].join(' ')});
  if (new Set(paddings).size > 1) fail('R8', root, 'marges internes des cartes differentes');
  for (const label of all('label[for]')) {
    const field = document.getElementById(label.htmlFor);
    if (field && visible(field) && !['checkbox','radio'].includes(field.type) && (rect(label).bottom > rect(field).top + 1 || getComputedStyle(label).textAlign === 'right')) fail('R8', label, 'libelle attendu au-dessus et a gauche');
  }
  if (document.documentElement.scrollWidth > window.innerWidth + 1) fail('R8', root, 'debordement horizontal de la page');
  for (const workspace of all('.ged-screen')) if (window.innerWidth >= 992 && workspace.scrollHeight > workspace.clientHeight + 2) fail('R8', workspace, 'espace de travail tronque : liste ou pied hors cadre');
  return issues;
}

const ecrans = [
  ['metadonnees','/metadonnees'], ['a-traiter','/a-traiter'], ['bibliotheque','/bibliotheque'],
  ['document',null], ['tableau-de-bord','/tableau-de-bord'], ['recherche','/recherche'],
  ['reglages','/reglages'], ['espace-perso','/favoris'], ['liens-partages','/liens-partages'],
  ['workflows','/workflows'], ['comptes','/administration/comptes'], ['groupes','/administration/groupes'],
  ['roles','/administration/roles'], ['permissions','/permissions'], ['journaux','/journaux'],
  ['depot-fichier','/depot-fileserver'], ['corbeille','/corbeille'], ['application','/application'], ['connexion','/connexion']
];

async function controler(page) {
  await page.evaluate(() => document.fonts.ready);
  let chargement = false;
  if (await page.locator('[data-testid="visionneuse-chargement"]').count()) {
    try { await page.waitForFunction(() => [...document.querySelectorAll('[data-testid="visionneuse-chargement"]')].every(e => !e.getClientRects().length), {timeout:15000}, {timeout:15000}); }
    catch (error) { if (error.name !== 'TimeoutError') throw error; chargement = true; }
  }
  const issues = await page.evaluate(mesurerRegles);
  if (chargement) issues.push({rule:'R8',element:'visionneuse-chargement',detail:'apercu encore en chargement apres 15 secondes'});
  return issues;
}


module.exports = {mesurerRegles, controler, ecrans};
