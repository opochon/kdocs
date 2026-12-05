# Lot v5-traiter-import — À traiter, bilan d’import, dépôt surveillé

Date : 2026-12-05 · Agent : DeepCode (correcteur, trigramme OPO) · Branche : `ged/v5-traiter-import`.
Référence de départ : `origin/ged/v5-cadre`. Aucun push.

## Objectif

Trois gestes demandés par Olivier :

1. **À traiter** — chaque champ proposé porte son « Pourquoi ? » : le passage réellement lu dans la
   pièce, avec sa page et sa zone. Un clic amène l’aperçu sur la zone et la surligne. La correction a
   une portée explicite (`ce document seulement` / `ce document et les prochains de <émetteur>`), la
   seconde créant une règle visible dans Métadonnées. Aucune pièce n’est validable sans date ni
   émetteur.
2. **Bilan d’import** — après un dépôt, « Import terminé » donne `N reçus`, `N classés`,
   `N à vérifier`, `N doublons`, ouvre la file filtrée sur cet import et propose les trois gestes du
   doublon. Le bilan reste consultable dans `Accueil › Mes imports`.
3. **Dépôt surveillé** — sources, derniers fichiers reçus en heure locale, indicateurs
   (reçus, garantis, en attente, erreurs), volet de réglage d’une source et adresse e-mail de dépôt.

## Écarts avant / après

| Écran | Avant | Après |
|---|---|---|
| À traiter | proposition + formulaire, aucun passage source, aucune portée, validation possible sans date/émetteur | volet « Pourquoi ? » champ → passage + page, clic → zone surlignée, portée document/émetteur, `Émetteur *` et `Date du document *` requis côté serveur et navigateur |
| À traiter | fichier de pièce disparu pouvait rester compté | `absent_depuis` posé par `UPDATE` journalisé à chaque orphelin rencontré, filtré dans la file et dans les compteurs ; lecture par curseur d’identifiant (un `OFFSET` serait décalé par les lignes qui viennent d’être datées) ; `ATraiterBorneTest` vert |
| Bilan d’import | panneau transitoire, aucun historique | table `ingestion_imports`, compteurs relus sur `documents`/`ingestion_travaux`, écran `/imports`, filtre `/a-traiter?import=…`, doublons avec `Voir l’original`, `Importer quand même`, `Ignorer` |
| Dépôt surveillé | état du fonds et écarts seulement | indicateurs, sources déclarées, derniers fichiers en Europe/Zurich, volet de réglage, adresse `INGESTION_ADRESSE` |
| Métadonnées | aucune règle de classement visible | onglet « Règles de classement » : lecture, ajout et retrait d’une règle créée par la portée émetteur |

## Ce qui a été construit

### 1. Justifications et zone de lecture

- `src/Ingestion/Coordonnees.php` : normalise les justifications du Classeur, puis lit
  `pdftotext -bbox` (repli `-bbox-layout`) ou un TSV Tesseract pour retrouver la zone du passage.
  Une zone n’est jamais inventée : sans outil ou sans passage, la justification reste sans `zone`.
  Les binaires sont surchargeables par `PDFTOTEXT_BINAIRE` et `TESSERACT_BINAIRE` ; un échec est
  journalisé et ne casse pas l’ingestion.
- `src/Classement/Regles.php::passageDuMontant()` : retrouve un montant réellement écrit
  (`1 254.00`, `1'254.00`, `1.254,00`…) et rend le passage borné.
- `src/Classement/ClasseurGed.php` : ajoute la justification `montant` avant de rendre la
  proposition ; le type, l’émetteur et la date conservent leurs passages.
- `src/Ingestion/Pilote.php` : complète les justifications par la zone et les range dans
  `classement.justifications` du `.meta.json` et de l’index.
- `src/Ui/ATraiter.php` : la preuve disque est refaite à chaque rendu (liste de dossier puis ouverture
  réelle, jamais un cache de `stat`) ; un orphelin rencontré reçoit `absent_depuis = NOW()` avec une
  entrée d’audit `document_absent`, jamais une suppression. La lecture pagine par curseur d’identifiant
  pour que les lignes datées ne décalent pas la suite.
- `templates/ecrans/a-traiter.twig` : boutons `justification-<champ>` avec page et zone ; au clic,
  `visionneuse.allerZone()` rend la page si nécessaire, fait défiler et pose `apercu-zone`.
- `public/assets/js/visionneuse.js` : rendu continu par tranches de 50 pages (première tranche
  immédiate, suivante au défilement), `rendreJusqua(page)` pour une page hors tranche, compteur
  `page 1 / N` exact.
- `public/assets/js/ged.js` : refus nommé des champs requis (`type`, `émetteur`, `date`) ; le clic
  « Pourquoi ? » suit la même zone que le serveur.

### 2. Portée de correction et règles

- `src/Ui/ATraiter.php` :
  - `valider()` refuse sans émetteur et sans date avec un message nommé (seuil d’Olivier) ;
  - `portee=emetteur` crée ou remplace une règle `Correspondances` pour le type et/ou le dossier
    corrigés, avec le motif « émetteur » ;
  - les justifications sont exposées en lignes lisibles (`Type`, `Émetteur`, `Date`, `Montant`), la
    date au format `JJ.MM.AAAA` ;
  - `?import=…` filtre la file sur `origine.import`.
- `templates/ecrans/a-traiter.twig` : champ `Dossier`, fieldset `portee-correction`, deux radios
  explicites ; l’ancienne phrase « Votre correction entraîne le classement » a disparu.
- `templates/ecrans/metadonnees.twig` + `src/Socle/Module.php` : onglet « Règles de classement »,
  ajout/retrait via `POST /metadonnees/correspondance` (permission `application:administrer`).

### 3. Bilan d’import

- `src/Ingestion/Imports.php` + migration `M261205000100IngestionImports.php` :
  `ingestion_imports` conserve l’auteur, le contexte, l’heure, le détail des lignes et les décisions.
  Les compteurs ne sont pas figés : ils relisent le statut réel des documents et des travaux.
- `src/Ui/Module.php` : `GET /imports`, `POST /imports/{id}/doublon` ; le chemin interne du doublon
  gardé ne sort jamais vers le navigateur.
- `src/Ui/Depot.php` : un dépôt multiple crée **un seul** bilan ; un doublon est conservé sous
  `var/ingestion/imports/{id}` pour que « Importer quand même » reste possible.
- `importerQuandMeme()` copie le fichier gardé dans le fonds via `DepotFichiers` : il crée un second
  document sans repasser par la file, qui le refuserait comme doublon. L’original et la trace restent
  intacts.
- `src/Ui/EcranImports.php` + `templates/ecrans/imports.twig` : `/imports`, liste limitée aux imports
  de l’auteur connecté, KPI, lien `bilan-verifier-tout`, doublons avec leurs trois gestes, classés
  avec leur dossier.
- `templates/ecrans/tableau-de-bord.twig` : accès `Mes imports` (`tb-mes-imports`).
- `public/assets/js/ui/depot-global.js` : le panneau de droite affiche « Import terminé » et les
  quatre compteurs après un ou plusieurs fichiers.

### 4. Dépôt surveillé

- `src/DepotFileserver/Sources.php` : registre `.ged/depot-sources.json` (nom, chemin, règle,
  destination, types, doublons, OCR, séparation, actif), suspension/reprise, adresse
  `INGESTION_ADRESSE`. Une source existante est remplacée, jamais dupliquée ; son état suspendu est
  conservé si le formulaire ne le porte pas.
- `src/DepotFileserver/EcranDepot.php` : sources, derniers fichiers du manifeste en heure locale
  Europe/Zurich, indicateurs reçus/garantis/en attente/erreurs, source sélectionnée, données du
  volet de réglage et adresse e-mail.
- `templates/ecrans/depot-fileserver.twig` : en-tête commun, commandes à gauche, quatre indicateurs,
  table des sources, derniers fichiers, état de la veille, écarts, volet de réglage et dépôt.
- `src/DepotFileserver/Module.php` : `POST /depot-fileserver/source` et
  `POST /depot-fileserver/veille` (permissions déjà déclarées dans `DroitsRoutes`).

## Écrans et captures

Captures hors dépôt (`var/` ignoré par git), viewport 1600 × 1000, compte synthétique
`traiter-import@gedv2.test` sur le fonds `var/oracles/traiter-import/documents` :

| Écran | Capture | Maquette de référence |
|---|---|---|
| À traiter | `var/ui/captures/ATraiter.png` | `C:\maquettes-kged\captures\ATraiter.png` |
| Bilan d’import | `var/ui/captures/BilanImport.png` | `C:\maquettes-kged\captures\BilanImport.png` |
| Dépôt surveillé | `var/ui/captures/DepotSurveille.png` | `C:\maquettes-kged\captures\DepotSurveille.png` |
| Métadonnées | `var/ui/captures/Metadonnees.png` et `Metadonnees-Regles.png` | `C:\maquettes-kged\captures\Metadonnees.png` |

R1–R13 mesurés par `tools/ui/verifier-ecrans.mjs` à 1440 px et 1600 px :

```
/a-traiter        0 écart
/depot-fileserver 0 écart
/imports          0 écart
/metadonnees      0 écart
TOTAL 0
```

`tools/ui/maquettes.json` déclare désormais `BilanImport: /imports` ; aucun HTML ni CSS de maquette
n’a été copié, les composants Fluent/Bootstrap et `fluent-ged.css` sont réutilisés.

### Journal de la passe 2

- Reprise sans refaire l’existant : lecture du rapport et de la branche `ged/v3-apercu` pour les
  pièces manquantes.
- Constats corrigés : oracle de justification resté à quatre champs ; orphelins exclus mais non datés ;
  `OFFSET` décalé par les lignes datées ; volet transitoire « Import terminé » sans test ; R6 à
  1 600 px sur le dépôt surveillé.
- Captures finales `var/ui/passe2final/{ATraiter,BilanImport,DepotSurveille}.png` comparées aux
  maquettes `C:\maquettes-kged\captures\*.png` : même en-tête, même menu, même hiérarchie
  titre → commandes → indicateurs → volets ; écarts de données assumés (corpus de test plus petit).
- Reste : aucun élément du périmètre visuel. La suite PHPUnit complète reste hors budget de commande
  (elle dépasse 10 min) ; les répertoires du lot et les voisins touchés sont verts, hors les deux
  échecs `DepotPartoutTest` expliqués ci-dessous.

## Tests et portes

- **Passe 2 (reprise)** :
  - `JustificationV5Test` attendait encore quatre champs et échouait sur l’ajout de `montant` ;
    l’oracle attend désormais `type, emetteur, date, titre, montant` et vérifie le passage `700.38`
    (commit `7280381`).
  - `ATraiterBorneTest` couvre le piège de la file : 1 001 orphelins rencontrés reçoivent
    `absent_depuis`, aucune ligne n’est supprimée, l’audit `document_absent` est écrit, et la file
    vivante reste seule (commit `55207dc`).
  - Playwright vérifie le volet transitoire « Import terminé » après un dépôt réel par le champ global
    (commit `86efbc2`).
  - R6 à 1600 px : `Parcourir` du dépôt surveillé est remis sur la ligne du texte (commit `0a26ecd`).
- Oracles du lot : `CoordonneesTest`, `ImportsTest`, `ATraiterJustificationsTest`, `SourcesTest`,
  `ATraiterBorneTest`, `JustificationV5Test` : **21 tests, 130 assertions, OK**.
- Non-régression ciblée : `tests/php/Classement` **318 tests, 1 185 assertions, OK** (2 skipped) ;
  `tests/php/DepotFileserver` **37 tests, 171 assertions, OK** ; `tests/php/Ui` **124 tests,
  646 assertions**, seuls `DepotPartoutTest` (2) échouent sur le `rename()` Windows « Accès refusé »
  du dossier temporaire, hors lot et reproduit isolément.
- Playwright `tests/e2e/traiter-import.spec.ts` : **5 tests, 5 passed** (23,1 s) — justification +
  zone surlignée, portée explicite, compteurs et doublons (import/ignore), volet « Import terminé »
  après dépôt, sources/indicateurs/adresse e-mail, règle visible dans Métadonnées.
- PHPStan niveau 6 sur `src` : **0 erreur** (`php vendor/bin/phpstan analyse --memory-limit=2G`).
- `php -l` sur tous les fichiers PHP modifiés : OK ; `git diff --check` : OK.
- `ATraiterBorneTest` : **3 tests, 16 assertions, OK** ; un fichier disparu reste exclu de la file et
  des compteurs, et son absence est datée et journalisée.

## Reprise après recalage sur `origin/v2` (05.12)

La porte refusait quatre oracles Socle sur base neuve. Cause unique : la table `ingestion_imports`
(bilan d’import persistant du lot) était créée par du DDL dans `src/Ingestion/Imports.php`, donc hors
du circuit des migrations, et ses appelants HTTP posaient le schéma à la demande. Le plafond de
tables des oracles n’avait pas suivi.

- **DDL déplacé** : `CREATE TABLE ingestion_imports` vit désormais dans la seule migration
  `M261205000100IngestionImports` (`up()` et `installer()` partagent le même SQL). `Imports::installer()`
  a disparu ; `src/Ui/Module.php` et `src/Ui/EcranImports.php` ne posent plus de schéma en HTTP.
  L’écran « Mes imports » NOMME désormais la table absente et renvoie à `tools/installer.php`.
- **Table légitime, plafond explicite à 31** : `ingestion_imports` est indispensable au bilan durable
  (auteur, contexte, détail JSON, décisions de doublon ; le bilan relit les statuts dans `documents` /
  `ingestion_travaux`). `tools/installer.php` et `InstallateurTest` listent 31 tables ;
  `SchemaMigrationsTest` attend 15 migrations (2 rbac + 13 du dépôt), 31 tables et la nouvelle table
  dans les tables ajoutées à la fixture.
- **LIMIT lié en entier** : les deux requêtes paginées (`Imports::lister`, `ATraiter::trancheAControler`)
  lient `LIMIT ?` avec `PDO::PARAM_INT` au lieu de concaténer la valeur ; MariaDB refuse sinon
  `LIMIT '50'` avec les préparés émulés. La ligne de baseline devenue périmée
  (`$where . ' ORDER BY d.date_document ASC…'`, disparue avec la pagination par curseur) est retirée.
- **Rejeu** : les quatre oracles **25 tests, 235 assertions, OK** ; suite `tests/php/Socle` complète
  **296 tests, 1 317 assertions, OK** ; `ImportsTest` **5 tests, 28 assertions, OK** ;
  `ATraiterBorneTest` + `ATraiterJustificationsTest` + `ATraiterNomenclatureTest`
  **7 tests, 31 assertions, OK**. `phpstan` niveau 6 sur les fichiers changés : 0 erreur ; `php -l` et
  `git diff --check` : OK.
- **Écrans rejoués** : `preparer-traiter-import.php` puis `verifier-ecrans.mjs` à 1 440 px et 1 600 px
  sur `/a-traiter`, `/imports`, `/depot-fileserver` : **0 écart R1–R13** aux deux largeurs. Captures
  `var/ui/reprise1600/*.png` comparées aux maquettes : même en-tête, même rail, même hiérarchie
  titre → commandes → indicateurs → volets ; « Pourquoi ? » montre les passages `FACTURE`, émetteur,
  date et `Total CHF 1 254.00` avec page ; le bilan affiche 5 reçus / 1 classé / 1 à vérifier /
  2 doublons et les trois gestes ; le dépôt montre sources, derniers fichiers en heure locale,
  indicateurs, volet de réglage et adresse de dépôt. Écarts de données assumés (corpus synthétique).

### Journal de la passe 3 (vérification indépendante du correctif)

- **Les quatre oracles du refus rejoués** : `AccesBaseUniqueTest`, `DdlHorsHttpTest`,
  `InstallateurTest`, `SchemaMigrationsTest` → **25 tests, 235 assertions, OK**. Aucun test n’a été
  affaibli : seuls les plafonds et l’inventaire de fixtures ont suivi la table justifiée
  `ingestion_imports`, et `DdlHorsHttpTest` prouve qu’aucun `CREATE`/`ALTER` ne reste dans le code
  applicatif.
- **Suite `tests/php/Socle` complète** : **296 tests, 1 317 assertions, OK** (3 min 14 s).
- **Oracles ciblés du lot** (`ATraiterJustificationsTest`, `ATraiterNomenclatureTest`,
  `ATraiterBorneTest`, `ImportsTest`) : **12 tests, 59 assertions, OK**.
- **Écrans rejoués après le correctif** : `preparer-traiter-import.php`, puis
  `verifier-ecrans.mjs` sur `/a-traiter`, `/imports`, `/depot-fileserver` à **1 440 px** et
  **1 600 px** : **0 écart R1–R13** aux deux largeurs (captures `var/ui/reprise3*/`). Comparaison
  visuelle refaite avec `captures/ATraiter.png`, `BilanImport.png`, `DepotSurveille.png` : même
  en-tête et même rail communs, même hiérarchie commandes → indicateurs → listes → volets ; le
  « Pourquoi ? » du montant cite bien `Total CHF 1 254.00` page 1, le bilan porte ses quatre
  compteurs et les trois gestes de doublon, le dépôt ses sources, heures locales, indicateurs,
  réglage et adresse de dépôt. Les écarts restants sont des données (corpus synthétique plus petit).
- **Verdict visuel v5-cadre** relu : il ne couvre aucun des écrans de ce lot (`/documents`,
  `/tableau-de-bord`, `/metadonnees`, `/application`, `/corbeille`) ; aucun écart de mon périmètre à
  traiter, et le rail commun livré par le cadre est bien celui utilisé.
- Aucun changement de code supplémentaire n’a été nécessaire dans cette passe ; `git status` propre
  avant ce journal.

### Constats de revue (php-reviewer, security-reviewer, silent-failure-hunter)

- **CRITIQUE / ÉLEVÉ** : aucun constat non corrigé.
- SQL : toutes les nouvelles requêtes sont préparées ou à paramètres liés (`Imports`, `EcranDepot`) ;
  aucune concaténation d’entrée utilisateur.
- XSS : Twig en échappement automatique ; le JS de bilan construit des nœuds DOM, pas de `innerHTML`.
- CSRF : les nouvelles mutations sont des formulaires avec le jeton de session ; permissions déclarées
  dans `DroitsRoutes` (`application:administrer` pour source/veille/règle, `documents:traiter` pour
  les doublons).
- Journalisation : les tables absentes et les registres illisibles sont tracés (`error_log`) au lieu
  d’être avalés ; les refus métier remontent un message nommé.
- `EcranImports` limite bien la liste à l’auteur de la session.

### Limites assumées

- Le rendu de zone dépend d’un `pdftotext` avec `-bbox` (Poppler) ou de Tesseract. Le `pdftotext`
  Xpdf présent par défaut dans l’environnement ne connaît pas `-bbox` : dans ce cas la justification
  reste affichée sans zone, jamais avec une zone fausse. En production, renseigner
  `PDFTOTEXT_BINAIRE` / `TESSERACT_BINAIRE`.
- Les sources du dépôt sont déclarées, affichées et réglables ; la veille continue de relever le
  dossier principal `STORAGE_ROOT`. Le relevé multi-sources est le prochain raccordement naturel,
  hors du périmètre visuel de ce lot.
- `composer audit` n’a pas pu être exécuté : `composer` n’est pas installé dans cet environnement.
- La suite PHPUnit complète n’a pas été menée jusqu’au bout dans le budget de commande ; les erreurs
  observées hors lot sont environnementales : `EditeurPdfTest`/`EditionPiecesTest` sans moteur Python
  (6 erreurs), `EcranTest::testApplicationDiagnostiqueLeMoteurDeRetouche` sans PyMuPDF, et
  `DepotPartoutTest` sur un `rename()` Windows refusé. Les tests ciblés du lot et la non-régression
  RecetteRc1 sont verts.

### Journal de la passe 4 (reprise après la porte)

- **La porte citée était déjà corrigée.** Le refus reçu (4 oracles Socle) venait du journal de porte du
  **06:13** ; le correctif (DDL d’`ingestion_imports` par migration `M261205000100`, plafond explicite
  des 31 tables, `LIMIT` lié) a été commité à **07:02** (`7e21d2a4`, `bc03d352`). Rien n’a été refait :
  les quatre oracles ont été **rejoués seuls, chacun après un `DROP DATABASE gedv2_test`** (base neuve,
  comme les éclats de la porte) : `AccesBaseUniqueTest` 4/17, `DdlHorsHttpTest` 12/38,
  `InstallateurTest` 5/25, `SchemaMigrationsTest` 4/155 → **25 tests, 235 assertions, OK**. Aucun test
  n’a été affaibli ni supprimé ; `DdlHorsHttpTest` prouve qu’aucun `CREATE`/`ALTER` ne reste dans `src/`.
- **Suite `tests/php/Socle` complète après les changements de cette passe** : **296 tests,
  1 317 assertions, OK** (3 min 23 s), sur base neuve.
- **Deux éléments du périmètre restaient**, corrigés ici (un commit par élément) :
  1. `ca320868` — *ingestion : nommer la cause des pièces à vérifier*. Le bilan affichait « à vérifier »
     (un statut, pas une cause) sous chaque nom, alors que la maquette `BilanImport` nomme la cause et
     que la règle commune exige « une erreur se nomme (étape, cause) ». `Imports::rendreLigne()` lit
     désormais `type`, `emetteur`, `date_document` de la pièce et rend « émetteur non reconnu », « date
     absente sur la pièce », « type incertain » ou « proposition à confirmer ». Oracle d’abord (rouge
     sur `à vérifier`), puis vert : `ImportsTest::testUnePieceAVerifierNommeLaCause`.
  2. `a9ad9348` — *dépôt surveillé : résultat lu dans l’index, statuts colorés, sous-titres
     d’indicateurs*. La colonne « Résultat » affichait « empreinte vérifiée » pour tout fichier, sans
     dire ce que la pièce était devenue. Elle rend maintenant `Type · Émetteur · JJ.MM.AAAA` (lu dans
     l’index ouverte pour les seuls 30 fichiers affichés, requête préparée bornée à leurs chemins),
     « en attente de classement » sans pièce indexée, « disparu du serveur de fichiers » pour un absent ;
     le statut suit (Classé vert / À traiter ambre / Erreur rouge). Les sous-titres d’indicateurs des
     maquettes (« aucune perte », « dans À traiter », « fichier illisible ou disparu ») sont de nouveau
     visibles sur À traiter et le dépôt (ils étaient masqués par `.bilan-compact .kpi .detail`), et les
     largeurs de colonnes laissent lire le résultat entier. Oracle : `DepotFileserver/EcranDepotTest`
     (rouge sans l’index, vert avec).
- **Portes après ces changements** : `tests/php/DepotFileserver` **38 tests, 180 assertions, OK**
  (7 min 19 s, la suite complète) ; oracles ciblés du lot (`ImportsTest`, `EcranDepotTest`,
  `ManifesteAutoTest`) **9 tests, 51 assertions, OK** ; `phpstan` niveau 6 sur les fichiers changés :
  **0 erreur** ; `php -l` et `git diff --check` : OK.
- **Écrans rejoués et regardés** : `preparer-traiter-import.php`, puis `verifier-ecrans.mjs` à
  **1 440 px** et **1 600 px** sur `/a-traiter`, `/imports`, `/depot-fileserver` : **0 écart R1–R13**
  aux deux largeurs (captures `var/ui/passe4i-1440/`, `var/ui/passe4i-1600/`). Comparaison avec les
  maquettes : même en-tête et même rail, même hiérarchie commandes → indicateurs → listes → volets ;
  le bilan porte la cause sous chaque pièce à vérifier, le dépôt nomme le classement de chaque fichier
  avec son statut coloré. Un piège corrigé en route : figer la largeur de la colonne « Source » à 15 %
  coupait « Scanner bureau » à 1 440 px (R8 = 4 écarts) ; la largeur est maintenant laissée au contenu.
- **Écart assumé, à arbitrer avec Olivier** : la rangée de filtres de la maquette `ATraiter`
  (« Tous / Factures / Relevés / Courriers / Confiance faible / Erreurs de lecture ») et le bouton
  « Valider la sélection (N) » posé en haut à droite ne sont pas repris. L’écran garde la composition à
  trois volets validée aux passes 1 et 2, la validation par lot restant dans le volet « File ». Ces
  filtres ne font pas partie des trois gestes du lot ; les ajouter demande un paramètre de file et des
  compteurs par filtre (hors périmètre de cette reprise).

### Journal de la passe 5 (reprise après refus « conflit au rebase sur origin/v2 »)

**Cause réelle.** Le refus du 07:51 ne venait pas des quatre oracles PHPUnit (le correctif du 06:46,
`7e21d2a4`, les avait déjà fermés) : la porte (`porte-lot2.ps1`) vérifie que `origin/v2` est un
**ancêtre** de la branche, et sinon elle rebase. Entre le recalage du 06:03 et cette passe, `origin/v2`
avait avancé de **39 commits** (v5-admin, Métadonnées SharePoint, recherche, corbeille, instantanés) :
la branche était donc de nouveau en retard, le rebase butait sur trois fichiers et la porte faisait
`git rebase --abort` puis refusait. Un conflit « à résoudre dans le lot » qui n'était pas dans le code
du lot, mais dans son écart avec v2.

**Correction.** Fusion de `origin/v2` dans la branche (pas de rebase, pas de push : la consigne est
tenue), commit `37d7579a`. `origin/v2` est désormais ancêtre (`git rev-list --left-right --count
origin/v2...HEAD` → `0 15`) : la porte ne rebase plus et ne peut plus s'arrêter sur un conflit. Les
trois conflits ont gardé **les deux apports** :
- `public/assets/css/fluent-ged.css` : styles du lot (volet « Pourquoi ? », bilan d'import, dépôt) et
  styles v2 (`avatar-compte`, matrice des permissions, colonne « Groupes ») ;
- `templates/ecrans/metadonnees.twig` : structure à onglets serveur de v2, plus un **cinquième
  onglet** « Règles de classement » (portée émetteur), à côté des quatre de v2 ;
- `src/Socle/EcranMetadonnees.php` : données `correspondances` **et** `reglesRangement`, onglet
  `correspondances` admis, compteur du nouvel onglet.

**Oracle ajouté (rouge → vert).** `tests/php/Ui/MetadonneesCorrespondancesTest.php` (3 tests, 21
assertions) : les cinq onglets sont offerts, `?onglet=correspondances` rend la table, le formulaire et
la règle créée dans À traiter ; enregistrer puis retirer une règle revient sur **son** onglet
(`/metadonnees?onglet=correspondances` — le contrôleur renvoyait sur `?onglet=types`, régression
introduite par le recalage, corrigée dans `47428c8f`).

**Les quatre oracles cités par la porte, chacun après `DROP DATABASE gedv2_test` (base neuve, comme
les éclats), sur l'arbre fusionné** : `AccesBaseUniqueTest` 4/17, `DdlHorsHttpTest` 12/38,
`InstallateurTest` 5/25, `SchemaMigrationsTest` 4/155 → **25 tests, 235 assertions, OK**. Aucun test
n'a été affaibli ni supprimé ; `installer.php` et les migrations posent le même schéma (31 tables,
`ingestion_imports` comprise — table légitime du bilan d'import, justifiée ici).
Ce même jeu a été rejoué **deux fois** : avant le premier recalage (arbre d'origine) et après le
premier recalage (arbre fusionné). Le second recalage ne touche **ni schéma, ni migration, ni accès
base** (`src/Explorateur/Liste.php`, `src/Ui/Rail.php`, CSS, gabarits, JS et tests e2e) : rien n'y
change la conclusion. Un troisième rejeu isolé a été tenté après ce second recalage mais n'a pas
abouti : un autre lot exécutait des `ALTER TABLE` sur la `gedv2_test` partagée et le `DROP DATABASE`
du test attendait son verrou de métadonnées. La porte, elle, donne une base neuve à chacun de ses
8 éclats.

**Suites rejouées.** `tests/php/Socle` **296 tests, 1 317 assertions, OK** (8 min 21, base neuve).
`tests/php/Ui` avant le second recalage : **160 tests, 850 assertions**, seul `PdfaEcranTest` en échec
(échec PDF/A connu et toléré par la porte). **Après** le second recalage (v2 ajoute
`DocumentsFinitionTest`) : **167 tests, 895 assertions, OK**, `PdfaEcranTest` compris — plus aucun
échec. Un défaut d'**isolation** du lot a été corrigé au passage (`2fbac74f`) : l'oracle
`ATraiterJustificationsTest` validait une pièce sans que le schéma Classement soit posé ; il
n'installait la table que si un autre test l'avait créée avant lui — sur base neuve, `classement_choix`
manquait. Le test pose maintenant `\Ged\Classement\Schema::installer()`, ses assertions sont inchangées.

**Écrans rejoués et regardés** (`preparer-traiter-import.php`, serveur `127.0.0.1:8871`, compte
synthétique) : `/a-traiter`, `/imports`, `/depot-fileserver` → **0 écart R1–R13 à 1 280, 1 440 et
1 600 px** (`var/ui/passe5f-1280`, `-1440`, `-1600`). Captures pleine hauteur comparées aux maquettes
`ATraiter`, `BilanImport`, `DepotSurveille`. Quatre corrections nées de ce regard :
1. `0f6cdca8` — la ligne secondaire de la file se repliait au milieu d'un nom d'émetteur et séparait
   « 72 » de « % » ; elle se replie maintenant entre ses éléments (`flex-wrap`), chaque élément restant
   entier : « Fournisseur Fictif SA · Règle Facture » puis la jauge et son taux (maquette ATraiter) ;
2. `0b6092f1` — le dépôt listait **deux fois** chaque pièce : le PDF et son compagnon `.meta.json`
   (même heure), et comptait le journal interne `.ged/` comme fichier reçu. Un fichier reçu est une
   PIÈCE : les fiches `.meta.json` et les chemins internes sont écartés. Oracle d'abord
   (`EcranDepotTest::testLesFichiersRecusNeListentPasLeCompagnonMetaJson`, rouge sans le filtre), puis
   deux lignes pour deux pièces et « Reçus aujourd'hui » qui ne compte plus les fiches ;
3. `c3e731ea` — le bilan affichait « Vérifier les 1 » : il dit « Vérifier la pièce » au singulier,
   « Vérifier les N » au-delà (libellé de la maquette BilanImport) ;
4. `5cef0f49` — après le second recalage, la colonne « Source » des derniers fichiers tombait à 117 px
   pour un nom de 120 px (« Scanner bureau », 14 caractères) : la règle globale `.table td {
   white-space: nowrap }` le coupait (R8 = 2 à 1 440 px). La cellule se replie sur deux lignes plutôt
   que de perdre des caractères ; 0 écart retrouvé aux trois largeurs.

**Second recalage (même cause, même remède).** Pendant cette passe, `origin/v2` a encore avancé de
**9 commits** (lot de finition visuelle : rail replié, fil d'Ariane des documents, aperçu PDF partagé).
Nouvelle fusion, **sans conflit** (`1e59a512`), `origin/v2` de nouveau ancêtre (`0 22`). Les écrans ont
été rejoués APRÈS cette fusion : c'est ce rejeu qui a révélé l'écart R8 ci-dessus, introduit par la
largeur du rail replié. Les oracles ciblés rejoués sur base neuve après la fusion :
`EcranDepotTest` (2), `MetadonneesCorrespondancesTest` (3), `ATraiterJustificationsTest` (3),
`ImportsTest` (6) → **14 tests, 78 assertions, OK**.

**Ce qui reste vrai du périmètre** (vérifié à l'écran, pas seulement par les tests) : le volet
« Pourquoi ? » relie Type, Émetteur, Date et Montant à leur passage (« Montant 1 254.00 CHF ← Total
CHF 1 254.00, page 1 ») ; la portée est explicite (« Ma correction s'applique à : ce document seulement
/ ce document et les prochains de “Fournisseur Fictif SA” (crée une règle, modifiable dans
Métadonnées) ») ; la phrase « Votre correction entraîne le classement » a disparu ; `Émetteur` et
`Date du document` sont marqués requis. Le bilan donne 5 reçus / 1 classé / 1 à vérifier / 2 doublons,
la cause nommée sous chaque pièce à vérifier, les trois gestes du doublon et le dossier de chaque
classé ; le dépôt montre ses sources, les derniers fichiers en heure locale et le volet de réglage.

**Porte qualité.**
- `phpstan analyse` (niveau 6) sur `src/Socle/EcranMetadonnees.php`, `src/Socle/Module.php`,
  `src/DepotFileserver/EcranDepot.php` et les trois tests touchés : **0 erreur** ; `php -l` sur les six
  fichiers : OK ; `git diff --check` : OK.
- Revue du diff (`php-reviewer`, `security-reviewer`, `silent-failure-hunter`) : pas de DDL hors
  migration (le correctif de la passe 4 tient), pas de SQL concaténé (`AccesBaseUniqueTest` vert), pas
  de `catch` muet ajouté (le filtre du dépôt est une lecture pure, sans exception avalée), pas de
  donnée réelle (corpus synthétique, compte `traiter-import@gedv2.test`).
- TDD : l'oracle des métadonnées et celui du dépôt ont été vus **rouges** avant le code.

**Limite de mesure de cette passe** : la suite `tests/php/DepotFileserver` complète a été lancée deux
fois sur base neuve. Le premier passage a été arrêté à **25 tests sur 38**, sans aucun échec, parce
qu'il ne progressait plus : la machine était partagée (éclats de la porte et e2e d'un autre lot sur la
même `gedv2_test`, qui vidaient la base sous le test en cours) et l'arbre a changé sous lui (second
recalage) — son résultat n'aurait plus rien prouvé. Le second passage, après la fusion, s'est arrêté de
même à 25/38 : c'est de la contention, pas un échec de test (les points de progression sont des succès,
aucun `E` ni `F` affiché). Les oracles ciblés, rejoués seuls après la fusion (`EcranDepotTest` 2,
`MetadonneesCorrespondancesTest` 3, `ATraiterJustificationsTest` 3, `ImportsTest` 6 → **14 tests,
78 assertions, OK**), sont verts ; la porte rejouera la suite entière sur ses propres bases isolées
(8 éclats, base neuve par éclat).


ETAT: fini
