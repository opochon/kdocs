/**
 * Fichiers texte : le contenu est affiché tel quel via textContent (aucune interprétation HTML), donc
 * aucun script du fichier ne peut s'exécuter. La taille est bornée par le serveur ; un fichier
 * illisible donne un message nommé.
 */
import { el } from '../explorateur/utils.js';

export async function afficher(conteneur, fiche, { signal } = {}) {
  const reponse = await fetch(fiche.rendu.url, { signal, credentials: 'same-origin' });
  if (!reponse.ok) throw new Error(await cause(reponse));
  const texte = await reponse.text();
  if (signal?.aborted) throw new DOMException('abandon', 'AbortError');

  const bloc = el('pre', {
    class: 'bg-white border rounded p-3 small mb-0 overflow-auto',
    style: 'max-height:70vh;white-space:pre-wrap',
    'data-testid': 'apercu-texte',
    text: texte,
  });
  conteneur.append(bloc);

  return () => bloc.remove();
}

async function cause(reponse) {
  try {
    const donnees = await reponse.json();
    return donnees && donnees.cause ? `aperçu indisponible : ${donnees.cause}` : `aperçu indisponible (HTTP ${reponse.status})`;
  } catch (erreur) {
    return `aperçu indisponible (HTTP ${reponse.status})`;
  }
}
