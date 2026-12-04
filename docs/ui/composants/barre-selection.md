# Barre de sélection

Composant : `partiels/barre-selection.twig`, bloc `selection_actions`, `.selection-actions`.
Repères : `data-actions-selection`, `data-selection-nombre`, `data-selection-annuler`.
Cachée à zéro ; dès la première case cochée, affiche « N document(s) sélectionné(s) », les commandes
contextuelles et Annuler la sélection. Le fond utilise `colorBrandBackground2`.
Documents synchronise l'état dans son module ; les listes Twig utilisent `ui/liste-volet.js`.
Le clic sur une ligne consulte sans cocher. Une case ou Espace sélectionne. Les liens et boutons gardent
leur geste propre. L'arrivée, le rechargement et le retour arrière repartent sans sélection.
La sélection n'est jamais écrite dans localStorage. Les actions POST/CSRF existantes restent inchangées.
Oracle : cadre-v5 (consulter, cocher, annuler, recharger).
