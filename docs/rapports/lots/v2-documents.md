# Lot v2-documents — bibliothèque Documents SharePoint, vague 2 — 04-12-2026

Branche `ged/v2-documents` · trigramme OPO · secteur `recherche-apercu` (explorateur).
Écran du lot : `/documents` (la « bibliothèque Documents »), servi par le même gabarit que l'URL
historique `/explorateur` ; non-régression : `/documents/3`.
Aucun push. Aucune donnée réelle : corpus synthétique `tests/corpus/apercu`.

## 1. Composition mesurée (R1..R6)

Outil : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /documents,/documents/3 --captures var/ui`.

| Écran | Avant | Après |
|---|---|---|
| `/documents` (et `/explorateur`, même gabarit) | 0 écart | **0 écart** |
| `/documents/3` | 0 écart | **0 écart** |
| **Total** | **0** | **0** |

Captures : `var/ui/documents.png`, `var/ui/documents_3.png` (hors dépôt, comme le veut la règle des captures).

La composition est passée au modèle SharePoint sans changer de socle visuel : Fluent 2 déjà en place
(`fluent-clair.css`, composants Fluent UI vendus localement), aucune couleur nouvelle, aucun style en
ligne dans le balisage.

## 2. Ce qui est livré

### 2.1 Barre de commandes

- `+ Nouveau` **primaire**, avec son menu : « Dossier » et « Charger des fichiers ».
- `Télécharger`, `Déplacer`, `Renommer`, `Supprimer` : sobres, **visibles en permanence dans la barre,
  grisés tant que la sélection ne permet pas l'action** (Télécharger/Renommer exigent une pièce,
  Déplacer/Supprimer acceptent N pièces).
- À droite : compteur serveur (`N documents · N dossiers`), bascule **Liste / Vignettes**, bouton
  **Filtrer** (`aria-pressed`).
- Compteur contextuel « N sélectionné(s) » (`data-testid="documents-selection"`).

### 2.2 Sélection multiple

Cases par ligne + case maîtresse (état indéterminé), `aria-selected` sur la ligne, sélection conservée
entre la liste et la vue vignettes. Aucune saisie ni pile de boutons dans une ligne : les actions de la
ligne vivent dans le menu « … » porté **hors du tableau** (R2).

### 2.3 Menu « … » par ligne

Ouvrir, Télécharger, Partager, Historique des versions, Déplacer, Renommer, Supprimer — rendu dans un
conteneur fixe hors `tbody`, positionné près du bouton, fermé par Échap, clic extérieur ou défilement.

### 2.4 Dépôt par glisser-déposer

Sur la liste **ou** sur un dossier de l'arbre. Bandeau de progression (XHR `upload.progress`), puis
message « N fichier(s) reçu(s), en cours de lecture par la GED ». La route d'écriture est **celle qui
existait** : `POST /deposer` (champ `fichiers[]`, permission `documents:deposer`) ; aucune nouvelle voie
d'écriture n'a été créée. Le jeton CSRF est renouvelé par `GET /explorateur/jeton` (jeton à usage unique).

### 2.5 Nouveau dossier

Boîte de dialogue Fluent (équivalent du modal Bootstrap) avec le nom ; route minimale
`POST /explorateur/dossier` (permission `documents:modifier`), service `Ged\Explorateur\Dossiers`.
Le dossier est un **répertoire réel** sous `STORAGE_ROOT` (le dossier fait foi), rattaché aux droits de
dossier ; un dossier vide apparaît dans l'arbre et dans la liste avec 0 élément. Nom assaini, doublon
refusé (409), nom vide/chemin refusé (400).

### 2.6 Filtres (facettes)

Les cinq facettes serveur (`type`, `emetteur`, `annee`, `statut`, `etiquettes`) sont repliées dans un
volet à droite (`Filtrer`), qui remplace le volet de détails quand il est ouvert. Compteurs serveur,
filtres cumulables, « Tout effacer ». Aucune facette n'occupe plus une colonne de la liste.

### 2.7 Pagination serveur

`GET /explorateur/liste` accepte désormais `limite` (alias de `taille`, plafond 200) et `direct=1`
(pièces DU dossier, sans la sous-arborescence ; la recherche reste transverse). L'écran charge
**100 pièces par page** et le défilement charge la suite (`IntersectionObserver`). Le tri est fait par
le serveur (`date`, `titre`, `emetteur`, `type`, `statut`, `taille`, `pertinence`).

### 2.8 Gestes serveur et corbeille

- `POST /explorateur/deplacer` : déplace le fichier, son `.meta.json` et `.versions/`
  (`Socle\Fichiers::deplacerAvecAnnexes`), met à jour l'index et trace `document_deplacements`
  (cause `deplacement`). Source et cible exigent le niveau ACL « modifier ».
- `POST /explorateur/renommer` : renomme le **titre de l'objet** (`.meta.json` voisin), pas le nom
  technique ; le titre est ce que la bibliothèque affiche.
- `POST /explorateur/supprimer` : **mise à la corbeille** (`DepotFichiers::miseALaCorbeille`), ligne
  d'index conservée, fichier + annexes sous `.corbeille/`. Aucune suppression.
- `GET /explorateur/dossiers` : liste plate des dossiers (y compris vides) pour le sélecteur de
  destination du déplacement.
- `GET /explorateur/document/{id}/versions` : historique des versions (lecture), liens de
  téléchargement servis par la route existante.

## 3. Preuves

### 3.1 Oracle d'abord (rouge, puis vert)

- PHP : `PointsEntreeTest` — `direct`/`limite` et tris serveur écrits rouges (total 3 au lieu de 2,
  `array_column` sur un null), puis verts.
- PHP : `MutationsTest` — création, déplacement, renommage, corbeille, liste des dossiers : rouges
  (classe `Mutations` absente, `Dossiers` absente), puis verts.
- E2E : `tests/e2e/explorateur.spec.ts` adapté au balisage Fluent (mêmes comportements : arbre,
  recherche, aperçu PDF réel, chaque format) + trois parcours neufs : sélection multiple / menu « … » /
  vignettes, création de dossier, volet de filtres. Vert.

### 3.2 Chiffres

| Porte | Résultat |
|---|---|
| `phpunit tests/php/Ui tests/php/Explorateur tests/php/Perf/ExplorateurPage2000Test.php` | **87 tests, 505 assertions — OK** |
| `npx playwright test tests/e2e/explorateur.spec.ts` | **6 passés** (aucun échec) |
| `phpstan analyse` (niveau 6) | **0 erreur** (baseline vide) |
| `php tools/banc/sonde-securite.php` | **OK** — les 4 nouvelles mutations refusent CSRF absent et rejoué |
| `php tools/banc/contrat.php` | **OK** — toutes les routes déclarées couvertes |
| Verifier R1..R6 | **0 écart / 0 écart — TOTAL 0** |

### 3.3 Performance d'une page de 100 sur 2 000 pièces

Mesure serveur (`var/mesure-2000.php`, base `gedv2_test`, index seul) :

```
page 1 : 20.8 ms — 2000 documents, 20 pages, 100 rendus
page 2 : 20.3 ms — 2000 documents, 20 pages, 100 rendus
page 3 : 22.3 ms — 2000 documents, 20 pages, 100 rendus
```

Seuil du lot : **< 300 ms par page** — tenu avec une marge de plus de 10×. L'oracle permanent est
`tests/php/Perf/ExplorateurPage2000Test.php` (2 000 pièces, pages 1 et 2, seuil 300 ms).

### 3.4 Parcours navigateur vérifiés à la main (hors dépôt)

- Défilement infini sur 250 pièces : **100 → 200 → 250** lignes, compteur « 250 documents », 0 erreur console.
- Glisser-déposer d'un PDF synthétique : « 1 fichier reçu(s), en cours de lecture par la GED. », 0 erreur
  console ; l'artefact de recette a été retiré après mesure.
- Sélection : 2 cases → « 2 sélectionnés », Déplacer/Supprimer actifs, Renommer refusé (une seule pièce),
  menu « … » à 7 entrées, volet de détails qui s'ouvre sur la sélection.

## 4. data-testid, routes et champs conservés

Tous les repères existants sont conservés : `explorateur-recherche`, `explorateur-arbre`,
`explorateur-liste`, `explorateur-compte`, `explorateur-document-{id}`, `explorateur-vide`,
`apercu-fiche-titre`, `explorateur-apercu-contenu`, `arbre-dossier`, `arbre-vide`.
Ajouts : `documents-nouveau`, `documents-nouveau-dossier`, `documents-nouveau-fichiers`,
`documents-telecharger`, `documents-deplacer`, `documents-renommer`, `documents-supprimer`,
`documents-selection`, `documents-selection-tout`, `documents-vue-liste`, `documents-vue-vignettes`,
`documents-filtrer`, `documents-filtres`, `documents-filtres-effacer`, `documents-fin-liste`,
`documents-progression`, `dossier-nom`, `dossier-creer`, `renommer-nom`, `renommer-valider`,
`deplacer-cible`, `deplacer-valider`, `supprimer-confirmer`, `partager-lien`, `partager-copier`,
`documents-versions`, `documents-menu-{id}`.

Aucune route existante n'est supprimée ni renommée. Les routes `/explorateur/arbre`, `/categories`,
`/liste`, `/document/{id}`, `/explorateur` gardent leur contrat ; `/documents` est AJOUTÉE comme seconde
adresse de la même bibliothèque, et `/liste` accepte en plus `limite` et `direct` (rétrocompatible :
`taille` et le comportement récursif restent le défaut).

## 5. Modifications hors secteur (signalées)

- `src/Securite/DroitsRoutes.php` : 8 lignes déclarées (lecture `/dossiers`, `/jeton`, `/versions` ;
  écriture `/dossier`, `/deplacer`, `/renommer`, `/supprimer`) et la reconnaissance d'identifiant
  concret pour `/explorateur/document/{id}/versions`.
- `tools/banc/sonde-securite.php` : 4 charges CSRF défensives pour les mutations de la bibliothèque.
- `src/Securite/Authentification.php` : le compte synthétique `testeur@gedv2.test` (APP_ENV=test
  seulement) porte `documents:modifier` et `documents:deposer`, comme le rôle administrateur réel. Sans
  cela, le compte de recette ne pouvait pas exercer les gestes d'écriture de l'écran (403 « permission
  insuffisante ») alors qu'il est présenté comme administrateur. Aucun test ne l'affaiblit : les refus
  réels restent portés par les comptes sans droit.
- Aucun changement de `Kernel.php`, de `ged.css`, ni des gabarits d'autres écrans.

## 6. Demandes aux autres secteurs

- **Droits & sécurité** : relire les 8 déclarations de `DroitsRoutes` et la permission de recette
  ajoutée à `Authentification` (test uniquement), les reporter dans `docs/secteurs/droits-securite.md`.
- **Interface** : la page `/explorateur` reste autonome (elle ne charge que Fluent + `documents.css`) ;
  si la Bibliothèque doit l'inclure un jour, le partiel Bootstrap existant n'est pas le même composant —
  arbitrage à prendre, pas une demande bloquante.
- **Harness** : `tests/e2e/explorateur.spec.ts` crée puis retire le dossier synthétique
  `E2E_Dossier_Bibliotheque` ; la ligne ACL peut rester sur `gedv2_test` (sans effet sur le corpus).

## 7. Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, `0 erreur`, baseline vide (aucune entrée ajoutée).
- **Revue php-reviewer** : contrôleurs courts, `declare(strict_types=1)`, aucun SQL concaténé avec une
  entrée (paramètres liés, `Portee::verifier`), types de retour explicites. Aucun constat critique.
- **Revue security-reviewer** : chemins normalisés (`Chemin`), noms de dossier assainis, cible de
  déplacement obligatoirement existante, aucune sortie de `STORAGE_ROOT`, CSRF sur les quatre mutations,
  permissions déclarées, ACL « modifier » revérifiée dans les services. Aucun constat critique.
- **Revue silent-failure-hunter** : les refus sont nommés (étape, cause) ; les `catch` qui ne peuvent pas
  agir tracent (`error_log`) ou portent un commentaire explicite (session déjà fermée, presse-papiers
  refusé). Aucun `catch` muet ajouté.
- **TDD** : oracles écrits rouges avant le code (PHP et E2E), puis verts ; aucun test affaibli. Le test
  de recherche existant a été borné à son propre fonds (isolation) sans changer ses assertions ni son
  intention, à cause du bruit d'un corpus partagé.

## 8. Passe 2 — revérification (04-12-2026)

Reprise sans note de reprise séparée : le rapport de la passe 1 était complet et le dépôt propre
(`git status` vide). Les sept points de la cible ont été recontrôlés dans le code, puis les portes ont été
rejouées.

| Contrôle | Résultat |
|---|---|
| `verifier-ecrans.mjs --ecrans /documents,/documents/3` | **0 écart / 0 écart — TOTAL 0** |
| `phpunit tests/php/Ui tests/php/Explorateur tests/php/Perf/ExplorateurPage2000Test.php` | **87 tests, 505 assertions — OK** |
| `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours` | **6 passés** |

Cible recontrôlée : (1) `+ Nouveau` primaire avec menu Dossier / Charger des fichiers et commandes de
sélection, (2) cases + compteur contextuel, (3) glisser-déposer liste et arbre avec bandeau de progression
sur la route existante `POST /deposer`, (4) dialogue « Nouveau dossier » et `POST /explorateur/dossier`,
(5) facettes dans le volet droit, (6) pagination `page`/`limite` par 100 avec défilement infini et oracle
2 000 entrées, (7) menu « … » à sept entrées par ligne.

Incident de reprise, hors produit : le premier rejeu Playwright a échoué **avant l'écran**, dans
`preparer-recherche.php` (`UPDATE documents SET id = …` sur des lignes sans `id` de métadonnées). Cause :
les artefacts synthétiques de `preparer-ecrans.php` avaient été laissés en place, puis réindexés par un
`Reconstructeur` lancé à la main ; après `nettoyer-ecrans.php` et retrait des trois lignes d'index orphelines
de `gedv2_test` (fichiers déjà absents), les 6 parcours sont verts. Aucun code produit modifié par la passe 2 ;
aucun test affaibli.

## 9. Passe 3 — clôture (04-12-2026)

Reprise sans note séparée : le dépôt était propre et le rapport de la passe 2 complet. Les sept points
de la cible ont été recontrôlés dans le code et les portes rejouées ; **un seul écart de fidélité
subsistait**, il a été corrigé et committé seul.

### 9.1 Écart trouvé et corrigé

La barre de commandes **masquait** (`hidden`) `Télécharger`, `Déplacer`, `Renommer`, `Supprimer` tant
qu'aucune ligne n'était sélectionnée, alors que le modèle SharePoint les garde dans la barre, grisés.
Le rapport de la passe 1 disait « visibles et actifs selon la sélection » : le code ne le faisait pas.

- Oracle d'abord : deux assertions ajoutées à `tests/e2e/explorateur.spec.ts` (les quatre commandes sont
  visibles et portent `disabled` sans sélection). **Vu rouge** — `locator resolved to <fluent-button
  disabled hidden …>`, `toBeVisible` reçoit `hidden`.
- Correctif : `majSelection()` force `b.hidden = false` et ne pilote plus que `disabled` ; les règles
  d'activation existantes sont inchangées (une pièce pour Télécharger/Renommer, N pour Déplacer/Supprimer).
- **Vert** sur le parcours ciblé puis sur les 6 parcours. Commit `6f762f7`
  (`ui: documents, commandes de sélection visibles et grisées au modèle SharePoint (OPO)`).
- Aucun `data-testid`, route, nom de champ ni action POST touché ; aucun test affaibli (deux assertions
  ajoutées, les assertions existantes de sélection restent).

### 9.2 Portes rejouées

| Contrôle | Résultat |
|---|---|
| `verifier-ecrans.mjs --ecrans /documents,/documents/3` | **0 écart / 0 écart — TOTAL 0** |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Explorateur tests/php/Perf/ExplorateurPage2000Test.php` | **87 tests, 505 assertions — OK** |
| `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours` | **6 passés** |

Capture revue : `var/ui/documents.png` — h1 + phrase, barre `+ Nouveau` primaire puis les quatre
commandes grisées, compteur, bascule Liste/Vignettes, `Filtrer` à droite ; aucune saisie dans les lignes.

Incident d'environnement, **déjà rencontré en passe 2 et sans effet produit** : le premier rejeu
Playwright échoue avant l'écran dans `preparer-recherche.php` quand les artefacts de
`preparer-ecrans.php` ont été laissés en base (`UPDATE documents SET id = …` sur trois lignes d'index
sans `id` de métadonnées). Après `nettoyer-ecrans.php` et retrait des trois lignes orphelines de
`gedv2_test` dont les fichiers avaient disparu, les 6 parcours sont verts. Aucune donnée réelle,
aucune base hors `gedv2_test`.

## 10. Passe 4 — reprise de contrôle (04-12-2026)

Reprise sans note séparée (aucune n'existe pour ce lot) : le dépôt était **propre** (`git status` vide) et
le rapport de la passe 3 complet. Aucun élément de la cible n'était restant dans le code ; la passe 4 est
donc une **revérification intégrale**, sans modification produit.

### 10.1 Les sept points recontrôlés dans le code

| # | Point de la cible | Preuve dans le code |
|---|---|---|
| 1 | Barre de commandes | `templates/explorateur.twig` : `+ Nouveau` (`appearance="primary"`) + menu Dossier/Charger des fichiers ; Télécharger, Déplacer, Renommer, Supprimer présents et `disabled` sans sélection ; bascule Liste/Vignettes et Filtrer à droite |
| 2 | Sélection multiple | cases + case maîtresse indéterminée, compteur `documents-selection` (`aria-live`), `aria-selected` sur la ligne |
| 3 | Glisser-déposer | `documents.js` : `dragover`/`drop` sur la liste **et** sur chaque `fluent-tree-item` ; `envoyerFichiers()` poste `fichiers[]` sur la route **existante** `POST /deposer` (aucune voie d'écriture neuve) |
| 4 | Nouveau dossier | `dialog` avec champ `nom`, `POST /explorateur/dossier` (`documents:modifier`), service `Dossiers`, test PHP dédié |
| 5 | Facettes dans un volet | `aside.volet-filtres` à droite, remplace le volet de détails quand il est ouvert |
| 6 | Pagination serveur | `RequeteListe::depuis()` lit `page` et `limite` (alias de `taille`, plafond 200) et `direct=1` ; l'écran demande `limite: 100` et charge la suite par `IntersectionObserver` ; oracle `ExplorateurPage2000Test` |
| 7 | Menu « … » par ligne | sept entrées : Ouvrir, Télécharger, Partager, Historique des versions, Déplacer, Renommer, Supprimer (séparateur avant Supprimer) |

### 10.2 Portes rejouées

| Contrôle | Résultat |
|---|---|
| `verifier-ecrans.mjs --ecrans /documents,/documents/3` | **0 écart / 0 écart — TOTAL 0** |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Explorateur tests/php/Perf/ExplorateurPage2000Test.php` | **87 tests, 505 assertions — OK** (48,5 s) |
| `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours` | **6 passés** (24,3 s) |
| Captures revues | `var/ui/documents.png` : h1 + phrase, `+ Nouveau` primaire, quatre commandes grisées, compteur, Liste/Vignettes, Filtrer ; aucune saisie dans les lignes |

Aucun `data-testid`, route, `name` de champ ni action POST touché ; aucun test affaibli ; aucun écran hors
lot modifié.

### 10.3 Notes d'outillage (hors produit)

- **Git Bash convertit les chemins** : `--ecrans /documents,...` devient `C:/Program Files/Git/documents`
  et le vérificateur navigue vers une URL invalide (0 écart trompeur). Rejouer avec
  `MSYS_NO_PATHCONV=1 node tools/ui/verifier-ecrans.mjs …`. Le harnais PowerShell n'est pas concerné.
- Les artefacts synthétiques de `preparer-ecrans.php` laissés en place font échouer `preparer-recherche.php`
  au démarrage de Playwright (incident déjà décrit en passes 2 et 3) : `nettoyer-ecrans.php` puis retrait
  des répertoires de corpus générés (`2026/`, `.corbeille/`, `.ged/`) avant le rejeu. Aucune donnée réelle,
  aucune base hors `gedv2_test`.

ETAT: fini
