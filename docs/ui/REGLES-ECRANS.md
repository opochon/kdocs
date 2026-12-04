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
| R7 chargement-persistant | un libellé « Chargement… » / « Chargement... » encore visible après la stabilisation | chargement terminé (ou erreur nommée) ; jamais un texte d’attente qui reste |
| R8 cellule-tronquee | dans un `td`/`th` visible, un texte de **moins de 16 caractères** coupé (`scrollWidth > clientWidth`) | largeur de colonne suffisante ; seul le Nom long s’ellipse, avec `title=` au survol |
| R9 rail-commun | un écran authentifié sans le rail commun de `layout.twig` | le rail commun `nav.rail[data-testid="menu"]` est présent et visible, entrée courante surlignée |
| R12 debordement-horizontal | `scrollWidth > clientWidth` sur le conteneur principal ou un volet (hors zone à défilement volontaire) | trois volets `minmax(0, 1fr)`, noms tronqués, aucune largeur fixe qui pousse la page |
| R13 chevauchement-arbre | deux lignes de l’arbre dont les rectangles se recouvrent verticalement **et** horizontalement | une ligne = une ligne (`[data-ligne-arbre]`), nom ellipsé avec `title=`, pas de retour à la ligne |

### Comment R7, R8, R9, R12 et R13 sont mesurées

- Le vérificateur attend **`networkidle` puis 1,5 s** avant de mesurer et de capturer : une mesure prise
  pendant `Chargement…` ne prouve rien.
- **R7** parcourt le document rendu et signale tout élément visible sans enfant dont le texte est exactement
  `Chargement…` ou `Chargement...` (une attente nommée plus longue, comme « Chargement de l’aperçu… », n’est
  pas visée : elle est traitée par les règles de son bloc).
- **R8** parcourt les cellules visibles de la zone de contenu et compare `scrollWidth` à `clientWidth` lorsque
  le texte fait moins de 16 caractères. Les valeurs courtes (taille, nombre d’éléments, date) doivent tenir ;
  le Nom peut s’ellipser au-delà, et porte alors `title=` avec le libellé complet.
- **R9** exige `nav.rail[data-testid="menu"]`, visible. Un écran qui redessine son propre rail ou son propre
  en-tête est un écart, même si son menu ressemble au rail commun.
- **R12** mesure `main.contenu`, `.app-docs`, `[data-volet]`, `.liste-hote`, `.rail`, `.details` et
  `[data-arbre]`. Une zone dont `overflow-x` vaut `auto`/`scroll` est exclue (elle défile par choix) ;
  partout ailleurs `scrollWidth > clientWidth + 2` est un débordement.
- **R13** compare les rectangles des `[data-ligne-arbre]` visibles : un chevauchement de plus de 4 px
  verticalement **et** horizontalement signale deux lignes qui se recouvrent. À défaut de lignes
  explicites, les `[data-chemin]` de l’arbre sont mesurés (les nœuds parents qui contiennent un enfant
  sont ignorés).

## Contraintes de lot

- On garde **tous** les `data-testid`, routes et noms de champs : les tests et les parcours s'y appuient.
- Les composants existent déjà (Bootstrap 5.3 + habillage `fluent-ged.css`) : aucun style en dur, aucune
  nouvelle couleur. Les menus « … » utilisent `dropdown` Bootstrap (déjà chargé).
- Un test qui vérifie un balisage ancien n'est modifié que si le **comportement** reste vérifié.

## Cadre commun v5 — R10 et R11

- **R10 cadre-identique** : compare les signatures DOM de `header.top` et `nav.rail[data-testid="menu"]`
  entre les routes du rejeu. Seuls `aria-current`, les valeurs des `.compte` et les nonces sont neutralisés.
  Modifier une destination, un libellé ou ajouter un contrôle produit un écart. Comparer dans une même session
  et un même viewport, donc avec les mêmes droits.
- **R11 cadre-obligatoire** : exactement un en-tête commun visible, un rail commun visible et un `main`.
  Absence, invisibilité ou doublon = écart. Pas de liste d'exceptions par écran. Une navigation HTTP en erreur
  ou impossible à mesurer fait également échouer la commande.

La sélection a sa propre barre, distincte des commandes permanentes. Cliquer une ligne consulte le document
sans cocher ; seules les cases sélectionnent. L'arrivée et le retour arrière repartent sans sélection.
