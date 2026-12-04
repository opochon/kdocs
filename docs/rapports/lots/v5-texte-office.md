# Lot v5-texte-office — lecture du texte des fichiers Office et aperçu PDF des bureautiques

Date : 2026-12-04 · Agent : DeepCode (correcteur, trigramme OPO) · Branche : `ged/v5-texte-office`.
Secteurs touchés : `ingestion` (texte des pièces), `recherche-apercu` (PDF de prévisualisation) et trois
lignes « Interface » signalées en § 6. Aucune donnée réelle : les fichiers Office des oracles sont
générés en mémoire dans un dossier temporaire, les textes sont fictifs.

## 1. Constat et cible

L'essai à blanc du reclassement (04.12) rendait deux `.docx` en
« erreur : texte absent : ni .meta.json ni pdftotext ne lisent la pièce ».
`Pilote::pieceBureautique()` copiait le fichier dans la zone de travail **sans jamais lire son contenu** :
la pièce était ingérée, mais sans texte pour le classement, l'index de recherche ni la fiche, et sans PDF
d'aperçu.

Cible du lot : même sortie que `pdftotext -layout` pour le reste de la chaîne, sans dépendance lourde ;
aperçu PDF généré sans interface et mis en cache ; rattrapage idempotent du fonds déjà rangé ; tests avec
de petits fichiers Office fictifs.

## 2. Documentation lue avant d'écrire

- **Office Open XML / WordprocessingML** (ECMA-376, ISO/IEC 29500, partie 1) : le texte utile est dans
  `word/document.xml`, élément `w:t` des runs `w:r` ; `w:tab`, `w:br`/`w:cr` portent les frontières.
  Référence Microsoft Learn : `DocumentFormat.OpenXml.Wordprocessing.Text`.
- **SpreadsheetML** : `xl/sharedStrings.xml` et cellules `t="s"` (index **zéro-based**), `t="inlineStr"`,
  `t="str"` (résultat de formule) ; l'ordre des feuilles vient de `xl/workbook.xml` et de
  `xl/_rels/workbook.xml.rels`, jamais du nom des parties.
- **PresentationML** : l'ordre des diapositives est celui de `p:sldIdLst` de `ppt/presentation.xml`
  (résolu par `ppt/_rels/presentation.xml.rels`) ; le texte est dans les runs `a:t` (DrawingML).
- **OpenDocument** (OASIS ODF 1.2/1.3) : `content.xml`, `text:p` / `text:h`, avec `text:tab`,
  `text:line-break`, `text:s` ; un classeur ODF porte `office:spreadsheet` et ses
  `table:table-row` / `table:table-cell`.
- **PHP `ZipArchive`** (php.net) : `open()` (contrôle strict du retour), `locateName()`, `statIndex()`,
  `getFromIndex()`, `numFiles` ; aucune extension exotique.
- **LibreOffice — paramètres de démarrage** (help officiel) : `--headless`, `--convert-to pdf`,
  `--outdir`, et `-env:UserInstallation=file:///…` pour un profil isolé sur serveur.

Aucune ligne de code de ces projets n'a été copiée : seules les structures de format sont utilisées.

## 3. Ce qui a été fait

### 3.1 Lecture du texte (`src/Ingestion/TexteBureautique.php`)

- `ZipArchive` + `DOM`/`XPath`, sans bibliothèque lourde. Formats : `.docx`, `.xlsx`, `.pptx`, `.odt`,
  `.ods`, `.odp`.
- Word : paragraphes `w:p` (hors paragraphes imbriqués), texte `w:t`, tabulation `w:tab`, saut `w:br`/`w:cr`.
- Excel : chaînes partagées (`si`, runs `r`, prononciation `rPh` ignorée), cellules `s`/`inlineStr`/`str`,
  numériques, lignes `\n` et cellules `\t` ; feuilles dans l'ordre des relations du classeur, repli trié.
- PowerPoint : diapositives dans l'ordre `p:sldIdLst`, paragraphes `a:p`, sauts `a:br`.
- OpenDocument : texte suivi (`text:p`/`text:h`), espaces `text:s`, tabulations et sauts ; tableurs par
  lignes/cellules.
- Défensif : archive illisible, partie absente ou format inconnu → `null` (jamais une exception qui
  arrêterait l'ingestion) ; **entités externes jamais résolues** (`LIBXML_NONET`, pas de substitution) ;
  partie XML bornée à 32 Mo ; texte plafonné à 1 000 000 caractères ; mise en forme XML ignorée sans
  perdre les espaces réels.
- `Pilote::pieceBureautique()` écrit le texte dans l'analyse, puis `ranger()` le pose dans le
  `.meta.json` (`texte`) avec `texte_lecture = { moteur: ooxml|odf|aucun, caracteres, le }`.
  `pptx`, `ppt`, `odp` et `csv` rejoignent la liste « jamais confiée au moteur PDF ».

### 3.2 Rattrapage du texte (`src/Ingestion/RattrapageTexte.php`)

- `php tools/tache.php texte [--lot=50] [--simuler]` : relit au plus `--lot` pièces vivantes dont le
  `.meta.json` n'a ni `texte` ni `texte_lecture`. Écriture par `DepotFichiers::mettreAJour()` : la
  version, l'index de recherche et le journal suivent la même écriture.
- Idempotent : plus aucun candidat après une passe réussie ; une pièce réellement vide ou illisible
  reçoit `texte_lecture` une fois et n'est plus relue.
- Aucune suppression ; un document scellé est refusé par la garde (`ErreurScellement`) et seulement
  compté. `--simuler` n'écrit rien.

### 3.3 Aperçu PDF des bureautiques (`src/Apercu/`)

- `Miniature::genererApercuPdf()` : PDF de prévisualisation en cache `.apercu/<id>.apercu.pdf`,
  idempotent, fabriqué HORS requête. `Miniature::generer()` le produit avant la vignette : un échec du
  PNG ne jette plus le PDF.
- `Outils::versPdf()` : LibreOffice sans interface, dossier temporaire + profil isolé
  (`-env:UserInstallation`), délai borné par `ProcessusBorne` (120 s), publication atomique
  (copie temporaire puis renommage). Message nommé en cas d'absence ou d'interruption.
- `Module` : `/documents/{id}/apercu/fichier` sert le PDF en cache même si LibreOffice a disparu du
  PATH ; `rendu()` le déclare `pdf`. Le repli à la demande reste pour un cache absent.
- `RattrapageApercus` + `php tools/tache.php apercus [--lot=20]` : comble le fonds déjà rangé, seul
  `.apercu/` reçoit un fichier.
- `Pilote::previsualiser()` : un document bureautique fraîchement déposé reçoit son PDF immédiatement,
  hors requête, sans jamais faire échouer l'ingestion.

### 3.4 Fiche document (interface, ajout minimal signalé)

- `Ui\Document` expose `taille` et `apercu_pdf` : `aperçu PDF généré` si le cache existe, cause nommée
  sinon (`LibreOffice absent`, `aperçu PDF en préparation`). `Ui\Rendu` accepte le dossier de cache et
  préfère le PDF généré.
- Le gabarit `templates/ecrans/document.twig` affiche dans la ligne **Fichier** :
  `fichier.docx · 88 Ko · aperçu PDF généré`, avec `data-testid="document-fichier"` et
  `data-testid="document-apercu-pdf"`. Le repli de maquette reste neutre (`taille`/`apercu_pdf` vides).

## 4. Preuves (oracles d'abord, puis vert)

| Oracle | Résultat |
|---|---|
| `tests/php/Ingestion/TexteBureautiqueTest.php` | **7 tests / 21 assertions** : docx (tab/saut), xlsx partagé + inline, pptx dans l'ordre `sldIdLst`, odt, ods, entité externe non résolue, archive illisible/format inconnu |
| `tests/php/Ingestion/RattrapageTexteTest.php` | **3 tests / 33 assertions** : texte relu + indexé, idempotence, pièce illisible marquée une fois et conservée, simulation sans écriture |
| `tests/php/Ingestion/PiloteTest.php` | **17 tests / 73 assertions**, dont le `.docx` lu jusqu'au `.meta.json` (`texte_lecture.moteur = ooxml`) |
| `tests/php/Apercu/PrevisualisationTest.php` | **5 tests / 18 assertions** : PDF en cache servi sans LibreOffice, fiche source/taille/aperçu, gabarit, cache idempotent, absence nommée |
| `tests/php/Apercu/RattrapageApercusTest.php` | **2 tests / 13 assertions** : cache existant jamais reconverti, simulation sans écriture ni suppression |
| Suites Ingestion complètes | **110 tests / 652 assertions**, vert |
| Suites Ui complètes | **114 tests / 583 assertions**, vert |
| Aperçu + tests croisés (Apercu, Pilote, Rattrapage, RecetteRc2, PdfaEcran) | **73 tests / 314 assertions**, vert |
| PHPStan niveau 6 (`php vendor/bin/phpstan analyse`) | **0 erreur**, baseline vide |

Le seul test adapté est `Apercu\ModuleTest` : il vérifiait « LibreOffice absent » pour le document 209
alors que le corpus versionné porte déjà `.apercu/209.apercu.pdf` ; il vérifie désormais que le PDF en
cache est servi (et garde la branche « absent sans cache »). Aucune assertion de comportement n'a été
retirée : le cas « absent + aucun cache » a son propre oracle dans `PrevisualisationTest`.

## 5. Commandes de reprise du fonds

```bash
php tools/tache.php texte --simuler      # compte sans écrire
php tools/tache.php texte --lot=50       # relit 50 pièces, indexe, journalise
php tools/tache.php apercus --lot=20     # fabrique les PDF d'aperçu manquants
```

Les deux commandes sont bornées, reprennent au prochain appel et ne suppriment rien.

## 6. Hors secteur, signalé

- `src/Ui/Document.php`, `src/Ui/Ecrans.php`, `src/Ui/Rendu.php`, `templates/ecrans/document.twig` :
  affichage « fichier source · taille · aperçu PDF généré » demandé par la maquette Fiche.png.
  Aucun `data-testid` existant renommé, aucune route ni action POST touchée.
- `tools/tache.php` : deux sous-commandes (`texte`, `apercus`) et leur ligne d'usage.
- `src/Apercu/Outils.php` dépend de `Ged\Ingestion\ProcessusBorne` (déjà utilisé par les conversions
  PDF/A et le Module d'aperçu) ; aucun contrat partagé modifié.

## 7. Capture réelle et vérificateur d'écran (passe 2)

La passe 1 n'avait pas pu ouvrir la fiche sur l'instance de test. La passe 2 l'a fait, sur le
**vrai serveur** (`php -S 127.0.0.1:8871 -t public public/index.php`, `DB_NAME=gedv2_test`,
`STORAGE_ROOT=tests/corpus/apercu/documents`), après `php tests/e2e/preparer-ecrans.php` :

```
node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /documents/209
  1440 px : 0 écart (R1–R11), statut 200
  1280 px : 0 écart (R1–R11), statut 200
```

Capture : `var/ui/documents_209.png` (hors dépôt), 1440×900. Comparaison avec
`captures/Fiche.png` (maquette, hors dépôt) : même structure — fil d'Ariane `Documents › …`, titre
+ badge de type, **un seul primaire** (« Ouvrir »), barre d'actions sous le titre, aperçu à gauche,
volet Propriétés à onglets à droite. La ligne du lot est conforme à la maquette :
**Fichier : `209-attestation-travail.docx` · 924 o · aperçu PDF généré**
(`data-testid="document-fichier"`, `data-testid="document-apercu-pdf"`), et la visionneuse rend la
page du PDF de prévisualisation en cache. Écarts de rendu assumés, hors du périmètre du lot : la
maquette est en **édition** (champs de propriétés actifs) alors que la fiche d'un document validé
est en lecture seule ; l'en-tête commun porte encore le numéro de build (règle d'interface du
secteur UI, non modifiée ici).

`tools/ui/maquettes.json` associe `Fiche` à `/documents/209`, la pièce `.docx` synthétique du
corpus versionné.

**Note de mesure** : le `.meta.json` historique du corpus porte `"id": 209` ; `Apercu\Source`
exige que l'identifiant du `.meta.json` soit celui de l'index. La ligne de test a donc été indexée
avec l'identifiant 209 (aucune donnée réelle, base de test). Pour un document déposé par
l'application, le `.meta.json` ne porte pas d'`id` et `Source` retombe sur l'identifiant de
l'index : ce cas est couvert par `PrevisualisationTest`.

## 8. Vérifications de la passe 2

| Commande | Résultat |
|---|---|
| `phpunit tests/php/Ingestion tests/php/Apercu` | **141 tests / 754 assertions**, vert |
| `phpunit tests/php/Ui` | **114 tests / 583 assertions**, vert |
| `phpunit` ciblé (texte, pilote, prévisualisation, rattrapages) | **34 tests / 158 assertions**, vert |
| `phpstan analyse --no-progress` | **0 erreur** |

Le seul test adapté reste `Apercu\ModuleTest` (§ 4) ; aucune assertion de comportement retirée.

## 9. Limites d'environnement et reste

- LibreOffice n'est pas installé dans le PATH de cette session : la conversion réelle `.docx → PDF`
  n'a donc pas été exécutée ici. Le chemin de cache, la route, la fiche et l'idempotence sont prouvés
  avec un PDF de prévisualisation en cache ; la conversion est bornée et son absence est un message
  nommé (`Outils::MSG_LIBREOFFICE`). Le corpus versionné contient déjà les PDF d'aperçu de
  209/210/213, ce qui a permis de tester le service du cache sur le vrai serveur.
- Reste hors lot : moteurs de rendu PDF pour les formats binaires anciens (`.doc/.xls/.ppt`) sans
  LibreOffice, et OCR des pièces bureautiques image (déjà couvert par les niveaux d'OCR du secteur).

## 10. Journal de la passe 2

1. Reprise sur le rapport de la passe 1 : les deux seuls restes étaient la capture réelle et le
   vérificateur R1–R11. Base de test libérée entre-temps ; `preparer-ecrans.php` rejoué.
2. Pièce `.docx` du corpus indexée dans `gedv2_test`, serveur de test démarré sur 8871.
3. Fiche mesurée à 1440 et 1280 : **0 écart**, statut 200 ; capture ouverte et comparée à la
   maquette.
4. `tools/ui/maquettes.json` créé (commit `ui: reference de la fiche dans maquettes.json (OPO)`).
5. Suites Ingestion, Aperçu et Ui rejouées, PHPStan : vert (tableau § 8).
6. Artefacts de test nettoyés (`nettoyer-ecrans.php`, vignettes de cache supprimées), serveur arrêté.

ETAT: fini
