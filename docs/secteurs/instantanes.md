# Secteur INSTANTANÉS — états datés de la bibliothèque et traçabilité « qui a fait quoi »

Agent : DeepCode · Juge : à désigner · Lot en cours : v5-instantanes

## Mission
Donner à l'administrateur un état de la bibliothèque à un instant t, savoir qui a modifié, ajouté,
renommé, déplacé ou supprimé un fichier directement dans le système de fichiers (partage, Explorateur),
et restaurer un fichier ou un dossier à son emplacement d'origine. Les mécanismes système et leurs
références officielles sont décrits dans `docs/instantanes.md`.

## Chemins (seuls modifiables par ce secteur)
- `src/Instantanes/`
- `tests/php/Instantanes/`
- `templates/ecrans/instantanes.twig`
- `public/assets/css/instantanes.css`
- `public/assets/js/ui/instantanes.js`
- `tools/instantanes/`
- `docs/instantanes.md`, `docs/secteurs/instantanes.md`, `docs/rapports/lots/v5-instantanes.md`

## Contrats et dépendances
- Lecture du fonds par le chemin configuré `STORAGE_ROOT` ; les instantanés vivent hors du fonds dans
  `INSTANTANES_ROOT` (défaut `var/instantanes`) pour ne jamais polluer la bibliothèque.
- Journal d'audit : `Ged\Securite\JournalAudit` (ajout seul), fichier `SECURITE_DOSSIER/audit.ndjson`.
- Restauration d'un document indexé : `Ged\Socle\DepotFichiers::remplacerContenu()` crée une nouvelle
  version (aucun écrasement silencieux). Si le fichier n'est pas indexé, sauvegarde locale puis écriture
  atomique.
- Aucun `DELETE` SQL sur une donnée utilisateur ; la rétention marque, elle n'efface pas.

## Demandes aux autres secteurs
- **Sécurité (DroitsRoutes)** : les routes du secteur sont déclarées `application:administrer` :
  `POST /instantanes/prendre`, `POST /instantanes/relever`, `POST /instantanes/retention`,
  `POST /instantanes/planifier`, `POST /instantanes/restaurer`, `POST /instantanes/audit/configurer`,
  `GET /instantanes/fichier`, `GET /instantanes/rapport.csv`. Modification hors secteur, signalée.
- **Vue d'ensemble (Kernel)** : `Instantanes` ajouté à la liste des modules ; la page « bientôt »
  `/instantanes` retirée de `src/Ui/Module.php` au profit de la vraie route. Lignes hors secteur,
  signalées.
- **Socle** : aucun schéma en base ; `src/Instantanes/Schema.php` est volontairement vide.

## Journal du lot v5-instantanes (05.12.2026)
- Démarrage : lecture de `AGENTS.md`, du rapport v5-cadre, de `docs/ui/REGLES-ECRANS.md`, de la maquette
  `Instantanes.dc.html` et de `captures/Instantanes.png`.
- Décision d'architecture : adaptateurs système derrière un exécuteur injectable (aucun shell, argv
  passé à `proc_open`), repli applicatif toujours disponible, registre et manifestes dans
  `INSTANTANES_ROOT`, page en trois onglets (Qui a fait quoi / Revenir à un instant / Instantanés).
- Références officielles citées dans `docs/instantanes.md` (VSS/WMI, USN, 4663/4660, SACL, Btrfs, ZFS,
  LVM, auditd, fanotify/inotify).

## Mesures et clôture (05.12.2026)

- `php vendor/bin/phpunit tests/php/Instantanes` : **39 tests, 177 assertions, OK**.
- `php vendor/bin/phpunit tests/php/Ui` : **121 tests, 623 assertions, OK** (5 ignorés existants).
- PHPStan niveau 6 : 0 erreur nouvelle ; seule reste `Apercu/Outils.php:116`, hors secteur et
  préexistante. Aucune baseline modifiée.
- Vérificateur UI R1–R13 : **0 écart** sur `/instantanes` et ses deux onglets, à 1280 et 1440
  (9 × HTTP 200). Captures `var/ui/instantanes-final/` et `var/ui/instantanes-1280/`.
- Flux HTTP réel avec `mesure-ecrans@gedv2.test` : instantané créé, rétention enregistrée, parcours d'un
  instantané (53 fichiers) ; page connectée en 74–94 ms (seuil 1,5 s).
- Intégration Linux réelle M4 : détection XFS, instantané applicatif, restauration octet pour octet.
- Suite complète : 1620 tests, 21007 assertions ; 10 erreurs + 7 échecs hors lot (PyMuPDF absent, PDO
  étranger Yii, vecteurs Parité, contrat Classeur). Aucun test Instantanés en échec.
- `composer audit` : avis PHPMailer antérieurs au lot, aucune dépendance touchée.

### Passe 2 du correcteur (05.12.2026)
- Relecture de `captures/Instantanes.png` : le champ « Fichier, dossier, personne… » manquait alors que
  `recherche_texte` était déjà calculé et filtré. Ajout d'un `input-group` champ + « Filtrer » (R1), qui
  conserve les filtres courants par champs cachés. Oracle rouge puis vert
  (`testLeFiltreTexteEstRenduEtConserveLesAutresFiltres`).
- Chemin long du volet de détail replié (`instantanes-chemin`, `overflow-wrap: anywhere`), plus de texte
  coupé au bord du volet.
- Rejeu : `tests/php/Instantanes` 40 tests / 182 assertions OK ; `tests/php/Ui` 121 / 623 OK (5 ignorés) ;
  vérificateur 0 écart sur trois onglets à 1280 et 1440 ; PHPStan inchangé (1 erreur hors lot).

### Passe 3 du correcteur — rejeu (05.12.2026)
- Aucun élément fonctionnel restant : pas de code ajouté, la porte est rejouée sur l'arbre courant.
- `tests/php/Instantanes` 40 tests / 182 assertions OK ; `tests/php/Ui` 121 / 623 OK (5 ignorés) ;
  `Socle\CorbeilleTest` 5 tests / 27 assertions OK (aucun `DELETE`/`TRUNCATE` dans `src/Instantanes`).
- Vérificateur UI : **0 écart R1–R13** sur les trois onglets à 1280 et 1440 (6 × HTTP 200), captures
  `var/ui/instantanes-passe3/` et `var/ui/instantanes-passe3-1280/` comparées à `captures/Instantanes.png`.
- PHPStan : seule reste `Apercu/Outils.php:116`, hors secteur et préexistante. Aucun testid, route,
  `name` ni action POST modifié pendant la passe.

### Passe 4 du correcteur — rejeu et comparaison visuelle (05.12.2026)
- Aucun élément fonctionnel restant : pas de code ajouté, porte rejouée sur l'arbre `0bda889` propre.
- `tests/php/Instantanes` + `tests/php/Ui` + `Socle\CorbeilleTest` : **166 tests / 832 assertions OK**,
  5 ignorés existants ; PHPStan : seule reste `Apercu/Outils.php:116`, hors secteur.
- Vérificateur UI : **0 écart R1–R13** sur les trois onglets à 1280 et 1440 (6 × HTTP 200), captures
  `var/ui/instantanes-passe4/` et `var/ui/instantanes-passe4-1280/`.
- Comparaison ouverte avec `~/maquettes-kged/captures/Instantanes.png` : en-tête/rail, pastilles,
  onglets, filtres + frise, liste + volet, pied de liste identiques ; le compteur d'instantanés du
  troisième onglet est rendu par le gabarit dès que le registre n'est pas vide (corpus de mesure vide).
- Mesure Playwright relancée avec `PLAYWRIGHT_BROWSERS_PATH=$HOME/.cache/ms-playwright` (révision 1243) ;
  aucun fichier du dépôt modifié pour l'environnement.

### Passe 5 du correcteur — surveillance continue planifiée (05.12.2026)
- Trou fonctionnel restant : la surveillance était dite « continue » mais aucun travail ne la relançait ;
  `tools/instantanes/relever.php` n'était référencé que par la documentation. Oracle rouge ajouté dans
  `PlanificationTest` (cron Linux, tâche `schtasks` Windows, retrait en mode manuel), puis vert.
- « Poser la tâche » planifie désormais le relevé comparatif toutes les cinq minutes avec l'instantané :
  Linux `*/5 * * * * … relever.php` + marqueur `# K-GED instantanes surveillance` ; Windows tâche
  `GED\<base>-surveillance` (`/SC MINUTE /MO 5`). « Arrêter la planification » retire les deux.
- Pastilles honnêtes : elles nomment le relevé comparatif réellement employé et signalent USN/inotify
  comme disponibles, sans faire croire à une veille noyau qui n'existe pas (oracle
  `testLinuxAvecInotifyAnnonceLeReleveCompareEtNonUneVeilleActive`).
- Rejeu : `tests/php/Instantanes` + `tests/php/Ui` + `Socle\CorbeilleTest` **170 tests / 854
  assertions OK** (5 ignorés) ; PHPStan : seule reste `Apercu/Outils.php:116`, hors secteur ; vérificateur
  UI **0 écart R1–R13** sur les trois onglets à 1440 et 1280 (captures `var/ui/instantanes-passe5*`).
- Commits : `e19fb7a` (planification du relevé), `a5c9633` (libellés des pastilles).

### Passe 6 du correcteur — contrat Classeur (05.12.2026)
- Refus de porte : `Ged\Tests\Contrats\ClasseurGedContratTest`. Cause hors secteur : `a8955cd` a ajouté
  `justifications` à `ClasseurGed::proposer()` sans étendre le contrat partagé ni son oracle.
- Correctif `8f3c7e3` : `src/Contrats/Classeur.php` documente la douzième clé, `tests/contrats/ClasseurContrat.php`
  la mesure explicitement. Extension seulement : les onze clés d'origine gardent ordre et sens ; aucune
  assertion retirée. Vérifié vert sur base `gedv2_test` recréée.
- Mesures : `tests/contrats` + `Instantanes` + `Ui` + `CorbeilleTest` + `Classement` = **498 tests,
  2104 assertions OK** (6 ignorés) ; vérificateur UI **0 écart** sur les trois onglets à 1280 et 1440 ;
  PHPStan : seule reste `Apercu/Outils.php:122`, hors secteur.

### Passe 7 du correcteur — refus re-jugé (05.12.2026)
- Le refus ne nomme qu'une classe, sans méthode. Reproduit sur `c61c79e` (tip poussé avant correctif) :
  l'oracle y attend **11 clés** alors que `ClasseurGed` en rend **12** (`justifications`). L'échec est
  celui de cette révision, pas de l'arbre courant.
- Sur l'arbre courant : contrat seul **6 tests / 39 assertions OK** ; après `ApprentissageTest`
  **11 / 59 OK** ; après `InstallateurTest` + `SchemaMigrationsTest` et après cinq bancs Classement/OCR/
  Sécurité, contrat toujours vert. Aucun code retouché : le correctif `8f3c7e3` était déjà sur la branche.
- Périmètre rejoué : **498 tests / 2104 assertions OK** (6 ignorés), UI **0 écart** aux deux largeurs
  (captures `var/ui/instantanes-passe7*`), PHPStan inchangé, aucune suppression SQL dans le secteur.

### Passe 8 du correcteur — cause reproduite à la révision jugée (05.12.2026)
- Le message exact de la porte est reproduit : oracle d'`origin/v2` (11 clés) contre implémentation
  courante (12 clés) → `testUnePropositionRespecteLaFormeDuContrat` échoue sur
  `9 => 'justifications'`. **`origin/v2` porte déjà cette incohérence** : le correctif est donc bien
  partagé, pas propre au lot.
- La porte juge `c61c79e`, réécrit par elle à 00:59, avant le correctif `8f3c7e3` (01:07) : le refus
  répété vient de cette révision, pas de l'arbre courant. `git merge-tree --write-tree origin/v2 HEAD`
  rend `fbbb2c3`, identique à `HEAD^{tree}` : le candidat fusionné est l'arbre vert mesuré.
- Périmètre remesuré : contrat seul **6 tests / 39 assertions OK** ; contrat + Instantanes **50 / 243 OK** ;
  Ui **121 / 623 OK** (5 ignorés) ; suite complète sur base neuve : 1646 tests, seuls les échecs hors lot
  connus. UI **0 écart R1–R13** aux deux largeurs, cette fois **onglets remplis** (instantané applicatif
  réel de 128 fichiers pris dans l'instance de mesure) : captures `var/ui/instantanes-passe8-plein*`.

### Demandes confirmées
- **Sécurité** : huit routes `application:administrer` déclarées ; `GET /instantanes` était déjà déclarée.
- **Contrats partagés (Vue d'ensemble)** : l'oracle `tests/contrats/ClasseurContrat.php` et la
  documentation `src/Contrats/Classeur.php` sont étendus à `justifications` (`8f3c7e3`) pour suivre
  `a8955cd` ; fichier hors secteur, signalé. Aucun autre contrat touché.
- **Vue d'ensemble / Kernel** : module `Instantanes` enregistré ; page « bientôt » retirée de `Ui\Module`.
- **Aucune** migration, aucun schéma, aucune donnée métier modifiée par le lot.

### Passe 9 — mémoire de la suite complète (07.12.2026)
- Constat mesuré : `FusionTest::testLeJournalVolumineuxEstLuParLaFinEtBorne` faisait passer l'arène
  PHP de 56,6 à 86 Mo (+29,4 Mo) alors que l'usage réel redescendait à 49 Mo. Cause : jusqu'à quatre
  copies des 5 000 événements (journal, index, carte, liste décorée) et une lecture du NDJSON bornée
  en lignes seulement — une ligne géante faisait lire tout le fichier.
- Correctif : `Fusion::retenus()` fait une seule passe et rend la liste non décorée ; `decorer()` ne
  pose `details`/`regroupes`/`libelle` que sur la page réellement rendue ; `dernieresLignes()` borne
  aussi les octets (4 Mo) ; chaque ligne brute est libérée après décodage.
- Oracle ajouté : `FusionTest::testUnJournalDontLaDerniereLigneDepasseLaBorneNEstJamaisChargeEntier`
  (journal de 20 Mo sur une seule ligne : aucun faux événement, arène < 12 Mo).
- Aucun test affaibli : les 56 tests d'Instantanes restent verts (2 ignorés). Rapport complet :
  `docs/rapports/v5-phpunit-memoire.md`.
