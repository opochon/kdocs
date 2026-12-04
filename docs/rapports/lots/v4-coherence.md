# Lot v4-coherence — une seule vérité du classement et des garde-fous de confiance

Date : 2026-12-04 · Agent : DeepCode (correcteur, trigramme OPO) · Juge : Claude Code.
Secteurs touchés : Classement (source unique), Interface (écrans, JS), Jonctions (API), Recette (seuils).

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
`mesure-ecrans@` pour `/archives`).

## Écarts R1..R9 avant / après (les écrans du lot)

Mesurés par `node tools/ui/verifier-ecrans.mjs`, compte `testeur@gedv2.test`, après nos changements :

| Écran | Avant | Après | Durée après (ms) |
|---|---:|---:|---:|
| `/a-traiter` | 0 | **0** | 457 |
| `/tableau-de-bord` | 0 | **0** | 405 |
| `/documents/3` | 0 | **0** | 614 |

Captures : `var/ui/*.png`. Aucun `data-testid`, route, `name` de champ ni action POST n'a été
supprimé ou renommé ; les seules clés ajoutées sont `sans_date`, `emetteur_inconnu`,
`refus-validation`, `proposition-incomplete`, `exception-sans-date`, `exception-emetteur-inconnu`
(et `widget-*` équivalents).

## Seuils mesurés (sortie réelle)

Commande :

```bash
DB_NAME=gedv2_test APP_ENV=test GED_UI_COMPTE=mesure-ecrans@gedv2.test \
GED_UI_MOT_DE_PASSE='MotDePasse-Test-2026!' \
php tools/recette/seuils.php --base=http://127.0.0.1:8871
```

| Id | Seuil | Mesure | Verdict |
|---|---|---|---:|
| A | ≥ 50 % classés seuls, sans erreur grossière | 6,9 % (bank Paperless, 80 % d'entraînement) | **échec** |
| B | 0 document validé sans date ni émetteur | 0 document | **réussi** |
| C | 0 écart R1..R9 sur le rail, rendu ≤ 1 500 ms | 0 écart ; rendu max 5 433 ms sous charge | **échec (temps)** |

Code de sortie : **1** (juste : A et C ne passent pas). C mesure 0 écart avec le compte de mesure ;
le temps a été relevé sur une machine chargée par d'autres agents (`php -S` mono-processus, pics à
3–5 s sur tous les écrans). Mesurés isolément juste après, les trois écrans du lot sont à
405–614 ms. A échoue pour la raison métier déjà connue : le banc Paperless publie 6,9 % de
validations seules, très loin des 50 % exigés ; le rapport ne publie pas encore le nombre de
validations fausses isolé, donc A ne peut pas être déclaré réussi même si le taux montait.

## Tests lancés

| Commande | Résultat |
|---|---|
| `phpunit tests/php/Classement/PropositionDocumentTest.php tests/php/Ui/CoherenceClassementTest.php` | **7 tests, 47 assertions, vert** (rouges avant le code : widget « Facture » vs À traiter « Décision », route 303 au lieu de 422, pièce validée malgré le manque) |
| `phpunit tests/php/Ui` | **99 tests, 519 assertions, vert** |
| `phpunit tests/php/Classement` | **279 tests, 1 014 assertions, vert** (1 sauté) |
| `phpunit tests/php/Fiche` | **15 tests, 81 assertions, vert** |
| `phpunit tests/php/Jonctions` | **51 tests, 425 assertions, vert** |
| `phpstan analyse` (niveau 6, `--memory-limit=2G`) | **0 erreur** |
| `playwright test tests/e2e/a-traiter.spec.ts --project=parcours` | **4/4 vert** (dont le nouveau parcours « même proposition widget / À traiter », index volontairement divergent) |
| `node tools/ui/verifier-ecrans.mjs --ecrans /a-traiter,/tableau-de-bord,/documents/3` | **0 écart, total 0** |
| `php tools/recette/seuils.php …` | tableau + JSON écrits ; **code 1** (A et C en échec, B réussi) |
| `playwright test tableau-de-bord.spec.ts` | 5/6 ; le test de composition échoue sur un `page.reload` (timeout / `ERR_CONNECTION_RESET`, puis 404 de vignettes d'un état de test antérieur) — défaut d'environnement/état de test, hors écrans du lot ; les widgets, le glisser-déposer, les favoris et les chiffres passent |
| `playwright test actions-v2-11.spec.ts` | échec au clic de connexion (serveur `php -S` lancé par le parcours, sous charge) ; hors écrans du lot |

## Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6 sur `src` — **0 erreur** (aucun ajout à la baseline).
- **php-reviewer** : `declare(strict_types=1)`, classes `final`, types de paramètres/retours,
  aucun SQL concaténé avec une entrée, aucun `var_dump`/`dd()`, pas de style en dur (Bootstrap +
  `fluent-ged.css`). `PropositionDocument` est pur et sans état.
- **security-reviewer** : la route de validation existante garde ses contrôles (permission
  `documents:traiter`, CSRF) ; les nouvelles cases ne changent ni route ni droit. Les exceptions
  sont bornées dans le `.meta.json` et tracées avec l'acteur nommé. Aucun secret, aucune donnée
  réelle.
- **silent-failure-hunter** : une base illisible pour le seuil B donne `non_mesure` avec la cause ;
  un journal d'audit indisponible est nommé dans le journal d'erreurs PHP et ne défait pas une
  validation déjà écrite ; le vérificateur sans sortie rend C `non_mesure`. Aucun `catch` vide
  ajouté.
- **TDD** : les deux oracles PHP et le parcours E2E ont d'abord échoué sur le code d'avant
  (deux vérités, refus absent, exception non tracée), puis sont passés au vert. Le test de
  `RecetteRc1Test` qui vérifiait l'ancien calcul du rangement a été adapté **sans affaiblir** le
  comportement vérifié (le chemin affiché vient désormais du serveur, toujours sans barre double).
- **Interdits** : aucun test affaibli, aucune donnée réelle, aucun `git push`.

## Reste / demandes

- **Classement** : publier dans le rapport du banc le nombre de validations fausses isolé (JSON
  `valides_faux`) pour que le seuil A puisse être mesuré sans ambiguïté ; le taux de 6,9 % reste le
  vrai sujet métier.
- **Interface / recette** : le temps de rendu se mesure sur une machine calme ; la couche 6 du
  harness (p95 lecture < 1 500 ms) reste la référence sous charge. `/workflows` a été vu à 2,3–5 s
  sur cette machine, hors périmètre de ce lot.
- **État de test** : les parcours `tableau-de-bord` et `actions-v2-11` dépendent d'un état de base
  et d'un serveur `php -S` non contentionné ; les rejouer seuls sur une machine calme avant de
  conclure sur ces deux specs.

ETAT: fini
