/**
 * Petits utilitaires DOM de l'explorateur : aucune dépendance, aucun innerHTML avec une donnée
 * utilisateur. Les éléments sont construits par createElement et le texte passe par textContent.
 */

export function el(tag, attributs = {}, enfants = []) {
  const noeud = document.createElement(tag);
  for (const [cle, valeur] of Object.entries(attributs)) {
    if (valeur === null || valeur === undefined || valeur === false) continue;
    if (cle === 'class') noeud.className = String(valeur);
    else if (cle === 'text') noeud.textContent = String(valeur);
    else if (cle === 'dataset') Object.assign(noeud.dataset, valeur);
    else noeud.setAttribute(cle, String(valeur));
  }
  for (const enfant of [].concat(enfants)) {
    if (enfant === null || enfant === undefined) continue;
    noeud.append(enfant instanceof Node ? enfant : document.createTextNode(String(enfant)));
  }
  return noeud;
}

export function vider(noeud) {
  while (noeud.firstChild) noeud.removeChild(noeud.firstChild);
}

export function texte(noeud, valeur) {
  noeud.textContent = valeur === null || valeur === undefined ? '' : String(valeur);
}

export function message(noeud, cause, testid = 'explorateur-message') {
  vider(noeud);
  noeud.append(el('div', {
    class: 'alert alert-secondary mb-0',
    role: 'status',
    'data-testid': testid,
    text: cause,
  }));
}

export function formatDate(valeur) {
  if (!valeur) return '';
  const [annee, mois, jour] = String(valeur).slice(0, 10).split('-');
  return annee && mois && jour ? `${jour}.${mois}.${annee}` : String(valeur);
}

export function formatMontant(valeur) {
  if (valeur === null || valeur === undefined || valeur === '') return '';
  return new Intl.NumberFormat('fr-CH', { style: 'currency', currency: 'CHF' }).format(Number(valeur));
}

export function libelleStatut(statut) {
  return { valide: 'Validé', a_controler: 'À contrôler', en_cours: 'En cours' }[statut] || statut || '';
}

export function slug(valeur) {
  return String(valeur)
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');
}

export function estAbandon(erreur) {
  return erreur && (erreur.name === 'AbortError' || erreur.code === 20);
}
