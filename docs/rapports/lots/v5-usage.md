# Lot v5-usage — état de reprise du 05.12.2026

PROPRIETAIRE : écrans Accueil, Recherche, Partages, MonEspace, Workflows et Concepteur ; gabarits, JavaScript et adaptateurs associés.
PARTAGE : composants du cadre v5 et tools/ui/maquettes.json (ajouts ciblés).
ACCEPTATION : conformité aux six références, zéro écart du vérificateur ; Workflows < 300 ms serveur ; widgets indépendants en parallèle ; Journaux < 250 ms sur 20 000 entrées.
VERIFS : oracle rouge puis vert, PHPUnit Ui et secteurs concernés, vérificateur UI, captures ouvertes et comparées, PHPStan, revue ECC.
RETOUR : commits par écran ; aucune donnée utilisateur supprimée.

## Diagnostic et prérequis

- Consignes locales et transverses, boîtes tous/ged, règles d'écran, porte qualité et LISEZMOI des maquettes lus. Les boîtes externes n'ont pas été modifiées : elles sont hors des racines autorisées.
- Branche : ged/v5-usage ; HEAD initial 7d7a6e478ad013ebe80c9c08ec7a9a5e23df5a0a ; arbre initial propre.
- R19 : PARTIE. Les écrans et comportements existent en partie ; réutiliser le cadre et les travaux utiles des branches citées, sans recopier les maquettes ni réimplémenter le cadre.
- Le cadre requis est disponible sur origin/ged/v5-cadre (336c9ab1), mais absent de HEAD. Le merge-base est HEAD ; templates/partiels/entete.twig et public/assets/js/ui/cadre.js sont absents ici.
- Le journal du cadre C:/ged-local/run/v5-cadre.etat annonce son acceptation et sa publication sur v2 le 05.12 à 00:05.

## Blocage mesuré

Commande : `git merge --no-edit origin/ged/v5-cadre`.

Sortie (code 1) :

```text
fatal: update_ref failed for ref 'ORIG_HEAD': cannot lock ref 'ORIG_HEAD': unable to create directory for F:/DATA/DEVELOPPEMENT/GEDv2/.git/worktrees/v5-usage/ORIG_HEAD
```

`git rev-parse --git-dir` renvoie `F:/DATA/DEVELOPPEMENT/GEDv2/.git/worktrees/v5-usage`.
Ce répertoire est hors des racines autorisées en écriture de cette session. L'approbation est désactivée. La fusion préalable et les commits demandés ne sont donc pas exécutables dans cet environnement.

## Travail restant

1. Rendre les métadonnées Git du dépôt/worktree accessibles en écriture dans l'environnement d'exécution, puis intégrer le cadre accepté depuis la référence actualisée.
2. Lire les six sources de maquettes et ouvrir leurs captures ; établir les oracles rouges des comportements manquants avant modification.
3. Recomposer et vérifier chaque écran ; reprendre sélectivement Recherche et les performances des anciennes branches sans rebase de ces branches.
4. Mesurer les budgets, comparer les captures, compléter le mapping des maquettes, exécuter les portes et créer les commits par écran vert.

## Mesures et comparaison visuelle

Aucune mesure avant/après ni comparaison visuelle effectuée : intégration du prérequis refusée avant modification produit. Aucun serveur, navigateur ou processus persistant lancé par cette session.

## Porte qualité

Aucun code produit modifié. Tests fonctionnels, PHPStan et revue ECC du produit non exécutés ; aucun résultat vert revendiqué. Ce rapport ne vaut pas validation du lot.

ETAT: bloque (métadonnées Git hors des racines autorisées en écriture ; intégration du cadre et commits impossibles)
