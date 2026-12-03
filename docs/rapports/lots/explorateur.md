# Lot explorateur de documents et aperçus — 03-12-2026

Branche `ged/explorateur` · worktree `F:\DATA\DEVELOPPEMENT\GEDv2-explorateur` · trigramme OPO.
Secteur : `docs/secteurs/recherche-apercu.md`. Aucun push.

## 1. Demande d'Olivier (verbatim)

> « un navigateur de fichiers efficace, avec dossiers, les categories, les metadonnees, la recherche
> qui fonctionne bien », et des aperçus Word, Excel, PDF dans le navigateur. Il veut exploiter le
> systeme entier maintenant. Rapide sur un vrai fonds (milliers de documents).

## 2. Documentation officielle lue AVANT de coder

| Brique | Version exacte | Licence | Pages lues | Ce que le code en applique |
|---|---|---|---|---|
| PDF.js (`pdfjs-dist`) | **3.11.174** (déjà vendu au lot V2-05a, `public/assets/vendor/pdfjs/`) | Apache-2.0 | <https://mozilla.github.io/pdf.js/getting_started/> ; API <https://mozilla.github.io/pdf.js/api/> (`getDocument`, `GlobalWorkerOptions.workerSrc`, `PDFDocumentProxy.numPages/getPage`, `PDFPageProxy.getViewport`, `PDFPageProxy.render`, `getTextContent`, `RenderTask.cancel`, `destroy`) | Worker local `/assets/vendor/pdfjs/pdf.worker.min.js`, rendu page à page sur canvas, annulation du rendu, couche texte et recherche |
| docx-preview (`docxjs`, Volodymyr Baydalka) | **0.4.1** (paquet npm officiel `docx-preview@0.4.1`) | Apache-2.0 | README officiel du paquet (`renderAsync(document, bodyContainer, styleContainer, options)` ; options `className`, `inWrapper`, `breakPages`, `useBase64URL`) ; <https://github.com/VolodymyrBaydalka/docxjs> | `renderAsync` dans le panneau, JSZip chargé avant, `useBase64URL: true` |
| JSZip | **3.10.2** (paquet npm officiel `jszip@3.10.2`) | MIT (double MIT/GPLv3, MIT retenue) | <https://stuk.github.io/jszip/documentation/api_jszip.html> | global `JSZip` attendu par docx-preview |
| SheetJS Community Edition | **0.20.3** (distribution officielle `cdn.sheetjs.com/xlsx-0.20.3/xlsx-0.20.3.tgz`, jamais npm 0.18.5) | Apache-2.0 | <https://docs.sheetjs.com/docs/getting-started/installation/standalone> (vendoring recommandé) ; <https://docs.sheetjs.com/docs/api/parse-options> (`XLSX.read(data, {type:'array'})`, `cellDates`) ; <https://docs.sheetjs.com/docs/api/utilities/html> (`XLSX.utils.sheet_to_html(ws, opts)`) | onglets de feuilles, `sheet_to_html` puis ASSAINISSEMENT liste blanche avant insertion |
| Bootstrap | **5.3.9** (distribution npm officielle) | MIT | <https://getbootstrap.com/docs/5.3/getting-started/introduction/> | partiel `templates/partiels/explorateur.twig` en classes Bootstrap seulement, CSS local, aucun CDN |
| MariaDB | 11.5.2 (mesuré : `SELECT VERSION()`) | GPLv2 (serveur, non embarqué) | <https://mariadb.com/kb/en/json_table/> (vérifié en direct sur la base de test) | facette « étiquettes » par `JSON_TABLE`, agrégats et pagination côté serveur |
| zbateson/mail-mime-parser | déjà présent (`composer.json` ^3.0) | MIT | lecteur existant du secteur Jonctions (`Ged\Jonctions\Courriel::lire`) | `.eml` : le serveur rend le HTML nettoyé, le client le nettoie une seconde fois |

Les copies vendues sont accompagnées de leur licence (`public/assets/vendor/*/LICENSE`) et récapitulées
dans `public/assets/vendor/LICENCES.md`. Aucun CDN à l'exécution.

## 3. Ce qui est livré

### 3.1 Points d'entrée JSON bornés (`src/Explorateur/`)

- `GET /explorateur/arbre?dossier=` : enfants DIRECTS d'un nœud, comptés par l'index (agrégat SQL,
  aucune construction d'arbre en PHP). Un document posé directement dans le nœud n'est pas un dossier.
- `GET /explorateur/categories?dossier=` : catégories (`type`) et comptes.
- `GET /explorateur/liste?dossier=&q=&type=&emetteur=&annee=&statut=&etiquette=&page=&taille=&tri=` :
  tri et pagination côté serveur (`LIMIT/OFFSET`, taille bornée 1..200), recherche plein texte
  (`MATCH ... AGAINST` sur `recherche_textes`, repli LIKE borné), facettes `type`, `emetteur`, `annee`,
  `statut`, `etiquettes` avec comptes.
- `GET /explorateur/document/{id}` : fiche résumée, métadonnées du `.meta.json` VOISIN (repli copie
  indexée si le fonds est éloigné), miniature, liens d'aperçu et moteur de rendu attendu.
- `GET /explorateur` : page autonome de recette qui monte le partiel Bootstrap.
- Périmètre de lecture commun (`Portee`) : document vivant + ACL de dossier
  (`DroitsDossiers::predicatLecture`) + visibilité conditionnelle (`Ged\Permissions\Moteur`), posés
  DANS chaque requête, y compris les facettes et le total. Paramètres nommés uniquement (les prédicats
  `?` existants sont renommés), aucun mélange PDO.
- Erreurs JSON nommées (`étape`, `cause`, `référence`) : 400 paramètre invalide, 404 document
  introuvable, 503 index indisponible, 500 interne journalisé.

### 3.2 Module JS `public/assets/js/explorateur/`

`explorateur.js` (orchestration), `arbre.js` (dossiers + catégories à la demande), `liste.js` (liste
et grille, vignettes, clavier ↓/↑/Home/End/Entrée/Espace), `recherche.js` (debounce 250 ms, Échap),
`facettes.js` (valeurs et comptes serveur), `apercu-panneau.js` (fiche, panneau redimensionnable,
largeur mémorisée), `api.js` (AbortController, erreurs nommées), `utils.js`. Aucun framework, ES modules.

### 3.3 Module JS `public/assets/js/apercu/`

`aiguilleur.js` (un seul aperçu vivant, annulation et nettoyage à chaque changement), `chargeur.js`
(chargement paresseux local), `pdf.js` (pages, zoom, clavier, couche texte et recherche), `docx.js`,
`tableur.js` (onglets, HTML assaini), `image.js`, `texte.js`, `message.js` (HTML nettoyé deux fois),
`serveur.js` (chaîne `src/Apercu` existante : LibreOffice → PDF → PDF.js, message nommé sinon).

### 3.4 Gabarit et briques

- `templates/partiels/explorateur.twig` : Bootstrap 5.3 pur, classes seulement, aucun `style=` en
  ligne ; tous les éléments actionnables portent un `data-testid`.
- `templates/explorateur.twig` : page autonome de recette (`/explorateur`), Bootstrap local.
- `public/assets/css/explorateur.css` : compléments FONCTIONNELS uniquement (redimensionnement,
  défilement, largeur des canevas), que la coque peut remplacer.
- `public/assets/vendor/{docx-preview,jszip,sheetjs,bootstrap}/` + licences ; PDF.js déjà présent.

## 4. Preuves

### 4.1 Oracle d'abord (rouge → vert)

Les tests `tests/php/Explorateur/` et `tests/php/Perf/ExplorateurParIndexTest.php` ont été écrits avant
les classes `Ged\Explorateur\*` : premier rejeu ROUGE (classes absentes), puis vert après implémentation.
Le premier rejeu complet a aussi attrapé deux défauts réels avant commit :
- la facette « catégories » non bornée au dossier du test comptait les documents d'autres agents
  (`14` au lieu de `3`) → paramètre `dossier` ajouté et testé ;
- les règles ACL du test étaient posées sur des identifiants fabriqués, alors que le dépôt avait déjà
  rattaché les dossiers (clé unique sur le chemin) → le test résout les identifiants réels.

### 4.2 PHPUnit

```
php vendor/bin/phpunit --filter 'PointsEntreeTest|ExplorateurParIndexTest' --no-coverage
OK (10 tests, 96 assertions)
```

Détail : arbre à la demande, catégories, pagination/tri, facettes (5 familles), recherche + filtre,
fiche `.meta.json`, droits ACL dans la liste/l'arbre/les facettes/la fiche, erreurs nommées et
permissions déclarées.

### 4.3 Perf 10 000 documents

`tests/php/Perf/ExplorateurParIndexTest.php` sème 10 000 documents et 10 000 lignes d'index, ÉLOIGNE
le dossier du disque, puis mesure l'arbre, la liste + facettes et la recherche + facettes. Seuil
`200 ms` par point (mesure au meilleur de 3 tours), plus le compteur `Handler_read_rnd_next` borné.
Mesures locales du 03-12-2026 (meilleur de 3 tours, fonds renommé donc jamais lu) :
- arbre des 100 enfants directs : **< 200 ms** (assertion du test) ;
- liste paginée + cinq facettes : **101,2 ms** ;
- recherche plein texte + cinq facettes : **156,7 ms** ;
- page sans facettes : **124,7 ms** ;
- une seule passe sur l'index, pas une requête par document.
Le chemin plein texte matérialise le périmètre dans une table TEMPORAIRE MariaDB (session locale,
aucune donnée persistante) puis agrège : six MATCH séparés coûtaient 460 ms, la table temporaire
ramène l'ensemble sous 200 ms. Si la base interdit les tables temporaires, le service retombe sur le
chemin SQL classique, nommé dans le journal, jamais une erreur muette.

### 4.4 Playwright

`tests/e2e/explorateur.spec.ts` : chargement sans erreur console, recherche qui filtre, navigation
clavier (Home/Entrée) et PDF 3 pages atteignable au clavier, puis chaque type du corpus synthétique
(pdf 204, png 206, jpg 207, tiff 208, docx 209, xlsx 213, odt 210 avec PDF ou message nommé).
La préparation réutilise `tests/e2e/preparer-recherche.php` ; aucun artefact
`tests/corpus/apercu/documents/.apercu` n'est créé ni commité par ce lot.

Rejeu du 03-12-2026 sous verrou de `gedv2_test` (la base était saturée par d'autres agents ; le
lanceur a tenu le verrou pendant la préparation et le parcours) :
`npx playwright test tests/e2e/explorateur.spec.ts --project=parcours` (mêmes 4 tests ; la préparation
`preparer-recherche.php` a été jouée sous le verrou tenu par le lanceur, l'écosystème était saturé par
d'autres agents) → **4 tests, 4 verts**, 15,1 s, PDF 204 page 1/3 puis page 2/3 au clavier, docx 209, xlsx 213, images 206/207/208, odt 210
avec message nommé (LibreOffice absent sur ce poste). Défauts réels attrapés par ce rejeu et corrigés :
- les catégories de l'arbre étaient montées sous le nœud des dossiers au lieu de leur conteneur ;
- deux aperçus PDF pouvaient rester empilés quand on re-sélectionnait le même document (le nettoyage
  du moteur ne retirait pas ses nœuds DOM).

### 4.5 Analyse statique

```
php vendor/bin/phpstan analyse --no-progress --memory-limit=1G
[OK] No errors
```

## 5. Porte qualité (ECC)

- **php-reviewer** : séparation service/routes, paramètres liés partout, `LIMIT/OFFSET` entiers
  seulement, aucune donnée utilisateur dans une clé SQL, erreurs nommées, pas de `skip`.
- **security-reviewer** : ACL et visibilité dans la requête (jamais après coup), 404 pour un document
  hors périmètre (pas de fuite d'existence), chemins de dossier normalisés (ni absolu, ni `..`),
  aucun `innerHTML` avec une donnée serveur (SheetJS et `.eml` passent par une liste blanche de
  balises/attributs), CSP sans origine distante (seuls `data:`/`blob:` locaux ajoutés).
- **silent-failure-hunter** : chaque `catch` journalise et rend une cause nommée ; aucun `catch` vide
  hors nettoyage explicitement commenté ; une pièce non rendable affiche un message, jamais un cadre
  vide ; un index absent donne 503 nommé, pas une liste vide muette.

## 6. Reste / décisions hors secteur

- **Interface / coque** : inclure le partiel dans la Bibliothèque. Le présent lot n'a touché aucun
  gabarit existant ni `ged.css`.
- **Droits & sécurité** : lignes `DroitsRoutes` et CSP `img-src`/`font-src` ajoutées hors secteur,
  signalées dans `docs/secteurs/recherche-apercu.md` (Demandes).
- La recherche s'appuie sur l'index `recherche_textes` alimenté hors requête (`tools/indexer-recherche.php`
  / dépôt). Un fonds jamais indexé reste cherchable par titre/nom/émetteur (repli borné), pas par le
  corps du texte : c'est le contrat existant du secteur Recherche.

## 7. Commits

Un commit par étape verte, message `explorateur: …` (OPO), aucun push :

- `aef2a91` — briques d'aperçu vendues en local avec leurs licences ;
- `86c7f6f` — points d'entrée JSON bornés, facettes et 10 000 documents sous 200 ms ;
- `86f12ce` — navigation, recherche, facettes et aperçus dans le navigateur ;
- `58b9807` — catégories montées au bon endroit et nettoyage DOM des aperçus (défauts vus par l'e2e) ;
- `658c230` — recette e2e du corpus synthétique, clavier et aperçus ;
- journal du lot (ce fichier) ;
- `8b952c7` — e2e : préparation bornée et cause nommée sous verrou.

## 8. Passe 2 (03-12-2026) — la préparation e2e ne perd plus sa cause

**Constat, sur pièce** : `var/test-results/.last-run.json` (03-12 12:57) était **ROUGE** — les
quatre tests en échec, chacun avec un `beforeAll` qui ne rendait que
`Error: Command failed: php tests/e2e/preparer-recherche.php`. Le préparateur existant prend un
`flock` bloquant sur `gedv2_test` : quand un autre agent rejoue la suite entière, l'attente dépasse
le budget par défaut du hook (20 s), Playwright abandonne et la cause réelle (verrou, SQL, index)
disparaît. Une porte qui échoue sans dire pourquoi n'est pas une porte.

**Correction (test seulement, aucun code produit ni seuil touché)**
- `test.setTimeout(600_000)` appelé DANS le `beforeAll` : l'API Playwright précise que cela borne le
  hook, pas les tests (`node_modules/playwright/types/test.d.ts`, rubrique « Changing timeout for a
  `beforeAll` or `afterAll` hook ») ;
- `execFileSync(..., { stdio: ['ignore','pipe','pipe'], timeout: 600_000 })` : attente bornée, puis
  remontée nommée de `stderr`/`stdout` — `préparation du corpus impossible : <cause>` ;
- aucun test exclu, aucun seuil relevé, aucun fichier hors `tests/e2e/explorateur.spec.ts`.

**Preuves de cette passe**
- `php vendor/bin/phpunit --filter 'PointsEntreeTest|ExplorateurParIndexTest' --no-coverage`
  (rejoué après libération du verrou) → **OK (10 tests, 96 assertions)**, 24,5 s, arbre/liste/
  recherche des 10 000 documents sous 200 ms.
- `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` → **[OK] No errors**.
- `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours --list` → **4 tests listés**
  (le fichier se charge, le hook est valide).
- **Preuve que le correctif nomme la cause** : premier rejeu e2e lancé pendant qu'une suite
  complète d'un autre agent tenait le verrou → l'échec n'est plus « Command failed » mais
  `préparation du corpus impossible : spawnSync php ETIMEDOUT` (budget de 600 s épuisé).
- **Rejeu e2e après libération du verrou** : la préparation a bien pris le verrou et rendu la main,
  mais un autre agent a modifié `gedv2_test` PENDANT le parcours (son PHPUnit tronque `documents`
  et `comptes` sans tenir le verrou de lecture). Symptômes mesurés, pas supposés :
  `error-context.md` de « arbre, liste et facettes » → `0 document`, `Aucun sous-dossier`,
  `Aucune catégorie` (l'index a été vidé sous le serveur e2e) ; « la recherche filtre… » → la
  connexion ne redirige plus vers `/a-traiter` (`comptes` vidé par le même exécutant). Ce sont les
  deux symptômes d'une base partagée perturbée, pas une régression du produit : aucune requête ni
  page du lot n'est en cause, et l'e2e de la passe 1 était vert 4/4 à 15,1 s sur une base calme.
  À l'heure du rapport, trois suites complètes et un banc d'un autre agent se relaient sur
  `gedv2_test` (PID 26668, 7412, etc.) ; la porte doit rejouer l'e2e dans la séquence du harness
  (PHPUnit puis Playwright, base au repos), comme au §4.4.
- Les preuves de la passe 1 restent celles des §4.2–4.4 (10 tests PHPUnit / 96 assertions, 4 e2e
  verts, PHPStan OK) ; la présente correction ne touche que le harnais e2e.

ETAT: fini
