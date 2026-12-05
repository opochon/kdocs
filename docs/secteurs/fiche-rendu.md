# Secteur FICHE & RENDU — fiche document, aperçu/vignette, titre, historique, commentaires, check-out

Agent : DeepCode (lot `ged-mfiles-fiche-1`) · Juge : Claude sur le poste principal.

## Mission

Porter la **famille M-Files nº 5** (`docs/PLAN-GEDV2.md`, `docs/parite/PARITE-MFILES.md`) : tout ce qui
fait la **fiche d'un objet** et son **rendu**, aujourd'hui `absent` du registre :

- **aperçu / vignette d'un objet et d'un fichier** (`preview`, `thumbnail`) : l'objet et le fichier se
  consultent par la **visionneuse existante** (`templates/partiels/visionneuse.twig`) et sa **vignette
  dérivée** (jamais la source, régénérable) ;
- **titre d'objet et de fichier** (`title`) : le titre de l'objet vit dans le `.meta.json` (le dossier
  fait foi) ; le **nom du fichier** est un acte distinct (renommage réel, tracé, réversible par
  l'historique) ;
- **historique des versions** (`history`) : versions archivées et déplacements d'un objet, lus du fonds ;
- **commentaires** (`comments`) : les notes de la fiche (collaboration), ajoutées et relues ;
- **statut de verrouillage / check-out** (`checkedout`) : un compte peut **verrouiller** un objet en
  cours d'édition et le **libérer** ; l'état est de la métadonnée (`.meta.json`), donc reconstructible.

Aucune exclusion n'est posée par l'agent : un élément sans équivalent reste `absent` et est **proposé**
au juge.

## Chemins (seuls modifiables par ce secteur)

- `src/Fiche/Historique.php` (neuf) : historique d'un objet (versions + déplacements + événements), lu du fonds.
- `src/Fiche/Nom.php` (neuf) : renommage du fichier d'un objet (fichier, `.meta.json` et `.versions/`
  suivent ; index et trace mis à jour ; jamais de suppression).
- `src/Fiche/Verrou.php` (neuf) : verrouillage / check-out d'un objet, état dans le `.meta.json`, tracé.
- `src/Fiche/Module.php` (neuf) : routes de la fiche (titre, nom de fichier, verrou) — `data-testid` côté gabarit.
- Preuves : `tests/php/Fiche/*`, `tests/php/Parite/MfilesFicheVecteursTest.php` (si vecteurs),
  `tests/parite/vecteurs/mfiles-fiche-*.json` (si vecteurs).
- Oracle M-Files : `tools/parite/corriger-correspondance-mfiles.php` (section famille 5),
  `docs/parite/correspondance.json`.
- Journal du lot : `docs/lots/ged-mfiles-fiche-1.md`.

## Modifications minimales signalées (hors chemins du secteur)

- `src/Kernel.php` : une ligne, le module `Fiche` (même mécanisme que `DepotFileserver` et `Permissions` ;
  signalé ici comme l'exige le contrat).
- `src/Ui/Document.php` : la fiche passe le verrou et le nom de fichier au gabarit, et délègue son
  historique à `Ged\Fiche\Historique` (aucune autre donnée ne change).
- `src/Ui/Ecrans.php` : valeurs neutres du verrou pour le repli de maquette (jamais un écran muet).
- `src/Securite/DroitsRoutes.php` : permissions et niveau ACL des routes de la fiche.
- `templates/ecrans/document.twig` : barre d'actions « Fiche & rendu » (renommer le titre, renommer le
  fichier, verrouiller / libérer) et état du verrou, chaque élément actionnable portant un `data-testid`.
- `tools/banc/sonde-securite.php` : charge CSRF défensive des nouvelles routes (refus métier sans écrire).

## Demandes au Socle / à Interface

- `Ged\Socle\DepotFichiers` reste seul à ranger, indexer et archiver : `Fiche\Nom` réutilise
  `Socle\Fichiers::deplacerAvecAnnexes` et la table des déplacements, sans dupliquer le dépôt.
- `Ged\Socle\Collaboration` reste seul à porter notes et événements : `Fiche\Verrou` y trace ses gestes
  et n'écrit aucune table nouvelle.
- La fiche document est un chemin du secteur Interface ; les additions sont isolées, testées et signalées
  ci-dessus. Si Interface reprend la main, aucun contrat existant ne change.

## Journal

- 14.10.2026 — ouverture du lot `ged-mfiles-fiche-1` (DeepCode) : aperçu/vignette, titre objet/fichier,
  historique des versions, commentaires, verrouillage / check-out, parité M-Files famille 5.
- 14.10.2026 — livré : services `Ged\Fiche\Historique`, `Ged\Fiche\Nom` (renommage réel tracé),
  `Ged\Fiche\Verrou` (check-out dans le `.meta.json`, tracé), routes `Ged\Fiche\Module` et barre
  d'actions de la fiche ; les 11 éléments `mfiles:*` passent couverts, **M-Files 67/112, 59,82 %,
  0 non-prouvé**. Rapport : `docs/rapports/lots/ged-mfiles-fiche-1.md`.
- 14.10.2026 — passe 2 (correcteur) : régression trouvée et corrigée — le générateur de correspondance
  effaçait les 17 exclusions M-Files ratifiées par le juge à chaque rejeu. Il les préserve désormais ;
  oracle neuf `tests/php/Parite/MfilesFicheVecteursTest.php` (rouge avant code, vert après) ;
  parité **hors exclusions 70,53 %**, exclus 17, absents 28. Commit `ef8423f`.

## Lot v5-documents — 05.12.2026 (DeepCode, correcteur, trigramme OPO)

Écran `/documents/{id}/conflit`, extraction et réintégration d'un Word. Rapport : `docs/rapports/lots/v5-documents.md`.

### Chemins du lot (secteur Fiche)

- `src/Fiche/Docx.php` (neuf) : lecture des paragraphes d'un `.docx`, comparaison par LCS de paragraphes
  et diffusion mot à mot (`del`/`ins`), génération d'un `.docx` de comparaison.
- `src/Fiche/VersionMeta.php` (neuf) : auteur, heure, commentaire à côté de chaque archive `.versions/`
  (le dossier fait foi ; aucune table nouvelle).
- `src/Fiche/Extraction.php` (neuf) : extraction (version de départ, échéance), réintégration SANS PERTE,
  copies conservées, conflit, trois décisions (`deposer`, `garder`, `demander`), comparaison Word.
- `src/Fiche/Module.php` : routes `POST /documents/{id}/extraire`, `/extraire/annuler`, `/reintegrer`,
  `GET /documents/{id}/conflit[/{jeton}]`, `POST .../{jeton}`, `GET .../{jeton}/copie`,
  `GET .../{jeton}/comparaison`.
- `tests/php/Fiche/ExtractionConflitTest.php` (neuf, 9 tests) et `ModuleTest.php` (+2 tests HTTP).

### Modifications minimales signalées (hors chemins du secteur)

- `src/Securite/DroitsRoutes.php` : déclaration des huit routes et résolution des chemins concrets.
- `src/Edition/Editeur.php`, `src/Edition/Api.php` : `deposerVersion(..., $commentaire = '')` écrit le
  sidecar de version ; le champ `commentaire` du multipart est facultatif (aucun contrat cassé).
- `src/Ui/Document.php`, `src/Ui/Ecrans.php`, `templates/ecrans/document.twig` : extraction/conflits et
  source `.docx`/aperçu PDF dans la fiche, avec valeurs neutres sur le repli de maquette.
- `templates/ecrans/conflit.twig`, `public/assets/css/fluent-ged.css` (composant `.conflit`),
  `docs/ui/composants/conflit.md`.
- `tests/e2e/preparer-conflit.php`, `tests/e2e/conflit-versions.spec.ts` ; `tools/ui/maquettes.json`
  (`Fiche`, `Conflit`) ; `.gitignore` (fonds de démonstration `.e2e-conflit/`).

### Preuves

- `php vendor/bin/phpunit tests/php/Fiche` : **26 tests, 203 assertions, OK**.
- Suite Fiche + Édition + Ui + Explorateur : **249 tests, 1 348 assertions, OK**.
- Playwright `conflit-versions` : **6/6** ; avec `explorateur` et `bibliotheque` : **19/19**.
- PHPStan niveau 6 : **0 erreur**.
- Vérificateur R1–R13 : `/documents`, `/documents/209`, `/documents/9001/conflit` → **0 écart**.

### Demandes

- **Socle** : `Reconstructeur` réinsère une version déjà présente dans `.versions/` quand l'index a été
  vidé et que le contenu courant est aussi une archive (observé `Duplicate entry '2-2'` sur un fonds de
  démonstration). Le lot contourne par un dossier caché ; à corriger côté propriétaire.
- **Interface** : la fiche garde sept onglets (Notes, Liens, Partager, Relations ont leur `data-testid`
  et leurs parcours) alors que `Fiche.dc.html` en montre cinq ; les regrouper demande d'adapter les
  parcours V2-12d, hors de ce lot.

### Passe 3 (correcteur) — dialogues de fiche et conflit joué par l'écran

- **Barre de commandes** : `Réintégrer` et `Nouvelle version` n'ajoutent plus de champ ni de bouton
  d'envoi dans `.actions` ; chacun ouvre un dialogue Bootstrap (fichier, commentaire de réintégration,
  pied Annuler/Valider). La barre de la fiche tient sur une rangée, conforme à `Fiche.png` ; `Déplacer
  vers` et `Historique des versions` (dans « … ») reprennent les libellés de la maquette. Les deux
  boutons portent `data-action="dialogue"` pour l'oracle « aucun bouton inerte ».
- **Tests adaptés sans affaiblir** : `actions-v2-11`, `actions-v2-12c` et `RecetteRc2Test` ouvrent le
  dialogue avant de choisir le fichier ; les identifiants `document-fichier-version` et
  `document-envoyer-version` sont conservés.
- **Conflit de bout en bout par l'écran** : `preparer-conflit.php --avant-reintegration` conserve la
  copie de testeur après la v2 de « marie » ; le nouveau cas Playwright réintègre depuis la fiche et
  vérifie le conflit, la v2 courante et la copie conservée. `conflit-versions` : **7/7**.
- Rejeu : PHPUnit Fiche + Ui **147/849**, Édition + Explorateur **102/500** ; Playwright lot + voisins
  **22/22** ; vérificateur **0 écart** à 1440 et 1280 ; PHPStan **0 erreur**.

### Passe 4 (correcteur) — l'heure d'extraction est conservée dans le conflit

- **Défaut** : le bandeau de l'écran Conflit affichait l'heure de la RÉINTÉGRATION à la place de celle de
  l'extraction (le template lisait `conflit.mien.quand`, et le dossier de conflit ne portait pas l'heure
  d'extraction). Une extraction à 09:40 réintégrée à 11:20 annonçait donc « extrait à 11:20 ».
- **Correctif** : `Extraction::reintegrer()` écrit `extraction_depuis` (lu de l'état d'extraction) dans
  `.versions/<fichier>/.conflits/<jeton>.json` ; `conflit()` le rend ; `conflit.twig` l'affiche avec repli
  sur l'ancien champ pour les conflits antérieurs. Aucune donnée n'est supprimée, le dossier fait foi.
- **Preuves** : `ExtractionConflitTest` (rouge avant : clé absente, puis vert), deux assertions e2e
  `conflit-versions` (la préparation décale l'extraction de deux heures pour que la distinction soit
  visible), capture `var/ui/passe4-conflit/documents_9001_conflit.png` (23:31 vs 01:31). PHPUnit Fiche +
  Ui **147/852** ; Playwright lot + voisins **24/24** ; vérificateur **0 écart** ; PHPStan **0 erreur**.
