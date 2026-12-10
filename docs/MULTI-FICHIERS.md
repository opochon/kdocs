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
- **Branché le 10.12.2026 (lot `multi-fichiers`)** — slices 1 à 3 :
  1. lecture du fonds : `MultiFichiers::parcourir()` est le parcours UNIQUE de `Fonds`, `Reconstructeur`
     et `Indexeur` ; un dossier `multi.*` = une entrée, ses pièces ne descendent jamais dans l'index ;
  2. dépôt/pièces : `src/Socle/PiecesObjet.php` (ajouter une annexe sous `.tmp` + `rename`, empreinte
     vérifiée, nom jamais écrasé ; retirer vers `multi.*/.corbeille/` avec ses versions) ; versions PAR
     PIÈCE dans `multi.*/.versions/<pièce>/vNNN_<empreinte8>.<ext>` via `Fichiers::archiver` ;
  3. fiche : panneau « Pièces de l'objet » (rendu serveur dans le panneau de droite), aperçu et
     téléchargement de la principale par les routes existantes, téléchargement de chaque pièce
     (`GET /documents/{id}/pieces/{nom}`), ajout (`POST /documents/{id}/pieces`) et retrait
     (`POST /documents/{id}/pieces/{nom}/retirer`).
  Corbeille (`DepotFichiers::miseALaCorbeille`) et restauration manipulent le dossier entier.
  Oracles : `tests/php/Socle/MultiFichiersObjetTest.php` (8 tests) et
  `tests/e2e/multi-fichiers.spec.ts` (fiche : liste, visionneuse de la principale, téléchargement de
  chaque pièce, ajout puis retrait d'une annexe).
- La VEILLE du dépôt file-server (`DepotFileserver\Veille`) continue de garantir et versionner CHAQUE
  pièce fichier par fichier : elle ne crée aucune ligne d'index documentaire et ne peut donc pas faire
  d'un objet « N documents ». Ses archives vivent dans `.<pièce>/` (format du secteur file-server),
  à côté du `.versions/<pièce>/` du Socle.
- À brancher ensuite : recherche/aperçu du texte des annexes (slice 4 de la doc d'origine) et
  déplacement d'un objet par l'écran (le glisser-déposer de la bibliothèque raisonne encore en
  documents simples).
