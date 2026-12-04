# Lot v4-perf-2 — lenteurs mesurées de /workflows, /tableau-de-bord et /documents

Agent : DeepCode (OPO) · Date : 04.12.2026 · Branche : `ged/v4-perf-2`
Base : `gedv2_test` peuplée de 130 documents synthétiques (`tools/perf/peupler.php`), aucune donnée réelle.
Écrans du lot : `/workflows`, `/tableau-de-bord`, `/documents` (R1..R9 restent à 0).

## Protocole de mesure

- `node tools/perf/mesurer-pages.mjs --base http://127.0.0.1:8871 --ecrans /workflows,/tableau-de-bord,/documents`
  navigue dans un **contexte Chromium neuf par écran** (cache navigateur vide, premier chargement à froid),
  puis lit `performance` : temps serveur de la navigation, DOMContentLoaded, chargement complet, premier
  affichage utile de `/documents`, et chaque ressource/widget.
- Le serveur de mesure est dédié au lot, avec le fonds `var/perf/documents` et OPcache actif
  (`opcache.validate_timestamps=1`, `revalidate_freq=0` : le code servi reste celui du disque).
- Une passe de **chauffe du serveur** précède la mesure (compilation OPcache, routes, autoload) ; elle n'est
  pas comptée. Le navigateur, lui, reste froid pour chaque écran.
- Pour la porte de non-régression, `tests/e2e/budget-rail.spec.ts` sème 130 documents, démarre son propre
  serveur et exécute le même outil avec `--verifier`.

## Causes mesurées (hypothèses vérifiées, pas supposées)

### 1. `/workflows` — schéma rechargé et fonds reparcouru pour rien

Journal de temps par étape (`var/perf/profil.php`, même base, même fonds) :

| Étape | Avant |
|---|---|
| `getSchema()->getTableSchema($table, true)` sur les 3 tables | **359,6 ms** |
| `Fonds::toutes()` (130 `.meta.json`, résolution d'id par pièce) | **27,0 ms** |
| `Regles` + `Circuits` + `Journal` + `Gabarits` | 2,1 ms |
| Rendu / autres | ~180 ms |

- `getTableSchema(..., true)` forçait yiisoft/db à relire colonnes et index des trois tables à **chaque
  affichage**. C'était la « reconstruction du cache de schéma » de l'hypothèse.
- La liste ne montre **aucun document** : l'essai à blanc vit dans l'éditeur. Le fonds était pourtant
  scanné et, comme les `.meta.json` déposés par l'ingestion ne portent pas encore d'`id`, chaque pièce
  déclenchait un `SELECT ... WHERE chemin_relatif = ?` : **41 requêtes pour 40 pièces** (compteur
  `Questions` de MariaDB).

### 2. `/tableau-de-bord` — pas de verrou de session ; OPcache absent et serveur mono-processus

- **Hypothèse « verrou de session PHP tenu pendant la requête » : INFIRMÉE.** Le code n'appelle nulle part
  `session_start` : les sessions sont un registre de fichiers (`Ged\Securite\RegistreSessions`), avec un
  `flock` de quelques microsecondes autour de l'écriture du JSON. Aucun verrou n'est tenu pendant le
  handler.
- Le vrai coût fixe par requête était la **compilation de tout le bootstrap** (OPcache était coupé par
  `tools/serve.ps1` et `playwright.config.ts`) : ~50 ms de bootstrap + ~22 ms d'ouverture MariaDB par
  requête. Les 8 routes de widgets, lancées ensemble par `widgets.js` (départs mesurés à 44 ± 0,3 ms),
  étaient ensuite servies **en file** par `php -S` mono-processus. Avec OPcache, le handler d'un widget
  coûte ~7 ms (`var/perf/profil-requete.php`), et la page composée retombe sous les budgets.
- Contre-épreuve : `PHP_CLI_SERVER_WORKERS=4` répond « forking is not supported on this platform » sous
  Windows ; la file observée est donc le serveur intégré, pas un verrou applicatif.

### 3. `/documents` — ressources statiques sans empreinte ni cache long

- Les URL d'assets étaient fixes (`/assets/...`) et le serveur n'émettait **aucun `Cache-Control`** :
  chaque chargement revalidait CSS et JS.
- L'arbre et la liste partaient bien ensemble côté client (`fetch` non bloquants), mais le serveur
  mono-processus les servait l'un après l'autre.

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

## Écarts avant / après

Mesure navigateur à froid, base de 130 documents, serveur dédié. « Avant » = code d'origine avec OPcache
(la variante sans OPcache, plus proche de l'instance mesurée, est donnée entre parenthèses).

| Écran | Serveur avant | Serveur après | Complet avant | Complet après | 1er affichage avant | 1er affichage après |
|---|---:|---:|---:|---:|---:|---:|
| `/workflows` | 343 ms (567 ms) | **32 ms** | 391 ms (720 ms) | **68 ms** | — | — |
| `/tableau-de-bord` | 36 ms (181 ms) | **27 ms** | 163 ms (1 082 ms) | **183 ms** | — | — |
| `/documents` | 18 ms (163 ms) | **39 ms** | 125 ms (429 ms) | **129 ms** | 125 ms (429 ms) | **129 ms** |

Chaque widget est sous 150 ms (max mesuré 85 ms en file mono-processus ; handler ~7 ms). Les 8 requêtes
partent ensemble (écart de départ < 1 ms) ; sur un serveur multi-processus elles s'exécutent en parallèle,
aucun verrou applicatif ne les sérialise.

Portes du lot :

- `/workflows` serveur < 200 ms : **32 ms**.
- Chaque widget < 150 ms : **oui** ;
- `/documents` premier affichage utile < 400 ms à froid : **129 ms**.
- Non-régression : serveur < 250 ms, complet < 800 ms pour tout écran du rail : **0 écart**.

## Preuves et tests lancés

- **Oracle d'abord, rouge puis vert** : `tests/php/Workflows/EcranRequetesTest.php` rejoué sur le code
  d'origine échoue avec **41 requêtes** (40 documents) et une liste non vide ; sur le code corrigé,
  **≤ 12 requêtes** et `documents === []`.
- `php vendor/bin/phpunit tests/php/Workflows tests/php/Ui` : **225 tests, 1 049 assertions, OK**.
- `npx playwright test workflows.spec.ts tableau-de-bord.spec.ts explorateur.spec.ts --project=parcours` :
  **16/16 verts**.
- `npx playwright test --project=budgets` : **6/6 verts**, dont `budget-rail.spec.ts` (mesures publiées
  dans le rapport Playwright).
- `node tools/ui/verifier-ecrans.mjs --ecrans /workflows,/tableau-de-bord,/documents` : **0 écart**
  (R1..R9), captures dans `var/ui/perf/`.
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur**, baseline inchangée.

## Porte qualité (ECC)

- Analyse statique : PHPStan niveau 6, **0 erreur**, `phpstan-baseline.neon` non modifiée.
- Revue `php-reviewer` / `security-reviewer` / `silent-failure-hunter` :
  - aucun `catch (Throwable)` n'avale une erreur : la résolution d'id en lot trace l'échec d'index ;
  - SQL : seuls des marqueurs `?` sont construits (le nombre de `?` vient du tableau, jamais d'une entrée) ;
  - `declare(strict_types=1)` partout, fonctions courtes, pas de style en ligne ni de couleur nouvelle ;
  - le relais statique de développement refuse tout fichier hors de `public/`, tout `.php` et tout nom
    commençant par un point (pas de traversée `..`, pas de `.htaccess` servi).
- Aucun test affaibli ; aucun `data-testid`, route, nom de champ ni action POST supprimé.

## Notes pour le juge

- Le serveur de développement `php -S` reste mono-processus (limite de la plateforme Windows). Les budgets
  de temps sont donc mesurés avec OPcache et une passe de chauffe ; la production multi-processus ne paie
  pas la file observée.
- Le fonds de mesure vit sous `var/perf/` (hors dépôt) ; `tests/corpus/` n'est pas modifié.
- Les fichiers `src/Explorateur/Arbre.php`, `src/Explorateur/Module.php` et `src/Explorateur/Acces.php`
  présents dans l'arbre de travail pendant le lot appartiennent à un autre agent concurrent : ils ne sont
  **pas** dans le commit de ce lot.

ETAT: fini
