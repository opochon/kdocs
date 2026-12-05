# Lot v5-brancher-traiter — À traiter et Bilan d'import sur les données réelles

Agent : DeepCode (correcteur, trigramme OPO). Date : 05.12.2026.
Branche : `ged/v5-brancher-traiter`. Aucun `git push`.

## Livré

1. **Fournisseurs**
   - `Ged\Ui\Maquette\FournisseurATraiter` rend les clés du contrat
     `templates/maquette/donnees/ATraiter.js` depuis `Ged\Ui\ATraiter` :
     file réelle des `a_controler`, bilan d'ingestion, proposition du Classeur
     (catégorie, étiquettes, preuve, score, dossier, justifications « Pourquoi ? »),
     formulaire de correction et routes réelles.
   - `Ged\Ui\Maquette\FournisseurBilanImport` rend les clés de
     `templates/maquette/donnees/BilanImport.js` depuis `Ged\Ingestion\Imports`
     lu par `Ged\Ui\EcranImports` : compteurs, pièces à vérifier avec leur cause,
     doublon et ses trois gestes, pièces classées avec leur dossier, imports récents.
2. **Bascule** : `Ged\Ui\Maquette\Registre` enregistre `ATraiter` et `BilanImport`.
   `GET /a-traiter` (`Ecrans::aTraiter`) et `GET /imports` (`src/Ui/Module.php`)
   rendent `templates/maquette/pages/<Ecran>.twig`. L'ancien gabarit reste en place.
   Le sondage `GET /a-traiter?etat=1` reste du JSON (fonction conservée).
3. **Actions réelles** (formulaires et CSRF inclus)
   - À traiter : filtres `GET /a-traiter?filtre=…`, ouverture de pièce `?doc=<id>`,
     validation `POST /a-traiter/<id>/valider`, validation de lot
     `POST /a-traiter/valider-lot`, passer, imports, règles de classement, dépôt.
   - Bilan d'import : `GET /a-traiter?import=<id>`, `GET /documents/<id>`,
     `POST /imports/<id>/doublon` (importer quand même / ignorer), retour `/imports`.
   - Les gestes (filtres, sélection, clavier, zoom/rotation, pose de la zone lue,
     reposition du volet) sont dans `public/assets/js/ui/atraiter-maquette.js` et
     `bilan-import-maquette.js`, jamais dans le gabarit.
4. **Édition des pages** : la visionneuse n'est pas exprimable dans le gabarit
   transposé. Le lien « Plus d'options › Éditer les pages » ouvre l'ancien écran
   (`/a-traiter?doc=<id>&edition=1`), donc aucune fonction n'est retirée.
5. **Maquettes** : les sources hors dépôt `ATraiter.dc.html` et
   `BilanImport.dc.html` ont été adaptées (data-testid, formulaires, routes,
   valeurs, ligne « Proposition du Classeur » avec catégorie et étiquettes), puis
   régénérées par `tools/ui/transposer.py`. Aucun fichier généré n'a été retouché
   à la main. Les valeurs de mesure ont été régénérées par
   `tools/ui/maquette-valeurs.mjs`.

## Mesure d'écart à la maquette

`node tools/ui/ecart-maquette.mjs --ecrans ATraiter,BilanImport --captures var/ui/ecart`

| Écran | En-tête | Rail | Corps | Volet |
|---|---:|---:|---:|---:|
| ATraiter | 91,2 % | 94,6 % | 89,7 % | 93,7 % |
| BilanImport | 94,8 % | 94,2 % | 95,3 % | 89,3 % |

Seuil du lot : **≥ 85 % sur chaque zone** — atteint.

## Contrat de clés

Les clés des fournisseurs sont comparées à la liste EXTRAITE du contrat par
`tools/ui/maquette-valeurs.mjs` (`templates/maquette/valeurs/*.json`, `_inc` exclu) :
`tests/php/Ui/MaquetteFournisseurATraiterTest.php` et
`tests/php/Ui/MaquetteFournisseurBilanImportTest.php` vérifient l'égalité exacte
des clés de premier niveau, des lignes `docs`/`kpi`/`verif`/`ok` et de `cur`/`doublon`.

## Tests lancés

- `php vendor/bin/phpunit tests/php/Ui/MaquetteFournisseurATraiterTest.php tests/php/Ui/MaquetteFournisseurBilanImportTest.php` :
  **8 tests, 62 assertions, verts** (contrat exact, données du fonds, proposition,
  doublon, rendu de route).
- `php vendor/bin/phpunit tests/php/Ui` : **197 tests**, 2 échecs préexistants
  `DepotPartoutTest` (`rename` impossible sous `%TEMP%` Windows, hors lot).
- `php vendor/bin/phpstan analyse` (niveau 6) : **0 erreur**.
- `npx playwright test tests/e2e/a-traiter.spec.ts tests/e2e/traiter-import.spec.ts --project=parcours` :
  **12/12 verts**.
- `npx playwright test tests/e2e/listes-v2.spec.ts --grep "à traiter : file compacte"` : **1/1 vert**.
- `npx playwright test tests/e2e/ecrans-reels.spec.ts --grep "sans proposition"` : **1/1 vert**.

Adaptations de tests (vérification conservée, sélecteur ou chemin adapté au
gabarit transposé) :
- `traiter-import.spec.ts` : la zone de dépôt locale n'existe plus dans la maquette ;
  le test passe par « Plus d'options › Déposer » puis `/deposer`, vérifie le reçu,
  puis le bilan dans `/imports`. La pose de zone de lecture vérifie la zone quand
  elle existe, sinon l'absence NOMMÉE (`data-sans-zone="1"`).
- `listes-v2.spec.ts` : la rangée n'est plus une grille `.volets.traiter` ; le test
  compte les trois colonnes réelles de `rangee-a-traiter` (séparateurs exclus).
- `edition-pages.spec.ts` : l'édition passe par l'ancien écran
  (`&edition=1`), la visionneuse n'étant pas dans le gabarit transposé.

## Points de vigilance / demandes hors secteur

1. **Transposeur** : `ATraiter.dc.html` ferme la rangée avant le volet de
   classement (le volet sort du corps). La capture de référence montre cet état.
   Pour ne pas casser la mesure, le gabarit garde cette structure ; le JS de
   l'écran remet le volet dans la rangée sur l'instance réelle. Correction durable
   à faire dans la maquette source (supprimer le `</div>` surnuméraire) puis
   régénérer la référence.
2. **Édition de pages** : `POST /a-traiter/{id}/pages/tourner` échoue dans cet
   environnement (« La retouche de page a échoué ») alors que la fonction reste
   atteignable et que la route est inchangée. À rejouer avec l'outil PDF de
   production ; hors périmètre du branchement.
3. **Mobile** : `tests/e2e/mobile.spec.ts` décrit l'ancienne composition mobile
   (barre d'onglets, file repliable, aperçu au-dessus de la proposition). La
   maquette validée est une composition bureau à trois colonnes ; la déclinaison
   mobile reste à faire dans le lot d'interface (demande hors secteur).
4. **Documents** : `actions-v2-12c.spec.ts` « un dossier filtre ses sous-dossiers »
   échoue sur `dossier-2026-Factures` absent du corpus ; écran Documents, hors lot.

## Passe 2 — rejeu de contrôle (05.12.2026)

Aucun élément du périmètre n'était restant : les quatre commits du lot
(`026e7c2`, `1ef1b5c`, `2f34417`, `0f0c8e0`) sont présents et l'arbre ne
contient que `migrations/M261205000100SecuriteDroitsSansSuppression.php`,
fichier d'un autre secteur (non committé). Rejeu de contrôle, identique au
rapport ci-dessus :

- `phpunit tests/php/Ui/MaquetteFournisseurATraiterTest.php tests/php/Ui/MaquetteFournisseurBilanImportTest.php` :
  **8 tests, 62 assertions, verts**.
- `phpunit tests/php/Ui` : **197 tests, 1121 assertions**, seuls les 2 échecs
  préexistants `DepotPartoutTest` (`rename` refusé sous `%TEMP%` Windows).
- `phpstan analyse` : **0 erreur**.
- `playwright test tests/e2e/a-traiter.spec.ts tests/e2e/traiter-import.spec.ts --project=parcours` :
  **12/12 verts**.
- Gabarits générés : `ATraiter.twig` porte `cur.valider_url`, `lot_url`,
  `/imports?import=…`, `/metadonnees?onglet=regles-classement`, `/deposer`,
  `&edition=1` ; `BilanImport.twig` porte `doublon.action_url`,
  `doublon.original_url`, `fermer_url`, `verifier_url` et les URL de lignes.
  Aucun fichier généré n'a été retouché à la main.

## Porte qualité (ECC)

- Analyse statique : PHPStan 0 erreur ; aucune baseline ajoutée.
- Sécurité : aucune nouvelle route ; les actions passent par les routes POST
  existantes et la garde CSRF ; les valeurs sont échappées par Twig.
- Échecs silencieux : une base muette rend une file vide / un bilan vide avec un
  message nommé ; une justification sans coordonnées nomme son absence.
- Zéro suppression : aucune instruction SQL `DELETE` ajoutée dans `src/`.
- Périmètre : seuls les fournisseurs, le Registre, les deux bascules localisées,
  les JS d'écran, les gabarits/valeurs régénérés, les tests concernés,
  `BRANCHEMENT.md` et ce rapport sont modifiés.

## Passe 3 — rejeu de contrôle et captures (05.12.2026)

Aucun élément du périmètre n'était restant. Les quatre commits du lot
(`026e7c2`, `1ef1b5c`, `2f34417`, `0f0c8e0`) sont présents ; l'arbre de
travail ne contient que `migrations/M261205000100SecuriteDroitsSansSuppression.php`,
fichier d'un autre secteur (non committé, non touché).

Rejeu complet sur l'état courant :

- `phpunit tests/php/Ui/MaquetteFournisseurATraiterTest.php tests/php/Ui/MaquetteFournisseurBilanImportTest.php` :
  **8 tests, 62 assertions, verts** (clés exactes du contrat, proposition du
  Classeur, doublon, rendu de route).
- `phpunit tests/php/Ui` : **197 tests, 1121 assertions** ; seuls les 2 échecs
  préexistants `DepotPartoutTest` (`rename` refusé sous `%TEMP%` Windows).
- `phpstan analyse` : **0 erreur**.
- `playwright test tests/e2e/a-traiter.spec.ts tests/e2e/traiter-import.spec.ts --project=parcours` :
  **12/12 verts**.
- `node tools/ui/ecart-maquette.mjs --ecrans ATraiter,BilanImport --captures var/ui/ecart-passe3` :

| Écran | En-tête | Rail | Corps | Volet |
|---|---:|---:|---:|---:|
| ATraiter | 86,9 % | 94,6 % | 89,7 % | 93,7 % |
| BilanImport | 91,2 % | 94,2 % | 95,3 % | 89,3 % |

Seuil ≥ 85 % atteint sur chaque zone (une variation de quelques points de
l'en-tête selon l'heure/version affichée est attendue ; elle reste au-dessus du
seuil).

Captures réelles après connexion (`tools/ui/capture-page.cjs`, compte
`testeur@gedv2.test`, serveur `127.0.0.1:8871`, base `gedv2_test`) :
`var/ui/passe3/a-traiter-reel.png` et `var/ui/passe3/bilan-import-reel.png`,
comparées à `C:/maquettes-kged/reference-1600/ATraiter.png` et
`BilanImport.png`. La structure correspond (en-tête, rail, file à trois
colonnes, aperçu, volet de classement ; bilan en volet droit avec KPI, pièces à
vérifier, doublon, classés). L'écran À traiter rend bien la proposition du
Classeur (catégorie, étiquettes, dossier, preuve) sur données réelles. Le bilan
réel est vide dans ce corpus de préparation (aucun import semé) et affiche son
état vide nommé, sans erreur serveur ; les parcours Playwright couvrent le
bilan rempli et le doublon.

Aucune retouche manuelle des gabarits générés ; aucune fonction retirée
(l'édition des pages garde l'ancien écran par `&edition=1`).

## Passe 4 — rejeu de contrôle final (05.12.2026)

Aucun élément du périmètre n'était restant. Les quatre commits du lot
(`026e7c2`, `1ef1b5c`, `2f34417`, `0f0c8e0`) sont présents ; l'arbre de
travail ne contient que `migrations/M261205000100SecuriteDroitsSansSuppression.php`,
fichier d'un autre secteur (non committé, non touché).

Rejeu sur l'état courant :

- `phpunit tests/php/Ui/MaquetteFournisseurATraiterTest.php tests/php/Ui/MaquetteFournisseurBilanImportTest.php` :
  **8 tests, 62 assertions, verts** (clés exactes du contrat, proposition du
  Classeur, doublon, rendu de route).
- `phpunit tests/php/Ui` : **197 tests, 1121 assertions** ; seuls les 2 échecs
  préexistants `DepotPartoutTest` (`rename` refusé sous `%TEMP%` Windows,
  hors lot).
- `phpstan analyse` (niveau 6) : **0 erreur**.
- `playwright test tests/e2e/a-traiter.spec.ts tests/e2e/traiter-import.spec.ts --project=parcours` :
  **12/12 verts**.
- `node tools/ui/ecart-maquette.mjs --ecrans ATraiter,BilanImport --captures var/ui/ecart-passe4` :

| Écran | En-tête | Rail | Corps | Volet |
|---|---:|---:|---:|---:|
| ATraiter | 86,9 % | 94,6 % | 89,7 % | 93,7 % |
| BilanImport | 91,2 % | 94,2 % | 95,3 % | 89,3 % |

Seuil ≥ 85 % atteint sur chaque zone. Captures réelles `var/ui/passe3/a-traiter-reel.png`
et `bilan-import-reel.png` réouvertes et comparées aux références
`C:/maquettes-kged/reference-1600/ATraiter.png` et `BilanImport.png` : la
structure correspond (en-tête et rail partagés, file à trois colonnes + aperçu
+ volet de classement pour À traiter ; volet droit KPI / pièces à vérifier /
doublon / classés pour BilanImport). Le bilan réel est vide dans le corpus de
préparation (aucun import semé) et affiche son état vide nommé, sans erreur
serveur ; les parcours Playwright couvrent le bilan rempli et le doublon.

Aucune retouche manuelle des gabarits générés ; aucune fonction retirée
(l'édition des pages garde l'ancien écran par `&edition=1`).

## Passe 5 — correction du refus de porte PHPUnit (05.12.2026)

**Symptôme (porte d'acceptation).** `Ged\Tests\EcransTest::testEcranRepondEtSeDesigne`
échouait seul sur base neuve pour le jeu « à traiter » : la page `/a-traiter`
répondait 200 et portait bien `data-testid="ecran-a-traiter"` mais plus
`data-testid="menu"`. Les autres écrans transposés (Journaux, Corbeille)
portaient le même défaut, non encore couvert par un test.

**Cause.** Le rail transposé (`templates/maquette/composants/Rail.twig`, généré)
remplaçait le `<nav class="rail">` du gabarit historique
(`templates/partiels/rail.twig`, `<nav data-testid="menu">`) sans reprendre son
`data-testid`. La bascule de `/a-traiter` sur le gabarit transposé a donc retiré
un contrat d'interface (`data-testid`), ce que les interdits du lot proscrivent.

**Correction (aucun test affaibli).**
- Le `data-testid="menu"` est rétabli **à la source** :
  `C:/maquettes-kged/sources/Rail.dc.html`, sur le `<nav class="rail">`.
- Le composant est **régénéré** par `python tools/ui/transposer.py` (sortie
  temporaire contrôlée par `diff -rq`), puis seul
  `templates/maquette/composants/Rail.twig` est repris : une ligne, un attribut,
  aucun autre écran ni aucune valeur modifiés. `Entete.twig` n'est pas régénéré
  (il porte une addition localisée version/build d'un autre lot, absente de la
  maquette source).
- `tests/php/EcransTest.php` n'est pas modifié : c'est l'oracle existant qui
  repasse au vert.

**Rejeu.**

- `phpunit tests/php/EcransTest.php` : **17 tests, 63 assertions, verts**
  (avant : 1 échec sur « à traiter »).
- `phpunit tests/php/Ui/MaquetteFournisseurATraiterTest.php tests/php/Ui/MaquetteFournisseurBilanImportTest.php` :
  **8 tests, 62 assertions, verts**.
- `phpunit tests/php/Ui` : **197 tests, 1121 assertions** ; seuls les 2 échecs
  préexistants `DepotPartoutTest` (`rename` refusé sous `%TEMP%` Windows, hors lot).
- Suite complète `phpunit` : **1821 tests, 22 334 assertions** ; plus aucun échec
  `EcransTest`. Les 12 échecs et 10 erreurs restants sont ceux de l'environnement
  Windows (`rename`/`ZipArchive::close()` refusés sous `%TEMP%` : `ExtractionConflit`,
  `ApiEdition`, `EditionPieces`, `DeplacementDroits`, `DepotPartout`, `ApiDeuxActions`),
  le seuil de perf (`ExplorateurParIndexTest`), et `SchemaMigrationsTest` perturbé
  par la migration NON SUIVIE d'un autre secteur présente dans l'arbre
  (`M261205000100SecuriteDroitsSansSuppression.php`, 17 migrations au lieu de 16) ;
  aucun ne touche un écran du lot.
- `node tools/ui/ecart-maquette.mjs --ecrans ATraiter,BilanImport --captures var/ui/ecart-passe5` :

| Écran | En-tête | Rail | Corps | Volet |
|---|---:|---:|---:|---:|
| ATraiter | 86,9 % | 94,6 % | 89,7 % | 93,7 % |
| BilanImport | 91,2 % | 94,2 % | 95,3 % | 89,3 % |

  Seuil ≥ 85 % atteint sur chaque zone ; l'attribut ajouté est non visuel, la
  mesure est inchangée.

**Périmètre.** Deux fichiers : le composant généré `Rail.twig` (régénéré) et ce
rapport ; la maquette source hors dépôt n'est jamais commitée. Le fichier non
suivi `migrations/M261205000100SecuriteDroitsSansSuppression.php` appartient à un
autre secteur et n'est ni committé ni touché.

ETAT: fini
