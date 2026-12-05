// K-GED — sélection d'une tâche dans la liste des workflows.
//
// Contrat de balisage (aucune donnée métier ici) :
//   tr[data-lien-tache]   ligne de tâche ; un clic hors d'un contrôle (lien, bouton, menu) ouvre
//                         l'adresse de sélection, rendue par le serveur (?onglet=…&tache=…).
// La sélection reste une adresse : elle survit au rechargement, au clavier et au retour arrière,
// et le volet de droite est rendu par Twig sur les données réelles.

for (const ligne of document.querySelectorAll('tr[data-lien-tache]')) {
  const lien = ligne.getAttribute('data-lien-tache') || '';
  if (lien === '') continue;
  ligne.addEventListener('click', (evenement) => {
    if (!(evenement.target instanceof Element)) return;
    // Un geste propre garde son comportement natif : lien, bouton, champ, menu.
    if (evenement.target.closest('a, button, input, select, textarea, label, .dropdown-menu')) return;
    window.location.href = lien;
  });
}
