/**
 * Client JSON des points d'entrée de l'explorateur. Une requête périmée est ANNULÉE (AbortController) :
 * une frappe rapide ne laisse jamais une vieille réponse écraser la nouvelle. Une erreur serveur est
 * toujours nommée (étape, cause, référence) et remontée telle quelle à l'interface.
 */

export class ErreurApi extends Error {
  constructor(cause, statut = 0, details = null) {
    super(cause);
    this.name = 'ErreurApi';
    this.statut = statut;
    this.details = details;
  }
}

export async function appelJson(base, chemin, parametres = {}, signal = null) {
  const url = new URL(base + chemin, window.location.origin);
  for (const [cle, valeur] of Object.entries(parametres)) {
    if (valeur === null || valeur === undefined || valeur === '') continue;
    url.searchParams.set(cle, String(valeur));
  }
  let reponse;
  try {
    reponse = await fetch(url, {
      signal,
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    });
  } catch (erreur) {
    if (erreur && erreur.name === 'AbortError') throw erreur;
    throw new ErreurApi('serveur injoignable (réseau)');
  }
  let donnees = null;
  try {
    donnees = await reponse.json();
  } catch (erreur) {
    if (erreur && erreur.name === 'AbortError') throw erreur;
    throw new ErreurApi(`réponse illisible du serveur (HTTP ${reponse.status})`, reponse.status);
  }
  if (!reponse.ok) {
    const cause = donnees && donnees.cause ? donnees.cause : `erreur HTTP ${reponse.status}`;
    throw new ErreurApi(cause, reponse.status, donnees);
  }
  return donnees;
}
