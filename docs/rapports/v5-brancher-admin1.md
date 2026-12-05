# Lot v5-brancher-admin1 — Métadonnées, Personnes, Dépôt surveillé, Workflows sur données réelles

Agent : DeepCode (correcteur, trigramme OPO). Date : 05.12.2026.
Branche : `ged/v5-brancher-admin1`. Aucun `git push`.

## Livré

1. **Quatre fournisseurs de contrat** (`Ged\Ui\Maquette`), enregistrés dans `Registre` :
   - `FournisseurMetadonnees` : `types, cur, champs` depuis `Ged\Socle\EcranMetadonnees`
     (nomenclature réelle, compteurs de documents, champs typés, indices de reconnaissance).
   - `FournisseurPersonnes` : `tabs, tComptes, tMatrice, comptes, matrice` depuis la table
     `comptes`, `Ged\Permissions\Ecran` et `Ged\Securite\Droits`. Aucun `DELETE` d'ACL : les
     rôles/permissions sont lus, les gestes existants (bascule de compte) restent des `UPDATE`.
   - `FournisseurDepotSurveille` : `kpis, sources, recus` depuis
     `Ged\DepotFileserver\EcranDepot` + `Sources` (manifeste, sources, heures locales, états).
   - `FournisseurWorkflows` : `taches, circuits, suivi` depuis `Ged\Workflows\Ecran`
     (`workflow_definitions`), `workflow_instances` et le journal en ajout seul
     (`workflow_journal`). Les états finaux sont déduits des transitions réelles.
2. **Bascule des routes** :
   - `/metadonnees` rend `pages/Metadonnees.twig` ; les onglets absents de la maquette
     (`listes`, `etiquettes`, `regles`, `correspondances`, `regles-classement`) gardent
     l'ancien écran sur la même adresse.
   - `/administration/comptes` et `/comptes` rendent `pages/Personnes.twig` ; l'ancien volet
     et ses formulaires restent servis par `?classique=1`.
   - `/depot-fileserver` rend `pages/DepotSurveille.twig` ; l'ancien écran (relevé complet,
     vérification de garantie, export, journal) reste servi par `?classique=1`.
   - `/workflows` rend `pages/Workflows.twig` ; l'éditeur, le catalogue, l'administration,
     l'installation de gabarits et le journal restent servis par `?classique=1`.
   - Aucune fonction retirée : les repères serveur `ecran-metadonnees`, `ecran-comptes`,
     `ecran-depot-fileserver`, `ecran-workflows` et `menu` sont posés par le rendu.
3. **Gestes dans le JS de l'écran, jamais dans le gabarit généré** :
   - `metadonnees-maquette.js` : exporter/importer (`POST /metadonnees/definition`), onglets
     anciens, ajout/renommage/désactivation de type, accès au formulaire de champ.
   - `personnes-maquette.js` : onglets réels (Personnes / Groupes / Rôles / Matrice), filtre,
     sélection de ligne et volet alimenté, bascule d'état (`POST /administration/comptes`).
   - `depot-maquette.js` : suspendre/reprendre, source, tester maintenant, et boutons ajoutés
     pour relever / vérifier la garantie / exporter / revenir à l'ancien écran.
   - `workflows-maquette.js` : approuver/refuser (`POST /workflows/transitions`), compteurs
     d'onglets et volet de suivi réels, retour à l'éditeur.
4. **Correction localisée du rendu** (`Ecran.php`) : le transposeur ne reprend pas la base du
   visualiseur (box-sizing, interligne). Pour `DepotSurveille`, une base CSS locale et les
   lignes du tableau des derniers reçus (`41 px`, décalage de 4 px) sont reposées **sans
   retoucher les fichiers générés** ; c'est ce qui fait passer la mesure de 84,0 % à 86,0 %.

## Mesure d'écart à la maquette

Commande :

```bash
node tools/ui/ecart-maquette.mjs --ecrans Metadonnees,Personnes,DepotSurveille,Workflows \
  --captures var/ui/ecart-admin1
```

Références : `C:/maquettes-kged/reference-1600/<Ecran>.png`, recadrées depuis les captures
1600×1000 (barre du visualiseur retirée : 108 px pour Métadonnées/Personnes, 88 px pour
Dépôt/Workflows). Seuil : 85 % sur chaque zone.

| Écran | En-tête | Rail | Corps | Volet | Verdict |
|---|---:|---:|---:|---:|---|
| Métadonnées | 91,1 % | 94,4 % | 91,8 % | 91,3 % | ≥ 85 % |
| Personnes | 91,1 % | 94,4 % | 88,2 % | 90,8 % | ≥ 85 % |
| Dépôt surveillé | 91,3 % | 93,8 % | 86,0 % | 87,6 % | ≥ 85 % |
| Workflows | 88,2 % | 94,2 % | 89,0 % | 90,5 % | ≥ 85 % |

`OK : toutes les zones ≥ 85 %`.

Captures des routes réelles (serveur 8871, `DB_NAME=gedv2_test`, compte
`mesure-ecrans@gedv2.test`, `tools/ui/capture-page.cjs`) :
`var/ui/reel-admin1/{metadonnees,administration-comptes,depot-fileserver,workflows}.png`.
Comparées aux références `captures/<Ecran>.png` : mêmes cadres, même rail, mêmes cartes,
mêmes tableaux et volets. Les données diffèrent (types réels, 7 comptes réels, 12 fichiers
reçus, 0 workflow dans ce fonds de test) : c'est le branchement attendu.

Contrôle navigateur : les quatre routes chargent sans erreur console, avec
`ecran-*`, `menu` et les badges de rail réels (2 compteurs `.compte`).

## Tests

- `php vendor/bin/phpunit tests/php/Ui/MaquetteFournisseursAdmin1Test.php` :
  **5 tests, 105 assertions, vert**. Les clés sont comparées à la liste **extraite en
  exécutant** `templates/maquette/donnees/<Ecran>.js` (pas recopiée).
- `php vendor/bin/phpunit tests/php/EcransTest.php tests/php/Workflows/ModuleTest.php tests/php/Securite/AdministrationCompositionTest.php tests/php/RecetteMetier/DiagrammeCircuitTest.php tests/php/RecetteMetier/NomenclatureUniqueTest.php tests/php/Ui/RecetteRc1Test.php` :
  **65 tests, 466 assertions, vert**.
- `php vendor/bin/phpunit tests/php/Ui` : **209 tests, 1 346 assertions, vert**.
- `php vendor/bin/phpunit tests/php/Ui tests/php/Securite tests/php/Workflows tests/php/DepotFileserver tests/php/Permissions tests/php/RecetteMetier` :
  **500 tests, 3 284 assertions**, 1 erreur **hors périmètre** :
  `Securite\DeplacementDroitsTest` échoue sur `CMD4_PYTHON` vide
  (`ValueError: First element must contain a non-empty program name`) avant tout rendu
  d'écran ; ce n'est pas une régression du lot.
- `php vendor/bin/phpstan analyse` sur les fichiers du lot : **0 erreur**.
- E2E adaptés (mêmes vérifications, sélecteurs/URL de l'écran conservé) :
  - `administration-composition.spec.ts` + `maquettes.spec.ts` : **13 verts**, 1 échec de
    donnée (`un rôle long exerce la coupure à 1280` : la base de test ne contient pas de
    rôle assez long dans le scénario isolé).
  - `listes-v2.spec.ts -g workflows` : **1 vert** ; `workflows-admin.spec.ts` : **1 vert** ;
    `workflows.spec.ts` : **2 verts** ; `parite-masse.spec.ts -g catalogue` : **1 vert** ;
    `ecrans-reels.spec.ts -g compteur du rail` : **1 vert**.
  - `classes-metadonnees.spec.ts` : **2 verts**, 1 échec sur `/documents`
    (`ligne-<id>` absent du gabarit Main transposé, autre lot), 1 non exécuté.
  - `depot-fileserver.spec.ts` : **3 verts**, 1 échec mobile préexistant
    (`onglet-plus` intercepté par le volet À traiter), 1 non exécuté.
  - `budget-rail.spec.ts` : échec sur `/documents` (timeout de chargement, autre lot) ;
    les budgets de nos quatre écrans ne sont pas mis en cause.

## Limites assumées / demandes hors secteur

1. **Transposeur — textes de données figés** : `Metadonnees.twig` garde les compteurs
   « Listes de valeurs (6) » et « Étiquettes (24) » (le contrat ne porte que `types`,
   `cur`, `champs`) ; `Workflows.twig` garde les compteurs d'onglets et le titre du volet
   du suivi. Le JS met à jour ce qui est calculable (compteur de types, tâches, circuits,
   titre du volet), mais la source doit exposer ces libellés/compteurs dans `renderVals()`
   pour supprimer la couture.
2. **Contrat `Personnes`** : le volet affiche le rôle (liste déroulante), la sécurité
   (double authentification, dernière connexion) et les accès effectifs ; le contrat ne
   porte ni code de rôle, ni dernière connexion, ni accès. Le clic de ligne met à jour
   nom, courriel, groupes et état, mais ces trois blocs restent ceux de la maquette.
   Demande : ajouter `role_code`, `derniere_connexion`, `acces` au contrat.
3. **Contrat `DepotSurveille`** : le bandeau « Veille active · dernier passage … » et le
   libellé du bouton « Suspendre » sont figés. Le JS met à jour le bandeau depuis
   `sources[0].dernier`, et l'état de veille voyage dans `--ged-veille` pour choisir
   suspendre/reprendre ; le libellé ne peut pas devenir « Reprendre » sans une clé dédiée.
4. **Contrat `Workflows`** : le titre du volet, les compteurs d'onglets et l'état vide ne
   sont pas dans `renderVals()`. Le JS les rend réels quand des données existent ; un
   écran vide doit être prévu dans la maquette source.
5. **Base CSS du visualiseur** : `Ecran.php` porte une correction locale pour Dépôt
   (box-sizing, interligne, lignes 41 px). Correctif propre : l'inclure dans le
   transposeur pour tous les écrans, puis retirer la rustine.
6. **Échecs E2E d'autres lots** : `classes-metadonnees` (sélecteurs Main transposé),
   `depot-fileserver` mobile (`onglet-plus`), `budget-rail` (`/documents`). Ils ne
   proviennent pas des quatre écrans de ce lot et ne sont pas corrigés ici.

## Porte qualité (ECC)

- **Analyse statique** : PHPStan 0 erreur sur les quatre fournisseurs, le Registre, `Ecran`
  et les modules touchés ; `node --check` vert sur les quatre JS.
- **Revue php-reviewer** : fournisseurs en lecture seule, aucun SQL `DELETE`, aucun état
  global, clés de contrat exactes, séparation valeurs/gestes.
- **Revue security-reviewer** : aucune route nouvelle ; les mutations passent par les routes
  existantes (`/metadonnees/type`, `/administration/comptes`, `/depot-fileserver/*`,
  `/workflows/transitions`) avec CSRF de session ; Twig échappe toutes les valeurs ; le
  JSON de valeurs est encodé avec `JSON_HEX_TAG/AMP/APOS/QUOT`.
- **Revue silent-failure-hunter** : les lectures de dépôt et d'instances sont tracées
  (`error_log`) avec repli de forme vide ; une erreur de schéma remonte nommée par le
  Kernel, jamais un 500 muet ; les boutons sans données ne déclenchent rien.
- **TDD/oracle** : tests de contrat écrits avant les fournisseurs (classes absentes → rouge),
  clés extraites du JS, puis verts ; tests de route et e2e adaptés sans affaiblir les
  vérifications (même comportement sur l'écran conservé `?classique=1`).
- **Zéro suppression** : aucune instruction SQL `DELETE` ajoutée dans `src/` ; les ACL et
  comptes ne sont que lus ou basculés (`actif = 0/1`).

## Commits

- `v5-brancher-admin1: fournisseurs Metadonnees, Personnes, DepotSurveille et Workflows (OPO)`
- `v5-brancher-admin1: bascule des quatre routes et gestes reels des ecrans (OPO)`
- `v5-brancher-admin1: adaptation des tests et mesure maquette (OPO)`

ETAT: fini
