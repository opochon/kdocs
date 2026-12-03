/**
 * Recherche instantanée : frappe débouncée (250 ms), touche Échap pour vider, et annulation déléguée à
 * l'appelant (un AbortController par requête de liste). L'interface ne filtre jamais localement : le
 * serveur reste la seule source du résultat et de son total.
 */
export function creerRecherche({ champ, surRecherche }) {
  let minuterie = null;

  function programmer() {
    clearTimeout(minuterie);
    minuterie = setTimeout(() => surRecherche(champ.value.trim()), 250);
  }

  champ.addEventListener('input', programmer);
  champ.addEventListener('keydown', (evenement) => {
    if (evenement.key === 'Escape') {
      champ.value = '';
      clearTimeout(minuterie);
      surRecherche('');
    }
  });

  return {
    valeur: () => champ.value.trim(),
    arreter: () => clearTimeout(minuterie),
  };
}
