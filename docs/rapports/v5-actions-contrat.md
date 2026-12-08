# Rapport de lot — v5-actions-contrat

**Secteur** : interface / double UI · **Branche** : `ged/v5-actions-contrat`
**Auteur** : DeepCode (correcteur), trigramme **OPO** · **Date** : 08.12.2026
**Base** : `v2` `28c0c7d1` · **Porte** : juge désigné par le secteur (à rejouer)

## 1. Mission et résultat

La mission `v5-double-ui-1` demandait quatre livrables. Le livrable 2 — un contrat d'actions
`docs/maquette/ACTIONS.json` — n'a pas été rendu : la branche a livré à la place
`docs/maquette/DOUBLE-UI.json` (24 écrans, 235 actions restées au classique). Ce lot rend le contrat
manquant, le dérive de la mesure DOM et le garde par PHPUnit.

**Résultat mesuré (08.12.2026, deux exécutions identiques)** :

| Indicateur | Valeur |
|---|---:|
| Écrans mesurés | **24** |
| Actions au contrat | **1 172** |
| `partagee` (web et mobile) | **646** |
| `web seulement` | **152** |
| `mobile seulement` | **374** |
| `absente` | **0** |
| Permissions lues dans `DroitsRoutes` | **660** |
| Permission `null` + motif | **512** (500 « portée par le gabarit », 12 « aucune garde dans la route ») |

Le contrat est **dérivé**, jamais recopié : une seule commande prépare le fonds, mesure les 24 écrans
dans deux contextes et écrit `docs/maquette/actions.mesure.json` puis `docs/maquette/ACTIONS.json`.
Deux exécutions consécutives rendent des fichiers **octet pour octet identiques** (preuve § 2.4).

## 2. Livrable 1 — le contrat `docs/maquette/ACTIONS.json`

### 2.1 Source unique et commande

```bash
node tools/ui/mesurer-actions.mjs
```

La commande est autonome :

1. `tests/e2e/preparer-double-ui.php` prépare le fonds synthétique (imports, workflows, écrans,
   conflit, circuits) ;
2. le script démarre lui-même un `php -S` de test sur `http://127.0.0.1:8871` si aucun serveur ne
   répond (`DB_NAME=gedv2_test`, `APP_ENV=test`,
   `STORAGE_ROOT=tests/corpus/apercu/documents`, compte `mesure-ecrans@gedv2.test`) ;
3. il lit le DOM des 24 écrans du Registre (`tools/ui/double-ui.mesure.mjs`) dans **deux contextes** :
   web 1600×900 (User-Agent bureau) et mobile 390×844 (User-Agent iPhone) ;
4. il écrit **`docs/maquette/actions.mesure.json`** (mesure brute versionnée, source de vérité) ;
5. il appelle `tools/ui/contrat-actions.php`, qui enrichit chaque action de sa permission lue dans
   `Ged\Securite\DroitsRoutes` et écrit **`docs/maquette/ACTIONS.json`**.

Options : `--base`, `--sortie` (mesure), `--contrat` (contrat). Aucune donnée réelle, aucun nom de
client.

### 2.2 Ce qu'est une action, et comment méthode / URL / identifiant sont établis

- **Action** : formulaire, `button`, `[role=button]`, `[role=tab]`, `input[type=submit|button]`,
  lien porteur d'un `data-testid`, élément `[data-action]`. L'en-tête, le rail et le pied communs sont
  exclus ; le volet de détails et les dialogues font partie de l'écran mesuré. La mesure est faite au
  DOM rendu, sans clic.
- **Méthode / URL** : lus dans le DOM, sans invention :
  - formulaire → sa `method` et son `action` ; `method="dialog"` (dialogue natif, aucune requête
    HTTP) est porté en `POST`, URL `null` ;
  - lien → `GET` et son `href` ;
  - bouton `data-url` → `GET` et cette URL (navigation) ;
  - bouton `submit` → la méthode et l'action du formulaire ancêtre ;
  - geste JS sans destination → `GET` pour les gestes de vue explicitement listés (zoom, rotation,
    onglets, menus, ajustement…), `POST` sinon ; l'URL est celle de l'écran sur lequel le geste
    s'exécute, et la permission reste portée par le gabarit.
- **Identifiant stable** : `slug(écran)--slug(clé)`, la clé étant celle de `cleAction`
  (`form:POST /documents/{n}/liens [lien-ajouter]`, `geste:testid:action-valider`…). Aucun compteur
  d'ordre ; un suffixe `-2` n'apparaît qu'en cas de collision de slug entre deux clés distinctes.
- **web / mobile** : `oui`/`non` mesurés. À ce commit, `Bascule::clientMobile()` rend `null` pour un
  User-Agent mobile : **le mobile mesure donc le rendu classique**. C'est la double UI réelle
  d'aujourd'hui, pas une hypothèse.
- **État** : `partagee` (deux UI), `web seulement`, `mobile seulement`, `absente` (aucune des deux).
- **Permission** : `DroitsRoutes::permissionPour(methode, chemin)`, avec `{n}` → `1`,
  `{jeton}` → `abc123` et la requête retirée. Si la route n'est pas déclarée, la permission reste
  `null` et la raison est écrite en clair. Un geste JS sans route propre n'emprunte pas la permission
  de l'écran : il est marqué `null` + « permission portee par le gabarit ».

### 2.3 Nombre d'actions par état et par écran

| Écran | total | partagée | web seulement | mobile seulement | absente |
|---|---:|---:|---:|---:|---:|
| Accueil | 63 | 30 | 16 | 17 | 0 |
| ATraiter | 54 | 29 | 10 | 15 | 0 |
| Application | 77 | 32 | 13 | 32 | 0 |
| Archives | 42 | 23 | 11 | 8 | 0 |
| BilanImport | 24 | 22 | 1 | 1 | 0 |
| Concepteur | 60 | 22 | 6 | 32 | 0 |
| Conflit | 30 | 30 | 0 | 0 | 0 |
| Corbeille | 32 | 32 | 0 | 0 | 0 |
| DepotSurveille | 44 | 25 | 5 | 14 | 0 |
| Fiche | 74 | 26 | 20 | 28 | 0 |
| Instantanes | 65 | 22 | 8 | 35 | 0 |
| Journaux | 32 | 28 | 3 | 1 | 0 |
| Main | 94 | 38 | 9 | 47 | 0 |
| MatricePermissions | 27 | 26 | 0 | 1 | 0 |
| Metadonnees | 59 | 23 | 10 | 26 | 0 |
| MonEspace | 36 | 27 | 6 | 3 | 0 |
| Partages | 31 | 30 | 0 | 1 | 0 |
| Personnes | 40 | 30 | 3 | 7 | 0 |
| Pieces | 74 | 22 | 0 | 52 | 0 |
| Recherche | 64 | 30 | 5 | 29 | 0 |
| Reglages | 43 | 22 | 12 | 9 | 0 |
| SourcesDistantes | 35 | 30 | 5 | 0 | 0 |
| Workflows | 47 | 22 | 9 | 16 | 0 |
| AppareilsRelies | 25 | 25 | 0 | 0 | 0 |
| **TOTAL** | **1 172** | **646** | **152** | **374** | **0** |

**Pourquoi 1 172 et non 235 ?** `DOUBLE-UI.json` ne liste que les **235 actions restées au
classique** (résiduelles après retrait de celles qu'un script du défaut produit déjà). `ACTIONS.json`
est le contrat complet : il fait l'**union** du DOM web par défaut et du DOM mobile classique, donc il
compte aussi les 646 actions partagées et 152 actions propres à la maquette web. Les 374 actions
« mobile seulement » ne se superposent pas aux 235 : elles incluent les actions déjà couvertes par le
JS du défaut (sous un autre repère), des variantes responsive, et l'état du rendu à l'URL par défaut
(qui n'est pas exactement `?classique=1`). Aucun de ces deux fichiers n'est une preuve de complétude :
ce sont deux mesures différentes.

### 2.4 Determinisme — deux exécutions identiques

Le script remet à zéro, **avant chaque contexte**, les registres `.ged/recents.json` et
`.ged/favoris.json` du seul compte de mesure, puis les restaure (`tools/ui/vider-espace-mesure.php`).
Sans cet état fixe, un récent posé par le contexte web change les actions du contexte mobile : sur
l'accueil, le JS réétiquette le lien « Tout voir » quand un récent existe. Les libellés, les testids
dynamiques et les URL d'écran sont normalisés (`{n}`, `{jeton}`), comme les clés.

Preuve, deux exécutions consécutives de la commande unique :

```text
$ cmp -s var/mesure-ref4.json docs/maquette/actions.mesure.json ; echo $?
0
$ cmp -s var/contrat-ref4.json docs/maquette/ACTIONS.json ; echo $?
0
```

Les deux fichiers sont **identiques octet pour octet** d'une exécution à l'autre. Les identifiants,
clés, méthodes, URL, présences et états sont stables ; les valeurs dynamiques (horodatage, compteur,
jeton) sont normalisées dans le libellé et le testid.

### 2.5 Permissions non déterminables

**500 actions** portent `permission: null` avec le motif **« permission portee par le gabarit »** : ce
sont des gestes JS (zoom, menus, onglets, dialogues, gestes de ligne) qui n'ont pas de route propre.
Leur visibilité est rendue par Twig et la route de l'écran garde le rendu ; le contrat ne prétend pas
connaître une permission de route qui n'existe pas.

**12 actions** portent `permission: null` avec le motif **« aucune garde dans la route »** : leur
destination est absente ou n'est pas une route déclarée. Le détail est ci-dessous.

| Écran | Clé | Méthode | URL |
|---|---|---|---|
| Accueil | `form:GET (action absente) [q]` | GET | `null` |
| Corbeille | `form:POST (action absente) [csrf]` | POST | `null` |
| DepotSurveille | `geste:testid:depot-source-nouvelle` | GET | `#source-reglage` |
| Main | `form:POST (action absente)` | POST | `null` |
| Main | `form:POST (action absente) [cible]` | POST | `null` |
| Main | `form:POST (action absente) [nom]` | POST | `null` |
| Partages | `form:POST # [csrf]` | POST | `#` |
| Pieces | `form:POST (action absente)` | POST | `null` |
| Pieces | `form:POST (action absente) [cible]` | POST | `null` |
| Pieces | `form:POST (action absente) [nom]` | POST | `null` |
| Recherche | `geste:testid:resultat-{n}-historique` | GET | `/documents/{n}#p-{n}` |
| Workflows | `geste:testid:detail-circuit-{n}-lien` | GET | `#detail-circuit-{n}` |

Aucune action n'est dans le cas **« non mesurable : destination hors application »** (0).

Les 660 permissions connues se répartissent ainsi : `application:administrer` 203,
`documents:lire` 177, `documents:traiter` 74, `workflows:lire` 59, `recherche:lire` 37,
`archivage:consulter` 35, `documents:deposer` 30, `documents:modifier` 19, `workflow.gerer` 12,
`document.voir` 7, `sources:consulter` 4, `documents:partager-externe` 2, `dossiers:gerer` 1.

## 3. Livrable 2 — la garde PHPUnit

**Fichier** : `tests/php/Ui/ContratActionsTest.php` (namespace `Ged\Tests\Ui`).
**Commande** :

```bash
php vendor/bin/phpunit --colors=never --do-not-cache-result tests/php/Ui/ContratActionsTest.php
```

La garde lit `docs/maquette/ACTIONS.json` et `docs/maquette/actions.mesure.json` et échoue si :

1. une action mesurée est absente du contrat ;
2. une action du contrat a un `id`, une `methode`, une `url`, une présence `web`/`mobile` ou un `etat`
   qui ne correspond plus à la mesure ;
3. une action présente dans une seule UI n'a pas l'état `web seulement` / `mobile seulement` ;
4. une action `partagee` n'est plus servie par l'une des deux UI ;
5. deux identifiants sont dupliqués ou mal formés ;
6. une permission `null` n'a pas de motif clair ;
7. une permission connue ne correspond plus au registre réellement appliqué par
   `Ged\Securite\DroitsRoutes` (recalculée à chaque exécution de la porte).

Message d'échec : action, champ, valeur attendue, valeur vue. La garde ne s'élargit jamais pour
passer : en cas d'échec, on corrige la mesure (donc le code/gabarit) ou on régénère le contrat, jamais
la règle ni la liste.

### 3.1 Preuve ROUGE, puis VERTE

**Verte avant contre-épreuve** : `OK (7 tests, 35363 assertions)`.

**Rouge 1 — retrait d'une entrée du contrat** (`accueil--form-dialog-action-absente`) :

```text
Actions mesurées absentes du contrat :
Accueil :: accueil--form-dialog-action-absente :: form:DIALOG (action absente)
FAILURES!
Tests: 7, Assertions: 35342, Failures: 1.
```

**Rouge 2 — méthode faussée** (`POST` → `GET` sur la même action) :

```text
Actions du contrat qui ne correspondent plus à la mesure :
Accueil :: accueil--form-dialog-action-absente :: methode : attendu "POST", vu "GET"
FAILURES!
Tests: 7, Assertions: 35363, Failures: 1.
```

**Verte après restauration** :

```text
.......                                                             7 / 7 (100%)
OK (7 tests, 35363 assertions)
```

Le contrat restauré est identique à celui de la mesure (`cmp` : identique). Aucune entrée n'a été
supprimée ni modifiée dans le fichier committé.

## 4. Porte qualité

| Couche | Commande | Résultat |
|---|---|---|
| Analyse statique | `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | **[OK] No errors** (niveau 6, baseline vide inchangée) |
| PHPUnit — contrat | `php vendor/bin/phpunit ... tests/php/Ui/ContratActionsTest.php` | **OK (7 tests, 35363 assertions)** |
| PHPUnit — secteur Ui | `TMP=C:\gedv2\var\tmp TEMP=C:\gedv2\var\tmp php vendor/bin/phpunit ... tests/php/Ui` | **OK (313 tests, 39891 assertions)** |
| Playwright — garde existante | `./node_modules/.bin/playwright test tests/e2e/double-ui.spec.ts --project=parcours` | **1 passed (56.0 s)** |

**Note d'environnement, sans embellissement.** Sans le dépassement `TMP`/`TEMP` vers
`C:\gedv2\var\tmp`, la suite `tests/php/Ui` échoue sur deux tests **préexistants**
`DepotPartoutTest::testUnFichierDeposeDansUnDossierYRestApresLeClassement` et
`testUnDoublonEstRefuseNommePuisGarderLesDeuxCreeUnSecondDocument` : `rename(...)` rend « Accès refusé
(code 5) » entre le dossier temporaire utilisateur et le fichier temporaire de `Slim\Psr7\UploadedFile`.
Le même test rejoué seul avec le temp du dépôt passe **6/6**. Ce n'est pas causé par ce lot (aucun
fichier de `src/`, aucune route, aucun gabarit n'est touché) ; aucun test n'a été affaibli, sauté ou
supprimé. Le rejeu de la porte sur un poste où le temp utilisateur accepte `rename` reste la
référence.

**Revue ECC du diff.** `php-reviewer` : aucun fichier de `src/` touché ; les scripts ajoutés sont des
outils de mesure/génération, `declare(strict_types=1)`, sans SQL ni contrôleur long. `security-reviewer` :
aucune route, permission ou gabarit modifié ; le contrat LIT `DroitsRoutes` et ne l'élargit pas ; aucun
secret, aucune donnée réelle. `silent-failure-hunter` : la mesure lève une erreur nommée sur un écran
non-200, le générateur échoue si la mesure est illisible, et aucun `catch (Throwable)` n'avale une
erreur dans les fichiers du lot. La seule reprise silencieuse est le `.catch(() => {})` déjà présent
dans l'attente `networkidle` de la mesure (délai de réseau, sans effet sur les données lues).

## 5. Ce qui reste ouvert

1. **512 permissions non déterminées.** Le contrat dit ce qu'il peut prouver : 660 permissions lues
   dans le registre des routes, 500 gestes sans route propre (gabarit), 12 destinations absentes ou
   non déclarées. Il ne prouve pas que toutes les actions sont couvertes par une permission.
2. **`absente` vaut 0 par construction.** Le contrat est dérivé de la mesure : une action qui
   disparaît du DOM disparaît de la mesure, et le contrat régénéré rétrécit. L'état `absente` sert à
   la garde (contrat édité à la main, mesure partielle) ; il ne fige pas une liste d'actions à ne
   jamais perdre. Le cliquet DOM existant (`tests/e2e/double-ui.spec.ts`) reste la garde de
   non-régression des actions classiques.
3. **La garde PHPUnit compare le contrat à la mesure versionnée, pas au DOM live.** Une dérive du DOM
   n'est vue qu'après régénération de la mesure par la commande unique ; la mesure et le contrat sont
   alors comparés par la porte. La couche écrans du harness rejoue la spec Playwright existante pour
   le DOM. La permission, elle, est recalculée à chaque exécution PHPUnit et une route qui change de
   permission fait échouer la porte sans attendre une régénération.
4. **État de mesure.** Les registres de récents et de favoris du seul compte de mesure sont vidés
   avant chaque contexte puis restaurés. Les actions qui n'existent que lorsqu'un historique ou un
   favori est non vide ne sont donc pas dans ce contrat ; c'est le prix de la reproductibilité. Le
   script documente cet état dans `actions.mesure.json` (`espace_personnel`).
5. **Mobile = classique aujourd'hui.** `Bascule::clientMobile()` rend `null` à ce commit : le mobile
   mesure le rendu classique. Le jour où une maquette mobile est livrée, la colonne mobile changera
   et le contrat devra être régénéré.
6. **24 formulaires `method="dialog"`.** Ce sont des dialogues natifs, sans requête HTTP ; le contrat
   les porte en `POST`, URL `null`, permission `null` (motif « permission portee par le gabarit » :
   le geste de dialogue n'a pas de route propre). Ce n'est pas une route métier.
7. **Contrôles présents mais masqués.** La mesure inclut les éléments du DOM non visibles (dialogues,
   menus) ; elle ne les ouvre pas et ne les clique pas. Les actions qui n'existent qu'après une
   sélection ou une ouverture ne sont pas dans ce contrat.
8. **Défaut d'affichage existant, non corrigé (hors lot).** Sur l'accueil, le JS
   `accueil-maquette.js` sélectionne `:scope > div a` et réétiquette le lien « Tout voir » des récents
   avec `recent-document-{id}` quand un récent existe. Ce lot le contourne par un état fixe et le
   documente ; il ne modifie pas le comportement (aucune suppression, aucun gabarit touché).

## 6. Fichiers du lot

| Fichier | Rôle |
|---|---|
| `tools/ui/double-ui.mesure.mjs` | snapshot DOM partagé, enrichi (formulaire ancêtre) + helpers d'union, d'état, de destination et d'identifiant stable |
| `tools/ui/mesurer-actions.mjs` | commande unique : préparation, deux contextes, `actions.mesure.json`, appel du générateur |
| `tools/ui/contrat-actions.php` | fabrique `ACTIONS.json` et lit les permissions dans `DroitsRoutes` |
| `tools/ui/vider-espace-mesure.php` | état fixe des registres récents/favoris du seul compte de mesure |
| `docs/maquette/actions.mesure.json` | mesure DOM versionnée (source de vérité, 1 172 actions) |
| `docs/maquette/ACTIONS.json` | contrat d'actions (id, libellé, méthode, URL, permission, web, mobile, état) |
| `tests/php/Ui/ContratActionsTest.php` | garde PHPUnit (7 tests) |
| `docs/rapports/v5-actions-contrat.md` | ce rapport |

Aucune modification de `docs/maquette/DOUBLE-UI.json`, de `tests/e2e/double-ui.spec.ts`, d'un
gabarit, d'une route ou d'un fichier de `src/`.

---

ETAT: fini
