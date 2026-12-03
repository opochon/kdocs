# Lot ui-listes — recomposition au modèle SharePoint / M-Files

Agent : DeepCode · Branche : `ged/ui-listes` · Date : 2026-12-03
Écrans : `/tableau-de-bord`, `/a-traiter`, `/bibliotheque`, `/recherche`, `/workflows`

## Mesure avant / après

Oracle : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans … --captures var/ui`.

Le vérificateur a mesuré **8 écarts** sur l'arbre courant (la mission en listait 5 ; trois R3
supplémentaires dépendent du jeu de données préparé) :

| Écran | Règle | Constat |
|---|---|---|
| `/tableau-de-bord` | R3 vide | `nav.carte` « Documents à classer / Traitements en échec » : 513 px vides sur 640 |
| `/a-traiter` | R3 vide | `bloc-file` : 414 px vides sur 622 |
| `/a-traiter` | R4 chevauchement | volet « Classement proposé » : déborde de 10 px en largeur |
| `/bibliotheque` | R1 champ-bouton | `action-creer-vue` sous `nom-nouvelle-vue` |
| `/bibliotheque` | R3 vide | volet « Vues et dossiers » : 414 px vides sur 726 |
| `/bibliotheque` | R3 vide | volet « Documents » : 570 px vides sur 726 |
| `/recherche` | R1 champ-bouton | `action-creer-vue-recherche` sous `nom-vue-recherche` |
| `/workflows` | R1 champ-bouton | `action-nouveau-circuit` sous `circuit-nom` |

Après recomposition : **0 écart sur les cinq écrans** (`var/ui/rapport-final.json`).
L'état vide d'`/a-traiter` est aussi mesuré à 0 (`var/ui/rapport-a-traiter-vide.json`).

## Passe 2 — vérification de clôture

Arbre propre au commit `cbe3a0e`, rejeu indépendant sans modification de code :

| Commande | Résultat |
|---|---|
| `php tests/e2e/preparer-ecrans.php` (base `gedv2_test`, corpus d'aperçu) | OK, document à classer et jeu d'écrans prêts |
| `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans … --captures var/ui` | **0 écart sur les cinq écrans** (aucun écart résiduel) |
| relecture des captures `var/ui/*.png` | tableau de bord en onglets pleine largeur, `/a-traiter` sans débordement, `input-group` visible dans les panneaux bibliothèque / recherche et dans `/workflows` |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Recherche tests/php/Workflows` | **223 tests, 1034 assertions** ; 2 échecs PDF/A tolérés (`PdfaEcranTest`), aucun autre échec |
| `npx playwright test tableau-de-bord a-traiter bibliotheque recherche workflows --project=parcours` | 9 verts ; 1 préparation `preparer-recherche.php` en échec transitoire (`SQLSTATE[23000]`, `id` NULL), 3 non joués |
| rejeu du préparateur puis `npx playwright test recherche --project=parcours` | **4/4 verts**, aucun échec d'écran |

Aucun écart résiduel : la passe 2 ne recompose aucun écran et ne touche à aucun gabarit ; elle ne
consigne que ces mesures.

## Passe 3 — contre-vérification du correcteur

Arbre propre, commit `380443b`, rejeu indépendant sans modifier une ligne de gabarit, de CSS ou de JS :

| Commande | Résultat |
|---|---|
| `php tests/e2e/preparer-ecrans.php` (`gedv2_test`, corpus d'aperçu) | OK (`a_classer` 214, `corbeille` 215, `archive` 216) |
| `node tools/ui/verifier-ecrans.mjs … --ecrans <les cinq> --captures var/ui` | **0 écart, cinq écrans en HTTP 200** (`var/ui/rapport-final.json` réécrit) |
| relecture des captures du rejeu | tableau de bord en onglets pleine largeur ; `/a-traiter` en trois colonnes sans débordement, champs du volet à 100 % ; bibliothèque en deux panneaux + volet de détails ; `/recherche` filtres alignés ; `/workflows` champ + bouton collés, un seul primaire |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Recherche tests/php/Workflows` | **223 tests, 1034 assertions** ; 2 échecs PDF/A tolérés (`PdfaEcranTest`), aucun autre échec |
| `npx playwright test tableau-de-bord a-traiter bibliotheque recherche workflows --project=parcours` | premier passage : 9 verts, `preparer-recherche.php` en échec transitoire (`Column 'id' cannot be null`), 3 non joués ; **rejeu immédiat : 13/13 verts**, aucun échec d'écran |

Notes de rejeu :

- Sous Git Bash, les chemins d'écran doivent être passés avec `MSYS_NO_PATHCONV=1` : sans cela, Git Bash
  transforme `/tableau-de-bord` en chemin Windows et le vérificateur enregistre une erreur de navigation.
- Défaut de l'outil à signaler (hors chemins de ce secteur, `tools/ui/` n'y figure pas) : une erreur de
  navigation est bien consignée dans `erreur`, mais la ligne `TOTAL` ne compte que les écarts, donc un écran
  non chargé peut afficher « 0 écart ». Correctif attendu de l'auteur du vérificateur : compter une erreur
  de navigation comme un écart bloquant (statut ≠ 200).
- La préparation de recherche reste sensible à l'état de `gedv2_test` quand elle suit un autre parcours
  (même symptôme qu'en passe 2) ; le rejeu seul est vert. Défaut du préparateur, pas des écrans du lot.

La passe 3 ne modifie aucun écran : elle ajoute ces mesures au rapport.

## Passe 4 — rejeu de clôture du correcteur

Arbre propre au commit `78ee07c` (branche `ged/ui-listes`), aucun gabarit, CSS ou JS modifié :

| Commande | Résultat |
|---|---|
| `php tests/e2e/preparer-ecrans.php` (`gedv2_test`, corpus d'aperçu) | OK (`a_classer` 219, `corbeille` 220, `archive` 221, vue 1) |
| `node tools/ui/verifier-ecrans.mjs … --ecrans <les cinq> --captures var/ui` | **0 écart, cinq écrans en HTTP 200** (`TOTAL 0`) |
| relecture des captures du rejeu | tableau de bord en onglets pleine largeur ; `/a-traiter` en trois colonnes sans débordement, champs du volet à 100 % ; bibliothèque en deux panneaux + volet de détails ; `/recherche` filtres et résultats alignés ; `/workflows` champ + bouton collés, un seul primaire |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Recherche tests/php/Workflows` | **223 tests, 1034 assertions** ; 2 échecs PDF/A tolérés (`PdfaEcranTest`), aucun autre échec |
| `npx playwright test tableau-de-bord a-traiter bibliotheque recherche workflows --project=parcours` | **9 verts**, `preparer-recherche.php` en échec transitoire (`Column 'id' cannot be null`, même symptôme qu'en passes 2 et 3), 1 non joué, 3 non lancés |
| rejeu `npx playwright test recherche --project=parcours` | **4/4 verts** |
| contrôle des identifiants | `tb-raccourci-*` (4), `nom-nouvelle-vue`, `action-creer-vue`, `nom-vue-recherche`, `action-creer-vue-recherche`, `action-nouveau-circuit` tous présents |

La passe 4 ne modifie aucun écran : elle consigne ce rejeu indépendant. Le défaut du préparateur de recherche
reste hors périmètre (état partagé de `gedv2_test` : un document déposé sans `id` dans son `.meta.json` fait
échouer l'`UPDATE documents SET id = …`), et le rejeu isolé du parcours est vert.

## Passe 5 — refus de la porte d'acceptation et correction de la cause

La porte a refusé le lot sur **quatre classes PHPUnit en échec**, confirmées seules sur une base neuve :
`Ingestion\EditeurPdfTest`, `Ingestion\EditionPiecesTest`, `Parite\ModeleCourrierTest`,
`Securite\DeplacementDroitsTest`. Les cinq écarts d'écran de la mission sont, sur l'arbre courant, **déjà à 0**
(voir le rejeu ci-dessous) ; les gabarits, le CSS et le JS n'ont pas été retouchés par cette passe.

### Causes réelles (reproduites)

1. **`CMD4_PYTHON` vide.** Sans `.env` local (ou avec un `.env.example` recopié tel quel, où la clé vaut
   `CMD4_PYTHON=`), `Config::get('CMD4_PYTHON')` rendait la chaîne vide ; les trois helpers PDF passaient
   cette chaîne vide à `proc_open`, qui levait
   `ValueError: First element must contain a non-empty program name` dans le `setUp` de 7 tests.
   La production, elle, a un repli documenté (`EditeurPdf::depuisConfig` → `python`) que les oracles
   n'appliquaient pas.
2. **Table `recherche_textes` absente sur une base neuve.** `ModeleCourrierTest` n'installait que les
   schémas Socle et Ingestion, puis `nettoyerDocuments()` supprimait des lignes de `recherche_textes` et
   le premier `DepotFichiers::deposer` tentait d'y indexer : `SQLSTATE[42S02] Table 'gedv2_test.recherche_textes'
   doesn't exist`. Le test ne passait que sur une base déjà peuplée par une autre suite.

### Corrections (aucun test affaibli)

- `src/Config.php` : une clé présente mais **vide** vaut une clé absente et rend le défaut de l'appelant.
  Oracle ajouté : `tests/php/ConfigTest.php` (2 tests, 4 assertions), qui couvre aussi la priorité de
  l'environnement du processus.
- `tests/php/Ingestion/EditeurPdfTest.php`, `EditionPiecesTest.php`,
  `tests/php/Securite/DeplacementDroitsTest.php` : les helpers PDF lisent
  `get('CMD4_PYTHON', 'python')`, exactement le repli de la production. Quand `CMD4_PYTHON` est configuré,
  c'est toujours ce Python-là qui est exercé ; aucun contrôle n'est retiré.
- `tests/php/Parite/ModeleCourrierTest.php` : `Recherche\Schema::installer()` est appelé au `setUp`, avant
  le premier dépôt. Le test vérifie désormais l'indexation réelle au lieu de la perdre silencieusement.

### Rejeux

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/ConfigTest.php` | **2 tests, 4 assertions, OK** |
| `php vendor/bin/phpunit <les quatre classes refusées>` | **16 tests, 212 assertions, OK** (rouge avant correction : 8 erreurs) |
| `php vendor/bin/phpunit tests/php/Ui tests/php/EcransTest.php <les quatre classes>` | **100 tests, 595 assertions** ; 2 échecs PDF/A tolérés (`PdfaEcranTest`), aucun autre |
| `php vendor/bin/phpunit tests/php/Recherche tests/php/Workflows` | **157 tests, 709 assertions, OK** |
| `php vendor/bin/phpunit --no-coverage` (suite entière) | **1 302 tests, 19 565 assertions** ; 16 échecs, tous tolérés ou d'environnement : 12 PDF/A connus (`CopieArchivage`, `PilotePdfA`, `RelancePdfA`, `TachePdfA`), 2 `PdfaEcranTest`, 2 `SchemaMigrationsTest` (collation MariaDB locale `utf8mb4_uca1400_ai_ci` au lieu de `utf8mb4_unicode_ci`, déjà consignés en passe 1). **Aucun des quatre échecs refusés ne subsiste.** |
| `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /tableau-de-bord,/a-traiter,/bibliotheque,/recherche,/workflows --captures var/ui --sortie var/ui/rapport-final.json` | **0 écart, cinq écrans en HTTP 200** (`TOTAL 0`) |
| relecture des captures du rejeu | tableau de bord en onglets pleine largeur ; `/a-traiter` en trois colonnes sans débordement, champs du volet à 100 % ; bibliothèque en panneaux + volet de détails ; `/recherche` filtres et résultats alignés ; `/workflows` champ + bouton collés, un seul primaire |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur**, baseline inchangée |

Le corpus synthétique du préparateur a été retiré après mesure (`nettoyer-ecrans.php`, 3 documents) ;
l'arbre est propre.

## Passe 6 — continuation (passe 2 du correcteur) : refus rejoué, cause refermée

Le refus fourni à cette passe est **le même** que celui de la passe 5 (mêmes quatre classes, même chemin de
détail `C:\ged-local\run\porte-ged-ui-listes.phpunit.txt`, absent de ce poste). Aucun écran n'est rouvert :
les cinq écarts de la mission restent à 0. La passe rejoue la cause sur base neuve, dans les environnements
possibles, puis referme le dernier échec silencieux d'indexation.

### Reproduction sur base neuve (`gedv2_test` supprimée avant chaque essai)

| Environnement | Commande | Résultat |
|---|---|---|
| aucun `.env` | `<les quatre classes>` | **16 tests, 212 assertions, OK** |
| `.env.example` recopié (`CMD4_PYTHON=`) | `<les quatre classes>` | **16 tests, 212 assertions, OK**, 0 `SQLSTATE` |
| sans `.env`, classes seules | chacune des quatre | OK (5, 1, 1 et 9 tests) |

### Dernier échec silencieux refermé

`EditionPiecesTest` et `DeplacementDroitsTest` déposent des pièces, donc `DepotFichiers` indexe leur texte.
Leur `setUp` n'installait pas le schéma Recherche : sur une base neuve, chaque dépôt journalisait
`SQLSTATE[42S02] … recherche_textes doesn't exist` sans faire échouer l'assertion. Les deux `setUp`
appellent désormais `Recherche\Schema::installer()` **après** `setUpCorpus()` (qui droppe la table),
comme `ModeleCourrierTest` en passe 5. Rejeu sur base neuve : **10 tests, 101 assertions, OK, 0 `SQLSTATE`**.

### Rejeux de clôture

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit <les quatre classes>` (base neuve, `.env.example`) | **16 tests, 212 assertions, OK, 0 `SQLSTATE`** |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Recherche tests/php/Workflows <les quatre classes>` | **239 tests, 1 246 assertions** ; 2 échecs PDF/A tolérés (`PdfaEcranTest`), aucun autre |
| `php vendor/bin/phpunit --no-coverage` (suite entière, après durcissement) | **1 302 tests, 19 617 assertions** ; 14 échecs **tous tolérés** (12 PDF/A `CopieArchivage`/`PilotePdfA`/`RelancePdfA`/`TachePdfA`, 2 `PdfaEcranTest`), 4 avertissements PDF/A connus, 2 ignorés. **Aucun des quatre échecs refusés ne subsiste.** |
| `php tests/e2e/preparer-ecrans.php` puis serveur 8871 | OK (`a_classer` 30, `corbeille` 31, `archive` 32, vue 1) |
| `node tools/ui/verifier-ecrans.mjs … --ecrans /tableau-de-bord,/a-traiter,/bibliotheque,/recherche,/workflows --captures var/ui --sortie var/ui/rapport-passe6.json` | **0 écart, cinq écrans en HTTP 200** (`TOTAL 0`) |
| relecture des captures `var/ui/*.png` | tableau de bord en onglets pleine largeur ; `/a-traiter` en trois colonnes sans débordement, champs à 100 % ; bibliothèque en deux panneaux + volet de détails ; `/recherche` filtres alignés ; `/workflows` champ + bouton collés, un seul primaire |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur**, baseline inchangée |

Le corpus synthétique a été retiré après mesure (`nettoyer-ecrans.php`, 3 documents) ; l'arbre est propre.
Aucun `data-testid`, route, `name` de champ ou action POST n'a changé ; aucun test n'a été affaibli
(les deux `setUp` ajoutent une installation de schéma, ils ne retirent aucune assertion).

## Ce qui a changé, écran par écran

### `/tableau-de-bord`
- Suppression de la carte-menu de gauche, vide à 80 %.
- Navigation secondaire en onglets d'ancres (`ul.nav.nav-tabs`) sous la barre de commandes ;
  les quatre `data-testid` `tb-raccourci-*` sont conservés.
- Les sections prennent toute la largeur (`d-grid gap-3`) ; le seul style en ligne de la grille est retiré.
- `templates/ecrans/tableau-de-bord.twig`.

### `/a-traiter`
- Grille `290px minmax(0,1fr) minmax(0,1fr)` : plus de colonne à largeur intrinsèque qui déborde.
- Champs du volet « Classement proposé » à 100 % de leur colonne (`min-width:0`), pied de validation compris.
- La file devient une carte à la hauteur de son contenu (`align-self:start`, `max-height:100%`) ;
  `align-content:start` évite l'étirement de la ligne quand la file est vide.
- **Aucune modification** de la logique de validation, des raccourcis ou des gestes.
- `public/assets/css/ged.css`.

### `/bibliotheque`
- Le volet « Enregistrer cette vue » passe en `input-group flex-nowrap` (libellé au-dessus, champ + bouton collés).
- Le panneau ouvert depuis la barre d'actions est borné par `min(340px, 100%)` et 560 px.
- La navigation « Vues et dossiers » et la liste sont des **panneaux** (`panneau-biblio`), plus des cartes :
  le volet de détails reste la seule carte à droite, comme dans SharePoint.
- Les points de rupture 1180 px et 760 px continuent de masquer/réafficher la navigation et de
  rendre les panneaux défilants sur téléphone.
- `templates/ecrans/bibliotheque.twig`, `public/assets/css/ged.css`.

### `/recherche`
- Le formulaire « Enregistrer comme vue » passe en `input-group flex-nowrap` : libellé au-dessus,
  champ et bouton sur la même ligne ; panneau borné à 560 px.
- `templates/ecrans/recherche.twig` (+ règle de panneau partagée dans `ged.css`).

### `/workflows`
- Le formulaire « Nouveau circuit » passe en `input-group` : champ et bouton collés.
- Un seul bouton primaire dans la barre : « Nouveau circuit » ; les boutons d'installation de gabarit
  redeviennent sobres (`btn-outline-secondary`).
- Aucun `data-testid`, `name` de champ, ni action POST modifié.
- `templates/ecrans/workflows.twig`.

## Tests lancés

| Commande | Résultat |
|---|---|
| `node tools/ui/verifier-ecrans.mjs … --ecrans /tableau-de-bord,/a-traiter,/bibliotheque,/recherche,/workflows` | **0 écart** (8 avant) |
| même vérificateur sur `/a-traiter` avec file vide | **0 écart** |
| même vérificateur sur les cinq écrans, fonds vide puis fonds préparé | **0 écart** dans les deux états |
| panneaux « créer une vue » ouverts à 360 px | aucun débordement horizontal (`scrollWidth = 360`) |
| `php vendor/bin/phpunit tests/php/Ui` | 66 tests, 325 assertions ; **2 échecs PDF/A tolérés** (`PdfaEcranTest`) |
| `php vendor/bin/phpunit tests/php/Workflows` | **127 tests, 543 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Socle` | 276 tests, 1175 assertions ; **2 échecs pré-existants hors lot** (`SchemaMigrationsTest` : collation MariaDB `utf8mb4_uca1400_ai_ci` au lieu de `utf8mb4_unicode_ci`) |
| `npx playwright test tableau-de-bord a-traiter bibliotheque --project=parcours` | **6/6 verts** |
| `npx playwright test recherche --project=parcours` | **4/4 verts** |
| `npx playwright test workflows --project=parcours` | **2/2 verts** après attribution du rôle RBAC `administrateur` au compte de préparation (voir ci-dessous) |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **OK, 0 erreur** |

### État de test hors lot rencontré
- `preparer-workflows.php` crée le compte réel avec `comptes.role = 'admin'`, mais le moteur RBAC
  attend le rôle `administrateur` (`MigrationDroits::ROLE_ADMIN`) pour les permissions d'écran.
  Sans affectation RBAC préalable, `GET /workflows` répond « permission insuffisante » : l'échec
  Playwright vient de l'état de `gedv2_test`, pas du gabarit. Après `Droits::affecterRole('administrateur', 2)`,
  les 2 parcours workflows passent.
- `preparer-recherche.php` a échoué une fois sur un état transitoire de `gedv2_test`
  (`Column 'id' cannot be null`) ; relancé seul, il passe et les 4 parcours recherche sont verts.
- Ces deux points sont hors périmètre ui-listes et n'ont pas été corrigés ici.

## Porte qualité (ECC)

- Analyse statique : PHPStan niveau 6, **0 erreur**, baseline inchangée.
- Revue du diff : uniquement Twig et CSS ; aucun PHP, aucune requête SQL, aucun `catch`.
  L'échappement Twig automatique est conservé ; aucune couleur ni style en ligne ajouté
  (un style en ligne retiré sur le tableau de bord).
- Aucun `data-testid`, route, `name` de champ ou action POST supprimé/renommé ; aucun test affaibli.
- Revue `php-reviewer` / `security-reviewer` / `silent-failure-hunter` : aucun constat critique ou élevé
  (pas de code exécutable ajouté ; les seuls changements de comportement sont des règles de mise en page).
- Passe 2 : aucune ligne de code, de gabarit ou de CSS modifiée ; seules les mesures ci-dessus sont ajoutées
  au rapport. Aucun `data-testid`, route, `name` ou action POST n'a changé depuis `cbe3a0e`.
- Passe 3 : aucun écran, gabarit, CSS ou JS modifié ; le vérificateur et les tests sont rejoués, les
  mesures et le défaut d'outil constaté (erreur de navigation non comptée dans `TOTAL`) sont consignés.
  Aucun `data-testid`, route, `name` ou action POST n'a changé depuis `cbe3a0e`.
- Passe 4 : aucun écran, gabarit, CSS ou JS modifié ; vérificateur à 0 écart, tests PHP et parcours
  rejoués. Contrôle explicite des `data-testid` du lot : tous présents, aucune route, `name` de champ
  ni action POST supprimé ou renommé.
- Passe 5 : correction de la cause du refus de porte, hors écrans (`src/Config.php` et quatre fichiers
  d'oracle). Aucun test affaibli : les helpers PDF gardent le Python configuré quand il existe, le repli
  `python` est celui de la production, et `ModeleCourrierTest` installe en plus le schéma Recherche
  avant de vérifier l'indexation. Revue `php-reviewer` / `security-reviewer` /
  `silent-failure-hunter` : aucune donnée réelle, aucune suppression, aucun `catch` ajouté, aucun
  affaiblissement d'assertion ; `src/Config.php` ne lit que le fichier local et l'environnement.
- Passe 6 : ajout de `Recherche\Schema::installer()` dans deux `setUp` d'oracle (aucune assertion retirée),
  puis rejeu complet. Vérificateur à **0 écart**, PHPStan à **0 erreur**, suite entière à 14 échecs tous
  tolérés (PDF/A). Revue `silent-failure-hunter` : les deux dépôts qui journalisaient une indexation
  impossible sur base neuve n'émettent plus aucun `SQLSTATE` ; aucun `catch`, aucune donnée réelle,
  aucune suppression, aucun `data-testid`/route/`name`/action POST modifié.

## Commits

1. `ui: tableau de bord au modèle SharePoint (R1..R6 à 0) (OPO)`
2. `ui: à traiter au modèle SharePoint (R1..R6 à 0) (OPO)`
3. `ui: bibliothèque au modèle SharePoint (R1..R6 à 0) (OPO)`
4. `ui: recherche au modèle SharePoint (R1..R6 à 0) (OPO)`
5. `ui: workflows au modèle SharePoint (R1..R6 à 0) (OPO)`
6. `ui: à traiter, état vide à la hauteur de son contenu (R3 à 0) (OPO)`
7. `ui: rapport du lot ui-listes (OPO)`
8. `ui: panneaux d'actions bornés aux petits écrans (OPO)`
9. `ui: vérification de clôture du lot ui-listes (OPO)`
10. `ui: contre-vérification du lot ui-listes (OPO)`
11. `ui: rapport ui-listes, rejeu de clôture du correcteur (OPO)`
12. `config: une cle .env vide rend le defaut de l'appelant (OPO)` (`a99ce3b`)
13. `tests: oracles PDF et parite robustes sans .env ni table preexistante (OPO)` (`fe81ce0`)
14. `ui: rapport ui-listes, correction de la porte d'acceptation (OPO)`
15. `tests: edition et deplacement restaurent le schema Recherche (OPO)` (`adc004c`)
16. `ui: rapport ui-listes, passe 2 de continuation (OPO)`

Aucun `git push` effectué.

ETAT: fini
