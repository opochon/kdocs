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
| À traiter | fichier de pièce disparu pouvait rester compté | `absent_depuis` filtré dans la file et dans les compteurs ; `ATraiterBorneTest` vert |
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

## Tests et portes

- PHPUnit ciblé (oracles du lot + non-régression RecetteRc1 + métadonnées + borne À traiter) :
  **101 tests, 346 assertions, OK** (première passe), puis **38 tests, 210 assertions, OK** après les
  derniers correctifs.
- Oracles ajoutés : `CoordonneesTest`, `ATraiterJustificationsTest`, `ImportsTest` (dont
  « Importer quand même » crée un second document et refuse un fichier gardé absent),
  `SourcesTest`.
- Playwright `tests/e2e/traiter-import.spec.ts` : **4 tests, 4 passed** (18,3 s) — justification +
  zone surlignée, portée explicite, compteurs et doublons (import/ignore), sources/indicateurs/
  adresse e-mail, règle visible dans Métadonnées.
- PHPStan niveau 6 sur `src` : **0 erreur** (`php vendor/bin/phpstan analyse --memory-limit=2G`).
- `php -l` sur tous les fichiers PHP modifiés : OK ; `git diff --check` : OK.
- `ATraiterBorneTest` : **2 tests, 9 assertions, OK** ; un fichier disparu reste exclu de la file et
  des compteurs.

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

ETAT: fini
