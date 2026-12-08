# LOT v5-isolation-socle — un test qui oublie de restaurer l'environnement

Date : 08.12.2026 — trigramme OPO. Correcteur : DeepCode.
Périmètre : `tests/php/Ui/CoherenceClassementTest.php`, `tests/php/Ui/SuggestionReglesEcranTest.php`,
`tests/php/Recherche/SemblablesTest.php` (oubli réel du balayage), `tests/php/Socle/IsolationCorpusTest.php`
(nouvel oracle), ce rapport.
Aucun fichier produit, aucun gabarit, aucune route, aucun test existant supprimé ou renommé.

## 1. Symptôme et cause

La porte signalait encore `Ged\Tests\Apercu\ModuleTest` : 5 échecs (404 au lieu de 200 sur
`/documents/204/apercu`, `/fichier`, `/miniature`, et sur le cache bureautique 209), **en lot** et
**vert seul** — la ligne « DÉPENDANCES D'ORDRE » de la dernière passe, celle qui a accepté
`v5-isolation-env`. La cause de ce lot précédent (`putenv` qui désarmait sans restaurer) était réelle
mais n'était pas la seule.

Ici, l'environnement n'est pas désarmé : il est **laissé sur un dossier temporaire**. Deux classes
`tests/php/Ui` utilisent le trait `SupportCorpus` et appellent `$this->setUpCorpus()` dans `setUp()`
sans jamais appeler `$this->tearDownCorpus()` :

1. `tests/php/Ui/CoherenceClassementTest.php` ;
2. `tests/php/Ui/SuggestionReglesEcranTest.php`.

`SupportCorpus::setUpCorpus()` fait `putenv('STORAGE_ROOT=' . $racine . '/fonds')` (racine éphémère),
et `tearDownCorpus()` la restitue. Sans le second, `STORAGE_ROOT` reste sur
`%TEMP%/gedv2-socle-xxxxxxxx/fonds` pour toutes les classes suivantes du processus : `Ged\Config`
lit l'environnement d'abord, `Ged\Apercu\Source::parId(204)` et `(209)` ne trouvent ni index ni
fichier, d'où les 404.

Le piège n'est pas dans le trait : `SupportCorpus` offre `tearDownCorpus()` mais aucun `tearDown()`
automatique. Le bon modèle est `SupportClassement`, qui définit dans le trait
`protected function tearDown(): void { $this->tearDownClassement(); }`.

## 2. Reproduction avant correction

Les artefacts de la porte (`C:\ged-eclats`, `C:\ged-local`) ne sont pas présents sur ce poste : la
testsuite a été reconstruite à l'identique **dans le worktree**, en respectant l'ordre fautif
(`CoherenceClassementTest` puis `Apercu\ModuleTest`). Fichier temporaire `var/repro-isolation.xml`
(dossier `var/`, ignoré par git, supprimé à la fin du lot) ; base `gedv2_test` recréée par
`tests/bootstrap.php` sur MariaDB 127.0.0.1:3307 ; `phpunit.xml` force
`STORAGE_ROOT=tests/corpus/apercu/documents`.

| Commande | Résultat avant correction |
| --- | --- |
| `php vendor/bin/phpunit -c var/repro-isolation.xml` (`CoherenceClassementTest` puis `ModuleTest`) | **5 échecs** — 10 tests, 35 assertions |
| `php vendor/bin/phpunit -c var/repro-isolation-sans.xml` (`ModuleTest` seul) | **OK** — 7 tests, 22 assertions |

Les cinq échecs sont exactement ceux de la porte :

```
1) Ged\Tests\Apercu\ModuleTest::testPageApercuPdfSeDesigne
   Failed asserting that 404 is identical to 200.
2) Ged\Tests\Apercu\ModuleTest::testContenuPdfEstServiInline
   Failed asserting that 404 is identical to 200.
3) Ged\Tests\Apercu\ModuleTest::testFichierOriginalEstTelecharge
   Failed asserting that 404 is identical to 200.
4) Ged\Tests\Apercu\ModuleTest::testMiniatureServieEnPng
   Failed asserting that 404 is identical to 200.
5) Ged\Tests\Apercu\ModuleTest::testBureautiqueSertLApercuPdfEnCacheMemeSansLibreOffice
   la page rendue ne contient pas data-categorie="pdf"
FAILURES! Tests: 10, Assertions: 35, Failures: 5.
```

## 3. Correction

### `tests/php/Ui/CoherenceClassementTest.php` et `tests/php/Ui/SuggestionReglesEcranTest.php`

Ajout, à l'identique dans les deux classes, après `setUp()` :

```php
    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }
```

Aucune autre ligne changée, aucune assertion touchée, aucun test renommé.

### `tests/php/Recherche/SemblablesTest.php` (oubli réel trouvé au balayage)

Même défaut, même correction avec `$this->tearDownRecherche()`. `SupportRecherche::setUpRecherche()`
pose lui aussi un `STORAGE_ROOT` temporaire et son `tearDownRecherche()` le restitue ; la classe
appelait le premier sans le second.

## 4. Balayage des traits `Support*`

Méthode : pour chaque trait `tests/php/**/Support*.php`, relevé de `setUpXxx`/`tearDownXxx` et de
l'éventuel `tearDown()` automatique ; puis, pour chaque classe qui appelle `$this->setUpXxx(`, contrôle
qu'elle appelle aussi `$this->tearDownXxx(` (ou hérite du `tearDown()` automatique du trait).
Résultat après correction :

| Trait | `setUp` / `tearDown` | `tearDown()` auto | Classes liées | Sans `tearDown` |
| --- | --- | --- | ---: | ---: |
| `SupportCorpus` | `setUpCorpus` / `tearDownCorpus` | non | 45 | 0 |
| `SupportRelations` | `setUpRelations` / `tearDownRelations` | non | 2 | 0 |
| `SupportVues` | `setUpVues` / `tearDownVues` | non | 1 | 0 |
| `SupportPermissions` | `setUpPermissions` / `tearDownPermissions` | non | 6 | 0 |
| `SupportEdition` | `setUpEdition` / `tearDownEdition` | non | 6 | 0 |
| `SupportClassesMetadata` | `setUpClassesMetadata` / `tearDownClassesMetadata` | non | 3 | 0 |
| `SupportSauvegarde` | `setUpSauvegarde` / `tearDownSauvegarde` | non | 5 | 0 |
| `SupportWorkflows` | `setUpWorkflows` / `tearDownWorkflows` | non | 12 | 0 |
| `SupportFondsPerf` | `setUpFondsPerf` / `tearDownFondsPerf` | non | 4 | 0 |
| `SupportSources` | `setUpSources` / `tearDownSources` | non | 7 | 0 |
| `SupportArchivage` | `setUpArchivage` / `tearDownArchivage` | non | 17 | 0 |
| `SupportPdfA` | `setUpPdfA` / `tearDownPdfA` | non | 5 | 0 |
| `SupportClassement` | `setUpClassement` / `tearDownClassement` | **oui** | 16 | 0 |
| `SupportEspace` | `setUpEspace` / `tearDownEspace` | non | 5 | 0 |
| `SupportExplorateur` | `setUpExplorateur` / `tearDownExplorateur` | non | 7 | 0 |
| `SupportInstantanes` | `setUpInstantanes` / `tearDownInstantanes` | non | 10 | 0 |
| `SupportJonctions` | `setUpJonctions` / `tearDownJonctions` | non | 29 | 0 |
| `SupportRecherche` | `setUpRecherche` / `tearDownRecherche` | non | 7 | 0 |
| `SupportFiche` | `setUpCorpus` (délègue à `SupportCorpus`) | non | 6 | 0 (voir note) |

Notes de lecture :

- `SupportClassement` est le bon modèle : son `tearDown()` automatique appelle
  `tearDownClassement()`, d'où 0 classe à corriger.
- `SupportFiche` réutilise `SupportCorpus` avec `setUpCorpus as private setUpCorpusSocle` ; ses six
  classes appellent bien `$this->tearDownCorpus()` (hérité du trait du Socle). Le script de balayage
  les signale à tort parce qu'il ne suit pas l'alias, vérification manuelle faite : aucun oubli.
- `tests/php/DepotFileserver/SupportDepot.php` ne définit ni `setUpXxx` ni `tearDownXxx` : hors
  contrat de paire, rien à corriger.
- Le seul oubli réel hors des deux fichiers de l'étape 2 était `SemblablesTest` (corrigé ci-dessus).

## 5. Oracle de non-régression

`tests/php/Socle/IsolationCorpusTest.php` — classe **sans hooks** `setUp`/`tearDown` :

- capture `getenv('STORAGE_ROOT')` ;
- appelle lui-même `$this->setUpCorpus()`, vérifie que la valeur a bien changé (le banc travaille sur
  un dossier temporaire) ;
- appelle `$this->tearDownCorpus()` et fait `assertSame` avec la valeur d'avant.

Il ne remplace ni ne modifie aucun test existant. Il documente le contrat du trait ; le rouge de
départ du lot est la testsuite ordonnée du §2 (5 échecs avant, 0 après).

## 6. Preuves après correction

| Commande | Résultat |
| --- | --- |
| `php vendor/bin/phpunit -c var/repro-isolation.xml` | **OK — 10 tests, 47 assertions** (contre 5 échecs / 35 assertions avant) |
| `php vendor/bin/phpunit -c var/repro-isolation-sans.xml` | **OK — 7 tests, 22 assertions** |
| `php vendor/bin/phpunit tests/php/Socle/IsolationCorpusTest.php tests/php/Recherche/SemblablesTest.php` | **OK — 5 tests, 29 assertions** |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Apercu tests/php/Socle` | **649 tests, 5992 assertions, 2 échecs, 3 sautés** — `Ui\DepotPartoutTest`, `rename()` Windows « Accès refusé (code: 5) », identiques **seul** et déjà listés comme préexistants dans `v5-isolation-env` (§5) ; aucun échec `Apercu\ModuleTest` |
| `php vendor/bin/phpunit` (suite complète) | voir §6 bis |
| `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | **[OK] No errors** |

Les cinq échecs d'aperçu ont disparu : la testsuite ordonnée passe de **5 échecs → 0**, et
`Apercu\ModuleTest` reste vert dans les suites ciblées.

## 6 bis. Suite complète

`php vendor/bin/phpunit` — **2081 tests, 26 603 assertions, 8 erreurs, 8 échecs, 7 avertissements,
7 sautés, 27 min 51 s**. Les 16 échecs/erreurs sont **exactement la liste déjà documentée comme
préexistante** dans `docs/rapports/v5-isolation-env.md` §5 ; aucun ne touche `Apercu\ModuleTest`,
`Recherche\SemblablesTest` ni une classe du périmètre :

| Nombre | Test | Cause |
| ---: | --- | --- |
| 8 erreurs + 1 échec | `Fiche\ExtractionConflitTest` | `rename()` refusé sous Windows |
| 3 échecs | `Edition\ApiEditionTest` (500 au lieu de 200) | `rename()` refusé (« Accès refusé (code: 5) ») |
| 2 échecs | `Ui\DepotPartoutTest` | `rename()` refusé, reproduit **seul** (même processus, même base) |
| 1 échec | `Parite\ApiDeuxActionsTest` | `ZipArchive` « Permission denied » |
| 1 échec | `Perf\ExplorateurParIndexTest` | seuil machine : 271,2 ms pour 200 ms (suite lancée machine chargée) |

Par rapport au rejeu de `v5-isolation-env` (2080 tests, 26 600 assertions) : **+1 test** (l'oracle) et
**+3 assertions** (les trois `assertSame` du banc), mêmes 16 échecs environnementaux, **0 nouvel
échec**. `Apercu\ModuleTest` et les deux classes `Ui` corrigées passent dans la suite complète.

Le script officiel `suite-parallele.ps1` n'est pas présent sur ce poste (`C:\ged-local` absent) ;
la preuve d'ordre est apportée par la testsuite ordonnée du §2 (rouge avant, vert après), qui est
plus stricte que la répartition en éclats pour ce défaut.


## 7. Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, `[OK] No errors`, baseline inchangée (vide), aucun
  `@phpstan-ignore` ajouté.
- **php-reviewer** : `declare(strict_types=1)` présent, méthodes courtes, aucun reformatage, aucun
  `catch`, 5 lignes ajoutées par fichier corrigé (le `tearDown()` et son appel), oracle court et
  commenté. Aucun code applicatif touché.
- **security-reviewer** : aucune entrée utilisateur, aucun SQL, aucun secret, aucune route. Les tests
  ne manipulent que `STORAGE_ROOT` et des dossiers temporaires système.
- **silent-failure-hunter** : aucun échec avalé ; l'oracle échoue visiblement si `STORAGE_ROOT` n'est
  pas rendu à l'identique. Les `tearDown()` ajoutés ne masquent aucune erreur : ils ne font que
  rendre l'environnement et supprimer la racine temporaire, comme le contrat du trait.
- **TDD** : la testsuite ordonnée est rouge avant (5 échecs), verte après (0) ; l'oracle et les tests
  existants n'ont pas été affaiblis.

## 8. Journal d'état

- [x] Reproduction locale de l'échec d'ordre (5 échecs) et du contrôle vert sans la classe fautive.
- [x] `CoherenceClassementTest` et `SuggestionReglesEcranTest` : `tearDown()` ajouté.
- [x] Balayage de tous les traits `Support*` : seul `SemblablesTest` manquait, corrigé.
- [x] Oracle `tests/php/Socle/IsolationCorpusTest.php` ajouté (sans hooks).
- [x] Rejeu de la testsuite ordonnée : vert ; suites Ui/Apercu/Socle : aucun échec d'aperçu ;
      PHPStan vert.
- [x] Suite complète jouée (2081 tests, 26 603 assertions, 27 min 51 s) : `Apercu\ModuleTest` vert,
      0 nouvel échec ; les 16 échecs restants sont la liste Windows/Perf déjà documentée (§6 bis).
- Commits : `d5becb91` (deux tests Ui), `394bb96f` (SemblablesTest), `13a6426b` (oracle), puis ce
  rapport.

**Aucune assertion affaiblie, aucun test supprimé, porte et seuils inchangés.**

ETAT: fini
