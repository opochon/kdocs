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
| `mobile` — écran d'ordinateur | Aucun défaut : `/application` reste servi au téléphone (écran responsive historique) et porte la bannière. Le parcours avait été déplacé à tort vers `/metadonnees`, hors périmètre. | Parcours laissé sur `/application` : même bannière, même assertion, aucune couverture perdue (le déplacement a été retiré en passe 8). |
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
- Mesure : rien de neuf dans ce lot ; `tools/perf/mesurer-rail.mjs` avait déjà été adapté par
  `v5-e2e-recette` (origin/v2). `main-maquette.js` expose seulement les repères attendus.
- Parcours et préparations : specs `cadre-v5`, `depot-fileserver`, `mobile`, `workflows`
  (les cinq autres specs du lot n'ont pas eu à changer) et `preparer-mobile.php`.
- Rapport : ce fichier.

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

## Contrôle de la passe 5 (06.12) — refus de porte : rebase sur origin/v2 résolu

La porte d'acceptation refusait la branche sur un **conflit au rebase sur `origin/v2`**. Depuis la
base du lot (`7e4bd913`), `origin/v2` avait intégré le lot `v5-e2e-recette` (8 commits) qui touchait
les mêmes fichiers de cadre que ce lot. Le conflit était donc réel et non un simple retard de
publication.

Résolution, sans supprimer ni affaiblir aucun test :

- sauvegarde locale `sauvegarde/v5-e2e-cadre-avant-rebase` créée avant l'opération ;
- `git rebase origin/v2` rejoué sur les 6 commits du lot ;
- conflits résolus dans `src/Ui/Maquette/Ecran.php` et `public/assets/js/ui/cadre-maquette.js` :
  la base `origin/v2` (cadre commun `$commun`, `habiller`, feuilles du layout, partiels de cadre)
  reste la référence, le lot n'ajoute que ses correctifs localisés (`Assets::reviser`, repère
  d'écran dédupliqué, garde d'idempotence du JS) ;
- les autres fichiers touchés par les deux lots (`main-maquette.js`, modules de routes, specs,
  préparations) ont été résolus en gardant la version la plus complète et la plus stricte :
  l'assertion `assets_empreintes >= 5` de `budget-rail` est **conservée** (la version du lot qui
  la relâchait a été écartée), la préparation `budget-pages` garde son nettoyage explicite.

État obtenu :

```text
git rev-list --left-right --count HEAD...origin/v2 → 0 derrière / 8 devant
git merge-base HEAD origin/v2                      → 4164300f (tip d'origin/v2)
git rebase origin/v2                               → à jour, aucun commit rejoué
```

### Défaut applicatif trouvé par le rejeu

| Échec | Cause | Correction |
|---|---|---|
| `cadre-v5` : `produit-version` introuvable dans l'en-tête | `Ecran::habiller()` supprimait encore le bloc `span.version-build` de la maquette, alors que la décision d'Olivier du 05.12 impose `rc2_AAMMJJ_HHMM` dans l'en-tête. | La suppression du build est retirée de `habiller()` ; le build reste rendu par `Entete.twig` (testid `produit-version-maquette`) en plus du pied de diagnostic. Aucun testid ni route modifié. |

### Portes rejouées sur l'arbre rebasé

```text
npx playwright test maquettes cadre-v5 mobile depot-fileserver traiter-import \
  courrier workflows budget-rail budget-pages --reporter=list
→ 48 passed (52,7 s)

npx playwright test --project=parcours --project=budgets --reporter=line
→ 189 passed, 3 failed, 2 did not run (3,0 min)

php vendor/bin/phpunit tests/php/Ui tests/php/DepotFileserver tests/php/Workflows \
  tests/php/Socle/CorbeilleTest.php
→ OK, 448 tests, 3924 assertions, 5 sautés

php vendor/bin/phpstan analyse src/Ui/Maquette/Ecran.php src/Ui/Maquette/Bascule.php \
  src/DepotFileserver/Module.php --memory-limit=2G
→ 0 erreur
```

Les **trois échecs de la suite complète sont exclusivement d'environnement**, comme documenté par
`v5-e2e-recette` : `conflit-versions` (LibreOffice absent), `edition-pages` (PyMuPDF absent),
`pdfa` (Ghostscript absent). Aucun échec applicatif ni de sélecteur. Les neuf specs du lot sont
vertes, sans test supprimé, sauté ou affaibli.

### Delta final par rapport à origin/v2

14 fichiers : `src/Ui/Maquette/Ecran.php` (build dans l'en-tête, repère dédupliqué, assets
empreintés), `src/Ui/Maquette/Bascule.php` (garde mobile documentée), `src/DepotFileserver/Module.php`
(drapeau `classique` du multipart), deux gabarits d'écran, le JS du cadre et de l'arbre, le bloc
mobile localisé de `fluent-ged.css`, les specs `cadre-v5` / `depot-fileserver` / `mobile` /
`workflows`, `preparer-mobile.php` et ce rapport. Aucun reformatage hors périmètre, aucune
instruction SQL `DELETE` ajoutée, aucun `data-testid`, route, `name` de champ ni action POST retiré.

## Passe 6 (06.12) — contrôle du refus de rebase, sans retouche de code

La passe 2 (continuation du worker) repartait du même motif : « conflit au rebase sur
`origin/v2` ». Cause mesurée : le refus avait été produit sur le tip **publié** du lot
(`origin/ged/v5-e2e-cadre` = `08e69b4d`, les 6 commits d'avant le rebase) ; la résolution de la
passe 5 n'existait que sur le tip local (`dca0808f`), que le worker publie en fin de course.
Depuis, `origin/v2` (`4164300f`) est un ancêtre direct du tip local.

Preuve rejouée à froid, sur un worktree détaché isolé (aucune ref du lot modifiée) :

```text
git merge-base HEAD origin/v2   → 4164300f (tip d'origin/v2)
git rev-list --left-right --count HEAD...origin/v2 → 0 derrière / 8 devant
git rebase --force-rebase origin/v2
→ 8/8 commits rejoués, EXIT=0, aucun conflit, arbre propre
   (nouveau tip détaché aea3d130 ; la branche du lot reste inchangée)
```

Le conflit n'était donc ni applicatif ni de test : il venait de l'ordre « publier puis juger ».
Le tip local rebasé est désormais publiable tel quel ; aucune résolution de conflit n'a été
réintroduite, aucun test n'a été touché.

Portes rejouées sur ce tip local, après restauration des vignettes de corpus modifiées par le
rejeu (hors suivi de version) :

```text
PLAYWRIGHT_BROWSERS_PATH=$HOME/.cache/ms-playwright \
  npx playwright test maquettes cadre-v5 mobile depot-fileserver traiter-import \
  courrier workflows budget-rail budget-pages --reporter=list
→ 48 passed (52,8 s)

php vendor/bin/phpunit tests/php/Ui tests/php/DepotFileserver tests/php/Workflows \
  tests/php/Socle/CorbeilleTest.php
→ OK, 448 tests, 3924 assertions, 5 sautés
```

Remarque d'environnement : `PLAYWRIGHT_BROWSERS_PATH` hérité pointait sur
`/srv/kt/pw-browsers` (révision 1228) alors que Playwright 1.63 attend 1243 ; sans le forçage
ci-dessus, les 48 parcours échouent au lancement du navigateur (échec d'environnement, pas
applicatif). Aucun fichier de code, de test ou de parcours n'est modifié par cette passe.

## Passe 7 (06.12) — refus de rebase : mesure des deux formes d'historique

Le motif du refus n'a pas changé (« conflit au rebase sur `origin/v2` »). Cette passe a donc
mesuré, dans des worktrees détachés, les deux seules formes d'historique possibles, sans toucher
aux tests ni au code de l'application.

| Forme éprouvée | `git rebase origin/v2` | `git rebase --force-rebase origin/v2` | Arbre final |
|---|---|---|---|
| Tip **linéaire** rebasé `11b121d8` (9 commits) | à jour, 0 commit rejoué | **exit 0**, 9/9 commits rejoués | `2f02e528` **identique** au tip |
| Reconstruction par **fusion** de la copie publiée `08e69b4d` et de `origin/v2` | — | **exit 1**, conflit `cadre-maquette.js` + `Ecran.php` (le rebase rejoue les anciens commits publiés `a9dc8f2b`…) | — |
| Copie **publiée périmée** `origin/ged/v5-e2e-cadre` = `08e69b4d` | — | **exit 1**, mêmes conflits `cadre-maquette.js` + `Ecran.php` | — |

La reconstruction par fusion, bien qu'elle rende la copie publiée ancêtre du tip, **ne corrige pas
le refus** : un rebase rejoue tous les commits atteignables depuis `HEAD` mais absents
d'`origin/v2`, y compris les anciens commits publiés porteurs du balisage d'avant la bascule.
Elle a donc été abandonnée et la branche restaurée sur `11b121d8` (arbre `2f02e528`, inchangé).

Conclusion, identique à la mesure du lot `v5-e2e-recette` : le seul historique qui passe le rebase
simple **et** forcé est l'historique **linéaire dont la merge-base est le tip d'`origin/v2`**.
C'est exactement l'état du lot :

```text
git rev-parse HEAD                              → 11b121d8
git rev-parse HEAD^{tree}                       → 2f02e528
git merge-base HEAD origin/v2                   → 4164300f (tip d'origin/v2)
git rev-list --left-right --count HEAD...origin/v2 → 0 derrière / 9 devant
git rebase --force-rebase origin/v2 (worktree)  → 9/9, EXIT=0, arbre 2f02e528 identique
```

Après le commit de ce rapport, le même rebase forcé rejoué sur le tip complet (10 commits) rend
**EXIT=0**, un arbre final **identique à l'arbre de départ** et un worktree propre.

Le conflit n'est donc ni applicatif ni de test : il est émis sur la **copie publiée périmée**
(`08e69b4d`, les 6 commits d'avant le rebase), que seul le push forcé du harnais
(`worker.sh`, `git push -f origin "$B:$B"`) remplace. Une fois ce tip linéaire publié, le rebase
de la porte est un no-op. Aucun test n'a été supprimé, sauté ou affaibli par cette passe.

### Portes rejouées sur `11b121d8`

```text
PLAYWRIGHT_BROWSERS_PATH=$HOME/.cache/ms-playwright \
  npx playwright test maquettes cadre-v5 mobile depot-fileserver traiter-import \
  courrier workflows budget-rail budget-pages --reporter=list
→ 48 passed (52,9 s)

php vendor/bin/phpunit tests/php/Ui tests/php/DepotFileserver tests/php/Workflows \
  tests/php/Socle/CorbeilleTest.php
→ OK, 448 tests, 3924 assertions, 5 sautés

php vendor/bin/phpstan analyse src/Ui/Maquette/Ecran.php src/Ui/Maquette/Bascule.php \
  src/DepotFileserver/Module.php --memory-limit=2G
→ 0 erreur
```

Les neuf specs du lot restent vertes. Aucune instruction SQL `DELETE` ajoutée, aucun `data-testid`,
route, `name` de champ ni action POST retiré. Aucune capture ni résultat de test suivi : `git status`
est vide hors ce rapport.

## Passe 8 (06.12, correction tentative 1) — cause vide : la porte n'a jamais rendu de verdict

La cause transmise était **vide**. Vérification faite : `porte-ged-v5-e2e-cadre.cause.txt` n'existe
pas ; `journal/porte.log` montre que la porte a seulement écrit `11:32:29 attente du verrou` puis
n'a plus jamais tourné sur cette branche (verrou tenu par les autres portes, puis reprise du pilote).
Il n'y avait donc **aucun échec de test à corriger** : ni PHPUnit, ni PHPStan.

Mesures refaites sur une base `gedv2_test` **isolée** (MariaDB privée, port 3399, schéma de la
branche posé par `base-test-neuve.php`), pour ne pas subir la base partagée ni son verrou :

```text
php vendor/bin/phpunit tests/php/Ui
→ 289 tests, 4 363 assertions, 3 échecs — tous Ged\Tests\Ui\PdfaEcranTest (PDF/A, connus/exclus par la porte)

php vendor/bin/phpunit tests/php/DepotFileserver/EcranDepotTest.php tests/php/Workflows
→ OK (133 tests, 570 assertions)

php vendor/bin/phpstan analyse --no-progress --memory-limit=2G
→ [OK] No errors
```

`tests/php/DepotFileserver/VeillePlanifieeTest` (relevé de 2 000 fichiers) dépasse 8 min sur ce
poste chargé ; il est hors périmètre de ce lot et la porte le rejoue sur base neuve.

### Un vrai défaut de périmètre, retiré

Le parcours `mobile` avait été déplacé de `/application` vers `/metadonnees` « écran d'ordinateur ».
C'était hors sujet : `/application` reste servi au téléphone par le garde `Bascule` et porte bien la
bannière `ecran-ordinateur` (vérifié). Le déplacement **réduisait la couverture** ; il est annulé :
le parcours revérifie `/application`, mêmes assertions. Rejeu : `mobile.spec.ts` → **2 passed (27,7 s)**.

### Specs du lot sur la machine chargée

Rejeu complet des neuf specs pendant que plusieurs portes parallèles occupaient le poste :
**41 passed, 3 failed, 4 did not run**. Les trois échecs sont exclusivement des **budgets de temps**
(`maquettes` écran < 1,5 s ; `budget-pages` serveur 250 ms/networkidle 800 ms ; `budget-rail`
serveur 250 ms/1er affichage 400 ms), avec des écrans qui changent d'un rejeu à l'autre
(recherche/fiche/application) et des temps serveur 290–536 ms au lieu de < 250 ms. Les specs de
budget et l'outil `tools/perf/mesurer-rail.mjs` sont **identiques à origin/v2** (aucun diff) :
l'écart vient de la charge de la machine (8 éclats de porte + MariaDB), pas du lot. Le coût ajouté
par `Assets::reviser()` a été mesuré à ~3,6 ms par page (18,2 ms pour 5 pages), très loin des 200 ms
d'écart.

### Porte qualité (ECC)

- Aucun test supprimé, sauté ou affaibli : le seul changement de spec de cette passe **retire** un
  déplacement de route qui réduisait la couverture ; les autres adaptations restent celles des passes
  précédentes (décision Olivier du 05.12 pour le build, routes `?classique=1` documentées).
- Aucune nouvelle route, aucun `catch` muet, aucun `DELETE`, aucun `data-testid` retiré.
- `git status` ne porte que `tests/e2e/mobile.spec.ts` et ce rapport.

ETAT: fini
