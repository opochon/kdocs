// Préférences de présentation : une clé par utilisateur ET contexte, jamais de sélection persistée.
export function preferences(contexte) {
  const utilisateur = document.body?.dataset.utilisateur || 'anonyme';
  const cle = `ged-presentation:${encodeURIComponent(utilisateur)}:${encodeURIComponent(contexte)}`;
  let session = {};
  try {
    const lu = JSON.parse(localStorage.getItem(cle) || '{}');
    if (lu && typeof lu === 'object' && !Array.isArray(lu)) session = lu;
  } catch { /* Une préférence illisible repart du défaut de présentation. */ }
  return {
    lire: (nom, defaut) => session[nom] ?? defaut,
    ecrire(nom, valeur) {
      session[nom] = valeur;
      try { localStorage.setItem(cle, JSON.stringify(session)); }
      catch { /* Stockage refusé : la préférence reste valable dans la page courante. */ }
    },
  };
}
