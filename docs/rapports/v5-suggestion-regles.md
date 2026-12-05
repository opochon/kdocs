# Lot v5-suggestion-regles — suggérer, corriger, apprendre

Date : 2026-12-05 · Agent : DeepCode (correcteur, OPO) · Branche : `ged/v5-suggestion-regles`
Secteur principal : Classement · Écrans touchés : À traiter, Fiche document, Métadonnées (règles).

## Demande d'Olivier

« Avant, on proposait : je suggère ceci. Si la suggestion est mauvaise, la personne corrige ; ça
devient une règle de classement. Le client Tartampion, le sujet ABC : c'est Tribunal, pas
Fournisseur. On aide à l'apprentissage, et on propose étiquette et catégorie. »

## Ce qui est livré

### 1. Suggestion visible et motivée

- Bloc **« Suggéré »** dans À traiter : Catégorie (type), Dossier et Étiquettes en puces, chacun avec
  sa raison courte :
  - `règle : émetteur Tartampion SA + mot « tribunal »` ;
  - `habitude : 4 pièces de Tartampion SA classées ainsi` ;
  - `contenu : « facture »` ;
  - `IA : confiance 92 % + …`.
- Validation en un clic / Entrée (comportement existant conservé) ; chaque étiquette suggérée peut
  être retirée d'un clic ; ajout d'étiquette avec autocomplétion (`datalist`) sur les étiquettes du
  fonds.
- Le même bloc est affiché en lecture sur la **Fiche document** quand la pièce est `a_controler`.
- L'écran « Bilan d'import » n'existe pas encore dans le dépôt : le composant est prêt à le recevoir
  (demande Interface).

### 2. Une correction devient une règle explicite

- Dès qu'une valeur suggérée change, le dialogue **« Retenir comme règle ? »** s'ouvre (JavaScript
  natif, `public/assets/js/ui/suggestion-regles.js`) : case cochée par défaut, condition
  `émetteur = <émetteur de la pièce>`, motif `le texte contient …` pré-rempli avec le mot le plus
  discriminant réellement lu (valeur corrigée, type de la nomenclature, numéro de référence, puis mot
  rare), résultat = valeur corrigée.
- Enregistrement par `Correspondances` dans `.ged/correspondances.json`, avec `id`, `auteur`,
  `cree_le`. La règle s'applique immédiatement aux pièces suivantes (ingestion) et **ré-propose sans
  ranger** les pièces encore `a_controler` (`Reproposition`) : le `.meta.json` et l'index changent,
  le fichier ne bouge pas, le statut reste `a_controler`.
- Étiquettes ajoutées **et retirées** : une règle de retrait gagne sur l'habitude d'étiquette.
- La correction continue d'alimenter `Habitudes` et `Apprentissage` (aucun chemin retiré).

### 3. Priorité et sûreté

- Ordre : **règle explicite de l'utilisateur > habitude > apprentissage > IA**. Une règle
  conditionnée par l'émetteur n'est évaluée qu'après lecture de l'émetteur.
- Une règle n'est **jamais appliquée à une pièce déjà classée** : seules les pièces `a_controler`
  sont ré-proposées ; l'essai sur le fonds est à blanc et se contente de compter.
- Un dossier dérivé n'est pas imposé au dépôt : seul un dossier corrigé explicitement l'est, pour
  qu'une correction de type ne range jamais la pièce dans l'ancien dossier.

### 4. Écran Administration › Métadonnées › Règles de classement

- Liste : condition, résultat, auteur, date, nombre de pièces touchées, état (active / désactivée le
  JJ.MM.AAAA).
- **Modifier**, **Désactiver** (daté, avec auteur : jamais de DELETE SQL, jamais de suppression de la
  règle), **Réactiver**, **Tester sur le fonds** (essai à blanc avec décompte).
- Les habitudes restent dans l'onglet voisin « Règles de rangement ».

## Compatibilité

- Le format `{champ, algorithme, motif, valeur, insensible}` reste lu tel quel. Les nouveaux champs
  (`emetteur`, `action`, `id`, `auteur`, `cree_le`, `desactive_le`) sont facultatifs.
- `dossier` et `suggestions` sont ajoutés à la proposition du classeur ; `tests/contrats` et
  `ClasseurGedTest` vérifient toujours la **liste complète** des clés (aucune assertion retirée).
- Aucun type ajouté à la nomenclature d'Olivier : le type `Tribunal` du scénario est déclaré par le
  fonds de test seulement.

## Preuves

### Oracles rouges avant code, puis verts

- `tests/php/Classement/SuggestionReglesTest.php` (8 tests, 55 assertions) :
  - correction Fournisseur → Tribunal avec mot `tribunal` ⇒ règle créée (`emetteur`, `motif`,
    `valeur`, auteur, date, état) ;
  - pièce 2 de Tartampion contenant `tribunal` ⇒ `Tribunal`, source `correspondance`, raison
    `règle : émetteur Tartampion SA + mot « tribunal »` ;
  - pièce 3 sans le mot ⇒ non touchée ;
  - règle explicite > habitude ;
  - retrait d'étiquette ⇒ règle `retirer`, gagne sur l'habitude ;
  - désactivation datée ⇒ règle conservée, plus appliquée ;
  - ré-proposition d'une pièce `a_controler` sans déplacement ni validation ;
  - essai à blanc ⇒ compte 1, ne modifie rien.
- `tests/php/Ui/SuggestionReglesEcranTest.php` (9 tests, 53 assertions) :
  - bloc Suggéré et ses trois raisons ; dialogue pré-rempli et coché ; autocomplétion ;
  - écran des règles (onglet, tableau, condition, auteur, compteur) ;
  - désactivation datée ; test à blanc ; route POST `/metadonnees/regle-classement` ;
  - correction validée avec `retenir_regle` ⇒ 2 règles (type + dossier) et pièce validée ;
  - **passe 2** : étiquette suggérée retirée puis `retenir_regle` ⇒ une règle `retirer` avec
    émetteur, valeur et auteur ; elle retire l'étiquette des pièces suivantes même si une
    habitude « Urgent » existe (chemin complet `ATraiter::valider`, pas seulement le domaine).

### Suites

- `php -d xdebug.mode=off vendor/bin/phpunit tests/php/Classement tests/contrats` :
  **340 tests, 1 325 assertions, 2 sautés**, vert.
- `php -d xdebug.mode=off vendor/bin/phpunit tests/php/Ui` : **170 tests, 902 assertions**, les
  oracles du lot verts. Deux échecs **pré-existants et hors lot** de `DepotPartoutTest` sur
  `rename()` Windows (`Accès refusé`, code 5) ; même cause sur la baseline.
- Playwright `tests/e2e/a-traiter.spec.ts` : **7/7** (dont bloc Suggéré + dialogue de règle, et accès
  à Métadonnées › Règles de classement).
- PHPStan niveau 6 sur `src/Classement` : **0 erreur**.

### Banc et non-régression

- `php tools/banc/mesurer-classement.php classement-bruite --ia-simule` :
  **65 documents, 54 validés seuls (83,1 %), 0 type faux, 0 date fausse, 0 « Autre » validé**.
  8 émetteurs faux de forme `AG`/`SA` (porte V2-03 « NON FRANCHIE » pour cette raison seulement) :
  ce sont les écarts de canonicalisation antérieurs au lot, identiques sur la baseline.
- Même banc rejoué sur un worktree propre de `a0fdb5c` (baseline, sans ce lot) : **chiffres
  identiques** (54 validés seuls, 0 type faux, 0 date fausse, mêmes 8 écarts de forme AG/SA).
  ⇒ aucune régression de type, émetteur ou date imputable au lot.
- `courrier-100p` n'a pas pu être rejoué : ses pièces découpées ne sont pas dans le dépôt ; le banc
  demande d'abord `tools/banc/mesurer-decoupe.php courrier-100p`. Le corpus `classement-bruite`
  couvre les 12 types et sert de porte de non-régression.

### Captures comparées aux maquettes

- `var/ui/v5-suggestion-a-traiter.png` : un seul en-tête, un seul menu, bloc Suggéré compact, un seul
  bouton primaire, actions à gauche sous le titre.
- `var/ui/v5-suggestion-regles.png` (vide) et `var/ui/v5-suggestion-regles-plein.png` (deux règles) :
  onglet actif, tableau sans saisie dans les lignes, condition et résultat lisibles en entier.
- Écarts corrigés pendant la passe : cellules de règle tronquées (`Tartampio…`) → `white-space:
  normal`, largeur minimale et infobulle.

### Passe 2 — rejeu indépendant (05.12, DeepCode)

Tout le lot a été rejoué sans rien réécrire du code livré ; une seule preuve manquait et a été
ajoutée (retrait d'étiquette par le chemin complet de validation, commit `cd606a0`).

- `phpunit tests/php/Classement/SuggestionReglesTest.php tests/php/Ui/SuggestionReglesEcranTest.php` :
  **17 tests, 108 assertions, vert** (8 domaine + 9 écran).
- `node tools/ui/verifier-ecrans.mjs --ecrans "/a-traiter,/metadonnees?onglet=regles-classement"` :
  **0 écart R1–R13** aux deux écrans, 1440 px ; captures `var/ui/a_traiter.png` et
  `var/ui/metadonnees_onglet_regles_classement.png` ouvertes et comparées : un seul en-tête, un seul
  menu commun, bloc Suggéré compact, un seul bouton primaire, aucun champ dans les lignes du tableau.
- Playwright `tests/e2e/a-traiter.spec.ts` : **7/7**.
- PHPStan niveau 6 sur tout `src` (et non seulement `src/Classement`) : **0 erreur**.
- Banc `classement-bruite --ia-simule` : chiffres ci-dessus reproduits à l'identique ; la preuve
  suivie `recette/preuves/classement/...` date d'un lot antérieur et n'a pas été modifiée
  (l'écart AG/SA n'est pas imputable à ce lot).

### Passe 3 — correction de la porte d'acceptation (05.12, DeepCode)

Refus reçu : PHPStan en erreur. La cause était unique : le shape PHPDoc de
`Ged\Contrats\Classeur::proposer()` n'avait pas suivi l'ajout de `dossier` et `suggestions`
(déjà livré et déjà vérifié par `tests/contrats/ClasseurContrat.php`), d'où **14 erreurs niveau 6**
dans `Pilote`, `ATraiter` et `Document`.

- `src/Contrats/Classeur.php` : le shape déclare `dossier:?string` et
  `suggestions:list<array<string, mixed>>` — aucun changement de comportement, le contrat décrit
  désormais ce que l'implémentation rend et ce que les tests exigent.
- `src/Classement/PropositionDocument.php` : `suggestions` ajouté au shape de `depuisLigne()`.
- `src/Ingestion/Pilote.php`, `src/Ui/{ATraiter,Document}.php` : lecture directe des clés
  désormais garanties (plus de `is_array()` / `?? []` que PHPStan prouvait inutiles) ; docblock
  `@return list<string>` sur `ATraiter::etiquettesConnues()` et `array_values()` redondant retiré.
  Le `?? null` défensif de `$metaAvant` (données du `.meta.json`, non typées) est conservé.
- Aucun test affaibli, aucune assertion retirée.

Preuves après correction :

- `php vendor/bin/phpstan analyse --no-progress --memory-limit=2G --error-format=raw` : **0 erreur**
  (exactement la commande de la couche 8 du harness, sur tout `src`).
- `phpunit` ciblé (`SuggestionReglesTest`, `SuggestionReglesEcranTest`, `tests/contrats`) :
  **27 tests, 178 assertions, vert**.
- Playwright `tests/e2e/a-traiter.spec.ts` : **7/7** (rejoué).
- `node tools/ui/verifier-ecrans.mjs --ecrans "/a-traiter,/metadonnees?onglet=regles-classement"` :
  **0 écart** ; captures `var/ui/a_traiter.png` et `var/ui/metadonnees_onglet_regles_classement.png`
  rouvertes et comparées (un seul en-tête, un seul menu, bloc Suggéré compact, un seul primaire).
- Banc `classement-bruite --ia-simule` rejoué : **65 documents, 54 validés seuls (83,1 %), 0 type
  faux, 0 date fausse, 8 écarts de forme AG/SA** (porte NON FRANCHIE pour cette seule cause
  antérieure) — chiffres identiques à la passe 1 ; la preuve suivie n'a pas été réécrite.


## Fichiers

- Domaine : `src/Classement/{Correspondances,Corrections,ReglesCorrection,Reproposition,
  ReglesClassement,ClasseurGed,PropositionDocument}.php`.
- Écrans : `src/Ui/{ATraiter,Document}.php`, `templates/ecrans/{a-traiter,document,metadonnees}.twig`,
  `public/assets/js/ui/suggestion-regles.js`, `public/assets/css/fluent-ged.css` (bloc localisé).
- Branchements minimaux signalés : `src/Ingestion/Pilote.php`, `src/Socle/{EcranMetadonnees,Module}.php`,
  `src/Securite/DroitsRoutes.php`.
- Tests : `tests/php/Classement/SuggestionReglesTest.php`,
  `tests/php/Ui/SuggestionReglesEcranTest.php`, `tests/e2e/a-traiter.spec.ts`,
  `tests/contrats/ClasseurContrat.php`, `tests/php/Classement/ClasseurGedTest.php`.
- Contrat (passe 3, shape seulement) : `src/Contrats/Classeur.php`.

## Porte qualité (ECC)

- **php-reviewer** : séparation domaine / écran respectée ; aucun écran ne recompose une proposition
  (source unique `PropositionDocument`) ; aucun style en ligne ; un composant réutilisable
  (`.suggestion`) ; aucune nouvelle couleur, uniquement les jetons Fluent.
- **security-reviewer** : route POST sous CSRF et permission `application:administrer` ; aucun
  identifiant ni chemin client utilisé pour écrire hors du fonds ; désactivation datée, aucun DELETE
  SQL ; le contenu des règles est borné par `Correspondances::normaliser`.
- **silent-failure-hunter** : chaque échec est nommé et tracé (`error_log`) sans bloquer la
  validation ; une règle invalide est refusée avec cause ; une pièce illisible n'interrompt pas la
  ré-proposition des autres ; `Reproposition` n'écrit jamais dans une pièce déjà classée.
- **TDD** : oracles écrits rouges avant code (domaine puis écrans), verts après ; aucune assertion
  retirée.

## Demandes hors secteur

- **Vue d'ensemble** : ~~déclarer `dossier` et `suggestions` dans le shape de
  `Ged\Contrats\Classeur::proposer()`~~ **fait en passe 3** (shape aligné sur l'implémentation et
  sur `tests/contrats/ClasseurContrat.php`, sans changement de comportement).
- **Ingestion** : recopier `suggestions` dans `Amelioration` et `EditionPieces` (le chemin Pilote est
  fait).
- **Interface** : brancher « Bilan d'import » sur le bloc Suggéré quand l'écran existera.

### Passe 4 — porte d'acceptation PHPStan et heure suisse (05.12, correcteur)

Refus reçu après la passe 3 : PHPStan en erreur. La cause restante n'était pas dans `src` (déjà vert),
mais dans les **implémentations de test** du contrat `Ged\Contrats\Classeur` : six classes anonymes
ou fausses (`tests/e2e/preparer-archivage.php`, `preparer-droits.php`,
`tests/php/Classement/EvaluationClassementTest.php`, `tests/php/Ingestion/EditionPiecesTest.php`,
`tests/php/Ingestion/PiloteTest.php`, `tests/php/Securite/DeplacementDroitsTest.php`) rendaient
encore une proposition sans `dossier`, `suggestions` ni `justifications`. Le shape du contrat ayant
gagné `dossier` et `suggestions` en passe 3, PHPStan niveau 6 signalait ces retours comme incomplets.
`tests/oracles/interface/classer-piece-4.php` testait `$proposition['valide'] ?? false` alors que
`valide` est toujours un booléen.

Correction (aucun test affaibli, aucune assertion retirée) :
- les six fausses propositions rendent maintenant `dossier`, `suggestions` et `justifications`
  (valeurs neutres `null` / `[]`) : elles décrivent tout le contrat, comme l'implémentation réelle ;
- l'oracle lit `$proposition['valide']` directement.

Mesure : `phpstan analyse src tests` sur la baseline `a0fdb5c` = **250 erreurs** (état antérieur),
sur la branche après correction = **238 erreurs**, **0 nouvelle** ; les 12 disparues viennent des
assertions de contrat retypées et des fausses propositions complétées. La commande de la couche 8
(`phpstan analyse`, configuration `phpstan.neon`, `src`) reste **0 erreur**.

Défaut visuel corrigé au passage (test d'abord) : les dates de règles étaient affichées en UTC
(`11:56`) au lieu d'Europe/Zurich (`12:56`). `ReglesClassement::lister()` rend désormais
`cree_le_affiche` / `desactive_le_affiche` par `Ged\Ui\Horodatage` ; le gabarit ne reformate plus.
Oracle `testLaDateDUneRegleEstAfficheeEnHeureSuisse` (rouge avant : clé absente, vert après).

Preuves du rejeu :
- PHPStan : `src tests` 0 nouvelle erreur ; configuration du projet 0 erreur.
- `phpunit tests/php/Classement tests/contrats` : **341 tests, 1 327 assertions, 2 sautés**, vert.
- `phpunit tests/php/Ui` : **170 tests, 902 assertions**, 2 échecs pré-existants `DepotPartoutTest`
  sur `rename()` Windows (Accès refusé, environnement), identiques sur la baseline.
- Playwright `tests/e2e/a-traiter.spec.ts` : **7/7**.
- `verifier-ecrans` sur `/a-traiter` et `/metadonnees?onglet=regles-classement` : **0 écart R1–R13** ;
  captures `var/ui/a_traiter.png`, `var/ui/metadonnees_onglet_regles_classement.png` rouvertes et
  comparées aux captures de référence : structure identique (un seul en-tête/menu, un seul primaire,
  bloc Suggéré, tableau sans champ de saisie), dates de règle en heure suisse.
- Banc `classement-bruite --ia-simule` : **65 documents, 54 validés seuls (83,1 %), 0 type faux,
  0 date fausse, 0 « Autre » validé**, mêmes 8 écarts de forme AG/SA antérieurs ; Docker absent de
  la machine, donc `jouer-banc-paperless.php` (Paperless réel) n'a pas pu être rejoué.
- `CorbeilleTest` : 5 tests / 27 assertions, vert ; aucun DELETE SQL ajouté.

**Modifications minimales hors secteur de la passe 4 (signalées)**
- `tests/e2e/preparer-archivage.php`, `tests/e2e/preparer-droits.php`,
  `tests/php/Ingestion/{EditionPiecesTest,PiloteTest}.php`,
  `tests/php/Securite/DeplacementDroitsTest.php`, `tests/oracles/interface/classer-piece-4.php` :
  retour de `proposer()` complété pour le contrat (aucune modification de comportement testé).
- `src/Classement/ReglesClassement.php`, `templates/ecrans/metadonnees.twig` : affichage de la date
  en Europe/Zurich (dans le périmètre Classement).

## Limites assumées

- L'essai à blanc d'une règle parcourt au plus 5 000 pièces (borne de sécurité) et ne remplace pas un
  reclassement complet du fonds, qui reste un outil séparé à blanc.
- Les 8 écarts de forme AG/SA du banc `classement-bruite` sont antérieurs au lot et identiques sur la
  baseline ; ils concernent la canonicalisation d'émetteur, pas les règles de correction.

ETAT: fini
