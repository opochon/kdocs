# Lot v4-coherence — une seule vérité du classement et des garde-fous de confiance

Date : 2026-12-04 · Agent : DeepCode (correcteur, trigramme OPO) · Juge : Claude Code.
Secteurs touchés : Classement (source unique), Interface (écrans, JS), Jonctions (API), Recette (seuils).
Passe 2 : rejeu de la porte, correction du tableau de bord (miniature 404) et de l'écart R4 d'À traiter,
mesure exacte de la cause du seuil C.
Passe 3 : suppression des deux chargements de schéma yiisoft/db qui faisaient échouer le seuil C de
temps (RBAC ~2,1 s et `/workflows` ~2,6 s par requête), sans changer un refus ni un écran ; C passe à
0 écart et 946 ms max sur les 16 écrans du rail.

## Le défaut constaté

Sur l'instance, **le même document** apparaissait avec deux types différents : « Décision » dans
« À traiter », « Facture » dans le widget « À classer » de l'accueil. Cause mesurée : l'index peut
retarder sur ses colonnes (`documents.type`, `emetteur`, `date_document`) alors que le `.meta.json`
écrit à côté du fichier — qui *fait foi* par contrat — porte la vraie proposition. Chaque écran
lisait une source différente : À traiter le `.meta.json`, le widget et l'API les colonnes d'index, la
fiche un troisième chemin. Deuxième défaut : « Valider » acceptait une pièce sans date ni émetteur.

## Ce qui a été fait

### 1. Une seule méthode serveur de proposition

`src/Classement/PropositionDocument.php` — `PropositionDocument::depuisLigne(array $ligne)` rend
**la** proposition : `type`, `emetteur`, `date`, `titre`, `dossier` (rangement prévu), `score`
(0..1), `confiance` (%), `raison`, `source`, `preuve`, `statut`, `manques`. Le `.meta.json` fait
foi ; la colonne d'index n'est qu'un repli si la métadonnée manque. Aucune valeur n'est inventée :
type vide reste vide, date absente reste vide (rangement `Sans_date`), émetteur vide donne
`Emetteur_a_identifier`, et les manques sont nommés.

Branchée partout, sans recalcul d'écran :

| Point d'entrée | Fichier | Ce qui change |
|---|---|---|
| À traiter | `src/Ui/ATraiter.php` | `ligne()` lit la proposition ; le gabarit affiche `courant.dossier` au lieu de recomposer année/type/émetteur |
| Widget « À classer » | `src/Ui/Widgets.php` | `documentAClasser()` lit la même proposition ; `champs.*` et un bloc `proposition` en viennent |
| Fiche document | `src/Ui/Document.php` | type, émetteur, date, dossier et `proposition` viennent de la source unique |
| API REST | `src/Jonctions/Catalogue.php` | la fiche ajoute `proposition` et aligne `type`/`emetteur`/`date`/`dossier` sur elle |

### 2. Garde-fou de validation

Serveur (`ATraiter::valider()`) **et** écran (Twig + `ged.js` + `widgets.js`) :

- « Valider » est refusé si la date manque ou si l'émetteur manque. Le refus est nommé :
  « validation refusée — date requise : … ; émetteur requis : … ». Sur l'écran, un message
  `data-testid="refus-validation"` (widget : `widget-refus-<id>`) s'affiche et le champ fautif prend
  le focus ; la route répond 422 avec la même cause.
- L'utilisateur peut cocher **« Sans date »** (`sans_date`) ou **« Émetteur inconnu »**
  (`emetteur_inconnu`) : la validation passe, l'exception est inscrite dans le `.meta.json` sous
  `exceptions_validation` (`{champ, motif, auteur, le}`) et **tracée au journal d'audit**
  (`validation_exception`, acteur nommé). Les deux cases sont visibles dans À traiter et dans le
  widget.

### 3. Seuils de mise en production

`tools/recette/seuils.php` — une commande, un tableau, un JSON (`var/recette/seuils.json`), code de
sortie `1` dès qu'un seuil échoue (`0` = tous mesurés et passés, `2` = erreur d'outil) :

- **A** : ≥ 50 % classés seuls sans erreur grossière, lu du dernier rapport du banc
  (`docs/rapports/banc-paperless.json` sinon `.md`). Rapport absent/illisible ou erreur grossière
  non publiée → `non_mesure`, jamais `réussi`.
- **B** : 0 document validé sans date ni émetteur (requête sur la base, exceptions explicites
  `exceptions_validation` exclues).
- **C** : 0 écart R1..R9 sur tous les écrans du rail, lu de la sortie du vérificateur, et rendu
  ≤ 1 500 ms (`duree_ms` ajouté au rapport du vérificateur = navigation → `load`).

Documentation : `docs/recette/SEUILS.md` (commande, seuils, schéma JSON, exceptions, compte de mesure
`mesure-ecrans@` pour `/archives`, cause mesurée du temps).

## Passe 2 — ce qui restait et ce qui a été corrigé

### a. Tableau de bord : aucune miniature morte (404)

Le parcours `tableau-de-bord.spec.ts` échouait (3 tests sur 6) sur des erreurs console
`404 /documents/42/miniature`. Cause : la ligne d'index d'une pièce d'un **autre fonds** (déposée par
l'oracle « À traiter » dans `var/oracles/interface/documents`, puis laissée par la remise à zéro de
l'index) gardait une vignette fabriquée dans `.apercu/`. `Widgets::miniature()` n'examinait que la
vignette, pas le fichier ; la route `GET /documents/{id}/miniature` résout, elle, la pièce par son
`.meta.json` **voisin** sous la racine courante et répondait 404.

- `Widgets::miniature()` vérifie désormais le fichier **et** son `.meta.json` sous la racine courante
  (chemin fourni par la ligne ou relu dans l'index pour les widgets « Récents » et « Favoris ») ; à
  défaut, le widget n'annonce aucune URL et affiche son cadre « aperçu indisponible ».
- `tests/e2e/preparer-ecrans.php` marque `absent_depuis` (jamais de suppression) les lignes d'index
  dont le fichier n'est pas sous le fonds du parcours : le dossier fait foi, la pièce n'appartient
  pas à cet écran.
- Oracle PHP `tests/php/Ui/WidgetsMiniatureTest.php` : rouge avant (URL annoncée alors que le fichier
  a disparu), vert après. `tableau-de-bord.spec.ts` : **6/6**.

### b. À traiter : écart R4 mesuré puis corrigé

Avec une pièce dont la proposition est incomplète, le message « Champs manquants : … » (un `<p>`
insécable dans le pied) poussait le bouton « Passer » de **10 px hors du volet**. Le vérificateur le
mesurait en R4. Correction CSS ciblée (`public/assets/css/ged.css`) : le message prend sa propre
ligne au-dessus des trois gestes (`.pied-validation` en `flex-wrap`, message en `flex: 1 1 100%`).
Vérificateur : **0 écart** sur les trois écrans du lot.

### c. Vérificateur : une mesure impossible n'est plus « 0 écart »

Quand une navigation échouait, `verifier-ecrans.mjs` rendait `ecarts: []` et `total: 0` : une absence
de mesure se lisait comme une conformité. Elle produit désormais un écart nommé
(`MESURE impossible`), compte dans `total`, et le code de sortie n'est plus 0. Démontré rouge
(URL invalide → 1 écart, code 1) puis vert (0 écart, code 0).

### d. Seuil B : les pièces validées des tests portent date et émetteur

`tests/php/Ui/VersionFichierTest.php` déposait des pièces `valide` sans date ni émetteur, qui
restaient dans `gedv2_test` et faisaient échouer B au passage suivant. Le jeu d'essai porte désormais
`emetteur` et `date` : B reste mesuré sur des données réalistes, sans affaiblir le test de versions.

## Passe 3 — seuil C : les deux chargements de schéma par requête supprimés

La passe 2 avait mesuré la cause RBAC (~2,1 s par requête) et l'avait renvoyée en demande. La passe 3
la corrige, et découvre une **seconde** cause de même nature sur `/workflows` (~2,6 s), qui aurait
laissé C rouge même après la première correction. Principe commun : la présence d'une table se lit par
**une** requête `information_schema`, pas par le chargeur de schéma de yiisoft/db, dont le Manager RBAC
et les écrans Workflows n'utilisent aucune métadonnée.

### a. RBAC : `MigrationDroits::managerRbac()` (~2,1 s → ~13 ms)

`getTableSchema()` était appelé pour les trois tables RBAC ; à froid, chaque appel recharge les
métadonnées (~0,7 s par table, mesuré : 616 / 717 / 710 ms). `managerRbac()` lit désormais la présence
des trois tables en **une** sonde `information_schema.tables` et conserve exactement le même refus
nommé (`droits rbac : table « … » absente (étape « migration des droits ») ; exécutez
tools/mettre-a-niveau.php`). Une panne de base remonte telle quelle : seule l'**absence** est traduite.

| Mesure (compte RBAC `mesure-ecrans@`, `APP_ENV=test`) | Avant | Après |
|---|---:|---:|
| `/a-traiter` | 2 699 ms | **335 ms** |
| `/tableau-de-bord` | 2 356 ms | **372 ms** |
| `/documents/3` | 2 140 ms | **381 ms** |

Oracle : `tests/php/Securite/ManagerRbacPresenceTest.php` (2 tests) — les trois tables rendent un
`ManagerInterface` ; une table renommée absente est refusée **en la nommant**, avec l'étape et le geste
de réparation. L'ancien code passait ce test : c'est la mesure de temps, pas le test, qui était
rouge avant (2 129 / 2 182 / 1 995 ms documentés en passe 2).

### b. Workflows : `Ecran` et `Moteur` (~2,6 s → ~0,35 s)

Les deux appelaient `getSchema()->getTableSchema($table, true)` — le `true` **rafraîchit** le schéma à
chaque requête, donc même le cache persistant n'aidait pas. Un seul point de vérité désormais,
`Workflows\Schema::tablesPresentes(ConnectionInterface $db)` (une sonde `information_schema`), appelé
par l'écran et par le moteur ; le comportement « schéma absent → l'écran le dit, jamais une erreur
muette » est inchangé.

Oracle : `tests/php/Workflows/SchemaPresenceTest.php` (2 tests, **rouge avant** : méthode absente) —
les trois tables présentes sont vues ; une table renommée absente rend `false`. Mesure : `/workflows`
2 639 → **347 ms**.

### c. Ce sont des modifications minimales hors secteur, signalées

`src/Securite/MigrationDroits.php` appartient au secteur Droits/Sécurité, `src/Workflows/*` au secteur
Workflows. Le seuil C de ce lot porte sur **tout le rail** : sans ces deux corrections, il restait
rouge pour une cause serveur mesurée. Les modifications sont bornées à la vérification de présence,
sans changement de contrat, de route, de droit ni de message ; chaque secteur garde son oracle et peut
les réviser. Aucun test n'a été affaibli.

## Écarts R1..R9 avant / après (les écrans du lot)

Mesurés par `node tools/ui/verifier-ecrans.mjs`, compte `testeur@gedv2.test` :

| Écran | Passe 1 | Passe 2 (avant correction) | Après | Durée (2ᵉ mesure, ms) |
|---|---:|---:|---:|---:|
| `/a-traiter` | 0 | **1** (R4, 10 px) | **0** | 837 |
| `/tableau-de-bord` | 0 | 0 | **0** | 456 |
| `/documents/3` | 0 | 0 | **0** | 932 |

Les durées varient avec la charge de `php -S` (mesures vues entre 0,4 s et 2,8 s pour les mêmes
écrans) ; la mesure de référence sous charge reste la couche 6 du harness. Captures : `var/ui/*.png`.
Aucun `data-testid`, route, `name` de champ ni action POST n'a été supprimé ou renommé ; les seules
clés ajoutées sont `sans_date`, `emetteur_inconnu`, `refus-validation`, `proposition-incomplete`,
`exception-sans-date`, `exception-emetteur-inconnu` (et `widget-*` équivalents).

## Seuils mesurés (sorties réelles, passes 2 et 3)

Commande :

```bash
DB_NAME=gedv2_test APP_ENV=test GED_UI_COMPTE=mesure-ecrans@gedv2.test \
GED_UI_MOT_DE_PASSE='MotDePasse-Test-2026!' \
php tools/recette/seuils.php --base=http://127.0.0.1:8871
```

| Id | Seuil | Passe 2 | Passe 3 | Verdict |
|---|---|---|---|---:|
| A | ≥ 50 % classés seuls, sans erreur grossière | 6,9 % (banc Paperless) | 6,9 % (inchangé) | **échec (métier)** |
| B | 0 document validé sans date ni émetteur | 0 document | 0 document | **réussi** |
| C | 0 écart R1..R9 sur le rail, rendu ≤ 1 500 ms | 0 écart ; max 5 527 ms | 0 écart ; **max 946 ms** | **réussi** |

Code de sortie : **1** en passe 3 (A seul échoue désormais ; B et C passent). A échoue pour la raison
métier connue : le banc Paperless publie 6,9 % de validations seules, très loin des 50 % exigés, et ne
publie pas encore le nombre de validations fausses isolé. Ce n'est pas un défaut de la commande : elle
mesure juste et sort en erreur tant qu'un seuil manque.

C mesure **0 écart sur les 16 écrans** et 946 ms au maximum (seuil 1 500 ms), avec le compte réel
porteur du rôle RBAC. La cause de temps de la passe 2 est traitée en passe 3 (voir ci-dessus) ; la
mesure est faite en `APP_ENV=test`, où le cache de schéma persistant est volontairement désactivé,
donc dans les conditions les plus défavorables.

## Tests lancés

| Commande | Résultat |
|---|---|
| `phpunit tests/php/Classement/PropositionDocumentTest.php tests/php/Ui/CoherenceClassementTest.php` | **7 tests, 47 assertions, vert** (rouges avant le code : widget « Facture » vs À traiter « Décision », route 303 au lieu de 422, pièce validée malgré le manque) |
| `phpunit tests/php/Ui/WidgetsMiniatureTest.php` | **1 test, 6 assertions, vert** (rouge avant : miniature annoncée alors que le fichier avait disparu) |
| `phpunit tests/php/Ui` | **100 tests, 525 assertions, vert** |
| `phpunit tests/php/Classement` | **279 tests, 1 014 assertions, vert** (1 sauté) |
| `phpstan analyse` (niveau 6, `--memory-limit=2G`) | **0 erreur** |
| `playwright test tests/e2e/a-traiter.spec.ts --project=parcours` | **4/4 vert** (dont « même proposition widget / À traiter », index volontairement divergent) |
| `playwright test tests/e2e/tableau-de-bord.spec.ts --project=parcours` | **6/6 vert** (avant la passe 2 : 3 échecs sur des 404 de miniatures) |
| `node tools/ui/verifier-ecrans.mjs --ecrans /a-traiter,/tableau-de-bord,/documents/3` | **0 écart, total 0** |
| `node tools/ui/verifier-ecrans.mjs` avec une URL invalide | **1 écart « MESURE impossible », code 1** (avant : 0 écart, code 0) |
| `php tools/recette/seuils.php …` | tableau + JSON écrits ; **code 1** (A et C en échec, B réussi) |
| `phpunit tests/php/Ui/VersionFichierTest.php` | **2 tests, 9 assertions, vert** |
| `phpunit tests/php/Securite/ManagerRbacPresenceTest.php` | **2 tests, 6 assertions, vert** (passe 3 : le refus nommé est conservé) |
| `phpunit tests/php/Workflows/SchemaPresenceTest.php` | **2 tests, 4 assertions, vert** (passe 3, **rouge avant** : méthode absente) |
| `phpunit tests/php/Workflows tests/php/Securite` | **216 tests, 1 471 assertions, vert** |
| `phpunit tests/php/Ui tests/php/Classement` | **379 tests, 1 539 assertions, vert** (1 sauté) |
| `phpunit tests/php/Socle/MiseANiveauTest.php` | **7 tests, 34 assertions, vert** (chemin de mise à niveau RBAC) |
| `phpunit tests/php/Jonctions tests/php/Permissions` | **62 tests, 480 assertions, vert** |
| Profil froid `getTableSchema()` (passe 3) | 616 / 717 / 710 ms par table RBAC → **une sonde à 12,7 ms** |
| `verifier-ecrans.mjs` compte RBAC, après sonde | `/a-traiter` 335 ms · `/tableau-de-bord` 372 ms · `/documents/3` 381 ms · `/workflows` 347 ms ; **0 écart** |
| `php tools/recette/seuils.php …` (passe 3) | **A échec (6,9 %), B réussi (0), C réussi (0 écart, max 946 ms)** ; code 1 |
| `playwright test workflows.spec.ts` | **2/2 vert** (11,4 s ; rejoué seul) |
| `playwright test tableau-de-bord.spec.ts` | **6/6 vert** (rejoué seul ; un premier passage groupé sous la charge de plusieurs agents a dépassé le délai de navigation de 5 s, aucun échec au rejeu) |
| `playwright test a-traiter.spec.ts` | **4/4 vert** (dont « même proposition widget / À traiter ») |

Hors écrans du lot, constaté et non corrigé (autre secteur) : `actions-v2-11.spec.ts` atteint bien
`/a-traiter` mais reçoit « Accès refusé · permission insuffisante ». Le compte `v2-11@gedv2.test` créé
par son préparateur porte `role='admin'` mais **aucune affectation RBAC** ; avec `DROITS_MOTEUR=rbac`,
la garde refuse. Même cause probable pour `ecrans-reels.spec.ts`. La correction (affecter le rôle dans
ces préparateurs) est hors du périmètre du lot.

## Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6 sur `src` — **0 erreur** (aucun ajout à la baseline).
- **php-reviewer** : `declare(strict_types=1)`, classes `final`, types de paramètres/retours,
  aucun SQL concaténé avec une entrée, aucun `var_dump`/`dd()`, pas de style en dur (Bootstrap +
  `fluent-ged.css`). `PropositionDocument` est pur et sans état ; la nouvelle vérification de
  miniature est bornée (existence de fichier, chemin sans `..` ni absolu). Les deux sondes de
  présence (passe 3) ne concatènent que des **noms de tables constants** (`RbacSchema::TABLES`,
  `Schema::TABLES`) et lient les valeurs par `BaseYii::lies()` ; aucune entrée utilisateur.
- **security-reviewer** : la route de validation existante garde ses contrôles (permission
  `documents:traiter`, CSRF) ; les nouvelles cases ne changent ni route ni droit. Les exceptions
  sont bornées dans le `.meta.json` et tracées avec l'acteur nommé. Aucun secret, aucune donnée
  réelle. Le chemin relu pour la miniature est validé (pas de `..`, pas d'absolu). Les sondes de
  présence ne changent aucun contrôle d'accès : même refus nommé d'une table RBAC absente.
- **silent-failure-hunter** : une base illisible pour le seuil B donne `non_mesure` avec la cause ;
  un journal d'audit indisponible est nommé dans le journal d'erreurs PHP et ne défait pas une
  validation déjà écrite ; le vérificateur sans sortie rend C `non_mesure` ; une navigation en
  échec n'est plus comptée comme conformité. Les sondes de présence ne convertissent **que**
  l'absence (`false` rendu par `information_schema`) en refus ; une panne de base remonte telle
  quelle, jamais déguisée en « table absente ». Aucun `catch` vide ajouté.
- **TDD** : les oracles PHP, le parcours E2E du widget, l'oracle de miniature et la mesure R4 ont
  d'abord échoué sur le code d'avant, puis sont passés au vert. Le test de `RecetteRc1Test` qui
  vérifiait l'ancien calcul du rangement a été adapté **sans affaiblir** le comportement vérifié
  (le chemin affiché vient désormais du serveur, toujours sans barre double). Passe 3 :
  `SchemaPresenceTest` était rouge (méthode absente) avant la sonde Workflows ; le seuil C mesuré
  (2 699 ms) était rouge avant la sonde RBAC, il est vert après (335 ms). `ManagerRbacPresenceTest`
  est un garde-fou de comportement (le refus nommé survit à la réécriture).
- **Interdits** : aucun test affaibli, aucune donnée réelle, aucun `git push`.

## Reste / demandes

- **Sécurité / Droits — traité en passe 3 (modification minimale signalée)** : le coût de ~2,1 s par
  requête pour un compte RBAC est supprimé ; `MigrationDroits::managerRbac()` lit la présence des
  trois tables en une sonde `information_schema` (oracle `ManagerRbacPresenceTest`). Le secteur
  Droits/Sécurité peut réviser ce point ; aucun contrat, route, droit ni message n'a changé.
- **Workflows — traité en passe 3 (modification minimale signalée)** : `/workflows` rafraîchissait le
  schéma à chaque requête ; `Schema::tablesPresentes()` fait une sonde unique (oracle
  `SchemaPresenceTest`), appelée par l'écran et le moteur.
- **Recette / fixtures (demande, hors lot)** : `tests/e2e/preparer-v2-11.php` et
  `preparer-ecrans-reels.php` doivent affecter le rôle RBAC au compte réel qu'ils créent (comme le
  fait `preparer-ecrans.php` avec `Droits::affecterRole`), sinon leurs parcours reçoivent 403.
- **Classement** : publier dans le rapport du banc le nombre de validations fausses isolé (JSON
  `valides_faux`) pour que le seuil A puisse être mesuré sans ambiguïté ; le taux de 6,9 % reste le
  vrai sujet métier.
- **Recette** : mesurer B sur une base de déploiement, ou après `preparer-ecrans.php` sur
  `gedv2_test` (il marque absentes les pièces des autres fonds) ; les jeux d'essai PHPUnit valident
  désormais avec date et émetteur.
- **Socle (proposition, non fait)** : la sonde de présence est écrite deux fois (Securite et
  Workflows, ~6 lignes chacune) ; un helper `Socle\Tables::manquantes(ConnectionInterface, array)`
  éviterait la duplication, mais il touche un contrat partagé : à arbitrer par l'agent de vue
  d'ensemble.

## Journal des commits de la passe 3

| Commit | Objet |
|---|---|
| `b5d3c032` | `securite: la presence des tables rbac ne charge plus le schema a chaque requete` |
| `7884d2b6` | `workflows: la presence des tables ne recharge plus le schema a chaque page` |

## Journal des commits de la passe 2

| Commit | Objet |
|---|---|
| `51df6f59` | `ui: le tableau de bord n'annonce pas une miniature absente` |
| `d9b67d82` | `recette: une mesure d'ecran impossible n'est jamais 0 ecart` |
| `a90ab86c` | `ui: a-traiter, le message de manques ne pousse plus les gestes hors du volet` |
| `a379146e` | `ui: les pieces validees des tests portent date et emetteur (seuil B)` |

ETAT: fini
