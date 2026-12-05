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

08:49 : PHPUnit ciblé 36 tests / 109 assertions VERT. Contre-épreuve du badge : suppression de son identifiant => rouge (code 1), restauration => vert. Repli des indicateurs testé rouge puis vert. Captures courantes Accueil/MonEspace ouvertes et comparées : disposition conforme, contenus presque vides car le seed du lot n'a pas encore pu tourner. Vérificateur courant 1280 et 1440 : 0 écart sur les deux routes ; ne vaut pas encore recette du jeu complet. Suite Ui en cours. Préparation RBAC du banc complétée après table manquante. Audit Composer : huit avis PHPMailer préexistants ; demande déjà ouverte dans docs/secteurs/interface.md (ligne 1917).

État final : suite Ui 190 tests / 913 assertions verte ; contrôle isolé final 9 tests / 12 assertions vert ; PHPStan 0 erreur. Captures finales sur seed complet ouvertes et comparées aux deux maquettes. Sonde de données autour des captures : cinq à classer, douze validés avant ET après. Recette Playwright : deux passes rouges, 3/9 sur la deuxième ; sonde de présence ajoutée avant chaque parcours. Nouveau rejeu de diagnostic à nouveau retenu par le verrou commun. Aucun processus d’un autre lot n’est arrêté. Audit Composer : huit avis préexistants, demande propriétaire déjà ouverte.

Nettoyage : instance PHP 8887 et processus de diagnostic du lot arrêtés ; navigateurs des captures et des parcours fermés par les scripts. Préparation de démonstration nettoyée (13 documents). Git add/commit refusés : index.lock hors périmètre en écriture, aucun push. Des points intermédiaires ont été conservés par le harnais externe.

ETAT: bloque (recette navigateur non verte ; huit avis Composer préexistants ; index Git en lecture seule)
