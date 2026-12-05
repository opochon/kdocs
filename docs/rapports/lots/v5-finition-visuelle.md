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
| Icône « Accueil » identique à « À traiter » | **Corrigé** : icône maison (`icones.twig`, `Rail.php`) | capture ; `RailMenuTest` (données inchangées) |

### Main (`/documents`)

| Écart | Traitement | Preuve |
|---|---|---|
| Fil d'Ariane cliquable | **Vérifié et testé** : `Documents › 2026 › Facture`, chaque niveau intermédiaire est un lien ; le test d'écran vérifie le rendu et le parcours Playwright clique le dossier | `DocumentsFinitionTest` ; `documents-v5.spec.ts` |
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
