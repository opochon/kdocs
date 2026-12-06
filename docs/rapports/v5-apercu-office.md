# Lot v5-apercu-office — Word / Excel / PowerPoint dans le navigateur

Date : 2026-12-06 · Agent : DeepCode (correcteur, trigramme OPO) · Branche : `ged/v5-apercu-office`.
Secteurs : `recherche-apercu` (conversion et cache), `ingestion` (arrivée et nouvelle version), plus des
lignes minimales `ui` / `securite` / `socle` signalées en § 7. Aucune donnée réelle : les pièces Office
des oracles sont fictives et versionnées dans `tests/corpus/apercu/documents/`.

## 1. Constat et cible

Un `.docx` affichait « Aucun aperçu disponible » et la fiche disait « LibreOffice absent » : l'outil
n'était pas détecté de façon configurable, et le cache de prévisualisation était nommé par le seul
identifiant du document. Après une nouvelle version, l'ancien PDF pouvait donc rester servi.

Cible : convertir Word, Excel et PowerPoint en PDF **sans interface**, à l'arrivée et à chaque nouvelle
version, dans la file de tâches existante, avec un délai borné, **une conversion à la fois**, un cache
clé par l'empreinte du contenu, puis afficher le PDF par la visionneuse existante. Excel doit rendre
toutes les feuilles, PowerPoint toutes les diapositives. Sans LibreOffice, l'écran nomme la cause ; ce
n'est jamais une erreur d'ingestion ni un 500.

## 2. Installation de LibreOffice (documentation client)

### 2.1 M1 — instance `k-ged.localhost`

Depuis M3, l'instance `k-ged.localhost` de M1 (`192.168.1.x`) n'est pas joignable pour une installation :
la commande exacte est donc fournie au pilote, qui l'exécute **sur M1** dans un terminal administrateur.

```powershell
winget install --id TheDocumentFoundation.LibreOffice --exact --silent `
  --accept-package-agreements --accept-source-agreements
```

Identifiant vérifié le 06.12.2026 : `TheDocumentFoundation.LibreOffice` (winget 26.2.4.2).
Le binaire est ensuite `C:\Program Files\LibreOffice\program\soffice.exe` (même emplacement que sur M3,
où LibreOffice 26.2.1.2 est installé et a servi aux conversions réelles de ce lot).

Puis, dans le `.env` de l'instance M1 :

```dotenv
LIBREOFFICE_CHEMIN="C:\Program Files\LibreOffice\program\soffice.exe"
LIBREOFFICE_DELAI_S=120
```

Redémarrer le PHP de l'instance. Contrôle :

```powershell
& "C:\Program Files\LibreOffice\program\soffice.exe" --headless --version
php -r "require 'vendor/autoload.php'; var_dump(Ged\Apercu\Outils::libreOffice());"
```

Attendu : le chemin absolu du binaire, pas `NULL`.

### 2.2 Serveur client Linux

Debian / Ubuntu :

```bash
sudo apt update
sudo apt install -y libreoffice-core libreoffice-writer libreoffice-calc libreoffice-impress
# variante sans interface graphique quand elle existe : libreoffice-nogui
```

RHEL / Alma / Rocky :

```bash
sudo dnf install -y libreoffice-writer libreoffice-calc libreoffice-impress
```

Puis dans `.env` :

```dotenv
LIBREOFFICE_CHEMIN=/usr/bin/soffice
LIBREOFFICE_DELAI_S=120
```

`soffice --headless` ne réclame aucun serveur X ni démon ; chaque conversion est un processus court,
lancé avec un profil isolé (`-env:UserInstallation=file:///…`) dans un dossier temporaire. C'est
compatible avec la contrainte « aucun démon obligatoire, aucun appel PHP long » : la conversion est
faite par un job borné (`tools/tache.php apercus`) ou par l'ingestion, jamais par un écran.

### 2.3 Détection et message

- `LIBREOFFICE_CHEMIN` non vide : ce chemin **fait foi**. S'il est absent, `libreOffice()` rend `null`
  et trace `LIBREOFFICE_CHEMIN introuvable : …` ; aucun repli silencieux sur un autre binaire.
- Vide : détection dans le `PATH` (`soffice`, `libreoffice`) puis emplacements usuels
  (`C:\Program Files\LibreOffice\…`, `/usr/bin/soffice`, `/opt/libreoffice/program/soffice`,
  `/Applications/LibreOffice.app/…`).
- Message utilisateur : `aperçu indisponible : LibreOffice absent (installez-le ou renseignez
  LIBREOFFICE_CHEMIN)`. L'écran Application affiche aussi « LibreOffice détecté » ou l'absence.

## 3. Conversion : arrivée, nouvelle version, file

- **À l'arrivée** : `Pilote::previsualiser()` (après dépôt, hors requête) convertit immédiatement la
  pièce bureautique. Une panne passagère (verrou, échec d'outil) est inscrite dans la file.
- **À chaque nouvelle version** : `DepotFichiers::remplacerContenu()` n'appelle jamais LibreOffice dans
  la requête HTTP ; il pose un marqueur `Ged\Apercu\FileApercus` (`.apercu/.file/<id>.json`) et retire
  l'ancien cache par identifiant devenu faux. `php tools/tache.php apercus` consomme la file en premier,
  puis balaie le fonds.
- **Une conversion à la fois** : verrou `.conversion.lock` (flock non bloquant) autour de `versPdf()`.
  Une seconde demande rend `aperçu indisponible : conversion déjà en cours`, reste en file et est
  reprise au passage suivant ; deux profils LibreOffice ne se disputent jamais le même document.
- **Délai borné** : `ProcessusBorne` avec `LIBREOFFICE_DELAI_S` (120 s par défaut) ; au-delà la cause
  est `conversion interrompue (délai dépassé)`.
- **Cache par empreinte** : `<id>-<12 premiers hexa sha256>.apercu.pdf`. L'ancienne clé
  `<id>.apercu.pdf` n'est servie que si elle est plus récente que le document (compatibilité du corpus
  versionné). `Miniature::apercuPdfExistant()` centralise le choix pour la route, la fiche et le
  rattrapage. L'ancien cache n'est jamais écrasé : la nouvelle version écrit une nouvelle clé.
- **Excel / PowerPoint** : la conversion LibreOffice par défaut rend toutes les feuilles visibles et
  toutes les diapositives. Les oracles le mesurent réellement (3 pages pour un classeur à 3 feuilles,
  3 pages pour une présentation à 3 diapositives), avec vérification du texte quand `pdftotext` est
  disponible.
- **Rattrapage** : `RattrapageApercus::executer()` pour la tâche planifiée ; `lancer()` / `avancer()`
  pour « Lancer » dans Application (état `.apercu/.rattrapage.json`, tranche de 3, reprise après
  coupure, `ecart` si une pièce du périmètre disparaît).

## 4. Écran Application

Une ligne « Aperçus des documents Office » est ajoutée aux **tâches planifiées** :
fréquence « à l'arrivée, à chaque version, puis à la demande », dernier passage `traite / total`,
état `À faire` / `en cours` / `terminé` / `Attention`, bouton `Lancer` (`data-testid="apercus-lancer"`).
Une ligne de réglage `data-testid="apercus-rattrapage"` montre l'outil détecté, la progression de la
tranche (`Traiter la tranche suivante`) et la file de conversion. Routes :

```
POST /application/apercus-rattrapage
POST /application/apercus-rattrapage/{id}/tranche     (application:administrer)
```

`Lancer` ouvre la tâche (aucune conversion longue dans la requête) ; chaque tranche convertit au plus
3 pièces.

## 5. Preuves

| Oracle | Résultat |
|---|---|
| `tests/php/Apercu/OfficeConversionTest.php` | **3 tests / 16 assertions** — conversion réelle du `docx` (1 page), du `xlsx` (3 feuilles → 3 pages) et du `pptx` (3 diapositives → 3 pages), avec le LibreOffice 26.2.1.2 de M3 |
| `tests/php/Apercu/CacheEmpreinteTest.php` | **5 tests / 29 assertions** — clé d'empreinte, nouvelle version en file et cache précédent conservé, rattrapage par tranche, absence nommée sans erreur, une conversion à la fois |
| `tests/php/Apercu/ConfigurationLibreOfficeTest.php` | **4 tests / 7 assertions** — chemin configuré, chemin absent nommé, lecture de `LIBREOFFICE_CHEMIN`, message qui cite la configuration |
| `tests/php/Ui/ApplicationApercusTest.php` | **2 tests / 10 assertions** — `apercus-lancer` présent, état « terminé » rendu par la route réelle |
| Suite `tests/php/Apercu` | **46 tests / 164 assertions**, vert (1 sauté : absence d'outil non exerçable quand LibreOffice est installé) |
| Playwright `tests/e2e/apercu.spec.ts` | **6/6** |
| PHPStan niveau 6 | **0 erreur**, baseline vide |
| Écran Application | **R1–R13 : 0 écart** à 1440 et 1280 px, 291–290 ms ; capture `var/ui/application.png` comparée à `captures/Application.png` (hors dépôt) |

Red — vert : les quatre fichiers d'oracle ont d'abord échoué (`Outils::reinitialiser`, `FileApercus`,
`RattrapageApercus::lancer`, `apercus-rattrapage` absents), puis le code a été écrit jusqu'au vert.
Aucun test existant n'a été affaibli.

Comparaison visuelle de `/application?classique=1` (1280 px) avec la maquette `Application.png` :
même en-tête unique, même rail avec Administration, même menu de sections à gauche, mêmes cartes
« État et version », même table « Tâches planifiées » ; la nouvelle ligne s'insère dans la table avec
un seul bouton sobre « Lancer », sans second primaire et sans chevauchement.

## 6. Corpus et commandes

```bash
php tests/corpus/apercu/generer.php          # PDF, images, docx/xlsx/odt minimaux
python tests/corpus/apercu/generer-office.py # 214-presentation-projet.pptx (3 diapos), 215-budget-annuel.xlsx (3 feuilles)
php tools/tache.php apercus --lot=20         # file d'abord, puis fonds ; idempotent et borné
php tools/tache.php apercus --simuler        # compte sans écrire
```

Les binaires `214-presentation-projet.pptx` et `215-budget-annuel.xlsx` sont **fictifs et versionnés** ;
le script Python ne sert qu'à les régénérer en maintenance (openpyxl / python-pptx), il n'est pas exigé
par le harness.

## 7. Hors secteur, signalé

- `src/Ui/Application.php`, `templates/ecrans/application.twig`, `src/Ui/Module.php` : trois lignes de
  tâche, deux routes et le gabarit de la ligne. Aucun `data-testid` existant renommé.
- `src/Securite/DroitsRoutes.php` : deux lignes de permission `application:administrer` et la
  reconnaissance de l'identifiant de tranche.
- `src/Socle/DepotFichiers.php` : un appel `demanderApercu()` dans `remplacerContenu()` (marqueur de
  file, jamais de conversion) et la suppression de l'ancien cache **dérivé** par identifiant.
- `src/Ui/Document.php`, `src/Ui/Rendu.php` : l'empreinte est transmise à la clé de cache.
- `.env.example` : deux clés documentées.

## 8. Porte qualité (ECC)

- Analyse statique : `php vendor/bin/phpstan analyse --no-progress --memory-limit=2G` → **0 erreur**.
- Revue `php-reviewer` : `declare(strict_types=1)` partout, méthodes courtes, pas de SQL concaténé,
  types de retour documentés ; `RattrapageApercus` reste lisible par tranches.
- Revue `security-reviewer` : aucune donnée utilisateur supprimée ; seuls des artefacts `.apercu/` sont
  remplacés. Le chemin configuré est validé par `is_file` et jamais concaténé dans un shell sans
  `escapeshellarg` (les commandes passent par `proc_open` en tableau). Les routes sont derrière
  `application:administrer`.
- Revue `silent-failure-hunter` : chaque `catch` trace (`error_log`) et rend un message nommé ; une
  conversion impossible reste en file au lieu de disparaître.
- TDD : oracles rouges d'abord, puis verts ; aucune assertion de comportement retirée.

## 9. Reste / limites

- L'installation réelle sur M1 est **à exécuter par le pilote** (commande § 2.1) : M3 ne peut pas
  atteindre `k-ged.localhost`. La conversion réelle est prouvée sur M3 avec LibreOffice 26.2.1.2.
- Sur un hébergement mutualisé sans LibreOffice, l'aperçu bureautique reste indisponible avec un
  message nommé ; la GED, l'ingestion et la recherche restent pleinement fonctionnelles.
- Les formats binaires anciens `.doc/.xls/.ppt` restent hors périmètre (LibreOffice les convertit
  souvent, mais le lot ne les déclare pas).
- `RattrapageApercus::candidats()` parcourt l'index pour choisir son périmètre (lecture non bornée,
  écriture bornée) ; à revoir si le fonds dépasse quelques dizaines de milliers de pièces.

ETAT: fini
