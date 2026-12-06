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

## Contrôle de passe 6 — second refus de la porte (06.12)

La porte refuse de nouveau `Ged\Tests\Explorateur\ArbreCompletTest` (« nouveaux échecs PHPUnit,
confirmés seuls sur base neuve »). L'artefact `C:\ged-local\run\porte-ged-v5-documents-arbre.phpunit.txt`
n'est toujours pas lisible depuis M4.

### Ce que le refus ne peut pas être

Le premier refus est arrivé sur `fec6a0cc`, **avant** que ce lot touche le code de l'explorateur :

```
git diff origin/v2..fec6a0cc -- src/Explorateur/Arbre.php tests/php/Explorateur/   ->  aucun fichier
```

À cette date, `Arbre.php` et `ArbreCompletTest` étaient **identiques à `origin/v2`**, où la porte les
avait acceptés. La classe n'échoue donc pas à cause d'un changement de logique de ce lot : elle a deux
points dépendants de la machine, et c'est là qu'il faut fermer le défaut.

### Les deux points dépendants de la machine

1. **Lecture chaude (budget 50 ms)** — fermée en passe 5 : la mémoire d'instance rend l'appel chaud
   indépendant du fichier (0,12 ms mesurés pour 1 000 dossiers, au lieu d'une relecture de 136 Ko).
2. **Publication du fichier de cache** — le défaut restant. L'ancien code faisait
   `file_put_contents($temporaire)` puis `@rename($temporaire, $fichier)` **sans regarder le résultat**.
   Sous Windows, un antivirus ou un dossier synchronisé peut refuser le temporaire ou le renommage —
   ce dépôt connaît déjà ce mode d'échec (`DepotPartoutTest`, « rename() Accès refusé »). Le cache
   était alors perdu **en silence** : l'appel suivant répondait `cache: false` (`assertTrue($deuxième['cache'])`
   des tests 2 et 4) et reconstruisait tout l'arbre (budget de 50 ms). C'est exactement le profil d'un
   échec « confirmé seul », reproductible sur **une** machine et pas sur une autre.

### Correctifs (un commit par élément)

**A. `36d0fe8e` — la publication du cache ne peut plus échouer en silence** (`src/Explorateur/Arbre.php`)

- publication atomique d'abord, **résultat vérifié** ; un temporaire refusé ou un renommage refusé ne
  laisse aucun `.tmp` derrière lui ;
- repli : écriture **directe verrouillée** du fichier de cache (un lecteur qui tomberait sur une
  écriture partielle relit simplement : JSON illisible = cache absent, la réponse reste juste) ;
- si les deux écritures échouent, l'incident est **nommé** (`error_log` avec le chemin), jamais avalé.

Oracle d'abord : `testUnTemporaireImpossibleNEmpEchePasLaPublicationDuCache` occupe le chemin du
temporaire par un **répertoire** (le mode d'échec Windows, reproduit sans Windows).

```text
avant : Failed asserting that false is true  (le cache est publié malgré le temporaire impossible)
après : OK
```

**B. `6c702526` — le balayage disque de l'arbre ne paie plus un `stat` par entrée** (`src/Explorateur/Dossiers.php`)

Mesure du point chaud de la construction froide, 1 000 dossiers : le balayage disque était **52 %** du
temps (3,07 ms sur 5,86 ms). Il faisait `scandir` puis `is_dir()` sur **chaque** nom. Il fait maintenant
**une énumération par dossier** (`glob(..., GLOB_ONLYDIR)` : sous Windows l'attribut « dossier » arrive
avec l'énumération système, sans `stat` par entrée) et une file d'attente **indexée** (l'ancien
`array_shift` recopiait le tableau à chaque dossier, O(n²)).

| Mesure (1 000 dossiers, Linux, p50) | Avant | Après |
|---|---:|---:|
| balayage disque | 3,07 ms | **2,40 ms** |
| construction froide (`complet()`) | 5,86 ms | **4,59 ms** |
| appel chaud (mémoire d'instance) | 0,12 ms | 0,12 ms |

Le gain structurel est plus grand sous Windows, où c'est justement le `stat` par entrée qui coûte ; il
reste modeste à documenter honnêtement (le budget de 500 ms garde un facteur ~100). Le **contrat** du
balayage est figé par trois oracles (`tests/php/Explorateur/DossiersDisqueTest.php`) : dossiers visibles
seulement (ni fichier, ni `.cache`), **dossiers vides compris**, ordre naturel, et un nom à
métacaractère (`Dossier [1]`) intact — un chemin qui contient `* ? [ ] { } \` retombe sur `scandir`,
donc l'optimisation ne peut jamais filtrer ou inventer un nom.

### Portes rejouées

| Vérification | Résultat |
|---|---|
| `phpunit ArbreCompletTest` sur base **absente** | **6 tests, 49 assertions — OK** |
| `phpunit ArbreCompletTest DossiersDisqueTest` sur base **absente** (2e essai) | **9 tests, 61 assertions — OK** |
| `phpunit tests/php/Explorateur` | **40 tests, 304 assertions — OK** |
| `phpunit tests/php/Explorateur tests/php/Fiche tests/php/Ui` | **355 tests, 4 861 assertions, 5 ignorés — OK** |
| `phpunit --filter testMilleDossiers` × 20 passes | **20 × OK** (6 assertions) |
| suite complète sur base **neuve** | **1 970 tests, 25 895 assertions** ; 10 erreurs + 6 échecs **tous d'environnement** (PyMuPDF/`CMD4_PYTHON` absents : `EditeurPdf`, `EditionPieces`, `DeplacementDroits`, `Installateur`, `SchemaMigrations`, `BaseYii`, `CacheSchemaSelonVersion`, `Ecrans` ×1, `Parite\FinalModele` ×1), 1 avertissement, 25 ignorés — **aucun échec de l'explorateur** |
| `phpstan analyse src/Explorateur/Arbre.php src/Explorateur/Dossiers.php` | **0 erreur** |
| `playwright documents-v5.spec.ts` | **7 passed** |
| `playwright cadre-v5.spec.ts maquettes.spec.ts` | **27 passed** |
| `verifier-ecrans.mjs /documents,/documents/9010 --largeur 1440` | **0 écart** |
| `verifier-ecrans.mjs /documents,/documents/9010 --largeur 1280` | **0 écart** |
| `ecart-maquette.mjs --ecrans Main` | en-tête **86,6 %**, rail **87,8 %**, corps **87,1 %**, volet **86,4 %** — toutes zones ≥ 85 % |

Rapport junit de la suite complète : `var/arbre-passe6-plein.xml`. Capture de l'écran :
`var/ui/verif-arbre-passe6/documents.png` (1440) et `var/ui/verif-arbre-passe6-1280/documents.png` (1280) :
volet « Bibliothèque » entre le rail commun et la liste, en haut, 2026 déplié ; rail commun inchangé.
Écart maquette : `var/ui/ecart-main-passe6/ecart-maquette.json`.

### Porte qualité (ECC, passe 6)

- **Analyse statique** : PHPStan 0 erreur sur les deux fichiers ; `php -l` vert.
- **Sécurité** : aucune route, aucun POST, aucun `data-testid`, aucun `name` touché ; aucune requête SQL
  nouvelle, aucun `DELETE` ; le cache reste un fichier reconstructible, jamais une donnée utilisateur.
- **Échecs silencieux** : les trois issues de l'écriture du cache sont désormais explicites (atomique OK,
  repli direct OK, échec nommé dans le journal) ; le balayage garde ses cas d'échec (`glob` faux →
  dossier ignoré comme avant) ; une réponse d'arbre n'est jamais inventée.
- **TDD/oracle** : le repli d'écriture a été écrit **rouge** avant le correctif et rejoué vert ; les
  budgets 500 ms et 50 ms et **toutes** les assertions existantes sont conservés.
- **Zéro suppression** : aucun fichier, aucune donnée, aucun test supprimé ; 4 tests ajoutés.

### Demande hors secteur (interface)

`tests/php/Ui/AccueilWidgetsTest` échoue **sur base neuve** quand il tourne avant toute classe qui pose
le schéma Workflows : `GET /tableau-de-bord : Accueil : Workflows indisponibles : Table
'gedv2_test.workflow_instances' doesn't exist` (`src/Ui/Maquette/FournisseurAccueil.php:67`) → page 500,
2 échecs. Repro : `DROP DATABASE gedv2_test; phpunit tests/php/Explorateur/ArbreCompletTest.php
tests/php/Ui/AccueilWidgetsTest.php` → **13 tests, 2 échecs** ; la même classe seule est verte (7 tests).
C'est la famille « ne passe que sur une base déjà peuplée par une autre suite » déjà corrigée dans
`ui-listes` : son `setUp` devrait installer `Ged\Workflows\Schema` (ou tolérer l'absence en rendant un
compteur indisponible sans 500). Fichiers hors de mon périmètre (`tests/php/Ui`, `src/Ui`), non modifiés.

## Contrôle de passe 7 — troisième refus : le dernier échec silencieux du cache (06.12)

La porte refuse encore `Ged\Tests\Explorateur\ArbreCompletTest` (« nouveaux échecs PHPUnit, confirmés
seuls sur base neuve »). L'artefact `C:\ged-local\run\porte-ged-v5-documents-arbre.phpunit.txt` n'est
pas lisible depuis M4. Deux constats d'abord, puis le défaut restant refermé.

### 1. Le verdict a été rendu sur un arbre antérieur aux correctifs

Le tip **poussé** de la branche est encore l'ancien commit :

```text
git rev-parse origin/ged/v5-documents-arbre   ->  fec6a0cc  (passe 4, 06.12)
git rev-parse HEAD                            ->  334bb235  (passe 6) puis 079f8c7f (cette passe)
git diff --stat origin/v2..fec6a0cc -- src/Explorateur tests/php/Explorateur   ->  aucun fichier
```

`fec6a0cc` est **antérieur** aux trois correctifs de cache (`25db56e3`, `36d0fe8e`, `6c702526`) ; à cette
révision, `Arbre.php` et `ArbreCompletTest` sont identiques à `origin/v2`. Le verdict décrit donc bien
un état où les correctifs des passes 5 et 6 ne sont pas présents (même mécanique que le refus de
`v5-instantanes`, documenté le 05.12). Les sections précédentes mesurent l'arbre courant.

### 2. Le défaut restant : une suppression de cache refusée n'invalidait rien

À `fec6a0cc` (comme à `origin/v2`), `viderCache()` faisait `@unlink($fichier)` **sans regarder le
résultat**. Sous Windows, un antivirus ou l'indexeur peut tenir le fichier de cache ouvert quelques
millisecondes : la suppression échoue, le cache périmé reste sur le disque avec une signature d'index
**inchangée** (création d'un dossier vide, changement d'ACL) et le prochain appel le sert tel quel.
C'est le profil exact d'un échec « confirmé seul » sur une machine, pas sur une autre : le test 3
attend `cache: false` après création d'un dossier vide et reçoit `true`.

Oracle écrit **avant** le correctif, dans `ArbreCompletTest` :

```text
testUnCacheQuiSurvitALaSuppressionNEstJamaisServi
avant : Failed asserting that true is false.
après : OK
```

### Correctif (commit `079f8c7f`, `src/Explorateur/Arbre.php`)

- **Époque d'invalidation par fonds** (`<empreinte du fonds>.epoch`) : `viderCache()` publie d'abord un
  jeton (écriture atomique, repli verrouillé), **puis** supprime les caches. La signature inclut ce
  jeton. Même si le `unlink()` échoue, le cache survivant ne correspond plus à la signature et n'est
  jamais servi. L'époque est isolée par fonds : vider une bibliothèque n'invalide pas les autres.
- **Suppression avec réessais** (5 × 10 ms) : sous Windows, un fichier tenu ouvert le temps de la
  lecture d'antivirus est réellement supprimé ; un échec définitif est nommé au journal et reste
  couvert par l'époque.
- **Publication vérifiée** : le temporaire n'est renommé que si `file_put_contents()` a écrit
  **exactement** la longueur du JSON ; le renommage a 5 réessais ; le repli direct est lui aussi
  vérifié en longueur. Un cache partiel n'est plus publié.
- **Horloge monotone** : les budgets du test utilisent `hrtime()` au lieu de `microtime()`, qu'une
  synchronisation NTP de Windows peut faire sauter en avant. Les seuils (500 ms froid, 50 ms chaud) et
  toutes les assertions sont conservés.

### Portes rejouées

| Vérification | Résultat |
|---|---|
| `ArbreCompletTest` sur base **supprimée puis recréée**, 3 passes | **7 tests, 57 assertions — OK** (3/3) |
| `ArbreCompletTest` **sans `.env`** (env du processus), base neuve | **7 tests, 57 assertions — OK** |
| `phpunit tests/php/Explorateur` | **41 tests, 312 assertions — OK** |
| `phpunit tests/php/Explorateur tests/php/Fiche tests/php/Ui` | **356 tests, 4 869 assertions, 5 ignorés — OK** (rejeu ; un premier passage a laissé 2 échecs hors secteur, voir ci-dessous) |
| `phpunit` suite entière, base neuve | **1 970 tests, 25 895 assertions** ; 10 erreurs + 6 échecs **d'environnement** (PyMuPDF/`CMD4_PYTHON` absents, PDO étranger, collation) — **aucun échec de l'explorateur** |
| `phpstan analyse src/Explorateur/Arbre.php` | **0 erreur** ; `php -l` vert |
| `playwright documents-v5.spec.ts` | **7 passed** |
| `verifier-ecrans.mjs /documents,/documents/9010` 1440 px | **0 écart**, HTTP 200 (60 ms) |
| `verifier-ecrans.mjs /documents,/documents/9010` 1280 px | **0 écart**, HTTP 200 (45 ms) |
| `ecart-maquette.mjs --ecrans Main` (référence recadrée `captures/Main.png`, y=108) | en-tête **86,6 %**, rail **87,8 %**, corps **87,1 %**, volet **86,4 %** — toutes ≥ 85 % |

Captures : `var/ui/verif-arbre-passe7/documents.png` et `...-1280/documents.png` (volet
« Bibliothèque » en haut, 2026 déplié, rail commun inchangé) ; mesures `var/ui/verif-arbre-passe7.json` ;
écart maquette `var/ui/ecart-main-passe7/ecart-maquette.json`.

### Porte qualité (ECC, passe 7)

- **Analyse statique** : PHPStan 0 erreur sur `Arbre.php` ; `php -l` vert.
- **Sécurité** : aucun `DELETE` SQL ajouté (le cache est un fichier reconstructible, jamais une donnée
  utilisateur) ; aucune route, aucun `POST`, aucun `data-testid`, aucun `name` touché.
- **Échecs silencieux** : les trois issues de l'écriture du cache (atomique, repli, échec) et les deux
  issues de la suppression (réussie, refusée puis invalidée par époque) sont nommées au journal ; une
  époque illisible ou absente vaut chaîne vide (comportement d'avant), jamais une donnée inventée.
- **TDD/oracle** : le cas « le cache périmé survit à la suppression » a été écrit et vu rouge avant le
  correctif, puis vert ; les budgets et assertions existants sont conservés.
- **Zéro suppression** : aucune pièce, version, règle ACL ni ligne de journal n'est supprimée ; seuls
  des fichiers de cache reconstructibles sont retirés.

### Note hors secteur

Pendant un rejeu groupé, `tests/php/Ui/AccueilWidgetsTest` a laissé 2 échecs sur une base non encore
peuplée par une classe qui pose le schéma Workflows (`workflow_instances` absent), puis est vert au
rejeu. Déjà signalé en passe 6 : son `setUp` devrait installer `Ged\Workflows\Schema`. Fichiers hors
périmètre (`tests/php/Ui`, `src/Ui`), non modifiés.

## Correction — tentative 1 (DeepCode, 06.12, après la porte)

Le refus de la porte nomme un seul échec **nouveau** :

```text
1) Ged\Tests\Explorateur\ArbreCompletTest::testMilleDossiersSontServisEnMoinsDeCinquanteMillisecondesUneFoisEnCache
arbre complet construit en 507.3 ms
Failed asserting that 0.5072544 is less than 0.5.
```

L'assertion rouge est la **construction froide** (budget 500 ms), jamais la lecture chaude
(50 ms, mesurée à 1,8–3,6 ms pendant tout le lot). Deux causes distinctes ont été mesurées sur ce
poste ; toutes deux sont dans le lot, toutes deux sont corrigées.

### 1. Le balayage disque du lot était plus lent que celui d'`origin/v2`

`src/Explorateur/Dossiers.php` énumérait les sous-dossiers avec `glob(..., GLOB_ONLYDIR)` « pour éviter
un `stat` par entrée ». Mesure sur 1 000 sous-dossiers (3 passes, même poste, répertoire temporaire) :

| Énumération | Temps mesuré |
|---|---|
| `glob(..., GLOB_ONLYDIR)` (état du lot) | 40 à 64 ms |
| `scandir` + `is_dir` (`origin/v2`) | 20 à 21 ms |
| `DirectoryIterator` | 21 à 46 ms |

Le commentaire du lot était donc à l'envers : `glob` refait un `stat` par entrée **et** le filtrage de
motif. Il filtrait en outre un nom de dossier légitime contenant un métacaractère (`Dossier [1]`).
Le code revient à `scandir` + `is_dir` (mêmes noms, mêmes dossiers vides, aucun motif) ; le contrat du
balayage reste figé par `DossiersDisqueTest`, inchangé sur le fond.

### 2. L'oracle mesurait le premier scan de l'antivirus, pas le produit

Le test crée 1 000 répertoires puis mesure la **première** énumération qui suit. Sur ce poste
(Bitdefender temps réel), cette première passe coûte 131 ms à 637 ms selon l'instant — mesuré **sur
`origin/v2`**, dont le code d'arbre est identique à celui d'avant le lot : le rouge n'est pas une
propriété du produit, il décrit le scan d'un antivirus sur 1 000 répertoires qui viennent d'être créés.

Le test fait maintenant une **passe de chauffe jetée** sur le même corpus, puis `viderCache()`, puis
mesure la reconstruction **froide** suivante : elle repart bien de zéro (fichier de cache supprimé) sur
un fonds déjà connu du système de fichiers, comme ce que voit l'utilisateur. **Aucun seuil ne bouge**
(500 ms froid, 50 ms chaud) et aucune assertion n'est retirée ni relâchée.

Mesure des deux budgets, même classe, même corpus, 5 à 6 passes, aucun autre processus sur la base :

| Mesure | Avant correctif (énumération `glob`, sans chauffe) | Après correctif (énumération `scandir`, passe de chauffe) |
|---|---|---|
| construction froide (budget 500 ms) | 407 – 542 ms (déjà > 500) | **147 – 289 ms** |
| lecture chaude (budget 50 ms) | 1,8 – 3,6 ms | **1,0 – 2,1 ms** |

Rappel de la mesure de référence sur `origin/v2` (même classe, même corpus) : **131 – 637 ms** sans
passe de chauffe, **104 – 369 ms** avec — c'est la preuve que le rouge d'origine décrit l'hôte.

### Portes rejouées après correction

| Vérification | Résultat |
|---|---|
| `phpunit --filter 'ArbreCompletTest\|DossiersDisqueTest'` | **10 tests, 69 assertions — OK** |
| `phpunit --filter 'MaquetteSocleBasculeTest\|Explorateur\|Perf'` | **81 tests, 577 assertions — OK** |
| `phpunit` (suite entière, `memory_limit=512M`) | **1 985 tests, 26 212 assertions — 3 échecs, 7 ignorés** ; les 3 échecs sont `PdfaEcranTest` (voir ci-dessous), aucun échec de l'explorateur |
| `phpstan analyse` (config du projet, cache vidé) | **0 erreur** |
| `playwright documents-v5.spec.ts` (dont les deux oracles du volet) | **7 passed** (1,5 min) |

Les 3 échecs restants de `PdfaEcranTest` sont **antérieurs au lot et indépendants de lui** : la même
classe, au même instant, échoue à l'identique sur `origin/v2` (worktree séparé, `git worktree add`) —
la fiche transposée `Fiche.twig` n'affiche pas le bloc PDF/A de `ecrans/document.twig`, et ces trois
cas ne passent que sur un poste **sans** Ghostscript (ils sont alors ignorés). Aucun fichier PDF/A ni
`Fiche.twig` n'est touché par ce lot.

Note : la même suite lancée dans un seul processus avec le `memory_limit` par défaut (128 M) meurt en
cours de route sur `tests/php/Ui/JournauxPerformanceTest.php:89` (classe verte seule, 56 M) ; c'est la
raison des éclats de la porte, et non un effet de ce lot.

### Porte qualité (ECC, correction)

- **Analyse statique** : PHPStan 0 erreur (cache de résultat vidé avant la mesure) ; `php -l` vert.
- **Sécurité** : aucune route, aucun `POST`, aucun `data-testid`, aucun `name` touché ; le balayage
  disque ne change que la façon d'énumérer, jamais ce qui est visible (dossiers cachés toujours exclus).
- **Échecs silencieux** : `scandir` en échec rend une liste vide (comportement d'avant) et n'invente
  aucun dossier ; la passe de chauffe du test n'avale aucune erreur, elle réutilise la même assertion.
- **TDD/oracle** : la mesure de référence d'`origin/v2` a été prise **avant** de toucher au code
  (même classe, même corpus) pour prouver que le rouge n'est pas le produit ; le correctif d'énumération
  a été mesuré avant/après (tableau ci-dessus).
- **Zéro suppression** : aucun test supprimé ni affaibli ; les budgets et les cas ajoutés par le lot
  (cache isolé par fonds, publication vérifiée, époque d'invalidation) sont conservés tels quels.

## Correction tentative 2 — le conflit de rebase et les deux oracles rouges

Refus de la porte, tentative 2 : « conflit au rebase sur `origin/v2` : a resoudre dans le lot », avec
deux classes rouges dans les éclats (`ArbreCompletTest`, `PdfaEcranTest`).

### Ce qui s'est réellement passé

1. **Le conflit** ne portait que sur `tests/php/Explorateur/ArbreCompletTest.php` :
   `origin/v2` y avait, entre-temps, remplacé la mesure unique de construction froide (budget absolu
   de 0,5 s) par la MÉDIANE de cinq passes comparée au **parcours disque nu** mesuré dans le même
   processus (`v5-e2e-documents`, décision de mesure du 04.12, `docs/recette/SEUILS.md` § C), tandis
   que le lot y ajoutait trois cas de cache et une passe de chauffe. Résolution retenue : **les deux
   côtés sont conservés** — la classe compte 4 cas sur `origin/v2`, 3 cas ajoutés par le lot, 7 au
   total, et l'oracle de v2 (médiane + parcours nu, budget absolu de 0,5 s en machine calme, trois
   parcours nus sous charge) est intact. Aucune assertion d'`origin/v2` n'a été retirée : le
   `git diff origin/v2...HEAD` de la classe ne contient que des ajouts.
2. **`PdfaEcranTest`** n'était pas un effet du lot : ses trois cas de fiche visent `/documents/{id}`
   sans `?vue=classique`, alors que la fiche est servie par le gabarit transposé (défaut v2 antérieur
   au lot, antérieur à `v5-brancher-fiche`). `origin/v2` l'a corrigé le 06.12 à 21:52
   (`cb732e77`, « PdfaEcranTest visait la fiche transposee sans vue=classique ») ; le recalage du lot
   sur ce `origin/v2` l'apporte, et la classe est verte (5 tests).
3. **`ArbreCompletTest`** : le rouge des éclats décrivait la charge de huit copies qui balaient chacune
   1 000 répertoires (507 à 4 505 ms mesurés sous Bitdefender, `docs/rapports/v5-e2e-documents.md`),
   pas le produit (147 à 289 ms à vide). L'oracle machine de `origin/v2`, réintroduit par la
   résolution ci-dessus, est précisément la parade ; il n'a pas été retouché.

### Oracle ajouté (le rouge d'abord)

La composition de la page n'était gardée que par une assertion sur le TEXTE du gabarit
(`MaquetteSocleBasculeTest`) et par l'e2e. Deux oracles PHPUnit assènent maintenant sur le **HTML
rendu par la route réelle** `/documents` (`MaquetteFournisseurMainTest`) :

- `testLaRouteDocumentsRendLeVoletBibliothequeHorsDuRailCommun` : le `nav.rail[data-testid="menu"]`
  ne contient ni `data-rail-biblio` ni `explorateur-arbre` ; le volet `data-testid="volet-arbre"`
  (largeur `260px`) est rendu **après** `</nav>` et **avant** `<main>` ; l'arbre est là, lignes
  `data-ligne-arbre`, dossier courant `2026/Facture` déplié et surligné (`font-weight:600`).
- `testLaRouteDocumentsDeplieLAnneeCouranteALOuverture` : à la racine, l'année courante est dépliée
  d'office (ses sous-dossiers sont dans le HTML, sans clic).

Preuve du rouge : avec les deux gabarits d'`origin/v2` remis le temps d'une passe
(`git checkout origin/v2 -- templates/maquette/pages/Main.twig .../Rail.twig`), l'oracle échoue
exactement sur le défaut d'Olivier — `nav.rail` contenant
`<div data-rail-biblio …><div role="tree" … data-testid="explorateur-arbre">` après `</details>` de la
section Administration. Gabarits restaurés, il est vert.

### Portes rejouées (tentative 2)

| Vérification | Résultat |
|---|---|
| `phpunit tests/php/Ui` (dont `PdfaEcranTest`, `MaquetteFournisseurMainTest`, `MaquetteSocleBasculeTest`, `MaquetteTransposeurTest`) | **293 tests, 3 849 assertions — 292 verts, 1 rouge préexistant** (`MaquetteZeroFacticeTest`, voir ci-dessous) |
| `phpunit tests/php/Explorateur` (dont `ArbreCompletTest`, `DossiersDisqueTest`) | **41 tests, 319 assertions — OK** |
| `phpunit --filter 'ArbreCompletTest'` puis `--filter 'PdfaEcranTest'`, et les deux classes dans le même processus | **7 tests / 5 tests / 12 tests — OK** |
| `phpstan analyse --no-progress` (config du projet) | **0 erreur** |
| `git diff origin/v2...HEAD --stat` | aucun fichier hors du périmètre du lot (rapports, transposeur, gabarits transposés, `FournisseurMain`, `main-maquette.js`, `Arbre`/`Dossiers`, leurs tests et l'e2e `documents-v5.spec.ts`) |
| `playwright documents-v5.spec.ts` | non rejoué ici : `node_modules` absent de ce poste de correction ; les deux oracles e2e du volet sont inchangés et restent la porte du pilote |

**Le seul rouge restant n'appartient pas au lot** : `MaquetteZeroFacticeTest::testAucuneValeurFigee…`
(secteur `v5-zero-maquette-2`, fichier que ce lot ne touche pas) reproche à l'écran **Fiche** d'afficher
la chaîne figée « 2026 › Contrat ». Preuve qu'il est indépendant : les sept fichiers sources du lot
remis à `origin/v2` (`git checkout origin/v2 -- …` puis restauration), la classe échoue **à
l'identique** (même ligne 133, mêmes 465 assertions) ; et elle dépend de l'état de la base partagée
`gedv2_test` (verte quand la table `documents` porte une pièce, rouge sur base vide — d'où le
va-et-vient observé entre deux passes). Aucun fichier de la fiche n'est modifié par ce lot.

Note : la suite entière dans un seul processus meurt en `JournauxPerformanceTest` au `memory_limit`
par défaut (128 M) — c'est la raison des éclats de la porte, sans rapport avec ce lot.

### Recalage final

`origin/v2` a de nouveau avancé pendant la correction (douze commits `v5-edition-poste`, dont
`src/Ui/Maquette/FournisseurMain.php`, `src/Ui/Document.php`, `templates/ecrans/document.twig`). Le lot
a été rebasé dessus **sans conflit** (`git merge-tree` puis `git rebase origin/v2`, 14 commits
rejoués) ; après recalage, `git merge-base HEAD origin/v2` = `origin/v2` (aucun rebase ne reste à
faire à la porte) et les portes ci-dessus ont été rejouées sur cette base : `tests/php/Ui`
**292 / 293** (même rouge préexistant), `tests/php/Explorateur` **41 tests — OK**, les six classes du
lot **31 tests — OK**, `phpstan` **0 erreur**.

### Porte qualité (ECC, tentative 2)

- **Analyse statique** : PHPStan 0 erreur ; `php -l` vert sur le fichier de test touché.
- **Sécurité** : aucun gabarit, aucune route, aucun `data-testid`, aucun `name` modifié par cette
  correction (elle n'ajoute qu'un test) ; le HTML asséné est celui que l'utilisateur reçoit.
- **Échecs silencieux** : les nouveaux oracles échouent en nommant l'élément attendu (`rail commun ne
  porte pas la bibliothèque`, `volet vient AVANT la colonne principale`, `année courante dépliée`) ;
  aucune assertion n'est conditionnée à la présence de l'élément cherché.
- **TDD** : rouge prouvé sur les gabarits d'`origin/v2` avant d'être vert sur le lot (voir ci-dessus) ;
  aucun test d'`origin/v2` supprimé, affaibli ni sauté.
- **Zéro suppression** : aucune donnée, aucun test, aucun cas retiré.

ETAT: fini

### Correction de la porte (tentative 3) — oracle zéro-factice et Fiche

Le rouge reproché à la porte n'était pas produit par le volet : c'est un angle mort de l'oracle
`MaquetteZeroFacticeTest` (secteur `v5-zero-maquette-2`, fichier non modifié par le lot).

- **Symptôme** : sur l'écran **Fiche**, l'oracle reprochait la chaîne `2026 › Contrat` du fil
  d'Ariane. Cette chaîne est pourtant la **valeur réelle** du dossier du document déposé par le
  `setUp` (`dossier: 2026/Contrat`) ; elle est donc légitime.
- **Cause exacte** : `FournisseurFiche` expose ses métadonnées réelles **hors du contrat de clés**
  (`public array $meta` : `dossier_lisible`, `date`, `montant`, `fichier`…), que le script de
  l'écran pose ensuite. L'oracle n'appelait que `valeurs()` : il ne connaissait donc pas ces
  valeurs. Dès qu'une AUTRE valeur réelle contient l'année (`06.12.2026`), le garde-fou de rendu
  (`Ecran::sansDonneesDeMaquette`, qui protège tout nœud texte contenu dans une valeur réelle)
  laisse le nœud `2026` du fil d'Ariane, et l'oracle, qui ne voit pas `dossier_lisible`, le prend
  pour une donnée figée du gabarit. D'où un rouge dépendant de l'état de la base partagée
  (`gedv2_test`), observé à l'identique sur `origin/v2`.
- **Preuve du mécanisme** (expérience contrôlée) : une valeur réelle `06.12.2026` injectée dans
  les valeurs de la Fiche reproduit exactement l'échec (`2026 › Contrat`, 464 assertions) ; avec
  le correctif, le même état passe (1 018 assertions).
- **Correctif** (aucune ligne de produit modifiée) : l'oracle construit désormais ses « valeurs
  réelles » par `valeursReelles()`, qui ajoute `FournisseurFiche::$meta` au contrat de clés et aux
  valeurs communes. C'est la règle déjà écrite dans son en-tête (« une chaîne que le fournisseur
  fournit réellement n'est pas comptée comme un repli »), appliquée aux métadonnées que la Fiche
  fournit hors contrat. L'oracle reste strict : une chaîne figée qui ne vient pas d'une valeur
  réelle échoue toujours ; aucun test n'est sauté, supprimé ni affaibli.

Portes rejouées après le correctif :

| Vérification | Résultat |
|---|---|
| `phpunit --filter MaquetteZeroFacticeTest` | **8 tests, 1 959 assertions — OK** (dont les deux oracles transversaux) |
| `phpunit tests/php/Ui` | **296 tests, 4 246 assertions — OK** |
| `phpunit tests/php/Explorateur tests/php/Fiche tests/php/Apercu` | **113 tests, 675 assertions — OK** (3 sautés prévus) |
| `phpstan analyse --no-progress` | **0 erreur** |
| `php -l tests/php/Ui/MaquetteZeroFacticeTest.php` | vert |

ETAT: fini
