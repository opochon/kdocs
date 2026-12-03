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

ETAT: fini
