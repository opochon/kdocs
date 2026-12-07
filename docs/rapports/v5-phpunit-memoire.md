# LOT v5-phpunit-memoire — la suite PHPUnit complète va au bout à 128 Mo

Correcteur : DeepCode (OPO) · Date : 07.12.2026 · Branche : `ged/v5-phpunit-memoire`
Mission : la mesure de parité de nuit s'arrêtait sur `Fatal error: Allowed memory size of
134217728 bytes exhausted … AdaptateurKDrive.php line 180` ; sans JUnit, les juges tombaient à
3,46 % (Paperless) et 0 % (M-Files).

## 1. Diagnostic — la ligne 180 est la dernière allocation, pas la cause

Les journaux cités par la mission (`C:\ged-local\run\parite-0512\…`) n'existent pas sur ce poste.
L'échec a donc été reproduit localement, à la limite par défaut (128 Mo), puis instrumenté : une
amorce de mesure hors dépôt (`var/mesure-memoire.php`) enregistre, après chaque test,
`memory_get_usage(true)` (arène de l'allocateur), `memory_get_peak_usage(true)` et l'usage réel.

Mesures (traces conservées dans `var/memoire-tests-phase1.tsv` et `var/memoire-tests.tsv`) :

| Observation | Valeur mesurée |
|---|---|
| Arène après `EcransTest` (démarrage Slim/Twig/Yii), puis stable | **77 594 624 octets (77,6 Mo)** |
| Usage réel au même moment | ~58 Mo |
| `Instantanes\FusionTest::testLeJournalVolumineuxEstLuParLaFinEtBorne` : arène avant → après | **56 623 104 → 85 983 232 (+29 360 128)** |
| Usage réel après ce test | 49 Mo (l'arène garde les blocs libérés) |
| Reproduction à 96 Mo (mêmes tests) | `Fatal … exhausted (tried to allocate 18 260 064 bytes) in tests/php/Perf/ATraiterBorneTest.php:90` |
| Au moment de ce fatal | arène 94 371 840 · usage réel 55 340 960 |

Conclusion : **`AdaptateurKDrive` n'alloue pas « autant »**. Sur les ~2 000 tests exécutés dans un
seul processus, l'allocateur de PHP conserve les blocs libérés ; l'arène atteint ~107 Mo après
`EcransTest` et le journal de 5 000 entrées. La première allocation un peu grosse qui suit échoue
et PHP désigne sa ligne : dans la mesure de nuit, la base libmagic chargée par
`mime_content_type` (6 Mo d'un coup, mesuré 8 388 608 octets de pic) à `AdaptateurKDrive.php:180`.
À 96 Mo, la même mécanique désigne `ATraiterBorneTest.php:90` (`file_get_contents` d'un journal de
18 Mo) avec 55 Mo réellement utilisés : la preuve que la ligne citée n'est pas la cause.

Trois causes réelles ont été corrigées, sans jamais relever `memory_limit`.

## 2. Corrections

### 2.1 kDrive : plus de libmagic à l'envoi (secteur Sources distantes)
- `AdaptateurKDrive::publier()` déduit le type MIME de l'extension (`TYPES_MIME`, 30 extensions
  usuelles, repli `application/octet-stream`) au lieu d'appeler `mime_content_type`. Aucune lecture
  du fichier, aucun chargement de la base libmagic.
- La réponse d'envoi est décodée **une seule fois** (elle était décodée trois fois).
- Le corps multipart reste écrit dans un temporaire par `stream_copy_to_stream` (aucune copie en
  mémoire) : ce point était déjà correct et le reste.
- **Repair trouvé en relisant le diff** : les littéraux multipart du fichier d'origine contenaient
  un CR de trop (`"\r\r\n"` écrits comme octets CR CR LF). L'envoi produisait donc des
  séparateurs `CR CR LF`. Le lot les remet à `"\r\n"` (CRLF exact) et le vérifie désormais
  sur le corps réel.
- Oracles : `tests/php/SourcesDistantes/EnvoiKDriveMemoireTest.php`.
  (a) gros fichier de 16 Mo : pic avant correctif **+8 388 608 octets** (libmagic), < 4 Mo après ;
  (b) corps multipart capturé pendant l'envoi : `--frontière\r\n`, en-têtes, `\r\n\r\n`, contenu,
  `\r\n--frontière--\r\n`, aucun `\r\r` (rouge sur l'ancien CR CR LF).

### 2.2 Fusion : journal borné en octets, une seule copie (secteur Instantanés)
- `dernieresLignes()` borne désormais la lecture par la fin en **octets (4 Mo)** en plus du nombre
  de lignes : une seule ligne géante ne peut plus faire lire tout le NDJSON en mémoire.
- `journalApplications()` libère chaque ligne brute dès qu'elle est décodée.
- `Fusion::retenus()` fait une seule passe (journal + disque + regroupement + filtres) et rend une
  liste non décorée ; `decorer()` ne pose `details`/`regroupes`/`libelle` que sur la page rendue.
  `resume()` réutilise la même collecte sans décoration.
- Effet mesuré sur le même test : arène retenue après coup **+6 291 456 octets au lieu de
  +29 360 128** (÷ 4,7) ; pic transitoire 81,8 Mo au lieu de 86 Mo.
- Oracle ajouté : `FusionTest::testUnJournalDontLaDerniereLigneDepasseLaBorneNEstJamaisChargeEntier`
  (journal de 20 Mo sur une seule ligne : aucun faux événement, arène < 12 Mo). Rouge avant, vert après.
- Aucun test affaibli : les 56 tests d'Instantanes restent verts (2 ignorés, PDF/A et btrfs).

### 2.3 Amorce PHPUnit : rendre l'arène entre deux tests (transverse, bloc localisé)
- `tests/bootstrap.php` enregistre un abonné `Test\Finished` qui appelle `gc_mem_caches()` après
  chaque test. C'est la seule façon, sans toucher à `memory_limit`, qu'une suite de ~2 000 tests
  dans un processus ne conserve pas indéfiniment des blocs libérés.
- Aucun test n'est modifié, affaibli ou ignoré ; aucun comportement produit ne change. Le garde
  `defined('PHPUNIT_COMPOSER_INSTALL')` évite d'instancier la façade quand l'amorce est chargée hors
  PHPUnit (`tests/e2e/preparer-demo.php`).
- Effet : arène stabilisée autour de 60-63 Mo au lieu de 94 Mo+ ; plus aucun fatal.

## 3. Preuves

- `php vendor/bin/phpunit --log-junit var/phpunit.xml` (limite par défaut **128 Mo**, une seule
  exécution) : **2071 tests, 26 507 assertions, 7 ignorés, aucun fatal ; le rapport JUnit
  `var/phpunit.xml` est écrit en entier (durée 29 min 13 s)**. Restent 8 erreurs et 9 échecs,
  tous hors lot et reproduits SANS l'amorce du lot (rejoués avec `--bootstrap vendor/autoload.php`) :
  9 sur `Fiche\ExtractionConflitTest` (fixture DOCX absente du poste), 3 sur `Edition\ApiEditionTest`
  (même fixture), 1 `Parite\ApiDeuxActionsTest` et 2 `Ui\DepotPartoutTest`
  (`ZipArchive::close(): Renaming temporary file failed: Permission denied` / accès refusé Windows),
  1 `Ui\ApplicationSauvegardeTest`, 1 `Perf\ExplorateurParIndexTest` (seuil de temps sur ce poste).
  Le code de sortie PHPUnit reste donc non nul (`failOnWarning=true` compte aussi 7 avertissements),
  mais la suite **va au bout** et le JUnit est complet : c'est ce que la mesure de nuit exigeait.
- `tests/php/SourcesDistantes` : 38 tests / 197 assertions OK.
- `tests/php/Instantanes` : 56 tests / 249 assertions OK (2 ignorés : PDF/A, btrfs).
- `php tools/parite/juge.php` : **780 éléments, 699 couverts, 89,62 % strict, 94,84 % hors
  exclusions, 81 écarts, VERT** (contre 3,46 % avant, faute de JUnit).
- `php tools/parite/juge-mfiles.php` : **112 éléments, 77 couverts, 68,75 % strict, 81,05 % hors
  exclusions, 35 écarts, VERT** (contre 0 % avant).
- Limite de ce poste : le rapport Playwright (`var/e2e-latest.json`) n'a pas été rejoué ici, et neuf
  preuves PHPUnit échouent pour des causes d'environnement (fixture DOCX absente, `ZipArchive` sans
  droit de renommer un temporaire, seuil de temps). Les juges reclassent donc en « non-prouvé » les
  éléments qui s'appuient sur ces preuves d'écran/api : d'où 89,62 % (et non ~91 %) côté Paperless,
  alors que M-Files, qui cite surtout des preuves de modèle, rend 68,75 % (~69 %). Les fichiers
  générés `docs/parite/PARITE-*.md` sont réécrits par le juge et n'ont pas été commités : le harness
  les régénère sur la machine de mesure, Playwright compris.
- PHPStan niveau 6 (`--memory-limit=2G`) sur `AdaptateurKDrive.php` et `Fusion.php` : 0 erreur,
  baseline inchangée.

## 4. Porte qualité

- **TDD** : deux oracles rouges avant correctif (pic libmagic de 8 388 608 octets ; journal de 20 Mo
  chargé en entier), verts après. Les tests existants n'ont pas été modifiés, seulement complétés.
- **PHPStan** : `[OK] No errors` sur tout `src` (niveau 6, `phpstan-baseline.neon` vide), et sur
  les fichiers du lot en particulier.
- **Revue php-reviewer / silent-failure-hunter** : pas de `catch (Throwable)` ajouté ; la lecture du
  journal reste silencieuse en cas de fichier absent (comportement existant) ; aucune entrée SQL,
  aucune donnée utilisateur touchée ; `declare(strict_types=1)` partout ; méthodes courtes.
- **security-reviewer** : aucune concaténation SQL, aucun secret, aucune URL construite depuis une
  entrée non échappée ; `http_build_query(..., PHP_QUERY_RFC3986)` inchangé.
- **Périmètre** : `src/SourcesDistantes/Adaptateurs/AdaptateurKDrive.php`,
  `src/Instantanes/Fusion.php`, `tests/bootstrap.php` (bloc localisé), deux tests, deux docs de
  secteur, ce rapport. Aucun écran, aucune route, aucun `data-testid` touché.

## 5. Demandes hors secteur

- **Vue d'ensemble / socle de tests** : si un futur lot ajoute des tests encore plus gourmands, la
  limite par défaut reste 128 Mo ; l'amorce libère l'arène entre tests, mais un pic unique > 128 Mo
  devrait être traité dans le test fautif (le prochain candidat mesuré est
  `Perf\ATraiterBorneTest::…` qui lit un journal de 18 Mo d'un coup : à passer en lecture bornée).
- **Perf** : `ATraiterBorneTest.php:90` charge `audit.ndjson` entier ; une lecture par la fin
  (comme `Fusion::dernieresLignes`) supprimerait ce pic de 18 Mo. Hors périmètre de ce lot.

## 6. Correction après refus de la porte (tentative 1, DeepCode)

La porte a refusé le lot sans cause nommée. Rejeu des preuves du lot, puis de la suite entière :

- `tests/php/SourcesDistantes` (38 tests, dont `EnvoiKDriveMemoireTest`) : **vert**.
- `tests/php/Instantanes` (56 tests) : **vert** (2 ignorés PDF/A, btrfs).
- `php vendor/bin/phpstan analyse` (niveau 6) : **0 erreur**.
- Suite complète : un seul échec **déterministe**, hors des fichiers du lot —
  `Ui\ApplicationSauvegardeTest::testLEcranRendLaSectionSauvegardesAvecSesGestes` comparait la
  prochaine sauvegarde à la date **écrite en dur** `07.12.2026`. L'écran calcule cette date depuis
  l'horloge réelle (nuit à 02:00, `Europe/Zurich`) : l'oracle ne pouvait être vert que le jour de
  son écriture, avant 02:00 — donc rouge depuis le 07.12 à 02:00. Défaut antérieur au lot (aucun
  fichier `src/Ui` ni `src/Sauvegarde` n'est dans le diff ; reproduit à l'identique sur `origin/v2`).

Correction, sans affaiblir l'oracle : le rendu de `data-testid="sauvegarde-prochaine"` est jugé sur
son FORMAT (`JJ.MM.AAAA HH:MM`) **et** sur sa valeur (aujourd'hui ou demain en `Europe/Zurich`, donc
dans les 24 h) ; la règle exacte — 02:00, strictement future — reste jugée par
`Sauvegarde\PlanificationTest`. Aucun autre fichier n'est touché par cette correction.

**Recalage de la tentative 2 :** `origin/v2` a reçu entre-temps la **même** correction
(`1c3e90be`, `a91d8042`, passe 3 du lot v5-chirurgie-1) : l'attendu y est recalculé à l'heure réglée
et le format vérifié par assertion de chaîne **et** expression régulière. Notre édition du test est
donc redondante ; au rebase sur `c6eaa0c7`, la version de v2 a été prise et **le lot ne touche plus
ce fichier** (`OK, 3 tests, 36 assertions`). La correction de la tentative 1 ne subsiste que dans
l'historique de ce rapport.

### Rejeu après correction (une seule exécution, limite par défaut 128 Mo)

- `php vendor/bin/phpunit --log-junit var/phpunit.xml` :
  **2 071 tests, 26 648 assertions, 7 ignorés, 0 échec, 0 erreur, code de sortie 0**,
  pic mémoire **108 Mo** (< 128 Mo), durée 56 min 45 s (poste partagé avec d'autres sessions ;
  `Perf\ExplorateurPage2000Test` repasse seul en 1,8 s, son dépassement de 340 ms vu une fois
  était la charge du poste). Le rapport JUnit est écrit en entier.
- `php tools/parite/juge.php` : **780 éléments, 709 couverts, 90,90 % strict, 96,20 % hors
  exclusions, 71 écarts, VERT** (mission : ~91 %).
- `php tools/parite/juge-mfiles.php` : **112 éléments, 77 couverts, 68,75 % strict, 81,05 % hors
  exclusions, VERT** (mission : ~69 %).

## 7. Correction tentative 2 (DeepCode) — conflit de rebase et CRLF porteur

Refus de la porte : « conflit au rebase sur origin/v2 ». Vérification faite :

- le conflit venait bien du seul fichier touché des deux côtés,
  `tests/php/Ui/ApplicationSauvegardeTest.php` : v2 l'a corrigé lui-même (`1c3e90be`, `a91d8042`)
  et sa version est équivalente et même plus complète que celle de la tentative 1. Le rebase sur le
  nouveau sommet `c6eaa0c7` a donc **pris la version de v2** et abandonné notre édition redondante ;
  l'oracle est vert (`OK, 3 tests, 36 assertions`).
- après rebase, `git merge-base HEAD origin/v2` = `c6eaa0c7` (sommet d'`origin/v2`), arbre propre,
  aucun `rebase` en cours. `git diff origin/v2...HEAD --stat` ne contient plus que les fichiers du lot
  (deux sources, deux tests, l'amorce de tests, les deux journaux de secteur et ce rapport) :
  **rien d'autre à retirer**, aucune réécriture, aucun fichier voisin, aucune refonte hors mission.

Cause exacte du vrai défaut, trouvée en rejouant l'oracle sur un arbre **normalisé en LF** :

- `AdaptateurKDrive::publier()` écrivait les séparateurs multipart sous forme d'**octets de contrôle
  bruts dans le source** : un vrai CR et un vrai LF entre les guillemets, et le fichier était stocké
  en CRLF (`git ls-files --eol` : `i/crlf`, classé non-texte à cause d'un CR isolé). Le corps
  multipart n'était donc en `CRLF` que **parce que le fichier source avait des fins de ligne
  Windows**. Preuve : le fichier normalisé en LF, l'oracle
  `testLeCorpsMultipartGardeSesCrLfEtLeTypeMimeDeLExtension` vire au rouge et montre un corps en
  `\n` seul (`Failed asserting that '------GEDv2…\n' starts with "…\r\n"`). Tout outil qui
  renormalise le source (rebase, `git add --renormalize`, formateur) cassait donc silencieusement le
  protocole d'envoi — exactement le genre de fragilité qu'un rebase révèle.
- Correctif : séparateurs écrits en **échappements explicites** `"\r\n"`, `"\r"`, `"\n"`, sur une
  seule ligne. Comportement indépendant des fins de ligne du source ; aucune autre ligne touchée
  (`git diff --stat` : **4 insertions, 11 suppressions**, uniquement le bloc multipart ; le fichier
  garde son stockage CRLF d'origine, comme `origin/v2`).
- Oracle rejoué **deux fois**, une fois avec le source en CRLF et une fois normalisé en LF :
  `OK (2 tests, 11 assertions)` dans les deux cas. Aucun test affaibli, aucune assertion changée.

### Preuves de la tentative 2 (une seule exécution, limite par défaut 128 Mo)

Mesures faites **sur l'arbre final rebasé sur `c6eaa0c7`** (sommet d'`origin/v2`), code du lot en place :

- `php -d memory_limit=128M vendor/bin/phpunit --log-junit var/phpunit.xml` :
  **2 071 tests, 26 647 assertions, 7 ignorés, 0 échec, 0 erreur, code de sortie 0**,
  pic mémoire **110 Mo** (< 128 Mo), durée **35 min 02 s** ; JUnit écrit en entier (~705 Ko).
  Aucun fatal, aucun test rouge : c'est la mesure de nuit qui redevient exploitable.
- `php vendor/bin/phpstan analyse` (niveau 6, tout `src`) : **0 erreur** ; `php -l` OK sur les trois
  fichiers PHP du lot.
- `php tools/parite/juge.php` : **780 éléments, 709 couverts, 90,90 % strict, 96,20 % hors
  exclusions, 71 écarts, VERT** (mission : ~91 %).
- `php tools/parite/juge-mfiles.php` : **112 éléments, 77 couverts, 68,75 % strict, 81,05 % hors
  exclusions, 35 écarts, VERT** (mission : ~69 %).
- Réserve d'environnement : `node_modules` absent, la couche Playwright n'a pas été rejouée
  (`var/e2e-latest.json` absent), d'où 28 preuves d'écran reclassées « non-prouvées » et 90,90 %
  au lieu de 94,49 % ; les `docs/parite/PARITE-*.md` régénérés par le juge ne sont pas commités
  (le harness les réécrit sur la machine de mesure, Playwright compris).
- Noté hors secteur, non modifié : `AdaptateurGraph` et `AdaptateurGoogle` appellent encore
  `mime_content_type` sur leur chemin d'envoi ; ils ne sont pas sur le chemin mesuré ici, mais la
  même correction (type MIME par extension) y serait justifiée.

ETAT: fini
