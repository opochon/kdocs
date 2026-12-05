# Lot v5-fin-accueil-espace-2 — état
PROPRIETAIRE: src/Ui/, templates/, public/assets/, tests/php/Ui/, tests/e2e/preparer-ecrans.php
PARTAGE: tools/ui/maquettes.json, docs/rapports/
ACCEPTATION: Accueil et MonEspace conformes aux références ; 0 écart du vérificateur.
VERIFS: PHPUnit Ui, PHPStan, verifier-ecrans, captures et comparaison.
RETOUR: git revert des commits du lot.

R19: PARTIE — les services Widgets, les routes, le framework Fluent et les registres personnels existent. Réutilisation ; composition et présentation à corriger.
Références ouvertes: captures et sources Accueil et MonEspace. Boîtes transverses lues (lecture seule hors périmètre autorisé).
En cours: oracles HTML tirés du verdict, avant correction.

08:38 : reprise adaptée à PropositionDocument ; exceptions de validation conservées dans un volet dépliable. Tests isolés de composition : 8 tests / 10 assertions verts. PHPStan : 0 erreur. Suite HTTP et navigateur en attente du verrou gedv2_test ; sonde Windows du propriétaire en cours. Aucun résultat navigateur déclaré avant le rejeu.
