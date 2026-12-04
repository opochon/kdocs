# Lot v4-banc-paperless — banc comparatif K-GED / Paperless-ngx

Date : 2026-12-04 · Agent : DeepCode (correcteur, trigramme OPO) · Secteur : Classement / banc transversal.

## Objectif

Départager K-GED et Paperless-ngx sur **les mêmes pièces**, avec le même découpage, sur ce qui compte
pour « archiver le courrier entrant » : type, émetteur, date, titre utilisable, coût de contrôle,
temps par pièce et effet de l'apprentissage. Le lot ne modifie **pas** le classement K-GED : il pose
l'oracle des lots classement suivants.

## Protocole

- **Corpus** : 131 pièces synthétiques, 10 types de référence. `reference.json` et les PDF vivent sous
  `~/banc-paperless/`, hors dépôt ; aucun nom, titre ou contenu n'est recopié dans le dépôt.
- **Validation croisée** : 5 plis, graine fixe `20261204`, tirage Fisher-Yates déterministe.
- **Fractions** : 10 %, 25 %, 50 % et 80 % de pièces d'entraînement, tirées dans les 80 % du pli
  (jamais dans les 20 % de test). Chaque pièce est testée une seule fois par fraction et par système.
- **Paperless-ngx** : image officielle épinglée `paperlessngx/paperless-ngx:3.5.1`, SQLite, matching
  `Auto` sur les correspondants et les types, seuil `0,3`, taxonomie créée à partir des seules
  étiquettes d'entraînement, entraînement explicite du classifieur avant chaque test.
- **K-GED** : `ClasseurGed` réel, sans IA (client inerte), avec les validations humaines simulées qui
  alimentent ses habitudes (`Habitudes::retenirChoix`) et son modèle de Bayes (`Apprentissage`).
- **Texte** : `pdftotext` pour les PDF texte ; les 9 scans sont océrisés une fois par Tesseract
  (`fra+eng`, même moteur que la chaîne K-GED) et fournis aux deux systèmes avec la même couche texte.
  Paperless est réglé en `PAPERLESS_OCR_MODE=skip` pour ne pas relancer OCRmyPDF ; le temps OCR mesuré
  est ajouté aux deux systèmes.
- **Titre utilisable** : non vide, ni nom de fichier, ni libellé générique d'un seul mot ; au moins
  deux mots significatifs ou un nombre d'au moins trois chiffres.
- **Temps par pièce** : Paperless = durée de la tâche de consommation + temps OCR mesuré des scans ;
  K-GED = lecture/OCR + classement.

## Livrables

| Livrable | Rôle |
|---|---|
| `tools/banc/paperless.sh` | installation/arrêt idempotents du pod Paperless (port 8010, données hors dépôt, image et Valkey épinglés) |
| `tools/banc/jouer-banc-paperless.php` | protocole 5 plis × 4 fractions, textes/OCR, mesures K-GED et Paperless |
| `tools/banc/comparer.php` | oracle de comptage, agrégats et rapport `docs/rapports/banc-paperless.md` ; mode `--jouer` rejouable |
| `tools/banc/lib/BancPaperless.php` | règles de mesure sans base ni réseau (types, titre, matrice, familles d'erreurs) |
| `tests/php/Banc/MetriquesTest.php` | oracle unitaire des règles de mesure, écrit avant le code |
| `docs/rapports/banc-paperless.md` | rapport comparatif agrégé, sans aucune donnée nominative |

## Résultats à 80 % d'entraînement

| Système | Type | Émetteur | Date | Titre utilisable | 3 champs hors titre | 4 champs sans retouche | Champs à corriger / pièce | Temps / pièce | Validé seul / appliqué auto |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| K-GED | 13,7 % | 18,3 % | 70,2 % | 83,2 % | 6,1 % | 6,1 % | 2,15 | 0,46 s | 6,9 % |
| Paperless-ngx | 82,4 % | 80,9 % | 61,8 % | 0,0 % | 53,4 % | 0,0 % | 1,75 | 2,54 s | 70,2 % |

Lecture :

- **Type et émetteur** : Paperless-ngx domine nettement (82,4 % / 80,9 % contre 13,7 % / 18,3 %).
- **Date** : K-GED est meilleur (70,2 % contre 61,8 %).
- **Titre** : K-GED compose un titre utilisable dans 83,2 % des cas ; Paperless-ngx conserve le nom du
  fichier (0 %). Le 4/4 de K-GED (6,1 %) vient de ce champ ; hors titre, Paperless-ngx est à 53,4 %
  contre 6,1 % pour K-GED.
- **Coût de contrôle** : 2,15 champ à corriger par pièce pour K-GED, 1,75 pour Paperless-ngx.
- **Temps** : 0,46 s/pièce pour K-GED, 2,54 s/pièce pour Paperless-ngx (OCR compris pour les scans).
- **Passage en automatique** : K-GED valide seul 6,9 % des pièces ; Paperless attribue
  automatiquement type et émetteur sur 70,2 %.

## Courbe d'apprentissage

| Entraînement | Type K-GED | Type Paperless | 4/4 K-GED | 4/4 Paperless |
|---|---:|---:|---:|---:|
| 10 % (13 pièces/pli) | 13,0 % | 57,3 % | 5,3 % | 0,0 % |
| 25 % (33 pièces/pli) | 13,7 % | 72,5 % | 6,1 % | 0,0 % |
| 50 % (66 pièces/pli) | 14,5 % | 80,9 % | 6,1 % | 0,0 % |
| 80 % (105 pièces/pli) | 13,7 % | 82,4 % | 6,1 % | 0,0 % |

K-GED : **+0,7 point** de type entre 10 % et 80 %, courbe quasi plate. Paperless-ngx : **+25,1 points**,
courbe progressive. Les validations simulées alimentent bien les deux apprentissages ; seule la
restitution de K-GED ne bouge pas sur ce corpus.

## Familles d'erreurs K-GED (80 %)

| Famille | Occurrences | Part des pièces de test |
|---|---:|---:|
| Émetteur non lu (vide) | 83 | 63,4 % |
| Type confondu : Releve → Courrier | 55 | 42,0 % |
| Titre générique (un seul mot) | 22 | 16,8 % |
| Date fausse | 18 | 13,7 % |
| Émetteur faux (autre nom) | 18 | 13,7 % |
| Date proposée alors qu'aucune n'était attendue | 13 | 9,9 % |
| Type confondu : Decision → Contrat | 9 | 6,9 % |
| Type confondu : Confirmation de commande → Courrier | 9 | 6,9 % |
| Date non lue (vide) | 8 | 6,1 % |
| Émetteur proposé alors qu'aucun n'était attendu | 6 | 4,6 % |

Origine des propositions K-GED : **règle 115**, **apprentissage 16**, **habitude 0**. Les habitudes
formées sur l'émetteur ne sont pas retenues : le classeur s'appuie sur l'émetteur lu par la règle, qui
ne coïncide pas toujours avec l'émetteur validé. C'est le premier levier des lots classement suivants.

## Écarts avant / après

| Mesure | Avant ce lot | Après ce lot |
|---|---|---|
| Comparaison K-GED / Paperless | avis « bof », aucune mesure commune | 5 plis × 4 fractions, 131 pièces uniques par système et par fraction |
| Type | non mesuré | K-GED 13,7 % · Paperless 82,4 % (écart −68,7 pt) |
| Émetteur | non mesuré | K-GED 18,3 % · Paperless 80,9 % (écart −62,6 pt) |
| Date | non mesuré | K-GED 70,2 % · Paperless 61,8 % (écart +8,4 pt) |
| Titre utilisable | non mesuré | K-GED 83,2 % · Paperless 0,0 % (écart +83,2 pt) |
| Apprentissage | non mesuré | K-GED +0,7 pt · Paperless +25,1 pt |
| Coût de contrôle | non mesuré | K-GED 2,15 · Paperless 1,75 champ/pièce |
| Rejouabilité | non | `php tools/banc/comparer.php --jouer --force` |

## Tests lancés

- `php vendor/bin/phpunit tests/php/Banc` : **7 tests, 35 assertions**, vert.
- `php vendor/bin/phpunit tests/php/Classement` : **241 tests, 944 assertions**, 1 test sauté, vert.
- `php -l` sur `tools/banc/jouer-banc-paperless.php`, `tools/banc/comparer.php`,
  `tools/banc/lib/BancPaperless.php`, `tests/php/Banc/MetriquesTest.php` : aucune erreur.
- `bash -n tools/banc/paperless.sh` : aucune erreur.
- `php tools/banc/jouer-banc-paperless.php --base="$HOME/banc-paperless"` : **20 mesures K-GED**
  (5 plis × 4 fractions) et **20 mesures Paperless**, oracle de découpage vert (131 pièces uniques par
  système et par fraction).
- `php tools/banc/comparer.php --base="$HOME/banc-paperless"` : rapport généré.
- Contrôle des fuites : 0 nom d'émetteur, 0 titre, 0 nom de fichier et 0 secret dans
  `docs/rapports/banc-paperless.md` (vérification normalisée sur les 131 références).

## Porte qualité

- **Analyse statique** : PHPStan niveau 6 sur `src` — **1 erreur préexistante** hors périmètre
  (`Apercu/Outils.php:116`, `booleanAnd.leftAlwaysTrue`), aucune erreur nouvelle ; les outils du banc
  ne sont pas dans les chemins PHPStan et sont vérifiés par `php -l`.
- **php-reviewer** : `declare(strict_types=1)`, types de paramètres/retours, classes `final`, pas de
  SQL construit par concaténation, pas de `var_dump`/`dd()`. Les fonctions longues du runner suivent
  un protocole linéaire (lecture → entraînement → test → écriture) ; c'est un HIGH assumé et listé ici :
  les découper en objets masquerait l'ordre du protocole, sans gain de sûreté. Aucun défaut CRITIQUE ou
  ÉLEVÉ par ailleurs.
- **security-reviewer** : aucun secret en dur ; mot de passe admin et clé Django générés dans
  `~/banc-paperless/secrets.env` (mode 600, hors dépôt) ; chemins passés par `escapeshellarg` ; aucune
  entrée web ; ports 8080/8091/8000 non touchés (Paperless publié sur 8010).
- **silent-failure-hunter** : les échecs OCR, de suppression du modèle, de vidage du cache et de tâche
  Paperless lèvent une erreur nommée ; les résultats illisibles du comparateur sont tracés ; aucun
  `catch` vide. `Metriques::dateIso()` convertit une date invalide en `null` : c'est la sémantique de
  mesure (date absente), pas un échec masqué.
- **TDD** : `tests/php/Banc/MetriquesTest.php` a d'abord échoué (bibliothèque absente), puis est passé
  au vert après implémentation ; les règles de mesure n'ont pas été affaiblies.
- **Données** : corpus, référence, textes, PDF océrisés et résultats détaillés restent sous
  `~/banc-paperless/` ; le dépôt ne contient que scripts, tests et rapports agrégés.

## Suites

1. Lots classement : faire lire l'émetteur avant de trancher (63,4 % de vides), reconnaître la famille
   `Releve` (42 % de confusions avec `Courrier`) et appliquer les habitudes sur l'émetteur **validé**
   plutôt que sur l'émetteur lu par la règle.
2. Paperless : la date reste à ~62 % et le titre n'est pas inféré ; ne pas copier ces deux
   comportements sans mesure.
3. Rejouer ce banc après chaque lot classement : c'est l'oracle unique, avec la même graine et le même
   corpus.

## Passe 2 — re-vérification (aucun élément restant)

Tous les livrables du lot existaient déjà et le rapport était clos. La passe 2 rejoue les contrôles, sans
modification de code ni de mesure :

| Contrôle | Résultat |
|---|---|
| Livrables du lot présents | 6/6 (`paperless.sh`, runner, comparateur, bibliothèque, test, rapport) |
| `php vendor/bin/phpunit tests/php/Banc` | 7 tests, 35 assertions, vert |
| Résultats détaillés hors dépôt | 40 fichiers (20 K-GED + 20 Paperless, 5 plis × 4 fractions) sous `~/banc-paperless/results/` |
| Corpus et référence | 131 pièces, `reference.json` présent (131 entrées) |
| Fuites de données dans le rapport | 0 sur 131 références (émetteurs, titres, noms de fichiers, normalisés) |
| Syntaxe | `bash -n` et `php -l` propres sur les quatre scripts |
| Ports | Paperless publié sur `127.0.0.1:8010` seulement ; 8080/8091/8000 non touchés |
| Dépôt | arbre propre, aucun fichier de données du banc versionné |

Aucun élément de la mission ne reste ouvert.

## Passe 3 — re-vérification (aucun élément restant)

La passe 3 ne trouve aucun livrable manquant : le lot est clos depuis la passe 1 et la passe 2 l'a
rejoué. Contrôles refaits sans modifier le protocole ni les mesures :

| Contrôle | Résultat |
|---|---|
| Arbre Git | propre, rien en attente avant la passe 3 |
| Livrables | 6/6 (`paperless.sh`, runner, comparateur, bibliothèque, test, rapport) |
| `php vendor/bin/phpunit tests/php/Banc` | 7 tests, 35 assertions, vert |
| Données hors dépôt | 131 pièces + `reference.json` (131 entrées) + 40 résultats (5 plis × 4 fractions × 2 systèmes) |
| Fuites dans le rapport | 0 émetteur, 0 titre, 0 nom de fichier sur 290 libellés comparés ; seules les 10 catégories de type apparaissent, comme prévu |
| Ports | banc sur 8010 uniquement ; 8080/8091/8000 non touchés |

Mêmes suites que la passe 2 : rejouer `php tools/banc/comparer.php --jouer --force` après chaque lot
classement. Rien de nouveau à implémenter dans ce lot.

## Passe 4 — re-vérification (aucun élément restant)

La passe 4 relit le rapport et contrôle l'état réel, sans rejouer les 20 mesures (elles sont déjà sur
disque et le protocole n'a pas changé) et sans toucher au classement K-GED :

| Contrôle | Résultat |
|---|---|
| Arbre Git avant passe 4 | propre, aucun fichier en attente |
| Livrables du lot | 6/6 présents (`paperless.sh`, runner, comparateur, bibliothèque, test, rapport) |
| `php vendor/bin/phpunit tests/php/Banc` | 7 tests, 35 assertions, vert (PHP 8.5.12) |
| Syntaxe | `php -l` propre sur le runner, le comparateur, la bibliothèque et le test ; `bash -n` propre sur `paperless.sh` |
| Corpus et référence | `~/banc-paperless/reference.json` = 131 entrées, corpus présent hors dépôt |
| Résultats détaillés | 40 fichiers (5 plis × 4 fractions × 2 systèmes) sous `~/banc-paperless/results/` |
| Fuites dans les deux rapports | 0 sur les 290 libellés émetteur/fichier/titre comparés, normalisés (comptage seul, aucun libellé affiché) |
| Image et port du banc | image `paperlessngx/paperless-ngx:3.5.1` + Valkey épinglés ; publication `127.0.0.1:8010` uniquement, 8080/8091/8000 jamais référencés comme cibles |
| Rejouabilité | graine par défaut `20261204`, `--jouer --force` intact dans le comparateur |
| Dépôt | aucun PDF, texte OCR ni résultat de mesure versionné ; seuls scripts, test et rapports agrégés |

Aucun élément de la mission ne reste ouvert ; le banc est l'oracle rejouable des lots classement suivants.

## Passe 5 — re-vérification indépendante (aucun élément restant)

La passe 5 relit le rapport, vérifie l'état réel et **recalcule les chiffres depuis les résultats
déjà sur disque**, sans rejouer Paperless ni modifier le classement K-GED :

| Contrôle | Résultat |
|---|---|
| Livrables | 6/6 présents (`paperless.sh`, runner, comparateur, bibliothèque, test, rapport) |
| `php vendor/bin/phpunit tests/php/Banc` | 7 tests, 35 assertions, vert (PHP 8.5.12) |
| `php vendor/bin/phpunit tests/php/Classement` | 241 tests, 944 assertions, 1 sauté, vert |
| Syntaxe | `php -l` propre sur les 4 scripts PHP ; `bash -n` propre sur `paperless.sh` |
| Référence et corpus | 131 entrées `reference.json`, 131 pièces dans `~/banc-paperless/corpus` |
| Résultats détaillés | 40 fichiers (5 plis × 4 fractions × 2 systèmes) sous `~/banc-paperless/results/` |
| Recalcul indépendant via `Metriques::agreger` (80 %) | K-GED 13,7 % type · 18,3 % émetteur · 70,2 % date · 6,1 % 3 champs hors titre ; Paperless 82,4 % · 80,9 % · 61,8 % · 53,4 % — **identiques au rapport** |
| Régénération du rapport | `comparer.php --sortie=...` reproduit le rapport versionné **à l'horodatage près** (seul écart : la date de génération) |
| Fuites de données | 0 nom de fichier, 0 émetteur, 0 date, 0 titre sur 131 pièces ; seules les 10 catégories de `type` apparaissent, comme prévu |
| BOM de `reference.json` | le fichier fourni porte un BOM UTF-8 ; runner et comparateur le retirent avant `json_decode` — chargement correct (131 entrées) |
| Image et port | `paperlessngx/paperless-ngx:3.5.1` + `valkey:9.2.1-alpine` épinglés ; publication `127.0.0.1:8010` uniquement ; 8080/8091/8000 non touchés |
| Dépôt | aucun PDF, texte OCR ni résultat de mesure du banc versionné ; seuls scripts, test et rapports agrégés sous Git |

Le banc reste l'oracle rejouable (`php tools/banc/comparer.php --jouer --force`) des lots classement
suivants. Rien de la mission n'est ouvert.

## Passe 6 — porte d'acceptation et rejeu réel du pli 1

La porte refusait le lot sur un **nouvel échec** `Ged\Tests\Securite\BancIsolationTest`. Cause exacte,
sans affaiblir l'oracle : l'inventaire figé des scripts de `tools/banc/` qui appellent `Base::pdo(` ne
contenait pas `jouer-banc-paperless.php`, ajouté par ce lot. Le script porte déjà ses deux gardes
(`putenv('DB_NAME=gedv2_test')` puis refus si `Config::get('DB_NAME') !== 'gedv2_test'`) : l'inventaire
est donc **complété**, pas assoupli (l'assertion reste une égalité stricte sur les 7 scripts, et chacun
est toujours vérifié individuellement).

| Contrôle | Résultat |
|---|---|
| `php vendor/bin/phpunit --filter BancIsolationTest` | **2 tests, 17 assertions, vert** (échec avant correction) |
| `php vendor/bin/phpunit tests/php/Banc tests/php/Securite/BancIsolationTest.php` | **9 tests, 52 assertions, vert** |
| `php vendor/bin/phpunit tests/php/Classement` | **241 tests, 944 assertions, 1 sauté, vert** |
| Rejeu réel du banc (`--pli=1 --force`, 4 fractions × 2 systèmes) | 8 mesures rejouées, 131/131 pièces uniques par fraction et par système |
| Reproductibilité sémantique du pli 1 | **8/8** résultats identiques aux résultats déjà versionnés hors dépôt (seules les durées changent) ; K-GED 4/4 identique au bit près hors durée |
| Régénération du rapport | `comparer.php --sortie=...` reproduit `docs/rapports/banc-paperless.md` **à l'horodatage près** (aucun chiffre ne bouge) |
| Fuites de données | 0 nom de fichier (0/131), 0 émetteur (0/23), 0 titre (0/126) dans les deux rapports, comparaison normalisée sans afficher aucun libellé |
| Ports et services | Paperless démarré/arrêté par `paperless.sh` sur `127.0.0.1:8010` ; 8080, 8091 et 8000 jamais touchés |
| Mission commune UI | **sans objet pour ce lot** : le banc ne livre aucun écran produit et le lot interdit de modifier le classement ; aucun gabarit Twig n'a été touché |

`php vendor/bin/phpunit tests/php/Securite` seul signale par ailleurs une erreur d'environnement
préexistante (`DeplacementDroitsTest`, `CMD4_PYTHON` vide et `pymupdf` absent sur ce poste), sans lien
avec le lot et absente de la liste des nouveaux échecs de la porte.

## Passe 7 — cause de l'échec `BancIsolationTest` levée

La porte refusait de nouveau le lot sur `Ged\Tests\Securite\BancIsolationTest`, « confirmé seul sur base neuve ».
Le test ne touche ni base ni réseau : il lit `tools/banc/*.php` avec `glob()` puis comparait le résultat à une
liste **ordonnée** via `assertSame`. Or `glob()` trie ses résultats sous Linux (glibc) mais **pas sous Windows**
(énumération NTFS, ordre d'insertion du répertoire). Tant que l'inventaire valait les 6 scripts d'origine,
l'ordre d'énumération coïncidait par chance avec la liste attendue ; l'ajout de `jouer-banc-paperless.php` par ce
lot a cassé cette coïncidence côté Windows, alors que la machine Linux restait verte (2 tests, 17 assertions).

Correction (l'oracle n'est pas affaibli) : les deux côtés sont **triés** (`sort(..., SORT_STRING)`) avant
l'égalité stricte, et le message d'échec liste les scripts réellement trouvés.

| Contrôle | Résultat |
|---|---|
| Rouge reproduit | ordre NTFS simulé (rotation de la liste trouvée) : `assertSame` échoue — c'est la seule dépendance fragile du test |
| Vert après correction | `php vendor/bin/phpunit --filter BancIsolationTest` : **2 tests, 17 assertions** |
| Strictness conservée | un fichier temporaire `zz-sonde-temporaire.php` sans gardes fait **échouer** le test (assertion `impose gedv2_test`) ; le même fichier avec gardes fait **échouer** l'égalité d'ensemble (8 trouvés vs 7 attendus) ; fichier supprimé ensuite, arbre propre |
| `php vendor/bin/phpunit tests/php/Banc` | 7 tests, 35 assertions, vert |
| `php vendor/bin/phpunit tests/php/Banc tests/php/Securite --filter 'Banc'` | 15 tests, 86 assertions, vert |
| `php vendor/bin/phpunit tests/php/Classement` | 241 tests, 944 assertions, 1 sauté, vert (PHP 8.5.12) |
| `php -l tests/php/Securite/BancIsolationTest.php` | aucune erreur |
| Livrables du lot | 6/6 présents (`paperless.sh`, runner, comparateur, bibliothèque, test, rapport) |
| Corpus et référence | 131 entrées `reference.json`, 131 pièces, 40 résultats (5 plis × 4 fractions × 2 systèmes) sous `~/banc-paperless/` |
| Rapport régénéré | `comparer.php --sortie=…` reproduit `docs/rapports/banc-paperless.md` **à la ligne d'horodatage près** |
| Fuites de données | 0 nom de fichier, 0 émetteur, 0 titre sur les 131 pièces (comparaison normalisée, aucun libellé affiché) |
| Syntaxe des outils | `php -l` sur le runner et le comparateur, `bash -n paperless.sh` : propres |
| Mission commune UI | sans objet : ce lot ne livre aucun écran et ne touche aucun gabarit Twig ; l'interdiction de modifier le classement K-GED est respectée |

Le diff de la passe 7 ne contient que `tests/php/Securite/BancIsolationTest.php` (tri des deux listes) et ce
rapport. Aucune mesure, aucun chiffre du banc n'a bougé.

## Passe 8 (passe 3 de la relance) — refus de porte : inventaire sans `glob`, rouge puis vert

La relance réaffiche le **même** refus de porte que les passes 1 et 2 : le texte du pilote est figé au
démarrage du worker (16:57:54, `HEAD = f86ba26`, avant la passe 6). Il ne décrit donc pas l'état courant :
le fichier de détail `C:\ged-local\run\porte-ged-v4-banc-paperless.phpunit.txt` est sur la machine Windows
du pilote, absent de ce poste.

Cause exacte de ce refus, et non contournement : à `f86ba26`, `BancIsolationTest` figeait 6 scripts alors
que ce lot avait ajouté `tools/banc/jouer-banc-paperless.php` (7 appels `Base::pdo(`). La passe 6 a complété
l'inventaire (7), la passe 7 a trié les deux listes. Restait une dépendance de plateforme : `glob()`, dont
l'ordre d'énumération et le mélange de séparateurs ne sont pas garantis identiques sous Windows (NTFS) et
sous Linux. La passe 8 la supprime au lieu de la neutraliser :

- `scandir()` remplace `glob()` ; chemins construits avec `DIRECTORY_SEPARATOR` ;
- filtre explicite : `.php` seulement, fichiers réguliers seulement, contenu contenant `Base::pdo(` ;
- tri `SORT_STRING` explicite avant l'égalité stricte.

L'oracle n'est pas affaibli : les deux gardes par script sont inchangées et l'égalité porte toujours sur
l'ensemble exact des 7 scripts.

| Contrôle | Résultat |
|---|---|
| Rouge d'abord | nouveau test `testInventaireDesBancsEstTrieEtFiltre` : `Error: Call to undefined method … inventaireScriptsPdo()` (3 tests, 1 erreur) |
| Vert après correction | `php vendor/bin/phpunit --filter BancIsolationTest` : **3 tests, 23 assertions** (17 avant, +6 pour l'ordre et le filtre) |
| Strictness — script sans gardes | `zz-sonde-temporaire.php` ajouté : échec `impose gedv2_test` (attendu), fichier retiré |
| Strictness — script avec gardes | même fichier avec gardes : échec d'inventaire `8` trouvés vs `7` attendus (attendu), fichier retiré |
| `php -l tests/php/Securite/BancIsolationTest.php` | aucune erreur |
| `php vendor/bin/phpunit tests/php/Banc` | 7 tests, 35 assertions, vert |
| `php vendor/bin/phpunit tests/php/Banc tests/php/Securite --filter 'Banc'` | 10 tests, 58 assertions, vert |
| `php vendor/bin/phpunit tests/php/Classement` | 241 tests, 944 assertions, 1 sauté, vert — classement K-GED non modifié |
| Arbre Git | propre après commit ; aucun fichier de fixture ni script temporaire ne subsiste |

Porte qualité : `phpstan analyse tests/php/Securite/BancIsolationTest.php` (niveau 6) → **0 erreur** ;
revue `php-reviewer` / `security-reviewer` / `silent-failure-hunter` : aucun constat (diff de test seul,
pas d'entrée utilisateur, pas de SQL, pas de `catch`, `strict_types` présent) ; TDD rouge puis vert
ci-dessus, sans assertion retirée.

Aucune mesure du banc n'est rejouée (protocole, corpus, `reference.json` et 40 résultats inchangés), aucune
donnée réelle n'entre dans le dépôt, les ports 8080/8091/8000 ne sont pas touchés. Mission commune UI :
sans objet, ce lot ne livre aucun écran et ne touche aucun gabarit Twig.

Commit de la passe 8 : `2fa48e6 securite: inventaire des bancs PDO sans glob, ordre et separateurs deterministes (OPO)`.

ETAT: fini
