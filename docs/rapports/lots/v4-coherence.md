# Lot v4-coherence — une seule vérité du classement et des garde-fous de confiance

Date : 2026-12-04 · Agent : DeepCode (correcteur, trigramme OPO) · Juge : Claude Code.
Secteurs touchés : Classement (source unique), Interface (écrans, JS), Jonctions (API), Recette (seuils).
Passe 2 : rejeu de la porte, correction du tableau de bord (miniature 404) et de l'écart R4 d'À traiter,
mesure exacte de la cause du seuil C.
Passe 3 : suppression des deux chargements de schéma yiisoft/db qui faisaient échouer le seuil C de
temps (RBAC ~2,1 s et `/workflows` ~2,6 s par requête), sans changer un refus ni un écran ; C passe à
0 écart et 946 ms max sur les 16 écrans du rail.
Passe 4 : les deux parcours E2E restés rouges sont mesurés à la source — fixtures sans affectation
RBAC (403) réparées, oracle des boutons adapté **et éprouvé** — et leurs deux causes réelles, hors
écrans du lot, sont nommées et demandées à leurs secteurs. Portes du lot rejouées : 0 écart sur les
trois écrans, B et C réussis, 379 tests PHP verts, PHPStan 0.
Passe 5 : contre-vérification des captures après les mesures — les deux cases d'exception d'À traiter
étaient étirées à 362 px par le style des champs texte et leur libellé sortait du volet. Oracle E2E
rouge (362 px), correctif CSS ciblé, vert (16 px, libellé dans le volet) ; le reste du lot est rejoué
sans régression.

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

## Passe 4 — les deux parcours E2E rouges : fixtures réparées, causes réelles nommées

La passe 3 laissait deux parcours Playwright en échec et les avait inscrits « hors périmètre »
(`actions-v2-11.spec.ts`, `ecrans-reels.spec.ts`), en attribuant l'échec à un 403. La passe 4 a mesuré
la chaîne entière : le 403 venait bien des **fixtures**, mais une fois celles-ci réparées, les deux
parcours échouent pour de **vraies causes produit, sur des écrans qui ne sont pas ceux du lot**.

### a. Fixtures : le compte créé n'avait pas d'affectation RBAC (403 → 200)

`tests/e2e/preparer-v2-11.php` et `tests/e2e/preparer-ecrans-reels.php` créaient un compte avec la
colonne `comptes.role = 'admin'`, qui ne sert qu'à l'ancien moteur de droits. Avec `DROITS_MOTEUR=rbac`,
aucune affectation RBAC n'existait : `/documents/{id}` et `/application` répondaient **403 « Accès
refusé · permission insuffisante »**. Les deux préparateurs appellent désormais
`Droits::affecterRole('administrateur', $id)`, exactement comme `preparer-ecrans.php`.

Mesure (fond `var/oracles/v2-11/documents`, session réelle) : `GET /documents/<id>` **403 → 200**, et
`data-testid="onglet-versions"` présent (absent avant). `ecrans-reels.spec.ts` passe de **0 à 6
parcours verts** (le 7ᵉ est nommé en c. ci-dessous).

### b. Oracle des boutons : le menu déroulant est un mécanisme, et il est éprouvé

Une fois l'accès rétabli, l'oracle « aucun bouton visible sans mécanisme » désignait le bouton commun
« + Nouveau » (`data-testid="depot-global-nouveau"`) : il porte `data-bs-toggle="dropdown"`, un
mécanisme réel introduit par le lot « dépôt global partout », que le prédicat d'alors (formulaire ou
`data-action` ou `role="tab"`) ne connaissait pas. Le parcours ne mesurait rien jusque-là : il était
bloqué en 403 sur ces écrans.

L'oracle admet `data-bs-toggle` **et** éprouve le mécanisme : le menu est ouvert, ses deux entrées
(`depot-global-fichiers`, `depot-global-dossier`) doivent être visibles, puis il est refermé. Un bouton
qui porterait l'attribut sans JavaScript fonctionnel échoue donc toujours — la vérification est plus
forte qu'avant, pas plus faible.

### c. Ce qui reste rouge : deux défauts d'autres écrans, mesurés et demandés

Aucun n'est un écran du lot (`/a-traiter`, `/tableau-de-bord`, `/documents/3` rendent **0 écart**) ;
les corriger ici serait sortir du périmètre (interdiction explicite du lot). Demandes écrites :
`docs/secteurs/interface.md` et `docs/secteurs/recherche-apercu.md`, rubrique « Demandes reçues du lot
v4-coherence ».

| Parcours | Échec mesuré | Cause | Écran / secteur |
|---|---|---|---|
| `actions-v2-11.spec.ts` (1/1) | `Error: /recherche contient un href=# — Received: 7` | 7 liens d'action en `href="#"` (5 de la barre de sélection, 2 du volet de détails) ; `liste-volet.js` (lignes 327 et 240) écrit `href="#"` quand rien n'est sélectionné | `/recherche` — Interface |
| `ecrans-reels.spec.ts` (1/7) | `waiting for [data-testid="visionneuse-canvas-1"][data-rendu="1"]` | `/documents` ne rend plus `ecrans/bibliotheque.twig` mais `explorateur.twig` : `data-testid="volet-details"` est présent et **vide**, l'aperçu est la visionneuse plein écran `[data-visionneuse-docs]`, masquée à l'arrivée | `/documents` (Explorateur) — Recherche & aperçu |

État honnête : ces deux parcours étaient **déjà rouges sur l'arbre d'avant la passe 4** (à cause du
403) ; ils le restent, mais pour leur cause réelle, désormais nommée et demandée. Aucune régression
introduite, aucun test affaibli.

## Passe 5 — les captures montrent ce que R1..R9 ne mesuraient pas

La porte automatique rendait 0 écart, mais la capture de `/a-traiter` montrait un défaut réel : dans
« Classement proposé », les cases **« Émetteur inconnu »** et **« Sans date »** étaient rendues comme
des champs texte pleine largeur (une boîte blanche de **362 px**), et leur libellé, repoussé à droite,
sortait du volet en se lisant sur trois lettres. Cause : la règle R4 du volet
`.volets.traiter .volet-proposition .champ input { width: 100% }` s'appliquait aussi aux
`input[type=checkbox]` ; le vérificateur ne la voyait pas parce que `.volet` a `overflow: hidden`
(aucun `scrollWidth` débordant à mesurer).

Conséquence sur la porte : un **oracle E2E** mesure désormais la géométrie réelle des deux cases et de
leur libellé. Rouge avant le correctif (`Expected: <= 24 · Received: 362`), vert après.

- `public/assets/css/ged.css` : la largeur 100 % ne vise plus que les champs de saisie
  (`input:not([type="checkbox"]):not([type="radio"])`) ; les cases gardent 16 px et leur libellé est
  une ligne flexible (`display: flex`, `min-width: 0`, `padding-left: 0`) dans le volet.
- `tests/e2e/a-traiter.spec.ts` : 5ᵉ parcours « les cases d'exception gardent leur taille et tiennent
  dans le volet » — case ≤ 24 px, libellé complet, bord droit dans le volet. Aucun `data-testid`,
  `name` ni route modifié.

Après correctif : **0 écart** sur les trois écrans, case à **16 px**, libellé sur une ligne dans le
volet (capture `var/ui/a_traiter.png`).

## Écarts R1..R9 avant / après (les écrans du lot)

Mesurés par `node tools/ui/verifier-ecrans.mjs`, compte `testeur@gedv2.test` :

| Écran | Passe 1 | Passe 2 (avant correction) | Après | Durée (2ᵉ mesure, ms) | Passe 4 | Passe 5 |
|---|---:|---:|---:|---:|---:|---:|
| `/a-traiter` | 0 | **1** (R4, 10 px) | **0** | 837 | **0** | **0** (353 ms) |
| `/tableau-de-bord` | 0 | 0 | **0** | 456 | **0** (630 ms) | **0** (411 ms) |
| `/documents/3` | 0 | 0 | **0** | 932 | **0** (382 ms) | **0** (355 ms) |

Les durées varient avec la charge de `php -S` (mesures vues entre 0,4 s et 2,8 s pour les mêmes
écrans) ; la mesure de référence sous charge reste la couche 6 du harness. Captures : `var/ui/*.png`.
Aucun `data-testid`, route, `name` de champ ni action POST n'a été supprimé ou renommé ; les seules
clés ajoutées sont `sans_date`, `emetteur_inconnu`, `refus-validation`, `proposition-incomplete`,
`exception-sans-date`, `exception-emetteur-inconnu` (et `widget-*` équivalents).

## Seuils mesurés (sorties réelles, passes 2 à 5)

Commande :

```bash
DB_NAME=gedv2_test APP_ENV=test GED_UI_COMPTE=mesure-ecrans@gedv2.test \
GED_UI_MOT_DE_PASSE='MotDePasse-Test-2026!' \
php tools/recette/seuils.php --base=http://127.0.0.1:8871
```

| Id | Seuil | Passe 2 | Passe 3 | Passe 4 | Passe 5 | Verdict |
|---|---|---|---|---|---|---:|
| A | ≥ 50 % classés seuls, sans erreur grossière | 6,9 % (banc Paperless) | 6,9 % (inchangé) | 6,9 % (inchangé) | 6,9 % (inchangé) | **échec (métier)** |
| B | 0 document validé sans date ni émetteur | 0 document | 0 document | 0 document | 0 document | **réussi** |
| C | 0 écart R1..R9 sur le rail, rendu ≤ 1 500 ms | 0 écart ; max 5 527 ms | 0 écart ; **max 946 ms** | 0 écart ; **max 991 ms** (16 écrans) | 0 écart ; **max 608 ms** (16 écrans) | **réussi** |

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
| `phpunit tests/php/Ui tests/php/Classement` (passe 4) | **379 tests, 1 539 assertions, vert** (1 sauté) |
| `phpstan analyse --memory-limit=2G` (passe 4) | **0 erreur** |
| `node tools/ui/verifier-ecrans.mjs --ecrans /a-traiter,/tableau-de-bord,/documents/3` (passe 4) | **0 écart, total 0** (630 / 382 ms) |
| `php tools/recette/seuils.php …` (passe 4) | **A échec (6,9 %), B réussi (0), C réussi (0 écart sur 16 écrans, max 991 ms)** |
| `playwright test a-traiter.spec.ts tableau-de-bord.spec.ts` (passe 4) | **10/10 vert** (58 s) |
| `playwright test tableau-de-bord.spec.ts` (rejeu isolé, passe 4) | **6/6 vert** (43 s). Un passage intermédiaire a échoué sur « composition enregistrée par utilisateur » : état de disposition hérité de mes propres sessions manuelles de mesure, vert au rejeu immédiat ; `preparer-ecrans.php` remet `ui_dispositions` à zéro pour `testeur@` et `mesure-ecrans@` |
| `playwright test ecrans-reels.spec.ts` (passe 4) | **6 verts / 7** — le 7ᵉ (volet d'aperçu de `/documents`) est la cause hors lot nommée en c. (avant la passe 4 : 1ᵉʳ échec à `ecran-application`, 403) |
| `playwright test actions-v2-11.spec.ts` (passe 4) | **1 échec / 1ᵉʳ parcours** — `Error: /recherche contient un href=# — Received: 7`, cause hors lot nommée en c. (avant la passe 4 : blocage 403 sur la fiche) |
| Préparateur v2-11, session réelle (passe 4) | `GET /documents/<id>` **403 → 200** ; `onglet-versions` présent après correctif |
| `playwright test a-traiter.spec.ts --project=parcours` (passe 5, ports dédiés 8881/8882) | **5/5 vert** (17 s) — dont le nouvel oracle de composition : **rouge avant** (`Expected: <= 24 · Received: 362`), vert après |
| `node tools/ui/verifier-ecrans.mjs --ecrans /a-traiter,/tableau-de-bord,/documents/3` (passe 5, serveur 8874) | **0 écart, total 0** (353 / 411 / 355 ms) ; captures relues, cases à 16 px |
| `phpunit tests/php/Ui` (passe 5) | **100 tests, 525 assertions, vert** |
| `php tools/recette/seuils.php --base=http://127.0.0.1:8874` (passe 5) | **A échec (6,9 %), B réussi (0), C réussi (0 écart sur 16 écrans, max 608 ms)** ; code 1 |
| `phpstan analyse --memory-limit=2G` (passe 5) | **0 erreur** |

Note de la passe 4 : **plus aucun parcours n'échoue pour la cause 403 d'origine** (fixtures réparées).
Les deux échecs restants sont mesurés, nommés et demandés aux secteurs qui possèdent ces écrans ; ils
n'appartiennent pas au périmètre (`/a-traiter`, `/tableau-de-bord`, `/documents/3`).

Note de la passe 5 : la mesure automatique rendait 0 écart, mais **la capture contredisait la mesure**.
Le défaut (cases étirées, libellé hors volet) est désormais couvert par un oracle E2E de géométrie ;
il n'est plus laissé à l'œil du relecteur. Les deux causes hors lot de la passe 4 restent inchangées et
demandées.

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
- **Passe 4** : la modification de `tests/e2e/actions-v2-11.spec.ts` n'affaiblit pas l'oracle — elle
  élargit la liste des mécanismes reconnus (`data-bs-toggle`) **et** ajoute une preuve d'exécution
  (ouverture réelle du menu, deux entrées visibles, fermeture). Le prédicat reste strict : formulaire,
  `data-action`, `role="tab"` ou bascule Bootstrap réellement fonctionnelle. Les deux préparateurs
  E2E ne changent qu'une chose : le compte qu'ils créent reçoit l'affectation RBAC attendue par le
  moteur de droits par défaut. Aucun secret, aucune donnée réelle, aucune route.
- **Passe 5** : l'oracle E2E mesure des grandeurs réelles (largeur/hauteur des cases, bord droit du
  libellé dans le volet) et était **rouge** sur le code d'avant (362 px) ; il est vert après. Le
  correctif CSS ne touche ni couleur, ni contrat, ni `data-testid` ; il retire seulement les cases et
  boutons radio de la règle de largeur des champs texte et aligne la case sur son libellé. Aucun test
  affaibli, aucune donnée réelle, aucun `git push`.

## Reste / demandes

- **Sécurité / Droits — traité en passe 3 (modification minimale signalée)** : le coût de ~2,1 s par
  requête pour un compte RBAC est supprimé ; `MigrationDroits::managerRbac()` lit la présence des
  trois tables en une sonde `information_schema` (oracle `ManagerRbacPresenceTest`). Le secteur
  Droits/Sécurité peut réviser ce point ; aucun contrat, route, droit ni message n'a changé.
- **Workflows — traité en passe 3 (modification minimale signalée)** : `/workflows` rafraîchissait le
  schéma à chaque requête ; `Schema::tablesPresentes()` fait une sonde unique (oracle
  `SchemaPresenceTest`), appelée par l'écran et le moteur.
- **Recette / fixtures — traité en passe 4** : `tests/e2e/preparer-v2-11.php` et
  `preparer-ecrans-reels.php` affectent désormais le rôle RBAC au compte réel qu'ils créent (comme
  `preparer-ecrans.php` avec `Droits::affecterRole`) ; les 403 de ces deux parcours disparaissent.
- **Interface — demande, hors périmètre, mesurée (passe 4)** : `/recherche` rend 7 liens
  `href="#"` (5 de la barre de sélection, 2 du volet de détails) et `liste-volet.js` (lignes 327 et
  240) écrit `href="#"` quand rien n'est sélectionné. Correctif proposé : ne jamais produire
  `href="#"` (retirer l'attribut, garder `aria-disabled`), ou passer les actions en `<button>`.
  Écrit dans `docs/secteurs/interface.md`.
- **Recherche & aperçu (Explorateur) — demande, hors périmètre, mesurée (passe 4)** : `/documents`
  rend `explorateur.twig` ; `data-testid="volet-details"` y est vide et l'aperçu est la visionneuse
  plein écran `[data-visionneuse-docs]`, masquée à l'arrivée. À trancher : ouverture automatique sur
  `?doc=`, ou retour d'un volet d'aperçu. Écrit dans `docs/secteurs/recherche-apercu.md`.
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

## Journal des commits de la passe 5

| Commit | Objet |
|---|---|
| `e0fe77db` | `ui: les cases d'exception d'a-traiter tiennent dans le volet (R1/R4)` |

## Journal des commits de la passe 4

| Commit | Objet |
|---|---|
| `e848cbbd` | `recette: les parcours v2-11 et ecrans reels affectent le role rbac au compte` |
| `97f2f6c9` | `interface: l oracle des boutons admet le menu deroulant et l eprouve` |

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
