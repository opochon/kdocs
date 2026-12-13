# ETAT-OBJECTIFS — vague 1 du plan RC (points 1 à 5)

**Lot** : vague 1 du plan `/srv/lots/PLAN-RC.md`, branche `lot/objectifs`, rebasée sur `main`
(`f8640bf3`, après `git fetch /srv/ged.git main` puis `git rebase FETCH_HEAD`). **Code validé par la
porte** : `b50c74db` ; le présent état est le commit de documentation qui suit. **Date** : 13.12.2026.
**Cadre** : `/srv/lots/CADRE.md`. Un commit par point, plus des correctifs de garde-fou.
**Reprise 5** : CHECKLIST (point 20), cet état, `git status` et `git log` relus avant de continuer ;
chaque preuve a été rejouée à froid sur le tip `b50c74db`. Aucun code n'a eu besoin d'être repris ;
résultats dans « Reprise 5 » plus bas, `PORTE VERTE (b50c74db)`.
**Reprise 4** : CHECKLIST (point 20), cet état, `git status` et `git log` relus avant de continuer ;
toutes les preuves ont été rejouées à froid sur le tip rebasé (`558048d7`). Aucun code n'a eu besoin
d'être repris ; résultats dans « Reprise 4 » plus bas, `PORTE VERTE (558048d7)`.
**Reprise 3** : CHECKLIST, cet état, `git status` et `git log` relus avant de continuer ; toutes les
preuves rejouées à froid. Deux durcissements ajoutés : `/sante` ne livre ni hôte ni nom de base dans
un message d'erreur à un anonyme (`73c4fb10`, test compris), et un dossier **vide** tient lui aussi
le plafond d'une requête (`149bac12`, test compris) ; résultats dans « Reprise 3 » plus bas.
**Reprise 2** : tout avait déjà été rejoué à froid ; deux ajouts : un test pour la règle de
sous-dossier qui n'est PAS « lire » dans le balayage disque (`7de8e220`), et la sonde Dokany qui ne
crée plus de fichier `NUL` hors Windows (`f55cefbc`).

## Point 1 — PHP 8.4 minimum partout : FAIT

- `composer.json` : `"php": ">=8.4"` ; `composer.lock` (plateforme + empreinte de contenu) aligné.
- `docs/INSTALL.md` : minimum **8.4** dans le tableau des prérequis ; le recommandé reste 8.4 (ou 8.5
  avec les versions verrouillées).
- `tools/installer.php` : contrôle `PHP_VERSION_ID < 80400` **avant** de charger l'autoload, avec un
  message nommé (« PHP … est trop ancien — K-GED exige PHP 8.4 ou plus récent ») et code 1.
- `phpstan.neon` : `phpVersion: 80400`, pour que l'analyse refuse une syntaxe 8.5 que le poste (8.5)
  accepterait mais qu'une installation 8.4 casserait.
- Syntaxe hors minimum corrigée : `new \DateTimeImmutable(...)->format(...)` remplacé par la forme
  entre parenthèses dans `FournisseurWorkflows.php` et `FournisseurPersonnes.php`.
- Preuve : **lint complet de `src/`, `tools/`, `tests/`, `migrations/`, `public/` avec PHP 8.4**
  (`php:8.4-cli` en conteneur) → aucune erreur ; `composer validate` valide.

## Point 2 — Installation neuve sous MariaDB 10.11 : FAIT

**Reproduction** (conteneur podman vierge, image PHP 8.4 + `pdo_mysql`, MariaDB **10.11.20**) :
l'installation s'arrête après les 37 tables avec

```
SQLSTATE[HY000]: General error: 1267 Illegal mix of collations
(utf8mb4_general_ci,COERCIBLE) and (utf8mb4_bin,NONE) for operation 'trim'
```

dans la requête récursive de yiisoft/rbac. Cause : la session était ouverte avec le seul
`charset=utf8mb4`, donc la collation par défaut de MariaDB 10.11 (`utf8mb4_general_ci`), alors que la
base et les tables sont en `utf8mb4_unicode_ci`.

**Correctif** : `Ged\Socle\BaseYii` fixe la collation de SESSION à `utf8mb4_unicode_ci`
(`SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci` via l'attribut d'initialisation PDO), sur la connexion
de données **et** la connexion serveur. Le driver Yii n'appelle plus `SET NAMES` nu (le DSN porte
`charset`, il respecte l'init). L'attribut moderne `Pdo\Mysql::ATTR_INIT_COMMAND` est choisi sur PHP 8.5,
la constante `PDO::MYSQL_ATTR_INIT_COMMAND` seulement sur 8.4 : aucune dépréciation.

**Script livré** : `tools/installation-vierge.sh`. Il crée un réseau et des conteneurs neufs
(MariaDB 10.11, PHP 8.4 + `pdo_mysql` construit une fois si absent), rejoue l'installation complète,
puis **une connexion HTTP réelle** (cookie de session + jeton CSRF) et **un dépôt réel**
(`POST /deposer`) ; il vérifie en base 37 tables, 1 compte, 1 travail, et nettoie tout à la sortie.

```
$ tools/installation-vierge.sh
INSTALLATION VIERGE : OK — PHP 8.4, MariaDB 10.11, 37 tables, 1 compte, 1 travail, connexion et dépôt réels.
```

Garde ajoutée : `tests/php/Socle/CollationConnexionTest.php` vérifie que la session utilise
`utf8mb4_unicode_ci`.

## Point 3 — Une seule règle de droits : FAIT

- `DroitsDossiers::predicatLecture()` reste la règle unique ; une variante nommée
  (`predicatLectureNomme`) sert aux requêtes à paramètres nommés.
- `src/Recherche/Service.php` n'a plus de fragment ACL recopié : il compose celui de l'explorateur.
  Le cas qui divergeait est corrigé — un sous-dossier dont la règle la plus proche refuse seulement le
  DÉPÔT ne masque plus la lecture héritée du parent.
- `src/Explorateur/Portee.php` utilise la même variante nommée.
- **Test comparatif des cinq** : `tests/php/Permissions/RegleDroitsUniqueTest.php` compare, document
  par document, la référence `DroitsDossiers::autorise()` à l'explorateur (`Portee::documentLisible`),
  la recherche (`Recherche\Service`), l'aperçu et le téléchargement (garde centrale, deux routes) et
  l'API (`Catalogue::lister`). Jeu de droits : racine autorisée, sous-dossier « refus de déposer »
  (non-lire), refus explicite de lire, règle précise autorisée, document hors ACL.
- Le même cas non-lire est couvert pour l'**arbre/balayage disque** (`DossiersDisqueTest`, ajout de
  reprise 2) : un dossier vide dont la règle la plus proche refuse seulement le dépôt reste visible,
  avec ses enfants, comme le dit `autorise()`. Commit `7de8e220`.

```
$ vendor/bin/phpunit tests/php/Permissions/RegleDroitsUniqueTest.php
OK (1 test, 10 assertions)
```

## Point 4 — Téléchargements et aperçus en flux ; /sante anonyme réduite : FAIT

- Nouveau `Ged\Socle\ReponseFlux::attacher()` : le corps de la réponse porte la ressource du fichier
  (`fopen` en lecture binaire + `Content-Length`), jamais une chaîne `file_get_contents`.
- Converties : aperçu et téléchargement (`Apercu`), procès-verbal d'archivage, édition API, copies et
  comparaisons de conflit et pièces multi-fichiers (`Fiche`), fichier d'instantané, API documents,
  archives ZIP de l'API (chaque pièce ajoutée par `ZipArchive::addFile`, archive servie en flux),
  ressources/logo, versions et partage externe (`Ui`).
- `/sante` : un anonyme reçoit **l'état seul** (`app`, `produit`, `niveaux`) ; `racine`, `base` et la
  version de PHP ne sortent que pour une session réellement ouverte (cookie + registre). Un cookie
  inventé n'ouvre pas le diagnostic. Base tombée : l'erreur brute (qui peut citer l'hôte ou le nom de
  la base) reste dans le journal ; l'anonyme lit un état « indisponible » sans ces valeurs
  (`73c4fb10`).
- Garde : `tests/php/Socle/ReponseFluxTest.php` vérifie que le corps est la ressource du fichier et
  qu'aucune route ne fait `getBody()->write((string) file_get_contents(...))` ;
  `tests/php/Securite/SanteAnonymeTest.php` vérifie l'anonyme, la session ouverte, le faux cookie et
  la base tombée (ni hôte ni nom de base dans le corps).

```
$ vendor/bin/phpunit tests/php/Socle/ReponseFluxTest.php tests/php/Securite/SanteAnonymeTest.php
OK (4 tests, 22 assertions)
```

## Point 5 — CHECKLIST point 20 (performances) : FAIT

- `Liste::donnees()` : pour le contenu d'un dossier (sans facettes, sans recherche — le chemin utilisé
  par le fournisseur de l'écran), total et page sortent d'**une seule requête** (`COUNT(*) OVER()`).
  Un dossier **vide** (page 1 sans ligne) rend un total nul sans seconde requête : le plafond vaut
  aussi pour un dossier fraîchement créé (`149bac12`).
- `DroitsDossiers::lisibles()` : tous les dossiers ACL qui décident pour un compte, avec leur décision,
  en **une requête**. `Dossiers::dossiersDisque()` consulte cette carte en mémoire : plus de
  `dossierPourChemin()` + `autorise()` par dossier (c'était le N+1 du balayage).
  Un dossier ACL sans règle pour le compte est absent de la carte, donc l'héritage continue (pas de
  refus inventé). Une carte **vide** n'est pas « pas de filtre » : un compte sans aucune règle ne voit
  aucun dossier (garde ajoutée après revue du correctif).
- `Acces::regles()` : règles du dossier, règles des ancêtres et liens de parenté lus en trois requêtes
  bornées, plus de boucle par groupe.
- L'arbre restait déjà en une requête de documents + cache fichier invalidé par la signature
  `COUNT(*) + MAX(maj_le)` et par `Arbre::viderCache()` (dépôt, veille, création, ACL). Le balayage
  disque qui l'accompagne ne fait plus de requête par dossier.
- **Test de plafond** : `tests/php/Perf/PlafondRequetesTest.php` sème **10 000 documents / 2 000
  dossiers** dans un fonds synthétique et compte les instructions MariaDB (`Questions`) :
  contenu d'un dossier (plein **et vide**) ≤ 1 requête ; arbre froid ≤ 8 ; arbre chaud ≤ 1 ;
  reconstruction après changement d'index ≤ 8.
- Garde de fidélité ajoutée à `DossiersDisqueTest` : un sous-dossier sans règle hérite, un refus
  explicite coupe la branche, et chaque dossier visible est confirmé par `autorise()`.

```
$ vendor/bin/phpunit tests/php/Perf/PlafondRequetesTest.php
OK (3 tests, 23 assertions)
```

## Contrôles exécutés

| Contrôle | Résultat |
|---|---|
| `vendor/bin/phpunit` (suite par défaut complète, via la porte) | **1996 tests, 27060 assertions, 18 ignorés, 6 dépréciations préexistantes, OK** |
| `php -d memory_limit=4G vendor/bin/phpstan analyse` (niveau 6) | **7 erreurs préexistantes** (`Abonnements/*`, `Jonctions/Catalogue.php`), aucune nouvelle, baseline inchangée |
| Lint PHP 8.4 de tout le code applicatif (conteneur `php:8.4-cli`) | aucune erreur (rejoué en reprise 3) |
| `composer validate` | valide (2 avertissements de versions exactes préexistants) |
| `tools/installation-vierge.sh` | **OK** (37 tables, 1 compte, 1 travail, connexion et dépôt réels ; rejoué en reprise 3) |
| `tests/php/Socle/AccesBaseUniqueTest.php` | OK (aucune concaténation de valeur dans le SQL) |
| `tests/php/Permissions/RegleDroitsUniqueTest.php` | OK (5 surfaces identiques) |
| `tests/php/Perf/PlafondRequetesTest.php` | OK (3 tests, 23 assertions ; plein et vide sur 10k/2k) |
| `tests/php/Explorateur/DossiersDisqueTest.php` | OK (4 tests, 39 assertions ; règle non-lire comprise) |
| `tests/php/Coffre/CoffreLocalTest.php` | OK (6 tests, 27 assertions ; aucun `NUL` hors Windows) |

## Reprise 2 — rejeu à froid (13.12.2026)

Rien n'a été cru sur parole : chaque preuve ci-dessus a été **réexécutée** sur le tip `f55cefbc`.

- `tools/installation-vierge.sh` en avant-plan, conteneurs neufs : `INSTALLATION VIERGE : OK — PHP 8.4,
  MariaDB 10.11, 37 tables, 1 compte, 1 travail, connexion et dépôt réels.`
- Lint de `src/`, `tools/`, `tests/`, `migrations/`, `public/` dans `php:8.4-cli` : aucune sortie hors
  `LINT_FINI` (aucune erreur).
- Tests ciblés : `RegleDroitsUnique`, `ReponseFlux`, `SanteAnonyme`, `CollationConnexion` → 5 tests,
  27 assertions, OK ; `PlafondRequetes` → 2 tests, 18 assertions, OK ; `DossiersDisque` → 4 tests,
  39 assertions, OK ; `CoffreLocal` → 6 tests, 27 assertions, OK.
- PHPStan niveau 6 : les mêmes 7 erreurs préexistantes, aucune dans les fichiers du lot ; baseline
  toujours vide (`ignoreErrors: []`). PHPStan ciblé sur les fichiers de la reprise 2 : aucune erreur.
- `porte-rapide` : suite complète 1994 tests / 27050 assertions / 18 ignorés / 6 dépréciations, OK,
  puis `PORTE VERTE (f55cefbc)`.
- Un fichier parasite `NUL` (sortie d'erreur shell de 38 octets) était recréé à chaque suite : sa
  cause a été corrigée (`CoffreLocal::dokanInstalle()` n'interroge plus `sc` hors Windows), et un test
  vérifie qu'aucun `NUL` n'est écrit. `git status` final : plus aucun fichier parasite.

## Reprise 3 — rejeu à froid (13.12.2026)

CHECKLIST (`/srv/lots/CHECKLIST.md`, point 20), cet état, `git status` et `git log` ont été relus
avant de continuer, puis chaque preuve a été réexécutée sur le code `149bac12`.

- `tools/installation-vierge.sh` en avant-plan, conteneurs neufs : `INSTALLATION VIERGE : OK — PHP 8.4,
  MariaDB 10.11, 37 tables, 1 compte, 1 travail, connexion et dépôt réels.`
- Lint de `src/`, `tools/`, `tests/`, `migrations/`, `public/` dans `php:8.4-cli` : `LINT_FINI`,
  aucune erreur de syntaxe.
- Tests ciblés : `RegleDroitsUnique`, `ReponseFlux`, `SanteAnonyme`, `CollationConnexion`,
  `PlafondRequetes`, `DossiersDisque` → **13 tests, 96 assertions, OK**.
- PHPStan niveau 6 : les mêmes 7 erreurs préexistantes, aucune dans les fichiers du lot ; baseline
  toujours vide (`ignoreErrors: []`).
- `composer validate` : valide (2 avertissements de version exacte préexistants).
- `porte-rapide /srv/lots/objectifs` : suite complète **1996 tests / 27060 assertions / 18 ignorés /
  6 dépréciations**, `OK, but there were issues!` (dépréciations seules), puis la ligne ci-dessous.
- `git status` final : seul `node_modules` est non suivi (dépendances de l'outillage e2e, hors dépôt) ;
  aucun fichier produit par les tests.

Deux durcissements de cette reprise :

1. `/sante` : quand la base tombe, le message brut peut citer l'hôte ou le nom de la base. Il ne
   sort plus vers un anonyme (état « indisponible » et message générique) ; une session ouverte garde
   le détail, et le journal garde la cause (`73c4fb10`).
2. Contenu d'un dossier **vide** : la page 1 sans ligne conclut à un total nul sans COUNT séparé ;
   le plafond d'une requête vaut aussi pour un dossier fraîchement créé (`149bac12`).

## Reprise 4 — rejeu à froid (13.12.2026)

CHECKLIST (`/srv/lots/CHECKLIST.md`, point 20), cet état, `git status` et `git log` ont été relus
avant de continuer, puis chaque preuve a été **réexécutée** sur le tip rebasé `558048d7` (branche
rebasée sur `main` `f8640bf3`). Aucun code du lot n'a eu besoin d'être modifié.

- Tests ciblés des cinq points : `RegleDroitsUnique`, `ReponseFlux`, `SanteAnonyme`,
  `CollationConnexion`, `PlafondRequetes`, `DossiersDisque`, `AccesBaseUnique`, `CoffreLocal` →
  **23 tests, 140 assertions, OK**.
- Lint de `src/`, `tools/`, `tests/`, `migrations/`, `public/` dans `php:8.4-cli` (montage `:ro,Z`) :
  `LINT_FINI`, aucune erreur de syntaxe.
- PHPStan niveau 6 : les mêmes **7 erreurs préexistantes** (`src/Abonnements/*`,
  `src/Jonctions/Catalogue.php`), aucune dans les fichiers du lot ; baseline toujours vide.
- `composer validate` : valide (2 avertissements de version exacte préexistants).
- `tools/installation-vierge.sh` en avant-plan, conteneurs neufs : `INSTALLATION VIERGE : OK — PHP 8.4,
  MariaDB 10.11, 37 tables, 1 compte, 1 travail, connexion et dépôt réels.`
- `porte-rapide /srv/lots/objectifs` : suite complète **1996 tests / 27062 assertions / 18 ignorés /
  6 dépréciations**, `OK, but there were issues!` (dépréciations seules), puis `PORTE VERTE (558048d7)`.
- `git status` final : seul `node_modules` est non suivi (dépendances de l'outillage e2e, hors dépôt) ;
  aucun fichier produit par les tests.

## Reprise 5 — rejeu à froid (13.12.2026)

CHECKLIST (`/srv/lots/CHECKLIST.md`, point 20), cet état, `git status` et `git log` ont été relus
avant de continuer, puis chaque preuve a été **réexécutée** sur le tip `b50c74db` (branche déjà à
jour après `git fetch /srv/ged.git main` puis `git rebase FETCH_HEAD`). Aucun code du lot n'a eu
besoin d'être modifié.

- Tests ciblés des cinq points : `RegleDroitsUnique`, `ReponseFlux`, `SanteAnonyme`,
  `CollationConnexion`, `PlafondRequetes`, `DossiersDisque`, `AccesBaseUnique`, `CoffreLocal` →
  **23 tests, 140 assertions, OK**.
- Lint de `src/`, `tools/`, `tests/`, `migrations/`, `public/` dans `php:8.4-cli` (montage `:ro,Z`) :
  `LINT_FINI`, aucune erreur de syntaxe.
- PHPStan niveau 6 : les mêmes **7 erreurs préexistantes** (`src/Abonnements/*`,
  `src/Jonctions/Catalogue.php`), aucune dans les fichiers du lot ; baseline toujours vide.
- `composer validate` : valide (2 avertissements de version exacte préexistants).
- `tools/installation-vierge.sh` en avant-plan, conteneurs neufs : `INSTALLATION VIERGE : OK — PHP 8.4,
  MariaDB 10.11, 37 tables, 1 compte, 1 travail, connexion et dépôt réels.`
- `porte-rapide /srv/lots/objectifs` : suite complète **1996 tests / 27062 assertions / 18 ignorés /
  6 dépréciations**, `OK, but there were issues!` (dépréciations seules), puis `PORTE VERTE (b50c74db)`.
- `git status` final : seul `node_modules` est non suivi (dépendances de l'outillage e2e, hors dépôt) ;
  aucun fichier produit par les tests.

## Porte

```
PORTE VERTE (b50c74db)
```

## Limites

- L'installation vierge vérifie la chaîne d'installation, pas la présence de PyMuPDF : un faux moteur
  de diagnostic répond au protocole d'`EditeurPdf` (le but du contrôle est la base, les droits, la
  connexion et le dépôt).
- Les 7 erreurs PHPStan et les 6 dépréciations PHPUnit sont antérieures au lot et hors périmètre ;
  aucune baseline n'a été élargie.
- Aucun gabarit ni actif web n'a changé : la porte n'a donc aucun parcours e2e spécifique à jouer pour
  ce lot.
- Un passage de la suite complète a rendu un échec **intermittent** de
  `Ged\Tests\Ingestion\PilotePdfATest::testUnePieceRangeeRecoitSaCopiePdfAApresLeDepot` (outil externe
  Ghostscript) ; rejoué seul puis en suite complète, il est vert, et la dernière porte est verte. Le
  test n'a été ni modifié ni ajouté aux échecs connus.

STATUT : TERMINE — PRÊT À INTÉGRER
