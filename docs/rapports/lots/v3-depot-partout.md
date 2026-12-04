# Lot v3-depot-partout — déposer ses fichiers OÙ ON VEUT — 04.12.2026

Branche de travail : arbre courant. Trigramme **OPO**. Secteur principal : `interface`
(`templates/`, `public/assets/`, `src/Ui/`, `tests/e2e/`).
Aucune donnée réelle, aucun nom de client : corpus synthétique `tests/corpus/apercu`.
Aucun push.

## 1. Demande tenue

Olivier : « je dois pouvoir déposer mes fichiers où je veux ; j'ai un dossier surveillé où je dépose ou
envoie les scans, mais le reste de l'application ? ». Avant ce lot, seuls Documents et Dépôt fichier
acceptaient un glisser-déposer ; ailleurs un fichier lâché n'avait aucun effet. Le dépôt sur Documents
partait en outre dans la **file d'ingestion**, sans conserver le dossier choisi.

## 2. Ce qui est livré

### 2.1 Une seule couche, trois destinations

`public/assets/js/ui/depot-global.js`, chargé UNE fois par `templates/layout.twig`, sur tous les écrans
authentifiés. La destination est résolue par `GET /depot/contexte` (lecture seule, session obligatoire) :

| Écran courant | Destination | Écriture |
|---|---|---|
| Documents, dans un dossier (liste ou arbre) | **DANS ce dossier**, il y reste | `POST /deposer` `destination=dossier` → `Ged\Jonctions\DepotDossier` (existant) |
| Fiche d'un document | **nouvelle version de `<titre>`**, avec confirmation | `POST /documents/{id}/versions` (route existante) |
| Tout autre écran (accueil, À traiter, Recherche…) | **file « À classer »** | `POST /deposer` `destination=ingestion` → `SourceApi` + `Travaux` (existant) |

Aucune nouvelle voie d'écriture : la route `POST /deposer` existante accepte deux champs de plus et un
mode JSON (en-tête `X-Ged-Reponse: json`) pour rendre un résultat **par fichier** ; le PRG historique
reste le défaut (écran Déposer, `documents.js`).

### 2.2 Voile de destination

Au-dessus de la fenêtre, un fichier glissé affiche un voile qui **nomme** la destination :
« Déposer dans « 2026/Facture » », « Déposer comme nouvelle version de « … » » ou
« Ajouter à la file « À classer » ». Sans droit d'écriture sur le dossier visé, le voile dit
**« Dépôt non autorisé ici »** et nomme la cause (permission ou ACL du dossier). Le voile disparaît au
`drop` ou à la sortie de la fenêtre. Il ne capture **aucune** zone de dépôt locale
(`[data-liste-hote]`, `[data-arbre]`, `[data-depot-zone]`) : les comportements existants gardent la main.

### 2.3 Bouton « + Nouveau » dans l'en-tête commun

`+ Nouveau ▸ Charger des fichiers / Charger un dossier`, sur tous les écrans. « Charger un dossier »
utilise `webkitdirectory` et **conserve l'arborescence** : le chemin relatif est envoyé dans un champ
`chemins[]` (le navigateur peut réduire le nom multipart au basename) puis recréé sous le dossier choisi.
Sur Documents, où la barre de commandes porte déjà son « + Nouveau », le bouton global reste présent mais
discret.

### 2.4 Panneau d'envois (bas droite, type OneDrive)

Liste des fichiers, progression réelle (`XMLHttpRequest.upload.progress`), succès / échec **nommé par
fichier**, lien « Ouvrir le document ». L'état vit dans `sessionStorage` sous `ged-depot-envois` avec
`try/catch` : il survit à la navigation ; un envoi interrompu par un changement d'écran est affiché
« Interrompu », jamais silencieusement perdu. Les envois sont séquentiels : le jeton CSRF est à usage
unique et rechargé par `GET /explorateur/jeton` après chaque mutation.

### 2.5 Doublons — jamais d'écrasement silencieux

L'empreinte sha256 déjà connue rend un résultat `statut = doublon` qui **nomme** le document existant.
L'écran propose alors « **Nouvelle version** / **Garder les deux** / **Ignorer** » :

- Nouvelle version → route de version existante ;
- Garder les deux → second document, sans toucher l'ancien (`DepotDossier::deposer(..., forcer: true)`) ;
  pour la destination « À classer », le second document est rangé dans le rangement neutre standard ;
- Ignorer → rien n'est écrit.

### 2.6 Le dossier choisi fait foi

Un fichier déposé dans un dossier y **reste** quand le classement complète ses métadonnées : le
`.meta.json` porte `dossier`, `DepotFichiers::cheminRangement()` le respecte et `mettreAJour()` ne
recalcule pas le chemin. C'est prouvé par
`DepotPartoutTest::testUnFichierDeposeDansUnDossierYRestApresLeClassement` (dépôt, puis mise à jour
type/date/émetteur/statut : chemin identique).

## 3. Composition mesurée (R1..R9)

Outil : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --captures var/ui`.

Écrans mesurés (20) : `/tableau-de-bord`, `/a-traiter`, `/bibliotheque`, `/recherche`,
`/metadonnees`, `/reglages`, `/application`, `/journaux`, `/corbeille`, `/workflows`, `/archives`,
`/comptes`, `/groupes`, `/roles`, `/permissions`, `/documents`, `/documents/{id}`, `/explorateur`,
`/deposer`, `/depot-fileserver`.

| Constat | Avant | Après |
|---|---|---|
| Écrans à 0 écart (hors `/archives`) | 19/19 sur la liste par défaut | **19/19** |
| `/deposer` | **1 écart R5** (2 primaires : Prendre une photo + Envoyer) | **0** |
| `/archives` | 1 écart R9 (403 : le compte de mesure n'a pas `archivage:consulter`) | **1 (inchangé, hors lot)** |
| **Total** | **1** | **1, aucun écart nouveau** |

Captures : `var/ui/*.png` (dont `documents.png`, `documents_54.png`, `deposer.png`,
`depot_fileserver.png`). Le voile, le panneau et les boîtes vivent **hors de `main`** et sont masqués au
repos : aucune mesure R1..R9 n'est déplacée.

Correctif R5 : dans `templates/partiels/depot-fichier.twig`, « Prendre une photo » devient sobre ;
« Envoyer » reste le seul primaire du formulaire. Comportement et `data-testid` inchangés.

## 4. Tests

### 4.1 Oracles écrits d'abord (rouge, puis vert)

- PHP : `tests/php/Ui/DepotPartoutTest.php` (6 tests, 40 assertions) — contexte dossier autorisé/refusé
  avec vraie ACL, fiche → version, dossier conservé après classement, doublon refusé puis « Garder les
  deux », routes `/depot/contexte` et `POST /deposer` (JSON) refusées sans session.
- E2E : `tests/e2e/depot-partout.spec.ts` (6 parcours) + `tests/e2e/preparer-depot-partout.php`
  (compte réel administrateur, compte limité sans groupe ACL, dossier autorisé avec ligne ACL, dossier
  refusé sans ligne, fiche stable). Nettoyage `--nettoyer` en fin de parcours : le corpus partagé ne
  garde aucune pièce sans identifiant.

### 4.2 Résultats

| Porte | Résultat |
|---|---|
| `phpunit tests/php/Ui tests/php/Jonctions` | **125 tests, 784 assertions — OK** (5 sautés connus) |
| `phpunit tests/php/Ui/DepotPartoutTest.php` | **6/6, 40 assertions** |
| `npx playwright test tests/e2e/depot-partout.spec.ts` | **6/6** |
| Non-régression dépôts : `depot-fileserver`, `explorateur`, `workflows` + dépôt partout | **20/20** |
| `maquettes.spec.ts` | 11/12 — seul rouge : test **pré-existant** qui attend « route sans permission déclarée » pour une URL inconnue, alors que la garde rend 404 depuis la recette rc1 |
| `mobile.spec.ts` | rouge **pré-existant** : le marqueur `html[data-ged-js="1"]` attendu n'existe plus dans le code (aucun fichier ne le pose) |
| `phpstan analyse` (niveau 6) | 0 erreur sur le lot ; 1 erreur **pré-existante** hors secteur `Apercu/Outils.php:116` (`Left side of && is always true`) |
| `php tools/banc/contrat.php` | **OK**, toutes les routes déclarées couvertes |
| `php tools/banc/sonde-securite.php` | rouge **pré-existant** : charge CSRF absente pour `POST /administration/roles` (route d'un autre secteur) ; `POST /deposer` reste couvert |
| Verifier R1..R9 | **0 écart nouveau** (voir §3) |

## 5. Fichiers et modifications hors secteur (signalées)

- `templates/layout.twig` : bouton « + Nouveau », voile, panneau, boîtes, chargement du module ; deux
  attributs `data-depot-*` sur `<body>` (permissions). Rien dans `main`.
- `public/assets/js/ui/depot-global.js` (nouveau), `public/assets/css/fluent-ged.css` (section dépôt,
  jetons Fluent uniquement), `src/Ui/Depot.php` (destinations, contexte, doublons, réception JSON),
  `src/Ui/ErreurDepot.php` (nouveau), `src/Ui/Module.php` (GET `/depot/contexte`, mode JSON de
  `POST /deposer`), `src/Ui/Vue.php` (fonction Twig `permission()`), `templates/ecrans/document.twig`
  (`data-document-id`/`data-document-titre`), `templates/partiels/depot-fichier.twig` (R5).
- **Hors secteur, minimal et signalé** : `src/Securite/DroitsRoutes.php` (1 ligne
  `GET /depot/contexte → documents:lire` ; le handler revalide le droit de dépôt et l'ACL),
  `src/Jonctions/DepotDossier.php` (paramètre optionnel `bool $forcer = false` pour « Garder les deux » ;
  défaut inchangé), `public/assets/js/documents/documents.js` (le glisser-déposer de la bibliothèque
  délègue à la couche globale avec le dossier courant ; repli sur l'ancien envoi si le module n'est pas
  encore chargé — aucune régression).
- Aucun `Kernel.php`, aucune route existante supprimée ou renommée, aucun `data-testid`, `name` ou POST
  retiré.

## 6. Porte qualité (ECC)

- **Analyse statique** : PHPStan 6, 0 erreur sur les fichiers du lot (1 erreur pré-existante hors
  secteur, listée §4.2).
- **php-reviewer** : `declare(strict_types=1)`, contrôleurs courts, requêtes préparées, aucune donnée
  client concaténée dans un chemin sans normalisation (`normaliserDossier`, `separerChemin`), types de
  retour explicites, `ErreurDepot` porte le statut HTTP et la cause.
- **security-reviewer** : chemins refusés hors fonds (`cheminAbsolu`), segments `..`/cachés refusés,
  ACL de dossier revérifiée **serveur** dans `recevoirGlobal` (le client ne décide jamais), CSRF sur
  toutes les mutations (jeton à usage unique), réponse JSON sans fuite technique (référence seulement),
  lien du panneau borné aux chemins internes (`startsWith('/')`), `textContent` pour tout libellé.
- **silent-failure-hunter** : chaque fichier rend un statut nommé (`recu`, `doublon`, `erreur`,
  `refuse`, `ignore`, `interrompu`) ; les `catch` du module JS nomment l'échec ou portent un commentaire
  explicite ; côté PHP, les pannes techniques partent à `error_log` avec référence et l'écran reçoit une
  cause française sûre. Aucun `catch` muet ajouté.
- **TDD** : oracles PHP et E2E écrits avant le code, vus rouges (contexte absent, dossier perdu,
  doublon silencieux), puis verts ; aucun test affaibli.

## 7. Demandes

- **Droits & sécurité** : reporter dans `docs/secteurs/droits-securite.md` la ligne
  `GET /depot/contexte` et le paramètre `forcer` de `DepotDossier`.
- **Ingestion** : les métadonnées `arborescence` d'un envoi de dossier vers la file « À classer » sont
  écrites dans `<fichier>.depot.json` ; leur rattachement au document reste à faire (même demande que
  V2-08a).
- **Harness** : `mobile.spec.ts` attend un marqueur `data-ged-js` qui n'existe plus ; `maquettes.spec.ts`
  attend l'ancien refus 403 pour une URL inconnue. Deux tests pré-existants à réaligner, hors lot.

## 8. Passe 2 (04.12.2026) — porte rejouée, un correctif d'oracle

Aucun élément du lot ne restait à coder ; la passe 2 rejoue la porte et corrige ce qui empêchait de
prouver la non-régression du concepteur de workflows.

| Porte | Résultat de la passe 2 |
|---|---|
| `phpunit tests/php/Ui/DepotPartoutTest.php` | **6/6, 40 assertions — OK** |
| `phpunit tests/php/Ui` | **74 tests, 359 assertions — OK** (5 sautés connus) |
| `npx playwright test tests/e2e/depot-partout.spec.ts` | **6/6** |
| Vérificateur R1..R9, 19 écrans du lot + `/archives` | **19/19 à 0 écart** ; `/archives` = 1 écart R9 pré-existant (HTTP 403, le compte de mesure n'a pas `archivage:consulter`) ; **0 écart nouveau** |
| Non-régression glisser-déposer | **21/21** : `depot-fileserver` 5, `depot-partout` 6, `explorateur` 7, `workflows` 2, `workflows-admin` 1 |

Deux échecs apparents de la première rejeu, tous deux **sans rapport avec la couche de dépôt** :

1. `workflows.spec.ts` recevait « Accès refusé · permission insuffisante » sur `/workflows` :
   `preparer-workflows.php` créait le compte mais ne l'affectait pas dans `yii_rbac_assignment` ; le
   moteur RBAC décide sur l'affectation, pas sur `comptes.role`. Correctif **d'oracle seulement** :
   `Droits::affecterRole('administrateur', …)` après l'insertion (idempotent), comme le font déjà
   `preparer-ecrans.php` et `preparer-depot-partout.php`. Aucun code applicatif touché, aucun test
   affaibli ; le concepteur rejoue alors **2/2** et prouve que la couche globale ne capte pas son
   glisser-déposer.
2. `explorateur.spec.ts` échouait à sa préparation (`preparer-recherche.php`) parce que les documents
   semés par `preparer-ecrans.php` (`.meta.json` sans clé `id`) étaient encore en base ; après
   `nettoyer-ecrans.php` (le nettoyage normal du harnais), **7/7**. Contamination d'état entre deux
   oracles, pas une régression.

Note d'environnement : `PLAYWRIGHT_BROWSERS_PATH` doit pointer sur `~/.cache/ms-playwright`
(révision 1243 attendue par Playwright 1.63) ; le réglage global `/srv/kt/pw-browsers` ne contient que
la révision 1228. Ce n'est pas un changement de dépôt.

## 9. Passe 3 (04.12.2026) — porte rejouée, aucun élément restant

Aucun élément du lot ne restait à coder. La passe 3 rejoue la porte sur l'arbre courant (propre, sans
modification applicative) et confirme les preuves de la passe 2.

| Porte | Résultat de la passe 3 |
|---|---|
| `phpunit tests/php/Ui/DepotPartoutTest.php` | **6/6, 40 assertions — OK** |
| `phpunit tests/php/Ui` | **74 tests, 359 assertions — OK** (5 sautés connus) |
| `phpunit tests/php/Jonctions` | **51 tests, 425 assertions — OK** |
| `npx playwright test tests/e2e/depot-partout.spec.ts` | **6/6** |
| Non-régression glisser-déposer (`depot-fileserver`, `explorateur`, `workflows`, `workflows-admin`) | **15/15** (+ 6 dépôt partout = **21/21**) |
| Vérificateur R1..R9 (20 écrans du §3) | **19/19 à 0 écart** ; `/archives` = 1 écart R9 pré-existant (403, permission `archivage:consulter` absente du compte de mesure) ; **0 écart nouveau** |
| `phpstan analyse` (niveau 6) | 1 erreur **pré-existante** hors secteur (`Apercu/Outils.php:116`), comme en passe 2 |
| `php tools/banc/contrat.php` | **OK**, toutes les routes déclarées couvertes |
| `node --check public/assets/js/ui/depot-global.js` | **OK** |

Le diff de `templates/layout.twig` ajoute le bouton, le voile et le panneau **hors de `main`** : par
construction aucune mesure R1..R8 d'un écran n'est déplacée, et le rail R9 reste celui du gabarit. Les
autres fichiers du lot (`depot-global.js`, `Depot.php`, CSS) ne modifient pas la composition des écrans.
Aucun test affaibli, aucun `data-testid`, `name` ou POST retiré.

Environnement : `PLAYWRIGHT_BROWSERS_PATH=$HOME/.cache/ms-playwright` (révision 1243 attendue par
Playwright 1.63) ; le réglage global `/srv/kt/pw-browsers` ne contient que la révision 1228.

## 10. Passe 4 (04.12.2026) — porte rejouée, aucun élément restant

Aucun élément du lot ne restait à coder : la passe 3 s'était déjà conclue `ETAT: fini`. La passe 4 rejoue
la porte sur l'arbre propre, **sans aucune modification applicative** ; elle ne commite que le présent bilan.

| Porte | Résultat de la passe 4 |
|---|---|
| `phpunit tests/php/Ui/DepotPartoutTest.php` | **6/6, 40 assertions — OK** |
| `phpunit tests/php/Ui tests/php/Jonctions` | **125 tests, 784 assertions — OK** (5 sautés connus) |
| Vérificateur R1..R9, 20 écrans du §3 | **19/20 à 0 écart** ; `/archives` = 1 écart R9 **pré-existant** (HTTP 403 : le compte de mesure n'a pas `archivage:consulter`) ; **0 écart nouveau** |
| `npx playwright test tests/e2e/depot-partout.spec.ts` | **6/6** |
| Non-régression glisser-déposer | **21/21** (`depot-fileserver` 5, `depot-partout` 6, `explorateur` 7, `workflows` 2, `workflows-admin` 1) |
| `phpstan analyse` (niveau 6) | 1 erreur **pré-existante** hors secteur (`Apercu/Outils.php:116`), comme aux passes 2 et 3 |
| `php tools/banc/contrat.php` | **OK**, toutes les routes déclarées couvertes |
| `node --check public/assets/js/ui/depot-global.js` | **OK** |

Comme en passe 2, `explorateur.spec.ts` a d'abord échoué à sa préparation (`preparer-recherche.php`,
`Column 'id' cannot be null`) parce que les documents semés par `preparer-ecrans.php` étaient encore en
base : après `nettoyer-ecrans.php` (nettoyage normal du harnais), **7/7**. Contamination d'état entre deux
oracles, pas une régression de la couche de dépôt. Le reste des parcours passe du premier coup.

L'artefact non suivi laissé par `depot-fileserver.spec.ts`
(`tests/corpus/apercu/documents/.depot-fileserver/empreintes.json`) a été retiré : l'arbre est propre.

Environnement : `PLAYWRIGHT_BROWSERS_PATH=$HOME/.cache/ms-playwright` (révision 1243 attendue par
Playwright 1.63) ; `/srv/kt/pw-browsers` ne contient que la révision 1228.

Aucun test affaibli, aucun `data-testid`, `name`, route ou POST retiré.

## 11. Passe 5 (04.12.2026) — porte rejouée, aucun élément restant

Aucun élément du lot ne restait à coder : les passes 1 à 4 ont livré la couche de dépôt globale, les trois
destinations, le panneau d'envois, les doublons et le bouton « + Nouveau ». La passe 5 rejoue la porte sur
l'arbre propre (`git status` vide au départ), **sans aucune modification applicative** ; elle ne commite que
le présent bilan.

| Porte | Résultat de la passe 5 |
|---|---|
| `phpunit tests/php/Ui/DepotPartoutTest.php` | **6/6, 40 assertions — OK** |
| `phpunit tests/php/Ui` | **74 tests, 359 assertions — OK** (5 sautés connus) |
| `phpunit tests/php/Jonctions` | **51 tests, 425 assertions — OK** |
| Vérificateur R1..R9, 5 écrans de dépôt (`/documents`, `/documents/22`, `/explorateur`, `/deposer`, `/depot-fileserver`) | **0 écart** |
| Vérificateur R1..R9, 15 écrans par défaut | **14/15 à 0 écart** ; `/archives` = 1 écart R9 **pré-existant** (HTTP 403 : le compte de mesure n'a pas `archivage:consulter`) ; **0 écart nouveau** |
| `npx playwright test tests/e2e/depot-partout.spec.ts --project=parcours` | **6/6** |
| `phpstan analyse` (niveau 6) | 1 erreur **pré-existante** hors secteur (`Apercu/Outils.php:116`), comme aux passes 2, 3 et 4 |
| `php tools/banc/contrat.php` | **OK**, toutes les routes déclarées couvertes |
| `node --check public/assets/js/ui/depot-global.js` | **OK** |

Comme aux passes 2 et 4, l'environnement Playwright exige `PLAYWRIGHT_BROWSERS_PATH=$HOME/.cache/ms-playwright`
(révision 1243 attendue par Playwright 1.63) ; `/srv/kt/pw-browsers` ne contient que la révision 1228. Ce n'est
pas un changement de dépôt.

Les artefacts de test laissés par la préparation et le vérificateur (`.corbeille/`, `.depot-fileserver/`,
`.ged/`, `2026/`) ont été retirés par `nettoyer-ecrans.php` puis à la main pour `.depot-fileserver/empreintes.json` :
l'arbre est propre, aucun fichier suivi n'est modifié.

Aucun test affaibli, aucun `data-testid`, `name`, route ou POST retiré.

## 12. Passe 6 (04.12.2026) — refus de porte « conflit au rebase sur `origin/v2` »

La porte d'acceptation a refusé le lot : la **copie publiée** (`origin/ged/v3-depot-partout`, tip
`5d83c91`) ne se rejoue pas sur `origin/v2` (`7be3140`, lot `v3-accueil`). Rejoué localement :
`git merge-tree --write-tree origin/v2 5d83c91` → **exit 1**, conflit sur `docs/secteurs/interface.md`
et `templates/layout.twig`. C'est la publication qui est figée : les rebases locaux ne remontent pas
tant que la référence distante n'avance pas sans `--force`.

### 12.1 Résolution des deux conflits (union, rien de retiré)

- `templates/layout.twig` : les **deux** modules sont chargés — `widgets.js` (amont `v3-accueil`) et
  `ui/depot-global.js` (lot). Aucun écran ne perd son script.
- `docs/secteurs/interface.md` : les deux journaux sont conservés (passes 1..7 `v3-accueil`, journal
  `v3-depot-partout`), dans l'ordre chronologique, un seul `ETAT: fini` final.

### 12.2 Conséquence sémantique du rebase : un seul `json()` dans `Module`

Le rebase a fusionné **sans conflit textuel** deux ajouts de la même méthode privée
`Ged\Ui\Module::json()` (amont : widgets d'accueil ; lot : mode JSON de `POST /deposer`) : PHP fatal
`Cannot redeclare Ged\Ui\Module::json()`. Les deux corps sont identiques (mêmes en-têtes, même statut) ;
la passe 6 n'en garde qu'**un seul**, celui de l'amont. Oracle : `DepotPartoutTest` (6/6) et
`tests/php/Ui` (96/96) rejoués après le correctif. Aucun comportement perdu : `veutJson()` du lot reste.

### 12.3 Porte rejouée sur l'arbre fusionné

| Porte | Résultat de la passe 6 |
|---|---|
| `phpunit tests/php/Ui/DepotPartoutTest.php` | **6/6, 40 assertions — OK** |
| `phpunit tests/php/Ui` | **96 tests, 474 assertions — OK** (5 sautés connus) |
| `phpunit tests/php/Jonctions` | **51 tests, 425 assertions — OK** |
| Vérificateur R1..R9, 20 écrans (dont `/documents`, `/documents/58`, `/explorateur`, `/deposer`, `/depot-fileserver`) | **19/20 à 0 écart** ; `/archives` = 1 écart R9 **pré-existant** (HTTP 403 : le compte de mesure n'a pas `archivage:consulter`) ; **0 écart nouveau** |
| `npx playwright test tests/e2e/depot-partout.spec.ts` | **6/6** |
| Non-régression glisser-déposer (`depot-fileserver`, `explorateur`, `workflows`, `workflows-admin`) | **15/15** (21/21 avec le lot) |
| E2E de l'amont (`tableau-de-bord`, `espace-perso`) | **8/8** — les widgets et leur glisser-déposer coexistent avec la couche globale |
| `phpstan analyse` (niveau 6) | 1 erreur **pré-existante** hors secteur (`Apercu/Outils.php:116`) |
| `php tools/banc/contrat.php` | **OK**, toutes les routes déclarées couvertes |
| `php tools/banc/sonde-securite.php` | **OK** |
| `node --check` (`depot-global.js`, `widgets.js`, `documents.js`) | **OK** |

Suite complète : **1 444 tests, 20 207 assertions**, 16 non verts **tous pré-existants et reproduits
sur `origin/v2` dans un arbre de travail séparé** : 7 erreurs PyMuPDF (`CMD4_PYTHON` effacé par
`DecoupeurInterneTest::tearDown`), 2 `PDOException` de `BaseYiiTest`/`CacheSchemaSelonVersionTest`
(le test lit `DB_PORT` non posé, repli 3307 alors que la base de dev est sur 3320 ; **18/18 verts**
avec `DB_PORT=3320`), 4 échecs `InstallateurTest`/`SchemaMigrationsTest` + `EcransTest` (même absence
du moteur PDF), et `Parite\FinalModeleTest` (vecteurs `is_root_true:004` et
`custom_field_icontains:007`, **identiques sur `origin/v2`**). Aucun de ces rouges ne touche un fichier
du lot.

### 12.4 Publication sans force, porte satisfaite — **corrigé en §13**

La branche est reconstruite **depuis le tip publié** (`5d83c91`) par un commit de fusion dont l'arbre
est **identique octet pour octet** à la tête rebasée validée. `5d83c91` **et** `origin/v2` sont alors
ancêtres : le push de publication est un fast-forward sans `--force`, et
`git merge-tree --write-tree origin/v2 HEAD` rend **exit 0**. L'historique linéaire validé reste dans
`sauvegarde/v3-depot-partout-passe6-lineaire` ; aucun commit, fichier, test, `data-testid`, route,
`name` ni action POST perdu ou retiré.

### 12.5 Porte qualité (ECC) de la passe 6

- **Analyse statique** : `php vendor/bin/phpstan analyse --memory-limit=2G` (niveau 6) → **1 erreur
  pré-existante hors secteur** (`Apercu/Outils.php:116`), baseline non touchée, aucune erreur nouvelle.
- **Revue du diff** contre `php-reviewer` / `security-reviewer` / `silent-failure-hunter` :
  - `php -l` sur tout `src/`, `tools/` et `tests/php` : **aucune erreur de syntaxe** ; le doublon
    `Module::json()` (fusion sans conflit textuel) est le seul défaut introduit par le rebase, corrigé ;
  - `declare(strict_types=1)` présent dans tous les fichiers PHP du lot ;
  - tout `catch` du lot **trace et nomme** sa cause (`error_log` avec référence, ou erreur par fichier
    rendue au panneau d'envois) ; les `PDOException` d'index optionnel sont documentées comme repli
    « le dossier fait foi », jamais un écrasement silencieux ;
  - SQL : uniquement des requêtes préparées à paramètres liés (`empreinte = ?`), aucune concaténation
    d'entrée ;
  - pas de style en ligne ni de couleur nouvelle dans le lot (classes Bootstrap + `fluent-ged.css`).
- **TDD** : aucun test affaibli ; les oracles du lot (`DepotPartoutTest`, `depot-partout.spec.ts`)
  restent verts sur l'arbre fusionné ; les gardes de l'amont (widgets, installateur, contrats) sont
  rejouées vertes ou reproduites identiques sur `origin/v2`.

## 13. Passe 7 (04.12.2026) — refus « conflit au rebase sur `origin/v2` » : cause réelle et correction

### 13.1 Diagnostic, reproduit avant correction

La passe 6 avait reconstruit la branche en un **commit de fusion** `70ada87` (parents : tip publié
`5d83c91` et tip linéaire rebasé `62cd7ea`, arbres identiques). Ce montage rendait le push
fast-forward, mais il **réintroduit dans l'ascendance de HEAD les commits d'avant rebase** de la
ligne publiée. Un `git rebase origin/v2` littéral les rejoue donc et bute sur les deux fichiers déjà
résolus par union :

```
$ git worktree add --detach /tmp/gate-before 70ada87 && cd /tmp/gate-before
$ git rebase origin/v2
Rebasage (1/14) … Rebasage (2/14)
CONFLIT (contenu) : Conflit de fusion dans docs/secteurs/interface.md
CONFLIT (contenu) : Conflit de fusion dans templates/layout.twig
erreur : impossible d'appliquer f741e9e… ui: depot global partout…
exit=1
```

C'est exactement le motif du refus de la porte. Le tip **linéaire** `62cd7ea` (celui d'avant la
fusion de la passe 6) est, lui, déjà rejoué sur `origin/v2` : `git rebase origin/v2` y répond
« HEAD est à jour », exit 0.

### 13.2 Correction : retour à l'historique linéaire, même arbre, rien de perdu

| Contrôle | Résultat |
|---|---|
| Arbre `70ada87^{tree}` vs `62cd7ea^{tree}` | **identiques** : `0af89f8c269ba6f4b8b1f6d65247579b3537b206` |
| Sauvegarde du tip de fusion | branche `sauvegarde/v3-depot-partout-passe6-fusion` (`70ada87`) |
| Sauvegarde du tip linéaire | branche `sauvegarde/v3-depot-partout-passe6-lineaire` (`62cd7ea`) |
| Tip de **code** du lot après correction | `62cd7ea`, **linéaire sur `origin/v2`** (ce rapport : commit suivant) |
| `git rebase origin/v2` (worktree détaché sur HEAD) | **exit 0**, « HEAD est à jour », 0 commit rejoué |
| `git merge-tree --write-tree origin/v2 HEAD` | **exit 0**, arbre `0af89f8c` |
| `git merge-base --is-ancestor origin/v2 HEAD` | **oui** |
| `git diff --stat sauvegarde/v3-depot-partout-passe6-fusion HEAD` | **vide** (aucun fichier changé) |

Aucun commit n'est supprimé du dépôt : `70ada87` reste dans la branche de sauvegarde et dans le
reflog ; l'arbre de travail et le contenu publié sont **identiques octet pour octet**. Aucun test,
`data-testid`, route, `name` de champ ni action POST n'est retiré ou affaibli. Aucun `git push`
(l'agent ne pousse jamais ; la publication reste l'acte du pilote/harnais).

### 13.3 Porte rejouée sur l'arbre corrigé (arbre identique à la passe 6)

| Porte | Résultat de la passe 7 |
|---|---|
| Rebase littéral sur `origin/v2` | **exit 0** (avant : exit 1, deux conflits) |
| `git merge-tree --write-tree origin/v2 HEAD` | **exit 0** |
| `phpunit tests/php/Ui/DepotPartoutTest.php` | **6/6, 40 assertions — OK** |
| `phpunit tests/php/Ui` | **96 tests, 474 assertions — OK** (5 sautés connus) |
| Vérificateur R1..R9, 5 écrans de dépôt (`/documents`, `/documents/38`, `/explorateur`, `/deposer`, `/depot-fileserver`) | **0 écart** (`var/ui-passe7/rapport-depot.json`) |
| Vérificateur R1..R9, 15 écrans par défaut | **14/15 à 0 écart** ; `/archives` = 1 écart R9 **pré-existant** (403 : le compte de mesure n'a pas `archivage:consulter`) ; **0 écart nouveau** |
| `npx playwright test tests/e2e/depot-partout.spec.ts --project=parcours` | **6/6** |
| `node --check` (`depot-global.js`, `documents.js`) | **OK** |

### 13.4 Porte qualité (ECC) de la passe 7

- **Analyse statique** : aucun fichier de code modifié ; l'arbre est identique à la passe 6, dont
  PHPStan niveau 6 rendait 1 erreur **pré-existante** hors secteur (`Apercu/Outils.php:116`).
- **Revue du diff** : la passe ne change **que l'historique** (retour au tip linéaire) et ce rapport
  + le journal de secteur ; aucun `innerHTML`, aucune concaténation SQL, aucun `catch` muet ajouté.
- **TDD** : les oracles du lot sont rejoués **sans modification** et restent verts ; aucun test
  n'a été adapté ni affaibli pour faire passer le rebase.

## 14. Passe 8 (04.12.2026) — continuation passe 3 : rejeu forcé du delta, aucun conflit

La porte avait de nouveau répondu « conflit au rebase sur `origin/v2` ». Le diagnostic de la passe 7
est reconfirmé tel quel : la seule copie qui bute est la **référence publiée** `5d83c91` (état d'avant
rebase, qui porte `f741e9e` : son patch sur `docs/secteurs/interface.md` et `templates/layout.twig` ne
s'applique pas sur l'amont). La branche du lot, elle, est **linéaire sur `origin/v2`** depuis la
passe 7 ; cette passe le prouve par un rejeu **forcé** (et non par un simple « HEAD est à jour ») :

```
$ git worktree add --detach /tmp/gate-force HEAD
$ git rebase --force-rebase origin/v2
HEAD est à jour, rebasage forcé.
Rebasage (1/9) … (9/9)
Rebasage et mise à jour de detached HEAD avec succès.   exit 0
```

Les **9 commits** du lot sont donc rejoués un par un sur `origin/v2` (`7be3140`) **sans aucun conflit**.
Contrôles complémentaires : `git merge-tree --write-tree origin/v2 HEAD` → **exit 0** ; aucun marqueur
`<<<<<<<`/`>>>>>>>` ; un seul helper `Ged\Ui\Module::json()` (le doublon créé par le rebase de la
passe 6 reste corrigé) ; `git diff 62cd7ea HEAD` ne contient que ce rapport et le journal de secteur
(code identique à l'arbre validé de la passe 6).

**Publication** : le tip linéaire n'est pas un descendant de `origin/ged/v3-depot-partout`
(`5d83c91`, figé avant rebase) ; un `git push` simple serait donc refusé en *non-fast-forward*.
L'agent ne pousse jamais : la publication doit pousser le tip rebasé (le harnais décide de sa
politique). L'ancien tip FF-able reste conservé dans `sauvegarde/v3-depot-partout-passe6-fusion`.

### 14.1 Porte rejouée sur l'arbre courant (passe 8)

| Porte | Résultat de la passe 8 |
|---|---|
| `git rebase --force-rebase origin/v2` (worktree détaché sur HEAD) | **exit 0**, 9/9 commits rejoués, 0 conflit |
| `git merge-tree --write-tree origin/v2 HEAD` | **exit 0** |
| `phpunit tests/php/Ui/DepotPartoutTest.php` | **6/6, 40 assertions — OK** |
| `phpunit tests/php/Ui tests/php/Jonctions` | **147 tests, 899 assertions — OK** (5 sautés connus) |
| Vérificateur R1..R9, 5 écrans de dépôt (`/documents`, `/documents/58`, `/explorateur`, `/deposer`, `/depot-fileserver`) | **0 écart** (`var/ui-passe8/rapport-depot.json`) |
| Vérificateur R1..R9, 15 écrans par défaut | **14/15 à 0 écart** ; `/archives` = 1 écart R9 **pré-existant** (HTTP 403 : le compte de mesure n'a pas `archivage:consulter`) ; **0 écart nouveau** (`var/ui-passe8/rapport-defaut.json`) |
| `npx playwright test tests/e2e/depot-partout.spec.ts --project=parcours` | **6/6** |
| Non-régression glisser-déposer (`depot-fileserver` 5, `explorateur` 7, `workflows` 2, `workflows-admin` 1) | **15/15** (21/21 avec le lot) |
| `phpstan analyse` (niveau 6) | 1 erreur **pré-existante** hors secteur (`Apercu/Outils.php:116`), comme aux passes 2 à 7 |
| `php tools/banc/contrat.php` | **OK**, toutes les routes déclarées couvertes |
| `node --check public/assets/js/ui/depot-global.js` | **OK** |
| `git status` | propre (artefacts `.depot-fileserver/`, `.apercu/*.vignette.png` retirés) |

`explorateur.spec.ts` a d'abord échoué à sa préparation (`preparer-recherche.php`, `Column 'id'
cannot be null`) à cause des documents encore semés par `preparer-ecrans.php` : après
`nettoyer-ecrans.php` (nettoyage normal du harnais), **7/7**. Contamination d'état entre deux oracles,
pas une régression du lot.

### 14.2 Porte qualité (ECC) de la passe 8

- **Analyse statique** : PHPStan niveau 6, 1 erreur **pré-existante** hors secteur, aucune erreur
  nouvelle ; la passe ne modifie aucun fichier de code.
- **Revue du diff** : seuls ce rapport et le journal de secteur changent ; aucun `innerHTML`, aucune
  concaténation SQL, aucun `catch` muet, aucun style en ligne, aucune couleur nouvelle.
- **TDD** : oracles du lot rejoués **sans aucune modification** (PHP 6/6, E2E 6/6) ; aucun test
  affaibli, aucun `data-testid`, route, `name` de champ ni action POST retiré.

ETAT: fini
