# Objets multi-fichiers (décision du 10.12.2026)

Un **objet multi-fichiers** est un **dossier** dont le nom commence par `multi.`. Le dossier
EST le document ; les fichiers qu'il contient sont ses pièces. Aucune base, aucun service,
aucun format propriétaire : le dossier se copie, se sauvegarde et se relit avec un explorateur.

```
2026/Contrat/Atelier Horizon SA/
  multi.contrat-2027.pdf/          ← l'objet (un seul document dans la GED)
    contrat-2027.pdf               ← pièce PRINCIPALE (aperçu, empreinte, ouverture)
    annexe-tarifs.pdf
    annexe-signature.png
    .meta.json                     ← métadonnées de l'objet (mêmes clés qu'un fichier)
    .versions/                     ← versions de chaque pièce (voir plus bas)
```

## Règles

1. **Nom** : `multi.<nom-du-fichier-principal>`. La pièce principale est le fichier dont le nom
   est exactement ce qui suit `multi.` (extension comprise). Si ce fichier n'existe pas, la
   première pièce triée naturellement devient principale (l'objet reste valide et le dit).
2. **Un objet = un document** : les fichiers à l'intérieur ne sont **jamais** indexés comme
   documents séparés. L'index porte `chemin_relatif` du dossier, `nom`/`fichier` de la pièce
   principale, et la liste des pièces.
3. **Vide n'existe pas** : un dossier `multi.` sans pièce visible (hors `.meta.json`,
   `.versions/`, `.scellement/`) n'est pas un objet.
4. **100 % fichier** : renommer/déplacer l'objet déplace le dossier entier ; la corbeille et la
   restauration manipulent le dossier ; une copie hors GED reste lisible.
5. **Métadonnées** : `multi.<nom>/.meta.json` (même convention que `<fichier>.meta.json`).
6. **Versionnement** : le modèle existant `.versions/<fichier>/vNNN_<empreinte>_<nom>` s'applique
   **par pièce**. Il ne demande aucun service (pas de VSS, pas de btrfs) : c'est le versionnement
   qui « passe partout ». Les clichés natifs restent une optimisation optionnelle.

## État

- Modèle et sélection de la pièce principale : `src/Socle/MultiFichiers.php`,
  `tests/php/Socle/MultiFichiersTest.php` (3 tests, 15 assertions).
- À brancher ensuite (slices séparées, chacune avec ses oracles) :
  1. lecture du fonds (`Fonds`, `Reconstructeur`) : un dossier `multi.*` = une ligne, enfants ignorés ;
  2. dépôt/ajout/retrait de pièces (copie dans le dossier, empreinte de la principale) ;
  3. fiche : lister les pièces, télécharger/ouvrir la principale, ajouter une annexe ;
  4. recherche/aperçu : indexer le texte de la principale (et, si voulu, des annexes) ;
  5. corbeille/déplacement/restauration : le dossier entier, jamais un fichier seul.

Chaque slice doit prouver : un document (pas N), la principale exacte, les annexes intactes,
et la reconstruction depuis le seul dossier.
