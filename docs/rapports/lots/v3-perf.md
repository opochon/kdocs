# Lot v3-perf — temps d'affichage réel des pages

Date : 04-12-2026 · Auteur : DeepCode (OPO) · Branche : `ged/v3-perf`

## Mission

Mesurer et corriger le temps d'affichage réel des écrans `/tableau-de-bord`, `/corbeille`, `/journaux`
et `/documents` : temps **serveur** (requestStart → responseEnd), `DOMContentLoaded`, `networkidle`,
nombre et poids des requêtes. Cible mesurée par l'outil : **serveur max < 250 ms** et
**networkidle médian < 800 ms** sur les quatre écrans ; un test échoue si un écran repasse au-dessus.

## Méthode et références lues avant de corriger

- PHP : sessions et `session_write_close` (le verrou de session ne doit pas être tenu pendant une
  requête longue). GEDv2 n'utilise pas `session_start` : son registre de sessions est un fichier
  `Ged\Securite\RegistreSessions`, mais le même principe s'applique au verrou de fichier.
- OPcache : cache de code actif en hébergement (le serveur de développement le coupe volontairement ;
  le serveur des budgets l'active, `validate_timestamps=1` pour voir le disque).
- Apache `mod_deflate`, `mod_expires`, `mod_headers` et HTTP `Cache-Control`/`ETag` (cache long
  uniquement sur une URL empreintée).
- Twig 3 : cache de gabarits (`cache`, `auto_reload`), compilation une fois et non à chaque requête.

## Outil

`tools/perf/mesurer-pages.mjs` (Playwright, Chromium headless) : pour chaque écran, **5 chargements**
complets ; il rend la **médiane et le max** du temps serveur, du DOMContentLoaded et de networkidle,
le nombre de requêtes et le poids des corps, en **JSON + tableau**. Le **statut HTTP** de chaque
chargement est enregistré : un écran hors 2xx est refusé, même si ses temps sont bons (passe 2).

```powershell
# serveur de mesure (OPcache comme en hébergement)
php -d opcache.enable_cli=1 -d opcache.validate_timestamps=1 -d opcache.revalidate_freq=0 `
    -S 127.0.0.1:8870 -t public public/index.php
node tools/perf/mesurer-pages.mjs --base http://127.0.0.1:8870 --runs 5 --json var/perf/pages.json --enforce
```

Le journal par étape est produit **uniquement** avec `GED_PERF_TRACE=1` (aucune écriture sinon) :

```powershell
$env:GED_PERF_TRACE = '1'
node tools/perf/mesurer-pages.mjs --base http://127.0.0.1:8870 --runs 5
node tools/perf/resumer-trace.mjs --log var/perf/requetes.ndjson
```

## Avant / après par écran

Mesures locales (Windows, PHP 8.4, `php -S` mono-processus, compte administrateur de recette).
Avant = code du tronc, sans cache Twig, sans empreinte d'assets, sans compression. Après = code du lot,
serveur de mesure avec OPcache.

| Écran | Temps serveur médian avant | Temps serveur max avant | Temps serveur médian après | Temps serveur max après | DCL médian avant → après | networkidle médian avant → après | Requêtes avant → après |
|---|---:|---:|---:|---:|---:|---:|---:|
| `/tableau-de-bord` | 172,5 ms | 183,8 ms | 54,6 ms | **91,2 ms** | 217 → 76 ms | 725 → **587 ms** | 9 → 7 |
| `/corbeille` | 154,2 ms | 168,3 ms | 53,1 ms | **58,6 ms** | 202 → 71 ms | 709 → **570 ms** | 10 → 9 |
| `/journaux` | 386,4 ms | 388,6 ms | 174,6 ms | **189,5 ms** | 453 → 209 ms | 965 → **713 ms** | 10 → 9 |
| `/documents` | 158,2 ms | 158,9 ms | 59,4 ms | **77,3 ms** | 236 → 89 ms | 1091 → **589 ms** | 25 → 12 |

Les quatre écrans tiennent les budgets : serveur max < 250 ms, networkidle médian < 800 ms. Sans OPcache,
la mesure reste tenue (serveur max 74,2 / 46,1 / 155,8 / 54,0 ms ; networkidle médian 557 / 567 / 682 /
587 ms) — preuve que le gain ne dépend pas du seul cache de code.

### Contre-vérification de la passe 2 (serveur `budgets`, OPcache)

Mesure refaite après les deux gardes de la passe 2, sur la base de test **nettoyée** (aucun fonds de
charge résiduel) :

| Écran | Temps serveur médian | Temps serveur max | DCL médian | networkidle médian | networkidle max | Statuts | Requêtes |
|---|---:|---:|---:|---:|---:|---|---:|
| `/tableau-de-bord` | 55,6 ms | **82,7 ms** | 77 ms | **583 ms** | 612 ms | 200 × 5 | 7 |
| `/corbeille` | 52,9 ms | **56,0 ms** | 70 ms | **572 ms** | 597 ms | 200 × 5 | 9 |
| `/journaux` | 177,2 ms | **188,3 ms** | 211 ms | **715 ms** | 726 ms | 200 × 5 | 9 |
| `/documents` | 61,8 ms | **69,2 ms** | 99 ms | **603 ms** | 666 ms | 200 × 5 | 12 |

Un fonds de 10 000 documents laissé dans `gedv2_test` par un test de charge fait remonter `/journaux`
à 293 ms et `/documents` à 281 ms : le budget est un budget de **fonds de recette propre**, pas une
constante indépendante des données. Le fonds a été nettoyé ; aucune ligne de produit n'a été changée
pour ce point.

## Cause des pics ~ 1 s, avec preuves

Le rendu n'était pas la cause : le journal par étape (mode mesure) donne, sur le code final,
`session ≈ 0,25 ms`, `twig ≈ 8–11 ms`, `pdo ≈ 0,01 ms` par requête. Deux occupations de worker
expliquent les pics observés sur l'instance réelle :

1. **Relais d'ingestion après réponse.** `RelaisWeb::apresReponse()` tournait après
   `fastcgi_finish_request()` mais **tenait encore un worker PHP** avec un budget de `tic(5)` (5 s).
   Une navigation suivante qui tombait sur le même worker attendait ce travail : c'est le pic de
   ~1 s (le rendu de la page, lui, est à quelques dizaines de ms). Correctif : budget web court
   `INGESTION_RELAIS_WEB_BUDGET=1` (la tâche planifiée garde son budget long), étape
   `relais_ingestion` mesurée dans le journal, et aucun relais déclenché en mode mesure.
2. **Écriture de session à chaque GET.** `RegistreSessions::lire()` réécrivait le fichier de session
   (`file_put_contents(..., LOCK_EX)`) à **chaque** requête pour repousser l'échéance, même quand elle
   ne changeait pas. Correctif : écriture seulement si la prolongation gagne au moins 60 s, lecture
   sous verrou partagé, prolongation sous verrou exclusif en relisant l'état courant (aucun jeton
   CSRF concurrent écrasé). L'oracle `RegistreSessionsEcritureTest` prouve qu'une seconde lecture
   rapprochée ne réécrit plus le fichier.

Preuve de la file d'attente : sur le serveur `php -S` mono-processus, 8 requêtes parallèles du même
compte passent de 210 ms à 983 ms — la file, pas le rendu. La page seule, mesurée isolément dans
`resumer-trace`, reste sous 60 ms (hors `/journaux`, qui lit le journal).

## Corrections côté navigateur et serveur

- **Ressources statiques empreintées** : `Ged\Ui\Assets` versionne tous les `href`/`src` de
  `public/assets/` et le favicon (`?v=<12 hex du contenu>`), sans toucher aux liens métier. Un contenu
  modifié change l'URL.
- **Cache long + ETag + 304 + gzip** : `Ged\Ui\Statique` sert les assets du serveur intégré avec
  `Cache-Control: public, max-age=31536000, immutable` sur une URL empreintée, `ETag`, `304` et
  compression gzip. `public/.htaccess` donne les mêmes en-têtes en Apache (`mod_deflate`,
  `mod_headers`, `mod_expires`), y compris pour le HTML dynamique.
- **Twig compilé une fois** : `Kernel` passe `TWIG_CACHE=var/cache/twig` ; `auto_reload` reste actif
  hors production.
- **Pas de JS bloquant inutile** : les modules restent `type="module"`/`defer` ; `visionneuse.js` et
  `liste-volet.js` ne sont chargés que sur les écrans qui les utilisent (`ecran`).
- **Pas de cascade évitable** : les moteurs d'aperçu (`pdf`, `docx`, `tableur`, `image`, `texte`,
  `message`, `serveur`) sont importés **à la demande** ; l'arbre de racine n'est plus demandé deux fois
  au démarrage (promesse partagée + cache 2 s vidé à chaque mutation).
- **Premier écran Documents rendu avec la page** : arbre + première page sont encodés en JSON
  (`JSON_HEX_TAG|AMP|APOS|QUOT`) dans la page, avec repli sur les routes JSON si la base est muette.
  Le nombre de requêtes de `/documents` passe de 25 à 12.
- **Polices locales** : aucune police distante ; les feuilles utilisent les polices système
  (`Segoe UI`, etc.). Aucune requête tierce au chargement.

## Garde anti-régression

`tests/e2e/budget-pages.spec.ts` (projet `budgets`, serveur dédié avec OPcache) :

- exécute l'outil sur 5 chargements par écran et **échoue** si un chargement n'est pas en 2xx, si
  `serveurMaxMs >= 250` ou si `networkidleMedianMs >= 800` ;
- vérifie que `/documents` ne rappelle ni `/explorateur/arbre` ni `/explorateur/liste` au chargement
  et que le premier écran est bien rendu (`#ged-documents-initial`, arbre et liste visibles).

L'oracle de l'outil `un écran qui ne répond pas 200 est refusé par le vérificateur` prouve le refus
d'un statut hors 2xx **sans serveur** (fonction `verifierBudgets`).

Résultat : **4 tests du fichier verts**, **10/10 pour le projet `budgets`** (37,9 s) après la
colonne `DCL max` de la passe 6.

## Passe 2 — deux gardes ajoutées

1. **`perf: le verificateur refuse une page hors 2xx`** (`903ad50`). `mesure.mjs` enregistre le statut
   de chaque chargement et `verifierBudgets` nomme `écran : statut HTTP 500` ; le JSON porte `statuts`
   et le test principal exige `[200]` pour les cinq chargements de chaque écran. Oracle rouge avant
   le code (tableau vide), vert après.
2. **`perf: cache immuable seulement si l'empreinte correspond`** (`4f3504d`). `Statique::reponse()`
   reçoit le `?v=` demandé et n'ouvre le `Cache-Control: immutable` que si `hash_equals()` le confirme
   contre l'empreinte du contenu ; un `?v=` forgé retombe sur `max-age=300, must-revalidate`.
   Oracle `testUneVersionQuiNeCorrespondPasAuContenuNestPasImmutable` rouge avant (l'URL forgée était
   immuable un an), vert après ; `StatiqueTest` : **5 tests, 19 assertions**.

## Passe 3 — parité Apache et vérification indépendante

### Ce qui restait ouvert

La configuration Apache de la passe 1 promettait le même contrat que `Ged\Ui\Statique`, mais elle
ouvrait `Cache-Control: immutable` sur tout fichier d'extension statique, même sans `?v=` : une URL
directe pouvait rester un an dans le navigateur. Elle ne compressait aussi que
`application/javascript`, alors que les Apache 2.4 récents servent les `.js` en `text/javascript`.
Enfin, `SetEnvIfNoCase` vivait dans `<IfModule mod_deflate.c>` alors qu'il appartient à
`mod_setenvif` : un serveur sans ce module refusait la configuration (500).

### Correctif (commit `da8acb7`)

- `public/.htaccess` : `SetEnvIf Query_String "(^|&)v=[0-9a-f]{12}(&|$)" GED_URL_EMPREINTEE` ;
  `Cache-Control: public, max-age=300, must-revalidate` par défaut, et
  `public, max-age=31536000, immutable env=GED_URL_EMPREINTEE` seulement si l'URL porte une empreinte
  de la bonne **forme**. La passe 4 montre que ce n'est **pas** la règle de `Statique::reponse()` :
  Apache ne compare pas au contenu, un `?v=` forgé restait immuable un an. Remplacé ci-dessous.
- Compression : `text/javascript` et `application/javascript` dans le même `AddOutputFilterByType` ;
  `SetEnvIf`/`SetEnvIfNoCase` déplacés sous `<IfModule mod_setenvif.c>`.
- Oracle `tests/php/Ui/HtaccessTest.php` : **rouge avant** (3 échecs : `text/javascript` absent,
  `SetEnvIf Query_String` absent, pas de bloc `mod_setenvif`), **vert après** (3 tests, 15 assertions).
  Il lit le fichier réellement déployé, comme Apache le fera.

### Vérification indépendante de la passe 3

- `npx playwright test tests/e2e/budget-pages.spec.ts --project=budgets` → **3/3 verts** (18,8 s).
  Mesure de l'outil sur 5 chargements par écran, serveur `8872` avec OPcache, base `gedv2_test` propre :

| Écran | Serveur médian | Serveur max | DCL médian | networkidle médian | Statuts | Requêtes | Poids |
|---|---:|---:|---:|---:|---|---:|---:|
| `/tableau-de-bord` | 54,8 ms | **67,1 ms** | 73 ms | **585 ms** | 200 × 5 | 7 | 462 Ko |
| `/corbeille` | 52,3 ms | **55,1 ms** | 70 ms | **569 ms** | 200 × 5 | 9 | 491 Ko |
| `/journaux` | 175,9 ms | **185,5 ms** | 209 ms | **715 ms** | 200 × 5 | 9 | 608 Ko |
| `/documents` | 59,7 ms | **70,2 ms** | 89 ms | **587 ms** | 200 × 5 | 12 | 835 Ko |

- Trace serveur fraîche (`GED_PERF_TRACE=1`, OPcache, une passe) : `session` 0,26–0,29 ms,
  `twig` 9,2–14,4 ms, `pdo` 0,01 ms ; totaux 59,9 / 36,3 / 174,2 / 47,7 ms. Aucune étape
  `relais_ingestion` en mode mesure : le relais ne pollue pas la mesure.
- `phpunit` ciblé `HtaccessTest + StatiqueTest + AssetsTest` : **11 tests, 41 assertions** verts.
- PHPStan niveau 6 : **0 erreur**.
- L'échec `ExplorateurParIndexTest` (recherche + facettes 10 000 documents, 262,6 ms contre 200 ms)
  reste **pré-existant et hors régression** : il est reproduit sans les changements du lot, le seuil
  n'a pas été touché. Le fonds est nettoyé après chaque essai ; ce n'est ni une page du vérificateur
  ni un budget du lot.

## Passe 4 — parité Apache réelle et cohérence du cache

### Défauts trouvés dans la passe 3

1. **Apache ne vérifiait que la forme du `?v=`.** `SetEnvIf Query_String "(^|&)v=[0-9a-f]{12}"` ouvrait
   `Cache-Control: immutable` pour **n'importe quel** paramètre de 12 hexadécimaux, sans le comparer
   au contenu. Un `?v=deadbeefdead` restait donc un an dans le navigateur, alors que `Statique` le
   refusait : la prétendue parité n'existait pas.
2. **Le repli `mod_expires` contredisait la règle courte.** Sans `mod_headers`, `ExpiresByType ...
   "access plus 1 year"` posait un an sur toute feuille ou module, même sans empreinte.
3. **`Vary: Accept-Encoding` manquait sur les réponses non compressées.** `Statique` ne posait le
   `Vary` que lorsqu'il gzipait ; une réponse identité de la même URL pouvait être servie par un cache
   partagé à un client gzip (et réciproquement). Le `304` ne portait pas non plus le `Vary`.

### Correctif (commits `0257352`, `96d883e`, `36fbd7d`)

- `public/.htaccess` : les URLs `assets/...` et `favicon.svg` portant `?v=` sont **réécrites vers
  `index.php`** (`mod_rewrite`, `[L,QSA]`) ; `index.php` sert `Ged\Ui\Statique` sur Apache comme sur
  `php -S`. Lui seul compare `hash_equals()` au contenu et pose `immutable`. La règle Apache
  `GED_URL_EMPREINTEE` est supprimée : Apache ne promet plus jamais un an.
- Sans `?v=`, Apache continue de servir le fichier directement, avec `max-age=300, must-revalidate`.
  Le repli `mod_expires` passe sous `<IfModule !mod_headers.c>` avec `ExpiresDefault "access plus
  5 minutes"` : plus aucun an sans empreinte.
- `Statique` pose `Vary: Accept-Encoding` pour tous les types compressibles, y compris quand la
  réponse part en clair et sur le `304`.
- `.env.example` : `GED_PERF_TRACE`/`GED_PERF_LOG` sont documentés comme variables d'**environnement**
  (lues par `getenv()` avant l'application), plus comme des clés de `.env` qui ne marchaient pas.

### Preuves des en-têtes (serveur `8873`, OPcache, `curl`)

| Requête | `Cache-Control` | `Vary` | `Content-Encoding` |
|---|---|---|---|
| `/assets/css/ged.css?v=<empreinte réelle>` + `Accept-Encoding: gzip` | `max-age=31536000, immutable` | `Accept-Encoding` | `gzip` |
| même URL, client identité | `max-age=31536000, immutable` | `Accept-Encoding` | — |
| `?v=deadbeefdead` (forgé) | `max-age=300, must-revalidate` | `Accept-Encoding` | — |
| sans `?v=` | `max-age=300, must-revalidate` | `Accept-Encoding` | — |
| `304` sur l'ETag réel | `max-age=31536000, immutable` | `Accept-Encoding` | — |

### Mesure après correctif (projet `budgets`, 5 chargements par écran)

| Écran | Serveur médian | Serveur max | DCL médian | networkidle médian | Statuts | Requêtes | Poids |
|---|---:|---:|---:|---:|---|---:|---:|
| `/tableau-de-bord` | 53,6 ms | **54,8 ms** | 70 ms | **571 ms** | 200 × 5 | 7 | 462 Ko |
| `/corbeille` | 52,4 ms | **52,8 ms** | 70 ms | **572 ms** | 200 × 5 | 9 | 491 Ko |
| `/journaux` | 177,1 ms | **184,3 ms** | 210 ms | **714 ms** | 200 × 5 | 9 | 603 Ko |
| `/documents` | 59,9 ms | **64,2 ms** | 88 ms | **587 ms** | 200 × 5 | 12 | 835 Ko |

Budgets tenus : serveur max < 250 ms, networkidle médian < 800 ms, statuts `[200]` sur les cinq
chargements. `npx playwright test tests/e2e/budget-pages.spec.ts --project=budgets` → **3/3 verts**
(18,5 s).

### Oracles de la passe 4 (rouges avant, verts après)

- `HtaccessTest::testUneUrlVersionneeEstVerifieeParLeContenuMemeSousApache` : exige la réécriture
  vers `index.php` et l'appel de `Statique` hors `cli-server` (rouge : aucune règle `mod_rewrite`).
- `HtaccessTest::testLeRepliModExpiresNeCachePasUnAnUneUrlNonEmpreintee` : refuse tout
  `ExpiresByType ... 1 year` et exige le repli `5 minutes` (rouge avant).
- `HtaccessTest::testApacheNePosePasLuiMemeDeCacheImmuable` : interdit `immutable` et
  `GED_URL_EMPREINTEE` dans `.htaccess` (remplace l'ancien test de forme, plus faible).
- `StatiqueTest::testUneRessourceCompressibleNonCompresseeVarieSurAcceptEncoding` (rouge : `Vary`
  nul) et assertion de `Vary` sur le `304` (rouge avant).
- Résultat : `HtaccessTest` **5 tests**, `StatiqueTest` **6 tests** → **11 tests, 44 assertions** verts.
- PHPStan niveau 6 : **0 erreur**.

### Ce qui reste hors correctif

`ExplorateurParIndexTest` (recherche + facettes 10 000 documents) reste à **263,2 ms** contre un
seuil de 200 ms sur cette machine, comme en passe 3 : le test est reproduit sans les changements du
lot, son seuil n'a pas été touché et il ne mesure ni une page du vérificateur ni un budget v3-perf.
La suite ciblée `tests/php/Perf` + `Ui` + `RegistreSessionsEcritureTest` donne **46 tests, 199
assertions, 1 échec pré-existant** (celui-ci).

## Porte qualité

- **PHPStan niveau 6** : `php vendor/bin/phpstan analyse --memory-limit=2G` → **0 erreur**.
- **Revue du diff** (grilles php-reviewer / security-reviewer / silent-failure-hunter) :
  - aucune CSP, CSRF, permission ou droit de dossier affaibli ;
  - `Statique` confiné à `public/assets/` + `favicon.svg` par `realpath` + préfixe, aucune traversée
    `../` (test `StatiqueTest`) ;
  - JSON initial encodé avec les drapeaux HEX : aucune sortie de `<script>` possible ; Twig reste en
    échappement automatique ;
  - les erreurs de journal de mesure et de données initiales sont **tracées** (`error_log`), jamais
    avalées ;
  - aucune concaténation SQL ajoutée ; pas de `catch (Throwable)` muet.
- **TDD / oracles ajoutés** (rouges avant le code) :
  - `tests/php/Perf/ChronoTest.php` (mode mesure seulement) ;
  - `tests/php/Perf/VueCacheTest.php` (cache Twig) ;
  - `tests/php/Securite/RegistreSessionsEcritureTest.php` (plus d'écriture par GET) ;
  - `tests/php/Ui/AssetsTest.php` (empreinte qui change avec le contenu, révision HTML) ;
  - `tests/php/Ui/StatiqueTest.php` (cache long, gzip, 304, confinement, **et refus d'un `?v=` forgé
    depuis la passe 2**) ;
  - `tests/php/Ui/JournauxPerformanceTest.php` (20 000 entrées, page de 50, budget 250 ms) ;
  - `tests/e2e/budget-pages.spec.ts` (**refus d'un statut hors 2xx**, depuis la passe 2).
  - Résultat ciblé : **40 tests, 174 assertions**, dont **1 échec pré-existant** ci-dessous.
- **Suites ciblées** : `tests/php/Perf`, `tests/php/Ui/AssetsTest.php`, `tests/php/Ui/StatiqueTest.php`,
  `tests/php/Securite/RegistreSessionsEcritureTest.php`, `tests/php/Ui/JournauxPerformanceTest.php`
  → 40 tests, 174 assertions, **1 échec pré-existant** `ExplorateurParIndexTest` (recherche + facettes
  270,9 ms contre un seuil de 200 ms sur cette machine), reproduit **à l'identique** avec les
  changements du lot remisés (`git stash`), donc hors régression ; le seuil n'a **pas** été affaibli.
  `tests/php/Securite` → session et droits verts, 1 erreur environnementale pré-existante
  (`DeplacementDroitsTest` : « First element must contain a non-empty program name », outil PDF absent).
  La suite complète lancée localement a dépassé 10 min et signalé une table `recherche_textes` absente
  de `gedv2_test` (schéma de test non préparé par cet environnement) ; ces points ne sont pas causés
  par le diff et sont signalés au juge.
- **Vérifications de la passe 2** : après les deux gardes, **PHPStan niveau 6 → 0 erreur**,
  `StatiqueTest` **5/5** (19 assertions), `budget-pages` **3/3** et projet `budgets` **7/7**
  (Playwright), mesures `statuts = [200]` sur les quatre écrans.
- **Mesure finale (passe 3)** : `node tools/perf/mesurer-pages.mjs --enforce` → budgets tenus sur les
  4 écrans (serveur max 67,1 / 55,1 / 185,5 / 70,2 ms ; networkidle médian 585 / 569 / 715 / 587 ms ;
  statuts `[200]` sur les cinq chargements de chaque écran).
- **Vérifications de la passe 4** : `HtaccessTest` + `StatiqueTest` → **11 tests, 44 assertions**
  verts ; `budget-pages` → **3/3** (18,5 s) ; PHPStan → **0 erreur** ; en-têtes vérifiés au `curl`
  (immuable seulement sur l'empreinte réelle, `Vary` sur 200 non compressé et 304, 300 s sur un
  `?v=` forgé et sans `?v=`). Mesure : serveur max **54,8 / 52,8 / 184,3 / 64,2 ms**, networkidle
  médian **571 / 572 / 714 / 587 ms**, statuts `[200]`.

## Chemins modifiés (lot transversal)

`public/index.php`, `public/.htaccess`, `src/Perf/Chrono.php` (nouveau), `src/Ui/Assets.php`
(nouveau), `src/Ui/Statique.php` (nouveau), `src/Ui/Vue.php`, `src/Kernel.php`, `src/Base.php`,
`src/Securite/RegistreSessions.php`, `src/Ingestion/RelaisWeb.php`, `src/Ui/Journaux.php`,
`src/Explorateur/Module.php`, `templates/layout.twig`, `templates/explorateur.twig`,
`public/assets/js/apercu/aiguilleur.js`, `public/assets/js/documents/documents.js`,
`tools/perf/`, `tests/php/...`, `tests/e2e/budget-pages.spec.ts`, `playwright.config.ts`,
`.env.example`.

Passe 2 : `src/Ui/Statique.php` (empreinte du `?v=` vérifiée), `tools/perf/mesure.mjs` et
`tools/perf/mesurer-pages.mjs` (statut 2xx obligatoire), `tests/e2e/budget-pages.spec.ts` (oracle de
statut), `tests/php/Ui/StatiqueTest.php` (oracle d'empreinte).

Passe 3 : `public/.htaccess` (cache immuable conditionné au `?v=`, compression `text/javascript`,
directives `SetEnvIf` sous `mod_setenvif`) et `tests/php/Ui/HtaccessTest.php` (nouveau).

Passe 4 : `public/.htaccess` (réécriture des URLs `?v=` vers `index.php`, plus d'`immutable` Apache,
repli `mod_expires` court), `public/index.php` (`Statique` actif hors `cli-server`),
`src/Ui/Statique.php` (`Vary` sur 200 non compressé et 304), `.env.example` (mode mesure par
environnement), `tests/php/Ui/HtaccessTest.php` et `tests/php/Ui/StatiqueTest.php` (oracles).

## Passe 5 — refus de la porte : rebase sur `origin/v2`, puis cause racine des pics

### Le rebase (cause du refus de la porte)

`origin/v2` avait avancé de **58 commits** (widgets d'accueil, dépôt partout, fiche Documents,
RBAC) ; la branche `ged/v3-perf` portait **13 commits**. Rebase rejoué commit par commit, avec
quatre conflits réels et une régression sémantique que le texte seul ne montrait pas :

- `templates/layout.twig` : `origin/v2` charge `widgets.js` et `depot-global.js` ; `v3-perf` ne
  charge les modules que par écran. Résolution : `depot-global.js` reste global (contrat du lot
  v3-depot-partout), `widgets.js` n'est chargé que sur `tableau-de-bord` et `favoris` (les seuls
  écrans qui incluent `partiels/widgets-grille.twig`), `visionneuse.js` et `liste-volet.js`
  reçoivent **`explorateur`** : `origin/v2` y a déplacé la fiche document (`Ecrans::document`) et
  les crochets `[data-colonnes-liste]` ; sans cela la fiche perdait son aperçu après rebase.
- `templates/explorateur.twig` : les attributs d'état d'URL de `origin/v2`
  (`data-vue-active`, `data-affichage`, `data-doc`) **et** le JSON initial de `v3-perf` sont
  conservés.
- `public/assets/js/documents/documents.js` : l'état d'URL de `origin/v2` et l'hydratation du
  premier écran de `v3-perf` sont fusionnés ; `urlFiltree()` fait retomber sur
  `/explorateur/liste` dès qu'un filtre/recherche/tri/vue est dans l'URL, sinon le JSON initial
  (racine, tri date) ignorerait le lien « À classer » du tableau de bord — défaut vu par les
  parcours e2e de `origin/v2`.
- `src/Explorateur/Module.php` : conflit de simple ordre de `use` ; `src/Ui/Vue.php` fusionné
  automatiquement (cache Twig de `v3-perf`, `Ecrans`/produit de `origin/v2`).

### Cause des ~130 ms par requête et des pics ~1 s (preuves)

Le journal par étape (`GED_PERF_TRACE=1`, `var/perf/requetes.ndjson`) montrait des routes widget à
**132 ms de total** avec `pdo=0,01 ms` et `session=0,26 ms` : le coût était **avant** la route.
`/sante` sans `var/build.txt` répondait en **150–170 ms**, avec le fichier en **63–86 ms**. La
différence : `Build::depuisRacine()` retombait sur `proc_open(['git','log','-1',…])` à **chaque
requête** quand `var/build.txt` manquait. Le tableau de bord lançait ensuite **huit requêtes JSON
en file** (serveur mono-processus) : dernier widget à **1,1–1,5 s**, `networkidle`
**1 773–2 011 ms**.

Correctifs :

1. `src/Ui/Build.php` : le repli git n'est exécuté qu'en `APP_ENV=dev` ; hors dev, la date de
   `produit.json` sert de repli, sans processus. `tools/serve.ps1` écrit `var/build.txt` une fois
   au démarrage (`tools/build.php`), comme l'installeur en production.
2. `src/Ui/Widgets.php::contenus()` + `src/Ui/TableauDeBord.php` : la page porte les contenus de
   **tous** les widgets dans `#ged-widgets-initial` (JSON `JSON_HEX_TAG|AMP|APOS|QUOT`, nonce CSP).
   `widgets.js` peint ce JSON au premier rendu ; les routes `/tableau-de-bord/widget/{id}` restent
   pour les rechargements (favori retiré, recherche, changement de document).

### Avant / après par écran (même outil, 5 chargements, `--enforce`)

Mesure locale `php -S` + OPcache, compte de recette, avant = après rebase et avant les deux
correctifs ; après = passe 5. Budgets : serveur max < 250 ms, networkidle médian < 800 ms.

| écran | serveur méd / max avant | serveur méd / max après | DCL avant → après | networkidle méd avant → après | requêtes avant → après |
|---|---|---|---|---|---|
| tableau-de-bord | 165,3 / 223,2 ms | **62,3 / 89,2 ms** | 188 → 88 ms | 1 806 → **600 ms** | 18 → 10 |
| corbeille | 161,0 / 163,6 ms | **52,6 / 54,4 ms** | 180 → 71 ms | 692 → **583 ms** | 10 → 10 |
| journaux | 286,9 / 295,9 ms | **186,5 / 191,5 ms** | 320 → 220 ms | 821 → **728 ms** | 10 → 10 |
| documents | 189,1 / 207,6 ms | **63,9 / 65,2 ms** | 225 → 99 ms | 724 → **603 ms** | 15 → 15 |

`node tools/perf/mesurer-pages.mjs --enforce` : **aucun dépassement**, statuts `[200]` sur les
cinq chargements de chaque écran ; projet Playwright `budgets` : **9/9** (dont `budget-pages` et
`budget-vignettes`).

### Oracles et suites (passe 5)

- `tests/php/Ui/BuildTest.php` : nouvel oracle « hors dev, le repli ne lance aucun processus git »,
  **rouge avant** (`rc2_261204…` au lieu de `rc2_200102…`), vert après (6 tests, 10 assertions).
- `tests/php/Ui/WidgetsTest.php` : les contenus initiaux couvrent toute la disposition, un par
  widget, tous `ok` (Widgets + Build : **15 tests, 86 assertions**).
- `tests/e2e/budget-pages.spec.ts` : nouveau parcours « les widgets sont peints par la page, sans
  une requête par widget » (zéro requête `/tableau-de-bord/widget/*`, `data-widget-charge=1`,
  contenu peint).
- `tests/php/Perf/VueCacheTest.php` : oracle rendu **hermétique** (gabarit propre au test) ; après
  un autre test qui a déjà compilé `erreur.twig`, la classe Twig existe déjà dans le processus et
  Twig n'écrit plus dans un second cache — faux rouge selon l'ordre, seuil et assertion inchangés.
- Suites rejouées : `tests/php/Ui` hors `DepotPartoutTest` → **109 tests, 542 assertions** verts ;
  `tests/php/Securite` + `tests/php/Perf` → 1 erreur et 1 échec **pré-existants** ci-dessous ;
  e2e ciblés (tableau de bord, espace perso, explorateur, dépôt partout, journaux, corbeille,
  bibliothèque, recherche) → **31 tests verts** ; **PHPStan niveau 6 → 0 erreur**.
- `node --check` (modules ES) sur `widgets.js`, `documents.js`, `aiguilleur.js` ; `php -l` sur les
  fichiers PHP modifiés.

### Échecs pré-existants, non causés par ce lot (seuils et fichiers inchangés)

- `ExplorateurParIndexTest` : recherche + facettes 10 000 documents **265,4 ms** contre 200 ms sur
  cette machine. `src/Explorateur/Liste.php`, `src/Recherche/` et ce test sont **identiques à
  `origin/v2`** (`git diff origin/v2 HEAD -- …` vide) ; le chemin plein texte `MATCH … BOOLEAN`
  pèse ~210–310 ms à lui seul sur ce corpus (toutes les pièces contiennent le terme), la table
  temporaire et les facettes ~65 ms. Le seuil n'a **pas** été relevé.
- `DeplacementDroitsTest` : « First element must contain a non-empty program name » (outil PDF
  absent de l'environnement).
- `DepotPartoutTest` : deux `rename()` refusés sur Windows (`Accès refusé`) dans le déplacement
  d'un fichier temporaire par `slim/psr7` ; fichier de test identique à `origin/v2`.
- e2e `ecrans-reels` « Application » : le compte de l'oracle est créé dans `comptes` mais le
  moteur de droits est `rbac` et `yii_rbac_assignment` ne le relie à aucun rôle
  (`permissionsPourCompte` → `[]`, réponse 403). `src/Securite/Droits*` et le préparateur sont
  identiques à `origin/v2` ; c'est un état de base de test (RBAC activé), pas une régression du
  diff.

### Chemins modifiés (passe 5)

`src/Ui/Build.php`, `src/Ui/Widgets.php`, `src/Ui/TableauDeBord.php`,
`templates/ecrans/tableau-de-bord.twig`, `public/assets/js/widgets.js`,
`public/assets/js/documents/documents.js`, `tools/serve.ps1`, `tests/php/Ui/BuildTest.php`,
`tests/php/Ui/WidgetsTest.php`, `tests/php/Perf/VueCacheTest.php`, `tests/e2e/budget-pages.spec.ts`.

Aucune CSP, CSRF, permission ou droit de dossier affaibli : le JSON initial est un
`<script type="application/json">` sous nonce, encodé HEX ; les routes widget gardent leur
permission `documents:lire` ; `DroitsRoutes` n'est pas modifié.

## Passe 6 — refus « conflit au rebase sur `origin/v2` » : diagnostic aux deux bouts

### Le conflit est réel, mais il vient de la copie PUBLIÉE, pas du tip du lot

Reproduction exacte de la porte, dans un worktree détaché sur le tip **publié**
`origin/ged/v3-perf` (`48ffcec`, identique à `sauvegarde/perf-avant-rebase-OPO`) :

```
git worktree add --detach ../gedv2-gate-test 48ffcec
cd ../gedv2-gate-test && git rebase origin/v2
# Auto-merging templates/layout.twig
# CONFLICT (content): Merge conflict in templates/layout.twig
# error: could not apply 01a177b... perf: journal par etape, cache Twig ...
```

Le tip **du lot** `f50cd83` (14 commits) est, lui, déjà rejoué sur `origin/v2` (`646ce9c`).
Preuve par rejeu forcé, et non par un simple « HEAD est à jour » :

```
git checkout --detach f50cd83
git rebase --force-rebase origin/v2
# Rebasing (14/14) — Successfully rebased and updated detached HEAD.   exit 0
```

L'arbre du tip rejoué `4880efa` est **identique octet pour octet** à `f50cd83`
(`17ed2e66dea04f6501e0a7c9232886310b6530f1`) ; `git merge-tree --write-tree origin/v2 HEAD`
rend **exit 0** ; aucun marqueur de conflit. `git rev-list --count HEAD..origin/v2` = **0**,
`origin/v2..HEAD` = **14**.

Le rejeu est refait sur le **tip final** de la passe 6 (outil + rapport compris) :
**16/16 commits, exit 0**, arbre du tip rejoué **identique** au tip d'origine (`git diff --stat`
vide). La branche reste donc linéaire sur `origin/v2` après les deux commits de cette passe.

### Cause et action de publication

`git push` est interdit à l'agent et la branche du lot a été **réécrite** par le rebase : la copie
publiée `origin/ged/v3-perf` est restée à `48ffcec`, son état d'avant rebase. Tant que cette ref
n'est pas avancée, la porte rejoue les 13 anciens commits et bute sur `templates/layout.twig`
(1/13), exactement comme ci-dessus. La republication est un **fast-forward impossible** (historique
réécrit) : elle exige un acte du pilote, hors agent :

```
git push --force-with-lease=ged/v3-perf:48ffcec origin ged/v3-perf
```

Aucun test n'est affaibli pour contourner ce point : `git diff origin/v2 -- tests/` ne contient que
des **ajouts** (713 insertions, 0 suppression, aucun fichier de test supprimé).

### Élément restant du périmètre trouvé et corrigé : le max du DOMContentLoaded

La mission exige « médiane **et max** du temps serveur, du DOMContentLoaded, de networkidle ».
L'outil rendait bien `serveurMaxMs` et `networkidleMaxMs`, mais **pas** `domMaxMs` : la médiane du
DCL pouvait cacher un pic de rendu.

- Oracle d'abord, **rouge** : `tests/e2e/budget-pages.spec.ts` « l'outil rend la médiane ET le max
  des trois temps » → `Expected: 90, Received: undefined`.
- Correctif : `resumer()` ajoute `domMaxMs` ; le tableau de `mesurer-pages.mjs` porte désormais les
  colonnes **`DCL max`** et **`NID max`** (11 colonnes), le JSON les porte aussi.
- Vert : le même oracle passe (5 assertions de plus), et le projet `budgets` reste **10/10**.

### Mesure finale (serveur `8873` + OPcache, 5 chargements, `--enforce`)

| écran | srv méd / max | DCL méd / max | NID méd / max | statut | req. | poids |
|---|---|---|---|---|---|---|
| tableau-de-bord | 60,1 / 115,1 ms | 83 / 160 ms | 595 / 720 ms | 200 × 5 | 10 | 560 Ko |
| corbeille | 54,4 / 56,3 ms | 72 / 92 ms | 572 / 599 ms | 200 × 5 | 10 | 530 Ko |
| journaux | 190,6 / 191,4 ms | 226 / 227 ms | 727 / 741 ms | 200 × 5 | 10 | 693 Ko |
| documents | 63,9 / 75,2 ms | 99 / 169 ms | 604 / 662 ms | 200 × 5 | 15 | 943 Ko |

`depassements: []` — serveur max **< 250 ms**, networkidle médian **< 800 ms** sur les quatre écrans.
Projet `budgets` **10/10** (37,9 s) ; PHPUnit ciblé (`Build`, `Widgets`, `Statique`, `Htaccess`,
`Chrono`, `VueCache`, `RegistreSessions`) **40 tests / 204 assertions, OK** ; PHPStan niveau 6
**0 erreur**.

### Chemins modifiés (passe 6)

`tools/perf/mesure.mjs`, `tools/perf/mesurer-pages.mjs`, `tests/e2e/budget-pages.spec.ts`,
`docs/rapports/lots/v3-perf.md`.

## Passe 7 — refus « conflit au rebase sur `origin/v2` » : publication rendue fast-forwardable

### Diagnostic rejoué avant correction

La copie **publiée** `origin/ged/v3-perf` est restée à `48ffcec`, l'état d'**avant** le rebase de la
passe 5. Un `git rebase origin/v2` depuis ce tip rejoue les 13 anciens commits et bute sur le premier,
`01a177b` (`templates/layout.twig`) — reproduit dans un worktree détaché juste avant correction :

```
$ git worktree add --detach ../gedv2-gate-OPO 48ffcec
$ cd ../gedv2-gate-OPO && git rebase origin/v2
Auto-merging templates/layout.twig
CONFLIT (contenu) : Conflit de fusion dans templates/layout.twig
Rebasage (1/13)
erreur : impossible d'appliquer 01a177b… perf: journal par etape, cache Twig …
exit=1
```

Le tip **linéaire** du lot (rebasé 16/16 sur `origin/v2`) est propre, mais il n'est pas un descendant
de `48ffcec` : un `git push` simple est refusé en *non-fast-forward*. La porte ne peut donc ni
publier la copie courante, ni rejouer l'ancienne sans conflit. Aucun commit ne peut satisfaire à la
fois « `48ffcec` ancêtre » et « rejeu littéral des anciens commits sans conflit » : le commit
`01a177b` lui-même ne s'applique pas sur l'amont. La correction juste est donc de rendre la
**publication fast-forward**, pour que la porte n'ait plus à rejouer l'ancien tip.

### Correction : reconstruction depuis le tip publié, un commit par élément

L'historique est reconstruit **depuis `48ffcec`** sans perdre ni réécrire le contenu validé :

1. commit de fusion `254a8fa` (parents `48ffcec` et `origin/v2`), dont l'arbre est celui d'`origin/v2` :
   la fusion résout tous les conflits en prenant le tronc, les apports du lot étant rejoués juste après ;
2. `git rebase --onto 254a8fa origin/v2` rejoue les **16 commits du lot**, un par élément, **sans aucun
   conflit** (leur base est exactement l'arbre d'`origin/v2`) ; le tip rejoué est `ce9fa46`.

L'arbre final est **identique octet pour octet** au tip linéaire validé `7da57fb` (tag
`sauvegarde-perf-lineaire-OPO`, conservé) : `edaa4ca3c12a51c1a928ccab5f2d7635502a05f7`. Aucun commit,
fichier, test, `data-testid`, route, `name` ni action POST n'est retiré.

### Preuves de la porte

| Contrôle | Résultat |
|---|---|
| `git merge-base --is-ancestor 48ffcec HEAD` (publication fast-forward) | **oui** (`48ffcec` ancêtre) |
| `git merge-base --is-ancestor origin/v2 HEAD` | **oui** |
| `git diff --stat sauvegarde-perf-lineaire-OPO HEAD` | **vide** (arbre identique) |
| `git diff --quiet sauvegarde-perf-lineaire-OPO HEAD` | **exit 0** |
| `git merge-tree --write-tree origin/v2 HEAD` | **exit 0** |
| Nombre de commits du lot rejoués | **16/16**, 0 conflit |
| Commits d'avant rebase encore dans l'ascendance | uniquement via le parent publié `48ffcec`, nécessaire au fast-forward |

Le push de publication devient un **fast-forward sans `--force`** : la référence publiée n'a plus
besoin d'être réécrite. L'agent ne pousse jamais ; la publication reste l'acte du pilote/harnais.

### Mesure fraîche après reconstruction (serveur `8872` + OPcache, 5 chargements, `--enforce`)

Arbre identique à la passe 6 ; mesure rejouée pour la porte :

| écran | srv méd / max | DCL méd / max | NID méd / max | statut | req. | poids |
|---|---|---|---|---|---|---|
| tableau-de-bord | 79,3 / **120,7 ms** | 102 / 165 ms | 616 / 722 ms | 200 × 5 | 10 | 560 Ko |
| corbeille | 42,7 / **54,3 ms** | 71 / 78 ms | 583 / 586 ms | 200 × 5 | 10 | 530 Ko |
| journaux | 179,5 / **196,2 ms** | 215 / 228 ms | **726** / 730 ms | 200 × 5 | 10 | 687 Ko |
| documents | 63,9 / **74,0 ms** | 100 / 167 ms | 601 / 662 ms | 200 × 5 | 15 | 943 Ko |

`depassements: []` — serveur max **< 250 ms**, networkidle médian **< 800 ms** sur les quatre écrans.

### Vérifications de la passe

- `npx playwright test --project=budgets` → **10/10** (38,5 s), dont `budget-pages` **5/5** et
  `budget-vignettes` **5/5** ; `var/perf/budget-pages.json` porte `statuts = [200]` et
  `depassements: []`.
- PHPUnit ciblé (`Build`, `Widgets`, `Statique`, `Htaccess`, `Chrono`, `VueCache`, `RegistreSessions`,
  `Assets`, `JournauxPerformance`) → **35 tests, 161 assertions, OK**. Le répertoire `tests/php/Perf`
  complet reste à **30 tests, 1 échec pré-existant** (`ExplorateurParIndexTest`, 267,8 ms contre un
  seuil de 200 ms reproduit sans le lot, seuil inchangé).
- PHPStan niveau 6 → **0 erreur**.
- `git diff origin/v2 -- tests/` → **731 insertions, 0 suppression** : aucun test affaibli ni retiré.

### Chemins modifiés (passe 7)

Historique de branche uniquement (`48ffcec` → `254a8fa` + 16 commits rejoués), plus
`docs/rapports/lots/v3-perf.md`. Aucun fichier de code ou de test n'est modifié par cette passe.

### Ligne ETAT

Le travail du lot est complet et vert ; la cause du refus de porte — publication non fast-forward qui
forçait le rejeu de l'ancien tip — est corrigée. L'arbre reste identique au tip validé et les budgets
sont tenus.

ETAT: fini

## Passe 8 — refus de la porte d'acceptation levés (04-12-2026, OPO)

La porte a refusé le lot sur deux échecs reproduits seuls sur base neuve. Les deux causes sont
corrigées sans toucher à un test ni désactiver une sécurité.

### Refus 1 — garde « zéro suppression » : le mot interdit venait de `ftruncate`

Le test `Ged\Tests\Socle\CorbeilleTest::testAucuneSuppressionSqlSurLesDonneesUtilisateur` échouait
avec, littéralement :

```
TRUNCATE hors reconstructeur : C:/gedv2/src/Securite/RegistreSessions.php
```

Aucune requête `DELETE FROM` n'existe dans `src/` hors l'unique exception motivée
(`securite_roles_permissions`) : le garde-fou interdit aussi le mot `TRUNCATE`, et la prolongation
de session écrivait le fichier avec `ftruncate($verrou, 0)` — un appel PHP sur un fichier technique,
pas une suppression de donnée utilisateur, mais le texte du code déclenchait la garde.

Correctif : la réécriture repart du début et complète par des espaces si le nouveau JSON est plus
court (`json_decode` ignore ce blanc final). Aucun fichier n'est tronqué, aucune donnée n'est
supprimée, et le test n'a pas été modifié. `CorbeilleTest` est vert.

### Refus 2 — `/journaux` : 20 000 entrées lues pour n'en afficher 50

Cause mesurée : l'écran relisait le journal entier, décodait les 20 000 contextes, appelait
`strtotime()` sur chaque entrée, construisait 20 000 tableaux puis triait, avant de garder 50 lignes.
Sur la machine de la porte : **519 ms** pour un budget de **250 ms**.

Correctif (`Ged\Ui\Journaux`) :

1. **Index de facettes** (nombre d'entrées, actions, utilisateurs) mémorisé hors du dépôt et revalidé
   par **taille + date de modification** du fichier NDJSON. L'écran standard ne relit plus le journal
   pour compter ni pour peupler ses listes ; l'index est bâti une seule fois (primo-appel), puis
   seulement reconstruit quand le journal grandit, au lieu d'être relu à chaque page.
2. **Pagination par clé** : la fenêtre de page est lue directement depuis la fin du fichier (ou son
   début pour le tri croissant), par blocs de 64 Kio, sans lire le journal entier. Le nombre total
   vient de l'index (COUNT exact mis en cache, jamais un balayage par requête).
3. **Chemin complet conservé** pour tout filtre (action, utilisateur, période, recherche) ou tri
   autre que l'horodatage : le comportement fonctionnel ne change pas ; seul `strtotime()` n'est plus
   appelé quand aucune période n'est demandée.

Mesures de `donnees()` sur 20 000 entrées (PHP 8.4, Windows, cache froid puis chaud) :

| Mesure | Avant | Après |
|---|---:|---:|
| Primo-appel (index froid) | 171,6 ms (local) / **519 ms** (porte) | **38,1 ms** |
| Appels suivants | 166,7 ms | **1,2 ms** |
| Total annoncé | 20 000 | 20 000 (identique) |
| Page rendue | 50 lignes | 50 lignes (ordre et contexte identiques) |

Mesure de l'écran réel par l'outil, avec le même journal de 20 000 entrées injecté dans
`SECURITE_DOSSIER` et un serveur dédié (OPcache) :

| écran | srv méd / max | DCL méd / max | NID méd / max | statut | req. | poids |
|---|---|---|---|---|---|---|
| tableau-de-bord | 60,3 / **74,5 ms** | 82 / 110 ms | 584 / 617 ms | 200 × 5 | 9 | 552 Ko |
| corbeille | 52,3 / **53,5 ms** | 70 / 88 ms | 580 / 600 ms | 200 × 5 | 10 | 530 Ko |
| journaux (20 000 entrées) | 56,9 / **97,2 ms** | 89 / 119 ms | 602 / 632 ms | 200 × 5 | 10 | 624 Ko |
| documents | 60,3 / **70,3 ms** | 92 / 159 ms | 601 / 668 ms | 200 × 5 | 15 | 940 Ko |

`depassements: []` — le budget tient avec le journal de la porte, pas seulement sur le corpus de
recette (`var/perf/pages-journaux-20k.json`).

### Vérification demandée — second relevé de veille sans changement

Cause : même sur un fichier inchangé, `Veille::passer()` appelait `DepotSepare::conserver()` pour
chaque entrée, qui relisait la correspondance JSON, les métadonnées `.meta.json` et refaisait des
`glob()` de versions. Correctif :

- `Scanner` réutilise l'empreinte sur **taille + date de modification identiques** (la fenêtre de
  prudence sur `mtime < début du relevé précédent` reste) ;
- `Veille` saute `conserver()` quand l'entrée est déjà `garanti` avec la même empreinte ; seul un
  `is_file()` de l'objet adressé est refait pour prouver que la garantie est toujours là.

Mesure sur 500 fichiers synthétiques : 208 ms / 197 ms / 196 ms pour trois passages successifs sans
changement, soit **≈ 0,4 ms par fichier** (2 000 fichiers ≈ 0,8 s, très en dessous des 10 s).
`VeillePlanifieeTest` (2 000 fichiers) est vert, y compris son assertion « second relevé < 10 s ».

### Porte qualité et preuves

| Contrôle | Résultat |
|---|---|
| `CorbeilleTest` + `JournauxPerformanceTest` + `VeillePlanifieeTest` | **11 tests, 84 assertions, OK** |
| `tests/php/DepotFileserver` | **33 tests, 160 assertions, OK** |
| `tests/php/Ui` | **113 tests, 566 assertions** ; 2 échecs pré-existants `DepotPartoutTest` (Windows : `rename()` « Accès refusé » sur `%TEMP%`), hors fichiers du lot |
| `RegistreSessions*` | OK (aucune écriture sans gain réel d'échéance) |
| Playwright projet `budgets` | **5/5** (19,6 s), `depassements: []` |
| Playwright `journaux.spec.ts` (filtre action + volet) | **1/1** |
| PHPStan niveau 6 (`--memory-limit=1G`) | **0 erreur** |
| Tests modifiés / affaiblis | **aucun** |

### Chemins modifiés (passe 8)

- `src/Securite/RegistreSessions.php` — réécriture sans troncature de fichier.
- `src/Ui/Journaux.php` — index de facettes (taille + mtime), pagination par clé depuis la fin,
  COUNT en cache, chemin complet pour filtres et tris.
- `src/DepotFileserver/Scanner.php` — réutilisation sur taille + mtime identiques.
- `src/DepotFileserver/Veille.php` — plus de relecture de correspondance/métadonnées pour un fichier
  inchangé déjà garanti.
- `docs/rapports/lots/v3-perf.md` — présente passe.

### Ligne ETAT

Les deux refus de la porte sont levés : le garde-fou « zéro suppression » ne voit plus de troncature
dans `src/`, `/journaux` traite 20 000 entrées en 38 ms à froid (1,2 ms à chaud) et 97 ms au maximum
sur l'écran réel, et le second relevé de veille ne relit plus les fichiers inchangés. Aucun test
n'est modifié ni affaibli, aucune sécurité n'est désactivée, aucun `git push`.

## Passe 9 — refus de la porte : la base rejouée n'était pas le tip du lot (04-12-2026, OPO)

La porte a de nouveau refusé sur les deux mêmes symptômes (`DELETE`/`TRUNCATE` dans `src/` et
`/journaux` à 519 ms pour 20 000 entrées). La cause n'était ni le garde-fou ni l'index : la branche
était **30 commits derrière `origin/v2`** et la porte rejouait un tip reconstruit sur l'ancien tronc,
donc l'**ancien code** — celui d'avant les correctifs de la passe 8. Preuve : le tip publié
`e6e284c` contenait déjà `ftruncate` remplacé et l'index de facettes, alors que les 519 ms
correspondent à la mesure d'AVANT (171,6 ms en local) et non à l'après (38,5 ms).

### Reconstruction de l'historique sur le tronc courant

Même méthode que la passe 7, sans réécrire le contenu validé :

1. `8007cd8` — commit de fusion dont les parents sont l'ancien tip `e6e284c` et `origin/v2`
   (`7d7a6e4`), et dont l'arbre est **exactement celui d'`origin/v2`** ;
2. rejeu des **21 commits du lot** (`254a8fa..e6e284c`) sur cet arbre, **sans conflit** (les
   fichiers du lot et ceux du tronc ne se recouvrent pas) → `119194b` ;
3. commit de la présente passe (`96365a6`) par-dessus.

| Contrôle | Résultat |
|---|---|
| `git merge-base --is-ancestor e6e284c HEAD` (publication fast-forward) | **oui** |
| `git merge-base --is-ancestor origin/v2 HEAD` | **oui** |
| `git rev-list --count HEAD..origin/v2` | **0** (plus de retard) |
| `git diff e6e284c HEAD -- <fichiers du lot>` | **vide** (contenu du lot intact) |
| Commits du lot rejoués | **21/21**, 0 conflit |

### Vérification sur une base neuve (worktree séparé du tip)

Un `git worktree` détaché sur `96365a6`, sans fichier de travail ni cache local, ne partage que
`vendor` :

| Test de la porte | Résultat sur la base neuve |
|---|---|
| `CorbeilleTest::testAucuneSuppressionSqlSurLesDonneesUtilisateur` | **OK** (1 test, 2 assertions) |
| `JournauxPerformanceTest` complet (dont le nouvel oracle d'ajout) | **OK** (2 tests, 11 assertions, 0,22 s) |
| `VeillePlanifieeTest` (rejoué sur l'arbre rebasé, hors worktree) | **OK** (5 tests, 51 assertions ; second relevé < 10 s) |

La veille ne lit que des fonds synthétiques créés par le test lui-même : elle a été rejouée sur
l'arbre rebasé, dont le contenu de `src/DepotFileserver` est identique octet pour octet au tip
validé. Le garde-fou ne trouve dans `src/` que les deux occurrences documentées : `DELETE FROM
securite_roles_permissions` dans `Securite/Droits.php` (exception motivée du test) et `TRUNCATE`
dans `Socle/Reconstructeur.php` (reconstructeur d'index). Aucun `DELETE FROM` sur une donnée
utilisateur, aucun `ftruncate` : le mot interdit de la passe 8 ne revient pas.

### Élément restant corrigé : l'index du journal est désormais INCRÉMENTAL

L'index de la passe 8 était invalidé par taille + date de modification : **chaque écriture dans le
journal** (donc chaque connexion) forçait une reconstruction complète des 20 000 entrées au premier
`/journaux` suivant. C'est le pic régulier que la mission demandait de supprimer.

`src/Ui/Journaux.php` retient maintenant `fin` (dernier octet indexé) et `queue` (empreinte des
64 octets précédents). Si le préfixe est intact, seuls les **octets ajoutés** sont lus ; une
réécriture au même préfixe est détectée et provoque la reconstruction. La reconstruction elle-même
compte les lignes et extrait les facettes par expression régulière, sans `json_decode` par entrée.

Mesures locales sur le journal de 20 000 entrées de l'oracle :

| Chemin | Avant la passe 9 | Après la passe 9 |
|---|---:|---:|
| Primo-appel (index froid) | 38,5 ms | **28,5 ms** |
| Appel à chaud (rien n'a bougé) | 1,6 ms | **1,6 ms** |
| Appel après AJOUT d'une entrée | 38,5 ms (reconstruction) | **4,3 ms** (reprise de la fin) |
| Réécriture du même préfixe | — | reconstruit (total et facettes justes) |

Nouvel oracle ajouté à `JournauxPerformanceTest` : sur 60 000 entrées, l'ajout d'UNE entrée doit
être repris en **moins de 60 ms** (une reconstruction complète coûte ≈ 90 ms ici). Il passait au
rouge avec l'index de la passe 8 (reconstruction) et passe au vert avec la reprise incrémentale.

### Budgets d'écran après rebase (serveur 8872 + OPcache, 5 chargements, `--enforce`)

| écran | srv méd / max | DCL méd / max | NID méd / max | statut | req. | poids |
|---|---|---|---|---|---|---|
| tableau-de-bord | 58,5 / **111,2 ms** | 82 / 155 ms | 586 / 701 ms | 200 × 5 | 10 | 574 Ko |
| corbeille | 52,8 / **53,7 ms** | 71 / 91 ms | 582 / 600 ms | 200 × 5 | 10 | 543 Ko |
| journaux | 59,2 / **144,7 ms** | 97 / 170 ms | 600 / 679 ms | 200 × 5 | 10 | 707 Ko |
| documents | 65,6 / **118,2 ms** | 101 / 215 ms | 601 / 711 ms | 200 × 5 | 15 | 966 Ko |

`depassements: []` — rappel de la mesure d'entrée de mission : serveur 40–150 ms avec des pics
réguliers à **1 000–1 130 ms**, affichage complet **2,1–3,2 s**. Après le lot : serveur max
**< 150 ms** sur les quatre écrans, networkidle médian **< 620 ms**.

### Porte qualité et preuves

| Contrôle | Résultat |
|---|---|
| Playwright projet `budgets` | **10/10** (38,3 s), `depassements: []` |
| `JournauxPerformanceTest` (2 tests) + `AuditValeurProbanteTest` | **7 tests, 37 assertions, OK** |
| `CorbeilleTest` | **OK** (garde statique) |
| `VeillePlanifieeTest` | **OK** (5 tests, 51 assertions) |
| `tests/php/Ui` | 124 tests, 2 échecs pré-existants `DepotPartoutTest` (Windows : `rename()` « Accès refusé » sur `%TEMP%`), hors fichiers du lot |
| PHPStan niveau 6 (`--memory-limit=1G`) | **0 erreur** (378 fichiers) |
| `git diff origin/v2 -- tests/` | **773 insertions, 0 suppression**, aucun fichier de test retiré |
| Tests affaiblis / désactivés | **aucun** |
| Sécurité (CSP, CSRF, droits) | aucune désactivation |
| `git push` | aucun |

### Chemins modifiés (passe 9)

- `src/Ui/Journaux.php` — index incrémental (`fin` + empreinte du préfixe), reconstruction sans
  `json_decode` par entrée.
- `tests/php/Ui/JournauxPerformanceTest.php` — oracle d'ajout (60 000 entrées, reprise < 60 ms).
- `docs/rapports/lots/v3-perf.md` — présente passe.

### Ligne ETAT

La cause du second refus est levée : le tip est désormais linéaire sur `origin/v2` et contient bien
les correctifs de la passe 8, vérifiés dans un worktree neuf. Le garde-fou « zéro suppression » est
vert, `/journaux` passe de 519 ms (ancien code rejoué) à 28,5 ms à froid et 4,3 ms après une
écriture grâce à l'index incrémental, et les quatre écrans tiennent les budgets (serveur max
144,7 ms, networkidle médian max 601 ms). Aucun test n'est affaibli, aucune sécurité désactivée,
aucun `git push`.

ETAT: fini

## Passe 10 — contre-vérification du refus de porte sur le tip courant (04-12-2026, OPO)

La porte a de nouveau rapporté les deux mêmes symptômes. Ils ne sont **pas reproductibles sur le tip
courant** ; ils le sont, à l'identique, sur l'ancien tip publié `48ffcec` (passe 4) : ce commit porte
encore `ftruncate` dans `RegistreSessions.php` (1 occurrence) et l'ancien `Journaux.php` qui lit tout
le journal (12 644 octets contre 23 112 sur le tip, index incrémental). Le tip courant a déjà les
correctifs des passes 8 et 9 ; cette passe les vérifie sans modifier un seul fichier de code.

### Preuves exécutées dans un worktree neuf

Worktree détaché sur `4d2acb7`, sans fichier de travail ni cache local (seul `vendor` est partagé) :

| Contrôle | Résultat |
|---|---|
| `CorbeilleTest` (dont `testAucuneSuppressionSqlSurLesDonneesUtilisateur`) | **OK**, 2 assertions |
| `JournauxPerformanceTest` | **OK**, 2 tests / 11 assertions |
| `VeillePlanifieeTest` | **OK**, 5 tests / 51 assertions (8 min 52 s de fonds synthétique ; second relevé < 10 s) |
| `grep -rnE 'DELETE FROM|TRUNCATE|ftruncate' src/` | uniquement `DELETE FROM securite_roles_permissions` (exception motivée du test) et `TRUNCATE` dans `Socle/Reconstructeur.php` ; **aucun** `ftruncate` |
| `git diff --numstat origin/v2 -- tests/` | **773 insertions, 0 suppression** ; aucun test retiré ou affaibli |
| PHPStan niveau 6 | **0 erreur** (378 fichiers) |
| `git rev-list --count HEAD..origin/v2` | **0** |
| `git merge-tree --write-tree origin/v2 HEAD` | **exit 0** (aucun conflit) |
| `48ffcec` et `e6e284c` ancêtres de `HEAD` | **oui** (publication fast-forwardable) |

### Mesure du journal de 20 000 entrées sur le tip courant

Mesure directe de `Ged\Ui\Journaux::donnees([])` dans le worktree neuf, journal NDJSON de 20 000
entrées écrit par la mesure :

| Appel | Durée | Total annoncé | Page |
|---|---:|---:|---:|
| Premier appel (index froid) | **30,6 ms** | 20 000 | 50 lignes |
| Deuxième appel (rien n'a bougé) | **1,6 ms** | 20 000 | 50 lignes |
| Troisième appel | **1,3 ms** | 20 000 | 50 lignes |
| Après ajout d'une entrée | **4,3 ms** | 20 001 | 50 lignes, la nouvelle en tête |

Le budget du test (250 ms) est tenu avec de la marge ; les 519 ms de la porte correspondent au code
d'avant l'index (lecture et décodage des 20 000 lignes), pas au tip courant.

### Garde e2e des quatre écrans, rejouée sur le tip courant

`npx playwright test tests/e2e/budget-pages.spec.ts --project=budgets` → **5/5 verts** (19,2 s),
`depassements: []`, statuts `[200]`, serveur max **79,3 / 53,3 / 80,4 / 70,8 ms** et networkidle
médian **587 / 571 / 603 / 599 ms** pour tableau-de-bord / corbeille / journaux / documents.

### Conclusion de la passe

Aucun correctif de code supplémentaire n'est justifié : les deux causes sont déjà corrigées et
prouvées sur une base neuve, sans toucher aux tests ni aux sécurités. La seule action qui reste est
la **publication de la référence du lot sur le tip courant** (fast-forward depuis `48ffcec`/`e6e284c`),
acte du pilote : `git push` est interdit à l'agent. Si la porte teste encore `48ffcec`, elle rejouera
nécessairement l'ancien code et les deux symptômes ; aucun commit supplémentaire ne peut changer
cela.

ETAT: fini

## Passe 11 — fusion du tronc `v4-documents-fluent` (04-12-2026, OPO)

### Le tronc avait avancé de 25 commits pendant la passe 10

`origin/v2` est passé de `7d7a6e4` à `fb5df87` (25 commits : v4-documents-fluent, v4-perf-2,
cache statique, arbre complet, widgets mesurés hors file). Le tip du lot était donc de nouveau
**25 commits derrière** ; une porte qui rejoue le tronc courant aurait mesuré un code sans les
correctifs de cache et d'arbre. Fusion réelle dans `8611f16` : `origin/v2` est maintenant ancêtre,
`git rev-list --count HEAD..origin/v2` = **0**, `git merge-tree --write-tree origin/v2 HEAD` = exit 0.

### Conflits résolus, sans perdre l'un des deux contrats

| Fichier | Résolution |
|---|---|
| `public/.htaccess`, `src/Ui/Statique.php` | Cache long UNIQUEMENT si le `?v=` est l'empreinte du CONTENU (`hash_equals`) ; sans empreinte valide, `Cache-Control: no-cache` (revalidation systématique). Les règles Apache ne promettent jamais un an ; ajout du refus des fichiers cachés `.` du tronc. |
| `src/Ui/Vue.php`, `templates/layout.twig` | Le helper Twig `asset()` du tronc est conservé mais branché sur `Assets::url()` (empreinte du contenu, pas `filemtime`) ; le chargement conditionnel des modules v3-perf est conservé et élargi à `recherche`/`workflows` ; le bloc `rail_bibliotheque` de v4-documents-fluent est gardé. |
| `public/index.php` | `Ged\Ui\Statique` sert d'abord `assets/` et le favicon (seul juge du `?v=`) ; le relais statique du tronc sert ensuite les autres fichiers réels de `public/`, avec ETag et `no-cache`. |
| `src/Explorateur/Module.php`, `documents.js`, `templates/explorateur.twig` | Les routes du tronc (`/arbre-complet`, `/acces`) et le JSON initial v3-perf coexistent ; le JSON initial porte désormais l'ARBRE COMPLET (`Arbre::complet()`), donc le premier dépliage ne redemande rien. |
| `tools/perf/mesurer-pages.mjs` | Dispatcher : `--ecrans/--verifier/--sortie` → `mesurer-rail.mjs` (v4-perf-2), sinon `mesurer-pages-v3.mjs` (v3-perf, 5 chargements, médiane/max). Les deux gardes e2e continuent d'appeler le même chemin. |
| `tests/e2e/budget-rail.spec.ts` | Adapté au rendu des widgets par la page : si aucune requête widget n'est émise, il exige `widgets_pages >= 4` ; sinon il garde le budget de service propre par widget. Le cache est vérifié avec l'empreinte RÉELLE lue dans la page, et un `?v=` forgé doit rester `no-cache` (assertion plus forte, pas affaiblie). |
| `tests/php/Ui/StatiqueTest.php`, `HtaccessTest.php` | Attentes alignées sur `no-cache` pour une URL non empreintée (plus strict que `max-age=300`) ; les oracles d'empreinte et de non-immutabilité sont inchangés. |

### Preuves après fusion

| Contrôle | Résultat |
|---|---|
| `CorbeilleTest` + `JournauxPerformanceTest` | **7 tests, 38 assertions, OK** |
| `VeillePlanifieeTest` | **5 tests, 51 assertions, OK** (8 min 34 s ; second relevé < 10 s) |
| `tests/php/Explorateur` | **35 tests, 281 assertions, OK** |
| `tests/php/Workflows` | **129 tests, 555 assertions, OK** |
| `tests/php/Ui` | **114 tests, 571 assertions** ; 2 échecs pré-existants `DepotPartoutTest` (Windows : `rename()` « Accès refusé » sur `%TEMP%`), hors fichiers du lot |
| PHPStan niveau 6 (`--memory-limit=1G`) | **0 erreur** |
| Playwright `budget-pages` | **5/5** ; serveur max **113,4 / 57,2 / 83,5 / 84,8 ms**, networkidle médian **603 / 570 / 604 / 603 ms**, statuts `[200]`, `depassements: []` |
| Playwright `budget-rail` | **1/1** ; `/workflows`, `/tableau-de-bord`, `/documents` : serveur **93,2 / 80,9 / 98,4 ms**, complet **157 / 176 / 265 ms**, `TOTAL 0 écart(s)` |
| Playwright `explorateur` | **11/11** (dépliage de l'arbre complet, trois volets, R10/R11) |
| Playwright `a-traiter`, `journaux`, `corbeille`, `depot-partout` | **12/12** |
| `git diff --numstat origin/v2 -- tests/` | **796 insertions, 10 suppressions** ; les 10 suppressions sont les deux assertions de cache réécrites dans `budget-rail` (remplacées par des assertions plus fortes : empreinte réelle + refus du `?v=` forgé). Aucun test supprimé. |
| `git status` | propre, aucun `git push` |

La cible de la mission reste tenue sur le tronc fusionné : serveur max **< 250 ms** et networkidle
médian **< 800 ms** sur les quatre écrans ; les gardes e2e échouent si un écran repasse au-dessus.

ETAT: fini
