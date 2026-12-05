# Lot v5 — finition visuelle (verdict du 05.12)

Agent : DeepCode (correcteur, trigramme OPO) · Branche : `ged/v5-fin-documents` · 05.12.2026.
Référence : `C:\maquettes-kged` (hors dépôt), `captures/Main.png`, `sources/Main.dc.html`,
`sources/Entete.dc.html`, `sources/Rail.dc.html`. Captures de contrôle : `var/ui/final/`
(`documents.png`, `facture-doc3.png`).

## Périmètre et chemins

| Secteur | Chemins |
|---|---|
| Interface | `templates/explorateur.twig`, `templates/partiels/{entete,rail,icones}.twig`, `public/assets/css/{documents,fluent-ged}.css`, `public/assets/js/documents/documents.js`, `src/Ui/Rail.php`, `tools/ui/maquettes.json`, `tests/php/Ui/DocumentsFinitionTest.php`, `tests/e2e/`, `docs/secteurs/interface.md` |
| Explorateur (données de liste) | `src/Explorateur/Liste.php` (champ `numero` lu dans le `.meta.json`) |
| Aperçu (correctif partagé minimal) | `public/assets/js/apercu/pdf.js` (cache PDF invalidé par une annulation) |
| Préparations de test | `tests/e2e/preparer-ecrans.php`, `preparer-courrier.php`, `preparer-reconstruction-index.php`, `preparer-pdfa.php`, `personas/preparer-personas.php` |

Aucune route n'a changé : `tools/ui/maquettes.json` garde `Main → /documents`.

## Écarts du verdict — traitement

### Écarts transverses (toutes pages)

| Écart | Traitement | Preuve |
|---|---|---|
| Bouton « Nouveau » de l'en-tête sans flèche de menu | **Corrigé** : `dropdown-toggle` retiré, menu conservé par `data-bs-toggle`, proportions 32 px / 14 px de `Entete.dc.html` | `var/ui/final/documents.png` ; `DocumentsFinitionTest::testLeNouveauDeLEnteNeteNaPasDeFlecheDeMenu` |
| Section Administration dépliée | **Corrigé** : repliée en une entrée « Administration › » (`details`), les sept écrans restent atteignables d'un clic | `Rail.twig` ; captures ; R10/R11 à 0 sur 16 routes |
| « Mes réglages » en pied de menu | **Déplacé** dans le menu du compte (`avatar-reglages`), jamais retiré du produit | `reglages.spec.ts` (ouvre l'avatar) ; `DocumentsFinitionTest` |
| Badge « À traiter » 129 / Workflows 0 | **Non corrigé** : données de l'instance, explicitement hors écarts par le verdict | — |
| Icône « Accueil » identique à « À traiter » | **Corrigé** : icône maison (`icones.twig`, `Rail.php`) | capture ; `DocumentsFinitionTest::testLAccueilPorteUneMaisonEtMesReglagesViventDansLeMenuDuCompte` |

### Main (`/documents`)

| Écart | Traitement | Preuve |
|---|---|---|
| Fil d'Ariane cliquable | **Corrigé en passe 2** : `Documents › 2026 › Facture`, chaque niveau intermédiaire est un lien qui porte l'ADRESSE du dossier (`/documents`, `/documents?dossier=2026`), plus un `href="#"` de maquette ; le clic reste sans rechargement, le lien copié ou ouvert sans script rend le dossier | `documents-v5.spec.ts` (passe 2) ; `var/ui/final/facture-doc4.png` |
| Colonnes Émetteur / N° · titre / Date / Montant CHF / Statut | **Corrigé** : profil Facture déjà ordonné, `N° · titre` passe sur deux lignes (`n° 4471` puis le titre), la pastille n'est plus dupliquée sous le titre | `var/ui/final/facture-doc3.png` |
| Icône PDF et menu « … » par ligne | **Vérifié** : l'icône PDF et le menu de ligne existaient ; rendus dans le profil Facture | capture ; `documents-v5.spec.ts` |
| Barre de commandes surchargée | **Corrigé / déplacé** : champ Rechercher et bouton Colonnes retirés de la barre et **déplacés dans le volet Filtrer** ; « Filtrer » devient une icône ; services Charger/Vues/Déposer dans le menu « … » de la barre | `DocumentsFinitionTest::testLaBarreDeCommandesEstReduiteMaisGardelesFonctions` ; `explorateur.spec.ts`, `listes-v2.spec.ts` |
| Flèche de menu sur « Nouveau » de la barre | **Corrigé** : bouton simple, le menu « … » porte les services | `documents-v5.spec.ts` |
| Volet de droite ouvert sur Aperçu, titre + sous-titre, « Ouvrir en plein écran » et « Page 1 / N » | **Corrigé** : Aperçu par défaut ; titre du document, sous-titre `Type · taille · vN` ; bouton de pages alimenté par `pages` du document (jamais codé en dur) ; actions masquées quand aucun document n'est choisi | `var/ui/final/facture-doc3.png` ; `DocumentsFinitionTest::testLeVoletDOuvreSurApercuEtPorteLeNumeroDePage` |
| Arbre « Bibliothèque » + « + », sans sous-titre Dossiers, année courante dépliée, dossier actif, compteurs à droite | **Corrigé** : un seul titre avec son « + » ; à la racine l'année courante (2026, date réelle) est dépliée avec ses six sous-dossiers ; dossier actif surligné ; compteurs collés au bord droit | `var/ui/final/documents.png` ; R13 à 0 |
| Densité des lignes (~53 px) et taille des en-têtes | **Corrigé** : lignes à 52 px, en-têtes à 12 px | capture ; R1–R13 à 0 |
| État « racine sans document sélectionné » | **Non corrigé** : état de données, explicitement « pas une erreur » dans le verdict ; le volet dit « Sélectionnez un document… » | `var/ui/final/documents.png` |

## Données de démonstration (fictives)

`tests/e2e/preparer-ecrans.php` dépose, dans le fonds de test `tests/corpus/apercu/documents`
uniquement, les six sous-dossiers de l'année courante — Contrat, Courrier, Décompte, Facture,
Police d'assurance, Relevé — et des pièces synthétiques avec numéro, montant et statuts
(`Classé auto`, `À contrôler`, `Validé`). Aucun nom de client, aucune donnée réelle.
La préparation est idempotente : une pièce retrouvée par titre + dossier est réactivée, une ligne
d'index sans fichier est remplacée par un dépôt synthétique propre (l'index de test est
reconstructible). Les pièces déjà présentes ne sont jamais réécrites.

## Correctif partagé minimal (aperçu PDF)

`public/assets/js/apercu/pdf.js` : un affichage annulé pendant le chargement détruisait le document
PDF.js resté dans le cache partagé ; le rendu suivant du MÊME document réutilisait alors un document
invalidé et la barre « Page 1 / N » restait vide (observé au clavier : `Home` puis `Entrée`).
Le cache n'est plus détruit par l'annulation ; un chargement annulé est explicitement rechargé.
Correctif d'une fonction, signalé ici car le fichier appartient au secteur Recherche & aperçu.

## Tests et preuves

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Ui/DocumentsFinitionTest.php` | **6 tests, 40 assertions, OK** (nouvel oracle d'écran) |
| `php vendor/bin/phpunit tests/php/Explorateur` | **35 tests, 281 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Ui` | **140 tests, 775 assertions** ; 2 échecs connus `DepotPartoutTest` (rename Windows, hors lot) |
| Playwright, 16 fichiers d'écrans touchés | **70 / 70 passed** |
| Playwright `cadre-v5` + `documents-v5` après correctif | **16 / 16 passed** |
| Playwright `explorateur` + `listes-v2` après correctif | **15 / 15 passed** |
| `node tools/ui/verifier-ecrans.mjs` (16 routes, compte `mesure-ecrans@gedv2.test`) | **0 écart, 16 × HTTP 200, R1–R13** |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur** |

## Passe 2 (correcteur) — vérification et clôture du 05.12

Reprise sans refaire : le rapport et l'état du dépôt sont relus, puis CHAQUE écart de l'extrait du
verdict est re-mesuré sur l'écran rendu (serveur `gedv2_test`, corpus `tests/corpus/apercu/documents`).

**Mesures refaites** (DOM Chromium, 1600 × 1000, dossier `2026/Facture`, compte `testeur@gedv2.test`) :

- lignes de liste **52 px**, en-têtes de colonne **12 px / 600** — densité de la maquette (~53 px) tenue ;
- colonnes visibles dans l'ordre Émetteur, N° · titre, Date, Montant CHF, Statut, précédées de la case
  et de l'icône de type (PDF), suivies du menu « … » ; `N° · titre` sur deux lignes ;
- barre : `Nouveau` (primaire, sans flèche) + `Importer`, puis Liste/Vignettes, icône Filtrer, « … » et
  icône info ; `vue mémorisée pour ce dossier` à droite ;
- volet ouvert sur **Aperçu**, titre = nom du document, sous-titre `Type · taille · vN`,
  `Ouvrir en plein écran` + `Page 1 / N` alimenté par les pages réelles ;
- rail : maison pour Accueil, Administration repliée, pas de « Mes réglages » en pied
  (l'entrée vit dans le menu du compte, `avatar-reglages`) ; Bibliothèque = un titre + « + »,
  année courante dépliée, dossier actif surligné, compteurs au bord droit.

**Écart résiduel trouvé et corrigé** : le fil d'Ariane était cliquable mais ses liens portaient
`href="#"` (comme la maquette, qui est une maquette). Ce n'est pas « un vrai fil cliquable » : clic
milieu, copie du lien et ouverture sans script perdaient le dossier. `adresseDossier()` rend
désormais l'adresse serveur (`/documents`, `/documents?dossier=2026`, `%2F` encodé), le clic restant
pris en charge sans rechargement. Oracle écrit ROUGE d'abord (`expected "/documents", received "#"`),
puis VERT. `/explorateur` (URL historique) garde son chemin.

**Contrôles de la passe 2** :

| Vérification | Résultat |
|---|---|
| `npx playwright test documents-v5 --grep "fil d’Ariane"` | **rouge avant** (`href="#"`), **1 passed** après |
| `npx playwright test documents-v5 cadre-v5 explorateur` | **28 / 28 passed** (fil, barre, volet, arbre, clavier, R12/R13) |
| `node tools/ui/verifier-ecrans.mjs` — 15 routes du cadre commun | **0 écart**, R1–R13, HTTP 200 partout |
| `php vendor/bin/phpunit tests/php/Ui/DocumentsFinitionTest.php` | **6 tests, 40 assertions, OK** |
| Capture de contrôle après correctif | `var/ui/final/facture-doc4.png` comparée à `captures/Main.png` : structure conforme (les nombres et le millésime diffèrent : données) |

Aucun `data-testid`, route, `name` de champ ni action POST touché ; aucun test affaibli ni supprimé ;
aucune donnée réelle (le fonds de démonstration est synthétique et reste hors dépôt).

## Passe 3 (correcteur) — reprise du 05.12, aucun écart restant du verdict

Reprise sans refaire : rapport et état du dépôt relus, arbre propre, HEAD `29702db`. Les corrections de
la passe 2 sont re-mesurées sur une instance fraîchement préparée (`php tests/e2e/preparer-ecrans.php`,
serveur `127.0.0.1:8871`, `gedv2_test`, fonds `tests/corpus/apercu/documents`).

**Mesures de la passe 3** (Chromium, 1440 × 900, compte `testeur@gedv2.test`) :

- `/documents` : **0 écart** ; lignes à **52 px** (dossiers) et **57 px** (pièces, dont le titre tient
  sur deux lignes), en-têtes de colonne **12 px / 600** ;
- `?dossier=2026%2FFacture` : colonnes **Émetteur, N° · titre, Date, Montant CHF, Statut** ; le fil
  porte de vraies adresses (`Documents` → `/documents`, `2026` → `/documents?dossier=2026`, `Facture`
  courant), plus aucun `href="#"` ; `N° · titre` sur deux lignes ; icône PDF et menu « … » par ligne ;
- en-tête : `Nouveau` sans `dropdown-toggle` ; **maison** pour Accueil, **tiroir** distinct pour À traiter ;
- rail : `Administration` repliée en **une** entrée, aucune entrée `menu-reglages`, `avatar-reglages`
  présent dans le menu du compte ; Bibliothèque = un titre + « + », année courante ouverte, compteurs
  au bord droit ;
- volet : **Aperçu** actif par défaut, titre du document, sous-titre `Type · taille · vN`,
  `Ouvrir en plein écran` et `Page 1 / N` alimenté par les pages réelles ;
- capture `var/ui/passe3/documents.png` comparée à `captures/Main.png` : structure conforme (les
  compteurs, le millésime et les pièces diffèrent : données de test, explicitement hors écarts).

**Élément restant trouvé et traité** : l'écart « icône maison » et le déplacement de « Mes réglages »
étaient corrigés dans le produit mais n'avaient **pas d'oracle PHPUnit de rendu HTML** (seule la
capture le montrait). `DocumentsFinitionTest::testLAccueilPorteUneMaisonEtMesReglagesViventDansLeMenuDuCompte`
verrouille désormais la maison de `menu-tableau-de-bord`, le tiroir distinct de `menu-a-traiter` et la
présence de `avatar-reglages` (fonction déplacée, jamais retirée). Le comportement était déjà vert :
c'est un test de non-régression, pas une nouvelle correction.

| Vérification (passe 3) | Résultat |
|---|---|
| `node tools/ui/verifier-ecrans.mjs --ecrans /documents` | **0 écart**, HTTP 200 |
| `node tools/ui/verifier-ecrans.mjs` — 15 routes du cadre commun | **0 écart**, R1–R13 ; `/archives` répond 403 pour ce compte (droit `archivage:consulter` absent : état de droits, couvert par le lot administration) |
| `php vendor/bin/phpunit tests/php/Ui/DocumentsFinitionTest.php` | **7 tests, 43 assertions, OK** (dont le nouvel oracle maison / réglages) |
| `php vendor/bin/phpunit tests/php/Ui` | **140 tests, 775 assertions**, 2 échecs préexistants `DepotPartoutTest` (rename Windows) |
| Capture de contrôle | `var/ui/passe3/documents.png` vs `captures/Main.png` : structure conforme |

Aucun `data-testid`, route, `name` de champ ni action POST touché par cette passe ; aucun test affaibli
ni supprimé ; aucune donnée réelle.

## Passe 4 (correcteur) — rejeu du 05.12, aucun élément restant

Reprise sans refaire : note et rapport relus, arbre propre au commit `d57efa1`. Aucun écart de
l'extrait du verdict n'était restant ; cette passe rejoue donc les mesures de la passe 3 sur une
instance fraîchement préparée (`php tests/e2e/preparer-ecrans.php`, serveur `127.0.0.1:8871`,
`gedv2_test`, fonds `tests/corpus/apercu/documents`) et refait les captures de contrôle en 1600 × 1000,
taille de la maquette.

**Mesures de la passe 4 :**

- `node tools/ui/verifier-ecrans.mjs` — **18 routes de `tools/ui/maquettes.json`** (compte de mesure
  `mesure-ecrans@gedv2.test`, qui porte le rôle admin) : **0 écart**, R1–R13, HTTP 200 partout, y
  compris `/documents/209` (Fiche) et `/documents/9001/conflit` ; captures dans
  `var/ui/passe4-mesure/` ;
- le compte `testeur@gedv2.test` garde `/documents` à **0 écart** et `/archives` à 403 : c'est l'état
  de droits voulu par `cadre-v5.spec.ts` (ce compte n'a pas `archivage:consulter`), pas un écart
  visuel ;
- `npx playwright test documents-v5 cadre-v5 explorateur` : **28 / 28 passed** ;
- `php vendor/bin/phpunit tests/php/Ui/DocumentsFinitionTest.php` : **7 tests, 43 assertions, OK** ;
- `php vendor/bin/phpunit tests/php/Ui tests/php/Explorateur` : **176 tests, 1 059 assertions** ;
  seuls les 2 échecs Windows connus `DepotPartoutTest` (`rename()` « Accès refusé »), hors lot ;
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur** ;
- captures `var/ui/passe4/documents.png` (racine) et `var/ui/passe4/facture.png` (dossier Facture)
  comparées à `captures/Main.png` : **structure conforme** (en-tête avec `Nouveau` sans flèche, rail
  commun, Bibliothèque +, fil d'Ariane, profil Facture, volet Aperçu). Les différences sont des
  données : millésime 2026 au lieu de 2025, compteurs et pièces du fonds de test, racine sans pièce
  sélectionnée — états explicitement hors écarts par le verdict.

Aucun code n'a changé dans cette passe : les treize écarts de l'extrait sont déjà traités (tableaux
ci-dessus), aucun `data-testid`, route, `name` de champ ni action POST n'a été touché, aucun test
affaibli ou supprimé, aucune donnée réelle.

## Limites et échecs préexistants (hors lot)

- **Personas** : 14/23 gestes verts après affectation du rôle RBAC dans la préparation. Les 9 restants
  visent des états antérieurs à la refonte « une seule bibliothèque » (ligne d'un document attendue à
  la racine alors que la racine liste des dossiers ; `arbre-dossiers` renommé `explorateur-arbre` ;
  filtre de recherche devenu un menu). Ces attentes ne sont pas celles du lot visuel ; elles sont
  signalées pour la couche 5, sans affaiblir les parcours.
- **PDF/A e2e** (`pdfa.spec.ts`) : la fiche de la pièce 544 n'est pas retrouvée après préparation ;
  les échecs PDF/A restent tolérés par la porte.
- **`DepotPartoutTest`** : `rename()` Windows « Accès refusé » sur deux cas, déjà connu.
- Le volet de droite garde « Ouvrir la fiche » sous les boutons de la maquette : fonction existante
  conservée, non listée comme écart.

## Porte qualité (ECC)

- **TDD** : `DocumentsFinitionTest` et les tests Playwright adaptés ont été écrits/rouges avant les
  corrections (colonnes, barre, onglet par défaut, arbre), puis verts. Aucun test supprimé ; les
  attentes adaptées vérifient le même comportement (menu replié ouvert avant le clic, libellé français
  d'une vue, route inconnue → 404 nommée, recherche ouverte depuis le volet Filtrer).
- **Analyse statique** : PHPStan 0 erreur, baseline inchangée.
- **php-reviewer** : aucune requête SQL construite par concaténation avec une entrée utilisateur ; le
  numéro de pièce est lu dans le `.meta.json` et échappé par Twig ; aucun `DELETE` dans `src/`.
- **security-reviewer** : aucun `data-testid`, route, nom de champ ni action POST retiré ; les
  services de la barre restent atteignables ; la section Administration suit toujours les droits de
  chaque route ; CSRF inchangé.
- **silent-failure-hunter** : l'aperçu vide est un état nommé ; une réponse illisible de l'arbre reste
  une erreur nommée ; le cache PDF ne laisse plus une barre de pages muette.

## Demandes

- **Recherche & aperçu** : le correctif de cache PDF ci-dessus est dans `public/assets/js/apercu/pdf.js` ;
  à reprendre dans son périmètre si le module évolue.
- **Harness / personas** : mettre à jour les gestes de la couche 5 sur la bibliothèque actuelle
  (racine = dossiers, `explorateur-arbre`, filtres de recherche) ; les 9 gestes rouges sont antérieurs
  à ce lot.

ETAT: fini
