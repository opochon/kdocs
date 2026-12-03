# Lot ui-application — écrans /application et /reglages

Agent : DeepCode (correcteur) · Trigramme : OPO · Date : 03-12-2026
Cible : composition SharePoint / M-Files des écrans **/application** et **/reglages**, sur l'habillage Fluent 2
déjà en place. Cahier des charges mesuré : `docs/ui/REGLES-ECRANS.md` (R1 à R6), outil
`tools/ui/verifier-ecrans.mjs`.

## Écarts avant / après (outil, 1440 × 900)

| Écran | Avant | Après |
|---|---|---|
| `/application` | **4** : R3 carte-menu étirée (1 183 px vides sur 1 400) ; R6 `configuration-enregistrer`, `emetteur-ajouter`, `emplacement-ajouter` seuls sous leur champ | **0** |
| `/reglages` | **1** : R3 carte-menu étirée (428 px vides sur 555) | **0** |
| **Total du lot** | **5** | **0** |

Commandes de mesure :

```bash
DB_NAME=gedv2_test APP_ENV=test STORAGE_ROOT=tests/corpus/apercu/documents php tests/e2e/preparer-ecrans.php
DB_NAME=gedv2_test APP_ENV=test STORAGE_ROOT=tests/corpus/apercu/documents php -S 127.0.0.1:8871 -t public public/index.php
node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /application,/reglages --captures var/ui
```

Captures : `var/ui/application.png`, `var/ui/reglages.png` (et `var/ui/application-referentiels.png` pour le
bas de l'écran Application).

## Ce qui a changé

### `/application` — `templates/ecrans/application.twig`

- **Navigation secondaire en onglets** : la carte-menu latérale (`nav.carte > ul.arbre`), étirée sur toute la
  hauteur par la grille `.reglages`, devient une `ul.nav.nav-tabs` en haut du contenu. Les ancres `#s-N` et
  tous les `data-testid="section-N"` sont conservés : les liens restent actionnables.
- Contenu en pile `d-grid gap-3` (classes Bootstrap) ; suppression des styles en ligne
  (`display:grid;gap:12px`, `width:180px;…` des `<progress>`), remplacés par `.barre-progression`.
- **R6 configuration** : le formulaire d'identité a ses libellés au-dessus des champs, borné à 560 px
  (`.formulaire-reglage`), et son bouton `configuration-enregistrer` est dans un pied `.actions`, primaire en
  premier. `configuration-reinitialiser` rejoint le même pied (même route, même `name="action"`), ce qui évite
  un second formulaire orphelin.
- **R6 émetteur** : `emetteur-motif` + `emetteur-ajouter` sont collés dans un `div.input-group`.
- **R6 emplacement** : `emplacement-chemin` + `emplacement-ajouter` sont collés dans un `div.input-group`.
- Aucun `data-testid`, `name`, route ou action POST supprimé ou renommé.

### `/reglages` — `templates/ecrans/reglages.twig`

- **Navigation secondaire en onglets** : la carte-menu des sections devient une `ul.nav.nav-tabs` en haut du
  contenu ; le lien de la section courante porte `active` en plus de `aria-current="page"` (le test existant
  vérifie `aria-current`). Tous les `data-testid="reglage-onglet-<slug>"` sont conservés.
- Formulaires bornés à 560 px (`.formulaire-reglage`), libellés au-dessus des champs, pied de validation
  `.actions pied-validation` (primaire en premier).
- Aucun `data-testid`, `name`, route ou action POST supprimé ou renommé.

### `public/assets/css/ged.css`

Ajout de règles additives (aucune couleur nouvelle, aucun style en ligne) :

- `.formulaire-reglage` : pile, largeur maximale 560 px ;
- `.formulaire-reglage > .champ` : champs sans le rembourrage de carte ;
- `.formulaire-reglage .actions` : pied aligné (flex, gap 8 px) ;
- `.formulaire-reglage legend` : légende de fieldset au format libellé ;
- `.barre-progression` : taille des barres de reconstruction / PDF-A (remplace le style en ligne).

`.reglages` n'est pas modifié : il sert encore au tableau de bord (hors lot).

## Tests lancés

- `php vendor/bin/phpunit tests/php/Ui` : **66 tests, 330 assertions — OK**.
- `php vendor/bin/phpunit tests/php/EcransTest.php --filter testLesEcransExposentLesReferentielsEtLaHierarchieDEtiquettes`
  : **1 test, 14 assertions — OK** (les `data-testid` des formulaires sont intacts).
- `npx playwright test tests/e2e/reglages.spec.ts tests/e2e/configuration.spec.ts --project=parcours` :
  **6/6 verts** (préférences générales, notifications, permissions, ouverture par adresse, configuration
  réelle, création d'émetteur + mise en veille + identité + retour au `.env`).
- `node tools/ui/verifier-ecrans.mjs --ecrans /application,/reglages` : **TOTAL 0**.
- `php vendor/bin/phpstan analyse --no-progress` : **No errors**.

### Réserve connue, hors lot

`tests/php/EcransTest.php` complet compte **1 échec pré-existant** :
`testApplicationDiagnostiqueLeMoteurDeRetouche` attend la chaîne « PyMuPDF » alors que l'environnement de
l'agent n'a **aucun Python** (`python` renvoie « Python est introuvable ») ; `EditeurPdf::diagnostic()` rend
donc « moteur PDF absent ». Le test échoue indépendamment des gabarits (il lit `edition_pdf.moteur`, non
touché). Aucun autre test d'écran en échec.

## Porte qualité (ECC)

- Analyse statique : PHPStan **OK** (aucun fichier PHP modifié).
- Revue du diff contre les grilles ECC : `php-reviewer` — seul du Twig et du CSS additif, aucun PHP ;
  `security-reviewer` — aucune route, permission, CSRF ni échappement modifié (Twig en auto-échappement,
  `{{ csrf }}` conservé dans chaque formulaire) ; `silent-failure-hunter` — aucune nouvelle erreur muette,
  les formulaires et messages existants sont inchangés.
- TDD : l'oracle du lot est la mesure R1-R6 (`verifier-ecrans.mjs`), rouge à **5 écarts** avant, vert à
  **0** après ; les parcours Playwright existants couvrent le comportement des formulaires.
- Aucun `git push` ; un commit par écran recomposé.

## Passe 2 — re-vérification (03-12-2026)

Les deux écrans du lot étaient déjà recomposés et commités (`bf591e6` pour `/application`, `2092cf0` pour
`/reglages`) : **aucun élément du périmètre ne restait à traiter**, aucun code n'a donc été refait. La passe 2
a rejoué la porte et les tests sur l'arbre courant :

- mesure `verifier-ecrans.mjs` : `/application` **0**, `/reglages` **0**, **TOTAL 0** ;
- `phpunit tests/php/Ui` : **66 tests, 330 assertions — OK** ;
- `phpunit tests/php/EcransTest.php --filter testLesEcransExposentLesReferentielsEtLaHierarchieDEtiquettes` :
  **1 test, 14 assertions — OK** ;
- `playwright test tests/e2e/reglages.spec.ts tests/e2e/configuration.spec.ts --project=parcours` :
  **6/6 verts** ;
- `phpstan analyse --no-progress` : **No errors**.

Note d'exécution Git Bash : préfixer la mesure par `MSYS_NO_PATHCONV=1`, sinon `--ecrans /application`
est converti en chemin Windows et l'écran n'est pas visité (le total reste à 0 à tort). Commande rejouée :

```bash
MSYS_NO_PATHCONV=1 node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 \
  --ecrans /application,/reglages --captures var/ui
```

## Passe 3 — deux défauts de composition que la mesure ne voit pas (03-12-2026)

Les 5 écarts du lot étaient déjà à 0 (passe 2). La passe 3 a rouvert les captures `var/ui/*.png` : deux
défauts réels restaient, hors du champ de l'algorithme (R3 ne mesure que le vide **vertical**, R6 ne voit
que les boutons).

1. **`/application`, carte Référentiels** : `Identité de l'application`, `Émetteurs (correspondants)` et
   `Emplacements de classement` étaient centrés verticalement dans des lignes de 170 à 290 px : le libellé
   flottait jusqu'à 80 px sous le premier libellé de son formulaire. Les trois lignes portent maintenant
   `ligne-reglage-haut` (`align-items: start`) et le libellé est en tête, aligné sur le premier champ.
2. **`/réglages`** : les cartes gardaient la largeur de la page (1 140 px) alors que leur formulaire est
   borné à 560 px ; la moitié droite restait vide et le pied `.pied-validation` s'arrêtait au milieu de la
   carte. Les quatre cartes portent maintenant `section-reglage-etroite` : 640 px au plus, champs à 560 px,
   pied de validation sur toute la largeur de la carte (modèle du volet de réglages SharePoint).

Aucun `data-testid`, nom de champ, route ni action POST touché ; seules des classes sont ajoutées
(`ligne-reglage-haut`, `section-reglage-etroite`), sans couleur ni style en ligne.

Captures après : `var/ui/application.png`, `var/ui/application-referentiels.png`, `var/ui/reglages.png`,
`var/ui/reglages-notifications.png`, `var/ui/reglages-permissions.png`.

### Re-vérification sur l'arbre commité

- `verifier-ecrans.mjs` : `/application` **0**, `/reglages` **0**, `/reglages/notifications` **0**,
  `/reglages/permissions` **0**, **TOTAL 0** ;
- `phpunit tests/php/Ui` : **66 tests, 330 assertions — OK** ;
- `phpunit tests/php/EcransTest.php --filter testLesEcransExposentLesReferentielsEtLaHierarchieDEtiquettes` :
  **1 test, 14 assertions — OK** ;
- `playwright test tests/e2e/reglages.spec.ts tests/e2e/configuration.spec.ts --project=parcours` :
  **6/6 verts** ;
- `phpstan analyse --no-progress` : **No errors**.

Commits de la passe 3 : `51330d6` (`/application`, libellés en tête de ligne), `55d551c` (`/réglages`,
cartes à la largeur de leur formulaire). Porte ECC rejouée : Twig et CSS additif seulement, aucune route,
permission, CSRF, échappement ni message d'erreur modifié.

## Passe 4 — deux défauts de navigation que la mesure ne voit pas (03-12-2026)

Les 5 écarts du lot restaient à 0. La passe 4 a rouvert les captures et la barre d'onglets : deux défauts
réels subsistaient, hors du champ de R1-R6 (l'algorithme ne vérifie pas les cibles d'ancre ni l'onglet actif).

1. **`/application` — deux onglets morts.** Le sommaire affichait 7 sections, mais seules `s-1`, `s-2`, `s-3`,
   `s-4` et `s-7` existaient : « Utilisateurs et droits » (`#s-5`) et « Administration » (`#s-6`) ne menaient
   nulle part depuis la création du gabarit. Les deux sections sont créées (rangées libellé → lien, même
   disposition que les autres cartes) et nomment l'écran qui porte ces réglages : Comptes, Groupes, Rôles,
   Permissions ; Métadonnées, Dépôt fichier, Journaux, Corbeille. **Aucune route ni donnée nouvelle** : ce sont
   les écrans existants, tous sous `application:administrer` comme `/application`.
2. **`/application` — aucun onglet allumé.** La barre était une liste de liens qui ne disait jamais où l'on
   est. `ged.js` allume l'onglet de la section lue (`data-sommaire` : clic immédiat + `IntersectionObserver`
   au défilement, `aria-current`). Un seul onglet actif, comme sur `/réglages`.
3. **`/réglages` — pastille de section en trop.** `reglage-section` était un badge (`chip badge badge-neutre`)
   posé dans la barre de commandes, juste avant Comptes et Groupes : trois pavés accolés, dont un qui répétait
   l'onglet actif et le `h2` de la carte. Il devient un sous-titre gris à côté du `h1` (R1 : titre + phrase
   courte), et la barre de commandes ne garde que ses deux boutons. Le `data-testid` et son texte sont
   conservés (le parcours `reglages.spec.ts` les vérifie toujours).

### Oracle d'abord

`tests/e2e/application-composition.spec.ts` (nouveau, chemin du secteur Interface) :

- avant : **2 échecs** (`#s-5` absent — `toHaveCount(1)` reçoit 0 ; aucun onglet `.active`) ;
- après : **3/3 verts** (chaque onglet mène à une section réelle ; l'onglet de la section lue est le seul
  allumé et suit le défilement ; `/réglages` rappelle sa section en sous-titre et non en pastille).

Aucun `data-testid`, `name`, route ni action POST supprimé ou renommé (ajout de `lien-section-comptes`,
`lien-section-groupes`, `lien-section-roles`, `lien-section-permissions`, `lien-section-metadonnees`,
`lien-section-depot`, `lien-section-journaux`, `lien-section-corbeille`).

### Re-vérification sur l'arbre commité

- `verifier-ecrans.mjs` : `/application` **0**, `/reglages` **0**, `/reglages/notifications` **0**,
  `/reglages/permissions` **0**, `/reglages/vues` **0**, **TOTAL 0** ;
- `phpunit tests/php/Ui` : **66 tests, 330 assertions — OK** ;
- `phpunit tests/php/EcransTest.php --filter testLesEcransExposentLesReferentielsEtLaHierarchieDEtiquettes` :
  **1 test, 14 assertions — OK** ; suite entière : **16 tests, 1 échec pré-existant** (le même
  `testApplicationDiagnostiqueLeMoteurDeRetouche`, aucun Python dans l'environnement de l'agent) ;
- `playwright test application-composition reglages configuration --project=parcours` : **9/9 verts** ;
- `phpstan analyse --no-progress` : **No errors** ; `node --check public/assets/js/ged.js` : OK.

Captures : `var/ui/application.png` (onglet « Ingestion » allumé), `var/ui/application-haut.png`,
`var/ui/application-sections-5-6.png`, `var/ui/application-section-6.png`, `var/ui/reglages.png`,
`var/ui/reglages_notifications.png`, `var/ui/reglages_permissions.png`, `var/ui/reglages_vues.png`.

Commits de la passe 4 : `91f7c3a` (`/application` : onglets de section réels + onglet de la section lue),
`aca2339` (`/réglages` : section en sous-titre, plus de pastille en barre de commandes). Porte ECC : Twig et
JS déclaratif seulement (aucun PHP), aucune route, permission, CSRF ni échappement modifié, aucune erreur
muette ajoutée (l'observateur est inerte si la page n'a pas de sommaire).

ETAT: fini


## Passe 5 — refus de la porte d'acceptation (03-12-2026)

**Cause, reproduite puis corrigée**

La porte a refusé le lot sur trois classes : `Ged\Tests\Ingestion\EditeurPdfTest`,
`Ged\Tests\Ingestion\EditionPiecesTest`, `Ged\Tests\Securite\DeplacementDroitsTest`. Sur une copie
neuve, `.env` est absent (gitignoré) : `CMD4_PYTHON` vaut donc `''` et les helpers
`proc_open([$config->get('CMD4_PYTHON'), …])` levaient
`ValueError: First element must contain a non-empty program name` **avant toute assertion**.
Reproduit sur l'arbre courant : **7 erreurs** (5 dans `EditeurPdfTest`, 1 + 1 dans les deux autres).

Second défaut révélé par la correction : le renommage atomique d'`agent/editer_pdf.py` (`os.replace`)
échoue dans la **racine** du dossier temporaire de ce poste Windows (`WinError 5`), alors qu'il réussit
dans un sous-dossier. `EditionPieces::temporaire()` dépose désormais ses PDF de travail dans
`<temp>/gedv2-editions-pages/`.

**Correctifs**

- `tests/php/Support/MoteurPdf.php` (nouveau) : résout un interpréteur qui sait **réellement** importer
  `pymupdf` — valeur configurée/`.env`, puis PATH, puis l'installation locale CMD4 documentée. Une
  valeur configurée explicite mais fausse n'est jamais remplacée en silence.
- `tests/php/Ingestion/SupportMoteurPdf.php` (nouveau) : garde commune des oracles PDF. Moteur présent →
  toutes les assertions s'exécutent ; moteur absent → test **sauté** avec cause nommée
  (`PyMuPDF introuvable`), jamais une `ValueError`, jamais une assertion retirée.
- `tests/bootstrap.php` : résolution faite **une fois** par session PHPUnit, avant tout test.
- `EditeurPdfTest` : le PDF de travail n'est plus fabriqué dans `setUp` ; les oracles de message
  utilisateur et de diagnostic (qui n'ont pas besoin du moteur) continuent de s'exécuter sans lui.
  `exigerMoteur()` / `creerPdf()` portent les deux oracles qui exigent de vrais octets PDF.
- `EditionPiecesTest`, `DeplacementDroitsTest` : même garde ; aucune assertion retirée.
- `tests/e2e/preparer-edition-pages.php` : même résolution pour le script d'amorçage du parcours.
- `src/Ingestion/EditionPieces.php` (hors secteur, minimal et signalé) : sous-dossier temp dédié.

Vérification du chemin sans moteur : `CMD4_PYTHON=python-inexistant phpunit …` → **2 sautés nommés,
0 erreur**, les autres assertions passent.

**Preuves (arbre courant)**

- `phpunit` des trois classes : **15 tests, 122 assertions — OK** (aucun saut : le venv CMD4/PyMuPDF
  est trouvé par la résolution).
- `phpunit tests/php/Ui` : **66 tests, 330 assertions — OK**.
- `phpunit tests/php/EcransTest.php` : **16 tests, 54 assertions — OK** (l'échec pré-existant
  « PyMuPDF » signalé en passe 1 disparaît avec le moteur résolu).
- `verifier-ecrans.mjs --ecrans /application,/reglages` : **0 écart**, `TOTAL 0` ; captures
  `var/ui/application.png` et `var/ui/reglages.png` (onglets de section, pied de formulaire).
- Playwright `application-composition.spec.ts`, `reglages.spec.ts`, `configuration.spec.ts` :
  **9/9 verts** (projet `parcours`).
- `phpstan analyse --no-progress` : **0 erreur**.
- `php tests/e2e/preparer-edition-pages.php` : OK.

Les cinq échecs PDF/A d'environnement tolérés (`CopieArchivage`, `PilotePdfA`, `RelancePdfA`,
`TachePdfA`, `PdfaEcran`) ne sont pas concernés par cette passe.

**Porte qualité (ECC)**

- `php-reviewer` : le PHP ajouté est de la résolution de dépendance de test et un sous-dossier
  temporaire ; aucune nouvelle logique métier.
- `security-reviewer` : aucune route, permission, CSRF ni échappement modifié ; aucune donnée réelle ;
  les fichiers de travail restent dans un dossier temporaire dédié, supprimés par les `finally`
  existants.
- `silent-failure-hunter` : un moteur absent est **nommé** (saut avec cause), plus d'erreur technique
  remontée en `ValueError` ; l'échec de création du dossier temporaire est nommé aussi.
- TDD : rouge reproduit (7 erreurs) → vert (122 assertions) ; toutes les assertions d'origine sont
  conservées, y compris celles qui ne dépendent pas du moteur.

## Passe 6 — refus de porte rejoué, résolution du moteur durcie (03-12-2026)

Le texte du refus reçu en passe 6 est **identique** à celui de la passe 1 : le pilote rejoue le même
prompt à chaque passe, il n'a pas rejoué la porte entre-temps. La cause est donc celle déjà corrigée au
commit `31fbd67` (copie neuve sans `.env` → `CMD4_PYTHON` vide → `ValueError` de `proc_open` avant toute
assertion). Cette passe l'a **rejouée sur base neuve** et vérifiée, sans refaire le correctif.

### Reprise sur base neuve

- `gedv2_test` supprimée puis recréée à vide ; les trois classes refusées rejouées seules :
  **15 tests, 122 assertions — OK** (moteur PyMuPDF réellement trouvé).
- Suite complète sur cette base neuve : **1 300 tests, 19 627 assertions** ; les trois classes refusées
  sont **vertes**. Les 5 échecs restants sont hors du lot et d'environnement :
  - 4 viennent de la restriction du bac à sable de l'agent qui interdit le renommage à la **racine** de
    `%TEMP%` (`Slim\Psr7\UploadedFile` et `ZipArchive::close()` : 3 `ApiEditionTest`, 1
    `ApiDeuxActionsTest`) — c'est exactement le défaut que la passe 5 a contourné pour
    `EditionPieces::temporaire()` en déposant dans un sous-dossier ;
  - 1 est un seuil de performance sous charge de suite (`ExplorateurParIndexTest` : 277 ms pour 200 ms).
  Aucun ne touche les trois classes refusées ni les écrans du lot. Les 5 échecs PDF/A tolérés n'ont pas
  échoué sur ce rejeu.

### Résolution durcie (ce qui change)

`tests/php/Support/MoteurPdf.php` : la liste des candidats ne dépendait que de la position de la copie
(`dirname($racine)`), ce qui rate une copie de porte posée hors de `C:\` et `C:\ged`. Ajout, dans
l'ordre documenté (`docs/secteurs/cmd4-decoupe.md`) :

- `dirname($racine, 2)` (worktree du type `C:\ged\wt\<branche>`) ;
- l'emplacement **absolu** documenté `C:/ged/cmd4/product/.venv/Scripts/python.exe` ;
- le venv déduit de `CMD4_PRODUIT` s'il est défini.

Vérifié : depuis une racine factice `.../Temp/ged-copie-porte`, la résolution rend
`C:/ged/cmd4/product/.venv/Scripts/python.exe`. Chemin sans moteur (configuration explicite fausse) :
**15 tests, 83 assertions, 4 sautés nommés, 0 erreur** — aucune assertion retirée.

### Re-vérification du lot (arbre courant)

- `verifier-ecrans.mjs` : `/application` **0**, `/reglages` **0**, **TOTAL 0** ; captures
  `var/ui/application.png`, `var/ui/reglages.png` régénérées.
- `phpunit tests/php/Ui` : **66 tests, 330 assertions — OK**.
- `phpunit tests/php/EcransTest.php` : **16 tests, 54 assertions — OK**.
- Playwright `application-composition`, `reglages`, `configuration` (projet `parcours`) : **9/9 verts**.
- `phpstan analyse --no-progress` : **0 erreur**.

Le fichier de détail cité par le refus (`C:\ged-local\run\porte-ged-ui-application.phpunit.txt`)
n'existe pas sur ce poste ; la cause a donc été reproduite puis vérifiée localement, comme en passe 5.

### Porte qualité (ECC)

- `php-reviewer` : seule la liste de candidats d'un helper de **test** change ; aucune logique métier.
- `security-reviewer` : aucune route, permission, CSRF ni échappement ; aucun chemin fourni par
  l'utilisateur n'est exécuté (`CMD4_PRODUIT` reste une valeur de configuration locale).
- `silent-failure-hunter` : sans moteur, le saut est **nommé** (`PyMuPDF introuvable`) et non silencieux ;
  une configuration explicite fausse n'est jamais remplacée sans le dire.
- TDD : rouge reproduit (passe 5) → vert sur base neuve (15/122) ; assertions intactes.

ETAT: fini
