# Lot v5-instantanes — instantanés et « qui a fait quoi » sur le système de fichiers

PROPRIETAIRE : `src/Instantanes/`, `tests/php/Instantanes/`, `templates/ecrans/instantanes.twig`,
`public/assets/css/instantanes.css`, `public/assets/js/ui/instantanes.js`, `tools/instantanes/`,
`docs/instantanes.md`, `docs/secteurs/instantanes.md` (secteur Instantanés).
PARTAGE / HORS SECTEUR, signalé : `src/Kernel.php` (une ligne de module), `src/Ui/Module.php` (retrait de la
page « bientôt » `/instantanes`), `src/Securite/DroitsRoutes.php` (huit routes en `application:administrer`),
`tools/ui/maquettes.json` (déjà à jour).
ACCEPTATION : détection plateforme/FS en pastilles, instantanés natifs et repli applicatif dédupliqué,
rétention réglable, parcours/restauration d'un fichier ou dossier, surveillance des changements, audit
« qui » avec configuration proposée, fusion journal applicatif, filtres et export, page conforme à
`Instantanes.png`.

## Livré

### 1. Détection et pastilles
`Ged\Instantanes\Plateforme` mesure la plateforme (`PHP_OS_FAMILY`), le système de fichiers
(`stat -f`, `fsutil`), le point de montage (`findmnt`), les outils disponibles, puis choisit le mécanisme
d'instantané : VSS (Windows), Btrfs, ZFS, LVM, sinon l'instantané applicatif. La page affiche quatre
pastilles : plateforme + FS, instantané retenu, surveillance, audit « qui ». Quand l'audit n'est pas
actif, la page le dit et propose « Configurer automatiquement » avec les droits nécessaires.

### 2. Instantanés
- **Windows** : cliché client-accessible par WMI `Win32_ShadowCopy`/`Invoke-CimMethod` (`vssadmin`
  détecté aussi), DeviceObject conservé comme point de parcours.
- **Linux** : `btrfs subvolume snapshot -r`, `zfs snapshot jeu@kged-…`, `lvcreate -s` (le volume LVM doit
  être monté pour être parcouru, le refus est nommé).
- **Repli applicatif** : manifeste JSON + empreinte SHA-256 + magasin de blobs `blobs/ab/<sha256>`.
  Un contenu inchangé n'est jamais recopié d'un instantané à l'autre ; un échec natif bascule sur le
  repli et l'entrée de registre porte `repli` avec la cause.
- Registre `registre.json`, conservation marquée « hors rétention » (nombre maximum + jours), **aucune
  suppression** d'instantané ni de donnée utilisateur.
- Planification : `tools/instantanes/prendre.php` et `tools/instantanes/relever.php`, ligne cron Linux ou
  deux tâches `schtasks` Windows (instantané selon la fréquence, relevé toutes les 5 minutes),
  configurable et réversible (« Arrêter la planification » retire les tâches/lignes).

### 3. Restauration
Parcours d'un instantané, sélection de fichiers ou d'un dossier entier, restauration à l'emplacement
d'origine. Le fichier vivant est **sauvegardé avant** écriture sous
`INSTANTANES_ROOT/restaurations/<horodatage>/…`, l'écriture est atomique, puis le geste est journalisé
(`restauration_instantane`). Une copie de version GED est aussi proposée quand le document est indexé.

### 4. « Qui a fait quoi »
- Surveillance continue par relevés courts **planifiés toutes les cinq minutes** avec les instantanés :
  comparaison de l'arbre au dernier état, événements Ajouté/Modifié/Renommé/Déplacé/Supprimé,
  déduplication par empreinte pour les renommages.
- Linux : état `auditctl -s` + règle `-w … -p wa -k kged`, lecture `ausearch -k kged -i`.
- Windows : stratégie Audit File System (`auditpol`) + SACL, lecture des événements 4663/4660 du journal
  Sécurité ; le journal USN fournit le quoi/quand.
- Sans audit actif, l'événement affiche **« compte inconnu »** ; jamais un auteur inventé.
- Fusion avec `SECURITE_DOSSIER/audit.ndjson` : colonne **Par** = `application`,
  `application → corbeille`, `scanner`, `disque · <poste>`.
- Filtres action, personne, provenance, texte, période (frise + dates), export CSV.

### 5. Page `/instantanes`
Trois onglets (Qui a fait quoi / Revenir à un instant / Instantanés), barre de commandes avec UN primaire,
table sans saisie ni pile de boutons, menu « … » par ligne, volet de détails à droite avec copies
disponibles, parcours d'instantané, rétention/planification et surveillance. Aucun style en ligne, aucune
nouvelle couleur : classes Bootstrap + `fluent-ged.css` + `instantanes.css`.

## Écarts avant / après (mesure `tools/ui/verifier-ecrans.mjs`)

| Écran | Avant | Après |
|---|---|---|
| `/instantanes` | page « bientôt » (non composée) | **0 écart** R1–R13 à 1280 et 1440 |
| `/instantanes?onglet=restaurer` | n'existait pas | **0 écart** à 1280 et 1440 |
| `/instantanes?onglet=instantanes` | n'existait pas | **0 écart** à 1280 et 1440 |

Défauts mesurés pendant la boucle et corrigés : R8 « Supprimé » coupé (colonne 88 px → 116 px), R8
« compte inconnu » coupé (colonne 120 px → 136 px), date de liste tronquée (format court
`JJ.MM.AAAA HH:MM` pour la liste, secondes dans le détail), `Par` trop long (nom de poste court en liste,
complet dans le détail), caches `.apercu` exclus du parcours documentaire.

## Preuves

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Instantanes` | **40 tests, 182 assertions, OK** (passe 2 incluse) |
| `php vendor/bin/phpunit tests/php/Ui` | **121 tests, 623 assertions, OK** (5 ignorés existants) |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | 0 erreur nouvelle ; 1 erreur **hors lot** déjà présente (`Apercu/Outils.php:116`, condition toujours vraie) |
| Vérificateur UI, 3 onglets, 1280 et 1440 | **0 écart**, 9 × HTTP 200 |
| Page connectée (1440) | 74 ms / 94 ms / 82 ms (seuil 1,5 s) |
| Flux HTTP réel (Playwright, compte `mesure-ecrans@gedv2.test`) | « Instantané applicatif créé (53 fichier(s)) », rétention 7/14 enregistrée, parcours 53 fichiers |
| Intégration Linux réelle M4 | `IntegrationLinuxTest` : détection XFS réelle, instantané applicatif, restauration octet pour octet |
| Suite complète `php vendor/bin/phpunit` | 1620 tests, 21007 assertions ; 10 erreurs + 7 échecs **tous hors lot** (moteur PyMuPDF absent, PDO étranger Yii, vecteurs Parité, contrat Classeur), 25 ignorés |

Les captures de la mesure sont dans `var/ui/instantanes-final/` et `var/ui/instantanes-1280/` (hors dépôt).
Elles ont été comparées à `~/maquettes-kged/captures/Instantanes.png` : même en-tête/rail, mêmes trois
onglets, même logique liste + volet, pastilles d'état en haut, filtres et frise sous les onglets, pied de
liste avec restauration/export. Les écarts restants sont les données de mesure (noms synthétiques) et
l'absence de VSS/audit sur M4 (repli applicatif et « compte inconnu » annoncés, pas simulés).

## Passe 2 du correcteur (05.12.2026)

La relecture de la page rendue contre `captures/Instantanes.png` a trouvé deux manques de composition,
corrigés avec oracle rouge puis vert, sans toucher aux routes, `data-testid` existants ni tests antérieurs :

- **Filtre texte absent** : `EcranInstantanes` calculait déjà `recherche_texte` et `Fusion` filtrait sur
  `texte`, mais le gabarit n'exposait aucun champ. Le champ « Fichier, dossier, personne… » est désormais
  un `input-group` (champ + « Filtrer » collés, R1) ; ses champs cachés conservent onglet, actions,
  personne, provenance et période. Oracle : `testLeFiltreTexteEstRenduEtConserveLesAutresFiltres`
  (rouge sans le champ, vert avec).
- **Chemin long coupé dans le volet** : le chemin du détail ne se repliait pas et sortait du volet sur
  un nom synthétique long. Classe `instantanes-chemin` (`overflow-wrap: anywhere`), même correctif que
  les valeurs de la liste de métadonnées.

Mesures rejouées après correction : vérificateur **0 écart** sur les trois onglets à 1280 et 1440
(captures `var/ui/instantanes-passe2c/` et `var/ui/instantanes-passe2b-1280/`, hors dépôt) ;
`tests/php/Instantanes` **40 tests, 182 assertions, OK** ; `tests/php/Ui` **121 tests, 623 assertions,
OK** (5 ignorés) ; PHPStan inchangé (1 erreur hors lot `Apercu/Outils.php:116`). Commit `62676e9`.

## Passe 3 du correcteur — rejeu de la porte (05.12.2026)

Aucun élément fonctionnel ne restait après la passe 2 : la passe 3 n'ajoute aucune ligne de code et
rejoue les preuves sur l'arbre courant, pour distinguer un « fini » vérifié d'un « fini » déclaré.

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Instantanes` | **40 tests, 182 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Ui` | **121 tests, 623 assertions, OK** (5 ignorés existants) |
| `php vendor/bin/phpunit tests/php/Socle/CorbeilleTest.php` | **5 tests, 27 assertions, OK** (garde zéro `DELETE`/`TRUNCATE`) |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | 1 erreur **hors lot** préexistante (`Apercu/Outils.php:116`), aucune baseline modifiée |
| Vérificateur UI, 3 onglets, 1440 px | **0 écart**, 3 × HTTP 200 |
| Vérificateur UI, 3 onglets, 1280 px | **0 écart**, 3 × HTTP 200 |
| Captures | `var/ui/instantanes-passe3/` et `var/ui/instantanes-passe3-1280/` (hors dépôt), comparées à `~/maquettes-kged/captures/Instantanes.png` : même en-tête, mêmes pastilles, mêmes onglets, filtres et frise, liste + volet de détail, pied de liste avec restauration/export |
| `grep -rn "DELETE FROM\|TRUNCATE" src/Instantanes` | aucune occurrence ; `data-testid`, routes, `name` et actions POST inchangés |

Conclusion : les trois onglets restent à **0 écart R1–R13** aux deux largeurs, le secteur ne contient
aucune suppression SQL, et la page rendue reproduit la composition de la maquette avec les composants du
framework. Aucun nouveau commit de code n'est justifié ; ce journal clôt la passe 3. Commit du journal :
`instantanes: rejeu de la porte en passe 3 (OPO)`.

## Passe 4 du correcteur — rejeu et comparaison visuelle (05.12.2026)

Aucun élément fonctionnel ne restait après la passe 3. La passe 4 ne touche pas au code : elle rejoue la
porte sur l'arbre courant (`0bda889`, arbre propre) et refait la comparaison visuelle demandée par la
mission commune, captures ouvertes.

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Instantanes tests/php/Ui tests/php/Socle/CorbeilleTest.php` | **166 tests, 832 assertions, OK**, 5 ignorés existants |
| Vérificateur UI, 3 onglets, 1440 px | **0 écart R1–R13**, 3 × HTTP 200 ; captures `var/ui/instantanes-passe4/` |
| Vérificateur UI, 3 onglets, 1280 px | **0 écart R1–R13**, 3 × HTTP 200 ; captures `var/ui/instantanes-passe4-1280/` |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | 1 erreur **hors lot** préexistante (`Apercu/Outils.php:116`), aucune baseline modifiée |
| `grep -rn "DELETE FROM\|TRUNCATE" src/Instantanes` | aucune occurrence |
| `git diff` du code | vide : aucun `data-testid`, route, `name` ni action POST modifié |

Comparaison avec `~/maquettes-kged/captures/Instantanes.png` (captures de la passe ouvertes) : même
en-tête et rail commun, mêmes pastilles de plateforme/FS/instantané/surveillance/audit, mêmes trois
onglets, mêmes filtres (recherche en `input-group`, actions, personne, provenance, période + frise),
même liste à colonnes avec menu « … » et volet de détail à droite (Qui, Quand, Comment, Où, Taille,
copies disponibles, restauration, historique), mêmes actions de pied de liste (restaurer la sélection,
exporter le rapport). Le compteur du troisième onglet est rendu par le gabarit dès que le registre
d'instantanés n'est pas vide ; le corpus de mesure n'en contient pas, d'où l'onglet sans nombre dans la
capture — l'écart est celui des données de test, pas de la composition. Les seules différences restantes
sont les données synthétiques et le chrome de l'émulateur de la maquette (hors application).

Environnement de mesure : `PLAYWRIGHT_BROWSERS_PATH=$HOME/.cache/ms-playwright` a été posé pour cette
passe, le chemin global `/srv/kt/pw-browsers` ne contenant pas la révision Chromium 1243 attendue par le
Playwright installé. Aucun fichier du dépôt n'a été changé pour cela.

Conclusion : trois onglets à **0 écart** aux deux largeurs, tests du secteur et du cadre verts, aucune
suppression SQL. Commit du journal : `instantanes: rejeu de la porte et comparaison visuelle en passe 4 (OPO)`.

## Passe 5 du correcteur — surveillance continue et pastilles honnêtes (05.12.2026)

La passe 4 avait rejoué la porte sans code. La relecture du besoin « surveillance **continue** des
changements » a trouvé un trou fonctionnel : `Surveillance::relever()` n'était déclenché que par le
bouton « Relever maintenant » ou par `tools/instantanes/relever.php`, qu'aucune planification ne
lançait. La page et la documentation parlaient donc d'une surveillance continue qui n'avait pas de
déclencheur planifié.

| Élément | Oracle (rouge puis vert) | Livré |
|---|---|---|
| Planifier le relevé avec les instantanés | `PlanificationTest::testLinuxPlanifieAussiLeReleveDeSurveillance`, `testWindowsPlanifieAussiLeReleveDeSurveillance`, `testManuelleRetireAussiLeReleveDeSurveillance` (3 échecs avant) | Linux `*/5 * * * * … relever.php` avec marqueur `# K-GED instantanes surveillance` ; Windows tâche `GED\<base>-surveillance` (`/SC MINUTE /MO 5`) ; « Arrêter la planification » retire les deux ; `detail` nomme les deux |
| Pastilles qui disent le mécanisme réel | `PlateformeTest` : détail Windows contenant « relevé comparatif » + « USN » ; nouveau `testLinuxAvecInotifyAnnonceLeReleveCompareEtNonUneVeilleActive` (2 échecs avant) | Libellés « … (relevé comparatif, journal USN disponible) » / « (relevé comparatif, inotify disponible) » : K-GED n'annonce plus une veille noyau qu'il n'exécute pas |

Pourquoi le relevé comparatif reste la source d'événements : la sortie CSV de
`fsutil usn readjournal` ne donne que le nom de feuille (résolution du parent par `FileId` à faire), et
fanotify/inotify exigeraient un démon ou un travail CLI long, interdits par le cadre mutualisé. Le
relevé fournit des chemins relatifs fiables et reste un travail court borné à 5000 fichiers ; c'est
désormais un travail **planifié**, ce qui rend la surveillance réellement continue. `docs/instantanes.md`
le dit explicitement au lieu de laisser croire à une lecture USN.

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Instantanes tests/php/Ui tests/php/Socle/CorbeilleTest.php` | **170 tests, 854 assertions, OK**, 5 ignorés existants |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | 1 erreur **hors lot** préexistante (`Apercu/Outils.php:116`), aucune baseline modifiée |
| Vérificateur UI, 3 onglets, 1440 px | **0 écart R1–R13**, 3 × HTTP 200 ; captures `var/ui/instantanes-passe5/` |
| Vérificateur UI, 3 onglets, 1280 px | **0 écart R1–R13**, 3 × HTTP 200 ; captures `var/ui/instantanes-passe5-1280/` |
| `grep -rn "DELETE FROM\|TRUNCATE" src/Instantanes` | aucune occurrence |
| Captures ouvertes | même en-tête/rail, mêmes pastilles, mêmes onglets, filtres + frise, liste + volet, réglages ; le détail de planification affiche les deux lignes (cron) et se replie sans débordement (R4/R8 à 0) |

Commits : `e19fb7a` (« planifier le relevé de surveillance avec les instantanés »), `a5c9633`
(« nommer le relevé réellement employé dans les pastilles »), puis le commit du journal.

## Passe 6 du correcteur — refus de la porte : contrat Classeur (05.12.2026)

Le refus de la porte d'acceptation ne nommait qu'un échec nouveau, `Ged\Tests\Contrats\ClasseurGedContratTest`,
reproduit **seul sur base neuve** (`gedv2_test` recréée) : 6 tests, 1 échec. Cause : le commit `a8955cd` du
secteur Classement a ajouté la clé `justifications` au tableau retourné par `ClasseurGed::proposer()` (et l'a
testée dans `JustificationV5Test` et `ClasseurGedTest`), mais le contrat partagé `src/Contrats/Classeur.php`
et son oracle `tests/contrats/ClasseurContrat.php` sont restés à onze clés. Le contrat promettait donc une
forme que l'implémentation ne rendait plus. Aucun rapport avec les instantanés.

Correction, sans affaiblir le test : le contrat documente la douzième clé
(`justifications:array<string, array{source:string, passage:?string}>`) et l'oracle la mesure explicitement
(tableau présent, `source` et `passage` nommés pour chaque champ). L'ajout est une **extension** de contrat :
les onze clés d'origine gardent leur ordre et leur sens. Oracle rouge avant (liste de clés attendue sans
`justifications`), vert après. Fichiers partagés touchés, signalés : `src/Contrats/Classeur.php`,
`tests/contrats/ClasseurContrat.php`.

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/contrats/ClasseurGedContratTest.php tests/php/Classement/JustificationV5Test.php` sur base recréée | **10 tests, 85 assertions, OK** |
| `php vendor/bin/phpunit tests/contrats tests/php/Instantanes tests/php/Ui tests/php/Socle/CorbeilleTest.php tests/php/Classement` | **498 tests, 2104 assertions, OK**, 6 ignorés existants |
| Vérificateur UI, 3 onglets, 1440 px | **0 écart R1–R13**, 3 × HTTP 200 ; captures `var/ui/instantanes-passe6/` |
| Vérificateur UI, 3 onglets, 1280 px | **0 écart R1–R13**, 3 × HTTP 200 ; captures `var/ui/instantanes-passe6-1280/` |
| Captures ouvertes contre `~/maquettes-kged/captures/Instantanes.png` | même en-tête/rail, mêmes pastilles, mêmes onglets, filtres + frise, liste + volet de détail, réglages ; les écarts restants sont les données synthétiques et le compteur d'instantanés vide (aucun instantané dans le corpus de mesure) |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | 1 erreur **hors lot** préexistante (`Apercu/Outils.php:122`), aucune baseline modifiée |
| `php vendor/bin/phpunit` (suite complète) | **1646 tests, 21151 assertions** ; 10 erreurs + 6 échecs **tous hors lot** (PyMuPDF absent : `EditeurPdfTest`, `EditionPiecesTest`, `DeplacementDroitsTest`, `EcransTest`, `InstallateurTest`, `SchemaMigrationsTest` ; PDO étranger Yii : `BaseYiiTest`, `CacheSchemaSelonVersionTest` ; vecteur Parité : `FinalModeleTest`) — **le contrat Classeur n'y figure plus** |
| `grep -rn "DELETE FROM\|TRUNCATE" src/Instantanes` | aucune occurrence |

Commit de la correction : `8f3c7e3` (« classement: contrat Classeur aligné sur les justifications (OPO) »).

## Passe 7 du correcteur — le refus re-jugé : révision jugée contre arbre courant (05.12.2026)

Le refus reçu ne nomme qu'une classe, `Ged\Tests\Contrats\ClasseurGedContratTest`, sans méthode. La
cause se reproduit **exactement** sur la seule révision de la branche où elle est possible, `c61c79e`
(tip poussé avant le correctif) :

| Fichier à `c61c79e` | Contenu | Conséquence |
|---|---|---|
| `tests/contrats/ClasseurContrat.php:57` | `assertSame([... 'preuve', 'valide', 'raison'], array_keys($p))` — **11 clés** | attend l'ancienne forme |
| `src/Classement/ClasseurGed.php:402-418` | `... 'preuve', 'justifications', 'valide', 'raison'` — **12 clés** | rend la forme étendue |

`assertSame` échoue donc dès la première assertion de forme. L'arbre courant porte déjà les deux
commits du correctif (`8f3c7e3` contrat + oracle étendus à `justifications`, aucune assertion retirée ;
`4c512d1` journal). La branche locale est devant `origin/ged/v5-instantanes` de ces deux commits : c'est
normal, l'agent ne pousse pas, le harnais collecte les commits locaux.

Vérifications sur `gedv2_test` **recréée** (`DROP`/`CREATE`), un seul processus à la fois, sans affaiblir
aucun test :

| Séquence sur base neuve | Résultat |
|---|---|
| `ClasseurGedContratTest` seul | **6 tests, 39 assertions, OK** |
| `ApprentissageTest` puis contrat | **11 tests, 59 assertions, OK** |
| `InstallateurTest` + `SchemaMigrationsTest` puis contrat | contrat **vert** (seuls les échecs PyMuPDF connus, hors contrat) |
| `EtatNiveauxTest` + `DeplacementDroitsTest` + 3 bancs Classement puis contrat | contrat **vert** |
| `tests/contrats tests/php/Instantanes tests/php/Ui tests/php/Socle/CorbeilleTest.php tests/php/Classement` | **498 tests, 2104 assertions, OK**, 6 ignorés existants |

Le contrat est donc indépendant de l'ordre et de l'état laissé par les autres bancs (le `DELETE` des
trois tables d'apprentissage dans la transaction du cas, verrou A de la passe 6, reste en place).

Preuves du périmètre rejouées sur le même arbre :

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpstan analyse --memory-limit=2G` | 1 erreur **hors lot** préexistante (`Apercu/Outils.php:122`), baseline inchangée |
| Vérificateur UI, 3 onglets, 1440 px | **0 écart**, 3 × HTTP 200 ; captures `var/ui/instantanes-passe7/` |
| Vérificateur UI, 3 onglets, 1280 px | **0 écart**, 3 × HTTP 200 ; captures `var/ui/instantanes-passe7-1280/` |
| Captures ouvertes contre `~/maquettes-kged/captures/Instantanes.png` | même en-tête/rail, mêmes pastilles, mêmes onglets, filtres + frise, liste + volet de détail, pied de liste ; écarts = données synthétiques et compteur d'instantanés vide |
| `grep -rn "DELETE FROM\|TRUNCATE" src/Instantanes` | aucune occurrence |
| `git status` | arbre propre, aucun `data-testid`, route, `name` ni action POST modifié |

Conclusion : l'échec nommé est celui de la révision d'avant `8f3c7e3`, pas de l'arbre courant ; le
correctif est sur la branche et rejoué vert dans cinq compositions d'ordre différentes. Aucun code
produit n'a été retouché dans cette passe (rien à refaire), seul ce journal est ajouté. Commit :
`instantanes: refus de porte re-juge, contrat Classeur vert au HEAD (OPO)`.

## Passe 8 du correcteur — cause reproduite à la révision jugée, écrans mesurés remplis (05.12.2026)

Le refus nomme de nouveau `Ged\Tests\Contrats\ClasseurGedContratTest`. Cette passe ne rejoue pas
l'argument : elle **reproduit le message exact** et mesure la révision que la porte juge réellement.

Reproduction — oracle de `origin/v2` (onze clés) contre l'implémentation courante (douze clés) :

```
$ php vendor/bin/phpunit -c phpunit.xml <oracle origin/v2>/ClasseurGedContratTest.php
1) Ged\Tests\Contrats\ClasseurGedContratTest::testUnePropositionRespecteLaFormeDuContrat
Failed asserting that two arrays are identical.
--- Expected
+++ Actual
-    9 => 'valide',
-    10 => 'raison',
+    9 => 'justifications',
+    10 => 'valide',
+    11 => 'raison',
Tests: 6, Assertions: 26, Failures: 1.
```

C'est mot pour mot l'échec annoncé. Il n'est pas propre à la branche : **`origin/v2` le porte déjà**
(`src/Classement/ClasseurGed.php` y rend `justifications` depuis `a8955cd`, quand
`tests/contrats/ClasseurContrat.php` y attend encore onze clés). Le correctif `8f3c7e3` (contrat documenté
et oracle étendu, aucune assertion retirée) est sur la branche depuis 01:07 ; le tip que la porte a jugé,
`c61c79e`, a été réécrit par elle à 00:59, **avant** ce correctif — d'où le même refus d'une passe à l'autre.

Ce que la porte jugera après le push : `git merge-tree --write-tree origin/v2 HEAD` rend
`fbbb2c312f6424b29e36dfcda44c39f0d5121586`, identique à `HEAD^{tree}`. Le candidat fusionné **est** donc
l'arbre mesuré vert ci-dessous ; la fusion dans `main` ne rejoue ni conflit ni résolution.

| Vérification (base `gedv2_test` recréée) | Résultat |
|---|---|
| `phpunit tests/contrats/ClasseurGedContratTest.php` | **6 tests, 39 assertions, OK** |
| `phpunit tests/contrats/ClasseurGedContratTest.php tests/php/Instantanes` | **50 tests, 243 assertions, OK** |
| `phpunit tests/php/Ui` | **121 tests, 623 assertions, OK**, 5 ignorés existants |
| `phpunit` (suite complète, base neuve) | 1646 tests, 21151 assertions ; 10 erreurs + 6 échecs **hors lot** (PyMuPDF, PDO Yii, vecteur Parité) ; **aucun échec de contrat** |
| Vérificateur UI, 3 onglets, 1440 et 1280 px, **instantané réel présent** | **0 écart** R1–R13, 6 × HTTP 200 ; captures `var/ui/instantanes-passe8-plein/` et `…-plein-1280/` |
| Captures ouvertes contre `~/maquettes-kged/captures/Instantanes.png` | même en-tête/rail, mêmes pastilles, mêmes onglets, frise + filtres, liste + volet, pied de liste ; onglet Instantanés : une ligne réelle (`applicatif · Linux · XFS`, 128 fichiers, 66,2 Ko, « Dans la rétention », menu « … ») ; onglet Revenir à un instant : sélecteur, arbre de parcours et volet « Instantané sélectionné » |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | 1 erreur **hors lot** préexistante (`Apercu/Outils.php:122`) |
| `grep -rn "DELETE FROM\|TRUNCATE" src/Instantanes` | aucune occurrence |

Nouveauté de mesure : les passes précédentes mesuraient « Instantanés » et « Revenir à un instant »
**vides** (aucun instantané dans le corpus). Un instantané applicatif réel a été pris dans l'instance de
mesure (`php tools/instantanes/prendre.php` → 128 fichiers), puis les trois onglets ont été remesurés :
0 écart aux deux largeurs, avec des lignes réelles (menu par ligne, volet renseigné, arbre de parcours).

Aucun code produit ni test n'est retouché dans cette passe : la cause est corrigée par `8f3c7e3`, présent
sur la branche ; cette passe l'établit à la révision que la porte juge et remesure le périmètre.

## Limites et demandes

- **VSS, ZFS, LVM et audit Windows** sont prouvés par les doubles de commandes et les parseurs ; ils ne
  peuvent pas être exécutés réellement sur M4 (XFS, pas de VSS, auditd non armé). Les refus de droits sont
  nommés (root/administrateur local) ; la configuration ne s'installe jamais silencieusement.
- L'audit Linux est proposé par `auditctl -w` à chaud ; la persistance `/etc/audit/rules.d/kged.rules` +
  `augenrules --load` est expliquée à l'administrateur (jamais exécutée sans son geste).
- Le journal USN et fanotify/inotify sont **détectés et annoncés** mais ne sont pas consommés comme
  source d'événements : la sortie `fsutil` ne donne que le nom de feuille, et une veille noyau exige un
  démon. Les événements viennent du relevé comparatif planifié ; ce choix est écrit dans
  `docs/instantanes.md` et reflété par les pastilles.
- Le relevé comparatif est borné (5000 fichiers par défaut) ; un fonds plus grand doit planifier un
  instantané natif ou augmenter la limite, sinon l'erreur est nommée.
- `composer audit` signale des avis PHPMailer (<7.4.0) **antérieurs au lot** ; aucune dépendance n'a été
  modifiée ici.
- Demandes : Sécurité a reçu les huit routes (fait, lignes hors secteur signalées) ; Vue d'ensemble a reçu
  la ligne Kernel et le retrait de la page « bientôt » (fait, signalé). Aucune migration ni table.

## Porte qualité (ECC)

- **TDD** : les oracles ont été écrits rouges (classes absentes), puis verts ; aucun test existant n'a été
  affaibli (les tests Ui passent inchangés).
- **Analyse statique** : 0 erreur nouvelle ; l'unique erreur PHPStan est hors secteur et préexistante.
- **php-reviewer** : `declare(strict_types=1)` partout, méthodes courtes, types de retour documentés,
  `match` fermés, aucun SQL concaténé dans le secteur.
- **security-reviewer** : aucun shell (argv passé à `proc_open`), aucun chemin client accepté sans
  `Parcours::sur`, toutes les mutations en POST sous CSRF et `application:administrer`, Twig échappe,
  aucune donnée réelle, aucun secret.
- **silent-failure-hunter** : les échecs natifs sont nommés et tracés, le repli est annoncé, les erreurs
  de restauration sont listées, les pannes d'audit/journal sont tracées dans le journal serveur ; aucun
  `catch` muet.
- **Zéro suppression** : aucune requête `DELETE FROM`/`TRUNCATE` dans `src/Instantanes/` ; la rétention
  marque, la restauration sauvegarde avant d'écrire.

Passe 7 (refus re-jugé) : le diff de la passe ne touche que ce rapport et le journal du secteur — aucun
code produit, aucun test, aucun gabarit. Le correctif jugé (`8f3c7e3`) est une **extension** de contrat
(`justifications` documentée et mesurée), sans assertion retirée ni affaiblie ; les implémentations
anonymes des bancs E2E ne passent pas par l'oracle de contrat et ne sont pas concernées. PHPStan sur
l'arbre courant : 1 erreur hors lot préexistante, aucune baseline modifiée. Aucun `catch` muet, aucun
SQL concaténé, aucune donnée réelle, aucun secret dans le diff.

Passe 8 (cause reproduite) : toujours aucun code produit, aucun test, aucun gabarit dans le diff de la
passe — le correctif est `8f3c7e3`, déjà sur la branche, et la passe 8 en établit le vert **à la révision
que la porte juge** (oracle d'`origin/v2` rouge reproduit à l'identique, arbre de fusion identique à
`HEAD^{tree}`, contrat vert sur base neuve). Le seul ajout de mesure est un instantané applicatif réel dans
l'instance de mesure, qui ne touche ni le produit ni le corpus versionné (`var/` et `tests/corpus` restent
hors dépôt) ; les trois onglets sont remesurés remplis. Aucune assertion retirée, aucun `catch` muet,
aucun SQL concaténé, aucune donnée réelle, aucun secret.

ETAT: fini
