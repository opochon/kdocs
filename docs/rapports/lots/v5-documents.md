# Lot v5-documents — Documents, Fiche et conflit de versions

Agent : DeepCode (correcteur, trigramme OPO) · Branche : `ged/v5-documents` · 05.12.2026.
Références : `Main.png` (Documents), `Fiche.png` (fiche), `Conflit.png` (deux versions), hors dépôt
`C:\maquettes-kged`. Cadre de départ : v5-cadre et refonte v4-documents-fluent, déjà fusionnés dans v2.

## Périmètre et chemins

| Secteur | Chemins |
|---|---|
| Interface | `templates/explorateur.twig`, `templates/ecrans/document.twig`, `templates/ecrans/conflit.twig`, `public/assets/css/{documents,fluent-ged}.css`, `public/assets/js/documents/documents.js`, `src/Ui/{Document,Ecrans}.php`, `tools/ui/maquettes.json`, `tests/e2e/`, `.gitignore`, `docs/ui/composants/conflit.md` |
| Fiche & rendu | `src/Fiche/{Docx,VersionMeta,Extraction,Module}.php`, `tests/php/Fiche/`, `docs/secteurs/fiche-rendu.md` |
| Explorateur | `src/Explorateur/Arbre.php` (un dossier caché n'est pas un dossier de bibliothèque) |
| Édition depuis le poste | `src/Edition/{Editeur,Api}.php` (commentaire de version facultatif, sidecar) |
| Droits & sécurité | `src/Securite/DroitsRoutes.php` (huit routes et chemins concrets) |
| Harnais | `tests/e2e/preparer-ecrans.php`, `tests/e2e/preparer-conflit.php`, `tests/e2e/{conflit-versions,explorateur,bibliotheque}.spec.ts` |

Aucun test n'a été supprimé ni affaibli : `explorateur` et `bibliotheque` ouvrent désormais le menu
« … » avant de cliquer `documents-charger` / `documents-vues` (mêmes `data-testid`, même comportement).

## 1. Documents (référence `Main.png`)

Livré :

- Barre permanente réduite à **`+ Nouveau`** et **`Importer`** ; `Charger un fichier…` et
  `Vues enregistrées…` déplacés dans le menu **« … »** (aucun `data-testid` supprimé) ; `Importer` ouvre le
  vrai champ de dépôt global.
- À droite, le libellé **« vue mémorisée pour ce dossier »** puis la bascule **Liste / Vignettes** en texte
  (S/M/L apparaît en vue Vignettes), `Filtrer` et `(i)` restent au bord droit.
- Compteur et droits remontés sous le titre (`N documents · N dossiers · droits hérités de …`), sans
  doublon dans la barre.
- Arrivée **sans case cochée** ; un clic de ligne consulte (volet de droite), il ne coche pas ; la
  sélection a sa **barre distincte** : `Ouvrir`, `Partager`, `Télécharger`, `Déplacer vers…`, `Classer…`,
  `Renommer`, `Mettre à la corbeille`, `Annuler la sélection`.
- Profil **Facture** : ouverture en Liste avec **Émetteur · N° · titre · Date · Montant CHF · Statut** ;
  une pièce synthétique est déposée directement dans `2026/Facture` par la préparation.
- Les dossiers cachés (`.versions`, `.corbeille`, `.apercu`, fonds technique `.e2e-conflit`) ne sont plus
  inventés dans l'arbre ni affichés comme dossiers de la bibliothèque.

## 2. Fiche (référence `Fiche.png`)

- Fil d'Ariane au-dessus du titre ; titre + type + statut + version + **« Extrait par vous jusqu'à HH:MM »**.
- Barre de commandes : **`Ouvrir dans Word`** primaire (format éditable), `Télécharger`, `Réintégrer`
  (copie modifiée + commentaire facultatif), `Annuler l'extraction`, `Nouvelle version`, `Partager`,
  `Déplacer`, `…` (Favori, historique, scellement).
- **Fichier source** `.docx` et **aperçu PDF généré** sont deux informations distinctes dans Propriétés ;
  la visionneuse reste celle du framework.
- Bandeau nommé dès qu'un conflit attend une décision, avec lien direct vers l'écran Conflit.
- L'onglet Versions affiche désormais **auteur**, **heure**, **commentaire** de chaque version et la
  **copie conservée d'un conflit** (téléchargeable), pas seulement « système / contenu archivé ».

## 3. Conflit de versions (référence `Conflit.png`)
### Le cas de bout en bout

1. v1 « Contrat de maintenance informatique 2027 » ; testeur **extrait** (version de départ notée, échéance).
2. « marie » dépose la **v2** pendant l'extraction (délais revus, commentaire).
3. testeur réintègre sa copie (durée + confidentialité).
4. La réintégration **ne remplace rien** : la v2 de Marie reste courante, la copie de testeur est écrite
   dans `.versions/<fichier>/.conflits/` avec son empreinte et son commentaire ; le conflit s'ouvre.

### Écran

- Bandeau jaune : qui a déposé, quand, et la phrase **« votre copie est conservée, rien n'est écrasé »**.
- Deux colonnes : version de l'autre (auteur, heure, commentaire, badge « version courante ») et
  « Votre copie » (partie de la vN, conservée), avec les changements **mot à mot** par rapport à la
  version de départ (`<del>` rouge, `<ins>` vert) et leur nombre.
- Quatre issues : **Fusionner dans Word (comparaison ouverte)**, **Déposer ma copie comme vN+1**,
  **Garder la version de l'autre et archiver ma copie**, **Demander à l'auteur**.
- Note explicite : quel que soit le choix, les trois textes restent dans l'historique.
- Téléchargement des trois copies (mienne, autre, départ) ; `Fusionner dans Word` rend un `.docx` de
  comparaison (deux textes + changements), sans modifier le fonds.

### Décisions, toutes prouvées

| Décision | Contenu courant | Ma copie | Historique |
|---|---|---|---|
| `deposer` | ma copie devient v3 | promue en version | v1, v2, v3 |
| `garder` | v2 de l'autre inchangée | conservée + téléchargeable | v1, v2, copie |
| `demander` | v2 inchangée | conservée | v1, v2, copie + trace `demande_auteur` |
| `fusionner` | v2 inchangée | conservée | les trois textes + `.docx` de comparaison |

Aucun octet perdu : les copies vivent dans `.versions/`, les métadonnées du conflit dans
`.versions/<fichier>/.conflits/<jeton>.json` (dossier fait foi), et l'auteur/commentaire de chaque version
dans `vNNN_*.meta.json`.

## 4. Écarts de composition avant / après

Mesure : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /documents,/documents/209,/documents/9001/conflit --captures …`.

| Écran | Avant (cadre v5) | Après |
|---|---|---|
| `/documents` | 0 écart mécanique, mais barre chargée (`Charger`, `Vue`, icônes seules), pas d'`Importer`, compteur dans la barre | **0 écart**, barre réduite, vue mémorisée nommée, Liste/Vignettes en texte |
| `/documents/209` | fiche fonctionnelle, en-tête avec icône, pas d'extraction, pas de source PDF distincte | **0 écart**, fil d'Ariane au-dessus, `Ouvrir dans Word`, extraction/réintégration, source + PDF |
| `/documents/9001/conflit` | écran inexistant | **0 écart**, nouvel écran conforme à `Conflit.png` |

Captures comparées aux références externes (`var/ui/final/`, 1600 × 1000) :
`documents.png` ↔ `Main.png`, `facture.png` ↔ `Main.png` (profil Facture),
`fiche-conflit.png` ↔ `Fiche.png`, `conflit.png` ↔ `Conflit.png`.
Écarts restants, hors périmètre : les comptes de test sont des adresses (`marie@gedv2.test`) et non des
initiales ; le corpus de mesure contient moins de pièces que la maquette ; la fiche garde sept onglets
(Notes, Liens, Partager, Relations sont des parcours V2-12d à `data-testid`, les regrouper les casserait).

### Passe 2 (correcteur) — deux défauts visuels corrigés

La mesure et la comparaison des captures ont été rejouées. Deux écarts réels, invisibles aux règles
mécaniques, ont été corrigés :

| Défaut constaté | Cause | Correction | Preuve |
|---|---|---|---|
| Volet de droite : « Invalid PDF structure », aucune vignette lisible pour la pièce du dossier Facture | la préparation déposait un faux PDF de 83 octets (en-tête + `%%EOF`, sans catalogue, page ni xref) | `pdfSynthetique()` écrit un PDF d'une page VALIDE (catalogue, page, flux, xref) avec titre, émetteur, date et montant synthétiques | `var/ui/passe2/facture-volet-valide.png`, test `documents-v5` |
| « vue mémorisée pour ce dossier » absente à 1440 px (largeur de mesure) | `@media (max-width: 1500px)` masquait le libellé | la recherche cède la place dès 1500 px ; le libellé reste affiché à 1440 et ne s'efface qu'à 1340 px | `var/ui/passe2-label/documents.png` (1440), `var/ui/passe2-label-1280/documents.png` (1280) |

`tests/e2e/documents-v5.spec.ts` (neuf) : prépare le dossier Facture, ouvre le volet sur la pièce,
exige `apercu-pdf`, `Page 1 / 1`, une toile réellement dessinée (> 150 px de large), aucune
`apercu-message`, et le libellé de vue mémorisée visible à 1440. Rejeu complet : R1–R13 **0 écart** à
1440 et 1280 ; Playwright **20/20** ; PHPUnit **249 tests, 1 348 assertions** ; PHPStan **0**.

## 5. Tests et portes

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Fiche` | **26 tests, 203 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Fiche tests/php/Edition tests/php/Ui tests/php/Explorateur` | **249 tests, 1 348 assertions, OK** (rejoué en passe 2) |
| Playwright `conflit-versions` (6 cas) | **6/6 passed** |
| Playwright `documents-v5` + `conflit-versions` + `explorateur` + `bibliotheque` | **20/20 passed** (passe 2) |
| `node tools/ui/verifier-ecrans.mjs` (3 routes, 1440 et 1280) | **0 écart**, HTTP 200, R1–R13 |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur** (passe 2) |

Oracle d'abord : `ExtractionConflitTest` a été écrit avant `Extraction` (9 erreurs « classe introuvable »),
puis vert ; deux défauts trouvés pendant le rouge ont été corrigés (titres d'articles dupliqués dans le
diff, appariement « Art. 5 supprimé / Art. 7 ajouté » transformé à tort en modification).
Aucun échec PDF/A invoqué.

## 6. Porte qualité (ECC)

- **TDD** : rouge avant code pour le service et pour les routes HTTP ; tests existants adaptés seulement
  sur le balisage de la barre (comportement conservé et rejoué).
- **Analyse statique** : PHPStan niveau 6, 0 erreur ; baseline inchangée.
- **Revue php-reviewer** : aucun SQL concaténé avec une entrée utilisateur ; les chemins de copies sont
  réduits à un `basename` avant lecture ; les jetons de conflit sont validés (`[a-f0-9]{8,32}`) avant tout
  accès disque ; écritures `.meta.json` atomiques (temporaire + renommage).
- **Revue security-reviewer** : les huit routes sont déclarées dans `DroitsRoutes` (lecture pour l'écran,
  `documents:modifier` pour extraire/réintégrer/trancher, `document.voir` pour les copies) ; CSRF central
  conservé ; aucune nouvelle route publique ; pas de secret ni de donnée réelle dans le dépôt.
- **Revue silent-failure-hunter** : chaque panne de lecture (versions, conflits, sidecars, métadonnées) est
  journalisée et rend un état neutre nommé à l'écran ; une erreur de geste rend une page 422 nommée
  (étape, cause, référence), jamais un 500 muet.

## 7. Limites et demandes

- **Socle** : `Reconstructeur` réinsère une version déjà présente quand l'index est vidé et que le contenu
  courant est aussi une archive (`Duplicate entry '2-2'`, observé sur un fonds de démonstration). Le lot
  place son fonds de démonstration dans un dossier caché pour ne pas gêner les autres parcours ; la cause
  reste à corriger côté propriétaire.
- **Concurrence de la base `gedv2_test`** : les préparations d'autres lots vident l'index entre deux
  mesures. Les préparations de ce lot prennent le verrou habituel et sont rejouées avant la mesure ; les
  parcours sont verts en série complète (20/20 en passe 2, 22/22 en passe 3).
- **`edition-serveur.spec.ts`** attend encore les anciens identifiants `ligne-{id}` / `ouvrir-fiche`
  (antérieurs à la refonte v4-documents-fluent) : échec préexistant, hors périmètre de ce lot.
- **Interface** : les sept onglets de la fiche (au lieu de cinq dans `Fiche.dc.html`) sont conservés tant
  que les parcours V2-12d ne sont pas adaptés.

## 8. Passe 3 (correcteur) — écarts de composition et cas de bout en bout

La passe 3 a relu les écrans RENDUS (captures 1600 et mesure 1440/1280) contre `Main.png`, `Fiche.png`
et `Conflit.png`, puis a corrigé ce que les règles mécaniques ne voient pas.

### Écarts trouvés et corrigés

| Écart | Cause | Correction | Preuve |
|---|---|---|---|
| Volet du dossier : « 0 document / 0 sous-dossier » face à la liste | à la racine, la liste est peinte depuis les données initiales du serveur, mais `rendreProprietesDossier()` n'était pas rappelé après ce premier rendu | rappel après le rendu initial ; test e2e qui compare les compteurs du volet aux lignes réelles | `var/ui/passe3-final/documents-1600.png` ; `documents-v5.spec.ts` (2e cas) |
| Sous-titre : « droits du dossier de ce document » au lieu de « droits hérités de 2026 » | libellé conditionnel dès qu'une pièce était ouverte | on nomme toujours l'origine réelle ; « droits propres » seulement si l'ACL ne les hérite pas | capture Facture ; assertion e2e sur `[data-droits-dossier]` |
| Barre de commandes de la fiche sur deux rangées, avec un champ de saisie au milieu des boutons | `Réintégrer` portait un champ fichier + un `input` commentaire, et `Nouvelle version` un bouton `Envoyer`, tous deux dans `.actions` | les deux gestes ouvrent un dialogue Bootstrap (fichier + commentaire + pied Annuler/Valider) ; `Déplacer vers` ; `Historique des versions` passe dans « … » | `var/ui/passe3/fiche-word-2.png`, `var/ui/passe3/dialogue-reintegrer.png` |
| Colonne Émetteur coupée à 130 px (« Fournisseur Fictif… ») | largeur héritée d'un profil plus étroit | 160 px + `title` sur la cellule ; la raison sociale entière tient à 1600 | `var/ui/passe3-final/facture-1600.png` |
| Pied du volet : « Plein écran » | libellé abrégé | « Ouvrir en plein écran », comme `Main.png` | capture Facture |

### Conflit joué de bout en bout PAR L'ÉCRAN

`tests/e2e/preparer-conflit.php --avant-reintegration` arrête le scénario après le dépôt de la v2 par
« marie » et conserve la copie modifiée de testeur dans `var/e2e-conflit-ma-copie.docx`. Le nouveau
parcours Playwright ouvre la fiche de 9001, clique `Réintégrer`, remplit le commentaire, dépose la copie,
puis vérifie : URL de conflit, bandeau « votre copie est conservée », v2 de Marie toujours « version
courante », commentaire de ma copie visible, copie téléchargeable. Les quatre décisions restent couvertes
par les cas existants ; `conflit-versions` passe de **6 à 7** cas.

### Tests et portes de la passe 3

| Vérification | Résultat |
|---|---|
| `phpunit tests/php/Ui tests/php/Fiche` | **147 tests, 849 assertions, OK** |
| `phpunit tests/php/Edition tests/php/Explorateur` | **102 tests, 500 assertions, OK** |
| Playwright `documents-v5` + `conflit-versions` + `explorateur` + `bibliotheque` | **22/22 passed** |
| `verifier-ecrans.mjs` (Documents, Fiche, Conflit, 1440 et 1280) | **0 écart**, HTTP 200 |
| `phpstan analyse --memory-limit=2G` | **0 erreur** |

Les tests qui vérifiaient l'ancien balisage de la barre (`actions-v2-11`, `actions-v2-12c`,
`RecetteRc2Test`) ont été adaptés au dialogue : ils ouvrent d'abord `Nouvelle version`, puis choisissent
le fichier et envoient — même comportement, mêmes `data-testid` de champ et de soumission.

**Limite constatée (hors périmètre)** : le premier cas d'`actions-v2-11` (« aucun bouton inerte ») échoue
sur les trois boutons du cadre global (`depot-global-nouveau`, `notifications-globales`, `utilisateur`),
qui n'ont ni `data-action` ni formulaire ; ils appartiennent au cadre v5, non touché par ce lot. Avec le
rôle administrateur attribué au compte du parcours, les cas « nouvelle version » et « restaurer v1 » sont
verts (vérifiés séparément).

## 9. Passe 4 (correcteur) — barre à deux commandes, conflit qui dit la vraie heure

La passe 3 laissait deux écarts visibles que les règles mécaniques ne mesurent pas. Tous deux sont
corrigés, chacun avec son oracle rouge avant le code.

| Écart constaté | Cause | Correction | Preuve |
|---|---|---|---|
| La barre permanente de Documents montrait une TROISIÈME commande « … » face aux deux de `Main.png` | les services (`Charger`, `Vues enregistrées`, `Déposer`) avaient été rangés dans un bouton séparé pour ne pas perdre leurs `data-testid` | le bouton « … » devient le chevron du bouton scindé **`+ Nouveau`** (`dropdown-toggle-split`) : la barre ne porte plus que `Nouveau` et `Importer`, le menu de service reste complet et les trois `data-testid` sont conservés | `var/ui/passe4-final-1600/facture.png` ; test `documents-v5` « la barre permanente ne porte que Nouveau et Importer » (rouge : classe `dropdown-toggle-split` absente) |
| Un menu de vues ouvert restait posé au-dessus de la liste et pouvait avaler le clic suivant | `fermerMenus()` fermait les menus maison et le dropdown Bootstrap, mais pas `[data-menu-vues]` ; de plus le clic sur le nom d'une ligne fait `stopPropagation` avant le listener de fermeture | `fermerMenus()` referme aussi le menu des vues ; un `pointerdown` en capture ferme un menu ouvert AVANT que la cible ne reçoive le clic | test `documents-v5` « un clic hors du menu des vues le referme et atteint la ligne » (rouge : `vues` encore visible), `bibliotheque` rejoué vert |
| Bandeau Conflit : « Vous avez extrait le document à 01:31 » alors que l'extraction datait de 23:31 | le template prenait `conflit.mien.quand` (heure de réintégration) ; le conflit ne conservait pas l'heure d'extraction | `Extraction::reintegrer()` écrit `extraction_depuis` (lu de l'état d'extraction) dans le dossier de conflit ; `conflit()` le rend ; le bandeau l'affiche, avec repli sur l'ancien champ pour les conflits antérieurs | `var/ui/passe4-conflit/documents_9001_conflit.png` (23:31 vs 01:31) ; `ExtractionConflitTest` (« l'heure d'extraction est conservée ») et 2 assertions e2e `conflit-versions` |

`preparer-conflit.php` décale désormais l'heure d'extraction de deux heures (donnée synthétique) pour que
le parcours prouve la distinction au lieu de laisser deux horloges identiques.

### Tests et portes de la passe 4

| Vérification | Résultat |
|---|---|
| `phpunit tests/php/Fiche tests/php/Ui tests/php/Edition tests/php/Explorateur` | **249 tests, 1 352 assertions, OK** |
| Playwright `documents-v5` + `conflit-versions` + `explorateur` + `bibliotheque` | **24/24 passed** |
| `verifier-ecrans.mjs` (Documents, Fiche, Conflit, 1440 et 1280) | **0 écart**, HTTP 200 |
| `phpstan analyse --memory-limit=2G` | **0 erreur** |

Captures de la passe : `var/ui/passe4-final-1600/` (`documents.png`, `facture.png`),
`var/ui/passe4-final-1440/`, `var/ui/passe4-final-1280/`, `var/ui/passe4-conflit/`,
`var/ui/passe4-b/documents.png`. Comparées à `Main.png`, `Fiche.png` et `Conflit.png` : structure
correspondante ; les écarts de CONTENU connus restent (comptes en adresses plutôt qu'en initiales, corpus
de mesure plus petit, sept onglets de fiche au lieu de cinq).

Aucun `data-testid`, route, `name` de champ ni action POST n'a été supprimé ; les trois tests voisins qui
ouvrent `documents-plus` avant `documents-vues`/`documents-charger` continuent de le faire (même identifiant,
même comportement). Aucun test n'a été affaibli : trois cas e2e et un cas PHPUnit ont été ajoutés.

## Fichiers principaux

`src/Fiche/{Docx,VersionMeta,Extraction,Module}.php`, `src/Ui/{Document,Ecrans}.php`,
`src/Edition/{Editeur,Api}.php`, `src/Explorateur/Arbre.php`, `src/Securite/DroitsRoutes.php`,
`templates/explorateur.twig`, `templates/ecrans/{document,conflit}.twig`,
`public/assets/{css/documents.css,css/fluent-ged.css,js/documents/documents.js}`,
`tests/php/Fiche/*`, `tests/php/Ui/RecetteRc2Test.php`,
`tests/e2e/{conflit-versions.spec.ts,documents-v5.spec.ts,preparer-conflit.php,preparer-ecrans.php,actions-v2-11.spec.ts,actions-v2-12c.spec.ts}`,
`tools/ui/maquettes.json`, `docs/ui/composants/conflit.md`.

ETAT: fini
