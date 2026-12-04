# Lot v2-listes — composition SharePoint fine des écrans de listes

Agent : DeepCode · Branche : `ged/v2-listes` · Date : 2026-12-04
Écrans : `/bibliotheque`, `/recherche`, `/a-traiter`, `/workflows`

## Mesure avant / après

Oracle : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans … --captures var/ui`.

| Mesure | Avant | Après |
|---|---|---|
| `/bibliotheque` | 0 écart, HTTP 200 | **0 écart, HTTP 200** |
| `/recherche` | 0 écart, HTTP 200 | **0 écart, HTTP 200** |
| `/a-traiter` | 0 écart, HTTP 200 | **0 écart, HTTP 200** |
| `/workflows` (vide) | 0 écart, HTTP 200 | **0 écart, HTTP 200** |
| `/workflows` (1 circuit, 2 règles) | non mesuré | **0 écart, HTTP 200** (`var/ui/rapport-workflows-peuple.json`) |

Rapports : `var/ui/base-v2-listes.json` (avant), `var/ui/rapport-final-v2-listes.json` et
`var/ui/rapport-workflows-peuple.json` (après). Les quatre écrans gardent `TOTAL 0` : la vague 2 ne
dégrade aucune des règles R1..R6 déjà tenues.

## Ce qui a changé, écran par écran

### `/bibliotheque` — grammaire SharePoint

- **Barre de commandes en tête** (`data-testid="barre-commandes"`) sous le titre : un seul bouton
  primaire (`Déposer`), filtres, « Enregistrer cette vue », menu « Colonnes ».
- **Actions sur la sélection** : la barre `selection-actions` n'apparaît qu'avec une case cochée et
  propose Ouvrir, Télécharger, Partager, Historique des versions, Déplacer. Les liens visent le
  premier document sélectionné (module `liste-volet-listes.js`, aucun POST nouveau).
- **Colonne de sélection** conservée (`coche-doc-*`, `coche-tout-page-entete`) et **menu « … » par
  ligne** (`menu-ligne-<id>`) avec les cinq actions demandées (`ligne-<id>-ouvrir`, `-telecharger`,
  `-partager`, `-historique`, `-deplacer`). Aucune saisie ni pile de boutons dans les lignes.
- **Volet de détails à droite** (`data-testid="volet-details"`) : aperçu borné en miniature
  (`.apercu-miniature`), propriétés (Type, Émetteur, Date, Dossier, Fichier) et ouverture de la fiche.
  Un clic sur la ligne ouvre le document (`?doc=<id>`), le titre reste le lien principal.
- **Choix des colonnes** : menu « Colonnes » (`action-colonnes`, `colonne-*`, `colonnes-tout-afficher`),
  mémorisé par UTILISATEUR dans `localStorage` (clé `ged-colonnes:<compte>:<écran>`, `try/catch`).
  La colonne Dossier est masquée par défaut, activable ; son `<col>`, son `<th>` et ses `<td>` suivent
  le même état.
- Aucun style en ligne ajouté ; les anciens styles en ligne de l'écran (summary, largeurs de colonnes,
  indentation de l'arbre, marge du bouton Ouvrir) sont remplacés par des classes.

### `/recherche` — saisie en tête, facettes, résultats SharePoint

- **Zone de saisie en tête** (`recherche-champ`, `action-rechercher`) dans un `input-group` : champ et
  bouton collés (R1), filtres courants conservés en champs cachés.
- **Facettes repliées dans un volet « Filtrer »** à gauche (`data-testid="filtres"`), formulaire GET
  inchangé (`filtre-*`, `action-filtrer`, `formulaire-filtres`). Le `details` se replie au téléphone
  comme avant ; en mode « documents semblables », le volet n'est pas rendu (contrat existant).
- **Résultats** : extrait surligné (`<mark>`) et **chemin du dossier** (`recherche-chemin-<id>`,
  alimenté en une requête bornée aux identifiants affichés). Chaque résultat porte une case de
  sélection (`coche-resultat-<id>`) et un **menu « … »** (`menu-resultat-<id>`) avec Ouvrir,
  Télécharger, Partager, Historique des versions, Déplacer.
- **Volet de détails** à droite (`data-volet-details`) : titre, type, émetteur, date, montant, dossier,
  fichier et liens, remplis au clic sans rechargement.
- **Menu « Colonnes »** (Type, Émetteur, Date, Montant, Dossier), même mémorisation par utilisateur.
- Les grandes cartes d'aide et les messages (`recherche-aide`, `recherche-semblables`,
  `semblables-introuvable`, `recherche-erreur`) restent, sans style en ligne.

### `/a-traiter` — boîte de réception

- Composition conservée : file compacte à gauche, aperçu et classement proposé à droite
  (`.volets.traiter` en trois colonnes `290px minmax(0,1fr) minmax(0,1fr)`).
- Ligne de file resserrée sur **deux lignes** (titre, puis émetteur · source · type · confiance) au
  lieu de trois, sans toucher aux `data-testid`, aux formulaires, ni aux gestes.
- **Logique de validation et raccourcis inchangés** : Entrée valide, `→` passe au suivant, « Valider »
  et « Passer » portent toujours `Entrée`/`→` ; `ged.js` n'est pas modifié pour cet écran.

### `/workflows` — liste au centre, création à droite

- Barre de commandes (`barre-commandes`) : catalogue, administration, installation des gabarits et un
  seul primaire « Nouveau circuit » (`action-ouvrir-creation`) qui amène au volet de création.
- **Liste des circuits en tableau** (`liste-circuits`) : nom (lien `editer-circuit-<id>`), gabarit,
  **badge d'état** (`etat-circuit-<id>` : actif / en veille), nombre de transitions, **menu « … »**
  (`menu-circuit-<id>`) avec Ouvrir l'éditeur, Voir les transitions, Administration.
- Le détail (diagramme réel `diagramme-circuit-<id>`, transitions, règles rattachées) est dépliable
  sous la ligne ; les `data-testid` `diagramme-transition-*` et `transitions-texte-*` restent rendus
  selon la même règle (schéma s'il existe, texte sinon).
- **Création dans un volet à droite** (`volet-creation-circuit`, `formulaire-nouveau-circuit`,
  `circuit-nom`, `action-nouveau-circuit`) : champ et bouton collés dans un `input-group` (R1).
  Les règles et le journal restent dans la colonne principale.

## Infrastructure partagée du lot

- `public/assets/js/ui/liste-volet-listes.js` : module unique (colonnes mémorisées, sélection,
  volet de détails, ouverture d'un onglet de fiche depuis `#p-2`/`#p-6`). Aucun autre lot ne le
  possède ; `liste-volet.js` absent d'`origin/v2` n'a pas été créé (conflit évité).
- `templates/layout.twig` : chargement unique du module et identité du lecteur
  (`data-utilisateur="{{ compte_courant() }}"`), pour une clé de colonnes propre au compte.
- `src/Ui/Vue.php` : fonction Twig `compte_courant()`.
- `src/Ui/Ecrans.php` : chemins des résultats de recherche en une requête bornée ; une base
  indisponible est **tracée** (`error_log`) et laisse le champ vide, jamais un 500.
- `public/assets/css/ged.css` : `.resultat` en grille `sélection | contenu | menu` (R2), sans changer
  l'allure compacte (`padding: 8px 12px`).
- `public/assets/css/fluent-ged.css` : composition des listes (barre de commandes, colonnes, volets,
  recherche, workflows), jetons Fluent uniquement, aucun style en ligne ni couleur nouvelle.

## Oracle (TDD)

`tests/e2e/listes-v2.spec.ts` écrit **rouge** avant le code (`barre-commandes` introuvable), puis
**vert 4/4** :

1. bibliothèque : barre de commandes, menu de ligne (5 actions), colonne Dossier masquée par défaut,
   affichage + persistance après rechargement, volet de détails au clic ;
2. recherche : saisie en tête, volet Filtrer, chemin du dossier, menu de ligne et volet de détails ;
3. à traiter : trois colonnes, file, formulaire et gestes clavier toujours offerts ;
4. workflows : volet de création à droite, circuit réel installé, badge d'état et menu de ligne.

L'oracle prépare **une seule fois** ses pièces synthétiques et les retire en `afterAll` : il évite
ainsi le défaut partagé connu de `preparer-recherche.php` (pièces E2E sans `id` dans leur `.meta.json`).
Aucun test existant n'a été affaibli : les `data-testid`, routes, `name` de champ et actions POST des
quatre écrans ont été comparés avant/après (aucun perdu), et les assertions de comportement restent
celles des oracles de secteur.

## Tests lancés

| Commande | Résultat |
|---|---|
| `node tools/ui/verifier-ecrans.mjs … --ecrans /bibliotheque,/recherche,/a-traiter,/workflows` (avant) | **0 écart**, 4 écrans en HTTP 200 |
| même vérificateur (après) | **0 écart**, 4 écrans en HTTP 200 |
| même vérificateur sur `/workflows` avec 1 circuit et 2 règles | **0 écart**, HTTP 200 |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Recherche tests/php/Workflows` | **225 tests, 1 048 assertions, OK** |
| `npx playwright test tests/e2e/listes-v2.spec.ts --project=parcours` | **4/4 verts** |
| `npx playwright test tests/e2e/bibliotheque.spec.ts tests/e2e/a-traiter.spec.ts tests/e2e/recherche.spec.ts tests/e2e/workflows.spec.ts --project=parcours` | **11/11 verts** (2 + 3 + 4 + 2) |
| `npx playwright test tests/e2e/maquettes.spec.ts --project=parcours` | 11 verts / 1 rouge **hors lot** : l'adresse inconnue rend 404 (attendu 403 par ce spec), alors que `RecetteRc1Test` exige 404 ; contrat contradictoire pré-existant, non touché |
| `npx playwright test tests/e2e/mobile.spec.ts --project=parcours` | rouge **d'environnement hors lot** : le compte `recette-mobile@` est créé sans affectation RBAC ; `POST /connexion` répond « table `yii_rbac_assignment` absente » avant `tools/mettre-a-niveau.php`. Après migration, la connexion passe. Les cibles < 44 px mesurées à la main (thème, zoom, filtres) sont **pré-existantes** (la règle `.btn { min-height: 44px }` de `ged.css` est écrasée par le `.btn { min-height: 32px }` de `fluent-ged.css` chargé après) ; les nouveaux menus « … » de ce lot sont à 44 px |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur**, baseline vide inchangée |

Note d'environnement : `php tools/mettre-a-niveau.php gedv2_test` a été exécuté une fois pour poser
les 2 migrations RBAC en attente sur la base de test (11 adoptees, 8 rôles, 29 permissions,
0 divergence). Aucun fichier de ce lot n'est concerné.

## Passe 2 — vérification et miniature de recherche (04-12-2026)

Re-entrée sur le lot, sans refaire l'acquis : les quatre écrans étaient déjà commités et mesurés à 0.
La passe 2 rejoue l'oracle et ferme le seul écart de grammaire restant.

- **Mesure rejouée** : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871
  --ecrans /bibliotheque,/recherche,/a-traiter,/workflows --captures var/ui` rend **0 écart** et
  quatre écrans en HTTP 200 (`var/ui/rapport-passe2.json`). Les captures ont été relues : barre de
  commandes en tête, table et volet à droite, file de boîte de réception et volet de création sont
  conformes.
- **Écart fermé** : le volet de détails de `/recherche` montrait les propriétés mais pas l'**aperçu
  miniature** demandé. Ajout d'une image déclarative (`details-recherche-miniature`) alimentée par
  la route existante `/documents/{id}/miniature` ; sans vignette fabriquée, l'image se retire
  d'elle-même (aucune image brisée, les propriétés restent seules). Aucun `data-testid` retiré, aucune
  route ni action POST ajoutée.
- **Oracle** : assertion E2E ajoutée d'abord, vue **rouge** (`details-recherche-miniature` absent),
  puis **verte** après le code ; `listes-v2.spec.ts` reste **4/4**.
- **Tests rejoués** : `phpunit tests/php/Ui tests/php/Recherche tests/php/Workflows` **225 tests,
  1 048 assertions, OK** ; PHPStan niveau 6 **0 erreur** ; vérificateur **0 écart** après le correctif.

## Passe 3 — re-vérification, aucun écart restant (04-12-2026)

Re-entrée sur le lot : le périmètre de la mission est intégralement couvert par les commits de la
vague 2 et de la passe 2. Il ne restait aucun élément à recomposer ; la passe 3 **rejoue les preuves**
sans modifier le code.

- **Mesure** : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871
  --ecrans /bibliotheque,/recherche,/a-traiter,/workflows --captures var/ui --sortie
  var/ui/rapport-passe3.json` rend **0 écart** et quatre écrans en **HTTP 200** (`TOTAL 0`).
  Les captures `var/ui/{bibliotheque,recherche,a_traiter,workflows}.png` ont été relues : barre de
  commandes et tableau avec menu « … » à la bibliothèque, saisie en tête + volet Filtrer + résultats
  avec chemin à la recherche, trois colonnes de boîte de réception à traiter, liste de circuits et
  volet de création aux workflows. Aucune carte vide, aucun chevauchement, aucun bouton perdu.
- **Recoupement de la cible** : les cinq actions de ligne, la colonne de sélection, le volet de
  détails (miniature + propriétés), le menu « Colonnes » mémorisé par compte (`localStorage`,
  `try/catch`), les facettes repliées, le menu de ligne des circuits et la création à droite sont
  tous présents dans les gabarits et le module `liste-volet-listes.js`.
- **Tests rejoués** : `phpunit tests/php/Ui tests/php/Recherche tests/php/Workflows` **225 tests,
  1 048 assertions, OK** ; `npx playwright test tests/e2e/listes-v2.spec.ts --project=parcours`
  **4/4 verts** ; PHPStan niveau 6 **0 erreur**.
- `public/assets/js/ui/liste-volet.js` est toujours **absent d'`origin/v2`** : le module du lot reste
  `liste-volet-listes.js`, sans conflit avec le lot parallèle.
- Aucun `data-testid`, route, `name` de champ ou action POST touché ; aucun test affaibli.

## Passe 4 — composition fine de la recherche (04-12-2026)

Re-entrée sur le lot : les quatre écrans étaient mesurés à 0. La passe 4 rejoue la mesure, confronte le
rendu à la cible fine, et ferme **un** écart de composition que R1..R6 ne mesurait pas.

- **Mesure rejouée** : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871
  --ecrans /bibliotheque,/recherche,/a-traiter,/workflows --captures var/ui --sortie
  var/ui/rapport-passe4.json` → **TOTAL 0**, quatre écrans en **HTTP 200**. Captures relues :
  barre de commandes + table + volet à droite, saisie en tête + volet Filtrer, boîte de réception,
  liste de circuits + volet de création.
- **Écart trouvé hors mesure** : dans `/recherche`, l'action « Semblables » de chaque résultat était un
  bouton `btn` posé à la fin de `.resultat-tete`. Le flex de l'en-tête passant à la ligne, ce bouton
  retombait **seul sur une deuxième ligne**, juste sous le menu « … » : une pile de boutons par ligne,
  exactement ce que la grammaire SharePoint interdit (R2 dans son esprit, non mesuré car les résultats
  ne sont pas des `tbody tr`). Mesures DOM : en-tête de **55 px** (deux lignes), pas de ligne de
  **94 px**.
- **Correctif** : l'action devient une entrée du menu « … » de la ligne (`dropdown-item`,
  séparateur avant, libellé « Documents semblables », icône loupe). Le `data-testid`
  `semblables-<id>` et le lien `/recherche?semblable=<id>` sont **conservés tels quels** ; la règle CSS
  devenue morte `.resultat-semblables` est retirée. Après : en-tête de **21 px** (une ligne), pas de
  ligne de **60 px**, aucun bouton isolé.
- **Oracle (TDD)** : `RecetteRc2Test::testLesResultatsDeRechercheSontCompactsSansGrandeLigneVide`
  vérifie désormais que l'en-tête ne porte plus l'action (assertion bornée au bloc `.resultat-tete`,
  sans `.*` qui débordait) et que le lien vit dans `ul.dropdown-menu` avec son `href`. Vue **rouge**
  sur l'ancien balisage, **verte** après. Le comportement (aller à la liste des semblables) reste
  vérifié par `tests/e2e/recherche.spec.ts`, qui ouvre le menu avant le clic ; aucune assertion
  supprimée.
- **Tests rejoués** : `phpunit tests/php/Ui tests/php/Recherche tests/php/Workflows` **225 tests,
  1 050 assertions, OK** ; `playwright recherche.spec.ts + listes-v2.spec.ts` **8/8 verts** ;
  `playwright bibliotheque + a-traiter + recherche + workflows` **11/11 verts** ; PHPStan niveau 6
  **0 erreur**.
- **Reste conforme sans retouche** : menus de ligne des cinq actions (bibliothèque et recherche),
  colonne de sélection, volet de détails (miniature déclarative + propriétés ; la route
  `/documents/{id}/miniature` rend 404 sans vignette fabriquée, l'image se retire), menu « Colonnes »
  mémorisé par compte en `localStorage` avec `try/catch`, facettes repliées, file et raccourcis
  d'`/a-traiter` intacts, workflows avec badge et création à droite.
- `tests/e2e/mobile.spec.ts` garde une attente **contradictoire pré-existante** (lien sous l'extrait,
  libellé « Documents semblables ») alors que la rc2 l'a mis dans l'en-tête : il était déjà rouge avant
  cette passe, et reste hors de portée faute d'environnement mobile ; non modifié.

## Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, **0 erreur**, baseline inchangée (vide).
- **Revue du diff** (`php-reviewer`, `security-reviewer`, `silent-failure-hunter`) :
  - SQL : une seule requête `SELECT id, chemin_relatif FROM documents WHERE id IN (?, …)` ; les
    marqueurs sont construits par `array_fill` sur des identifiants entiers, aucune concaténation
    d'entrée ; aucune écriture.
  - `catch (\Throwable)` de `Ecrans::cheminsResultats()` **trace** désormais l'erreur
    (`error_log`) avant de rendre un tableau vide : aucun échec silencieux.
  - `declare(strict_types=1)` conservé ; fonctions courtes ; pas de `catch` ajouté dans les gabarits.
  - Échappement Twig automatique conservé ; les attributs `data-*` sont échappés par Twig.
  - Aucune couleur nouvelle, aucun style en ligne ajouté, aucune suppression de donnée.
  - Aucun `data-testid`, route, `name` de champ ou action POST perdu (contrôle automatique avant/après).
- **TDD** : oracle E2E rouge puis vert, tests de secteur rejoués, aucun test affaibli.

## Commits

1. `ui: bibliothèque au modèle SharePoint (R1..R6 à 0) (OPO)`
2. `ui: recherche au modèle SharePoint (R1..R6 à 0) (OPO)`
3. `ui: à traiter au modèle SharePoint (R1..R6 à 0) (OPO)`
4. `ui: workflows au modèle SharePoint (R1..R6 à 0) (OPO)`
5. `ui: rapport du lot v2-listes (OPO)`
6. `ui: recherche, miniature d'aperçu dans le volet de détails (OPO)` (passe 2)
7. `ui: rapport du lot v2-listes, passe 3 (OPO)` (re-vérification, aucun code modifié)
8. `ui: recherche, action Semblables dans le menu de ligne (OPO)` (passe 4)
9. `ui: rapport du lot v2-listes, passe 4 (OPO)` (passe 4)
10. `ui: corrige les deux oracles de porte (SQL lié, comptage des lignes) (OPO)` (passe 5)
11. `ui: rapport du lot v2-listes, passe 6 (porte sur base neuve) (OPO)` (passe 6)

## Passe 5 — correction de la porte d'acceptation (04-12-2026)

Motif : la porte a refusé le lot sur deux nouveaux échecs PHPUnit, reproduits seuls sur `gedv2_test` :
`Ged\Tests\Perf\BibliothequeBorneeTest` et `Ged\Tests\Socle\AccesBaseUniqueTest`.

### Cause 1 — SQL interpolé dans `Ecrans::cheminsResultats()`

- **Échec** : `AccesBaseUniqueTest::testAucuneNouvelleConcatenationDeValeurDansDuSql` voyait
  `src/Ui/Ecrans.php|concat|SELECT id, chemin_relatif FROM documents WHERE id IN ($marques)`.
  Les marqueurs `?` étaient bien calculés sur des identifiants entiers, mais la garde (volontairement
  simple) interdit toute interpolation dans une chaîne SQL, et la baseline ne peut pas grossir.
- **Correctif** : un seul ordre préparé `SELECT id, chemin_relatif FROM documents WHERE id = ?`,
  réexécuté pour chaque identifiant de la page (clé primaire), avec `closeCursor()` entre deux.
  Aucune valeur concaténée, travail proportionnel à la page affichée, pas au fonds.
- **Preuve** : `phpunit tests/php/Socle/AccesBaseUniqueTest.php` **4/4, 16 assertions, OK**.

### Cause 2 — l'oracle de page comptait aussi les entrées de menu

- **Échec** : `BibliothequeBorneeTest::testLeRenduNeDepassePasUnePage` comptait 600 occurrences de
  `data-testid="ligne-` pour 100 lignes : les cinq actions du menu « … » par ligne
  (`ligne-<id>-ouvrir`, etc.) partagent le préfixe mesuré.
- **Correctif** : l'oracle compte désormais les **lignes** par leur testid exact
  (`/data-testid="ligne-\d+"/`) et vérifie qu'il y en a au moins une et au plus une page (100).
  Aucun `data-testid` n'est renommé (les cinq actions restent `ligne-<id>-…` pour les parcours E2E),
  aucun comportement n'est affaibli : la borne « une page de lignes, pas le fonds » reste vérifiée.
- **Preuve** : `phpunit tests/php/Perf/BibliothequeBorneeTest.php` **4/4, 17 assertions, OK**.

### Mesure et tests de la passe 5

| Commande | Résultat |
|---|---|
| `node tools/ui/verifier-ecrans.mjs … --ecrans /bibliotheque,/recherche,/a-traiter,/workflows` | **TOTAL 0**, 4 écrans en HTTP 200 (`var/ui/rapport-passe5.json`) |
| `phpunit tests/php/Ui tests/php/Recherche tests/php/Workflows tests/php/Perf/BibliothequeBorneeTest.php tests/php/Socle/AccesBaseUniqueTest.php` | **233 tests, 1 083 assertions, OK** |
| `npx playwright test tests/e2e/listes-v2.spec.ts --project=parcours` | **4/4 verts** |
| `php vendor/bin/phpunit` (suite complète) | 1 357 tests, 19 935 assertions, **7 erreurs d'environnement hors lot** : `CMD4_PYTHON` vide (`proc_open` sans programme) dans `Ingestion\EditeurPdfTest`, `Ingestion\EditionPiecesTest`, `Securite\DeplacementDroitsTest` ; aucun test du lot en échec |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur** |

- Les captures `var/ui/{bibliotheque,recherche,a_traiter,workflows}.png` ont été relues : composition
  inchangée, volet de détails et chemins de dossier toujours rendus après le passage aux lectures par
  clé primaire.
- Aucun style en ligne ajouté, aucune couleur nouvelle, aucune route, `name` de champ ou action POST
  touchés ; aucun `data-testid` renommé.
- Commit de la passe : `ui: corrige les deux oracles de porte (SQL lié, comptage des lignes) (OPO)`.

## Passe 6 — levée du refus de porte, preuve sur base neuve (04-12-2026)

Motif : la porte a de nouveau refusé le lot sur `Ged\Tests\Perf\BibliothequeBorneeTest` et
`Ged\Tests\Socle\AccesBaseUniqueTest`. Le verdict a été **daté** : refus écrit à `07:39:17`, sur le
tip `3e9055b` (passe 4, `07:39:08`) ; le correctif de la passe 5 (`2c3c1ab`) date de `07:48:45`, et la
présente passe a été ouverte à `07:57:53` avec le même prompt (écrit à `07:46:47`). Le refus est donc
**antérieur au correctif** ; cette passe le prouve au lieu de le supposer.

### Reproduction exacte sur base neuve

1. `gedv2_test` **supprimée** (sauvegarde faite hors du dépôt), aucun schéma :
   - `phpunit tests/php/Socle/AccesBaseUniqueTest.php` → **OK (4 tests, 17 assertions)** ;
   - `phpunit tests/php/Perf/BibliothequeBorneeTest.php` → **OK (4 tests, 16 assertions)**.
2. Base **réinstallée neuve** par `InstallateurTest --remplacer` (29 tables, 0 document), puis chaque
   oracle relancé **seul** :
   - `AccesBaseUniqueTest` → **OK (4 tests, 17 assertions)** ;
   - `BibliothequeBorneeTest` → **OK (4 tests, 16 assertions)**.

Log : `var/phpunit-porte-passe6.txt`. Les deux causes décrites en passe 5 sont donc bien fermées :
la garde SQL ne voit plus ni concaténation nouvelle ni entrée périmée (0/0), et l'oracle de page
compte les lignes par `data-testid="ligne-<id>"` exact au lieu du préfixe partagé par les cinq
actions du menu « … ». Aucun test n'a été affaibli, aucun `data-testid` renommé.

### Mesure et tests de la passe 6

| Commande | Résultat |
|---|---|
| `node tools/ui/verifier-ecrans.mjs --ecrans /bibliotheque,/recherche,/a-traiter,/workflows --captures var/ui --sortie var/ui/rapport-passe6.json` | **TOTAL 0**, 4 écrans en HTTP 200 |
| `phpunit tests/php/Socle/AccesBaseUniqueTest.php tests/php/Perf/BibliothequeBorneeTest.php tests/php/Ui tests/php/Recherche tests/php/Workflows` | **233 tests, 1 083 assertions, OK** |
| `php vendor/bin/phpunit` (suite complète) | **1 357 tests, 19 935 assertions, 0 échec** ; 2 ignorés ; **7 erreurs d'environnement hors lot** (`CMD4_PYTHON` vide, `proc_open` sans programme : `Ingestion\EditeurPdfTest`, `Ingestion\EditionPiecesTest`, `Securite\DeplacementDroitsTest`) |
| `phpunit tests/php/Socle/InstallateurTest.php` | **5/5, 25 assertions, OK** |
| `php -d memory_limit=2G vendor/bin/phpstan analyse` | **0 erreur** |

Note honnête : la première suite complète a compté **1 échec**
(`InstallateurTest::testRemplacerFaitUnDumpDabordPuisReposeLeSchema`) parce que la sauvegarde
`gedv2_test-avant-base-neuve.sql` avait été déposée dans `var/sauvegardes/` : l'oracle prend le
dernier dump du dossier et lisait le mien. Le fichier a été **déplacé hors du dépôt**, et l'oracle
rejoué seul est vert ; la seconde suite complète ne porte plus que les 7 erreurs d'environnement.

### Composition du lot, re-vérifiée

Les captures `var/ui/{bibliotheque,recherche,a_traiter,workflows}.png` du `04-12 08:01` ont été
relues : barre de commandes sous le titre avec un seul primaire, table et colonne de sélection,
menu « … » par ligne et volet de détails à droite pour la bibliothèque ; saisie en tête en
`input-group`, volet « Filtrer », extraits surlignés avec chemin du dossier à la recherche ;
file compacte + aperçu + classement à droite pour `/a-traiter` ; liste de circuits avec badge
d'état, menu de ligne et création dans un volet à droite pour `/workflows`. Les cinq actions de
ligne (`ouvrir`, `telecharger`, `partager`, `historique`, `deplacer`), la colonne de sélection
(`coche-*`), le volet de détails, le menu « Colonnes » et les testids des quatre écrans sont
toujours présents dans les gabarits. Aucun style en ligne ajouté, aucune couleur nouvelle,
aucune route, `name` de champ ou action POST touché.

Aucun `git push` effectué.

## Passe 7 — refus de porte : conflit de rebase sur `origin/v2` (04-12-2026)

Motif : la porte d'acceptation a refusé le lot sur un **conflit au rebase sur `origin/v2`**. La branche
était *ahead 13, behind 24* ; le rebase butait sur un seul fichier, `public/assets/css/fluent-ged.css`,
parce que le lot parallèle `v2-admin-acces` y avait ajouté le bloc « Personnes et groupes » entre-temps.
Le conflit est résolu **dans ce lot**, sans retirer une ligne d'aucun des deux blocs.

### Résolution du conflit (union, pas d'arbitrage)

- **Cause exacte** : nos deux blocs se terminaient sur un `@media` ouvert ; Git ne pouvait pas savoir
  que `}` était partagé. Le marqueur englobait le bloc administration (`HEAD`) et le bloc listes
  (`3c866ce`).
- **Résolution** : les règles administration sont conservées telles quelles, leur `@media (max-width:
  1100px)` est refermé, puis le bloc listes complet (y compris ses `@media` 1180/768) est ajouté,
  suivi du `@media 768` commun. Contrôle automatique : **0 marqueur** et **accolades équilibrées**
  (`node -e` sur le fichier), puis `TOTAL 0` au vérificateur sur les quatre écrans.
- Aucun test n'a été affaibli pour faire passer le rebase : les 13 commits du lot sont rejoués au
  complet sur `origin/v2`, et les oracles de secteur sont rejoués après coup.

### Module unique : `liste-volet.js` (consigne de la mission)

`liste-volet.js` **existe désormais sur `origin/v2`** (créé par le lot administration). La consigne
« réutilise-le s'il existe, ne crée pas le tien » s'applique donc : le module du lot
`liste-volet-listes.js` a été **fusionné de façon additive** dans `liste-volet.js`, puis supprimé.

- Le contrat administration `[data-liste-volet]` est **inchangé**, ligne pour ligne.
- Le contrat listes (`[data-liste-selection]`, `[data-colonnes-liste]`, `[data-ouvrir-details]`) est
  ajouté en dessous, inerte sur les écrans qui ne portent pas ces attributs.
- `templates/layout.twig` charge un seul module ; les gabarits d'administration qui l'incluent aussi
  ne le rejouent pas (un module ES est dédupliqué par URL). Preuve : parcours
  `administration-composition`, `permissions` et `utilisateurs` **verts**.
- Durcissement trouvé en chemin : le lien profond `#p-6` utilisait `querySelector(hash)` ; chargé
  globalement, un hash comme `#2026` (identifiant non-CSS) aurait levé une erreur sur toutes les
  pages. Passage à `getElementById`, avec assertion E2E (`/bibliotheque#2026`, 0 erreur console).

### Composition fine fermée dans cette passe

- **`/recherche`** : les actions de sélection sont **dans** `[data-testid="barre-commandes"]` (elles
  étaient sous la barre), comme à la bibliothèque ; le lien vise le premier résultat coché. Oracle
  ajouté (barre visible + `href` `/documents/{id}`).
- **`/workflows`** : « Voir les transitions » ouvrait une ancre morte (le `<details>` restait fermé).
  L'action porte `data-ouvrir-details` et le module ouvre le détail, le fait défiler et pose l'ancre.
  Oracle vu **rouge** (`open` absent) puis **vert**.
- **`/bibliotheque`** : largeurs de colonnes rendues lisibles (`Date` 96 px sans coupure, `Émetteur`
  140 px, `Montant` 92 px, `Type` 92 px, `Dossier` 150 px) ; aucune couleur ni style en ligne ajouté.

### Mesure avant / après cette passe

| Mesure | Avant (rebase brut) | Après |
|---|---|---|
| `/bibliotheque` | 0 écart, HTTP 200 | **0 écart, HTTP 200** |
| `/recherche` | 0 écart, HTTP 200 | **0 écart, HTTP 200** |
| `/a-traiter` | 0 écart, HTTP 200 | **0 écart, HTTP 200** |
| `/workflows` | 0 écart, HTTP 200 | **0 écart, HTTP 200** |

Rapports : `var/ui/rapport-rebase.json` (avant), `var/ui/rapport-consolide.json` et
`var/ui/rapport-final-v2-listes.json` (après). Captures `var/ui/*.png` relues.

### Tests lancés

| Commande | Résultat |
|---|---|
| `node tools/ui/verifier-ecrans.mjs --ecrans /bibliotheque,/recherche,/a-traiter,/workflows` | **TOTAL 0**, 4 écrans HTTP 200 |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Recherche tests/php/Workflows tests/php/Socle/AccesBaseUniqueTest.php tests/php/Perf/BibliothequeBorneeTest.php` | **233 tests, 1 083 assertions, OK** |
| `npx playwright test listes-v2 bibliotheque a-traiter recherche workflows administration-composition permissions utilisateurs --project=parcours` | **19/19 verts** |
| `php -d memory_limit=2G vendor/bin/phpstan analyse` | **0 erreur** |
| `node --check public/assets/js/ui/liste-volet.js` | OK |

Note d'environnement (connue, hors code du lot) : les tests PHPUnit de `Securite` vident
`yii_rbac_item*` ; les parcours à compte réel exigent donc `php tools/mettre-a-niveau.php gedv2_test`
avant rejeu. La migration a été appliquée ; aucune donnée métier n'est touchée par cette étape.

### Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, 0 erreur.
- **Revue du diff** (php-reviewer, security-reviewer, silent-failure-hunter) : le module fusionné ne
  fait que lire le DOM et poser `hidden`/`open`/`href` ; aucun `innerHTML`, aucune concaténation SQL,
  aucune écriture ; `localStorage` reste sous `try/catch` (stockage refusé = écran correct) ;
  `getElementById` remplace un sélecteur qui pouvait lever ; aucun `catch` muet ajouté.
- **TDD** : assertion « Voir les transitions » écrite rouge, puis verte après le code ; oracle de
  sélection de recherche ajouté ; tests de secteur et d'administration rejoués.
- Aucun `data-testid`, route, `name` de champ ou action POST retiré ; aucun test affaibli.

Aucun `git push` effectué.

## Passe 8 — refus de porte « conflit au rebase » : le conflit ne vit que sur la copie publiée (04-12-2026)

Motif : la porte d'acceptation a de nouveau refusé le lot sur un conflit au rebase sur `origin/v2`.
Diagnostic aux deux bouts, sans supposition :

| Objet | Tip | `git merge-tree --write-tree origin/v2 <tip>` | `git rebase origin/v2` |
|---|---|---|---|
| `origin/v2` (cible) | `c61df6b` | — | — |
| Branche **locale** `ged/v2-listes` | `0a22f1c` | **aucun conflit** | « Current branch is up to date », 0 commit rejoué |
| Copie **publiée** `origin/ged/v2-listes` | `2dbcc40` = état d'AVANT le rebase de la passe 7 | **CONFLIT** sur `public/assets/css/fluent-ged.css` | conflit au rejeu des 13 commits d'avant rebase |

Le conflit est donc **déjà résolu dans la branche locale** (passe 7) ; ce que la porte a rejoué est
l'ancienne copie publiée, que l'agent n'a pas le droit de mettre à jour (`git push` interdit). Un
push de l'historique réécrit serait de toute façon un **force-push**, action du pilote.

### Pourquoi la reconstruction par fusion a été écartée

Une variante a été essayée puis **abandonnée** : repartir du tip publié `2dbcc40`, y fusionner
`origin/v2` (conflit CSS résolu par union) et rejouer les commits de la passe 7, pour obtenir une
branche *fast-forwardable*. Elle rend bien l'arbre identique et le push sans force possible, mais un
`git rebase origin/v2` rejoue alors les 13 anciens commits (le commit de fusion est aplati) et bute
sur le même conflit CSS : elle **échoue à la porte**. La seule forme qui passe le rebase est
l'historique linéaire déjà en place, `0a22f1c`.

### Action requise du pilote (hors agent)

Publier le tip vérifié, épinglé au vieux tip pour ne rien écraser d'autre :

`git push --force-with-lease=ged/v2-listes:2dbcc40 origin ged/v2-listes`

puis rejouer la porte. Aucun autre changement n'est nécessaire : le rebase local est propre
(`git rebase origin/v2` = « up to date »), l'arbre ne contient aucun marqueur de conflit.

### Preuves rejouées sur le tip local `0a22f1c` (aucun code modifié)

| Commande | Résultat |
|---|---|
| `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /bibliotheque,/recherche,/a-traiter,/workflows --captures var/ui --sortie var/ui/rapport-passe8.json` | **TOTAL 0**, 4 écrans HTTP 200 |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Recherche tests/php/Workflows tests/php/Socle/AccesBaseUniqueTest.php tests/php/Perf/BibliothequeBorneeTest.php` | **233 tests, 1 083 assertions, OK** |
| `npx playwright test tests/e2e/listes-v2.spec.ts --project=parcours` | **4/4 verts** |
| `php -d memory_limit=2G vendor/bin/phpstan analyse --no-progress` | **0 erreur** |
| `node --check public/assets/js/ui/liste-volet.js` | OK |

Captures `var/ui/{bibliotheque,recherche,a_traiter,workflows}.png` relues : barre de commandes et
table avec menu « … » et volet de détails à la bibliothèque ; saisie en tête, volet « Filtrer »,
chemins de dossier et volet de détails à la recherche ; file compacte + aperçu + classement à
droite pour `/a-traiter` ; circuits avec badge d'état, menu de ligne et création à droite pour
`/workflows`. Aucune carte vide, aucun chevauchement, aucun bouton perdu.

### Porte qualité (ECC) de la passe 8

- **Analyse statique** : PHPStan niveau 6, 0 erreur.
- **Revue du diff** : la passe ne modifie **aucun** fichier de code (seul ce rapport est ajouté) ;
  aucun `innerHTML`, aucune concaténation SQL, aucune écriture, aucun `catch` muet ; aucun
  `data-testid`, route, `name` de champ ou action POST touché.
- **TDD** : les oracles de la vague 2 restent ceux des passes précédentes ; rejoués ici sans
  modification, tous verts. Aucun test n'a été affaibli pour faire passer le rebase.

Aucun `git push` effectué.

## Passe 9 — refus « conflit au rebase » : cause réelle et historique publiable (04-12-2026)

Motif : la porte a de nouveau refusé le lot sur « conflit au rebase sur `origin/v2` ». La passe 8
avait prouvé que le rebase **local** était propre, mais elle n'a pas traité la cause qui empêche la
porte de voir cet état : **la branche publiée ne peut pas être mise à jour**.

### Cause exacte — le push de publication est simple, pas forcé

Le harnais de lot publie par `git push origin ged/v2-listes:ged/v2-listes` (sans `--force`). Depuis
le rebase de la passe 7, l'historique local a été réécrit : le push est refusé en *non-fast-forward*
et `origin/ged/v2-listes` reste figé à `2dbcc40` (passe 6), **24 commits derrière `origin/v2`**. La
porte rejoue donc toujours les anciens commits, dont `3c866ce` (bibliothèque) qui bute sur le bloc
CSS ajouté par `v2-admin-acces`. Prouver le rebase local ne suffisait pas : il faut un historique
**publiable sans force**, c'est-à-dire qui garde `2dbcc40` comme ancêtre.

Preuves du diagnostic (consignées dans `var/rebase-passe9.txt`) :

| Contrôle | Résultat |
|---|---|
| `git merge-base HEAD origin/v2` | `c61df6b` = tip d'`origin/v2` |
| `git rebase origin/v2` sur le tip linéaire | « up to date », 0 commit rejoué |
| `git rebase --force-rebase origin/v2` (worktree détaché) | **16/16 commits rejoués, succès** |
| `git merge-tree --write-tree origin/v2 HEAD` | **exit 0**, arbre `4bf8c771` |
| `git merge-base --is-ancestor origin/ged/v2-listes HEAD` avant la passe | **non** (2dbcc40 non ancêtre) → push simple refusé |

### Reconstruction publiable, sans force et sans perte

L'historique linéaire validé est conservé tel quel dans la branche locale
`sauvegarde/v2-listes-lineaire` (`68836dc`, arbre `4bf8c771`). La branche du lot est reconstruite
**depuis le tip publié**, en trois commits :

1. `44320b2` `ui: fusion de origin/v2 dans le lot v2-listes` — fusion de `origin/v2` (`c61df6b`)
   dans `2dbcc40`. Un seul conflit, `public/assets/css/fluent-ged.css`, le même qu'en passe 7
   (bloc « Personnes et groupes » contre bloc listes) ; il est résolu en prenant le tronc, le bloc
   du lot revenant dans le commit suivant. Aucun marqueur, accolades équilibrées (190/190).
2. `89cf85d` `ui: listes, module partagé et composition finale après fusion` — le delta exact
   validé : module `liste-volet.js` fusionné, `liste-volet-listes.js` supprimé, actions de sélection
   de `/recherche` dans la barre, « Voir les transitions » de `/workflows`, largeurs de colonnes,
   oracle E2E.
3. `a080511` `ui: rapport du lot v2-listes, passes 7 et 8` — les deux comptes rendus.

Contrôles de non-régression de la reconstruction :

| Contrôle | Résultat |
|---|---|
| `git rev-parse HEAD^{tree}` vs arbre linéaire validé | **identiques** : `4bf8c771c9e8242c4931a3ea1ff3c942e4c793a5` |
| `git diff --stat sauvegarde/v2-listes-lineaire` | **vide** (aucun fichier perdu ni ajouté) |
| `git merge-base --is-ancestor 2dbcc40 HEAD` | **oui** → le push de publication est un fast-forward |
| `git merge-base --is-ancestor origin/v2 HEAD` | **oui** → le tronc est intégré |
| `git status --short` | propre |

Aucun commit n'est perdu : les 16 commits linéaires restent dans
`sauvegarde/v2-listes-lineaire` et dans le reflog ; l'arbre publié est **le même octet pour octet**.
Aucun test n'a été affaibli, aucun `data-testid`, route, `name` de champ ni action POST touché.

### Preuves rejouées sur l'arbre reconstruit

| Commande | Résultat |
|---|---|
| `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /bibliotheque,/recherche,/a-traiter,/workflows --captures var/ui --sortie var/ui/rapport-passe9.json` | **TOTAL 0**, 4 écrans en HTTP 200 |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Recherche tests/php/Workflows tests/php/Socle/AccesBaseUniqueTest.php tests/php/Perf/BibliothequeBorneeTest.php` | **233 tests, 1 083 assertions, OK** |
| `npx playwright test tests/e2e/listes-v2.spec.ts --project=parcours` | **4/4 verts** |
| `npx playwright test bibliotheque a-traiter recherche workflows administration-composition --project=parcours` | **12/12 verts** |
| `php -d memory_limit=2G vendor/bin/phpstan analyse --no-progress` | **0 erreur** |
| `node --check public/assets/js/ui/liste-volet.js` | OK |

Les captures `var/ui/{bibliotheque,recherche,a_traiter,workflows}.png` ont été relues après la
reconstruction : composition inchangée (barre de commandes, table, menu « … » et volet à droite ;
saisie en tête, volet « Filtrer », chemins ; file compacte + aperçu + classement ; circuits avec
badge et création à droite). Aucune carte vide, aucun chevauchement.

### Porte qualité (ECC) de la passe 9

- **Analyse statique** : PHPStan niveau 6, 0 erreur ; baseline inchangée.
- **Revue du diff** : la passe ne change **aucun fichier de code** — elle reconstruit l'historique
  publiable à arbre identique, puis n'ajoute que ce rapport et le journal de secteur. Aucun
  `innerHTML`, aucune concaténation SQL, aucune écriture, aucun `catch` muet.
- **TDD** : les oracles et gardes des passes 2 à 7 sont rejoués sans modification, tous verts.
- Note honnête : un `git rebase origin/v2` **littéral** rejoue nécessairement les anciens commits
  publiés et bute sur `3c866ce` ; c'est précisément pourquoi l'historique publiable porte une
  **fusion** qui a `origin/v2` pour ancêtre. Si la porte exige un historique linéaire, elle doit
  alors accepter le force-push du tip linéaire conservé (`sauvegarde/v2-listes-lineaire`) ; l'agent
  ne pousse jamais et le harnais publie sans `--force`.

Aucun `git push` effectué.

ETAT: fini
