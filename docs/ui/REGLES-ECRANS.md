# Règles d'écran K-GED — modèle SharePoint / M-Files sur Fluent 2

Ces règles sont MESURÉES sur l'écran rendu par `tools/ui/verifier-ecrans.mjs` (aucun jugement d'agent).
Un écran est conforme quand le vérificateur rend **0 écart** pour lui.

## Composition d'une page

1. **En-tête** : titre (h1, 24 px) et, à côté, une phrase courte en gris. Rien d'autre.
2. **Barre de commandes** (`.barre-commandes` ou `.actions`) juste sous le titre : boutons sobres avec icône,
   **un seul bouton primaire** (R5). Les actions sur la sélection y apparaissent quand une ligne est choisie.
3. **Contenu** : une liste à colonnes (`table.table`) et, à droite, un **volet de détails** pour l'élément
   sélectionné (propriétés, édition). Pas de grille de cartes quand une liste suffit.

## Règles mesurées

| Règle | Ce qui est interdit | Ce qu'on fait à la place |
|---|---|---|
| R1 champ-bouton | un bouton sous son champ, ou loin à droite avec un grand vide | `div.input-group` : champ + bouton collés sur la même ligne |
| R2 ligne-chargee | un champ de saisie, plus de 2 boutons, ou des boutons sur 2 lignes dans une ligne de liste | menu « … » de la ligne (`dropdown-menu` Bootstrap) ou édition dans le volet de détails |
| R3 vide | une carte ou un volet de plus de 240 px vide à plus de 55 % | carte à la hauteur de son contenu ; navigation secondaire en onglets (TabList) |
| R4 chevauchement | deux blocs qui se recouvrent, un bloc qui déborde en largeur | grille CSS à colonnes `minmax(0, 1fr)` |
| R5 primaire-unique | plusieurs boutons primaires dans un même formulaire ou une même barre | un primaire, les autres sobres |
| R6 bouton-perdu | un bouton seul sur sa ligne sous un bloc large | pied de formulaire (`.actions`) ou bouton collé à son champ |

## Contraintes de lot

- On garde **tous** les `data-testid`, routes et noms de champs : les tests et les parcours s'y appuient.
- Les composants existent déjà (Bootstrap 5.3 + habillage `fluent-ged.css`) : aucun style en dur, aucune
  nouvelle couleur. Les menus « … » utilisent `dropdown` Bootstrap (déjà chargé).
- Un test qui vérifie un balisage ancien n'est modifié que si le **comportement** reste vérifié.
