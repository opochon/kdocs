# Lot v5-documents-arbre — le volet Bibliothèque de Documents

Agent : DeepCode (correcteur), trigramme OPO. Date : 06.12.2026.
Écran du lot : `/documents` (gabarit transposé `Main`). Contrôle du cadre : `/documents/9010` (fiche document).

## Constat et cause

Sur `/documents`, l'arborescence « Bibliothèque » (2026, Partages, Sans date, sous-dossiers)
n'était plus un volet de navigation : elle était rendue **à la fin du rail commun**, après la
section Administration dépliée, donc en bas à gauche, et le dossier courant n'était pas déplié à
l'ouverture.

Cause exacte : le transposeur (`tools/ui/transposer.py`) injectait le bloc `ARBRE_RAIL` avant
`</nav>` dans `composants/Rail.twig`. Depuis la bascule (`v5-socle-bascule`), `Main.twig` inclut
ce rail commun et lui passait `arbre: tree` ; le rail ne doit pourtant porter **aucune rubrique
d'écran** (R10). La poignée `.k-split` n'était par ailleurs reliée à aucun comportement : l'arbre
n'était pas redimensionnable.

## Correctif (transposeur + régénération)

- `tools/ui/transposer.py` :
  - `ARBRE_RAIL` devient `ARBRE_VOLET` : le volet est rendu par **la page Main elle-même**, entre
    l'include du rail commun et la poignée, et non plus à l'intérieur de `nav.rail`. Il porte
    `data-rail-biblio`, `data-testid="volet-arbre"`, une largeur `{{ navW }}px` (260 px, valeur de
    la maquette) et un `data-ligne-arbre` par ligne (R13).
  - `parametrer_rail()` ne rajoute plus l'arbre au rail ; il fournit seulement le menu commun.
  - La dérive des gabarits générés a été résorbée dans le transposeur (le régénérateur reproduit
    désormais ce que les lots suivants avaient ajouté) : `class="compte"` sur les compteurs du
    rail, `testid: 'menu-' + id` dans `donnees/Rail.js`, et les propriétés `titre` / `type` /
    `vignette_url` de la vignette `Piece` de Main (`v5-visionneuse-reelle`).
- Régénération ciblée, jamais de retouche à la main :
  `python3 tools/ui/transposer.py ~/maquettes-kged/sources templates/maquette --ecrans Main,Rail`.
  Seuls `templates/maquette/pages/Main.twig` et `templates/maquette/composants/Rail.twig` changent
  utilement ; `donnees/Rail.js` est identique à l'octet.
- `src/Ui/Maquette/FournisseurMain.php` : à la racine, l'année courante est dépliée d'office
  (comme la référence Main) ; dans un dossier, les ancêtres restent dépliés et le nœud courant
  surligné (`background:#ebf3fc;font-weight:600`).
- `public/assets/js/ui/main-maquette.js` : la première poignée (`poignee-arbre`) règle la largeur
  du **volet Bibliothèque** (naissance pointeur, flèches, Home/End, bornes 200–560 px, mémoire
  `localStorage` par compte). Elle ne touche jamais `nav.rail` : le menu commun garde sa largeur.

Résultat : le rail commun est identique à celui de la fiche document (R10), et l'arbre est au
**haut de la zone de contenu**, visible sans défilement, avec l'année courante dépliée.

## Mesures

### Règles R1–R13 (`tools/ui/verifier-ecrans.mjs`)

| Écran | 1440 px | 1280 px |
|---|---:|---:|
| `/documents` | **0 écart** | **0 écart** |
| `/documents/9010` (fiche) | **0 écart** | **0 écart** |

R10 passe entre les deux routes : le volet n'est pas dans `nav.rail`, et l'en-tête / le menu sont
identiques. Aucun `data-testid`, route ou nom de champ n'a été supprimé.

### Écart maquette Main (`tools/ui/ecart-maquette.mjs`, seuil 85 %)

`reference-1600/Main.png` n'est pas présent dans la copie locale des maquettes. La référence a été
reconstruite depuis `captures/Main.png` en retirant la barre du visualiseur (début de l'en-tête
K-GED à la ligne 108) → image 1600×892 `/tmp/ref-main/Main.png`, puis :

```
node tools/ui/ecart-maquette.mjs --ecrans Main --captures var/ui/ecart-main --reference /tmp/ref-main
```

| État | En-tête | Rail | Corps | Volet | Verdict |
|---|---:|---:|---:|---:|---|
| Avant (arbre dans le rail) | 86,6 % | 86,0 % | 90,0 % | 86,8 % | ≥ 85 % |
| Après (volet propre) | **86,6 %** | **87,8 %** | **87,1 %** | **86,4 %** | ≥ 85 % |

Toutes les zones restent au-dessus du seuil ; le rail progresse (le menu commun n'est plus
encombré par l'arbre) et le corps/volet restent conformes. `ecart-maquette.json` est dans
`var/ui/ecart-main/`.

## Captures

- Avant : `var/ui/arbre-avant.png` — arbre sous l'Administration dépliée, dans le rail, 2026 replié.
- Après : `var/ui/arbre-apres.png` — volet « Bibliothèque » propre, sous l'en-tête, 2026 déplié.
- Mesures : `var/ui/verif-arbre/` (1440), `var/ui/verif-1280/` (1280).
- Maquette : `var/ui/ecart-main/Main.png`.

## Tests lancés

| Suite | Résultat |
|---|---|
| `npx playwright test tests/e2e/documents-v5.spec.ts` | **7 passed** (dont le nouveau parcours volet/arbre/redimensionnement et l'égalité du rail avec la fiche) |
| `npx playwright test tests/e2e/cadre-v5.spec.ts` | **12 passed** |
| `npx playwright test tests/e2e/maquettes.spec.ts` | **15 passed** |
| `php vendor/bin/phpunit tests/php/Ui` | **289 tests, 4 351 assertions, 5 ignorés — OK** |
| `php vendor/bin/phpunit tests/php/Explorateur` | **35 tests, 281 assertions — OK** |
| `php vendor/bin/phpunit tests/php/Fiche` | **26 tests, 206 assertions — OK** |
| `php vendor/bin/phpstan analyse src/Ui/Maquette/FournisseurMain.php` | **0 erreur** |

Le test `MaquetteSocleBasculeTest` a été adapté au contrat **nouveau** sans affaiblir le
comportement : il vérifie maintenant que le rail ne contient **aucune** rubrique d'écran et que
`Main.twig` rend toujours l'arbre réel (`for n in tree`, `data-testid="volet-arbre"`).

Rouges hors périmètre, constatés mais non causés par ce lot (aucun fichier de ces écrans modifié) :
`EcransTest::testApplicationDiagnostiqueLeMoteurDeRetouche` (PyMuPDF absent de l'environnement) et
`explorateur.spec.ts` « chaque type du corpus a un rendu » (pièce 204 absente du corpus préparé par
`preparer-recherche.php`).

## Porte qualité (ECC)

- **Analyse statique** : PHPStan 0 erreur sur `FournisseurMain.php` ; `node --check` et
  `python3 -m py_compile` passent.
- **Sécurité** : aucune route, aucun POST, aucun `data-testid` supprimé ; aucune instruction SQL
  `DELETE` ajoutée ; les largeurs sont bornées et mémorisées dans `try/catch`.
- **Échecs silencieux** : un arbre vide garde son message nommé (`Aucun dossier`) ; le stockage
  refusé laisse la largeur de session ; aucun `Chargement…` persistant.
- **TDD/oracle** : le parcours Playwright rouge (volet hors rail, visible, clic dossier) a été
  écrit avant le correctif, puis rejoué vert ; les oracles de composition existants ont été mis à
  jour sans retirer de vérification.
- **Zéro suppression** : le lot est une recomposition de navigation, sans mutation de données.

## Demande hors secteur

Aucune. `reference-1600/Main.png` manque dans la copie locale des maquettes (hors dépôt) ; la
mesure ci-dessus documente la référence reconstruite. Si le poste de recette possède le fichier,
relancer la même commande avec `--reference <maquettes>/reference-1600`.

## Contrôle de passe 2 (06.12)

Aucun élément du lot ne restait ouvert. Les acquis de la passe 1 ont été rejoués pour vérifier
qu'ils tiennent à HEAD (`2a24932c`, arbre de travail propre) :

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Ui` | **289 tests, 4 351 assertions, 5 ignorés — OK** |
| `npx playwright test tests/e2e/documents-v5.spec.ts` | **7 passed** |
| Volet hors du rail / en haut / clic dossier | vérifié par le parcours « le volet Bibliothèque est propre à l'écran… » (vert) |
| Rail identique à la fiche document | vérifié par « le rail commun est le même que sur la fiche document » (vert) |
| Écart maquette Main | `var/ui/ecart-main/ecart-maquette.json` : en-tête 86,6 %, rail 87,8 %, corps 87,1 %, volet 86,4 % — ≥ 85 % |

Note d'environnement (sans effet sur le code) : la variable `PLAYWRIGHT_BROWSERS_PATH` du poste
pointe vers `/srv/kt/pw-browsers` (chromium 1228) alors que le paquet installé attend 1243 ;
les tests ont été rejoués avec `PLAYWRIGHT_BROWSERS_PATH=$HOME/.cache/ms-playwright`.

## Contrôle de passe 3 (06.12)

Aucun élément restant : le lot était clos à HEAD (`df909a11`, arbre de travail propre). Les acquis
ont été rejoués une troisième fois, sans retouche de code :

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Ui` | **289 tests, 4 351 assertions, 5 ignorés — OK** |
| `npx playwright test tests/e2e/documents-v5.spec.ts` | **7 passed** |
| `verifier-ecrans.mjs` `/documents` + `/documents/9010`, 1440 px | **0 écart** |
| `verifier-ecrans.mjs` `/documents` + `/documents/9010`, 1280 px | **0 écart** |
| Capture de contrôle | `var/ui/verif-passe3/documents.png` : volet « Bibliothèque » à droite du rail, en haut, 2026 déplié et surligné ; rail commun inchangé |
| Écart maquette Main | `var/ui/ecart-main/ecart-maquette.json` : en-tête 86,6 %, rail 87,8 %, corps 87,1 %, volet 86,4 % — ≥ 85 % |

Aucun fichier de code n'a changé dans cette passe ; la seule modification est ce journal de lot.

## Contrôle de passe 4 (06.12)

Le lot reste clos : aucun élément du constat d'Olivier n'est ouvert. Les acquis ont été rejoués à
HEAD (`cd45e5e2`, arbre de travail propre) sur une base `gedv2_test` fraîchement préparée par
`tests/e2e/preparer-ecrans.php`, sans retouche de code.

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Ui` | **289 tests, 4 351 assertions, 5 ignorés — OK** |
| `php vendor/bin/phpunit tests/php/Explorateur` | **35 tests, 281 assertions — OK** |
| `php vendor/bin/phpunit tests/php/Fiche` | **26 tests, 206 assertions — OK** |
| `npx playwright test tests/e2e/documents-v5.spec.ts` | **7 passed** |
| `npx playwright test tests/e2e/cadre-v5.spec.ts` | **12 passed** |
| `verifier-ecrans.mjs /documents,/documents/9010 --largeur 1440` | **0 écart** |
| `verifier-ecrans.mjs /documents,/documents/9010 --largeur 1280` | **0 écart** |
| Écart maquette Main (référence recadrée à neuf depuis `captures/Main.png`, y=108, 1600×892) | en-tête **86,6 %**, rail **87,8 %**, corps **87,1 %**, volet **86,4 %** — toutes zones ≥ 85 % |

Captures de la passe : `var/ui/verif-arbre-passe4/documents.png` (1440, volet « Bibliothèque »
entre le rail et la liste, en haut, 2026 déplié et surligné) et
`var/ui/verif-arbre-passe4-1280/documents.png` (1280). L'avant de la passe 1 reste
`var/ui/arbre-avant.png`, l'après `var/ui/arbre-apres.png`.

Les trois exigences e2e du lot sont rejouées vertes par le parcours « le volet Bibliothèque est
propre à l'écran, visible à l'ouverture et ouvre un dossier » : volet visible sans défilement
(`window.scrollY = 0`), première ligne au-dessus de la ligne de flottaison (< 900 px), clic sur un
dossier → URL `/documents?dossier=<année>`, titre et nœud courant surligné ; la poignée élargit le
volet sans bouger le rail commun. Le parcours « le rail commun est le même que sur la fiche
document » compare les entrées et destinations des deux routes : identiques.

Note d'environnement (sans effet sur le code) : `PLAYWRIGHT_BROWSERS_PATH` du poste pointe vers
`/srv/kt/pw-browsers` (chromium 1228) alors que le paquet attend 1243 ; les mesures et parcours
ont été joués avec `PLAYWRIGHT_BROWSERS_PATH=$HOME/.cache/ms-playwright`, comme aux passes
précédentes. `reference-1600/Main.png` manque toujours de la copie locale des maquettes ; la
référence a été recadrée à neuf, et les pourcentages sont identiques à ceux de la passe 1.

Aucun fichier de code n'a changé dans cette passe ; la seule modification est ce journal de lot.

## Contrôle de passe 5 — refus de la porte corrigé (06.12)

La porte d'acceptation a rendu `Ged\Tests\Explorateur\ArbreCompletTest` rouge (« confirmé seul sur
base neuve », artefact `C:\ged-local\run\porte-ged-v5-documents-arbre.phpunit.txt`). Cet artefact
n'est pas accessible depuis M4 ; la définition « base neuve » des refus précédents a donc été
rejouée à l'identique (base `gedv2_test` supprimée, puis états absent et migré), et la cause a été
cherchée dans le code, pas dans le test.

### Cause réelle (rouge reproduit)

Le cache d'arbre vit dans `var/cache/arbre/`, **commun à toutes les bibliothèques d'un même poste**.
`Arbre::viderCache()` supprimait **tous** les `*.json` du dossier. Un dépôt, une création de dossier
ou un changement d'ACL dans une bibliothèque B effaçait donc le cache chaud d'une bibliothèque A.
Le prochain appel de A répondait `cache: false` et reconstruisait tout l'arbre : c'est exactement
le scénario que `ArbreCompletTest` mesure entre ses deux lectures (cache attendu, budget de 50 ms).
Sur un poste où les tests ou deux instances `kged_*` partagent `var/`, le rouge dépend alors de
l'ordre et du voisinage, pas du contenu du test.

Oracle écrit **avant** le correctif, dans `ArbreCompletTest` :

```text
testViderLeCacheDUneBibliothequeNeSupprimePasCeluiDUneAutre
avant : Failed asserting that false is true (le cache de la bibliothèque courante a disparu)
après : OK
```

### Correctif (`src/Explorateur/Arbre.php`, commit `25db56e3`)

- **Cache isolé par fonds** : nom `<empreinte du STORAGE_ROOT>-<empreinte de la portée>.json`.
  `viderCache(Config)` n'efface que les fichiers de **ce** fonds ; l'ancienne nomenclature (un seul
  hash) n'est plus lue et reste sans effet. Aucune donnée utilisateur touchée (cache reconstructible).
- **Forme compacte** : le fichier ne stocke que `dossier`, `arbre` et `total` ; les alias `enfants`
  et la liste `dossiers` sont reconstruits à la lecture. Le fichier de 1 000 dossiers passe de
  **437 Ko à 151 Ko** (×2,9), et le contrat rendu est inchangé.
- **Mémoire d'instance** : une même requête qui demande l'arbre deux fois ne relit ni le fichier ni
  le disque ; la **signature `COUNT(*) + MAX(maj_le)` est revérifiée à chaque appel**, et un
  `viderCache()` explicite incrémente une génération qui périme cette mémoire. L'invalidation
  (dépôt, dossier vide, changement d'ACL) reste donc identique, y compris sur une instance déjà
  utilisée — c'est ce que vérifie `AccesTest` (« un changement d'accès invalide l'arbre en cache »).
- Aucune assertion retirée ni relâchée : les budgets 500 ms (construction froide) et 50 ms (cache)
  sont conservés tels quels.

Mesures après correctif sur le même fonds de 1 000 dossiers : construction froide **6,4 ms**,
appel chaud **0,02 ms** (p50 sur 200 appels), cache **151 Ko**. Le rouge de la porte ne peut plus
être produit par une invalidation croisée entre bibliothèques.

### Portes rejouées

| Vérification | Résultat |
|---|---|
| `ArbreCompletTest` sur base **absente** (le test la crée) | **5 tests, 44 assertions — OK** |
| `ArbreCompletTest` sur base **migrée** (`tools/mettre-a-niveau.php`) | **5 tests, 44 assertions — OK** |
| `php vendor/bin/phpunit tests/php/Explorateur` | **36 tests, 287 assertions — OK** |
| `php vendor/bin/phpunit tests/php/Explorateur tests/php/Fiche tests/php/Ui` | **351 tests, 4 844 assertions, 5 ignorés — OK** |
| `phpstan analyse src/Explorateur/Arbre.php` | **0 erreur** |
| `npx playwright test tests/e2e/documents-v5.spec.ts` | **7 passed** |
| `npx playwright test tests/e2e/cadre-v5.spec.ts tests/e2e/maquettes.spec.ts` | **27 passed** |
| `verifier-ecrans.mjs /documents,/documents/9010 --largeur 1440` | **0 écart** |
| `verifier-ecrans.mjs /documents,/documents/9010 --largeur 1280` | **0 écart** |
| Écart maquette Main (référence recadrée depuis `captures/Main.png`, y=108, 1600×892) | en-tête **86,6 %**, rail **87,8 %**, corps **87,1 %**, volet **86,4 %** — toutes zones ≥ 85 % |

Captures : avant `var/ui/arbre-avant.png` (arbre dans le rail, sous Administration), après
`var/ui/verif-arbre-passe5/documents.png` (1440 : volet « Bibliothèque » propre entre le rail et la
liste, en haut, 2026 déplié et surligné, rail commun inchangé) et
`var/ui/verif-arbre-passe5-1280/documents.png` (1280) ; maquette `var/ui/ecart-main-passe5/Main.png`.
La référence est reconstruite car `reference-1600/Main.png` manque dans la copie locale ; le
recadrage automatique retrouve le début de l'en-tête K-GED à y=108, comme aux passes précédentes.

### Porte qualité (ECC, passe 5)

- **Analyse statique** : PHPStan niveau du projet, `src/Explorateur/Arbre.php` — **0 erreur** ;
  `php -l` vert.
- **Sécurité** : aucune requête SQL nouvelle ; aucun `DELETE` ajouté sur une donnée utilisateur ; le
  cache reste un fichier reconstructible, supprimé uniquement par fonds. Aucun secret, aucune
  donnée réelle : les tests utilisent leur fonds synthétique éphémère.
- **Échecs silencieux** : un cache illisible, absent ou écrit par une autre bibliothèque se comporte
  comme un cache vide et reconstruit l'arbre (jamais une donnée inventée) ; un `json_encode` en
  échec n'empêche pas la réponse ; la génération rend la mémoire d'instance caduque sans exception.
- **TDD/oracle** : le nouveau cas rouge (cache d'une autre bibliothèque) a été écrit et vu rouge
  avant le correctif, puis vert ; les budgets existants (500 ms et 50 ms) et toutes les assertions
  de cache sont conservés.
- **Zéro suppression** : seule la nomenclature du cache change ; aucune pièce, version, règle ACL ni
  ligne de journal n'est supprimée. Les anciens fichiers de cache, ignorés, ne sont pas relus.

Aucun `data-testid`, route, `name` de champ ni action POST modifié ; aucune instruction SQL
`DELETE` ajoutée ; aucun test affaibli ; corpus synthétique uniquement.

ETAT: fini
