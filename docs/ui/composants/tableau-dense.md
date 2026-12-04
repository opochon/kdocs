# Tableau dense à en-tête collant

Classes réutilisables : `table table-dense table-collante` dans un parent à overflow:auto.
Les th sont sticky, top:0 avec le fond Fluent opaque et z-index:1. Les lignes denses font 36 px.
Les colonnes quantitatives portent `.montant-chf` : alignement droit, chiffres tabulaires, pas de retour ligne.
Les noms longs peuvent s'ellipser avec title ; dates JJ.MM.AAAA et valeurs courtes restent entières.
Documents ajoute ces classes via le configurateur de colonnes. Les menus de ligne portent les commandes,
aucun champ de saisie ni pile de boutons dans un td. Dates/heures métier : Europe/Zurich.
Oracle : cadre-v5 vérifie sticky et alignement ; vérificateur R2 et R8.
