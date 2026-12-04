# Volets redimensionnables

Comportement commun `ui/cadre.js` sur `[data-redimensionnable]`.
Un nom stable (`dossiers`, `details`) donne la portée de mémoire ; `data-redimension-sens=-1`
indique une prise à gauche. La poignée est un séparateur accessible, avec min/max et valeur courante.
Pointeur : capture de pointerId, déplacement et fin/cancel. Clavier : flèches de 16 px, Home et End.
La largeur est bornée entre 160 px et la place disponible (maximum 640 px), puis mémorisée par compte.
Le CSS consomme `--largeur-volet` ; aucune couleur ni style de maquette n'est recopié.
Utilisé pour l'arbre de dossiers et le volet de détails. Oracle : cadre-v5 mesure les deux largeurs réelles
avant/après +16 px, puis après rechargement.
