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

## 7. Limites d'environnement et reste

- LibreOffice n'est pas installé dans le PATH de cette session : la conversion réelle `.docx → PDF`
  n'a donc pas été exécutée ici. Le chemin de cache, la route, la fiche et l'idempotence sont prouvés
  avec un PDF injecté ; la conversion est bornée et son absence est un message nommé. Le corpus
  versionné contient déjà les PDF d'aperçu de 209/210/213, ce qui a permis de tester le service du cache.
- **Capture d'écran** : la base `gedv2_test` et son verrou étaient tenus par une suite PHPUnit
  concurrente (`php vendor/bin/phpunit --no-coverage`, PID 6848) pendant toute la passe ; le serveur
  `/documents/{id}` n'a donc pas pu être ouvert sur l'instance de test sans risquer de casser cette
  suite. La fiche a été **rendue par le vrai gabarit** (`templates/ecrans/document.twig`) avec des
  données synthétiques, ses CSS Fluent chargés, puis capturée à 1600×1000 :
  `var/captures/v5-texte-office/fiche.png` (hors dépôt). Comparaison avec `captures/Fiche.png` :
  même structure (fil d'Ariane, titre, un seul primaire, aperçu à gauche, volet Propriétés à droite)
  et la ligne demandée est conforme — **Fichier : Contrat_maintenance_2027.docx · 88 Ko ·
  aperçu PDF généré**, avec `data-testid="document-apercu-pdf"`. Le vérificateur R1–R11 n'a pas pu être
  rejoué (il exige la connexion à la base de test) ; le changement n'ajoute ni bouton, ni formulaire,
  ni barre d'actions : seules deux cellules de texte du volet Propriétés changent.
- Reste hors lot : moteurs de rendu PDF pour les formats binaires anciens (`.doc/.xls/.ppt`) sans
  LibreOffice, et OCR des pièces bureautiques image (déjà couvert par les niveaux d'OCR du secteur).

ETAT: fini
