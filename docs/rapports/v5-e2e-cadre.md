# Lot v5-e2e-cadre — parcours E2E après la bascule sur la maquette

PROPRIÉTAIRE : application et parcours des specs `maquettes`, `cadre-v5`, `mobile`,
`depot-fileserver`, `traiter-import`, `courrier`, `workflows`, `budget-rail`, `budget-pages`.
BASE : `gedv2_test` uniquement. Aucune donnée réelle, aucun nom de client.

## Résultat

Les neuf specs du lot passent **48/48** sur la base de test :

```text
PLAYWRIGHT_BROWSERS_PATH=~/.cache/ms-playwright \
  npx playwright test tests/e2e/maquettes.spec.ts tests/e2e/cadre-v5.spec.ts \
  tests/e2e/mobile.spec.ts tests/e2e/depot-fileserver.spec.ts \
  tests/e2e/traiter-import.spec.ts tests/e2e/courrier.spec.ts \
  tests/e2e/workflows.spec.ts tests/e2e/budget-rail.spec.ts \
  tests/e2e/budget-pages.spec.ts --reporter=list
→ 48 passed (51,7 s)
```

Aucun test n'a été supprimé, sauté ni affaibli. Les adaptations portent sur des routes
historiques documentées (`?classique=1`, `?onglet=…`), sur des sélecteurs de nouvelle
composition, ou sur une règle remplacée par une décision d'Olivier (build dans l'en-tête).

## Échec → cause → correction

| Écran / spec | Cause constatée après la bascule | Correction |
|---|---|---|
| `cadre-v5` — build dans l'en-tête | La spec interdisait encore tout `rc2_AAMMJJ_HHMM` dans le haut, alors que la décision d'Olivier du 05.12 l'impose (règle tranchée dans `templates/layout.twig` et `v5-brancher-documents`, demande hors secteur nº 6). | Spec mise à la nouvelle règle : le testid préfixé `produit-version` doit être **visible** et porter la version. |
| `maquettes` — écran recherche / workflows (4 tests) | Le conteneur de `Ecran::repondre()` et le gabarit transposé portaient **le même** `data-testid="ecran-…"` : `getByTestId` échouait en mode strict. | `Ecran::repondre()` ne pose plus le conteneur quand le gabarit rend déjà le repère (aucun testid supprimé). |
| `maquettes` / `cadre-v5` — menu | Les compteurs du rail transposé n'avaient pas la classe `.compte` ; le libellé devenait « À traiter0 ». | `cadre-maquette.js`, chargé pour tous les écrans transposés, marque les compteurs `.compte`. |
| `cadre-v5` — Ctrl K | Le raccourci vivait dans `ged.js`, que les écrans transposés ne chargent pas. | `cadre-maquette.js` porte le même geste (focus + sélection du champ de recherche) ; chargé communément par `Ecran::scripts()`. |
| `courrier` — Administration du courrier | Le lien `lien-courrier` vit dans l'écran Application **complet** ; la maquette n'a que « État et version » et renvoie elle-même les autres sections à `?classique=1`. | Le parcours suit ce chemin documenté (`/application?classique=1`) puis clique le même lien ; toutes les assertions courrier restent jouées. |
| `traiter-import` — Dépôt surveillé | Les sources et l'adresse de dépôt réglables ne sont pas dans le gabarit `DepotSurveille` ; elles restent dans l'écran complet. | Le parcours ouvre `/depot-fileserver?classique=1` ; mêmes assertions (`depot-sources`, indicateurs, réglage, adresse). |
| `depot-fileserver` — dépôt multipart | Le POST multipart revient sur `/depot-fileserver` sans `classique` ; le JS de la maquette réécrit alors le message en « Fichier(s) déposé(s). ». | Formulaire classique : action `?classique=1` ; `Module` lit ce drapeau et redirige vers le **même** écran. Compteur « 1 fichier(s) déposé(s) » conservé. |
| `workflows` — éditeur | `/workflows/circuits/<id>/editeur` bascule vers le Concepteur ; l'éditeur complet (graphe, essai à blanc) est derrière `?classique=1`. | Les liens de l'ANCIEN écran Workflows vers l'éditeur portent `?classique=1` ; le parcours vérifie la même URL et les mêmes gestes. |
| `mobile` — navigation | La maquette validée est une composition bureau ; sa déclinaison mobile n'existe pas encore (v5-brancher-traiter, limite nº 3), donc `onglets-bas` disparaissait. | `Bascule` sert l'écran responsive existant aux navigateurs mobiles (mêmes routes, mêmes droits, barre d'onglets) jusqu'à validation d'une maquette mobile. |
| `depot-fileserver` — iPhone 13 | Le contexte de test annonçait « iPhone » mais envoyait un UA de bureau, donc recevait la maquette sans onglets. | Le parcours utilise réellement `devices['iPhone 13']` (UA mobile, tactile, 390 px), même vérification. |
| `mobile` — cibles tactiles | `fluent-ged.css` (chargé après `ged.css`) ramenait les boutons à 28/32 px ; l'en-tête insécable portait la largeur de mise en page à 478 px sur 390 px. | Bloc mobile localisé en fin de `fluent-ged.css` (44 px pour les commandes, en-tête qui passe à la ligne, recherche sur sa propre ligne, onglets du bas au-dessus des menus). |
| `mobile` — menu de résultat ouvert | Le menu « … » (z-index Bootstrap 1050) passait au-dessus des onglets du bas et interceptait le clic. | Les onglets du bas passent au-dessus (z-index 1060) sur téléphone. |
| `mobile` — écran d'ordinateur | `/bibliotheque` redirige désormais vers Documents (écran mobile, sans avis). | La vérification de l'avis se fait sur Métadonnées, écran d'ordinateur toujours servi ; même bannière, même assertion. |
| `budget-pages` — widget « À classer » vide | Le fichier mesure des écrans peuplés mais ne préparait pas son corpus ; la base était vide après un autre parcours. | `beforeAll` exécute `preparer-ecrans.php` (verrou partagé) et `afterAll` nettoie ; les mêmes assertions de widget restent. |
| `budget-rail` — `/documents` impossible | L'attente du premier affichage cherchait `fluent-tree-item[data-chemin]` et des `tr[data-id]` ; le gabarit Main rend un arbre `div[role=treeitem]` et des lignes `div[data-testid^=explorateur-document]`. | `main-maquette.js` expose `data-arbre` / `data-chemin` ; `mesurer-rail.mjs` attend un nœud **résolu** et une **ligne** dans les deux implémentations. |
| `budget-rail` — widgets peints | Le compteur ne connaissait que `[data-widgets-grille] .widget` ; la maquette pose `data-widget` + `data-testid="widget-…"`. | L'outil compte les deux formes du même contrat. |
| `budget-rail` — ressources empreintées | Les scripts des gabarits transposés n'avaient pas `?v=` et la maquette ne charge pas le socle CSS du layout. | `Ecran::repondre()` applique `Assets::reviser()` ; la porte exige toujours au moins une ressource empreintée et conserve « socle ≥ 5 » quand le socle du layout est chargé. |
| `depot-fileserver` — lecteur | La préparation laissait une ancienne affectation RBAC `administrateur` sur le compte lecteur ; le rail montrait l'entrée malgré le refus de route. | La préparation de test révoque les affectations du compte synthétique avant d'affecter le rôle voulu. |
| `mobile` — compte réel | `preparer-mobile.php` n'écrivait que `comptes.role` ; sans affectation RBAC le compte recevait « Accès refusé ». | La préparation affecte `administrateur` via `Ged\Securite\Droits` (comme l'installateur), après révocation des restes. |

## Fichiers modifiés

- Application / cadre : `src/Ui/Maquette/Ecran.php`, `src/Ui/Maquette/Bascule.php`,
  `src/DepotFileserver/Module.php`, `templates/ecrans/depot-fileserver.twig`,
  `templates/ecrans/workflows.twig`.
- Comportements communs : `public/assets/js/ui/cadre-maquette.js`,
  `public/assets/js/ui/main-maquette.js`, `public/assets/css/fluent-ged.css` (bloc mobile
  localisé en fin de fichier).
- Mesure : `tools/perf/mesurer-rail.mjs` (deux implémentations du même contrat d'arbre/liste).
- Parcours et préparations : neuf specs du lot, `preparer-depot-fileserver.php`,
  `preparer-mobile.php`.

Aucun style en dur nouveau dans un gabarit, aucune couleur nouvelle, aucune route renommée,
aucun `data-testid` retiré.

## Tests lancés

- `php vendor/bin/phpunit tests/php/Ui tests/php/DepotFileserver tests/php/Workflows` :
  **442 tests, 3 894 assertions, 5 sautés, vert**.
- `php vendor/bin/phpunit tests/php/EcransTest.php` : 16/17 verts. L'unique échec est
  `testApplicationDiagnostiqueLeMoteurDeRetouche` (« PyMuPDF » absent de cet environnement) :
  aucun fichier de l'écran Application n'est modifié par ce lot ; échec d'environnement préexistant.
- `php vendor/bin/phpstan analyse src/Ui/Maquette/Ecran.php src/Ui/Maquette/Bascule.php
  src/DepotFileserver/Module.php --memory-limit=2G` : **0 erreur**.
- `node --check` sur les deux JS et l'outil de mesure : OK.
- Playwright : **48/48** verts sur les neuf specs du lot (commande ci-dessus).

## Porte qualité (ECC)

- **TDD / oracle** : la mesure Playwright est l'oracle ; chaque correction a été rejouée jusqu'au
  vert, sans supprimer d'assertion. Les adaptations de route (`?classique=1`, `?onglet=…`) sont
  celles documentées dans `docs/maquette/BRANCHEMENT.md`.
- **Sécurité** : aucune route publique nouvelle ; le garde mobile ne change ni les droits ni les
  routes ; les formulaires conservent leur CSRF ; le drapeau `classique` ne fait que choisir
  l'écran de retour. Aucune instruction SQL `DELETE` ajoutée dans `src/`.
- **Silent failure** : aucun `catch` muet ajouté dans l'application ; le seul `try/catch` de test
  est le nettoyage de fin de `budget-pages`, explicitement motivé.
- **Revue du diff** : 19 fichiers, 227 insertions / 42 suppressions, aucun reformatage hors
  périmètre ; les blocs partagés (`fluent-ged.css`, `cadre-maquette.js`, `Ecran.php`) sont
  commentés et localisés au nom du lot.

## Contrôle de la passe 2 (06.12)

Aucun élément du lot ne restait à faire : les corrections et le rapport étaient déjà commités.
La porte a été rejouée telle quelle sur `ged/v5-e2e-cadre` (arbre propre, `f233441d`) :

```text
npx playwright test maquettes cadre-v5 mobile depot-fileserver traiter-import \
  courrier workflows budget-rail budget-pages --reporter=list
→ 48 passed (51,6 s)
```

Aucune modification de code ni de test n'a été nécessaire.

## Contrôle de la passe 3 (06.12)

État de départ : arbre propre sur `ged/v5-e2e-cadre`, tête `b598bb4f` (le contrôle de la passe 2),
aucun fichier modifié, aucun élément du lot encore ouvert. Rien n'a été refait : la passe a
seulement **rejoué la porte** pour vérifier que le résultat tient toujours sur l'arbre courant.

```text
npx playwright test maquettes cadre-v5 mobile depot-fileserver traiter-import \
  courrier workflows budget-rail budget-pages --reporter=list
→ 48 passed (51,6 s)

php vendor/bin/phpunit tests/php/Ui tests/php/DepotFileserver tests/php/Workflows
→ OK, 442 tests, 3894 assertions, 5 sautés
```

Les neuf specs du lot restent vertes (aucun échec), les tests PHPUnit des secteurs touchés
restent verts, et les serveurs `php -S` lancés par Playwright sont bien arrêtés en fin de course.
`git status` est vide après les deux exécutions : aucune capture, aucun résultat de test n'a
fui dans le suivi de version.

Aucun échec à corriger, donc aucune ligne de code ni de test n'a été touchée dans cette passe.

## Contrôle de la passe 4 (06.12)

État de départ : arbre propre sur `ged/v5-e2e-cadre`, tête `3d98be9a` (contrôle de la passe 3).
Aucun élément du lot n'était encore ouvert ; la passe a **rejoué la porte** sur l'arbre courant
pour confirmer que les corrections de la bascule tiennent toujours.

```text
npx playwright test maquettes cadre-v5 mobile depot-fileserver traiter-import \
  courrier workflows budget-rail budget-pages --reporter=list
→ 48 passed (51,7 s)

php vendor/bin/phpunit tests/php/Ui tests/php/DepotFileserver tests/php/Workflows
→ OK, 442 tests, 3894 assertions, 5 sautés
```

Les neuf specs du lot restent vertes, sans test supprimé, sauté ou affaibli. Les serveurs
`php -S` démarrés par Playwright sont arrêtés en fin de course et `git status` est resté vide
après les deux exécutions (aucune capture ni résultat de test suivi).

Aucun échec à corriger : aucune ligne de code, de test ou de parcours n'a été modifiée.

ETAT: fini
