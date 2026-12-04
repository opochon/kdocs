# Lot v4-coherence — une seule vérité du classement et des garde-fous de confiance

Date : 2026-12-04 · Agent : DeepCode (correcteur, trigramme OPO) · Juge : Claude Code.
Secteurs touchés : Classement (source unique), Interface (écrans, JS), Jonctions (API), Recette (seuils).
Passe 2 : rejeu de la porte, correction du tableau de bord (miniature 404) et de l'écart R4 d'À traiter,
mesure exacte de la cause du seuil C.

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

## Seuils mesurés (sortie réelle, passe 2)

Commande :

```bash
DB_NAME=gedv2_test APP_ENV=test GED_UI_COMPTE=mesure-ecrans@gedv2.test \
GED_UI_MOT_DE_PASSE='MotDePasse-Test-2026!' \
php tools/recette/seuils.php --base=http://127.0.0.1:8871
```

| Id | Seuil | Mesure | Verdict |
|---|---|---|---:|
| A | ≥ 50 % classés seuls, sans erreur grossière | 6,9 % (banc Paperless, 80 % d'entraînement) | **échec** |
| B | 0 document validé sans date ni émetteur | 0 document | **réussi** |
| C | 0 écart R1..R9 sur le rail, rendu ≤ 1 500 ms | 0 écart ; rendu max 5 527 ms | **échec (temps)** |

Code de sortie : **1** (juste : A et C ne passent pas). A échoue pour la raison métier connue : le
banc Paperless publie 6,9 % de validations seules, très loin des 50 % exigés, et ne publie pas encore
le nombre de validations fausses isolé.

C mesure **0 écart** sur les 16 écrans. Son dépassement de temps n'est pas seulement la charge de la
machine : avec un **compte réel** porteur du rôle RBAC, la première vérification de permission d'une
requête construit le schéma Yii (`Droits::permissionsPourCompte()` → `MigrationDroits::managerRbac()`),
soit ~0,8 s par table RBAC et **~2,1 s par requête** (2 129 / 2 182 / 1 995 ms sur trois processus
neufs) ; les écrans passent alors à 2,3–6,8 s. Avec le compte synthétique `testeur@` (permissions de
session, sans RBAC), les mêmes écrans rendent en 0,4–1,1 s. La correction appartient à la couche
**Sécurité/Droits** (cache inter-requêtes de la présence des tables, ou `SELECT 1 … LIMIT 1` au lieu
de `getTableSchema`) : demande ci-dessous, le seuil C reste rouge tant qu'elle n'est pas faite.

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
  miniature est bornée (existence de fichier, chemin sans `..` ni absolu).
- **security-reviewer** : la route de validation existante garde ses contrôles (permission
  `documents:traiter`, CSRF) ; les nouvelles cases ne changent ni route ni droit. Les exceptions
  sont bornées dans le `.meta.json` et tracées avec l'acteur nommé. Aucun secret, aucune donnée
  réelle. Le chemin relu pour la miniature est validé (pas de `..`, pas d'absolu).
- **silent-failure-hunter** : une base illisible pour le seuil B donne `non_mesure` avec la cause ;
  un journal d'audit indisponible est nommé dans le journal d'erreurs PHP et ne défait pas une
  validation déjà écrite ; le vérificateur sans sortie rend C `non_mesure` ; une navigation en
  échec n'est plus comptée comme conformité. Aucun `catch` vide ajouté.
- **TDD** : les oracles PHP, le parcours E2E du widget, l'oracle de miniature et la mesure R4 ont
  d'abord échoué sur le code d'avant, puis sont passés au vert. Le test de `RecetteRc1Test` qui
  vérifiait l'ancien calcul du rangement a été adapté **sans affaiblir** le comportement vérifié
  (le chemin affiché vient désormais du serveur, toujours sans barre double).
- **Interdits** : aucun test affaibli, aucune donnée réelle, aucun `git push`.

## Reste / demandes

- **Sécurité / Droits (demande, hors secteur)** : supprimer le coût de ~2,1 s par requête pour un
  compte RBAC. Le coupable est `MigrationDroits::managerRbac()`, qui appelle `getTableSchema()` sur
  chaque table RBAC à chaque requête ; le schéma Yii n'est pas partagé entre requêtes PHP. Deux
  options mesurables : cache fichier/APCu de la présence des tables, ou `SELECT 1 FROM <table>
  LIMIT 1` en `try/catch` (moins d'1 ms, même refus nommé si la table manque). Tant que ce n'est pas
  fait, le seuil C reste rouge pour tout utilisateur réel.
- **Recette / fixtures (demande, hors lot)** : `tests/e2e/preparer-v2-11.php` et
  `preparer-ecrans-reels.php` doivent affecter le rôle RBAC au compte réel qu'ils créent (comme le
  fait `preparer-ecrans.php` avec `Droits::affecterRole`), sinon leurs parcours reçoivent 403.
- **Classement** : publier dans le rapport du banc le nombre de validations fausses isolé (JSON
  `valides_faux`) pour que le seuil A puisse être mesuré sans ambiguïté ; le taux de 6,9 % reste le
  vrai sujet métier.
- **Recette** : mesurer B sur une base de déploiement, ou après `preparer-ecrans.php` sur
  `gedv2_test` (il marque absentes les pièces des autres fonds) ; les jeux d'essai PHPUnit valident
  désormais avec date et émetteur.

## Journal des commits de la passe 2

| Commit | Objet |
|---|---|
| `51df6f59` | `ui: le tableau de bord n'annonce pas une miniature absente` |
| `d9b67d82` | `recette: une mesure d'ecran impossible n'est jamais 0 ecart` |
| `a90ab86c` | `ui: a-traiter, le message de manques ne pousse plus les gestes hors du volet` |
| `a379146e` | `ui: les pieces validees des tests portent date et emetteur (seuil B)` |

ETAT: fini
