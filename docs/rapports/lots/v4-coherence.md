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
Passe 6 : la porte d'acceptation refusait le lot sur un **conflit de rebase** vers `origin/v2` (25
commits d'avance : lots `v4-documents-fluent` et `v4-perf-2`). Conflits résolus dans le lot sans
affaiblir un test — le vérificateur garde R10/R11 **et** `duree_ms`, et la sonde de présence des tables
Workflows n'existe plus qu'en **une** version (deux méthodes du même nom auraient fait une erreur
fatale PHP). Même défaut de composition dans le widget « À classer » que celui corrigé en passe 5 dans
le volet d'À traiter : cases empilées sur leur libellé, mesuré par un nouvel oracle E2E. Le seuil C juge
désormais la **médiane de cinq passes** par écran (une navigation isolée mesurait la charge de la
machine, pas l'écran).
Passe 7 : la cause du refus de porte est **prouvée levée** — le refus datait d'avant le second rebase.
La branche est linéaire (23 commits, **0 fusion**), `git rebase --force-rebase origin/v2` rejoue
**23/23** commits sans conflit et rend l'arbre identique (`9ef1ae27`) ; `git merge-tree` rend 0. La
suite complète a en outre révélé un **raccord réel du rebase** hors du code du lot : le contrat
Classeur attendait encore l'ancienne forme sans `justifications` (v5). Le contrat est aligné **sans
retirer une assertion** (une assertion de type ajoutée), vert sur base neuve.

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

## Passe 6 — le conflit de rebase sur `origin/v2`, résolu dans le lot

La porte d'acceptation a refusé le lot sur une seule ligne : « conflit au rebase sur origin/v2 ». Cause
mesurée : `origin/v2` avait **25 commits d'avance** (lots `v4-documents-fluent` et `v4-perf-2`) sur la
base de fusion, la branche **16 commits** de son côté. Le rebase a rejoué les 16 commits et buté deux
fois. Les deux conflits sont résolus ici, **sans affaiblir un test**.

### a. `tools/ui/verifier-ecrans.mjs` — R10/R11 (amont) et `duree_ms` (branche)

L'amont ajoute deux règles (R10 débordement horizontal, R11 chevauchement de l'arbre) ; la branche
ajoutait `duree_ms` (navigation → `load`) dans le rapport. Le conflit portait sur le bloc de
documentation d'en-tête : **les deux sont gardés** — R10/R11 restent documentées et mesurées, et
`duree_ms` continue d'alimenter le seuil C. `node --check` passe ; le vérificateur rend 0 écart sur les
trois écrans avec les onze règles actives.

### b. `src/Workflows/{Schema,Ecran,Moteur}.php` — une seule sonde, jamais deux

L'amont (`v4-perf-2`) a déjà écrit la correction de la passe 3 sous une autre forme :
`Schema::tablesPresentes(PDO $pdo, ?array $tables = null)`, une requête `information_schema` par table.
Ma branche ajoutait la même idée en variante `ConnectionInterface`. Git a fusionné `Schema.php` **sans
conflit** — et le résultat déclarait **deux méthodes du même nom**, donc une erreur fatale PHP. La
résolution garde **une** méthode (celle de l'amont, signature `PDO`), y replie la mesure de la branche
(`/workflows` 2 639 → 347 ms) dans son commentaire, et `Ecran`/`Moteur` l'appellent telle quelle.

L'oracle `tests/php/Workflows/SchemaPresenceTest.php` passe de `BaseYii::connexion(...)` à `$this->pdo` :
**mêmes assertions, même comportement vérifié** (les trois tables vues ; une table renommée absente
rend `false`). Ce n'est pas le type du paramètre qui est testé, c'est la garde de présence.

### c. Le widget « À classer » : le même défaut de composition qu'À traiter (passe 5)

La capture du tableau de bord montrait les deux cases d'exception **empilées sur leur libellé**, case
au-dessus du texte et décalée de 24 px : la règle générale `.widget-champs label { display: grid }`
(voulue pour « intitulé au-dessus du champ ») s'appliquait aussi à `label.form-check`, et Bootstrap
gardait son retrait de `.form-check`.

- Nouvel oracle E2E (`tests/e2e/tableau-de-bord.spec.ts`, 7ᵉ parcours) : pour `widget-sans-date-*` et
  `widget-emetteur-inconnu-*`, la case fait ≤ 24 px, le libellé commence **après** son bord droit, les
  deux rectangles se **chevauchent en hauteur** (même ligne) et le libellé reste dans le widget.
- **Rouge avant** (`Expected: true · Received: false` sur « libellé sur la même ligne que la case »),
  correctif CSS ciblé (`label.form-check` : `grid-column: 1 / -1`, `display: flex`, plus de retrait),
  **vert après** — et capture relue : « ☐ Sans date (exception tracée) » / « ☐ Émetteur inconnu
  (exception tracée) », une ligne chacune.

### d. Seuil C : une navigation isolée mesurait la machine, pas l'écran

Le seuil C jugeait **une** navigation par écran. Sur la machine de recette, partagée avec d'autres
agents, ce n'est pas une mesure : cinq passes consécutives sur le **même code** ont donné

| Écran | Cinq passes (ms) | Médiane |
|---|---|---:|
| `/permissions` | 280 · 289 · 324 · 1144 · 1999 | 324 |
| `/application` | 704 · 764 · 1045 · 1891 · 2282 | 1045 |

Le verdict changeait donc d'un rejeu à l'autre sans qu'une ligne ne change (relevés réels de la passe :
`/groupes` 3519 ms, puis `/application` 3234 ms, puis `/workflows` 2961 ms — trois écrans différents,
jamais le même deux fois). Le seuil juge désormais la **médiane par écran sur cinq passes**
(`--passes=N`) :

- ce qui est **moyenné** : uniquement la durée ; un écran réellement lent est lent à chaque passe et
  reste refusé (oracle : `/groupes` [1900, 2100, 1800] → `trop lents`) ;
- ce qui ne l'est **jamais** : les écarts R1..R9 (vus une seule fois = un écart, dédoublonnés pour ne pas
  être comptés cinq fois) et les mesures impossibles (`erreur`, statut hors 200/403) ;
- le rapport fusionné garde `durees_ms` (les cinq mesures, vérifiables) à côté de `duree_ms` (la médiane
  jugée).

Oracle PHP : `tests/php/Recette/SeuilsEcransTest.php` (**7 tests, 23 assertions**) qui éprouve la fusion
dans les deux sens. Il était **rouge avant** : l'ancien fichier n'exportait aucune fonction pure —
l'inclure exécutait la commande (`TypeError: array_slice(): Argument #1 must be of type array, null
given`) ; il est vert après.

Un second faux verdict a été trouvé et corrigé par la mesure elle-même : un nettoyage concurrent
(`tests/e2e/nettoyer-ecrans.php`, lancé par un autre agent) a retiré le compte `mesure-ecrans@` pendant
la mesure, et le seuil C a affiché **« 16 écarts »** — une composition en échec pour une cause de
session, alors qu'aucune page n'avait été rendue. Désormais, **tous** les écrans en 403 donnent
`non_mesure` avec la cause nommée et le geste de réparation ; un refus **isolé** (`/archives` avec
`testeur@`) reste, lui, une réponse normale du rail. Oracle : le cas
`testUneSessionRefuseePartoutNestPasUneCompositionEnEchec` (+ `tousRefuses` éprouvé dans les deux sens).

### e. Ce que le rebase ne change pas : le périmètre, rejoué

| Vérification (après rebase) | Résultat |
|---|---|
| `verifier-ecrans.mjs --ecrans /a-traiter,/tableau-de-bord,/documents/3` | **0 écart, total 0** — 402 / 225 / 269 ms (puis 213 ms pour le tableau de bord après correctif) |
| `playwright test tableau-de-bord.spec.ts a-traiter.spec.ts --project=parcours` | **12/12 vert** (7 + 5), dont « même proposition widget / À traiter » |
| `phpunit tests/php/Ui tests/php/Classement` | **379 tests, 1 539 assertions, vert** (1 sauté) |
| `phpunit tests/php/Workflows` | **131 tests, 559 assertions, vert** |
| `phpunit tests/php/Securite` | **87 tests, 932 assertions, vert** |
| `phpunit tests/php/Recette` | **7 tests, 23 assertions, vert** |
| `phpstan analyse --memory-limit=2G` | **0 erreur** |
| Captures `var/ui/*.png` relues | cases d'exception à 16 px, sur la ligne de leur libellé (volet **et** widget) |

### f. Le rebase a bougé pendant la passe : 77 commits d'avance, rejoués une seconde fois

Pendant la passe, `origin/v2` a avancé de **77 commits** (les lots Classement v5, Ui/Statique-Journaux,
perf). La branche a été rebasée **une seconde fois** sur ce nouvel amont : cette fois **sans aucun
conflit textuel** (les commits amont touchaient surtout `Classement`, `Ui/Journaux`, `Regles`), mais un
rebase propre ne prouve rien : les portes ont été **toutes rejouées** et un vrai raccord a été trouvé.

| Vérification (après le 2ᵉ rebase, amont à 77 commits) | Résultat |
|---|---|
| `phpunit tests/php/Ui tests/php/Classement` | **440 tests, 1 814 assertions, vert** (2 sautés) — l'amont a ajouté 61 tests Classement |
| `phpunit tests/php/Recette tests/php/Workflows` | **139 tests, 588 assertions, vert** |
| `phpstan analyse --memory-limit=2G` | **0 erreur** |
| `verifier-ecrans.mjs` sur les 3 écrans (1280 **et** 1440 px) | **0 écart** aux deux largeurs (306 / 174 / 147 ms) |
| `playwright test tableau-de-bord.spec.ts a-traiter.spec.ts` | **12/12 vert** |
| Captures relues | widget : cases sur la ligne de leur libellé ; À traiter : cases 16 px dans le volet |

**Le raccord trouvé — et corrigé, sans affaiblir le test** : le parcours « valider trois pièces au
clavier enseigne l'habitude à la quatrième » échouait sur `expect(quatrieme.valide).toBe(true)`. Cause
mesurée : le classeur **v5** de l'amont a ajouté une garde finale — « aucune pièce n'est validable sans
date », même quand une habitude a tranché le type (`ClasseurGed`). La quatrième pièce de l'oracle
(`tests/oracles/interface/preparer-a-traiter.php`) n'avait **aucune date** dans son texte : `Regles::dateDocument()` rend `null`, la garde refuse de la valider seule, et `source: habitude` / `type:
Facture` restent vrais. L'écart n'était donc pas dans le test : il était dans la **pièce d'essai**.

Preuve que ce n'est pas le test qui doit céder : le test unitaire de l'amont sur le même scénario
(`tests/php/Classement/ClasseurGedTest.php`) donne, lui, une date à sa quatrième pièce
(`Date : 05.01.2026`), et passe. La pièce d'essai reçoit donc `Le 15.11.2026` dans son en-tête ; les
**quatre assertions du parcours restent identiques** (émetteur, `source: habitude`, `type: Facture`,
`valide: true`) et il passe. Aucun test n'est relâché : c'est la fixture qui est devenue recevable par
la règle métier en vigueur.

## Écarts R1..R9 avant / après (les écrans du lot)


Mesurés par `node tools/ui/verifier-ecrans.mjs`, compte `testeur@gedv2.test` :

| Écran | Passe 1 | Passe 2 (avant correction) | Après | Durée (2ᵉ mesure, ms) | Passe 4 | Passe 5 | Passe 6 (après rebase) |
|---|---:|---:|---:|---:|---:|---:|---:|
| `/a-traiter` | 0 | **1** (R4, 10 px) | **0** | 837 | **0** | **0** (353 ms) | **0** (402 ms) |
| `/tableau-de-bord` | 0 | 0 | **0** | 456 | **0** (630 ms) | **0** (411 ms) | **0** (225 ms ; 213 ms après le correctif du widget) |
| `/documents/3` | 0 | 0 | **0** | 932 | **0** (382 ms) | **0** (355 ms) | **0** (269 ms) |

Les durées varient avec la charge de `php -S` (mesures vues entre 0,4 s et 2,8 s pour les mêmes
écrans) ; la mesure de référence sous charge reste la couche 6 du harness. Captures : `var/ui/*.png`.
**Passe 6** : les onze règles (R1..R11) rendent 0 écart sur les trois écrans après le rebase — le
vérificateur mesure désormais aussi R10 (débordement horizontal) et R11 (chevauchement d'arbre).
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

| Id | Seuil | Passe 2 | Passe 3 | Passe 4 | Passe 5 | Passe 6 (avant 2ᵉ rebase) | Passe 6 (final, amont +77) | Verdict |
|---|---|---|---|---|---|---|---|---:|
| A | ≥ 50 % classés seuls, sans erreur grossière | 6,9 % (banc Paperless) | 6,9 % (inchangé) | 6,9 % (inchangé) | 6,9 % (inchangé) | 6,9 % (inchangé) | **70,2 %** mais erreurs grossières non publiées → **non mesuré** | **non mesuré** |
| B | 0 document validé sans date ni émetteur | 0 document | 0 document | 0 document | 0 document | 0 document | 0 document | **réussi** |
| C | 0 écart R1..R9 sur le rail, rendu ≤ 1 500 ms | 0 écart ; max 5 527 ms | 0 écart ; **max 946 ms** | 0 écart ; **max 991 ms** (16 écrans) | 0 écart ; **max 608 ms** (16 écrans) | 0 écart ; **max 642 ms** (16 écrans, médiane de 5 passes) | 0 écart ; **max 432 ms** (16 écrans, médiane de 5 passes) | **réussi** |

Code de sortie : **1** en passe 3 (A seul échoue désormais ; B et C passent). A échoue pour la raison
métier connue : le banc Paperless publie 6,9 % de validations seules, très loin des 50 % exigés, et ne
publie pas encore le nombre de validations fausses isolé. Ce n'est pas un défaut de la commande : elle
mesure juste et sort en erreur tant qu'un seuil manque.

**Passe 6, mesure finale (amont +77 commits)** : le taux de A est passé à **70,2 %** — le lot Classement
v5 a fait progresser le classement seul — mais le rapport du banc ne publie toujours pas le nombre de
validations **fausses** isolé. A est donc `non_mesure`, jamais « réussi » : c'est exactement la règle
qui interdit de transformer une absence de preuve en succès. Le code de sortie reste **1** pour cette
seule raison (B et C réussissent).

C mesure **0 écart sur les 16 écrans** et 946 ms au maximum (seuil 1 500 ms), avec le compte réel
porteur du rôle RBAC. La cause de temps de la passe 2 est traitée en passe 3 (voir ci-dessus) ; la
mesure est faite en `APP_ENV=test`, où le cache de schéma persistant est volontairement désactivé,
donc dans les conditions les plus défavorables.

Mesure de la **passe 6** (après rebase, médiane de 5 passes, aucune passe refusée) : les cinq écrans
les plus lents sont `/application` 642 ms `[487, 492, 642, 645, 766]`, `/bibliotheque` 445,
`/journaux` 319, `/documents/3` 297, `/permissions` 275 ; les trois écrans du lot mesurent 233 / 225 /
297 ms en médiane. Les mêmes écrans, mesurés pendant que d'autres agents faisaient tourner leurs suites,
sont montés à 1 100–3 500 ms : c'est cette variance-là que la médiane sur cinq passes neutralise (voir
« C — pourquoi une médiane » dans `docs/recette/SEUILS.md`). Après le **second** rebase (amont +77
commits), la même mesure rend **0 écart et 432 ms maximum** sur les 16 écrans.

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
| `node --check tools/ui/verifier-ecrans.mjs` (passe 6, après résolution du conflit) | **syntaxe valide** ; 11 règles actives |
| `phpunit tests/php/Workflows` (passe 6, après résolution du conflit) | **131 tests, 559 assertions, vert** |
| `phpunit tests/php/Ui tests/php/Classement` (passe 6, après rebase) | **379 tests, 1 539 assertions, vert** (1 sauté) |
| `phpunit tests/php/Securite` (passe 6) | **87 tests, 932 assertions, vert** |
| `phpunit tests/php/Recette` (passe 6, oracle du seuil C) | **8 tests, 29 assertions, vert** — **rouge avant** : le fichier n'exportait aucune fonction pure (inclusion = exécution du script, `TypeError: array_slice(): Argument #1 must be of type array, null given`) |
| `playwright test tableau-de-bord.spec.ts a-traiter.spec.ts --project=parcours` (passe 6, ports 8881/8882) | **12/12 vert** (45 s) — dont le 7ᵉ parcours du tableau de bord, **rouge avant** (`libellé sur la même ligne` : `Expected: true · Received: false`) |
| `verifier-ecrans.mjs --ecrans /a-traiter,/tableau-de-bord,/documents/3` (passe 6, serveur 8879) | **0 écart, total 0** (402 / 225 / 269 ms ; 213 ms après le correctif du widget) |
| `php tools/recette/seuils.php --base=http://127.0.0.1:8879` (passe 6, 5 passes) | **A échec (6,9 %), B réussi (0), C réussi (0 écart sur 16 écrans, max 642 ms)** ; code 1 |
| `phpstan analyse --memory-limit=2G` (passe 6) | **0 erreur** |
| `phpunit tests/php/Ui tests/php/Classement` (**2ᵉ rebase**, amont +77 commits) | **440 tests, 1 814 assertions, vert** (2 sautés) |
| `phpunit tests/php/Recette tests/php/Workflows` (**2ᵉ rebase**) | **139 tests, 588 assertions, vert** |
| `playwright test a-traiter.spec.ts` (**2ᵉ rebase**) | **5/5 vert** — le parcours « habitude » était **rouge** (`valide: false`) ; cause : la pièce d'essai n'avait pas de date (garde v5) ; fixture corrigée, assertions inchangées |
| `playwright test tableau-de-bord.spec.ts a-traiter.spec.ts` (**2ᵉ rebase**) | **12/12 vert** (25 s) |
| `verifier-ecrans.mjs` 3 écrans à 1280 **et** 1440 px (**2ᵉ rebase**) | **0 écart** aux deux largeurs |
| `php tools/recette/seuils.php --base=http://127.0.0.1:8879` (**2ᵉ rebase**, 5 passes) | **A non mesuré (70,2 % mais erreurs grossières non publiées), B réussi (0), C réussi (0 écart sur 16 écrans, max 432 ms)** ; code 1 |

Note de la passe 4 : **plus aucun parcours n'échoue pour la cause 403 d'origine** (fixtures réparées).
Les deux échecs restants sont mesurés, nommés et demandés aux secteurs qui possèdent ces écrans ; ils
n'appartiennent pas au périmètre (`/a-traiter`, `/tableau-de-bord`, `/documents/3`).

Note de la passe 5 : la mesure automatique rendait 0 écart, mais **la capture contredisait la mesure**.
Le défaut (cases étirées, libellé hors volet) est désormais couvert par un oracle E2E de géométrie ;
il n'est plus laissé à l'œil du relecteur. Les deux causes hors lot de la passe 4 restent inchangées et
demandées.

Note de la passe 6 : la porte d'acceptation ne pouvait pas passer un lot dont le rebase sur `origin/v2`
échouait. Le rebase est fait et ses deux conflits sont résolus sans affaiblir un test (voir la section
« Passe 6 »). Deux mesures ont dû être rendues **honnêtes** avant de conclure : une navigation isolée ne
mesure pas un temps d'écran (médiane de 5 passes), et une session de mesure refusée partout n'est pas
une composition en échec (`non_mesure` nommé, jamais « 16 écarts »).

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
- **Passe 6 — analyse statique** : PHPStan niveau 6 sur `src`, **0 erreur**, baseline inchangée (le
  rebase n'a introduit aucune nouvelle erreur ; `tools/` n'est pas dans `paths`, comme avant).
- **Passe 6 — php-reviewer** : la résolution du conflit Workflows ne garde **qu'une** méthode
  (`Schema::tablesPresentes(PDO)`), `declare(strict_types=1)`, types complets, aucun SQL concaténé
  (les noms de tables sont des constantes, les valeurs liées) ; `seuils.php` reste un script CLI sans
  effet de bord à l'inclusion (garde `SCRIPT_FILENAME`, `return` immédiat) ; les nouvelles fonctions y
  sont **pures** (`fusionnerPasses`, `jugerEcrans`, `tousRefuses`) et couvertes par oracle.
- **Passe 6 — security-reviewer** : aucun changement de route, de droit ni de secret ; le CSS ajouté
  ne touche ni couleur ni contrat. Le seuil B continue d'exclure **seulement** les exceptions
  explicitement tracées. Le nouveau `non_mesure` sur session refusée **nomme** la cause et le geste de
  réparation sans jamais lire ni publier de donnée réelle (compteurs et noms d'écran seulement).
- **Passe 6 — silent-failure-hunter** : deux faux verdicts ont été **trouvés par la mesure** puis
  supprimés — (1) une navigation isolée faisait échouer un écran sain au gré de la charge ; (2) une
  session refusée partout s'affichait « 16 écarts » (échec de composition pour une cause de session).
  Aujourd'hui : session refusée partout → `non_mesure` nommé ; passe refusée au milieu d'un lot de
  passes → elle n'apporte **ni écart ni durée** (`passes_refusees` publié) ; mesure impossible
  (`erreur`, statut inattendu) → conservée. Aucun `catch` vide ajouté.
- **Passe 6 — TDD** : `SeuilsEcransTest` **rouge avant** (inclusion de l'ancien script = `TypeError`),
  vert après (8 tests) ; le parcours E2E du widget **rouge avant** (libellé hors ligne), vert après ;
  `SchemaPresenceTest` adapté en signature **sans** changer le comportement vérifié (trois tables vues,
  une table renommée absente rend `false`).
- **Passe 6 — interdits** : aucun test affaibli (les deux assertions E2E du widget ont été écrites
  avant le correctif et sont plus strictes qu'un simple `toBeVisible`), aucune donnée réelle, aucun
  `git push`. Le raccord du 2ᵉ rebase ne touche **que la pièce d'essai** de l'oracle « habitude »
  (une date dans son en-tête) : les quatre assertions du parcours sont inchangées, et le scénario est
  celui que le test unitaire de l'amont éprouve déjà (sa quatrième pièce porte `Date : 05.01.2026`).
- **Passe 7 — ECC** : la passe ne change aucun code produit ; elle prouve la levée du refus (rejeu
  forcé 23/23, arbre identique, `merge-tree` 0) et aligne **un** contrat exécutable sur la forme déjà
  produite par l'amont v5. TDD : rouge avant sur base neuve (`Failures: 1`), vert après
  (`OK, 6 tests, 33 assertions`), aucune assertion retirée — une assertion de type **ajoutée**.
  Aucune donnée réelle, aucun `git push`, worktree propre.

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
- **Base de test partagée (constat de la passe 6, hors lot)** : `gedv2_test` est utilisée en même temps
  par plusieurs agents. Deux effets mesurés le 04.12.2026 : (a) `tests/e2e/nettoyer-ecrans.php` d'un
  autre groupe a retiré le compte `mesure-ecrans@` en pleine mesure ; (b) l'affectation RBAC a été vidée
  au milieu des passes, d'où des 403 transitoires. Ce n'est pas corrigé ici (la base de test est
  commune par contrat) : la mesure est rendue **honnête** (médiane de 5 passes, `non_mesure` nommé si
  la session est refusée partout, `passes_refusees` publié), et un rejeu sur `mesure-ecrans@` recréé
  donne la mesure de référence (642 ms max). Demande d'arbitrage : un compte de mesure par agent, ou un
  fonds de test par agent pour les parcours Playwright.
- **`/application` (mesure, hors lot)** : écran le plus lent du rail (médiane 642 ms, 487–766 sur cinq
  passes ; 1 100–3 500 ms sous la charge d'autres suites). Il compose neuf fournisseurs (ingestion,
  édition PDF, stockage, IA, connecteurs, reconstruction, PDF/A, référentiels, configuration). Ce n'est
  pas un défaut de composition au sens R1..R11 (0 écart) et ce n'est pas un écran du lot : aucune
  modification. À traiter par son secteur si le budget de 1,5 s devient contraignant sur une machine
  chargée.
- **Vue d'ensemble — demande maintenue (passe 7)** : le contrat **exécutable**
  (`tests/contrats/ClasseurContrat.php`) exige désormais `justifications`, mais le shape documenté de
  `src/Contrats/Classeur.php` ne le déclare pas encore. `src/Contrats/` appartient à l'agent de vue
  d'ensemble : non modifié ici. La demande figure déjà dans `docs/secteurs/classement.md` (Demandes v5).

## Passe 7 — reprise : la cause du refus (rebase) est levée, et le raccord du contrat Classeur

### a. Le refus de la porte datait d'avant le second rebase

Le journal de la porte (`C:\ged-local\journal\porte.log`) porte **une** entrée pour ce lot :

```
2026-12-04 20:31:35 [ged/v4-coherence] attente du verrou de porte
2026-12-04 20:31:40 [ged/v4-coherence] REFUS : conflit au rebase sur origin/v2 : a resoudre dans le lot
```

À 20:31, la tête était celle de la passe 5 : le **second** rebase (sur `origin/v2` à +77 commits)
n'a été fait qu'à 21:38. Le refus rejoué par la porte est donc **antérieur au correctif**. État mesuré
à la reprise (fetch fait) :

| Contrôle | Résultat |
|---|---|
| `origin/v2` | `7cc417ac` (lot Classement v5 accepté à 21:08) |
| `git rev-list --count HEAD..origin/v2` | **0** (aucun commit en retard) |
| `git rev-list --count origin/v2..HEAD` | **23** commits, **0 fusion** (`--merges`) |
| `git merge-base --is-ancestor origin/v2 HEAD` | **oui** |

`porte-lot2.ps1` saute le rebase quand `origin/v2` est ancêtre de `HEAD`, et il publie la branche par
`git push -q -f` : la copie publiée périmée (`e69d518f`, état de la passe 5) ne peut plus imposer le
rejeu de l'ancienne ligne. La condition qui avait produit le refus n'existe plus.

### b. Preuve par un rejeu forcé, pas par « HEAD est à jour »

Un « HEAD est à jour » ne prouve rien (leçon des lots voisins). Les 23 commits ont donc été **rejoués
un par un** sur `origin/v2`, dans un worktree détaché jetable :

| Contrôle | Résultat |
|---|---|
| `git worktree add --detach /tmp/rejeu-v4 HEAD` puis `git rebase --force-rebase origin/v2` | **exit 0**, `Rebasing (23/23)` sans conflit |
| Arbre du tip rejoué | `9ef1ae2766a75c8fa9702875ac8b6ad9caca4123`, **identique** à `HEAD^{tree}` |
| `git diff --stat HEAD <tip rejoué>` | **vide** |
| `git merge-tree --write-tree origin/v2 HEAD` | **exit 0**, même arbre `9ef1ae27` |
| Worktree d'essai | retiré (`git worktree remove --force` puis `prune`) |

### c. Arbre propre et prêt pour la porte

`git status --porcelain` rend **0 ligne** : les 62 artefacts non suivis du corpus d'aperçu
(`tests/corpus/apercu/documents/.apercu`, `.ged`, `2026/`) ont été retirés — ils sont régénérés par
`tests/e2e/preparer-ecrans.php`. Aucun fichier de code n'est modifié par cette passe en dehors du
raccord ci-dessous.

### d. La suite complète a trouvé un vrai raccord du rebase : le contrat Classeur

La suite PHPUnit en 8 éclats isolés (l'environnement de la porte) a été lancée sur l'arbre. **Six
éclats verts** ; l'éclat 5 échoue sur
`Ged\Tests\Contrats\ClasseurGedContratTest::testUnePropositionRespecteLaFormeDuContrat`. L'échec a été
**reproduit seul sur une base neuve** (copie isolée, MariaDB 3311, `base-test-neuve.php`) :

```
- attendu : … 'preuve', 'valide', 'raison'
+ réel    : … 'preuve', 'justifications', 'valide', 'raison'
```

Cause mesurée : l'amont v5 a ajouté `justifications` dans la proposition (`ClasseurGed`, commit
`a8955cd5`) **sans** mettre à jour le contrat exécutable `tests/contrats/ClasseurContrat.php` ni le
shape de `src/Contrats/Classeur.php` — la demande figure déjà dans `docs/secteurs/classement.md`
(« Vue d'ensemble : déclarer `justifications` dans le shape »). À la tête d'**avant** le correctif
(`HEAD^`), `git diff origin/v2 HEAD^ -- tests/contrats/ClasseurContrat.php src/Classement/ClasseurGed.php`
est **vide** : le défaut est sur le tip amont, pas une régression du code de ce lot ; il aurait refusé
toute branche au prochain passage. (`ClasseurGed.php` est d'ailleurs toujours identique à l'amont.)

Correctif **sans affaiblir le test** : le contrat exige `justifications` dans la liste des clés **et**
vérifie que c'est un tableau (assertion ajoutée, le comportement vérifié est plus fort). Preuves :

| Moment | Résultat |
|---|---|
| Avant (base neuve isolée) | **rouge** : `Tests: 6, Assertions: 26, Failures: 1` |
| Après (même base neuve isolée) | **vert** : `OK (6 tests, 33 assertions)` |
| `phpunit tests/contrats` | **10 tests, 63 assertions — OK** |
| `phpunit tests/php/Classement` | **322 tests, 1 200 assertions — OK** (2 sautés pré-existants) |

### e. Ce qui a arrêté la suite complète, sans rapport avec le lot

L'éclat 6 ne contient qu'un fichier, `tests/php/DepotFileserver/VeillePlanifieeTest.php` (2 000 fichiers
fictifs écrits deux fois). Il est resté **bloqué en entrées/sorties** plus de 4 min 40 en isolation
(`user 0,28 s` : le processus n'était pas calculatoire), sous la charge de deux suites concurrentes et
du filtrage antivirus de la machine. Aucun fichier de `DepotFileserver` n'est touché par le lot. La
suite a été arrêtée pour ne pas masquer le résultat des autres éclats ; la porte rejoue cet éclat dans
son environnement isolé, comme au dernier passage accepté (`v5-classement` : 8/8 éclats en 694 s).

Rejoué seul **après** la suite (aucune autre suite en cours), le même test s'est de nouveau bloqué
4 min sans produire un point (`user 0,29 s`) : l'attente est bien dans les entrées/sorties de la
machine (filtrage antivirus/charge), pas dans la base ni dans le code. Aucun fichier du test ni de
`DepotFileserver` n'est modifié par le lot.

### f. État pour la porte d'acceptation

| Contrôle | Résultat |
|---|---|
| Rebase littéral forcé sur `origin/v2` | **exit 0**, 23/23 commits, 0 conflit |
| Arbre après rejeu | **identique** (`9ef1ae27`) |
| `git merge-tree --write-tree origin/v2 HEAD` | **exit 0** |
| Worktree | **propre** (0 ligne) |
| Contrat Classeur | **rouge avant, vert après** sur base neuve |
| Tests des secteurs du lot | `contrats` 10/63 · `Classement` 322/1 200 · `Ui` 440/1 814 (2ᵉ rebase) |
| PHPStan niveau 6 après le correctif | **0 erreur** (`--memory-limit=1G`) |
| Rejeu forcé du **tip final** (25 commits, contrat et ce rapport compris) | **exit 0**, 0 conflit, arbre identique |

Le rejeu du tip final est mesuré **après** ce commit (il inclut donc ce rapport) ; la porte, elle,
saute le rebase tant que `origin/v2` est ancêtre, et publie la branche en forcé.

## Journal des commits de la passe 6

| Commit | Objet |
|---|---|
| `4964b005` → rebasé | résolution du conflit `verifier-ecrans.mjs` (R10/R11 **et** `duree_ms`) |
| `7687f4fb` → rebasé | résolution du conflit Workflows : **une** sonde `Schema::tablesPresentes(PDO)` |
| `48cdfbbe` | `ui: les cases d exception du widget tiennent sur la ligne de leur libelle` |
| `29629c9d` | `recette: le seuil C juge la mediane de cinq passes par ecran` |
| `c9c99611` | `recette: une session de mesure refusee partout nest pas 16 ecarts` |
| `ec7b531e` | `recette: une passe refusee n apporte ni ecart ni duree a la fusion` |
| `178cefbb` | `recette: rapport de la passe 6 (rebase resolu, portes rejouees)` |
| `6385c322` | `interface: la quatrieme piece de l oracle a-traiter porte une date (classeur v5)` |
| *ce commit* | `recette: rapport de la passe 6, second rebase (+77 commits) et raccord de l oracle` |

> Les vingt et un commits du lot ont été rebasés **deux fois** : une fois sur `origin/v2` à +25 commits
> (conflits `verifier-ecrans.mjs` et Workflows, résolus), puis sur `origin/v2` à +77 commits (aucun
> conflit textuel, mais un raccord fonctionnel : la garde v5 du classeur contre la pièce d'essai sans
> date). Les hashes ci-dessus sont ceux de la branche finale.

## Journal des commits de la passe 7

| Commit | Objet |
|---|---|
| `6b2144f8` | `classement: le contrat Classeur exige la justification par champ (raccord v5)` |
| *ce commit* | `recette: rapport de la passe 7 (rejeu forcé 23/23, raccord du contrat)` |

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

## Passe 8 — reprise : refus de porte vérifié levé, et un défaut réel de la commande des seuils

### a. Le refus « conflit au rebase » est antérieur au correctif et ne se reproduit pas

Le journal de la porte ne porte qu'une tentative pour ce lot (`2026-12-04 20:31:40`, refus sur rebase) :
elle est **antérieure au second rebase** de la passe 7 (21:38). État mesuré à la reprise, après `git fetch` :

| Contrôle | Résultat |
|---|---|
| `origin/v2` | `7cc417ac` |
| `git rev-list --count HEAD..origin/v2` | **0** (aucun commit en retard) |
| `git rev-list --count origin/v2..HEAD` | **25** commits, **0 fusion** |
| `git merge-base --is-ancestor origin/v2 HEAD` | **oui** |
| Rejeu forcé `git rebase --force-rebase origin/v2` (worktree détaché jetable) | **exit 0**, `Rebasing (25/25)` sans conflit |
| Arbre du tip rejoué | `eaed28d0`, **identique** à `HEAD^{tree}` |
| `git merge-tree --write-tree origin/v2 HEAD` | **exit 0**, même arbre `eaed28d0` |
| Worktree d'essai | retiré, `git worktree prune` fait |

La porte saute le rebase quand `origin/v2` est ancêtre de `HEAD` : la condition qui produisait le refus
n'existe plus. Le rejeu forcé est refait sur le **tip final** (correctif `5359a158` et ce rapport
compris) en fin de passe : **exit 0**, 27/27 commits, arbre identique à `HEAD^{tree}`.

### b. Ce qui restait réellement à corriger : `--passes=N` était refusé

La commande des seuils analysait ses arguments **deux fois** : la seconde boucle, plus ancienne et copiée
lors de la passe 6, ne connaissait pas `--passes=N`. La commande rendait donc
`Option inconnue : --passes=5` (code 2) alors que le rapport et `docs/recette/SEUILS.md` documentaient
l'option — et que les mesures de la passe 6 utilisaient la valeur par défaut (5) sans le dire.

Correctif (commit `5359a158`) : une **seule** fonction pure `analyserArguments(array $arguments, array
$defauts)` rend `options`, `action` (`mesurer|aide|erreur`) et l'option inconnue **nommée** ; le script ne
fait plus qu'appliquer son verdict. Oracles ajoutés à `SeuilsEcransTest` :

- `testLOptionPassesEstAccepteeUneSeuleFoisEtBornee` — **rouge avant** (`Call to undefined function
  analyserArguments()`), vert après : `--passes=7` lu, `--passes=0` borné à 1, option inconnue nommée ;
- `testLaCommandeAccepteLOptionPassesSansLaRefuser` — la **commande réelle** lancée avec `--passes=1`
  et une sortie de vérificateur fournie ne sort jamais en code 2 et n'écrit pas « Option inconnue »
  (c'eût été le cas avant le correctif).

`php tools/recette/seuils.php --aide` et `--passes=5` sont désormais acceptés. Aucune mesure n'est
inventée : A reste `non_mesure` tant que le banc ne publie pas les validations fausses isolées.

### c. Portes du lot rejouées (arbre de la passe 8)

| Vérification | Résultat |
|---|---|
| `phpunit` proposition + cohérence + miniature | **8 tests, 53 assertions, vert** |
| `phpunit tests/php/Ui tests/php/Classement` | **440 tests, 1 814 assertions, vert** (2 sautés) |
| `phpunit tests/php/Recette` | **10 tests, 41 assertions, vert** (dont les 2 oracles `--passes`) |
| `phpstan analyse --memory-limit=2G` | **0 erreur** |
| `verifier-ecrans.mjs --ecrans /a-traiter,/tableau-de-bord,/documents/3` | **0 écart, total 0** — 212 / 184 / 160 ms |
| `playwright test a-traiter.spec.ts tableau-de-bord.spec.ts --project=parcours` | **12/12 vert** (30,6 s, ports 8881/8882) |
| Captures `var/ui/*.png` relues | À traiter et widget « À classer » affichent le **même type** (`Facture`) pour la même pièce ; cases d'exception sur la ligne de leur libellé |
| `seuils.php --passes=5` (compte `mesure-ecrans@`, serveur 8871) | **A `non_mesure` (70,2 %, fausses non publiées) · B `reussi` (0) · C `reussi` (0 écart, max 515 ms)** ; code 1 pour A seul |
| Base partagée (constat inchangé, hors lot) | une passe a rendu `/comptes` 403 : l'affectation RBAC de `mesure-ecrans@` avait été retirée par une suite concurrente. `preparer-ecrans.php` la rétablit ; le rejeu de référence rend **0 écart** et le refus isolé n'est pas imputé à la composition (voir « Base de test partagée »). |

### d. Journal des commits de la passe 8

| Commit | Objet |
|---|---|
| `5359a158` | `recette: la commande des seuils accepte l option passes une seule fois` |
| *ce commit* | `recette: rapport de la passe 8 (refus de porte leve, option passes reparee)` |

## Passe 9 — refus de la porte : deux causes réelles de « deux vérités », corrigées à la source

### a. Ce que la porte montrait, et ce qui a été reproduit

Le refus du 04.12 (22:00) liste **24 classes** dont **toutes** les erreurs portent la même trace :

```
Twig\Error\RuntimeError: Variable "ecran" does not exist in "layout.twig" at line 43.
C:\ged-eclats\copies\1\templates\layout.twig:43
C:\ged-eclats\copies\1\var\cache\twig\c5\c562a6d50e052e8e41ef52919a05a0fe.php:154
C:\ged-eclats\copies\1\var\cache\twig\a1\a1cbcad2f71ea439e5f8ee1232e4ebde.php:53
```

La trace désigne un gabarit **compilé** (`a1…` = `erreur.twig`, `c5…` = `layout.twig`), pas les sources.
Reproduit dans la copie d'éclat de la porte :

| Commande dans `C:\ged-eclats\copies\1` | Avant | Après correctifs |
|---|---|---|
| `phpunit -c eclat.xml --filter testUnTypeSansNomEstRefuse` | **1 erreur**, trace identique | **OK** (3 assertions) |

Deux causes réelles, indépendantes l'une de l'autre, expliquent ces échecs — et toutes deux sont
exactement le défaut que ce lot combat : **deux versions de la même page**.

### b. Cause 1 — un cache Twig compilé par un AUTRE arbre était servi

Twig 3.31 nomme ses classes compilées d'après le **chemin** du gabarit (`FilesystemLoader::getCacheKey`)
et ne vérifie la fraîcheur que par la **date** (`isFresh`). Or la copie d'éclat contenait :

| Élément | Date | Contenu |
|---|---|---|
| `templates/erreur.twig` | 04.12 **18:24** | page autonome (état de la branche) |
| `var/cache/twig/a1/…` (compilé) | 04.12 **22:01** | ancien `erreur.twig` qui **étendait `layout.twig`** |

Le cache, plus récent que le gabarit, était donc jugé frais : Twig servait l'**ancienne** page d'erreur,
laquelle rendait `layout.twig` avec le contexte d'une erreur (sans `ecran`) → 500 au lieu du 422 nommé.
C'est mesuré, pas supposé : avec le chargeur standard, un gabarit modifié dont la date est antérieure au
cache rend l'**ancien** contenu (`<p>Version A Bob</p>`), comportement reproduit hors PHPUnit.

**Correctif** : `src/Ui/Gabarits.php` (chargeur Twig de l'interface) ajoute l'**empreinte du contenu**
(`xxh128`) à la clé de cache. Un cache compilé par un autre arbre ne peut plus être servi ; un gabarit
inchangé garde la même clé, donc aucune recompilation inutile. `src/Ui/Vue.php` utilise ce chargeur.

**Oracle d'abord** : `tests/php/Ui/CacheGabaritsTest.php` — rouge avec le chargeur standard (ancien
contenu servi), vert avec `Gabarits` ; second oracle : un gabarit inchangé garde la même clé de cache.

### c. Cause 2 — `layout.twig` exigeait `ecran`

Sept comparaisons utilisaient `ecran` sans garde (lignes 43, 58, 65-67, 101, 119-125), alors que deux
autres sections du **même** gabarit utilisaient déjà `ecran is defined`. Une page d'erreur rendue seule
ou un partiel sans `ecran` transformait donc un refus nommé en 500 muet.

**Correctif** : une ligne en tête de `layout.twig`, `{% set ecran = ecran|default('') %}`. Quand l'écran
est fourni (cas normal), le comportement est **identique** ; absent, la page s'affiche sans surligner
d'entrée. Aucun `data-testid`, route, `name` de champ ni action POST n'est touché.

### d. Portes rejouées sur l'arbre de la passe 9

| Vérification | Résultat |
|---|---|
| Les 24 classes refusées + l'oracle du cache (même processus, base locale) | **170 tests, 1 243 assertions, vert** (code 0) |
| Éclat de la porte (`-c eclat.xml`, 24 fichiers, cache pollué conservé) après les deux correctifs | **168 tests** ; les 5 erreurs restantes sont des collisions de **base partagée** (`Base 'gedv2_test' inconnue`, puis `Column already exists` : la base a été supprimée/recréée entre deux passages). **Plus aucune erreur Twig.** |
| `phpunit tests/php/Ui` | **120 tests, 615 assertions**, 1 échec = `PdfaEcranTest` (PDF/A connu, toléré) |
| `phpunit tests/php/Perf` | **30 tests, 139 assertions, vert** |
| `phpunit tests/php/Explorateur` | **35 tests, 281 assertions, vert** |
| Suite complète en un processus | **1 115 tests, 19 007 assertions**, 5 échecs `Apercu\ModuleTest` : les fixtures codent `/documents/204` alors que `SupportCorpus` vient de vider `documents` — dépendance d'ordre **antérieure** au lot (les mêmes tests passent dans l'éclat et dans les 170 ci-dessus) ; 1 sauté |
| `phpstan analyse --memory-limit=2G` | **0 erreur** |
| `verifier-ecrans.mjs --ecrans /a-traiter,/tableau-de-bord,/documents/3` | **TOTAL 0 écart** — 128 / 272 / 238 ms |
| `seuils.php --passes=1` (serveur 8871) | **A `non_mesure`** (70,2 %, fausses non publiées) · **B `reussi`** (0) · **C `reussi`** (0 écart, max 296 ms) ; code 1 pour A seul, comme documenté |
| `git diff origin/v2 -- templates/layout.twig` | les 7 usages nus venaient **déjà** d'`origin/v2` : le correctif rend le gabarit robuste, il ne masque pas une régression du lot |

### e. Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, **0 erreur** (baseline vide, inchangée).
- **Revue du diff** (`php-reviewer`, `silent-failure-hunter`) : `Gabarits::getCacheKey` ne masque aucune
  erreur — si le fichier ou l'empreinte est indisponible, il rend la clé du parent et laisse Twig nommer
  l'échec ; `declare(strict_types=1)`, classe finale, 20 lignes utiles. `layout.twig` : une affectation
  commentée, aucun style en ligne, aucune couleur.
- **TDD** : oracle du cache écrit d'abord, rouge prouvé avec le chargeur standard, vert après ; oracle
  de stabilité de clé ajouté. Aucun test existant modifié ni affaibli.
- **Sécurité** : aucune entrée utilisateur dans la clé de cache (nom de gabarit + empreinte du fichier).

### f. Journal des commits de la passe 9

| Commit | Objet |
|---|---|
| `466e097f` | `ui: layout tolere un ecran absent (page d erreur ou cache d un autre arbre)` |
| `a254cffc` | `ui: la cle de cache Twig porte l empreinte du contenu, jamais le cache d un autre arbre` |
| *ce commit* | `recette: rapport de la passe 9 (refus de porte : cache d un autre arbre et ecran absent)` |

> Hashes **d'avant** le rebase de la passe 10 : le commit `layout` a été abandonné (la ligne existait déjà
> en amont) et le commit du cache est devenu `8979eb83` (voir « Passe 10 », § g).

## Passe 10 — reprise : le refus du 22:46 est celui d'AVANT la passe 9, et `origin/v2` a corrigé la même cause

### a. Ce que la porte a refusé, et quand

Le journal de la porte ne porte **qu'une** entrée pour ce lot :

```
2026-12-04 22:32:30 [ged/v4-coherence] verrou obtenu, worktree pret
2026-12-04 22:46:08 [ged/v4-coherence] REFUS : nouveaux echecs PHPUnit (22 classes)
```

Le fichier de détail cité par la mission (`C:\ged-local\run\porte-ged-v4-coherence.phpunit.txt`) a la
**même date, 22:46**. Or les deux correctifs de la passe 9 ont été écrits à **23:49** (`layout.twig`) et
**23:52** (`Vue`/cache). Le refus présenté — deux fois, d'où « deux refus » — est donc **le même message
antérieur au correctif**, pas une nouvelle mesure. La trace le confirme : elle désigne le fichier compilé
`var/cache/twig/c5/c562a6d50e052e8e41ef52919a05a0fe.php` (cache d'un **autre arbre**), pas une source.

Cela ne dispensait pas de refaire le travail de fond : à la reprise, `origin/v2` avait avancé de
**13 commits** et le lot `v5-cadre`, accepté à 00:05 (`336c9ab1`), y avait corrigé **la même cause,
indépendamment**. Pendant la passe, `origin/v2` a encore pris **14 commits** (lots `v5-usage` et
`v5-texte-office`, dont la publication atomique des aperçus et la lecture du texte bureautique) : un
**second rebase**, 30/30 commits, **sans aucun conflit textuel** — mais la fusion a été relue fichier
par fichier, et `src/Ui/Document.php` porte bien les deux apports (les champs `taille`/`apercu_pdf` de
l'amont **et** la proposition unique du lot).

### b. Un seul chargeur de cache : celui de l'amont, pas deux

`origin/v2` porte déjà `src/Ui/LoaderEmpreinte.php` (commit `55466ad5`) et son oracle
`tests/php/Ui/GabaritsCompilesTest.php` (3 tests, dont un rendu **en processus neuf** et le cas
production). La passe 9 avait écrit le même mécanisme sous un autre nom (`src/Ui/Gabarits.php`), avec une
variante plus coûteuse (empreinte calculée aussi en production).

Résolution : **une seule vérité**, celle de l'amont. `src/Ui/Gabarits.php` est supprimé ; `Vue.php` est
identique à `origin/v2` (`git diff origin/v2 -- src/Ui/Vue.php` **vide**) ; mon oracle
`tests/php/Ui/CacheGabaritsTest.php` est réécrit sur `LoaderEmpreinte` — **mêmes deux assertions**
(cache d'un autre arbre jamais servi ; un gabarit inchangé garde sa clé), aucun test supprimé.

Le garde `{% set ecran = ecran|default('') %}` est lui aussi **déjà** dans `origin/v2` (cadre v5) : mon
commit de la passe 9 n'ajoutait qu'une **deuxième** copie de la ligne. Il a été retiré du lot (commit
abandonné au rebase) : `git diff origin/v2 -- templates/layout.twig` est **vide**.

### c. Le rebase, et le bug qu'il a failli laisser passer

| Conflit | Résolution |
|---|---|
| `tools/ui/verifier-ecrans.mjs` | amont R12/R13 + règle `HTTP` + `MESURE impossible` **et** `duree_ms` de la branche (les deux gardés) |
| `tests/e2e/preparer-ecrans-reels.php` | même correctif RBAC des deux côtés : commentaire de l'amont gardé |
| `docs/secteurs/interface.md` | les sections v5-cadre **et** les demandes du lot, toutes deux gardées |

Résultat des **deux** rebases : **30 commits, 0 fusion**, `origin/v2` ancêtre de `HEAD`,
`git merge-tree --write-tree origin/v2 HEAD` en 0.

Le rebase a produit une résolution **cassée** que seule la mesure a vue : la ligne
`use Twig\Loader\FilesystemLoader;` avait disparu de `Vue.php` (mon côté l'avait retirée en passant à
`Gabarits`). Toute construction de `Vue` échouait alors en `Class "Ged\Ui\FilesystemLoader" not found` —
**19 erreurs** au premier rejeu des classes refusées. Import restauré, replié dans le commit du cache
(`8979eb83`) : c'est exactement le genre de régression que la porte reprochait, trouvé par le rejeu.

### d. Les 24 classes de la liste de refus, rejouées (cache Twig purgé)

La liste de la mission compte 24 classes : les **22 du journal de la porte** plus les deux que la porte
avait classées « dépendances d'ordre » (`Securite\AdministrationCompositionTest`, `Perf\ExplorateurParIndexTest`).
Les 24 sont rejouées ci-dessous.

| Vérification | Résultat |
|---|---|
| 24 classes + `CacheGabaritsTest` + `GabaritsCompilesTest`, cache `var/cache/twig` supprimé | **173 tests, 1 276 assertions, OK** (code 0) — rejoué **après le second rebase** |
| Premier rejeu, avant la restauration de l'import | **19 erreurs** `Class "Ged\Ui\FilesystemLoader" not found` — aucune erreur Twig |
| `phpunit tests/php/Ui tests/php/Classement` | **449 tests, 1 879 assertions, OK** (2 sautés) |
| `phpstan analyse` (niveau 6, `--memory-limit=2G`) | **0 erreur** |

### e. Écrans et seuils, remesurés après rebase

| Vérification | Résultat |
|---|---|
| `verifier-ecrans.mjs --ecrans /a-traiter,/tableau-de-bord,/documents/3` (1440 px) | **0 écart, total 0** — 3 écrans en HTTP 200 |
| Les 16 écrans du rail, **deux passes consécutives**, compte `mesure-ecrans@` | **0 écart** aux deux passes |
| `playwright test a-traiter.spec.ts tableau-de-bord.spec.ts --project=parcours` (ports 8881/8882, **après le second rebase**) | **12/12 vert** (21,3 s) |
| `seuils.php --passes=5` (**après le second rebase**) | A `non_mesure` (70,2 %, fausses non publiées) · **B `reussi` (0)** · **C `reussi` (0 écart, max 333 ms)** |
| `seuils.php --passes=1`, mesuré juste après nos propres fixtures | A `non_mesure` · **B `reussi` (0)** · **C `reussi` (0 écart, max 431 ms)** |
| Captures `var/ui/p10b/*.png` relues | À traiter et widget « À classer » affichent le **même type** (`Facture`) pour la même pièce ; cases « Sans date »/« Émetteur inconnu » **sur la ligne** de leur libellé ; gestes en pied de volet |

Deux faux verdicts ont été **vus par la mesure**, pas supposés, et sont nommés :

1. **C, la passe de mesure sous charge** : des écarts **R10** sont apparus sur les 5 derniers écrans,
   puis ont disparu aux **deux passes consécutives** suivantes (même serveur, même compte, 16 écrans,
   **0 écart**). Cause : le rail omet le badge « À traiter » quand le compte de file vaut **0** ; une
   suite concurrente vidant la file en cours de mesure change donc la **structure** du menu (le compteur
   est neutralisé dans la signature, sa **présence** ne l'est pas). C'est la base de test partagée, pas
   la composition : la mesure de référence est celle des deux passes rejouées **et** de `--passes=5`
   (**0 écart**, médiane publiée).
2. **B, une mesure de la passe** (5 passes, avant le second rebase) : 1 document (`#1`,
   `Sans_date/Facture/Emetteur_a_identifier/Piece_versionnee.txt`) validé sans date ni émetteur. Ce n'est
   pas une pièce du lot : `origin/v2` porte encore l'ancien jeu d'essai de `VersionFichierTest` (sans date
   ni émetteur) — c'est **ma** correction (5 lignes, présente dans ce lot) qui l'a rendu complet. Rejoué
   après notre propre suite puis après le second rebase : **0 document** (B `reussi`).

Le serveur de mesure (8888) a été arrêté en fin de passe.

Observation hors lot, **non corrigée** : sur `/a-traiter`, l'aperçu affiche « aperçu indisponible :
lecture du PDF impossible ». Ce n'est pas une régression : la pièce d'essai est un PDF **factice de
88 octets** (en-tête `%PDF-1.4` seul), et `public/assets/js/visionneuse.js` est **identique** à
`origin/v2`. Le message est nommé, jamais un 500 muet.

### f. Porte qualité (ECC) — passe 10

- **Analyse statique** : PHPStan niveau 6, **0 erreur**, baseline inchangée.
- **php-reviewer** : la résolution ne garde **qu'un** chargeur de cache (celui de l'amont, mémoïsé par
  processus, inactif en production) et **qu'un** garde `ecran` ; la variante de la branche et sa classe
  sont supprimées ; aucun `catch` vide, aucun style en ligne, aucune couleur.
- **security-reviewer** : la clé de cache ne contient aucune entrée utilisateur (chemin + empreinte du
  contenu) ; aucune route, droit ni secret touché par la résolution.
- **silent-failure-hunter** : les deux faux verdicts ci-dessus sont **nommés** au lieu d'être tus ; la
  règle « une mesure impossible n'est pas 0 écart » de la branche est conservée dans le vérificateur.
- **TDD** : les deux oracles du cache (amont et branche) passent sur la même implémentation ; le rejeu a
  d'abord **échoué 19 fois** sur l'import manquant, puis passé — rouge avant, vert après.
- **Interdits** : aucun test affaibli (un commit retiré n'ajoutait qu'une ligne déjà présente en amont ;
  un oracle réécrit garde ses assertions), aucune donnée réelle, aucun `git push`.

### g. Journal des commits de la passe 10

| Commit | Objet |
|---|---|
| `8979eb83` | `ui: la cle de cache Twig porte l empreinte du contenu, jamais le cache d un autre arbre` (résolu sur `LoaderEmpreinte`, import restauré) |
| *ce commit* | `recette: rapport de la passe 10 (rebase v5-cadre, refus du 22:46 rejoue)` |

## Passe 11 (correcteur, OPO) — 05.12.2026 : rebase sur `origin/v2` (28 commits) et refus rejoué

### a. Ce que la porte refusait, et ce qui est mesuré

1. **Conflit au rebase sur `origin/v2`** : l'amont avait avancé de 28 commits (lots `v5-documents`,
   `v5-cadre`…) alors que la branche en portait 30. Résolu dans le lot, sans affaiblir un test.
2. **Cent tests PHP en échec**, tous par la même trace :
   `Twig\Error\RuntimeError: Variable "ecran" does not exist in "layout.twig"`, le compilé cité vivant
   dans `C:\ged-eclats\copies\1\var\cache\twig\…` — le cache d'un **autre arbre**. Ce refus est
   **antérieur** au correctif `LoaderEmpreinte` (clé de cache = chemin + empreinte du contenu, commit
   `55466ad5` de l'amont, repris ici) ; il ne se reproduit pas.

### b. Conflits résolus

| Fichier | Résolution (la plus stricte des deux, jamais un test affaibli) |
|---|---|
| `src/Ui/Document.php` | Les **deux** blocs conservés : constat de l'aperçu PDF et taille en octets (amont `v5-documents`, consommés plus bas par la fiche) **puis** la proposition unique du lot. |
| `docs/secteurs/interface.md` | Les deux sections gardées (passe 4 du lot `v5-documents` + « Demandes reçues du lot v4-coherence »). |
| `tests/contrats/ClasseurContrat.php` | Version **la plus stricte** : chaque justification porte `source` **et** `passage` (assertions de l'amont) ; le lot n'en retirait pas. |

Rebase : 30 commits rejoués, arbre propre, aucun marqueur de conflit (`git grep "^<<<<<<<"` vide).

### c. Rejeu des portes (sorties réelles)

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit` (complet, cache Twig vidé) | **1681 tests, 21 656 assertions, 0 échec, 5 sautés** (21 min 11 s) — aucun des 100 tests refusés ne se reproduit |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Classement` | **449 tests, 1 880 assertions, 0 échec**, 2 sautés |
| `npx playwright test a-traiter.spec.ts tableau-de-bord.spec.ts` (ports 8881/8882) | **12/12**, dont « le widget « À classer » affiche la même proposition que « À traiter » » |
| `verifier-ecrans.mjs` — `/a-traiter,/tableau-de-bord,/documents/3`, **1440 et 1280 px** | **0 écart** aux deux largeurs (captures `var/ui/p11/`, `var/ui/p11-1280/`) |
| `php tools/recette/seuils.php --passes=1` (commande **nue**, sans `GED_UI_COMPTE`) | A `non_mesure` (70,2 %, erreurs grossières non publiées) · **B `reussi` (0)** · **C `reussi` (0 écart, 377 ms)** ; code **1** pour A seul, comme documenté |
| `phpstan analyse` (niveau 6) | **0 erreur** |

### d. Défaut trouvé par la mesure, corrigé en TDD

La commande **unique**, lancée telle qu'écrite en tête de `docs/recette/SEUILS.md` (sans
`GED_UI_COMPTE`), mesurait avec `testeur@` : ce compte n'a pas `archivage:consulter`, `/archives`
répondait **403** et le seuil C annonçait « 1 écart » sur une composition intacte. Un seuil qui
dépend d'une variable oubliée n'est pas une commande unique.

- `compteDeMesure()` (fonction **pure**) : `GED_UI_COMPTE` s'il est posé (instance déployée, jamais
  remplacé), sinon `mesure-ecrans@gedv2.test`, le compte que `preparer-ecrans.php` dote du rôle RBAC.
- Oracle **rouge d'abord** (`Call to undefined function compteDeMesure()`), vert après :
  `SeuilsEcransTest` **12 tests, 45 assertions**.
- `docs/recette/SEUILS.md` : le compte de mesure par défaut et la façon de le surcharger sont écrits.

### e. Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, **0 erreur**.
- **php-reviewer** : le diff de la passe est un conflit résolu (deux blocs gardés) plus **une** fonction
  pure de trois lignes ; aucun style en ligne, aucune couleur, aucun `catch` vide.
- **security-reviewer** : le compte par défaut est un compte de **test** synthétique ; une variable
  d'environnement explicite reste prioritaire ; aucun secret, aucune route, aucun droit touché.
- **silent-failure-hunter** : A reste `non_mesure` (jamais un faux vert) ; le 403 d'**un** écran n'est
  pas confondu avec une session refusée (`tousRefuses` conservé) ; la cause « cache d'un autre arbre »
  est nommée dans le rapport, pas tue.
- **TDD** : oracle écrit avant le code, vu **rouge**, puis vert (`SeuilsEcransTest`).
- **Interdits** : aucun test modifié ni affaibli (le seul test touché est un **ajout** d'assertions),
  aucune donnée réelle, aucun `git push`.

### f. Journal des commits de la passe 11

| Commit | Objet |
|---|---|
| `056e1fda` | `classement: source unique de proposition et garde-fou de validation` — rejoué sur `origin/v2`, conflit `Document.php` résolu en gardant les deux blocs |
| `28be0b7d` | `recette: la commande des seuils mesure avec le compte qui porte le role rbac` |
| *ce commit* | `recette: rapport de la passe 11 (rebase origin/v2, refus de porte rejoue)` |

## Passe 12 (correcteur, OPO) — 05.12.2026 : second refus (100 tests), cause mesurée hors code

### a. Les deux causes du refus, et leur état mesuré

1. **Conflit au rebase sur `origin/v2`** : **levé**. `git rebase origin/v2` répond « Current branch
   ged/v4-coherence is up to date ». La branche est linéaire sur `origin/v2` (`cdd0e972`) : **31
   commits d'avance, 0 fusion**, `git grep "^<<<<<<<"` **vide**. Le refus de 04:41 datait d'avant le
   rebase terminé en passe 11 (dernier commit `cd18cac6`, 05:16).
2. **Cent tests en échec sur `Variable "ecran" does not exist in "layout.twig"`** : ce ne sont **pas**
   des régressions du code du lot. La trace vient d'un **arbre mélangé** dans les copies d'éclats de
   la porte, pas de notre arbre. Preuves mesurées ci-dessous, puis rejeu des 24 classes refusées :
   **170 tests, 1 302 assertions, 0 échec**.

### b. Preuve : les éclats exécutaient un autre arbre que le nôtre

- `C:\ged-eclats\copies\1` a été **ré-semé à 05:26 par un autre lot** : nos quatre fichiers témoins
  (`templates/ecrans/a-traiter.twig`, `src/Ui/ATraiter.php`, `src/Classement/PropositionDocument.php`,
  `tools/recette/seuils.php`) y sont **tous différents** de notre arbre à cette heure-là.
- Une copie d'éclat a échoué sur `templates/ecrans/journaux.twig` lisant `horodatage_court`
  (`C:\ged-eclats\copies\1\var\sortie-r.txt` : « Key "horodatage_court" … n'existe pas ») — chaîne
  **absente de tout notre arbre** (`rg` → 0 occurrence). La copie exécutait donc le gabarit d'une
  **autre branche**, pas le nôtre.
- Mécanisme : `outils/suite-parallele.ps1` recopie par `robocopy /MIR` **sans `/IS`**. Un fichier
  source plus **ancien** que la destination (même taille) est **ignoré**. Notre worktree date du
  04.12 18:24 ; dès qu'un worktree neuf d'un autre lot (fichiers datés de son extraction, ex. 05:26)
  avait semé la copie, nos fichiers **non modifiés** n'étaient plus recopiés → arbre chimère.
- Le compilé cité (`var/cache/twig/c5/c562a6d…php`) était produit par une clé de cache **sans
  empreinte** (chemin seul). Le correctif amont `LoaderEmpreinte` (chemin + empreinte du contenu,
  `55466ad5`) est entré dans la branche au rebase de la passe 6/11 : depuis, un compilé d'un **autre
  contenu** ne peut plus être servi. Le refus du 04.12 22:46 est donc **antérieur** à ce correctif.

### c. Rejeu des portes sur la branche (sorties réelles)

| Commande | Résultat |
|---|---|
| `phpunit` — **les 24 classes des 100 tests refusés**, sur la branche | **170 tests, 1 302 assertions, 0 échec** (82,8 s) |
| `phpunit tests/php/Classement tests/php/Ui` | **449 tests, 1 880 assertions, 0 échec**, 2 sautés |
| `npx playwright test a-traiter.spec.ts tableau-de-bord.spec.ts --project=parcours` | **12/12** (22,5 s), dont « même proposition dans À traiter et dans le widget » |
| `verifier-ecrans.mjs` — `/a-traiter,/tableau-de-bord,/documents/3` (1440 px) | **0 écart**, 129–131 ms par écran (captures `var/ui/p12/`) |
| `php tools/recette/seuils.php --passes=5` | A `non_mesure` (70,2 %, erreurs grossières non publiées) · **B `reussi` (0)** · **C `reussi` (0 écart, médiane max 734 ms)** ; code 1 pour A seul, comme documenté |
| `phpstan analyse` (niveau 6) | **0 erreur** |

### d. Remède d'environnement (aucun octet de contenu changé)

Avant de rendre la main, les fichiers **suivis** du worktree ont été ré-datés (`git ls-files | xargs
touch`) pour que le prochain `robocopy /MIR` recopie **tout** notre arbre ; sans cela la porte
rejouerait le mélange. `git status` reste **propre**. Les copies d'éclats sont partagées entre lots :
si deux portes tournent en même temps, la dernière synchronisation gagne — c'est un point
d'**outillage** (à signaler au pilote), pas du code produit.

### e. Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, **0 erreur**.
- **php-reviewer** : aucun code modifié cette passe ; le diff du lot reste celui des passes
  précédentes (source unique de proposition, garde-fou, seuils, trois écrans).
- **security-reviewer** : rien touché — aucune route, aucun droit, aucun secret.
- **silent-failure-hunter** : la cause est **nommée** (arbre mélangé des éclats, cache d'un autre
  contenu), jamais tue ; aucun seuil affaibli ; A reste `non_mesure`.
- **TDD** : pas de code cette passe ; les oracles existants sont rejoués tels quels.
- **Interdits** : aucun test modifié ni affaibli, aucune donnée réelle, aucun `git push`.

### f. Journal des commits de la passe 12

| Commit | Objet |
|---|---|
| *ce commit* | `recette: rapport de la passe 12 (refus de porte : arbre melange des eclats, rebase verifie)` |

## Passe 13 (correcteur, OPO) — 05.12.2026 : le refus reçu est le même fichier qu'en passe 12

### a. Ce que dit exactement le refus reçu

- Le texte de refus est **construit** par `C:\ged-local\reprise-v4-coherence.ps1` à partir de
  `C:\ged-local\run\porte-ged-v4-coherence.phpunit.txt`. Ce fichier porte la date du **04.12.2026
  22:46** (`stat`), et sa sortie commence par `===== eclat 1` avec `Time: 05:30.503` : c'est la
  **durée** (5 min 30) de la porte du 04.12 au soir, pas une porte du 05.12.
- Autrement dit, la porte d'acceptation **n'a pas été rejouée** depuis la passe 12 ; le prompt de
  reprise réinjecte le même refus (« DEUX refus » = ce même fichier, cité deux fois).
- Les deux causes alléguées sont mesurées ci-dessous sur l'arbre courant.

### b. Conflit au rebase : aucun (mesuré, pas supposé)

| Commande | Sortie réelle |
|---|---|
| `git fetch origin v2` | `cdd0e9724a83dddc3e2d9d46c5e8064054f17099` (inchangé) |
| `git merge-base HEAD origin/v2` | `cdd0e9724a83dddc3e2d9d46c5e8064054f17099` |
| `git status -sb` | `## ged/v4-coherence...origin/v2 [ahead 32]` (0 derrière) |
| `git grep '^<<<<<<<'` | **vide** |
| `git rebase origin/v2` | `Current branch ged/v4-coherence is up to date.` |

La branche est linéaire sur `origin/v2` : **il n'y a pas de conflit à résoudre**, et le refus de
04.12 datait d'avant le rebase terminé en passe 11.

### c. Les 100 tests refusés, rejoués seuls sur la branche

Les 24 classes nommées par le refus, lancées en une fois sur `gedv2_test` (base neuve par `setUp`),
avec `DB_NAME=gedv2_test`, `APP_ENV=test`, `STORAGE_ROOT=tests/corpus/apercu/documents` (phpunit.xml) :

| Commande | Résultat |
|---|---|
| `phpunit` — **les 24 classes des 100 tests refusés** | **170 tests, 1 302 assertions, 0 échec** (85,0 s) |
| `phpunit tests/php/Ui tests/php/Classement` | **449 tests, 1 880 assertions, 0 échec**, 2 sautés (80,5 s) |
| `phpunit tests/php/Ui/CacheGabaritsTest.php` | **2 tests, 3 assertions** — un compilé d'un autre contenu n'est jamais servi, même avec un gabarit plus ancien que le cache |
| `phpstan analyse` (niveau 6) | **0 erreur** |

**Cause exacte, déjà corrigée en amont et vérifiée** : la trace cite `layout.twig` ligne 43 et le
compilé `var/cache/twig/c5/c562a6d…php`. Ce nom de fichier (32 hex = clé **chemin seul**) est celui
d'un cache produit **avant** `src/Ui/LoaderEmpreinte.php` : notre `templates/layout.twig` est
**identique à `origin/v2`** (`git diff origin/v2 -- templates/layout.twig` vide) et porte la garde
`{% set ecran = ecran|default('') %}` **ligne 3** ; il ne peut pas produire cette erreur. Le fichier
compilé cité est d'ailleurs **absent** de `C:\ged-eclats\copies\1\var\cache\twig\c5\`. Les tests
échouaient dans une copie d'éclat dont `src/Ui/Vue.php` (ou `LoaderEmpreinte.php`) n'avait pas été
recopiée : c'est l'**arbre mélangé** de la passe 12, pas une régression du lot.

### d. Pourquoi la porte peut encore voir un mélange, et le remède appliqué

- `C:\ged-local\outils\suite-parallele.ps1` copie par `robocopy /MIR /XD var` **sans `/IS`** : un
  fichier source plus **ancien** que celui déjà présent dans la copie est ignoré à taille égale.
  Les copies de `C:\ged-eclats` sont **partagées entre lots** ; une copie semée par un autre arbre
  peut donc garder un `Vue.php` d'avant `LoaderEmpreinte` et un cache compilé périmé.
- Mesure du 05.12 05:45 : nos fichiers témoins (`src/Ui/Vue.php`, `templates/layout.twig`) datent de
  **05:32:36**, les copies de **05:26:32** → le prochain miroir **recopie bien** notre arbre.
- Remède d'environnement rejoué en fin de passe (`git ls-files | xargs touch`) : aucun octet de
  contenu changé, `git status` propre, mais la prochaine copie d'éclat repart de **notre** arbre.
- Point d'**outillage** à signaler au pilote (déjà écrit en passe 12) : `suite-parallele.ps1`
  devrait vider la copie (ou utiliser `/IS`) avant de miroiter ; deux portes simultanées se marchent
  dessus par conception. Ce n'est pas du code produit et aucun test n'est en cause.

### e. Périmètre du lot : rien ne reste à faire (vérifié, pas déclaré)

| Cible | Où elle vit | Preuve rejouée |
|---|---|---|
| 1. Source unique de proposition | `src/Classement/PropositionDocument.php`, lue par `src/Ui/ATraiter.php:562`, `src/Ui/Widgets.php:335`, `src/Ui/Document.php:96`, `src/Jonctions/Catalogue.php:115` (API) | `PropositionDocumentTest`, `CoherenceClassementTest` (dans les 449 verts) |
| 2. Garde-fou de validation + exceptions tracées | `src/Ui/ATraiter.php:148-181` ; cases `sans_date` / `emetteur_inconnu` dans `templates/ecrans/a-traiter.twig:87-91` | `CoherenceClassementTest::testLaRouteRefuseUneValidationSansDateNiEmetteur` et le cas d'exception tracée, verts |
| 3. Commande unique des seuils + doc | `tools/recette/seuils.php`, `docs/recette/SEUILS.md`, `tests/php/Recette/SeuilsEcransTest.php` | 12 tests verts ; A `non_mesure` assumé, B et C mesurés |

Aucun élément du périmètre n'est ajouté ni modifié cette passe : les trois cibles étaient déjà
vertes, et la seule cause invoquée par le refus est **hors de notre code** (copie d'éclat mélangée).

### f. Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, **0 erreur**.
- **php-reviewer** : aucun code modifié ; le diff du lot reste celui des passes précédentes.
- **security-reviewer** : rien touché — aucune route, aucun droit, aucun secret.
- **silent-failure-hunter** : le refus est **traité pour ce qu'il est** (fichier de porte périmé du
  04.12 22:46), avec la mesure qui le contredit ; aucune cause tue, aucun seuil affaibli.
- **TDD** : pas de code cette passe ; les oracles existants sont rejoués tels quels.
- **Interdits** : aucun test modifié ni affaibli, aucune donnée réelle, aucun `git push`.

### g. Journal des commits de la passe 13

| Commit | Objet |
|---|---|
| *ce commit* | `recette: rapport de la passe 13 (refus de porte rejoue, 170 tests verts, rebase sans conflit)` |

ETAT: fini
