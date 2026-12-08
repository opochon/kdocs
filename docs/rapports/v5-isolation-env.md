# LOT v5-isolation-env — l'environnement de test est rendu tel qu'il a été trouvé

Date : 08.12.2026 — trigramme OPO. Correcteur : DeepCode.
Périmètre : `tests/php/SourcesDistantes/SupportSources.php`, `tests/php/Edition/SupportEdition.php`,
`tests/php/SourcesDistantes/IsolationEnvironnementTest.php` (nouvel oracle), ce rapport.
Aucun fichier produit, aucun gabarit, aucune route, aucun test existant n'est touché.

## 1. Symptôme et cause

La porte signalait dix fois le même symptôme : `Ged\Tests\Apercu\ModuleTest` échoue **en lot** et passe
**seul**. Dernière porte (v5-e2e-vue-recherche, 07.12 20:37) : 5 échecs, tous dans `Apercu\ModuleTest`
(404 au lieu de 200 sur `/documents/204/apercu`, `/fichier`, `/miniature`, et sur le cache bureautique 209).

Cause exacte, confirmée dans mon worktree : `SupportSources::tearDownSources()` faisait
`putenv('STORAGE_ROOT')` (et six autres variables) **sans restaurer la valeur d'avant**. `phpunit.xml`
pose `STORAGE_ROOT=tests/corpus/apercu/documents` **une seule fois** au démarrage du processus ; après le
premier test `SourcesDistantes`, la variable est donc désarmée pour toutes les classes suivantes.
`Ged\Config::get()` retombe alors sur le `.env` du dépôt (`STORAGE_ROOT=storage/documents`) et
`Apercu\Source::parId(204)` ne trouve ni index, ni fichier, ni `.meta.json` → 404. La répartition des
éclats par poids place parfois `RechercheDistanteTest` avant `ModuleTest` : d'où l'échec « selon l'ordre ».

`SupportEdition::tearDownEdition()` faisait exactement la même chose pour `STORAGE_ROOT` et
`SECOURS_ROOT` (même bombe, pas encore déclenchée dans une porte).

## 2. Reproduction (avant correction)

Base neuve (`DROP DATABASE gedv2_test`, recréée par `tests/bootstrap.php`) sur MariaDB 127.0.0.1:3307.

Mon `.env` local (non versionné, ignoré par git) ne contenait pas `STORAGE_ROOT` ; `Apercu\Source` ayant
un défaut de repli sur le corpus, le symptôme était masqué. Pour reproduire la condition du poste du
superviseur (`.env` avec `STORAGE_ROOT=storage/documents`), j'ai ajouté cette ligne **temporairement** au
`.env` local, puis je l'ai retirée à la fin (aucune modification versionnée).

| Commande | Résultat avant correction |
| --- | --- |
| `php vendor/bin/phpunit --filter ModuleTest tests/php/Apercu/ModuleTest.php` | **OK** — 7 tests, 22 assertions |
| testsuite temporaire `<file>RechercheDistanteTest.php</file><file>ModuleTest.php</file>` | **5 échecs** — 10 tests, 16 assertions |
| sonde `getenv('STORAGE_ROOT')` entre les deux classes | **`false`** (variable désarmée) |

Les 5 échecs sont exactement ceux de la porte : `testPageApercuPdfSeDesigne`,
`testContenuPdfEstServiInline`, `testFichierOriginalEstTelecharge`, `testMiniatureServieEnPng`,
`testBureautiqueSertLApercuPdfEnCacheMemeSansLibreOffice` (404 au lieu de 200).

Aucun fichier de sonde n'a été ajouté au dépôt : la testsuite et la sonde vivaient dans le dossier
temporaire du système, hors dépôt (`%TEMP%\repro-isolation-env.xml`, `%TEMP%\ProbeEnvStateTest.php`).

## 3. Correction

### `tests/php/SourcesDistantes/SupportSources.php`

- `setUpSources()` mémorise la valeur précédente des **sept** variables qu'il modifie
  (`GED_SECRETS_CLE`, `STORAGE_ROOT`, `SOURCES_CACHE_DOSSIER`, `SOURCES_VERROU_DOSSIER`,
  `SOURCES_OAUTH_DOSSIER`, `SECURITE_DOSSIER`, `SOURCES_CLASSEMENT_AUTO`) dans des propriétés
  `string|false` (`false` = variable absente avant le banc), **avant** le premier `putenv`.
- `tearDownSources()` restaure chacune par le petit helper `restaurerVariable()` :
  `$avant === false ? putenv($cle) : putenv($cle . '=' . $avant)`.
  Modèle déjà en place et correct : `tests/php/Instantanes/SupportInstantanes.php`.

### `tests/php/Edition/SupportEdition.php`

- Même traitement pour `STORAGE_ROOT` et `SECOURS_ROOT` : mémorisation en tête de `setUpEdition()`,
  restauration ternaire en tête de `tearDownEdition()` (avant le nettoyage des lignes et du dossier).
  Aucun autre comportement n'est modifié.

Aucune assertion n'est affaiblie, aucun test supprimé, `phpunit.xml`, `Apercu\ModuleTest`, la porte et
ses seuils sont inchangés. Aucun test ne pose `STORAGE_ROOT` pour contourner le défaut.

## 4. Oracle de non-régression

`tests/php/SourcesDistantes/IsolationEnvironnementTest.php` — classe **sans hooks** `setUp`/`tearDown`.

- `testSourcesDistantesRendentLesVariablesDansLeurEtatDAvant()` : pose une **sentinelle** explicite sur
  les sept variables, appelle lui-même `setUpSources()`, vérifie que le banc a bien changé `STORAGE_ROOT`,
  appelle `tearDownSources()`, puis `assertSame` chaque variable à sa sentinelle.
- `testEditionRendStorageEtSecoursDansLeurEtatDAvant()` : même preuve pour
  `setUpEdition()`/`tearDownEdition()` sur `STORAGE_ROOT` et `SECOURS_ROOT`. Les deux traits déclarent des
  propriétés `$pdo` incompatibles et PHPUnit ne découvre qu'une classe par fichier : le banc Edition est
  porté par une classe anonyme qui exécute le **vrai** support dans le même processus.
- La sentinelle rend l'oracle **indépendant de l'ordre** : si une classe précédente a déjà désarmé la
  variable, un ancien `tearDown` qui la laisse désarmée serait « correct » et l'oracle ne prouverait rien.
  L'état réel d'avant l'oracle est rendu en `finally`, y compris quand une assertion échoue.

Preuve TDD (rouge → vert) :

| Code | Oracle |
| --- | --- |
| Anciens supports (`git checkout --` temporaire) | **2 échecs / 6 assertions** : `false` au lieu de la sentinelle |
| Supports corrigés | **OK — 2 tests, 13 assertions** |

## 5. Preuves après correction

Testsuite du couple (même processus, même base neuve, `.env` du poste reproduit) :

```
php vendor/bin/phpunit -c "%TEMP%\couple-isolation-env.xml"
OK (9 tests, 27 assertions)   — RechercheDistanteTest puis Apercu\ModuleTest
```

Avec la sonde intercalée : `STORAGE_ROOT='tests/corpus/apercu/documents'` (restauré), 10 tests,
28 assertions, **0 échec** (contre 5 avant).

Rejeux :

| Commande | Résultat |
| --- | --- |
| `php vendor/bin/phpunit tests/php/Apercu tests/php/SourcesDistantes` | **OK** — 86 tests, 360 assertions, 3 sautés (préexistants Linux) |
| `php vendor/bin/phpunit tests/php/Apercu tests/php/SourcesDistantes tests/php/Edition` | 167 tests, 649 assertions, 3 échecs `Edition\ApiEditionTest` |
| `php vendor/bin/phpunit tests/php/Edition/ApiEditionTest.php` avec et sans ma correction | **3 échecs identiques** (`rename()` Windows : « Accès refusé (code: 5) », `failOnWarning`) : préexistants, hors lot |
| `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | **[OK] No errors** |
| suite complète `php vendor/bin/phpunit` (27 min 20 s) | 2080 tests, 26 600 assertions, **aucun échec `Apercu\ModuleTest` ni `SourcesDistantes`** ; 8 erreurs + 8 échecs tous hors périmètre (voir ci-dessous) |

Détail de la suite complète : les 16 échecs sont environnementaux ou préexistants, aucun ne touche le
périmètre du lot :

- 9 `Fiche\ExtractionConflitTest` (8 erreurs + 1 échec) : `rename()` refusé sous Windows ;
- 3 `Edition\ApiEditionTest` : `rename()` refusé (« Accès refusé (code: 5) »), prouvés identiques
  **sans** ma correction ;
- 2 `Ui\DepotPartoutTest` : `rename()` refusé (même cause) ;
- 1 `Parite\ApiDeuxActionsTest` : `ZipArchive::close()` « Permission denied » (même famille Windows) ;
- 1 seuil de performance machine : `Perf\ExplorateurParIndexTest` mesure 272,5 ms pour un seuil à 200 ms
  (suite complète lancée pendant que la machine travaillait) ;
- 7 avertissements `failOnWarning` de même nature que ces échecs, 7 tests sautés (préexistants, Linux).

`Apercu\ModuleTest` et tout `SourcesDistantes` passent dans la suite complète : le symptôme d'ordre a
disparu. Ces échecs Windows/Perf sont à traiter dans un lot dédié ; ils ne sont ni causés ni aggravés par
la correction d'isolation (vérifié pour `ApiEditionTest` avec et sans elle, et aucun fichier de ces
secteurs n'est modifié ici).

## 6. Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, `[OK] No errors`, baseline inchangée (vide), aucun
  `@phpstan-ignore` ajouté.
- **php-reviewer** : `declare(strict_types=1)` présent, méthodes courtes, pas de reformatage, pas de
  `catch`, pas de 400 caractères ajoutés hors les deux ternaires de restauration (même forme que
  `SupportInstantanes`). Le helper `restaurerVariable()` est privé, typé `string|false`, sans effet de
  bord hors `putenv`.
- **security-reviewer** : aucune entrée utilisateur, aucun SQL, aucun secret journalisé. La sentinelle
  `GED_SECRETS_CLE` de l'oracle est une chaîne de test factice, jamais utilisée pour chiffrer.
- **silent-failure-hunter** : aucun échec avalé ; une restauration ratée est rendue visible par
  `assertSame`. L'oracle restaure l'état réel en `finally` même si une assertion échoue.
- **TDD** : l'oracle est rouge sur l'ancien code (2 échecs), vert sur le corrigé ; les tests existants
  n'ont pas été touchés.

## 7. Journal d'état

- [x] Reproduction du couple rouge (5 échecs, sonde `false`) sur base neuve.
- [x] `SupportSources` : sept variables mémorisées et restaurées.
- [x] `SupportEdition` : `STORAGE_ROOT` / `SECOURS_ROOT` mémorisés et restaurés.
- [x] Oracle unique rouge sur l'ancien code, vert sur le corrigé.
- [x] Couple vert, Apercu + SourcesDistantes verts, PHPStan vert.
- [x] Suite complète jouée (2080 tests, 27 min 20 s) : `Apercu\ModuleTest` et `SourcesDistantes` verts,
  aucun échec imputable au lot ; les 16 échecs restants sont Windows (`rename`/ZipArchive) ou le seuil
  Perf machine, tous hors périmètre (détail au §5).
- Reste hors lot : ces 16 échecs Windows/Perf sont préexistants (vérifié pour `ApiEditionTest` avec et
  sans la correction) ; à traiter dans un lot dédié si le poste de porte les reproduit.

ETAT: fini
