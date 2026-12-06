# v5-destruction — destruction contrôlée des documents

Date : 06.12.2026 · Trigramme : OPO · Secteur : Archivage · Branche : `ged/v5-destruction`

## But du lot

1. Durées de conservation par type de document (nomenclature des Métadonnées) et liste « à détruire »
   des pièces échues — **proposition**, jamais destruction automatique.
2. Destruction en lot par un **administrateur**, avec confirmation explicite et motif ; les pièces sous
   **gel juridique** sont exclues automatiquement. Les fichiers quittent le fonds, la ligne d'index est
   marquée détruite et l'empreinte est gardée.
3. **Procès-verbal PDF** : liste, empreintes SHA-256, date Europe/Zurich, auteur, motif ; journal
   d'audit **chaîné**.
4. Écran Archives : onglet **« À détruire »** dans le cadre transposé (même en-tête, même rail, même
   composition que la maquette validée).
5. Tests : gel respecté, rien sans confirmation, PV complet, aucun `DELETE` SQL (CorbeilleTest).

## Écran et composition

| Écran | Route | État |
|---|---|---|
| Archives (inchangé) | `/archives` | 0 écart R1–R13 à 1280 et 1440 |
| Archives · À détruire (nouvel onglet) | `/archives?onglet=destruction` | 0 écart R1–R13 à 1280 et 1440 |

- Le quatrième onglet est posé **côté serveur** dans le cadre transposé des Archives : l'en-tête, le
  rail et les onglets restent ceux de `/archives` (R10/R11). L'onglet actif est « À détruire ».
- Le corps de l'onglet est un partiel Bootstrap/Fluent (`templates/maquette/partiels/archives-destruction.twig`) :
  barre de proposition, table sans saisie ni pile de boutons, modale de confirmation (motif obligatoire
  + case à cocher), section repliable « Durées de conservation par type », table des procès-verbaux avec
  bouton PDF. Aucun HTML de maquette recopié, aucun style en ligne ajouté (règle localisée pour l'état
  actif de l'onglet).
- Comparaison visuelle : `var/ui/destruction-1440.png` et `var/ui/destruction-apres-1440.png` comparées à
  `C:\maquettes-kged\captures\Archives.png` (1600 × 1000) : même en-tête bleu, même rail avec Administration,
  même titre « Archives », mêmes onglets, table à colonnes et volet remplacés par la composition
  Destruction demandée. Les libellés et dates suivent la maquette (JJ.MM.AAAA).
- `tools/ui/maquettes.json` conserve `Archives → /archives` (l'onglet est une variante de la même route) ;
  aucun nouvel écran de référence n'est inventé.

### Écarts avant / après (verifier-ecrans.mjs)

| Écran | Avant | Après 1440 | Après 1280 |
|---|---:|---:|---:|
| `/archives` | 0 | 0 | 0 |
| `/archives?onglet=destruction` | 2 (R10 en-tête/menu, écran complet hors cadre) | **0** | **0** |

## Comportement produit

- **Proposition seulement** : `Destruction::aDetruire()` lit les documents vivants dont l'échéance est
  atteinte (échéance du scellement si présent, sinon date du document + durée du type). Elle n'écrit ni
  fichier ni ligne.
- **Durées par type** : `Retention` normalise les clés (« Facture » = « facture ») ; la liste des types
  vient de `Nomenclature` (Métadonnées) et des types réellement présents dans l'index. La modification
  est un acte tracé (`archivage.durees_conservation`).
- **Confirmation + motif** : le service refuse sans `confirmation` explicite (« confirmation explicite
  absente ») et sans motif de 3 caractères au moins. La modale ajoute une case à cocher obligatoire.
- **Gel juridique** : une pièce `meta.gel_juridique = true` est proposée avec le drapeau mais
  `detruisible = false`, sa case est désactivée, et le service l'exclut même si l'identifiant est forgé
  dans le POST. La raison est nommée dans `exclus`.
- **Destruction** : le fichier, son `.meta.json`, ses versions et ses justificatifs de scellement sont
  effacés ; la ligne d'index reste, porte `supprime_le`, `supprime_par`, `absent_depuis` et
  `meta.destruction` (PV, date, auteur, motif, empreinte). La colonne `empreinte` n'est jamais touchée.
- **PV** : `.archivage/destructions/<PV>/pv.json` + `pv.pdf`. PDF A4 autonome (Helvetica Type1, sans
  dépendance), vérifié avec `pdfinfo` et `pdftotext` en recette.
- **Journal** : une entrée chaînée `archivage.destruction` par pièce (`JournalAudit`, champ `precedent`)
  et une entrée de lot dans `.archivage/journal.ndjson`.
- **Zéro `DELETE` SQL** : uniquement des `UPDATE` et des suppressions de fichiers dans le seul service
  de destruction. `CorbeilleTest` et le garde de `ScellementTest` (précisé, pas affaibli) le vérifient.

## Routes et droits

| Méthode | Route | Permission |
|---|---|---|
| GET | `/archives?onglet=destruction` | `archivage:consulter` + revérification administrateur dans la route |
| POST | `/archives/destruction` | `application:administrer` |
| POST | `/archives/durees` | `application:administrer` |
| GET | `/archives/destructions/{id:[A-Za-z0-9_-]+}/pv.pdf` | `application:administrer` |

`SecuriteTest` vérifie que chaque route déclarée a une permission ; `DestructionTest` vérifie les trois
nouvelles déclarations.

## Tests lancés

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Archivage tests/php/Socle/CorbeilleTest.php` | **50 tests, 280 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Securite tests/php/Archivage tests/php/Socle/CorbeilleTest.php` | **427 tests, 5 675 assertions** ; 5 échecs connus (3 `PdfaEcranTest` tolérés, 2 `DepotPartoutTest` rename Windows) |
| `php vendor/bin/phpunit tests/php/Archivage/DestructionTest.php` | **11 tests, 98 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Archivage/InterfaceArchivageTest.php` | **5 tests, 28 assertions, OK** |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur** |
| `verifier-ecrans.mjs` `/archives,/archives?onglet=destruction` 1280 et 1440 | **0 écart** |

Recette HTTP réelle sur l'instance de test (compte administrateur) : pièce synthétique échue id 9037,
sélection, modale, motif, confirmation → `detruits=1`, PV `PV-20261206-123828-e01e4e`, téléchargement
PDF **200**, 2 203 octets, 1 page A4 ; `pdftotext` rend le titre, l'identifiant, la date, l'auteur, le
motif, l'empreinte SHA-256 et la mention « ligne d'index conservée ».

## Passe 2 — correcteur (06.12.2026)

Deux défauts de l'écran ont été corrigés, sans refaire le service ni le PV :

1. **La confirmation est la case cochée, pas un champ caché.** Le formulaire portait
   `<input type="hidden" name="confirmation" value="1">` : le consentement était toujours transmis,
   même si la case n'était pas cochée. Le champ `confirmation=1` est désormais porté par la case
   elle-même (`name="confirmation" value="1" required`) ; sans case cochée, le serveur reçoit l'absence
   de confirmation et refuse (`confirmation explicite absente`).
2. **Sélection réelle.** Les cases de ligne portent `data-selection`, la case « Tout sélectionner »
   coche la sélection (hors pièces gelées) et « Détruire la sélection… » reste désactivé tant que rien
   n'est coché. Le comportement est branché dans `archives-maquette.js` pour le cadre transposé et par
   `liste-volet-exploitation.js` pour l'écran classique.

**Oracle d'abord** : `InterfaceArchivageTest::testLaConfirmationEstLaCaseCocheeEtLaSelectionEstReelle`
a été vu **rouge** (`data-selection` absent, confirmation cachée), puis **vert** après correction.

**Preuves de la passe 2**
- `php vendor/bin/phpunit tests/php/Archivage tests/php/Socle/CorbeilleTest.php` : **48 tests, 265 assertions, OK**.
- `php vendor/bin/phpunit tests/php/Ui tests/php/Securite tests/php/Archivage tests/php/Socle/CorbeilleTest.php` :
  **415 tests, 5 575 assertions**, mêmes 5 échecs connus (PDF/A tolérés et rename Windows).
- `phpstan analyse` : **0 erreur**.
- `verifier-ecrans.mjs` sur `/archives?onglet=destruction` : **0 écart** à 1280 et 1440.
- Navigateur (Playwright, compte administrateur synthétique) : « Tout sélectionner » coche la ligne,
  active « Détruire la sélection… » ; le décochage le désactive. Capture avec une pièce échue
  synthétique (document 9010 temporairement daté 2010, restauré après la mesure) : une ligne proposée,
  bouton inactif au repos. Aucun fichier de recette n'est versionné.

## Passe 3 — correcteur (06.12.2026)

La relecture de l'ordre des écritures a trouvé un défaut d'intégrité que la passe 2 n'avait pas vu :

**Le procès-verbal était écrit APRÈS l'effacement.** `Destruction::detruire()` marquait les lignes et
effaçait les fichiers, puis `ecrirePv()` créait `.archivage/destructions/<PV>/`. Si ce dossier était
impossible à écrire (chemin occupé, droits, disque), l'exception arrivait trop tard : des pièces avaient
quitté le fonds sans preuve. La règle fixée par Olivier (« procès-verbal de destruction », preuve de
l'acte) interdit cet ordre.

- **Correction** : `preparerPv()` crée et vérifie le dossier du PV **avant le premier effacement** ; en cas
  d'échec, `detruire()` refuse l'acte et ne touche ni fichier ni ligne. `ecrirePv()` réutilise la même
  vérification.
- **Oracle d'abord** : `DestructionTest::testAucunePieceNEstEffaceeSiLeProcesVerbalNePeutPasEtreEcrit`
  a été vu **rouge** — le fichier était effacé puis `ecrirePv` levait `impossible de créer …/destructions/…`
  — puis **vert** : fichier présent, ligne non marquée, aucun `meta.destruction`.
- **Annexes vérifiées, fichier principal en dernier.** `effacer()` ignorait les échecs de suppression des
  versions (`.versions/`), des justificatifs de scellement et des aperçus : une copie du contenu pouvait
  rester dans le fonds alors que la ligne était marquée détruite. Chaque suppression est désormais
  contrôlée ; une annexe présente sous une forme inattendue ou non effaçable refuse l'acte
  (`annexe non effacée : …`), et le fichier principal n'est supprimé qu'en dernier.
- **Oracle annexe** : `DestructionTest::testUneAnnexeNonEffaceeRefuseLaDestruction` a été vu **rouge**
  (fichier principal effacé, annexe obstacle ignorée), puis **vert** : exception, fichier et annexe
  présents, ligne non marquée.
- **Preuves** : `phpunit tests/php/Archivage tests/php/Socle/CorbeilleTest.php` **50 tests, 280 assertions,
  OK** ; `DestructionTest` **11 tests, 98 assertions, OK** ; `tests/php/Ui tests/php/Securite tests/php/Archivage
  tests/php/Socle/CorbeilleTest.php` **427 tests, 5 675 assertions**, mêmes 5 échecs connus ;
  `phpstan analyse` **0 erreur**.
- **Écran revérifié** : `verifier-ecrans.mjs` `/archives,/archives?onglet=destruction` **0 écart** à 1440 et
  1280 avec le compte administrateur synthétique `mesure-ecrans@gedv2.test` ; captures
  `var/ui/passe3/*.png` comparées à `C:\maquettes-kged\captures\Archives.png` (même en-tête, même rail,
  mêmes onglets, table et volet remplacés par la section Destruction).
- **Recette navigateur réelle** sur deux pièces synthétiques échues (9025 libre, 9026 sous gel) :
  case gel `disabled`, sélection réelle, bouton activé, modale, motif, confirmation → `detruits=1`,
  PV `PV-20261206-131441-1757fe`, PDF **200** (2 200 octets), ligne 9025 `supprime_le`/`absent_depuis` +
  `meta.destruction`, fichier absent, empreinte conservée ; ligne 9026 intacte. Données et PV de recette
  retirés du corpus ensuite, aucun artefact versionné.

## Passe 4 — correcteur (06.12.2026)

La relecture des **durées de conservation** (cœur du lot) a trouvé deux défauts que les passes
précédentes n'avaient pas couverts. Aucun service de destruction, aucune route, aucun écran n'a été
refait : seules la lecture/écriture de la table des durées et sa garde de test ont changé.

1. **Une durée par type accentué était ignorée en silence.** Les clés livrées sont sans accent
   (`recu`, `note de credit`) alors que la nomenclature écrit « Reçu », « Note de crédit ». La
   normalisation ne retirait pas les accents : la durée saisie pour le type réel n'était jamais lue et
   la pièce retombait sur la durée par défaut d'un autre type. `Retention::normaliser()` neutralise
   désormais casse, espaces et accents (table `strtr` ; pas `iconv//TRANSLIT`, qui rend `cr'edit` sur
   cette plateforme et ne se compare pas à `credit`).
   - Oracle rouge : `DestructionTest::testUneDureeParTypeSAppliqueAussiAuxTypesAccentues`
     (`Failed asserting that 10 is identical to 5`), puis vert.
2. **Une table non écrite était annoncée « enregistrée ».** `Retention::enregistrerDurees()` ignorait
   le retour de `file_put_contents` : un dossier en lecture seule, un chemin occupé ou un disque plein
   laissaient l'écran afficher « Durées de conservation enregistrées » sans qu'aucune durée ne change.
   L'écriture est maintenant **contrôlée et atomique** (fichier temporaire `durees.json.tmp-*` puis
   `rename`), avec une erreur nommée (`durées de conservation : fichier non écrit (…/durees.json)`).
   - Oracle rouge : `DestructionTest::testUneTableDeDureesNonEcrivableEstRefuseeEtNommee`
     (`assertInstanceOf(RuntimeException, null)` + avertissement `Failed to open stream`), puis vert :
     refus nommé, table inchangée, aucun temporaire restant.
   - `ScellementTest::testAucuneSuppressionDansLeCodeDuSecteur` est **précisé, pas affaibli** : le seul
     `unlink` de `Retention.php` est celui du fichier temporaire (`@unlink($temporaire)`, compté deux
     fois) ; `Destruction.php` reste le seul à effacer une donnée utilisateur.

**Preuves de la passe 4**
- `phpunit tests/php/Archivage tests/php/Socle/CorbeilleTest.php` : **52 tests, 292 assertions, OK**
  (50 / 280 avant).
- `phpunit tests/php/Ui tests/php/Securite tests/php/Archivage tests/php/Socle/CorbeilleTest.php` :
  **429 tests, 5 687 assertions**, mêmes 5 échecs connus (3 `PdfaEcranTest` PDF/A tolérés,
  2 `DepotPartoutTest` rename Windows) et 2 avertissements Windows.
- `phpstan analyse --memory-limit=2G` : **0 erreur**.
- `verifier-ecrans.mjs` `/archives,/archives?onglet=destruction` : **0 écart** à 1440 et 1280,
  captures `var/ui/passe4-final*/` comparées à `C:\maquettes-kged\captures\Archives.png` : même
  en-tête, même rail avec Administration, mêmes onglets, onglet actif « À détruire ».

## Porte qualité (ECC)

- **php-reviewer** : service court, strict types, aucune requête construite avec une entrée client ;
  l'effacement de fichiers est borné aux pièces échues et à leurs annexes.
- **security-reviewer** : routes admin + revérification dans la route ; CSRF sur les deux POST ;
  identifiant de PV validé par regex avant tout chemin ; le PDF ne contient aucun contenu documentaire.
- **silent-failure-hunter** : un fichier non effaçable est restauré en base et nommé dans `exclus` ; un
  échec du journal chaîné est remonté à `error_log` ; les écritures JSON/PDF sont contrôlées. Passe 3 :
  l'impossibilité d'écrire le PV est constatée **avant** l'effacement et refusée par une erreur nommée,
  jamais après coup ; les annexes (versions, scellement, aperçus) ne sont plus supprimées en silence.
  Passe 4 : un échec d'écriture de la table des durées est refusé par une erreur nommée, et la table
  est écrite atomiquement (temporaire puis `rename`), jamais annoncée enregistrée à tort.
- **TDD** : oracles rouges écrits avant le code ; `ScellementTest` précisé (les seuls `unlink` autorisés
  sont l'effacement de `Destruction.php` — confirmation + gel — et le temporaire de `Retention.php`)
  sans affaiblir les autres gardes.

## Fichiers touchés

- `src/Archivage/Destruction.php` (nouveau), `src/Archivage/PvDestruction.php` (nouveau),
  `src/Archivage/Retention.php`, `src/Archivage/EcranArchives.php`, `src/Archivage/Module.php`
- `src/Securite/DroitsRoutes.php` (déclarations des trois routes admin)
- `src/Ui/Maquette/Ecran.php` (rendu de l'onglet dans le cadre, localisé), `src/Ui/Maquette/FournisseurArchives.php`
- `templates/maquette/partiels/archives-destruction.twig` (nouveau), `templates/ecrans/archives.twig`
- `public/assets/js/ui/archives-maquette.js`
- `tests/php/Archivage/DestructionTest.php` (nouveau), `InterfaceArchivageTest.php`, `ScellementTest.php`,
  `SupportArchivage.php`
- `docs/secteurs/archivage.md` (journal), ce rapport.

## Reste / demandes hors secteur

- Aucune demande transverse : le cadre, le rail et les composants Fluent existants suffisent.
- La capture de recette a été produite sur le corpus synthétique ; le dossier `.archivage/` créé par la
  destruction de recette a été retiré du corpus versionné (artefact de recette, pas une donnée produit).

ETAT: fini
