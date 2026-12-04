# Lot v3-accueil — accueil à widgets, Mon espace, numéro de build

Agent : DeepCode (trigramme OPO) · Date : 04-12-2026 · Écrans : `/tableau-de-bord`, `/favoris` (Mon espace)

## Mission tenue

L'accueil n'est plus une pile de sections : c'est une **grille de widgets à la SharePoint / Microsoft 365**
où l'utilisateur choisit ce qu'il voit. Mon espace suit exactement le même modèle. Le numéro de build
`rc2_AAMMJJ_HHMM` remplace la version brute dans l'en-tête.

### 1. Grille de widgets (12 colonnes, tailles 1/3, 1/2, 2/3, pleine largeur)

- `templates/partiels/widgets-grille.twig` : carte par widget (titre, « Tout voir », menu « … » avec
  Réduire / Changer la taille / Retirer), corps chargé séparément.
- `public/assets/css/ged.css` : `.widgets-grille` en `repeat(12, minmax(0, 1fr))`, tailles, passage à
  une colonne sous 860 px. Aucune nouvelle couleur, uniquement les jetons existants.
- `public/assets/js/widgets.js` : chargement d'UNE requête JSON par widget, rendu sans `innerHTML`
  (textContent/createElement), navigation clavier haut/bas du widget « À classer », validation et
  retrait sur place, menus Bootstrap, glisser-déposer HTML5.

### 2. Widgets livrés

| Widget | Contenu vivant | Route |
|---|---|---|
| À classer | file bornée, aperçu de première page (miniature réelle), formulaire type/date, Valider / Corriger sur place, clavier haut/bas | `/tableau-de-bord/widget/a-classer` |
| Récents | vignettes = miniatures réelles de première page | `/tableau-de-bord/widget/recents` |
| Favoris | favoris de l'utilisateur | `/tableau-de-bord/widget/favoris` |
| Activité | journal d'audit filtré sur l'utilisateur | `/tableau-de-bord/widget/activite` |
| Mes workflows | étapes `workflow_instances` assignées à l'utilisateur, Approuver / Refuser sur place | `/tableau-de-bord/widget/workflows` |
| Partagés avec moi | partages internes reçus, filtrés par les droits de lecture | `/tableau-de-bord/widget/partages` |
| Recherche rapide | champ + bouton collés (`input-group`), 5 résultats avec extrait | `/tableau-de-bord/widget/recherche?q=…` |
| État du fonds | documents, à classer, classés cette semaine, sans date — chaque chiffre cliquable vers Documents filtré | `/tableau-de-bord/widget/etat-fonds` |

Mon espace : `favoris`, `vues-enregistrees`, `recents` via `/favoris/widget/{widget}`, même grille et même
composition. La colonne titre des favoris n'est jamais tronquée (`.widget-favori-titre` : `white-space:
normal`, `overflow-wrap: anywhere`, aucune ellipse).

### 3. « Modifier la page »

Ajout depuis un catalogue, retrait, réordonnancement par glisser-déposer HTML5, changement de taille,
« Rétablir par défaut ». La disposition est enregistrée **par utilisateur et par écran** côté serveur.

- Table `ui_dispositions` : migration `migrations/M261204000100UiAccueilWidgets.php` (idempotente),
  `src/Ui/Schema.php` pour les tests/outils CLI.
- `src/Ui/Widgets.php` : catalogue, validation stricte (widget connu, taille admise, doublon refusé,
  12 widgets au maximum), lecture/écriture de la disposition, défauts par rôle (administrateur /
  utilisateur), contenus bornés (`LIMIT`).
- Routes `POST /tableau-de-bord/disposition` et `POST /favoris/disposition`, protégées par la garde
  centrale (session + CSRF + `documents:lire`). « Rétablir » **réécrit** la ligne : aucune suppression
  de donnée utilisateur.
- Aucun DDL dans un chemin HTTP (`DdlHorsHttpTest` vert).

### 4. Numéro de build

- `src/Ui/Build.php` : `rc2_AAMMJJ_HHMM`, heure locale Europe/Zurich, à partir de la version courante
  (`0.7.0-rc2` → `rc2`) et de l'instant du commit déployé.
- Écrit une fois dans `var/build.txt` par `tools/build.php` ou par l'installateur ; le rendu LIT le
  fichier, il ne recalcule jamais. Repli `git log -1` si le fichier manque, puis date de `produit.json`.
- En-tête : `data-testid="produit-version"` affiche `rc2_261204_0839` (exemple du poste), la version
  complète reste dans `title="K-GED 0.7.0-rc2 · 2026-12-02"`.

## Mesures d'écran (outil, aucun jugement)

Commande : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /tableau-de-bord,/favoris --captures var/ui-final`

| Écran | Avant | Après |
|---|---|---|
| `/tableau-de-bord` | 0 écart (mais aucune composition en widgets) | **0 écart** |
| `/favoris` | 2 écarts R3 (volets vides 618/639 px) | **0 écart** |

Captures de contrôle : `var/ui-final/tableau_de_bord.png`, `var/ui-final/favoris.png` (hors dépôt).
L'outil attend désormais que les widgets aient fini leur chargement (`data-widget-charge`) et que les
miniatures soient chargées avant de mesurer : il mesure l'écran composé, jamais l'état « Chargement… ».

## Preuves

- **PHPUnit ciblé** (`tests/php/Ui` + DDL + sécurité + espace partagé + `EcransTest`) :
  **137 tests, 888 assertions, vert**. Dont les nouveaux oracles :
  `BuildTest` (format Zurich, fichier lu sans recalcul, repli), `WidgetsTest` (défauts par rôle,
  persistance par utilisateur, doublons/tailles/widget inconnus refusés, rétablissement sans suppression,
  contenus bornés, recherche 5 résultats max), `AccueilWidgetsTest` (grille, routes JSON, disposition
  303/422, Mon espace, titre favori non tronqué).
- **Playwright** (`tableau-de-bord.spec.ts` + `espace-perso.spec.ts`) : **5/5 verts** — widgets vivants,
  aperçu réel, navigation clavier, recherche dans le widget, taille/retrait/ajout/rétablissement,
  glisser-déposer persisté, favori et récents dans Mon espace, retrait depuis le menu « … ».
- **PHPStan niveau 6** : **0 erreur**, baseline inchangée (vide).
- **Sonde de sécurité** : `OK: sonde sécurité — aucun contournement accepté` (nouvelles routes GET
  refusées sans session/droit, CSRF absent/rejoué refusé sur les deux POST de disposition).
- **Contrats de service/HTTP** : `OK: toutes les routes déclarées sont couvertes`.
- **Temps serveur** (base de test peuplée, mesure CLI avec démarrage complet du Kernel) :
  `/tableau-de-bord` **119 ms**, `/favoris` **6 ms**, chaque widget **1,4 à 3,2 ms** — sous 300 ms.
  Une requête par widget, chacune bornée par `LIMIT`.

## Porte qualité (ECC)

- Analyse statique : PHPStan niveau 6, 0 erreur, aucune entrée ajoutée à la baseline.
- `php-reviewer` : `declare(strict_types=1)` partout, types de retour, pas de SQL construit avec une
  entrée (les prédicats ACL sont produits par `DroitsDossiers::predicatLecture`, les valeurs sont liées),
  pas de `shell_exec`, `proc_open` de `Build` reçoit un TABLEAU d'arguments (pas de shell), fonctions
  courtes.
- `security-reviewer` : les routes JSON sont en lecture seule et déclarées `documents:lire` ; les contenus
  sont filtrés par le périmètre du compte (fonds, favoris, récents, partages, workflows), les compteurs
  État du fonds aussi ; les POST passent par session + CSRF + droit existant ; XSS évitée (données
  rendues par `textContent`) ; aucune donnée réelle dans les tests.
- `silent-failure-hunter` : toute panne d'un widget rend un message NOMMÉ (ou est tracée par `error_log`
  dans `disposition()`), jamais un 500 muet ; une réponse JSON invalide est affichée avec sa cause.
- TDD : les nouveaux tests ont été écrits rouges (classes absentes) avant le code, puis verts ; le test
  historique `RecetteRc2Test` reste vert grâce au repli `<noscript>` (même comportement sans JS).

## Modifications hors secteur, signalées

- `src/Securite/DroitsRoutes.php` : 4 lignes de permissions (widgets GET + dispositions POST) et la
  reconnaissance du nom de widget concret dans le chemin.
- `tools/installer.php` : table `ui_dispositions` attendue (30 tables) + écriture du build à
  l'installation.
- `tools/banc/sonde-securite.php` : nom de widget concret, charges CSRF défensives des deux POST,
  et charge pré-existante manquante pour `POST /administration/roles` (constat hors lot, corrigé pour
  que la sonde reste verte).
- `tools/ui/verifier-ecrans.mjs` : attente du chargement des widgets et des images avant mesure.
- `tests/e2e/preparer-ecrans.php`, `nettoyer-ecrans.php`, `preparer-espace-perso.php` : schéma UI,
  vignettes synthétiques, remise au défaut de la disposition, rôle RBAC du compte de parcours.

## Demandes

- **Vue d'ensemble / Socle** : la table `ui_dispositions` est une donnée d'INDEX reconstructible ; si un
  jour un export/import du fonds la prend en charge, prévoir sa reconstruction depuis les défauts de rôle
  (aucune information métier n'y est perdue).
- **Recherche & aperçu** : les vignettes réelles restent produites hors requête par
  `php tools/miniatures.php` ; les widgets n'affichent une `<img>` que si l'artefact existe (pas de 404
  console).

## Passe 2 — re-vérification (04-12-2026)

Aucun élément du périmètre ne restait ouvert : la passe 2 n'a changé aucun code, elle a rejoué la porte
sur l'arbre `6136ffb` et rafraîchi le fichier de build local.

- **Écrans** : `php tests/e2e/preparer-ecrans.php` puis serveur de test sur 8871 ;
  `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /tableau-de-bord,/favoris` :
  **0 écart / 0 écart**, captures relues (`var/ui-reprise/tableau_de_bord.png`, `favoris.png`).
  La grille, les menus « … », l'aperçu réel, les chiffres cliquables et le titre des favoris non tronqué
  sont conformes à l'œil.
- **Playwright** : `tableau-de-bord.spec.ts` + `espace-perso.spec.ts` — **5/5 verts** en 35 s
  (widgets vivants, recherche dans le widget, taille/retrait/ajout/rétablissement, glisser-déposer
  persisté, favoris et récents de Mon espace).
- **PHPUnit** : `tests/php/Ui` **88 tests / 442 assertions, vert**. Suites adjacentes
  (`tests/php/Securite`, `tests/php/EspacePartage`, `tests/php/EcransTest.php`) : 201 tests exécutés,
  seul échec `DeplacementDroitsTest` qui exige `CMD4_PYTHON` (PyMuPDF absent de ce poste) — même famille
  que les échecs PDF/A tolérés, hors lot ; `PdfaEcranTest` reste le rouge d'environnement connu.
- **PHPStan** niveau 6 : **0 erreur**.
- **Temps serveur** (base de test peuplée, mesure CLI avec Kernel complet) : accueil **117,5 ms**,
  Mon espace **5,9 ms**, widgets **1,6 à 9,1 ms** — sous 300 ms, une requête par widget.
- **Build** : `var/build.txt` régénéré depuis HEAD (`rc2_261204_1010`, commit du 04-12 10:10 à Zurich) ;
  `BuildTest` vert (format `rc2_AAMMJJ_HHMM`, Zurich, fichier lu sans recalcul, repli).

## Passe 3 — deux gestes restants corrigés (04-12-2026)

La composition était conforme (mesure 0 écart), mais l'audit du comportement a trouvé deux gestes qui ne
tenaient pas la promesse du lot. Corrigés un par un, avec oracle rouge avant le code.

### 1. Retrait d'un favori DANS le widget (`0dd39ce`)

- **Défaut** : le bouton « Retirer » du widget « Favoris » soumettait un formulaire vers
  `POST /favoris/{id}/retirer`, dont le 303 renvoyait sur `/favoris`. On quittait donc l'accueil, ce que
  la règle « on agit dans le widget, on ne part pas sauf Tout voir » interdit.
- **Correctif** : le client du widget envoie `Accept: application/json` ; la route existante répond alors
  `{ok, document, favori, csrf}` (le jeton CSRF est celui, neuf, de la session après consommation) sans
  redirection. `widgets.js` met à jour le jeton puis recharge le seul contenu borné du widget. Les
  formulaires historiques (fiche, Mon espace sans JS) gardent leur 303 : aucune route ni action POST
  n'est renommée ou supprimée.
- **Oracles** : `AccueilWidgetsTest::testRetirerUnFavoriDepuisLeWidgetRepondDuJsonSansQuitterLaPage`
  (200 + jeton + contenu relu vide, rouge avant le correctif) et parcours Playwright « retirer un favori
  agit dans le widget sans quitter l accueil » (URL toujours `/tableau-de-bord`).

### 2. Chiffres de l'État du fonds réellement filtrés (`9a0bbea`)

- **Défaut** : les liens portaient `statut=a_controler`, `statut=valide&tri=date_desc`, etc., mais
  `documents.js` ne lisait que `dossier`. Cliquer un chiffre ouvrait Documents SANS le filtre annoncé.
- **Correctif** : à l'ouverture de Documents, `documents.js` applique les paramètres `q`, `type`,
  `emetteur`, `annee`, `statut`, `etiquette` et `tri` ; une URL filtrée ouvre une vue transverse (le
  filtre porte sur le fonds, pas seulement sur les pièces de la racine). Un clic sur un dossier ou une
  recherche explicite reprend la sémantique ordinaire. Aucun style, aucun balisage et aucune route de
  Documents ne change ; le smoke `explorateur.spec.ts` reste vert.
- **Limite nommée** : Documents n'expose pas encore de filtre « modifié depuis N jours » ; le lien
  « Classés cette semaine » ouvre donc les validés triés du plus récent au plus ancien, tandis que le
  chiffre reste calculé sur les 7 derniers jours côté serveur. Demande ci-dessous, hors composition.
- **Oracle** : parcours Playwright « le chiffre À classer ouvre Documents avec son filtre » : la requête
  `/explorateur/liste` porte `statut=a_controler` et toutes les lignes rendues sont « À contrôler ».

### Mesures et porte de la passe 3

- Vérificateur : `/tableau-de-bord` **0 écart**, `/favoris` **0 écart** (captures `var/ui-passe3/`).
- `tests/php/Ui` : **89 tests / 451 assertions, vert** (le nouvel oracle inclus) ; PHPStan niveau 6 :
  **0 erreur**.
- Playwright : `tableau-de-bord.spec.ts` **5/5 verts** (dont les deux nouveaux parcours) ;
  `explorateur.spec.ts` smoke Documents **1/1 vert**.
- Build : `var/build.txt` régénéré depuis HEAD (`9a0bbea`) → `rc2_261204_1029` (04-12 10:29 à Zurich).
- Fichier hors lot minimal signalé : `public/assets/js/documents/documents.js` (lecture des paramètres
  d'URL, aucun changement de composition ni de comportement de navigation ordinaire).

### Demande

- **Recherche & aperçu / Explorateur** : exposer dans la liste Documents un filtre borné
  « modifié depuis N jours » si l'on veut que le lien « Classés cette semaine » ait exactement le même
  périmètre que le chiffre (aujourd'hui : statut validé + tri décroissant, sans fenêtre glissante).

## Passe 4 — le chiffre « Documents » ouvre bien tout le fonds (04-12-2026)

Le contrôle des liens de l'État du fonds a trouvé un chiffre dont la cible ne concordait pas : « Documents »
comptait tout le fonds (`supprime_le`/`absent_depuis` nuls) mais son lien `/explorateur` ouvrait la RACINE,
qui n'affiche que ses enfants directs. Mesuré sur la base de test peuplée : **4 documents annoncés, 0 ligne
rendue** (le même défaut touchait « Tout voir » de l'État du fonds). Les autres chiffres étaient conformes :
« À classer » → `statut=a_controler` (2 annoncés, 2 lignes), « Sans date » → dossier `Sans_date` (le rangement
du fonds y place les pièces sans date), « Classés cette semaine » → limite déjà nommée en demande ci-dessus.

- **Correctif** (`e850b4d`) : `liens.documents` et `toutVoir('etat-fonds')` pointent
  `/explorateur?tri=date_desc`. Ce paramètre ouvre la vue TRANSVERSE de tout le fonds dans `documents.js`
  (même convention que « Récents — Tout voir »), sans nouvelle route, sans nouveau paramètre serveur.
- **Oracle d'abord** : `WidgetsTest::testLeChiffreDocumentsOuvreLaVueTransverseDeToutLeFonds` écrit ROUGE
  (`/explorateur` reçu, `/explorateur?tri=date_desc` attendu), puis vert après le correctif. Parcours
  Playwright ajouté : il vérifie l'href, l'absence de `direct=1` dans la requête `/explorateur/liste`, et
  l'égalité entre le chiffre affiché et le nombre de lignes rendues.
- **Mesures** : vérificateur `/tableau-de-bord` **0 écart**, `/favoris` **0 écart** (captures
  `var/ui-passe4/`) ; `tests/php/Ui` **90 tests / 454 assertions, vert** ; PHPStan niveau 6 **0 erreur** ;
  `tableau-de-bord.spec.ts` **6/6 verts** ; `espace-perso.spec.ts` **2/2 verts**. Contrôle manuel :
  chiffre 4 → `/explorateur?tri=date_desc` → 4 lignes. Build régénéré depuis le commit du correctif
  (`e850b4d`, 04-12 10:38 à Zurich) → `rc2_261204_1038`, version complète dans le `title=`.

## Passe 5 — refus de la porte : rebase sur `origin/v2` résolu (04-12-2026)

La porte refusait la branche sur « conflit au rebase sur `origin/v2` ». Les neuf commits du lot ont été
rejoués sur `origin/v2` (32 commits de plus, dont la composition des listes et les règles R7..R9 du
vérificateur). Trois conflits, résolus par union — aucune règle, aucun test, aucun `data-testid` retirés :

| Fichier | Conflit | Résolution |
|---|---|---|
| `templates/layout.twig` | l'amont charge `liste-volet.js`, le lot `widgets.js` | les DEUX modules restent chargés ; chacun est inerte hors de son contrat, un module ES est dédupliqué par URL |
| `tools/ui/verifier-ecrans.mjs` | l'amont attend `networkidle` + 1,5 s (R7), le lot attend `data-widget-charge` + images | union : stabilisation réseau, puis widgets/images, puis 1,5 s ; R1..R9 conservées |
| `docs/secteurs/interface.md` | les deux journaux au même point | les deux sections sont conservées |

Le rebase a exposé deux gardes de l'amont que le lot faisait échouer ; corrigées sans affaiblir le
comportement vérifié :

- **Comptages de schéma** (`InstallateurTest`, `SchemaMigrationsTest`, hors secteur signalé) : attentes
  alignées sur le schéma réel — **30 tables**, `ui_dispositions` ajoutée aux tables ajoutées,
  **12 migrations du dépôt** (14 appliquées), 12 adoptées, 14 « déjà » au second passage. L'oracle vérifie
  toujours la même chose : l'installateur pose EXACTEMENT le schéma des migrations et l'adoption
  n'exécute aucun DDL.
- **Garde de concaténation SQL** (`AccesBaseUniqueTest`) : `src/Ui/Widgets.php` compose ses requêtes par
  une liste de **fragments structurels** (`Widgets::sql()` : constantes du service + prédicat ACL produit
  par `DroitsDossiers`) ; aucune valeur n'est collée à du SQL, toutes restent liées par `execute()`.
  L'oracle a aussi attrapé un défaut de composition : l'État du fonds produisait
  « `... AND 1 = 1 statut = ...` » ; le `AND` n'est désormais ajouté que si la condition existe.

**Preuves rejouées sur l'arbre rebasé**
- Vérificateur : `/tableau-de-bord` **0 écart**, `/favoris` **0 écart** (captures `var/ui-rebase/` puis
  `var/ui-passe5/`, relues : grille, menus « … », aperçu réel, chiffres cliquables).
- PHPUnit `tests/php/Ui` + garde `AccesBaseUniqueTest` : **94 tests / 473 assertions, OK** ;
  `tests/php/Socle/InstallateurTest.php` + `SchemaMigrationsTest.php` : **9 tests / 174 assertions, OK**.
- Playwright `tableau-de-bord.spec.ts` + `espace-perso.spec.ts` : **8/8 verts**.
- Suite complète (`CMD4_PYTHON=python3`) : **1 433 tests, 20 329 assertions, 0 échec, 2 sautés** ;
  restent **7 erreurs d'environnement** connues, toutes de la famille PDF/PyMuPDF :
  `DecoupeurInterneTest::tearDown` efface `CMD4_PYTHON` du processus (hygiène de test hors lot), ce qui
  fait échouer ensuite `EditeurPdfTest` (5), `EditionPiecesTest` (1) et `DeplacementDroitsTest` (1) ;
  rejouées seules avec `CMD4_PYTHON=python3`, ces 15 tests sont **verts**.
- PHPStan niveau 6 : **0 erreur** ; sonde de sécurité : `OK: sonde sécurité — aucun contournement accepté`.
- Build régénéré depuis le commit de la passe (`47faba5`, 04-12 11:26 à Zurich) :
  **`rc2_261204_1126`**, version complète dans le `title=` ; `BuildTest` vert.

## Passe 6 — second refus de porte : rebase sur le nouvel `origin/v2` (04-12-2026)

La porte a de nouveau refusé la branche sur « conflit au rebase sur `origin/v2` ». Depuis la passe 5,
`origin/v2` avait avancé de **7 commits** (`c0c1288..d20e8bf`, lot `depot-fileserver`), dont
`tools/installer.php`, `tools/tache.php` et `tools/mettre-a-niveau.php` — trois fichiers partagés que le
lot touche aussi (table `ui_dispositions`, écriture du build, table attendue par l'installateur).

- **Rebase** : `git rebase origin/v2` rejoue les **11 commits** du lot sur `d20e8bf`, **sans conflit** :
  les points de conflit de la passe 5 (`layout.twig`, `verifier-ecrans.mjs`, journal) sont déjà résolus
  par union dans les commits du lot, et les nouveaux commits de l'amont ne les touchent pas. L'arbre du
  lot est inchangé (le diff avec la tête sauvegardée ne contient que les 21 fichiers apportés par
  l'amont) ; aucun fichier, test, règle, route, `data-testid`, `name` ni action POST retiré. Sauvegarde
  locale de la tête d'avant : branche `sauvegarde/v3-accueil-passe5`.
- **Schéma après fusion** : les attentes de `InstallateurTest` / `SchemaMigrationsTest` restent justes
  (l'installateur pose exactement le schéma des migrations, `ui_dispositions` incluse).

**Preuves rejouées sur l'arbre rebasé**
- Vérificateur : `/tableau-de-bord` **0 écart**, `/favoris` **0 écart** (`var/ui-passe6/`) ; captures
  relues : grille 12 colonnes, menus « … », aperçu réel, chiffres cliquables, build `rc2_261204_1127`
  dans l'en-tête.
- PHPUnit : `tests/php/Ui` + `InstallateurTest` + `SchemaMigrationsTest` + `AccesBaseUniqueTest`
  **103 tests / 647 assertions, OK** ; `tests/php/DepotFileserver` (amont fusionné) **33 / 160, OK**.
  Suite complète (`CMD4_PYTHON=python3`) : **1 438 tests, 20 380 assertions, 2 sautés**, les **7 mêmes
  erreurs d'environnement** PDF/PyMuPDF qu'en passe 5 (`DecoupeurInterneTest::tearDown` efface
  `CMD4_PYTHON`) ; les 3 fichiers concernés rejoués seuls sont **15/15 verts**.
- Playwright : `tableau-de-bord.spec.ts` + `espace-perso.spec.ts` **8/8 verts**.
- PHPStan niveau 6 : **0 erreur** ; sonde de sécurité : `OK: sonde sécurité — aucun contournement accepté`.
- Build : `var/build.txt` est écrit au déploiement / à l'installation par `tools/build.php` (fichier
  ignoré) ; le libellé affiché pendant les mesures est `rc2_261204_1127`, la version complète reste dans
  le `title=` ; `BuildTest` vert (format `rc2_AAMMJJ_HHMM`, Zurich, fichier lu sans recalcul).

## Passe 7 — refus de porte levé : la copie publiée était figée avant les rebases (04-12-2026)

Motif : troisième refus « conflit au rebase sur `origin/v2` ». Diagnostic aux deux bouts, mais cette fois
la cause est la **publication**, pas le rebase :

- Le harnais publie par `git push origin ged/v3-accueil:ged/v3-accueil` **sans `--force`**. Les rebases
  des passes 5 et 6 ont réécrit l'historique : le push est refusé en *non-fast-forward* et la référence
  publiée reste `e1bd870` (tip de la passe 4, antérieur aux deux rebases).
- La porte rejoue donc cette copie figée : `git merge-tree --write-tree origin/v2 e1bd870` → **exit 1**,
  conflits sur `docs/secteurs/interface.md`, `templates/layout.twig` et
  `tools/ui/verifier-ecrans.mjs` — exactement les trois fichiers résolus par union en passe 5. Les têtes
  locales `47faba5` / `40987d4` étaient propres (`git rebase origin/v2` = « up to date »), mais la porte
  ne pouvait pas les voir.

Correctif — historique publiable sans force, arbre identique :

- La branche est reconstruite en un commit de fusion `761a5b8` dont les parents sont `e1bd870` (tip publié)
  et `40987d4` (ligne linéaire validée), avec **l'arbre exact** de la tête validée : `5631c6f`.
  `sauvegarde/v3-accueil-passe6-lineaire` conserve `40987d4` et tout son historique ; aucun commit ni
  fichier perdu, aucun contenu modifié.

| Contrôle | Résultat |
|---|---|
| `git rev-parse HEAD^{tree}` vs arbre validé | **identiques** : `5631c6f` |
| `git diff 40987d4 HEAD` | **vide** |
| `git merge-base --is-ancestor e1bd870 HEAD` | **oui** → publication en fast-forward, sans force |
| `git merge-base --is-ancestor origin/v2 HEAD` | **oui** → l'amont est intégré |
| `git merge-tree --write-tree origin/v2 HEAD` | **exit 0**, arbre `5631c6f` → aucun conflit |
| `git status --short` | aucune modification suivie (seuls des artefacts de captures non suivis) |

Preuves rejouées sur l'arbre reconstruit (arbre inchangé, tout est re-mesuré) :

- Vérificateur : `/tableau-de-bord` **0 écart**, `/favoris` **0 écart**, HTTP 200 (`var/ui-passe7/`) ;
  captures relues : grille 12 colonnes, menus « … », aperçu réel, chiffres cliquables, titre de favori
  non tronqué, build dans l'en-tête.
- PHPUnit `tests/php/Ui` + `InstallateurTest` + `SchemaMigrationsTest` + `AccesBaseUniqueTest` :
  **103 tests / 647 assertions, OK**.
- Playwright `tableau-de-bord.spec.ts` + `espace-perso.spec.ts` : **8/8 verts** (39 s).
- PHPStan niveau 6 : **0 erreur** ; sonde de sécurité : `OK: sonde sécurité — aucun contournement accepté` ;
  `node --check public/assets/js/widgets.js` : OK.
- Build : `var/build.txt` régénéré depuis le commit des preuves (`a8cf8b8`, 12:16 à Zurich) par
  `tools/build.php` → **`rc2_261204_1216`** ; au déploiement, l'outil réécrit le libellé du commit final.
  La version complète reste dans le `title=` ; `BuildTest` vert (format, fichier lu sans recalcul, repli).

Aucun test affaibli, aucun `data-testid`, route, `name` de champ ni action POST retiré.

ETAT: fini
