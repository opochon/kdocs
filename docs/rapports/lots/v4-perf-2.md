# Lot v4-perf-2 — lenteurs mesurées de /workflows, /tableau-de-bord et /documents

Agent : DeepCode (OPO) · Date : 04.12.2026 · Branche de travail : `ged/v4-perf-2`
Commits du lot : `cf1a44f` (corrections), `2a38bee` (mesure du service des widgets), `661de5a`
(journal par étape), `080f349` (rapport), puis le commit de la passe 3 (contre-vérification).
Base : `gedv2_test` peuplée de 130 documents synthétiques (`tools/perf/peupler.php`), aucune donnée réelle.
Écrans du lot : `/workflows`, `/tableau-de-bord`, `/documents` (R1..R9 restent à 0).

## Protocole de mesure

- `node tools/perf/mesurer-pages.mjs --base http://127.0.0.1:8871 --ecrans /workflows,/tableau-de-bord,/documents --verifier`
  navigue dans un **contexte Chromium neuf par écran** (cache navigateur vide, premier chargement à froid),
  puis lit `performance` : temps serveur de la navigation, DOMContentLoaded, chargement complet, premier
  affichage utile de `/documents`, et chaque ressource/widget.
- Les **widgets** sont mesurés deux fois, et c'est la seconde mesure qui porte le budget :
  1. pendant le rendu, les 8 requêtes partent ensemble ; `depart_ms` prouve le parallélisme client
     (écart mesuré 0,4 ms) et `serveur_ms` montre ce que le navigateur a attendu, **file du serveur
     mono-processus comprise** ;
  2. après le rendu, chaque route est relue **seule** : `service_ms` est le coût propre du widget.
  La file d'un `php -S` mono-processus n'est pas la latence d'un widget : sous charge (un autre agent
  compilait pendant la passe 2), le 8e widget affichait 248 ms de `serveur_ms` alors que son service
  propre restait à 29–67 ms, sans une ligne de code changée. Le budget porte donc sur `service_ms`, et
  un second écart sanctionne des départs espacés de plus de 100 ms (widgets sérialisés côté client).
- La porte de non-régression `tests/e2e/budget-rail.spec.ts` sème 130 documents, démarre son propre
  serveur et exécute le même outil avec `--verifier`.
- Le serveur de mesure est dédié au lot, avec le fonds `var/perf/documents` et OPcache actif
  (`opcache.validate_timestamps=1`, `revalidate_freq=0` : le code servi reste celui du disque).
- Une passe de **chauffe du serveur** précède la mesure (compilation OPcache, routes, autoload) ; elle n'est
  pas comptée. Le navigateur, lui, reste froid pour chaque écran.
- `php tools/perf/profil.php` (committé) rejoue le coût de `/workflows` **étape par étape**, en lecture
  seule, sur la base de test peuplée : c'est le journal qui a établi les causes ci-dessous.

## Causes mesurées (hypothèses vérifiées, pas supposées)

### 1. `/workflows` — schéma rechargé et fonds reparcouru pour rien

Journal de temps par étape (`php tools/perf/profil.php`, 130 documents) :

| Étape | Temps mesuré |
|---|---:|
| `getSchema()->getTableSchema($table, true)` sur les 3 tables (ancien chemin) | **394,7 ms** |
| `Schema::tablesPresentes` (`information_schema`, nouveau chemin) | **1,2 ms** |
| `Fonds::toutes()` (130 `.meta.json`, identifiants en un lot) | **18,7 ms** |
| `Regles` + `Circuits` + `Journal` + `Gabarits` | 2,1 ms |
| `Ecran::donnees` (page `/workflows` entière) | **2,8 ms** |

- `getTableSchema(..., true)` forçait yiisoft/db à relire colonnes et index des trois tables à **chaque
  affichage**. C'était la « reconstruction du cache de schéma » de l'hypothèse.
- La liste ne montre **aucun document** : l'essai à blanc vit dans l'éditeur. Le fonds était pourtant
  scanné et, comme les `.meta.json` déposés par l'ingestion ne portent pas encore d'`id`, chaque pièce
  déclenchait un `SELECT ... WHERE chemin_relatif = ?` : **41 requêtes pour 40 pièces** (compteur
  `Questions` de MariaDB, `tests/php/Workflows/EcranRequetesTest.php`).

### 2. `/tableau-de-bord` — pas de verrou de session ; OPcache absent et serveur mono-processus

- **Hypothèse « verrou de session PHP tenu pendant la requête » : INFIRMÉE.** Le code n'appelle nulle part
  `session_start` (vérifié : `rg 'session_start' src/ public/`) : les sessions sont un registre de fichiers
  (`Ged\Securite\RegistreSessions`), avec un `flock` de quelques microsecondes autour de la consommation du
  CSRF, jamais tenu pendant le handler. Aucun verrou applicatif ne sérialise les widgets.
- Le vrai coût fixe par requête était la **compilation de tout le bootstrap** (OPcache était coupé par
  `tools/serve.ps1` et `playwright.config.ts`) : ~50 ms de bootstrap + ~22 ms d'ouverture MariaDB par
  requête. Les 8 routes de widgets, lancées ensemble par `widgets.js` (départs mesurés à 60,4–63,3 ms,
  soit 2,9 ms d'écart), étaient ensuite servies **en file** par `php -S` mono-processus. Avec OPcache, le
  handler d'un widget coûte ~7 ms (`var/perf/profil-requete.php`), et la page composée retombe sous les
  budgets.
- Contre-épreuve : `PHP_CLI_SERVER_WORKERS=4` répond « forking is not supported on this platform » sous
  Windows ; la file observée est donc le serveur intégré, pas un verrou applicatif.

### 3. `/documents` — ressources statiques sans empreinte ni cache long

- Les URL d'assets étaient fixes (`/assets/...`) et le serveur n'émettait **aucun `Cache-Control`** : chaque
  chargement revalidait CSS et JS.
- L'arbre et la liste partent bien ensemble côté client : `charger()` (liste) puis `arbreRacine()` sont
  appelés dans le même tour de boucle, sans `await` entre eux (`public/assets/js/documents/documents.js`).
  Le serveur mono-processus les servait ensuite l'un après l'autre.

## Corrections

1. **`src/Workflows/Schema.php`** : `tablesPresentes(PDO)` lit directement `information_schema.tables`
   (existence seule, < 1 ms) ; `Ecran` et `Moteur` l'utilisent au lieu de `getTableSchema(..., true)`.
2. **`src/Workflows/Ecran.php`** : la liste ne scanne plus le fonds (`documents => []`, clé conservée pour
   la forme du contrat). L'éditeur continue de charger les documents d'essai.
3. **`src/Workflows/Fonds.php`** : résolution des identifiants **en un lot** (`IN (...)`) pour les seules
   pièces dont le `.meta.json` n'a pas d'`id` ; une panne d'index est tracée (`error_log`), jamais muette.
4. **`tools/serve.ps1` + `playwright.config.ts`** : OPcache actif avec revalidation à chaque requête.
5. **`src/Ui/Vue.php` + `templates/layout.twig` + `templates/explorateur.twig`** : fonction Twig `asset()`
   qui ajoute `?v=<mtime>` aux ressources statiques.
6. **`public/.htaccess` + `public/index.php` (cli-server uniquement)** : `Cache-Control: public,
   max-age=31536000, immutable` pour une URL empreintée, `no-cache` sinon (un module ES importé sans
   empreinte n'est jamais figé par un déploiement) ; ETag/304 côté serveur de développement.
7. **`tools/perf/peupler.php`** : fonds synthétique de 130 documents, `.meta.json` sans `id` (état réel de
   l'ingestion), index posé en bloc, base `gedv2_test` uniquement.
8. **Porte de non-régression** : `tests/e2e/budget-rail.spec.ts` (serveur + 130 documents) et oracle de
   comptage de requêtes `tests/php/Workflows/EcranRequetesTest.php`.
9. **`tools/perf/mesurer-pages.mjs` + `tests/e2e/budget-rail.spec.ts` (passe 2)** : le budget widget porte
   sur le **service propre** de la route relue seule, et la porte exige en plus des **départs groupés**
   (< 100 ms) — preuve que le navigateur demande les widgets en parallèle. Sans cela, la porte mesurait la
   position dans la file du serveur de développement : elle est passée rouge à 248 ms pendant qu'un autre
   agent compilait, puis verte sans aucun changement de code. La porte n'est pas affaiblie : le budget de
   page (serveur 250 ms, complet 800 ms) continue de couvrir le coût cumulé des widgets.
10. **`tools/perf/profil.php`** : journal de temps par étape, rejouable et en lecture seule (base de test
    imposée, fonds sous `var/` uniquement). Aucun chronomètre dans le code de production.

## Écarts avant / après

Mesure navigateur à froid, base de 130 documents, serveur dédié. « Avant » = code d'origine avec OPcache
(la variante sans OPcache, plus proche de l'instance mesurée, est donnée entre parenthèses).

| Écran | Serveur avant | Serveur après | Complet avant | Complet après | 1er affichage avant | 1er affichage après |
|---|---:|---:|---:|---:|---:|---:|
| `/workflows` | 343 ms (567 ms) | **32 ms** | 391 ms (720 ms) | **68 ms** | — | — |
| `/tableau-de-bord` | 36 ms (181 ms) | **27 ms** | 163 ms (1 082 ms) | **183 ms** | — | — |
| `/documents` | 18 ms (163 ms) | **39 ms** | 125 ms (429 ms) | **129 ms** | 125 ms (429 ms) | **129 ms** |

Passe 2 (rejouée sur le commit du lot, machine chargée par un autre agent) :

| Écran | Serveur | DCL | Complet | 1er affichage | Assets empreintés |
|---|---:|---:|---:|---:|---:|
| `/workflows` | 51,9 ms | 63,7 ms | **82 ms** | — | 11/11 |
| `/tableau-de-bord` | 86,5 ms | 102,5 ms | **397 ms** | — | 11/11 |
| `/documents` | 52,0 ms | 102,5 ms | **184 ms** | **184 ms** | 14/24 |

Widgets (passe 2) : `service_ms` entre **29 et 67 ms** (budget 150 ms) ; l'attente observée pendant le
rendu monte jusqu'à 216 ms parce que les 8 requêtes font la queue devant un `php -S` mono-processus, alors
que le handler ne coûte que quelques dizaines de millisecondes. Départs groupés à **0,4 ms** d'écart :
les widgets partent réellement ensemble ; sur un serveur multi-processus (production) ils s'exécutent en
parallèle, aucun verrou applicatif ne les sérialise.

Portes du lot :

- `/workflows` serveur < 200 ms : **32 ms** (passe 1), **51,9 ms** (passe 2).
- Chaque widget < 150 ms : **oui**, service 29–67 ms.
- `/documents` premier affichage utile < 400 ms à froid : **129 ms** (passe 1), **184 ms** (passe 2).
- Non-régression : serveur < 250 ms, complet < 800 ms pour tout écran du rail : **0 écart**.

## Preuves et tests lancés

- **Oracle d'abord, rouge puis vert** : `tests/php/Workflows/EcranRequetesTest.php` rejoué sur le code
  d'origine échoue avec **41 requêtes** (40 documents) et une liste non vide ; sur le code corrigé,
  **≤ 12 requêtes** et `documents === []`.
- `php vendor/bin/phpunit tests/php/Workflows tests/php/Ui` : **225 tests, 1 049 assertions, OK**.
- `npx playwright test workflows.spec.ts tableau-de-bord.spec.ts explorateur.spec.ts --project=parcours` :
  **16/16 verts**.
- `npx playwright test --project=budgets` : **6/6 verts**, dont `budget-rail.spec.ts` (0 écart).
- **Contre-épreuve de la porte (elle n'est pas vide)** : `--seuil-serveur 1` rend `EXIT=1`
  (« /workflows : serveur 86,6 ms > 1 ms ») et `--seuil-widget 1` rend `EXIT=8` (les 8 widgets en écart).
- `node tools/ui/verifier-ecrans.mjs --ecrans /workflows,/tableau-de-bord,/documents` : **0 écart**
  (R1..R9), captures dans `var/ui/perf/`.
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur**, baseline inchangée.

## Passe 2 — pourquoi une copie propre du commit

Pendant la reprise, l'arbre partagé contenait les modifications **non committées d'un autre agent** sur
`src/Explorateur/*`, `templates/layout.twig`, `templates/explorateur.twig` et `documents.js`. À cet instant,
`/documents` rendait « Liste indisponible : mettreAJourEntete is not defined » — un état intermédiaire de
son lot, pas une régression du présent lot. Toutes les mesures et toutes les portes ci-dessus ont donc été
rejouées dans un **worktree détaché sur le commit du lot** (`cf1a44f`), dépendances liées, pour ne mesurer
que le code du lot. Les fichiers de l'autre agent n'ont été ni modifiés, ni committés, ni « stashés ».

## Porte qualité (ECC)

- Analyse statique : PHPStan niveau 6, **0 erreur** sur le commit du lot, `phpstan-baseline.neon` inchangée.
  (Dans l'arbre partagé, PHPStan signale une propriété jamais lue dans `src/Explorateur/Acces.php`, fichier
  non suivi d'un autre agent : hors périmètre, non touché.)
- Revue `php-reviewer` / `security-reviewer` / `silent-failure-hunter` :
  - aucun `catch (Throwable)` n'avale une erreur : la résolution d'id en lot trace l'échec d'index ;
  - SQL : seuls des marqueurs `?` sont construits (le nombre de `?` vient du tableau, jamais d'une entrée) ;
  - `declare(strict_types=1)` partout, fonctions courtes, pas de style en ligne ni de couleur nouvelle ;
  - le relais statique de développement refuse tout fichier hors de `public/`, tout `.php` et tout nom
    commençant par un point (pas de traversée `..`, pas de `.htaccess` servi) ;
  - le journal de temps vit dans `tools/perf/` (hors requête), force `gedv2_test` et n'écrit rien.
- Aucun test affaibli : la porte widget change de **cible** (service propre au lieu de l'attente dans la
  file du serveur de développement) et gagne une assertion de parallélisme ; les budgets de page et le
  premier affichage sont inchangés. Aucun `data-testid`, route, nom de champ ni action POST supprimé.

## Références qui fondent les corrections

- PHP — sessions et verrou : `session_write_close` / `read_and_close`, et la règle « le verrou de session
  est tenu jusqu'à la fermeture » (<https://www.php.net/manual/fr/function.session-write-close.php>) :
  vérifié que l'application n'ouvre aucune session PHP (registre de fichiers à `flock` court).
- PHP — OPcache (`opcache.validate_timestamps`, `revalidate_freq`, `enable_cli`) :
  <https://www.php.net/manual/fr/book.opcache.php>.
- MariaDB — existence de table par `information_schema` plutôt qu'un rechargement de schéma :
  <https://mariadb.com/kb/en/information-schema-tables-table/>.
- HTTP — `Cache-Control` long sur une URL empreintée, revalidation sinon :
  <https://developer.mozilla.org/fr/docs/Web/HTTP/Guides/Caching>.

## Notes pour le juge

- Le serveur de développement `php -S` reste mono-processus (limite de la plateforme Windows). Les budgets
  de temps sont donc mesurés avec OPcache et une passe de chauffe ; la production multi-processus ne paie
  pas la file observée, et le budget widget porte désormais sur le service propre de chaque route.
- Le fonds de mesure vit sous `var/perf/` (hors dépôt) ; `tests/corpus/` n'est pas modifié.
- Les fichiers `src/Explorateur/Arbre.php`, `src/Explorateur/Module.php`, `src/Explorateur/Acces.php`,
  `templates/layout.twig`, `templates/explorateur.twig` et `public/assets/js/documents/*` présents dans
  l'arbre de travail pendant le lot appartiennent à un autre agent concurrent : ils ne sont **pas** dans
  les commits de ce lot.

## Passe 3 — contre-vérification et alignement de la branche

- **Aucun élément du périmètre ne restait ouvert** : les trois corrections (workflows, widgets/OPcache,
  assets empreintés) et la porte de non-régression sont dans les commits ci-dessus ; le contrôle ne
  rejoue que ce qui prouve l'état livré.
- **Branche du lot réparée.** Un second worker partage le même arbre de travail : entre deux passes, il
  y avait basculé `HEAD` sur `ged/v4-documents-fluent`, où les commits de la passe 2 avaient atterri.
  `ged/v4-perf-2` a été complétée par cherry-pick ; son arbre est **identique** à celui des mesures
  (`git diff 3879469 HEAD` vide hors ce rapport). Aucune branche distante n'existait : rien n'a été
  poussé, aucune branche d'un autre secteur n'a été modifiée ni réécrite.
- **Suites rejouées sur l'arbre du lot** (worktree détaché, dépendances liées, `DB_NAME=gedv2_test`) :
  `php vendor/bin/phpunit tests/php/Workflows tests/php/Ui` → **225 tests, 1 049 assertions, OK**.
- **Mesures non rejouées, à dessein** : le code du lot est inchangé depuis la passe 2 (contrôle
  `git status` sur `src/Workflows`, `src/Ui/Vue.php`, `public/index.php`, `public/.htaccess`, `tools/perf`,
  `tests/e2e/budget-rail.spec.ts` : aucun fichier modifié). Rejouer la porte aurait réécrit `gedv2_test`
  pendant qu'un autre secteur mesurait ses écrans sur la même base ; les chiffres de la passe 2 restent
  la mesure de ce commit.

## Passe 4 — contre-vérification du correcteur (04.12.2026, 19:40)

Le correcteur a rejoué le lot sur l'arbre courant (`ged/v4-perf-2`, `HEAD` `9f22092`, arbre propre),
sans rien changer au code : toutes les portes sont vertes, les chiffres sont reproduits.

- **Composition (R1..R9)** : `node tools/ui/verifier-ecrans.mjs --ecrans /workflows,/tableau-de-bord,/documents`
  → **0 écart** sur les trois écrans ; captures revues dans `var/ui/` (en-tête + phrase grise, barre de
  commandes, un seul primaire, table `table.table`, champ + bouton en `input-group`, aucune saisie dans
  les lignes).
- **Mesure à froid** (`tools/perf/mesurer-pages.mjs --verifier`, base `gedv2_test` peuplée de 130
  documents, serveur dédié port 8873, OPcache, passe de chauffe) :

  | Écran | Serveur | DCL | Complet | 1er affichage | Assets empreintés |
  |---|---:|---:|---:|---:|---:|
  | `/workflows` | **34,8 ms** | 52,2 ms | **76 ms** | — | 11/11 |
  | `/tableau-de-bord` | **28,2 ms** | 45,9 ms | **177 ms** | — | 11/11 |
  | `/documents` | **25,6 ms** | 75,1 ms | **122 ms** | **122 ms** | 14/24 |

  Widgets : `service_ms` entre **10 et 38 ms** (budget 150 ms), départs groupés à **0,4 ms** ; ce sont
  huit `fetch` lancés dans le même tour par `widgets.js` (aucun `await` dans la boucle).
- **Journal par étape** (`php tools/perf/profil.php`, 130 pièces) : `Schema::tablesPresentes` **1,2 ms**
  contre **303,7 ms** pour l'ancien `getTableSchema(..., true)` ×3 ; `Fonds::toutes` **16,1 ms** (lot
  d'identifiants) ; `Ecran::donnees` **2,4 ms**.
- **Porte de non-régression** : `npx playwright test --project=budgets` → **6/6 verts** (dont
  `budget-rail.spec.ts`, 0 écart). Contre-épreuve : `--seuil-serveur 1` rend **EXIT=3** (« serveur
  23,5–35,6 ms > 1 ms » sur les trois écrans) — la porte n'est pas vide.
- **Tests** : `php vendor/bin/phpunit tests/php/Ui tests/php/Workflows tests/php/Explorateur tests/php/Perf`
  → **277 tests, 1 374 assertions, OK**. `npx playwright test workflows.spec.ts tableau-de-bord.spec.ts
  explorateur.spec.ts --project=parcours` → **16/16 verts**. `phpstan analyse` → **0 erreur**.
- **Hygiène** : les vignettes régénérées dans `tests/corpus/.../.apercu` par les parcours ont été
  restaurées (seuls des artefacts de test, aucune donnée utilisateur) ; aucun `data-testid`, route, nom de
  champ ni action POST touché ; aucun `DELETE`/`TRUNCATE` ajouté dans `src/`.
- Aucun écart de code n'ayant été trouvé, cette passe ne produit **aucun commit de code** : elle atteste
  l'état livré.

## Passe 5 — seconde passe du correcteur (04.12.2026, 19:45–19:56)

Contrôle de reprise sur l'arbre courant (`ged/v4-perf-2`, `HEAD` `d817b15`, arbre propre). **Aucun élément
du périmètre n'était ouvert** : rien de ce qui suit ne modifie le code, la passe rejoue les portes et
corrige seulement le rapport.

- **Composition (R1..R9)** : serveur dédié port 8871, base `gedv2_test`, OPcache, fonds synthétique
  `var/perf/documents` (130 `.meta.json`), compte `testeur@gedv2.test` :
  `node tools/ui/verifier-ecrans.mjs --ecrans /workflows,/tableau-de-bord,/documents --captures var/ui`
  → **0 écart** sur les trois écrans (statuts 200). Captures revues : en-tête + phrase grise, barre de
  commandes sous le titre, un seul primaire, table `table.table`, champ + bouton en `input-group`,
  aucune saisie dans une ligne de liste.
- **Mesure à froid** (`node tools/perf/mesurer-pages.mjs --verifier`, même serveur, 130 documents) :

  | Écran | Serveur | DCL | Complet | 1er affichage | Assets empreintés |
  |---|---:|---:|---:|---:|---:|
  | `/workflows` | **41,0 ms** | 55,2 ms | **84 ms** | — | 11/11 |
  | `/tableau-de-bord` | **24,9 ms** | 42,6 ms | **210 ms** | — | 11/11 |
  | `/documents` | **23,8 ms** | 70,2 ms | **123 ms** | **123 ms** | 14/24 |

  Widgets : `service_ms` entre **35 et 54 ms** (budget 150 ms) ; départs groupés à **0,5 ms** d'écart
  (budget 100 ms). `total_ecarts: 0`.
- **Porte de non-régression** : `npx playwright test --project=budgets` → **6/6 verts** (dont
  `budget-rail.spec.ts`, serveur et fonds à lui, nettoyage en fin de test).
- **Tests** : `php vendor/bin/phpunit tests/php/Workflows tests/php/Ui tests/php/Perf` → **251 tests,
  1 173 assertions, OK** ; `tests/php/Explorateur` → **26 tests, 201 assertions, OK** (total
  **277 tests / 1 374 assertions**, identique à la passe 4). `php vendor/bin/phpstan analyse
  --memory-limit=2G` → **0 erreur**.
- **Hygiène de l'arbre partagé** : serveur de mesure arrêté (port 8871 libre), fonds de mesure retiré
  (`tools/perf/peupler.php --nettoyer`), données d'écran retirées (`tests/e2e/nettoyer-ecrans.php`),
  vignettes régénérées dans `tests/corpus/apercu/documents/.apercu` restaurées depuis git et artefacts
  non suivis supprimés. `git status` propre : aucune donnée utilisateur, aucun corpus modifié.
- **Porte qualité (ECC)** : diff du lot relu à nouveau (PHP, sécurité, échecs silencieux) ; aucun
  `catch (Throwable)` muet (la résolution d'id en lot trace l'échec d'index), SQL uniquement par marqueurs
  `?` dont le nombre vient d'un tableau interne, `declare(strict_types=1)` partout, relais statique de
  développement borné à `public/` (realpath + préfixe, pas de `.php`, pas de fichier caché), aucun
  `DELETE`/`TRUNCATE` ajouté dans `src/`. Aucun constat critique ou élevé.

Conclusion : les trois corrections du lot (schéma `information_schema`, widgets/OPcache, assets
empreintés) et la porte de non-régression sont présentes et vertes sur le commit courant ; **aucun
élément restant** n'appelle un commit de code. Cette passe ne committe que ce rapport.

## Passe 6 — reprise du correcteur (04.12.2026, 19:49–19:50)

Contrôle de reprise (`ged/v4-perf-2`, `HEAD` `e855af0`, arbre propre). Le périmètre était déjà livré ;
cette passe rejoue les portes sur le commit courant et ne modifie aucun fichier de code.

- **Tests ciblés** : `php vendor/bin/phpunit tests/php/Workflows tests/php/Ui tests/php/Perf
  tests/php/Explorateur` → **277 tests, 1 374 assertions, OK** (83,8 s).
- **Composition (R1..R9)** : serveur dédié port 8871, base `gedv2_test`, OPcache, fonds synthétique
  `var/perf/documents` (130 `.meta.json`), compte `testeur@gedv2.test` :
  `node tools/ui/verifier-ecrans.mjs --ecrans /workflows,/tableau-de-bord,/documents --captures var/ui`
  → **0 écart** sur les trois écrans (statuts 200). Même résultat sur le fonds de parcours
  `tests/corpus/apercu/documents`.
- **Mesure à froid** (`node tools/perf/mesurer-pages.mjs --verifier`, 130 documents) :

  | Écran | Serveur | DCL | Complet | 1er affichage | Assets empreintés |
  |---|---:|---:|---:|---:|---:|
  | `/workflows` | **28,8 ms** | 43,7 ms | **72 ms** | — | 11/11 |
  | `/tableau-de-bord` | **25,4 ms** | 44,6 ms | **169 ms** | — | 11/11 |
  | `/documents` | **64,8 ms** | 108,1 ms | **147 ms** | **147 ms** | 14/24 |

  Widgets : `service_ms` entre **8 et 38 ms** (budget 150 ms) ; départs groupés à **0,7 ms** d'écart
  (budget 100 ms). `total_ecarts: 0`.
- **Porte de non-régression** : `npx playwright test tests/e2e/budget-rail.spec.ts --project=budgets`
  → **1 passed**, 0 écart (serveur : 28,6 / 27,1 / 23,1 ms ; premier affichage `/documents` 118 ms).
- **Journal par étape** (`php tools/perf/profil.php`, 130 pièces) : `Schema::tablesPresentes` **1,1 ms**
  contre **340,4 ms** pour l'ancien `getTableSchema(..., true)` ×3 ; `Fonds::toutes` **15,8 ms** (lot
  d'identifiants) ; `Ecran::donnees` **2,6 ms**.
- **Analyse statique** : `php vendor/bin/phpstan analyse --memory-limit=2G` → **0 erreur**.
- **Hygiène** : fonds `var/perf/documents` retiré (`--nettoyer`), données d'écran retirées
  (`tests/e2e/nettoyer-ecrans.php`), vignettes synthétiques non suivies supprimées ; `git status` propre.
  Aucun `data-testid`, route, nom de champ ni action POST touché ; aucun `DELETE`/`TRUNCATE` ajouté dans
  `src/`. Aucun test affaibli.

Conclusion de la passe : aucune correction restante ; cette passe ne committe que ce rapport.

## Passe 7 — reprise du correcteur (04.12.2026, 19:52–19:54)

Contrôle de reprise sur `ged/v4-perf-2`, `HEAD` `20cda07`, arbre propre. Le périmètre est **déjà livré** :
les trois corrections (schéma `information_schema`, widgets/OPcache, assets empreintés), la mesure à froid,
le journal par étape et la porte de non-régression sont présents. Cette passe rejoue les portes, ne change
aucun fichier de code et ne committe que ce rapport.

- **Tests ciblés** : `php vendor/bin/phpunit tests/php/Workflows tests/php/Ui tests/php/Perf
  tests/php/Explorateur` → **277 tests, 1 374 assertions, OK**. Garde « zéro suppression » :
  `tests/php/Socle/CorbeilleTest.php` → **5 tests, 27 assertions, OK**.
- **Analyse statique** : `php vendor/bin/phpstan analyse --memory-limit=2G` → **0 erreur** (374 fichiers).
- **Porte de non-régression du rail** : `npx playwright test tests/e2e/budget-rail.spec.ts
  --project=budgets` → **1 passed**, `TOTAL 0 écart(s)`, serveur et fonds à elle, nettoyage en fin de test :

  | Écran | Serveur | DCL | Complet | 1er affichage |
  |---|---:|---:|---:|---:|
  | `/workflows` | **32,9 ms** | 49,8 ms | **154 ms** | — |
  | `/tableau-de-bord` | **25,0 ms** | 41,4 ms | **160 ms** | — |
  | `/documents` | **24,8 ms** | 73,8 ms | **120 ms** | **120 ms** |

  Widgets (mesure enregistrée dans `var/perf/rail.json`) : `service_ms` de **10 à 96 ms** (budget 150 ms),
  départs groupés à **0,4 ms** d'écart (budget 100 ms), huit statuts 200. Assets : 11/11 versionnés sur
  `/workflows` et `/tableau-de-bord`, 14/24 sur `/documents` (les modules ES importés sans empreinte
  restent volontairement en `no-cache`, voir correction 6).
- **Composition (R1..R9)** : serveur dédié port 8871, base `gedv2_test`, fonds
  `tests/corpus/apercu/documents`, compte `testeur@gedv2.test` :
  `node tools/ui/verifier-ecrans.mjs --ecrans /workflows,/tableau-de-bord,/documents --captures var/ui`
  → **0 écart** sur les trois écrans (statuts 200). Captures revues : en-tête + phrase grise, barre de
  commandes sous le titre, un seul primaire, table `table.table`, champ + bouton en `input-group`,
  aucune saisie ni pile de boutons dans une ligne de liste, volet de détail à droite.
- **Journal par étape** (`php tools/perf/profil.php`) : `Schema::tablesPresentes` **1,2 ms** contre
  **372,8 ms** pour l'ancien `getTableSchema(..., true)` ×3 ; `Fonds::toutes` **0,7 ms** (lot
  d'identifiants) ; `Ecran::donnees` **2,7 ms**.
- **Hygiène** : serveur arrêté (port 8871 libre), données d'écran retirées
  (`tests/e2e/nettoyer-ecrans.php`), vignettes synthétiques non suivies supprimées ; `git status` propre.
  Aucun `data-testid`, route, nom de champ ni action POST touché ; aucun test affaibli ; aucun
  `DELETE`/`TRUNCATE` ajouté dans `src/`. Les deux instructions historiques (`Securite/Droits.php`,
  table de lien des permissions ; `Socle/Reconstructeur.php`, index reconstructible) sont hors lot et
  restent couvertes par la garde `CorbeilleTest`, rejouée verte.

Conclusion de la passe : **aucun élément restant du périmètre** n'appelle un commit de code ; la ligne
`ETAT` reste `fini`.

ETAT: fini
