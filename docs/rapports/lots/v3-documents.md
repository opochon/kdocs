# Lot v3-documents — une seule bibliothèque, des vignettes qui montrent les documents

Agent : DeepCode (correcteur) · Branche : `ged/v3-documents` · trigramme OPO · 04-12-2026
Secteur des chemins modifiés : `recherche-apercu` (explorateur Documents) + lignes « Interface »
signalées plus bas. Aucune donnée réelle : corpus synthétique `tests/corpus/apercu`.
Écrans du lot : `/documents`, `/documents/3`, `/bibliotheque` (redirection 302).

## 1. Mesure avant / après

Outil : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /documents,/documents/3,/bibliotheque --captures var/ui`.

| Écran | Avant | Après |
|---|---|---|
| `/documents` | 0 écart | **0 écart** |
| `/documents/3` | 0 écart | **0 écart** |
| `/bibliotheque` (suit la redirection) | 2 écarts R8 sur l'ancien écran Bibliothèque | **0 écart** |

Rapport machine : `var/ui/rapport-final.json` (hors dépôt). Captures revues :
`var/ui/documents.png` (liste SharePoint, un seul primaire `Nouveau`, commandes de sélection
grisées), `var/ui/documents-vignettes.png` (vraies miniatures de première page, cadre à ratio fixe,
titre sous la vignette, menu « … » par carte).

## 2. Ce qui est livré

### 2.1 `/bibliotheque` redirige vers Documents (302)

- `Ged\Ui\Ecrans::bibliotheque()` répond désormais **302** vers `/documents`, avec les paramètres
  utiles traduits par `Ged\Explorateur\RedirectionBibliotheque` : `vue`, `doc`, `page`, `type`,
  `emetteur`, `statut`, `etiquette`, `de`, `a`, `champ_cle`, `champ_op`, `champ_valeur`, `q`,
  `dossier`. Les tris de vue (`created`, `title`, `correspondent`, `document_type`, `page_count`,
  `asn`, `modified`, `added`) sont traduits en tris Documents ; un tri inconnu est omis. La cible
  reste toujours un chemin local (aucune redirection ouverte).
- Le rail (`src/Ui/Rail.php`, `templates/layout.twig`) ne porte plus qu'**une** entrée
  « Documents » (`/documents`) ; l'entrée « Bibliothèque » et le lien mobile `onglet-bibliotheque`
  ont disparu. Le libellé « Documents » n'a pas changé de `data-testid` (`menu-explorateur`,
  `onglet-explorateur`).
- Les vues enregistrées du fonds pointent désormais vers `/documents?vue=<id>` (rail et tableau de
  bord). Elles apparaissent aussi dans le menu **« Vues »** de la barre de commandes de Documents,
  avec « Tous les documents » et « Enregistrer cette vue… » (même route existante
  `POST /bibliotheque/vue`, qui redirige maintenant directement vers `/documents?vue=<id>`).
- Les liens « Retour à la bibliothèque » et « vue épinglée » du tableau de bord ont été retargetés
  vers Documents.

### 2.2 Documents sert les filtres d'une vue enregistrée

`RequeteListe` accepte la vue (`vue=<id>`), la période (`de`/`a`), les étiquettes multiples
(`etiquettes[]`) et le champ personnalisé (`champ_cle`/`champ_op`/`champ_valeur`) ; `Liste` relit
la vue dans `.ged/vues.json` (`Ged\Socle\Vues`) et applique les mêmes clauses SQL que la
bibliothèque historique, y compris `meta.champs.<clé>`. Une vue inconnue n'est pas une erreur :
la liste reste utilisable. Une vue ou un filtre actif rend la recherche **transverse** (plus de
`direct=1` qui masquerait les sous-dossiers).

### 2.3 Vignettes réelles

- `Liste::ligne()` expose `miniature_disponible` (simple `stat` du PNG `.apercu/<id>.vignette.png`).
- La carte vignette affiche la vraie miniature de première page (`/documents/{id}/miniature`),
  dans un **cadre à ratio fixe A4** (`aspect-ratio: 210 / 297`), avec `loading="lazy"` **et**
  IntersectionObserver (`rootMargin: 200px`) : les 100 images d'un dossier ne partent plus d'un
  coup. L'icône du type n'est construite qu'en **repli**, quand la miniature manque.
- Une miniature absente est **demandée** (`POST /explorateur/miniatures`, permission
  `documents:lire`) puis fabriquée **hors requête** par `php tools/tache.php miniatures` (nouvelle
  file `Ged\Explorateur\Miniatures` dans `.ged/miniatures.json`, idempotente, bornée, avec raison
  nommée pour une pièce sans outil de rendu). Aucune conversion pendant un GET.
- La route de miniature pose un cache privé court (`private, max-age=300`) : un dossier déjà
  affiché ne revalide plus 100 fois les mêmes images.

## 3. Mesure « 100 documents en vignettes < 1 s »

Oracle : `tests/e2e/budget-vignettes.spec.ts` (projet `budgets`, serveur dédié, corpus
`E2E_Vignettes_100`, 100 pièces synthétiques, vignettes déjà copiées dans `.apercu/`).
Mesure sur **cache chaud**, du début de navigation jusqu'aux 100 cartes puis à la première rangée
de vignettes :

```
100 documents en vignettes : cartes 661 ms, vignettes visibles 688 ms (< 1 000)
```

Le test vérifie aussi les 100 `img.vignette-image`, `loading="lazy"` sur chacune, et nettoie son
corpus (`tests/oracles/socle/nettoyer-vignettes-100.php`). Le graphe est dans
`var/e2e-latest.json` (hors dépôt).

## 4. Preuves exécutées

| Commande | Résultat |
|---|---|
| `node tools/ui/verifier-ecrans.mjs --ecrans /documents,/documents/3,/bibliotheque` | **0 écart, 0 écart, 0 écart — TOTAL 0** |
| `phpunit tests/php/Ui tests/php/Explorateur tests/php/Perf/ExplorateurPage2000Test.php tests/php/Apercu/ModuleTest.php` | **102 tests, 569 assertions — OK** |
| `phpunit tests/php/Socle/DdlHorsHttpTest.php` | **12 tests, 38 assertions — OK** |
| `phpunit tests/php/Explorateur` (seul) | **26 tests, 201 assertions — OK** |
| `npx playwright test tests/e2e/bibliotheque.spec.ts --project=parcours` | **2/2 verts** (redirection 302 + paramètres, vue créée depuis Documents, filtre réel) |
| `npx playwright test tests/e2e/explorateur.spec.ts -g "Vignettes\|sélection multiple"` | **2/2 verts** (miniature réelle, `lazy`, cadre, titre sous la vignette, menu de ligne) |
| `npx playwright test tests/e2e/budget-vignettes.spec.ts --project=budgets` | **1/1 vert**, 661/688 ms |
| `phpstan analyse --memory-limit=2G` | **0 erreur**, baseline inchangée |
| `php tools/banc/contrat.php` | **OK** — toutes les routes déclarées sont couvertes |

Notes d'environnement :
- La sonde `tools/banc/sonde-securite.php` n'a pas pu conclure dans ce poste : elle expire sur
  `POST /permissions/regles/204/basculer` (route d'un autre secteur, serveur absent), avant
  d'atteindre les routes de ce lot. La charge CSRF de `POST /explorateur/miniatures` est déclarée
  dans la sonde et la route est couverte par `contrat.php`.
- `tests/e2e/explorateur.spec.ts` garde un échec ODT (`apercu-pdf`/`apercu-message` de la pièce
  210) déjà observé hors lot (chaîne LibreOffice) ; les six autres parcours passent.

## 5. Modifications hors secteur (signalées)

- `src/Securite/DroitsRoutes.php` : 1 ligne (`POST /explorateur/miniatures` → `documents:lire`).
- `tools/banc/sonde-securite.php` : charge CSRF défensive `id=0` pour cette route.
- `src/Apercu/Module.php` : en-tête de cache `private, max-age=300` sur la vignette (route existante).
- `src/Ui/Ecrans.php`, `src/Ui/Rail.php`, `templates/layout.twig`,
  `templates/ecrans/document.twig`, `templates/ecrans/tableau-de-bord.twig` : redirection et
  suppression de la seconde entrée de rail — lignes « Interface » assumées par le lot commun.
- `src/Socle/Module.php` : les redirections `POST /bibliotheque/vue`, `POST /recherche/vue`,
  `POST /documents/champ` et les changements de masse pointent vers `/documents`.
- `tools/tache.php` : sous-commande `miniatures` (job court, hors requête).

Aucune route supprimée ou renommée ; aucun `data-testid` retiré ; `src/Kernel.php` non modifié.

## 6. Reste nommé (blocage de la porte E2E complète)

Trois familles de parcours E2E héritées de l'ancien écran Bibliothèque n'ont pas encore
d'équivalent dans Documents ; elles ne peuvent pas être « adaptées sans affaiblissement » tant que
le geste n'existe pas dans le nouvel écran :

1. **Modification en masse** (`tests/e2e/parite-masse.spec.ts`, `tests/e2e/droits-deplacement.spec.ts`) :
   la barre groupée (`barre-masse`) et le formulaire de masse vivaient dans `bibliotheque.twig`.
   Les routes `POST /bibliotheque/masse` restent valides mais n'ont plus d'écran. Demande à
   **Interface** : porter la sélection multiple + les actions groupées dans Documents (la barre de
   commandes de Documents a déjà la sélection) — hors du périmètre de ce lot.
2. **Édition des champs personnalisés** (`tests/e2e/classes-metadonnees.spec.ts`) : le panneau
   `formulaire-champs`/`saisie-champ-*` de la Bibliothèque a disparu. Les valeurs restent lisibles
   dans le volet de détails et écrites par `POST /documents/champ` (vérifié par
   `tests/e2e/bibliotheque.spec.ts`), mais le formulaire d'édition n'est pas encore dans le volet
   Documents. Demande à **Interface / Fiche**.
3. **Sélecteur de colonnes et volet de détails de l'ancienne Bibliothèque**
   (`tests/e2e/listes-v2.spec.ts`) : `action-colonnes`, `colonne-*`, `volet-details` et l'URL
   `?doc=` au clic de ligne ne font pas partie de la composition cible de Documents. `?doc=` est
   bien accepté (sélection + volet), mais le reste est un autre écran.

Ces trois points sont des **demandes de suite**, pas des tests affaiblis : les fichiers concernés
gardent leurs assertions ; ils échouent parce que le geste n'existe pas encore dans Documents.
Les autres suites retargetées mécaniquement (`pdfa`, `edition-serveur`, `depot-fileserver`,
`droits-b6`, `personas`, `maquettes`, `tableau-de-bord`, `ecrans-reels`, `actions-v2-12c`) visent
maintenant `/documents` et le rail « Documents » ; `maquettes`/`ecrans-reels` exigent une base de
test propre (artefacts de `preparer-ecrans.php` retirés par `nettoyer-ecrans.php`).

## 7. Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, 0 erreur, baseline inchangée.
- **Revue php-reviewer** : contrôleurs courts, `declare(strict_types=1)`, aucun SQL concaténé avec
  une entrée (paramètres liés, `Portee::verifier`), `RequeteListe` neutralise dates, clés de champ
  et tailles avant le SQL.
- **Revue security-reviewer** : la redirection ne construit qu'un chemin local
  (`/documents?…`) ; le filtre de champ refuse toute clé hors `[A-Za-z0-9_-]` ; la file de
  miniatures est bornée et la route est sous permission + CSRF.
- **Revue silent-failure-hunter** : un registre de vues illisible est tracé (`error_log`) et
  l'écran reste utilisable ; une miniature impossible sort de la file avec sa raison ; aucun
  `catch` muet ajouté.
- **TDD** : oracles écrits avant le code (redirection, vue filtrante, période/champ, file de
  miniatures, budget 100 vignettes, vignettes réelles), puis verts.

ETAT: bloqué (les parcours E2E de modification en masse et d'édition des champs personnalisés, portés par l'ancien écran Bibliothèque, n'ont pas encore d'équivalent dans Documents : la cible « une seule bibliothèque » est livrée et mesurée, mais ces trois suites resteraient rouges)
