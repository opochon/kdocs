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
  n'a donc pas été exécutée ici. La **ligne de commande** de la conversion (sans interface, filtre PDF,
  profil isolé, dossier de sortie) est désormais prouvée par un faux exécutable `soffice` en tête de
  PATH (`OutilsConversionTest`) ; la route, la fiche et l'idempotence sont prouvées avec un PDF de
  prévisualisation en cache. La validité du PDF produit par un **vrai** LibreOffice reste à constater
  sur une instance qui en dispose ; son absence est un message nommé (`Outils::MSG_LIBREOFFICE`).
- `RattrapageTexte::candidats()` et `RattrapageApercus::executer()` parcourent l'index complet pour
  choisir leur lot (l'écriture est bornée, pas la lecture). C'est acceptable pour ce lot ; si le fonds
  dépasse quelques dizaines de milliers de pièces, il faudra une requête filtrée par extension plutôt
  qu'un chargement de toutes les lignes.
- `TexteBureautique::nettoyer()` tronque à 1 000 000 de caractères **après** l'extraction ; le pic
  mémoire reste borné par la taille des parties lues (32 Mo chacune, 200 parties). Une troncature
  au fil de l'accumulation est une amélioration possible, sans changement de sortie observable.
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

## 11. Passe 3 (correcteur) — vérification et défaut corrigé

Rien de la passe 2 n'a été refait : les suites Ingestion, Aperçu et Ui rejouées sur l'arbre propre sont
vertes, et la capture de la fiche (`var/ui/documents_209.png`, 1440 px) montre toujours
`209-attestation-travail.docx · 924 o · aperçu PDF généré`, conforme à `captures/Fiche.png`.

La revue ECC du diff a trouvé **un défaut réel** dans la conversion LibreOffice ajoutée par le lot :

- **Publication non atomique du cache** (`Outils::versPdf()`). Le temporaire s'appelait `<pdf>.tmp`
  (nom fixe) et `rename()` écrasait tout cache existant. Deux conversions simultanées du même
  document — ingestion, `tache.php apercus`, repli à la demande d'une requête d'aperçu — pouvaient
  donc s'écraser, et l'une pouvait renommer le fichier encore en cours de copie de l'autre : la
  visionneuse avait alors un PDF tronqué. C'est exactement l'inverse de l'idempotence annoncée.
  Correctif (commit `apercu: publication atomique du PDF et echec de conversion trace (OPO)`) :
  temporaire unique par processus (`<pdf>.<hex>.tmp`), publication par `rename()` atomique, et le
  premier PDF publié fait foi (un second processus ne remplace jamais le cache). Le même commit
  trace dans le journal le code de sortie et la sortie de LibreOffice quand aucun PDF n'est produit
  (le message utilisateur reste `MSG_CONVERSION`).
- Oracle d'abord : `tests/php/Apercu/OutilsConversionTest.php` (3 tests / 12 assertions) pose un faux
  `soffice` en tête de PATH. Avant correctif, **2 échecs** : le cache `PREMIER-PUBLIE` était écrasé,
  et aucune trace de `ECHEC-SIMULE` n'était écrite. Après correctif : vert. Le troisième oracle prouve
  la ligne de commande réelle (`HEADLESS=1 CONVERT=pdf`), donc la conversion sans interface, sans
  exiger LibreOffice sur le poste de test.

**Mesure d'écran de la passe 3, non retenue** (rétablie et comptée en passe 4, § 14) : `preparer-ecrans.php` puis le vérificateur ont été
rejoués, mais la base `gedv2_test` était modifiée en parallèle par une autre session (le nombre de
documents est passé de 9 à 0 puis 5 pendant la mesure ; la fiche est retombée sur le repli
`Ui\Maquette`, où 209 est un PDF de démonstration). Cette mesure ne prouve donc rien et n'est pas
comptée ; les mesures 1440/1280 de la passe 2 restent valides, le code d'interface n'ayant pas changé
depuis (`dc473a60`, seuls des documents ont été commités ensuite). Les artefacts créés par cet essai
ont été retirés (`nettoyer-ecrans.php` + vignettes non suivies) et le serveur 8871 arrêté ; l'arbre
est propre.

## 12. Porte qualité (ECC)

| Point | Résultat |
|---|---|
| Analyse statique | `phpstan analyse --no-progress` niveau 6 : **0 erreur**, baseline inchangée (vide) |
| `php-reviewer` | Aucun CRITIQUE. ÉLEVÉ : deux `executer()` de rattrapage > 50 lignes (`RattrapageTexte` 67, `RattrapageApercus` 59) — **motivé, non corrigé** : boucles linéaires, branches nommées, profondeur ≤ 2 ; les découper n'apporterait pas de lisibilité. Le reste respecte `declare(strict_types=1)`, classes `final`, types de retour. |
| `security-reviewer` | Aucun CRITIQUE. XXE : `LIBXML_NONET`, ni `LIBXML_NOENT` ni `DTDLOAD`, oracle d'entité externe non résolue. Injection de commande : `ProcessusBorne` reçoit un **tableau** d'arguments ; `Outils::executer()` échappe chaque argument ; aucun argument contrôlé par l'utilisateur. Traversée de chemin : les chemins passent par `Depot::cheminAbsolu()`. Aucune requête SQL dans le diff, aucun `DELETE`. Profil LibreOffice isolé en `0700`, conversion bornée à 120 s. Risque accepté et signalé : LibreOffice parse des documents déposés (surface d'attaque de l'outil), atténué par le profil isolé et le délai. |
| `silent-failure-hunter` | ÉLEVÉ corrigé : échec LibreOffice sans aucune sortie d'outil → trace bornée ajoutée (`error_log`, 400 caractères). Les `catch (Throwable)` du diff tracent tous (`error_log`) ou comptent la raison dans le bilan rendu. Moyen accepté et listé : pic mémoire de `TexteBureautique` (§ 9). |
| TDD | La passe 1 déclare avoir écrit les oracles d'extraction et de rattrapage avant le code ; aucune trace « rouge » n'est conservée dans le dépôt. Le correctif de la passe 3 a sa trace : **2 échecs** avant, **vert** après. Aucune assertion de comportement retirée ; le seul test adapté reste `Apercu\ModuleTest` (§ 4). |

## 13. Vérifications de la passe 3

| Commande | Résultat |
|---|---|
| `phpunit tests/php/Apercu/OutilsConversionTest.php` | **3 tests / 12 assertions** ; rouge (2 échecs) avant correctif, vert après |
| `phpunit tests/php/Ingestion tests/php/Apercu` | **144 tests / 766 assertions**, vert |
| `phpunit tests/php/Apercu tests/php/Ui` | **148 tests / 697 assertions**, vert |
| `phpstan analyse --no-progress` | **0 erreur** |
| `git status --porcelain` | propre après nettoyage des artefacts d'écran |

## 14. Passe 4 (correcteur) — mesure d'écran rétablie

Rien de fait n'a été refait : le seul reste de la passe 3 était la mesure d'écran invalidée par une
session concurrente. Elle a été rejouée et **comptée**.

**Environnement, dit tel qu'il est.** La base `gedv2_test` était encore sollicitée pendant la mesure :
un harnais parallèle (`eclat`) faisait tourner 8 copies de PHPUnit contre elle, et le nombre de
documents a varié (5, 6, 0) entre deux lectures. Nos commandes n'ont touché aucune autre base et
aucun processus d'une autre session. La mesure reste probante parce que **chaque capture contient la
fiche réelle** : titre `Attestation de travail`, fil `Documents / 209-attestation-travail.docx`, ligne
**`209-attestation-travail.docx · 924 o · aperçu PDF généré`** et la page du PDF de prévisualisation
rendue par la visionneuse. Un repli `Ui\Maquette` ne peut pas produire ce nom de fichier ni ce texte.
La ligne d'index `209` (comme en passe 2 : le `.meta.json` du corpus porte `"id": 209`) a été posée
juste avant chaque mesure, puis vérifiée présente (`SELECT id …`).

| Commande | Résultat |
|---|---|
| `DB_NAME=gedv2_test STORAGE_ROOT=tests/corpus/apercu/documents php tests/e2e/preparer-ecrans.php` | compte `testeur@gedv2.test` + 5 pièces synthétiques, jeton `acf9ba15` |
| `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /documents/209 --captures var/ui` | **0 écart (R1–R11)**, statut **200** ; capture `var/ui/documents_209.png` (1440×900) |
| idem `--largeur 1280 --captures var/ui/1280` | **0 écart (R1–R11)**, statut **200** ; capture `var/ui/1280/documents_209.png` |
| `phpunit …TexteBureautiqueTest …RattrapageTexteTest …PiloteTest tests/php/Apercu` | **61 tests / 241 assertions**, vert |
| `phpunit tests/php/Ingestion tests/php/Apercu` | **144 tests / 766 assertions**, vert |
| `phpunit tests/php/Ui` | **114 tests / 583 assertions**, vert |
| `phpstan analyse --no-progress` | **0 erreur** |

**Comparaison à la maquette** `captures/Fiche.png` (ouverte à côté des deux captures) : même structure —
fil d'Ariane, titre + badge de type + badge `Validé`, **un seul primaire** (« Ouvrir ») dans une barre
d'actions sous le titre, aperçu à gauche, volet Propriétés à onglets à droite. La ligne demandée par le
lot est présente dans les deux : `fichier.docx · taille · aperçu PDF généré`. Écarts de rendu assumés,
déjà signalés en § 7 : la maquette est en **édition** (propriétés saisissables, `Enregistrer`/`Annuler`)
alors que la fiche d'un document validé est en lecture seule ; l'en-tête commun garde le numéro de
build (règle du secteur UI, non modifiée ici).

**Nettoyage** : `nettoyer-ecrans.php` (5 pièces synthétiques retirées), vignettes `2001..2005`
supprimées, serveur de test arrêté, `git status --porcelain` propre. Les captures vivent sous `var/`
(ignoré par Git).

## 15. Passe 5 (correcteur) — conflit de rebase sur origin/v2 levé

La porte d'acceptation `C:\ged-local\porte-lot2.ps1` a refusé le lot sur la cause
**« conflit au rebase sur origin/v2 : à résoudre dans le lot »** : la branche avait 9 commits
d'avance mais 13 de retard, et `git rebase origin/v2` s'arrêtait sur un conflit `add/add`.

**Cause exacte** : les deux côtés créaient `tools/ui/maquettes.json` — `origin/v2` (cadre v5) y
déclarait les 16 écrans communs, le lot y ajoutait `Fiche: /documents/209`. Un seul fichier en
conflit ; aucun code, aucun test, aucune route.

**Résolution** (commit de rebase, historique linéaire sur `origin/v2`) : les deux comportements sont
conservés — les 16 entrées du cadre **et** l'entrée `Fiche`, JSON validé
(`json.load`), aucune entrée perdue. Les 9 commits du lot sont rejoués sans autre conflit.
Preuve : `git merge-base --is-ancestor origin/v2 HEAD` est vrai ; `git rebase origin/v2` est
désormais un no-op, donc la porte ne peut plus s'arrêter là.

| Vérification de la passe 5 | Résultat |
|---|---|
| `git status --porcelain` après rebase | propre, `origin/v2` ancêtre de HEAD |
| `git diff origin/v2..HEAD --check` | aucune erreur d'espace |
| `phpunit tests/php/Ingestion/TexteBureautiqueTest …PiloteTest tests/php/Apercu` | **61 tests / 241 assertions**, vert |
| `phpunit tests/php/Ingestion tests/php/Apercu tests/php/Ui` | **265 tests / 1409 assertions** ; seul `Ui\PdfaEcranTest` échoue (échec PDF/A connu et toléré par la porte) |
| `phpstan analyse --no-progress --memory-limit=1G` | **0 erreur** |
| `node tools/ui/verifier-ecrans.mjs --ecrans /documents/209` à 1440 px | **0 écart (R1–R13)**, statut 200 |
| idem à 1280 px | **0 écart (R1–R13)**, statut 200 |
| `php tools/tache.php texte --simuler` | 2 candidats sur le corpus, 0 suppression |
| `php tools/tache.php apercus --simuler` | 3 bureautiques, 1 cache déjà là, 2 manquants, 0 suppression |

**Mesure d'écran rejouée et comptée.** Serveur de test sur le port libre **8873** (le 8871 était
occupé par une autre session), `preparer-ecrans.php`, index du corpus reconstruit, puis ligne
d'index du `.docx` synthétique portée à l'identifiant 209 — par `UPDATE documents SET id=209` et non
par un `INSERT`, car `uq_chemin` fait basculer un `ON DUPLICATE KEY` sur la ligne existante (piège
rencontré et corrigé dans cette passe). La capture `var/ui/documents_209.png` (1440×900) montre la
**fiche réelle** : fil `Documents / 209-attestation-travail.docx`, titre + badge `Document RH` +
`Validé`, un seul primaire (`Ouvrir`), la ligne
**`209-attestation-travail.docx · 924 o · aperçu PDF généré`** et la visionneuse qui rend le texte
du `.docx` (« Attestation de travail (document fictif) »). Comparée à `captures/Fiche.png` : même
structure (fil, titre + badge, actions sous le titre, aperçu à gauche, volet Propriétés à onglets à
droite, ligne Fichier source · taille · aperçu PDF généré) ; écarts assumés déjà décrits en § 7
(maquette en édition, fiche validée en lecture seule). La mesure 1280 confirme 0 écart.

Le serveur 8873 a été arrêté, les artefacts de mesure restent sous `var/` (ignoré par Git), la base
`gedv2_test` seule a été touchée (aucune autre base), et `git status --porcelain` est propre.

## 16. Passe 6 (continuation) — cause de la porte vérifiée, aucun reste

La porte avait refusé à 00:05:43 sur « conflit au rebase sur origin/v2 ». La passe 5 a rejoué les
commits sur `origin/v2` et tranché le seul conflit ; cette passe ne refait rien et **certifie** que la
cause ne peut plus se reproduire, puis rejoue les preuves de non-régression.

**`origin/v2` a bougé pendant la passe** : le lot `v5-usage` a été accepté entre-temps et a poussé
`d3fdf98d` (son seul fichier ajouté est `docs/rapports/lots/v5-usage.md`). Un premier contrôle portait
sur `336c9ab1` (0 retard, 10 avance) ; après `git fetch`, la branche a été **rebasée une seconde fois**
sur `d3fdf98d` : **11 commits rejoués, aucun conflit**. C'est exactement la situation que la porte
rencontrera ; elle passe désormais sans intervention, aucun code ni test n'étant en jeu dans le commit
ajouté par l'autre lot.

| Vérification de la passe 6 | Résultat |
|---|---|
| `git fetch origin` puis `git rev-parse origin/v2` | `d3fdf98d` (était `336c9ab1`) |
| `git rebase origin/v2` | **succès : 11 commits rejoués, aucun conflit** |
| `git merge-base --is-ancestor origin/v2 HEAD` | **vrai** : la porte ne déclenche aucun rebase |
| `git rev-list --left-right --count origin/v2...HEAD` | `0 11` au moment du rebase (`0 12` après le présent commit de rapport) |
| `git log --merges origin/v2..HEAD` | aucun (historique linéaire) ; aucun `.git/rebase-*` en cours |
| `tools/ui/maquettes.json` après résolution | **17 entrées** = les 16 de `origin/v2` + `Fiche` ; 0 entrée manquante, 0 valeur modifiée, JSON valide |
| `git diff origin/v2..HEAD --check` | aucune erreur d'espace |
| SQL destructif dans le diff (`DELETE FROM`, `TRUNCATE`, `DROP TABLE`) | **aucun** |
| `phpunit tests/php/Ingestion tests/php/Apercu tests/php/Ui` | **265 tests / 1411 assertions**, vert |
| `phpunit tests/php/EcransTest.php` (gabarits et écrans) | **17 tests / 63 assertions**, vert |
| `phpunit` VeillePlanifieeTest, ApprentissageAutomatiqueTest, RechercheHorsRequeteTest (appellent `tools/tache.php`) | **12 tests / 80 assertions**, vert |
| `phpunit tests/php/Edition/EcranEditionTest.php tests/php/Jonctions/ContratCmmTest.php` | **6 tests / 71 assertions**, vert |
| `phpstan analyse --no-progress --memory-limit=1G` | **0 erreur** |
| `git status --porcelain` | propre ; `git clean -nd tests/corpus` vide |

**Aucun test affaibli** : la résolution du conflit est purement additive (une entrée `Fiche`), comparée
programmatiquement aux 16 entrées de `origin/v2` ; le rebase n'a touché ni code, ni test, ni route.
`Ui\PdfaEcranTest` passe dans cette mesure (il échouait en ordre de suite en passe 5) : le résultat de
la passe 6 remplace donc celui du tableau § 15.

**Reste** : aucun élément du périmètre ouvert. La suite complète en 8 éclats est laissée à la porte
d'acceptation (verrou `Global\GED-porte`) ; tous les tests qui touchent le périmètre, les gabarits ou
qui appellent `tools/tache.php` ont été rejoués ici et sont verts. Les limites d'environnement déjà
dites en § 9 (pas de LibreOffice réel sur cette session) restent valables et sans effet sur la cause
du refus.

## 17. Passe 7 (continuation) — refus de porte rejoué : cause levée, aucun reste

Le refus datait de 00:05:43, avant que les passes 5 et 6 ne rébasent la branche. Cette passe ne refait
aucun travail du périmètre : elle rejoue **exactement les contrôles que la porte exécute avant sa suite**
(worktree, propreté, `fetch`, ancêtre `origin/v2`) sur l'arbre courant, puis les preuves de
non-régression du lot. Aucun code, aucun test, aucune route n'a été modifié.

Cause exacte, rappelée : `tools/ui/maquettes.json` était créé des deux côtés (`add/add`) — les 16 écrans
du cadre v5 sur `origin/v2`, l'entrée `Fiche` dans le lot. La résolution est **purement additive** et le
fichier est aujourd'hui identique à celui d'`origin/v2` plus l'entrée `Fiche`.

| Contrôle (celui de la porte) | Résultat |
|---|---|
| `git fetch origin` puis `git rev-parse origin/v2` | `d3fdf98d` — inchangé depuis la passe 6 |
| `git rev-parse HEAD` | `64c818bc` |
| `git merge-base --is-ancestor origin/v2 HEAD` | **vrai (exit 0)** : la porte **saute** le rebase, le conflit ne peut plus se produire |
| `git rev-list --left-right --count origin/v2...HEAD` | `0 12` (0 retard, 12 avance) |
| fichiers `.git/rebase-*` | **aucun** (aucun rebase en cours) |
| `git checkout -- tests/corpus` + `git clean -nd tests/corpus` | aucune modification, aucun fichier non suivi |
| `git status --porcelain` | **propre** (la porte ne refuse pas sur « arbre non propre ») |
| `tools/ui/maquettes.json` | **17 entrées**, JSON valide ; diff vs `origin/v2` = **une seule ligne ajoutée** (`"Fiche": "/documents/209"`), les 16 entrées du cadre intactes |
| `git diff origin/v2..HEAD` : `DELETE FROM`, `TRUNCATE`, `DROP TABLE` | **aucun** |
| Seul test adapté (`Apercu\ModuleTest`) | les deux branches sont conservées : cache présent → PDF servi ; cache absent + LibreOffice absent → absence nommée ; sinon PDF. Aucune assertion de comportement retirée. |
| `phpunit tests/php/Ingestion tests/php/Apercu tests/php/Ui` | **265 tests / 1411 assertions**, vert |
| `phpstan analyse --no-progress --memory-limit=1G` | **0 erreur** |

La porte elle-même n'a pas été lancée depuis ce worktree : elle pousse et fusionne sur `v2`, ce que la
mission interdit à l'agent. Ses étapes préalables ont été rejouées à l'identique et passent ; l'étape
`rebase` étant court-circuitée par l'ancêtre commun, la cause du refus est levée.

**Reste du périmètre : aucun.** Les trois livrables (texte Office à l'ingestion, aperçu PDF en cache,
rattrapage idempotent) et leurs oracles sont en place depuis les passes 1 à 4 ; la capture et la mesure
R1–R13 de la fiche sont décrites en § 14–15. Les limites d'environnement de § 9 (pas de LibreOffice réel
dans cette session) restent valables et sans effet sur la cause du refus.

ETAT: fini
