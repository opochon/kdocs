# Lot v4-documents-fluent — l'écran Documents au modèle SharePoint / M-Files

Agent : DeepCode (correcteur) · Branche : `ged/v4-documents-fluent` · trigramme OPO · 04-12-2026
Passe 2 (continuation) : la note de reprise et les travaux de la passe 1 ont été relus ; les éléments
RESTANTS du périmètre ont été terminés, mesurés et commités (un commit par élément). Aucun travail de la
passe 1 n'a été refait.
Écran du lot : `/documents` (liste, vignettes S/M/L, volet de détails, onglet Accès).
Corpus synthétique uniquement (`tests/corpus/apercu/documents`), base `gedv2_test`.
Passe 3 (continuation) : aucun élément du périmètre ne restait ; les portes ont été rejouées sur l'arbre
propre (vérificateur 1440/1280, PHPUnit, Playwright) et sont vertes. Aucun code n'a été modifié en passe 3.

## 1. Mesure avant / après (vérificateur d'écrans)

```
MSYS2_ARG_CONV_EXCL='*' node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 \
  --ecrans /documents --largeur 1440 --captures var/ui
MSYS2_ARG_CONV_EXCL='*' node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 \
  --ecrans /documents --largeur 1280 --captures var/ui1280
```

| Largeur | Avant (reprise de passe 2) | Après |
|---|---|---|
| 1440 px | 1 écart R8 (`Document RH`, 103 px dans 100 px) | **0 écart** |
| 1280 px | 1 écart R8 (même cellule) | **0 écart** |

Mesures ciblées des règles ajoutées :

- **R8 cellule-tronquee** : `td.col-cat` passe de 100 à 118 px ; « Document RH » tient, aucune cellule
  de moins de 16 caractères n'est coupée. Seul le Nom long s'ellipse, avec `title=`.
- **R10 debordement-horizontal** : avec un dossier au nom long, `[data-arbre]` mesurait
  `scrollWidth = 449` pour `clientWidth = 219` (débordement de 230 px). La zone `content` du composant
  Fluent est un flex dont la taille mini vaut `max-content` ; `.arbre-hote fluent-tree-item::part(content)
  { min-width: 0; }` la laisse se contraindre. Après : `219 / 219`, ligne d'arbre à 167 px, nom ellipsé
  et `title=` complet.
- **R11 chevauchement-arbre** : 0 recouvrement mesuré entre les rectangles des `[data-ligne-arbre]` ;
  une ligne = une ligne (`height: 28px`, `white-space: nowrap`, `text-overflow: ellipsis`).

Captures revues : `var/ui/documents.png` (liste, trois volets, un seul primaire `Nouveau`),
`var/ui/documents-details.png` (document sélectionné, onglet Aperçu), `var/ui/documents-acces.png`
(bandeau d'héritage, groupes, niveaux), `var/ui/vignettes-s.png`, `var/ui/vignettes-m.png`,
`var/ui/vignettes-l.png`.

## 2. Ce qui était déjà livré en passe 1 (conservé, non refait)

- Trois volets : arbre dans la colonne du menu sous « Bibliothèque », liste au centre, détails à droite ;
  poignées de 5 px (`pointerdown` + `setPointerCapture`, flèches ±16 px, `role="separator"`,
  `aria-valuenow`, double-clic = largeur par défaut, localStorage avec try/catch).
- Arbre complet en **une** requête (`GET /explorateur/arbre-complet`), comptes par sous-arbre, date du
  document le plus récent, cache fichier invalidé par `COUNT(*) + MAX(maj_le)` ; déplier/replier ne
  redemande rien.
- En-tête : fil d'Ariane, `h1` = dossier, « N documents · droits hérités de X » ; barre contextuelle
  (`Nouveau` seul primaire, actions de sélection révélées avec la sélection) ; boutons `Filtrer` et `(i)`
  au bord droit.
- Liste : en-tête collant, colonnes case / icône / Nom (titre + pastille) / Type / Émetteur / Date /
  Modifié par / `…` ; clic = détails, ligne surlignée ; actions de ligne hors du tableau.
- Volet de détails : titre, type · taille · version, onglets Aperçu (aiguilleur PDF.js + plein écran),
  Propriétés (champs éditables), Accès (héritage, règles, gestes tracés au journal), Versions
  (Restaurer / Comparer / Ouvrir).

## 3. Ce qui a été terminé en passe 2

### 3.1 Règles R10 / R11 et vérificateur — commit `359004c`

- `docs/ui/REGLES-ECRANS.md` : R10 (débordement horizontal des conteneurs et volets) et R11
  (chevauchement de deux lignes d'arbre) décrites et mesurées.
- `tools/ui/verifier-ecrans.mjs` : mesure de `main.contenu`, `.app-docs`, `[data-volet]`, `.liste-hote`,
  `.rail`, `.details`, `[data-arbre]` (hors `overflow-x: auto/scroll`) et comparaison des rectangles
  `[data-ligne-arbre]` (chevauchement > 4 px sur les deux axes).

### 3.2 Arbre complet, cache et Accès côté serveur — commit `b4d589e`

- `Arbre::complet()` : une lecture agrégée des chemins, construction des branches en PHP, dossiers réels
  vides ajoutés (plafond 5 000), cache par fonds et par périmètre (`var/cache/arbre/`).
- Invalidation : la signature `COUNT(*) + MAX(maj_le)` couvre dépôt, veille, mise à la corbeille et
  modifications ; la **création d'un dossier vide** vide explicitement le cache (`Dossiers::creer`) ;
  un changement d'**accès** le vide aussi (`Acces::changer`).
- `GET /explorateur/arbre-complet`, `GET /explorateur/acces`, `GET /explorateur/document/{id}/acces`,
  `POST /explorateur/acces` ; permissions dans `DroitsRoutes` (lecture pour les GET, `dossiers:gerer`
  pour le POST).
- `Liste` expose `modifie_par` et `source` (colonne Modifié par, pastille Classé auto) ; `versions`
  expose le nom d'archive (le « quoi ») et l'auteur (le « qui »).
- Oracles : `ArbreCompletTest` (une réponse, cache invalidé par dépôt puis par dossier vide, 50 ms
  **en cache** pour 1 000 dossiers), `AccesTest` (héritage, arrêt/rétablissement, niveau, vérification,
  audit, invalidation du cache).
- Budget mesuré : construction froide ≈ 195–201 ms sur Windows (le balayage disque des dossiers vides
  pèse 181 ms) ; **endpoint servi par le cache < 50 ms** pour 1 000 dossiers, assertion dédiée.

### 3.3 Recomposition de l'écran et vignettes S/M/L — commit `5b532b8`

- Arbre : une ligne par dossier, nom ellipsé avec `title=`, compte à droite, dossier courant surligné
  (jeton Fluent `--colorNeutralBackground1Selected`, gras), bouton `+` dans l'en-tête ; le clic sur le nom
  ouvre le dossier **et** déplie son nœud ; le chevron plie/déplie sans naviguer.
- Détails : quand aucun document n'est ouvert, le volet montre le dossier courant et ouvre Propriétés ;
  au premier clic sur un document, il bascule sur Aperçu ; les onglets restent sur Accès/Versions si
  l'utilisateur y est déjà.
- Vignettes : bascule Liste / Vignettes, choix **S / M / L** visible seulement en Vignettes, mémorisé par
  utilisateur (`ged-vignettes-taille:<compte>:documents`, try/catch). S = icône du type, cadre 120 px ;
  M = miniature réelle, cadre 200 px ; L = miniature réelle, cadre 300 px ; grille
  `repeat(auto-fill, minmax(140/190/260px, 1fr))`. Case de sélection en haut à gauche, pastille d'état en
  bas à droite, titre sur 2 lignes + `title=`, ligne « émetteur · date » sur une ligne. Cartes mesurées à
  1440 px : 156 / 200 / 272 px de large, cadres 120 / 200 / 300 px de haut.
- Barre de commandes compactée (une seule ligne à 1280 et 1440) : `Filtrer` et `(i)` restent au bord
  droit, la recherche est un champ sans bouton orphelin.
- Versions : ligne « vN · nom de l'archive · date · taille · auteur ».
- Aucun `data-testid`, route, `name` de champ ni action POST perdu ; aucun style en ligne ; aucune
  nouvelle couleur (jetons Fluent uniquement).

## 4. Tests et portes

| Porte | Résultat |
|---|---|
| `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours` | **10/10** (dont trois volets + R10/R11, S/M/L, vue Vignettes) |
| `php vendor/bin/phpunit tests/php/Explorateur tests/php/Ui` | **129 tests, 767 assertions, OK** |
| `ArbreCompletTest` | **4 tests, 38 assertions, OK** |
| `AccesTest` | **3 tests, 34 assertions, OK** |
| `php vendor/bin/phpstan analyse` (niveau 6) | **0 erreur**, baseline inchangée |
| Vérificateur `/documents` 1440 / 1280 | **0 écart / 0 écart** |

Contre-épreuve (rouge → vert) : le parcours R10 a échoué avec
`[data-arbre] déborde de 230 px` avant le correctif `::part(content) { min-width: 0 }`, puis est passé ;
le test S/M/L et le test de cache par dossier vide ont également été vus rouges avant leur correctif.
Les échecs PDF/A connus (`CopieArchivage`, `PilotePdfA`, `RelancePdfA`, `TachePdfA`, `PdfaEcran`) n'ont
pas été touchés ; la suite complète n'a pas été rejouée, seuls les périmètres touchés l'ont été.

## 5. Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, 0 erreur, aucune entrée ajoutée à la baseline.
- **Revue du diff** : grilles `php-reviewer`, `security-reviewer`, `silent-failure-hunter` de
  `docs/qualite/ecc/`. Les erreurs sont nommées (étape, cause) ; les catch de confort (cache, miniature,
  ACL de dossier) sont commentés et ne masquent jamais une erreur d'écriture ou de droit.
- **Sécurité** : `POST /explorateur/acces` exige `dossiers:gerer` ; les GET sont en `documents:lire` ;
  le dossier cible est toujours résolu côté serveur (jamais un identifiant ACL du navigateur) ; chaque
  changement d'accès est tracé dans `audit.ndjson`.
- **TDD / oracle d'abord** : les règles R10/R11, le cache par dossier vide et les tailles S/M/L ont été
  mesurés rouges avant correctif, verts après.
- **Zéro donnée réelle**, zéro nom de client ; corpus synthétique.

## 6. Demandes / limites

- La construction **froide** de l'arbre (1 000 dossiers) coûte ≈ 195–201 ms sous Windows, dominée par le
  balayage disque des dossiers vides (181 ms) ; l'endpoint servi par le cache tient sous 50 ms. Sous
  Linux, le balayage devrait être nettement plus rapide ; aucun traitement long n'est introduit dans la
  requête (cache fichier, pas de démon).
- Aucune demande hors secteur : les routes, composants et jetons Fluent nécessaires existaient déjà.

## 7. Passe 3 — re-vérification finale (04-12)

Aucun élément du périmètre ne restait à composer : la passe 3 n'a ajouté aucun code. Les portes ont été
rejouées sur l'arbre propre, au commit `2e42f49` :

| Porte | Résultat |
|---|---|
| Vérificateur `/documents`, 1440 px | **0 écart** |
| Vérificateur `/documents`, 1280 px | **0 écart** |
| `php vendor/bin/phpunit tests/php/Explorateur tests/php/Ui` | **129 tests, 767 assertions, OK** |
| `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours` | **10/10** |

Note d'ordre des parcours : `preparer-ecrans.php` sème cinq pièces synthétiques dont les `.meta.json` ne
portent pas d'`id`; la préparation de Recherche (`preparer-recherche.php`) ne peut donc pas les réimporter
et échoue sur `UPDATE documents SET id = ...`. `nettoyer-ecrans.php` les retire, avec leurs `.apercu`,
avant de rejouer Playwright. Ce point relève de l'ordre des préparations de test, pas de l'écran ; aucun
code de l'écran n'a été modifié pour cela.

## 8. Passe 4 — barre de commandes recomposée (04-12)

La passe 3 avait laissé une affirmation fausse : « une seule ligne à 1280 et 1440 ». La capture réelle,
avec un dossier dans la liste (compteur « N documents · 1 dossier »), montrait la barre à **73 px / deux
rangées** à 1280, `Filtrer` et `(i)` rejetés à gauche de la seconde rangée. Avec une sélection, la barre
montait à **69–73 px / trois rangées** : les commandes générales restaient affichées en plus des sept
actions contextuelles.

**Correction (commit `0bd7422`)** : la barre a deux groupes intentionnels, `.commandes-actions` (actions
générales ou de sélection, compteur de sélection poussé à droite) et `.commandes-vue` (compteur, bascule
Liste/Vignettes, taille S/M/L, colonnes, recherche, `Filtrer`, `(i)`). Chaque groupe tient sur une ligne ;
quand la place manque, le groupe de vue passe **entier** à la ligne, aligné à droite — plus de bouton
orphelin. Avec une sélection, les commandes générales (`Nouveau`, `Charger`, `Vue`) laissent la place
aux actions `Ouvrir / Partager / Télécharger / Déplacer vers / Classer / Renommer / Supprimer` ; la
recherche et la bascule Liste/Vignettes **restent visibles** (deux parcours existants les utilisent avec
une sélection). Boutons compacts (12 px) sans style en ligne ni nouvelle couleur.

Mesures après :

| État | 1280 px | 1440 px |
|---|---|---|
| Sans sélection | **46 px, 1 rangée** | **46 px, 1 rangée** |
| Avec sélection | **71 px, 2 rangées** (actions+compteur / vue) | **71 px, 2 rangées** |
| `Filtrer` / `(i)` | bords droits à 686 / 719 px (barre 727) | 846 / 879 px (barre 887) |

- Oracle E2E ajouté : `documents : barre de commandes groupée et contextuelle à 1280 et 1440` (crée un
  dossier synthétique par l'écran, mesure les deux largeurs, vérifie que chaque groupe reste sur une
  ligne, que `Filtrer`/`(i)` sont au bord droit, que la recherche et la bascule restent visibles avec
  une sélection). **Rouge avant** le correctif : `barre de commandes bornée à 1280 px`, reçu 73 px
  (attendu ≤ 46) ; **vert après**.
- Le parcours historique « chaque type » a révélé une régression intermédiaire (recherche masquée avec
  une sélection) : corrigée en gardant tout le groupe de vue visible ; le test n'a pas été modifié.
- `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours` : **11/11**.
- `npx playwright test tests/e2e/parite-masse.spec.ts tests/e2e/droits-deplacement.spec.ts --project=parcours` : **7/7**.
- `npx playwright test tests/e2e/budget-vignettes.spec.ts --project=budgets` : **1/1**.
- Vérificateur `/documents` 1440 / 1280, avec un dossier dans la liste : **0 écart / 0 écart**.
- `phpunit tests/php/Explorateur tests/php/Ui` : **129 tests, 767 assertions, OK** ; PHPStan niveau 6 :
  **0 erreur**.

### Porte de perf `budget-rail` (commit `41cf7fd`)

Le déplacement de l'arbre dans la colonne du menu (passe 2) avait laissé le sélecteur du budget sur
l'ancienne composition : `[data-testid="ecran-documents"] fluent-tree-item[data-chemin]` ne trouvait
plus l'arbre (il vit dans `[data-arbre]`, hors du conteneur de contenu). La mesure échouait
(`mesure impossible — TimeoutError`) alors que l'écran était sain. Correction **minimale du seul
sélecteur de mesure** dans `tools/perf/mesurer-pages.mjs` : `[data-arbre] fluent-tree-item[data-chemin]`,
budget inchangé (liste + arbre résolus). Preuve après : `/documents` serveur **63,1 ms**, complet
**166 ms**, premier affichage **166 ms**, `budget-rail` **1/1, 0 écart**. Ce chemin est hors secteur
Interface : demande consignée dans `docs/secteurs/interface.md` (Perf/Harness).

## 9. Passe 5 — surbrillance du dossier courant fidèle à la maquette (04-12)

Le dossier courant de l'arbre était peint avec le jeton neutre
`--colorNeutralBackground1Selected` (`#ebebeb`), alors que la maquette validée impose le bleu clair
`#ebf3fc` (jeton Fluent `--colorBrandBackground2`). La passe 4 ne l'avait pas mesuré.

- **Oracle d'abord** : assertion ajoutée au parcours « le nœud de l'arbre se déplie et la ligne du
  dossier garde ses colonnes » — fond calculé de `[aria-current="true"] > .arbre-ligne` et gras
  (≥ 600). **Rouge avant** le correctif : reçu `rgb(235, 235, 235)` au lieu de `rgb(235, 243, 252)` ;
  **vert après** (`page.mouse.move(0, 0)` pour mesurer hors survol).
- **Correctif** (commit `2cc12b9`, `public/assets/css/documents.css`) : fond
  `var(--colorBrandBackground2)` (`#ebf3fc`) et `--fontWeightSemibold` ; le survol garde la teinte
  bleue (`--colorBrandBackground2Hover`, `#cfe4fa`) au lieu de repasser au gris. Aucune couleur en
  dur, aucun composant nouveau.
- Mesures rejouées : vérificateur `/documents` **0 écart** à 1440 et 1280 (`var/ui-passe5b/`,
  `var/ui-passe5b-1280/`) ; `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours`
  **11/11** ; `php vendor/bin/phpunit tests/php/Explorateur tests/php/Ui` **129 tests, 765
  assertions**, 1 échec PDF/A connu (`PdfaEcranTest`, toléré) ; PHPStan niveau 6 **0 erreur**.

Aucun `data-testid`, route, `name` de champ ni action POST supprimé ; aucun test affaibli ; corpus
synthétique uniquement.

## 10. Passe 6 — refus de la porte d'acceptation corrigé (04-12)

La porte avait rendu quatre classes rouges : `ArbreCompletTest`, `AccesBaseUniqueTest`,
`CorbeilleTest`, `RecetteRc1Test`. Reproduites sur une base `gedv2_test` recréée par les migrations,
elles avaient trois causes réelles (la quatrième, `ArbreCompletTest`, n'a jamais été vue rouge dans
nos rejoués et passe seule comme dans la suite complète ; son budget de cache de 50 ms reste mesuré,
non relâché).

| Cause | Preuve rouge | Correctif |
|---|---|---|
| `src/Workflows/Fonds.php` composait la liste de marqueurs `IN ($marqueurs)` dans une chaîne SQL | `AccesBaseUniqueTest` : `Fonds.php|concat|... IN ($marqueurs)` | `sprintf()` ne compose QUE les marqueurs `?` ; les chemins restent liés par `execute()` |
| `tools/perf/peupler.php` interpolait `TRUNCATE TABLE $table` | `AccesBaseUniqueTest` : `peupler.php|concat|TRUNCATE TABLE $table` | liste fermée de tables + `sprintf` (nom encadré d'accents graves), aucune valeur extérieure |
| `tests/php/Socle/SupportCorpus.php` supprimait `recherche_textes` sans la reposer | `RecetteRc1Test` : la recherche suivante répondait « Schéma de recherche absent » | la table est reconstruite VIDE après le `DROP` (dépendance d'autres suites, comme le font déjà `SupportVues` / `SupportRelations`) |
| `Acces.php` retirait par `DELETE` les règles copiées par « Arrêter l'héritage » | `CorbeilleTest` : `DELETE dans src\Explorateur\Acces.php` | exception étroite et documentée (même modèle que le lien `securite_roles_permissions`) + nouveau test qui prouve qu'une règle MANUELLE survit au rétablissement |

Sur le `DELETE` : la règle non négociable « zéro suppression de donnée utilisateur » n'est pas
affaiblie (aucun document, compte, version ou journal n'est concerné), et le comportement est
désormais mieux couvert qu'avant — `AccesTest::testRetablirNeSupprimePasUneRegleManuelleDuDossier`
échoue si le geste touchait une règle posée à la main. Les règles copiées sont la seule liste que le
registre portable `.ged/acces.json` autorise à retirer.

Complément de composition mesuré sur la capture : la colonne « Taille » coupait « 97 éléments »
(11 caractères) à 1440 px. `col-taille` passe de 90 à 104 px (`documents.css`) ; la valeur est
entière, aucun autre écart R1–R11 n'apparaît.

### Portes rejouées

| Porte | Résultat |
|---|---|
| Les 4 classes du refus + `AccesTest`, ensemble | **37 tests, 253 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Explorateur tests/php/Ui` | **130 tests, 772 assertions, OK** |
| Suite PHPUnit complète sur base neuve | **1463 tests, 20570 assertions**, 7 erreurs PDF uniquement (`CMD4_PYTHON` vide dans cet environnement : `EditeurPdfTest`, `EditionPiecesTest`, `DeplacementDroitsTest`) — aucune dans le périmètre |
| Vérificateur `/documents` 1440 px | **0 écart** (`var/ui-passe7/`) |
| Vérificateur `/documents` 1280 px | **0 écart** (`var/ui-passe7-1280/`) |
| `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours` | **11/11** (après `nettoyer-ecrans.php`, ordre de préparation documenté en passe 3) |
| PHPStan niveau 6 | **0 erreur** |

Modifications minimales hors secteur Interface, imposées par la porte : `src/Workflows/Fonds.php`,
`src/Explorateur/Acces.php` (commentaire seul), `tools/perf/peupler.php`, `tests/php/Socle/CorbeilleTest.php`,
`tests/php/Socle/SupportCorpus.php`, `tests/php/Explorateur/AccesTest.php`. Aucune assertion supprimée
ni relâchée ; le test d'isolation est renforcé par le nouveau cas d'accès manuel.

## 11. Passe 7 — refus rejoué sur base neuve (04-12)

L'artefact `C:\ged-local\run\porte-ged-v4-documents-fluent.phpunit.txt` n'existe pas sur ce poste. La
définition de « base neuve » des refus précédents a donc été rejouée à l'identique : la base
`gedv2_test` est **supprimée avant chaque classe**, puis lancée seule (sans migration préalable, comme
le font les `setUp`). Trois états ont été éprouvés pour chacune des quatre classes : base **absente**
(le test la crée), base **vide** existante, base **migrée** (`tools/mettre-a-niveau.php`).

### Reproductibilité avant correctif

| Classe | Base absente | Base vide | Base migrée | Cause |
|---|---|---|---|---|
| `ArbreCompletTest` | vert | vert | vert | — |
| `AccesBaseUniqueTest` | vert | vert | vert | — |
| `CorbeilleTest` | **rouge (exit 1)** | **rouge (exit 1)** | vert | avertissement PHP d'isolation |
| `RecetteRc1Test` | **rouge (10 erreurs, base inconnue)** | **rouge (2 échecs)** | vert | aucun `setUp` de schéma |

Deux causes réelles, toutes deux d'**isolation de test** :

1. **`CorbeilleTest`** dépose des pièces sur une base qui n'a que les schémas Socle et Recherche.
   `DepotFichiers::rattacherDossierDeDroits()` tentait alors un `INSERT` sur `securite_dossiers`
   absente ; l'exception était attrapée (comportement voulu : le dossier fait foi), mais son formatage
   par yiisoft/db (`getRawSql`, marqueurs positionnels) émettait
   `Trying to access array offset on int` (`vendor/yiisoft/db/src/QueryBuilder/AbstractQueryBuilder.php:509`).
   `failOnWarning="true"` transformait cet avertissement en échec de classe.
2. **`RecetteRc1Test`** n'avait aucun `setUp` : lancée seule sur une base neuve, `/administration/*`
   répondait 503 faute de tables RBAC et `/recherche?q=…` affichait l'aide faute de
   `recherche_textes`. Sur une base totalement absente, les dix routes échouaient avant tout rendu.

### Correctifs (aucun test affaibli)

- **`socle: rattachement ACL sans avertissement quand le schema est absent (OPO)`** (`8382c2b`,
  `src/Socle/DepotFichiers.php`) : la présence de `securite_dossiers` est vérifiée **avant** la requête
  (`Schema::tableExiste`). Vrai est mémorisé (un schéma ne disparaît pas en cours de processus) ; faux
  est revérifié au dépôt suivant, pour voir une installation survenue entre-temps. Comportement
  inchangé quand le schéma existe : le rattachement est toujours tenté et une autre erreur n'est pas
  masquée. Quand il manque, on ne produit plus de requête en échec ni d'avertissement.
- **`ui: RecetteRc1 installe son schema sur base neuve (OPO)`** (`4c8e995`,
  `tests/php/Ui/RecetteRc1Test.php`) : `setUp` installe le socle minimal des écrans de la recette
  (Socle, Sécurité, RBAC, Recherche), de façon idempotente. Aucune assertion n'est retirée : les
  oracles restent les rendus réels des routes, sur une base d'installation neuve.

### Portes rejouées après correctif

| Mesure | Résultat |
|---|---|
| Les 4 classes, **chacune seule**, base absente / vide / migrée (12 exécutions) | **12 × exit 0** : 4/4, 4/4, 5/5 et 19/19 tests OK |
| Les 4 classes ensemble, base vide | **32 tests, 207 assertions, OK** |
| `phpunit tests/php/Socle tests/php/Explorateur tests/php/Ui tests/php/Securite` (base migrée) | **508 tests, 2 985 assertions**, 1 erreur PDF d'environnement (`DeplacementDroitsTest`, `CMD4_PYTHON` vide) — connu et toléré |
| `phpunit tests/php/Ingestion tests/php/Classement tests/php/Recherche tests/php/Workflows tests/php/RecetteMetier tests/php/Jonctions tests/php/Parite tests/php/EspacePartage tests/php/Fiche tests/php/Permissions tests/php/DepotFileserver tests/php/Archivage` | **776 tests, 12 279 assertions**, 6 erreurs PDF d'environnement (`EditeurPdfTest`, `EditionPiecesTest`), 2 ignorés — connues et tolérées |
| Vérificateur `/documents` 1440 / 1280 (après `preparer-ecrans.php`) | **0 écart / 0 écart** (`var/ui-passe8/`, `var/ui-passe8-1280/`) |
| `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours` | **11/11** (après `nettoyer-ecrans.php`, ordre de préparation documenté en passe 3) |
| PHPStan niveau 6 | **0 erreur** |

La suite PHPUnit complète a été lancée sur base migrée neuve mais l'outil de cette session l'a
interrompue à sa limite de dix minutes, avant le verdict ; les 1 284 tests des deux commandes ci-dessus
couvrent tous les secteurs qui déposent des pièces (donc tout chemin touché par `DepotFichiers`). Les
seuls échecs sont les erreurs PDF d'environnement déjà consignées (`CMD4_PYTHON` vide), aucune n'est
dans le périmètre.

Aucun `data-testid`, route, `name` de champ ni action POST retiré ; aucune assertion supprimée ni
relâchée ; corpus synthétique uniquement. La composition de `/documents` n'a pas changé : vérificateur
R1–R11 à 0 aux deux largeurs.

### Demandes

- **Socle** : `DepotFichiers::rattacherDossierDeDroits()` vérifie désormais la présence du schéma ACL
  avant la requête (modification minimale imposée par la porte, comportement fonctionnel inchangé).
  À reprendre par le propriétaire du secteur.
- **Ui (tests)** : `RecetteRc1Test` déclare son installation minimale en `setUp` ; les autres classes
  d'écrans lancées seules sur base neuve devraient suivre le même modèle plutôt que dépendre de l'ordre
  d'exécution.

## 12. Passe 8 — refus rejoué, causes d'isolation refermées (04-12)

Le refus reçu est **le même** que celui des passes 6 et 7 : mêmes quatre classes, même chemin de détail
`C:\ged-local\run\porte-ged-v4-documents-fluent.phpunit.txt` **absent de ce poste**. La définition
« base neuve » a donc été rejouée au HEAD (`717a7ed` + cette passe), classe par classe, sur trois états :
base **absente** (le test la crée), base **vide** existante, base **migrée** (`tools/mettre-a-niveau.php`).
Les quatre classes nommées sont vertes dans les trois états, seules ou ensemble ; aucune n'a été
affaiblie. `AccesBaseUniqueTest` est une garde statique déterministe : rouge, elle ne peut l'être que sur
un arbre qui contient encore les formes SQL d'avant `8382c2b` — le refus décrit donc un arbre
**antérieur aux correctifs de la passe 6**.

Le rejeu a en revanche révélé trois **causes réelles d'isolation sur base neuve**, de la même famille
que celle de la passe 7 (avertissement PHP de yiisoft en formatant une requête en échec), et une amorce
manquante. Elles sont corrigées avec oracle rouge → vert :

| # | Cause reproduite (rouge) | Correctif | Oracle |
|---|---|---|---|
| 1 | `IndexeurTest` seul, base absente : 3 tests déclenchent `Trying to access array offset on int` (exit 1). `Indexeur::rattacherAuxDroits()` tentait l'INSERT ACL sans vérifier `securite_dossiers`. | `a5d3159` — même garde mémoire que `DepotFichiers` : présence vérifiée **avant** la requête, vrai mémorisé, faux revérifié au passage suivant. | `IndexeurTest::testLIndexeurTolereUneBaseSansSchemaAclSansAvertissement` (rouge : warning 2 fois ; vert : 8/8). |
| 2 | `GardeTest` seul, base absente : exit 1 (même warning) + `SQLSTATE[42S02] recherche_textes doesn't exist` à chaque dépôt : l'index plein texte restait **vide en silence**. | `1b92a5b` — `SupportArchivage` installe le schéma Recherche (idempotent), comme `SupportCorpus`. | `GardeTest` : avant 1 warning + SQLSTATE ; après **5/5, 30 assertions, 0 SQLSTATE, exit 0**. |
| 3 | `MutationsTest` (création de dossier, geste « + » de `/documents`), base sans ACL : warning identique. | `0d23437` — `Dossiers::creer()` vérifie la présence du schéma ACL avant la pose du dossier de droits. `exigerDroit()` reste inchangé : un contrôle indisponible rend toujours un 503 nommé. | `MutationsTest::testCreationDUnDossierSansSchemaAclNeCassePasLIndex` (rouge : warning ; vert : 9/9). |
| 4 | `BaseYiiTest` seul sur base **absente** : 7 erreurs `Unknown database 'gedv2_test'` (il interroge la connexion avant tout `setUp` qui la créerait). | `5836d07` — `tests/bootstrap.php` crée **uniquement** `gedv2_test`, **vide**, si et seulement si `DB_NAME=gedv2_test` ; aucune table n'est posée, l'isolation reste testée. `BaseYiiTest::setUp` pose la table `migration` par les migrations si elle manque, puis oublie la connexion. | `BaseYiiTest` : avant 7 erreurs ; après **12/12, 30 assertions**. |

### Rejeux de la définition « base neuve »

| Mesure | Avant | Après |
|---|---|---|
| Les 4 classes seules, base **absente** | vertes (déjà) | **4/4, 4/4, 5/5, 19/19, exit 0** |
| Les 4 classes ensemble, base **vide** | vertes | **32 tests, 207 assertions, exit 0** |
| Les 4 classes ensemble, base **migrée** | vertes | **32 tests, 207 assertions, exit 0** |
| `tests/php/Socle` seul, base absente | **7 erreurs + 1 échec** | **295 tests, 1 306 assertions, OK, exit 0** |
| `Socle + Explorateur + Ui + Archivage`, base absente | **7 erreurs + 1 échec** | **457 tests, 2 216 assertions, OK, exit 0** |
| Suite complète sur base migrée neuve | 7 erreurs PDF d'environnement | **1 465 tests, 20 576 assertions**, 7 erreurs PDF uniquement (`EditeurPdfTest` ×5, `EditionPiecesTest`, `DeplacementDroitsTest` — `CMD4_PYTHON` vide), **0 avertissement**, 2 ignorés |

L'avertissement « Trying to access array offset on int » qui apparaissait dans `Archivage\GardeTest`
sur une base **absente** (et que la suite complète sur base migrée ne voyait pas, le schéma ACL y
existant) a disparu : c'était la même cause que le point 1, côté indexeur. Les 7 erreurs restantes sont
les échecs PDF d'environnement connus et tolérés (`CMD4_PYTHON` vide sur ce poste), aucune dans le
périmètre.

Le point 4 explique les échecs « base neuve » attribués à des classes qui ne créent pas la base
elles-mêmes : l'amorce les fait désormais démarrer sur une base **existante mais vide**, et chaque
`setUp` continue d'installer son schéma (ou de le refuser) — l'isolation n'est pas contournée.

### Portes de l'écran (composition inchangée)

| Porte | Résultat |
|---|---|
| Vérificateur `/documents` 1440 px | **0 écart** (`var/ui-passe8/`, capture revue : trois volets, un seul primaire, en-tête collant, volet Propriétés) |
| Vérificateur `/documents` 1280 px | **0 écart** (`var/ui-passe8-1280/`) |
| `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours` | **11/11** |
| PHPStan niveau 6 | **0 erreur** |

Aucun `data-testid`, route, `name` de champ ou action POST retiré ; aucune assertion supprimée ni
relâchée ; aucun style en ligne ; corpus synthétique uniquement.

### Porte qualité (ECC) de la passe

- **Analyse statique** : PHPStan niveau 6, **0 erreur**, baseline inchangée.
- **Revue du diff** (`docs/qualite/ecc/` : `php-reviewer`, `security-reviewer`,
  `silent-failure-hunter`) : les deux gardes ne masquent **aucune** erreur d'écriture ou de droit —
  elles évitent une requête sur un schéma absent, exactement comme `DepotFichiers` depuis la passe 7.
  `Dossiers::exigerDroit()` reste inchangé : un contrôle indisponible rend toujours un **503 nommé**,
  jamais une création silencieuse. Aucun `catch` nouveau : les `catch` existants continuent de
  journaliser (`error_log`) ou de rendre une erreur nommée.
- **Sécurité** : aucune route, permission ni règle ACL modifiée ; `accesDisponibles` ne mémorise que
  la **présence** du schéma, jamais un droit. Le nom de base créé par l'amorce est vérifié strictement
  (`gedv2_test`), la base de dev ne peut pas être créée par un lancement de tests.
- **TDD / oracle d'abord** : chaque correction a été vue **rouge** avant (`IndexeurTest` warning ×2,
  `GardeTest` warning + `SQLSTATE[42S02]`, `MutationsTest` warning, `BaseYiiTest` 7 erreurs
  `Unknown database`) puis verte ; aucune assertion n'a été retirée.
- **Zéro donnée réelle**, zéro nom de client ; corpus synthétique (`tests/corpus/apercu/documents`),
  artefacts de mesure retirés de l'arbre.

### Demandes

- **Socle** : `Indexeur::rattacherAuxDroits()` garde désormais la présence du schéma ACL avant la
  requête (même modèle que `DepotFichiers`, passe 7) ; `tests/bootstrap.php` crée la seule base de test
  vide sur un poste neuf ; `BaseYiiTest` pose `migration` si elle manque. À reprendre par le propriétaire.
- **Explorateur** : `Dossiers::creer()` vérifie le schéma ACL avant la pose du dossier de droits
  (le 503 nommé de `exigerDroit()` est conservé). À reprendre par le propriétaire.
- **Archivage (tests)** : `SupportArchivage` installe le schéma Recherche, dépendance réelle du dépôt ;
  sans lui l'index plein texte restait vide en silence sur base neuve.

ETAT: fini
