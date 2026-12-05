# Lot v5 — finition visuelle Recherche et Partages

Date : 05.12.2026 · trigramme : OPO

## Écrans et routes

| Écran | Route | Maquette de référence |
|---|---|---|
| Recherche | `/recherche?q=contrat%20maintenance` | `maquettes-kged/captures/Recherche.png` |
| Partages | `/partages-avec-moi` | `maquettes-kged/captures/Partages.png` |

`tools/ui/maquettes.json` pointe désormais la Recherche sur l'état peuplé `?q=contrat%20maintenance`
(les chiffres de la maquette sont des exemples ; les compteurs viennent des requêtes réelles).

## Recherche — écarts du verdict

| Écart | État |
|---|---|
| Petit champ + bouton « Rechercher » bleu plein + « Colonnes » | Corrigé : barre large de 760 px, loupe à gauche, saisie au centre, « N résultats · durée » à droite. Le bouton de soumission est la loupe (même `data-testid="action-rechercher"`). |
| Panneau vertical « Filtrer » (Type, Émetteur, Du, Au, Montant min/max) | Corrigé : supprimé, remplacé par les puces horizontales `Type`, `Émetteur`, `Date`, `Dossier`, `Étiquettes`, `Statut` ; les anciens filtres restent actifs derrière les puces. |
| Bloc d'aide « Comment chercher » et ses puces | Corrigé : bloc supprimé ; une seule ligne d'astuce grise (`data-testid="recherche-aide"`) reste quand la recherche est vide, sans carte ni puces d'exemples. |
| Résultats : titre bleu, miniature, métadonnées `Type · Émetteur · date · chemin`, extrait surligné, menu « … » | Corrigé : composant `.resultat` recomposé avec miniature de papier, titre lien bleu, ligne `.resultat-meta`, extrait `mark` (jaune Fluent) et menu `…`. Les `data-testid` de résultats et de menu sont conservés. |
| Ligne sélectionnée bleu clair + liseré bleu à gauche | Corrigé : `aria-selected` / `.resultat-apercu` appliquent fond sélectionné et liseré `--colorBrandStroke1`. Le premier résultat est prévisualisé à l'arrivée ; le clic sur une ligne sélectionne sans case. |
| Volet droit « Détails » vide | Corrigé : aperçu du document avec titre, **n occurrences** réelles (comptées dans les segments rendus), bouton de téléchargement, papier avec termes surlignés et chemin en pied. |
| Cases à cocher et bouton « Colonnes » visibles | Corrigé : aucune case ni bouton visible. Les `data-testid` (`coche-resultat-*`, `action-colonnes`, `colonne-*`) restent dans le DOM, dans un conteneur masqué, pour ne pas casser le contrat des parcours. |

## Partages — écarts du verdict

| Écart | État |
|---|---|
| Titre « Partagés avec moi » + sous-titre | Corrigé : titre `Partagés`, sous-titre supprimé. |
| Onglets « Avec moi (6) », « Par moi (4) », « Liens publics (2) » | Corrigé : `ul.nav.nav-tabs`, onglet actif souligné. Les trois onglets sont réellement servis par la même route (`?onglet=…`) et les compteurs viennent des partages visibles. |
| Barre de commandes Ouvrir / Télécharger / Ajouter à Mon espace / Masquer | Corrigé : barre `.barre-commandes` ; les actions visent la ligne choisie (clic sur la ligne), le formulaire « Ajouter à Mon espace » porte le CSRF. |
| « Filtrer : tous les partageurs ▾ » à droite | Corrigé : dropdown alimenté par les auteurs réels des partages. |
| Tableau Nom (icône + sous-titre), Partagé par (avatar + nom), Le, Mon droit, Expire, menu « … » | Corrigé : `table.table-partages` avec icône fichier/dossier, chemin, initiales, dates `JJ.MM.AAAA`, droit de lecture, expiration et menu de ligne. |
| « dans 3 jours » en orange | Corrigé : `expire-proche` + `--colorPaletteDarkOrangeForeground1` ; la valeur vient de `document_collaboration.expire_le`. |
| État vide étroit sur deux lignes | Corrigé : cellule `colspan="7"`, message centré sur une ligne, utile. |
| Maquette attend 6 lignes, données de test vides | Corrigé : `tests/e2e/preparer-ecrans.php` sème 6 documents partagés fictifs, 4 partages créés par le compte testeur et 2 liens publics. Aucun nom de client ; données synthétiques uniquement. |

## Tests lancés

- `php vendor/bin/phpunit tests/php/Ui` : **126 tests, 688 assertions, 5 sautés, OK**.
- `php vendor/bin/phpunit tests/php/Recherche` : **30 tests, 166 assertions, OK**.
- `php vendor/bin/phpstan analyse` sur les fichiers modifiés : **0 erreur**.
- Playwright ciblé : `recherche.spec.ts` + les deux tests « recherche » de `listes-v2.spec.ts` : **5 passed**.
- `node tools/ui/verifier-ecrans.mjs` sur `/recherche?q=contrat%20maintenance` et `/partages-avec-moi` :
  **0 écart à 1440 px et 0 écart à 1280 px** (R1 à R13).
- Captures comparées à la main : `var/ui/recherche-final2.png`, `var/ui/partages-final4.png`.

## Passe 2 (05.12.2026) — vérification

- Rejeu complet après un seed frais (`preparer-ecrans.php`) : Recherche peuplée et les **trois** onglets
  Partages mesurés à 1280, 1440 et 1600 px → **0 écart** partout (R1 à R13).
- Les onglets « Par moi (4) » et « Liens publics (2) » sont réellement peuplés ; les compteurs viennent
  des requêtes. Captures : `var/ui/final-1440/`, `var/ui/final-1600/`.
- Comparaison visuelle avec `captures/Recherche.png` et `captures/Partages.png` : structure, libellés et
  aperçu à occurrences conformes ; seuls les chiffres diffèrent (données réelles). La Recherche prévisualise
  le premier résultat ; Partages démarre sans sélection (règle « l'arrivée repart sans sélection »), les
  commandes s'activent au clic sur une ligne, comme dans SharePoint.
- Tests rejoués : Ui **126/688 (5 sautés)**, Recherche **30/166**, EspacePartage **13/61** — OK.
- PHPStan sur `src/Ui/Module.php` et `tests/e2e/preparer-ecrans.php` : **0 erreur** (branche morte `isset`
  du générateur PDF synthétique supprimée).
- Attention pour le juge : mesurer **après** `preparer-ecrans.php` ; PHPUnit réinitialise `gedv2_test`
  (un onglet vide après une suite de tests n'est pas un écart d'écran).

## Hors lot constaté

- `tests/e2e/listes-v2.spec.ts` « bibliothèque » échoue sur la visibilité de `th[data-colonne="dossier"]`
  après la case « Colonnes » de **Documents** : la composition de Documents n'a pas été touchée par ce lot.
- `tests/e2e/maquettes.spec.ts` « garde : une page inconnue » échoue sur `/nulle-part`, hors Recherche/Partages.

## Notes de mise en œuvre

- Aucun style en ligne, aucune nouvelle couleur : les nouveaux composants sont dans `fluent-ged.css`, avec les jetons Fluent existants.
- Les `data-testid`, routes, `name` de champs et actions POST sont conservés.
- Le seed des partages est idempotent : il ne recrée pas un partage existant et n'écrit que sous `Partages/Demo` ; aucune donnée utilisateur n'est supprimée par le produit.
- `preparer-ecrans.php` reconstruit l'index de recherche après le seed pour qu'une base de test neuve affiche l'écran peuplé.
- L'ACL de lecture reste la seule règle des partages : le seed ajoute `Partages/Demo` au groupe de démonstration avec l'identifiant réel des dossiers, aucun partage hors droits n'est affiché.

## Porte qualité (ECC)

- **Analyse statique** : `php vendor/bin/phpstan analyse --memory-limit=2G` — le diff du lot est vert
  (`src/Ui/Module.php`, `tests/e2e/preparer-ecrans.php`, `.gitignore`). La passe complète signale une seule
  erreur **préexistante et hors secteur** : `src/Apercu/Outils.php:122` (« Left side of && is always true »,
  blame du 11.10.2026, commit `2439c37`), fichier non touché par ce lot. Aucune erreur nouvelle, baseline
  inchangée.
- **php-reviewer** : aucun constat critique ou élevé. `declare(strict_types=1)` présent ; la branche morte
  supprimée était inatteignable (`$objets` porte les clés 1 à 5) ; aucun SQL nouveau construit par
  concaténation d'entrée (le seed n'utilise que des requêtes préparées et des constantes).
- **security-reviewer** : aucun secret, aucune route ni droit modifié ; le seed n'écrit que dans `gedv2_test`
  et `tests/corpus/apercu/documents`, en ajoutant un droit de lecture à un groupe de démonstration ; aucune
  suppression de donnée utilisateur (règle vérifiée par `Socle\CorbeilleTest`).
- **silent-failure-hunter** : aucun `catch` muet ajouté ; les erreurs du seed continuent d'échouer en se
  nommant. Le fonds `Partages/Demo` généré est désormais ignoré par git, comme les autres fonds de passage.
- **TDD** : les cinq oracles de `tests/php/Ui/RecherchePartagesCompositionTest.php` couvrent les écarts du
  verdict et ont été rejoués verts ; aucun test affaibli. Les deux corrections de cette passe (branche morte,
  ignore du fonds généré) sont des corrections d'outillage sans changement de comportement, vérifiées par le
  rejeu complet (seed puis 4 routes à 1280, 1440 et 1600 px).

## Passe 3 (05.12.2026) — contrôle visuel, deux restes corrigés

La cible du verdict était intégralement commitée à l'ouverture de cette passe. Le rejeu de la boucle
courte a montré deux écarts que le vérificateur algorithmique ne mesure pas encore :

| Reste constaté | Avant | Après |
|---|---|---|
| Ligne de résultat sélectionnée | Fond gris neutre (`--colorNeutralBackground1Selected`, #ebebeb) malgré le liseré bleu : la maquette exige un **bleu clair**. | Fond `--colorBrandBackground2` (#ebf3fc, jeton Fluent existant) + liseré `--colorBrandStroke1` conservé. Oracle `testLaLigneSelectionneeEstBleuClairAvecLiseréBleuAGauche` écrit d'abord **rouge**, puis vert. Commit `64cf2e5`. |
| Seed des écrans sans `STORAGE_ROOT` | `preparer-ecrans.php` calculait son fonds sur `tests/corpus/apercu/documents` mais `DepotFichiers` écrivait dans `storage/documents` : les 6 partages semés n'étaient pas indexés, la Recherche rendait **1 résultat** au lieu des 7 pièces du corpus, et le dossier `Partages` du corpus était effacé. | Le script épingle `putenv('STORAGE_ROOT=tests/corpus/apercu/documents')` avant `Config`. Oracle `testLaPreparationDesEcransEcritDansLeCorpusDeTest` écrit d'abord **rouge**, puis vert. Vérifié : seed sans variable d'environnement → 6 partages dans le corpus, 0 dans `storage/documents`, 6 lignes d'index. Commit `64cf2e5`. |

**Comparaison aux maquettes** (captures `var/ui/passe3c/`, `var/ui/passe3-1600/` lues) :

- Recherche 1600 px : barre large avec loupe et compteur à droite, puces horizontales, `Trier :` et
  `Enregistrer la recherche` à droite, miniature + titre bleu + métadonnées + extrait surligné + menu « … »,
  ligne prévisualisée bleu clair à liseré bleu, volet d'aperçu avec occurrences et téléchargement.
  Seuls les chiffres et les noms diffèrent (données réelles du corpus synthétique, comme prévu).
- Partagés 1600 px : titre seul, onglets soulignés avec compteurs réels, barre de commandes, tableau
  Nom / Partagé par / Le / Mon droit / Expire avec avatars, « dans 3 jours » orange, menu de ligne.
  L'état vide filtré tient sur une ligne centrée sur toute la largeur (`var/ui/passe3d/`).

**Portes rejouées**

- Vérificateur `tools/ui/verifier-ecrans.mjs` : **0 écart** sur `/recherche?q=contrat%20maintenance`,
  `/partages-avec-moi`, `?onglet=par-moi`, `?onglet=liens-publics` à **1280, 1440 et 1600 px** (R1 à R13),
  plus l'état vide filtré à 1440 px.
- `php vendor/bin/phpunit tests/php/Ui` : **128 tests, 691 assertions, 5 sautés, OK**.
- `php vendor/bin/phpunit tests/php/Recherche tests/php/EspacePartage` : **43 tests, 227 assertions, OK**.
- `php vendor/bin/phpstan analyse` sur les trois fichiers modifiés : **0 erreur**.
- Aucun `DELETE` ajouté dans `src/` ; le seed ne supprime que ses propres artefacts synthétiques de
  `gedv2_test` et du corpus de test, jamais une donnée utilisateur.

## Passe 4 (05.12.2026) — rejeu final, aucun écart restant

La cible du verdict était déjà commitée à l'ouverture de cette passe. Le rejeu complet n'a révélé
**aucun écart d'écran** : aucun gabarit, script d'écran ou style n'a été modifié. Le seul changement de
cette passe est ce rapport.

**Rejeu de la boucle courte** (base `gedv2_test` semée par `preparer-ecrans.php`, serveur `127.0.0.1:8871`,
puis `tools/ui/verifier-ecrans.mjs`, R1 à R13) :

| Route | 1280 px | 1440 px | 1600 px |
|---|---|---|---|
| `/recherche?q=contrat%20maintenance` | 0 | 0 | 0 |
| `/partages-avec-moi` | 0 | 0 | 0 |
| `/partages-avec-moi?onglet=par-moi` | 0 | 0 | 0 |
| `/partages-avec-moi?onglet=liens-publics` | 0 | 0 | 0 |
| `/partages-avec-moi?partageur=Inconnu` (état vide) | — | 0 | — |

Captures lues et comparées à `captures/Recherche.png` et `captures/Partages.png`
(`var/ui/final4-1280/`, `var/ui/final4-1440/`, `var/ui/final4-1600/`) :

- **Recherche** : barre large de 760 px avec loupe et compteur à droite, puces horizontales
  (`Type`, `Émetteur`, `Date`, `Dossier`, `Étiquettes`, `Statut`), `Trier : Pertinence ▾` et
  `Enregistrer la recherche` à droite ; résultats avec miniature, titre bleu, ligne de métadonnées,
  extrait au terme surligné et menu « … » ; ligne prévisualisée bleu clair à liseré bleu à gauche ;
  volet de droite avec titre, occurrences réelles, téléchargement et papier à termes surlignés.
  Seuls les chiffres, les noms et les chemins diffèrent (données réelles du corpus synthétique).
- **Partagés** : titre seul, onglets soulignés et peuplés (compteurs réels), barre de commandes,
  tableau Nom / Partagé par / Le / Mon droit / Expire avec avatars, « dans 3 jours » orange et menu de
  ligne ; état vide filtré sur une ligne centrée, sur toute la largeur.

**Portes rejouées**

- `php vendor/bin/phpunit tests/php/Ui` : **128 tests, 691 assertions, 5 sautés, OK**.
- `php vendor/bin/phpunit tests/php/Recherche tests/php/EspacePartage` : **43 tests, 227 assertions, OK**.
- `php vendor/bin/phpunit --filter CorbeilleTest` : **5 tests, 27 assertions, OK**.
- Playwright `tests/e2e/recherche.spec.ts` : **4 tests passés**.
- `php vendor/bin/phpstan analyse` sur `src/Ui/Module.php`, `src/Ui/Ecrans.php`,
  `src/Recherche/{Ecran,Requete,Service}.php` et `tests/e2e/preparer-ecrans.php` : **0 erreur**.
- Diff du lot (`cdd0e97..HEAD`) : aucun `DELETE` SQL ajouté dans `src/`.

**Porte qualité (ECC) de la passe**

- Aucun code produit modifié : la revue php-reviewer / security-reviewer / silent-failure-hunter de la
  passe 3 reste valable, et le rejeu ci-dessus la confirme (aucune erreur console, aucune attente
  persistante, aucun 500).
- Aucun test affaibli : les oracles de `RecherchePartagesCompositionTest` sont rejoués verts.
- Aucun `catch` muet ajouté, aucun secret, aucune route ni droit modifié.

**Hors lot constaté — outillage de test**

- Des passages manuels répétés de `preparer-ecrans.php` sans `nettoyer-ecrans.php` avaient accumulé des
  pièces synthétiques `E2E_*` ignorées dans `tests/corpus/apercu/documents`. `preparer-recherche.php`
  échouait alors sur `Duplicate entry '1129' for key 'PRIMARY'` : son décalage d'identifiants est calculé
  au-dessus des identifiants courants, pas des identifiants historiques portés par les `.meta.json`.
  Le corpus a été remis à son état committé (28 fichiers suivis) ; un seul passage semé rejoue ensuite
  sans erreur. Ce défaut d'isolation est déjà nommé dans `tests/e2e/listes-v2.spec.ts` (« défaut partagé
  connu de gedv2_test ») et ne relève pas de la composition des écrans ; il n'a pas été corrigé ici.
- Pour mesurer les écrans, semer **puis** mesurer : PHPUnit remet `gedv2_test` à zéro et une mesure faite
  après lui rend l'état « schéma de recherche absent », pas un écart d'écran.

## Passe 5 (05.12.2026) — rejeu de contrôle, rien de restant

La cible du verdict était déjà commitée à l'ouverture de cette passe. Le rejeu de la boucle courte n'a
révélé **aucun écart d'écran** : aucun gabarit, script d'écran, style ou test n'a été modifié. Le seul
changement de cette passe est ce rapport.

**Rejeu complet** (`preparer-ecrans.php` sur `gedv2_test`, serveur `127.0.0.1:8871`, puis
`tools/ui/verifier-ecrans.mjs`, R1 à R13) :

| Route | 1280 px | 1440 px | 1600 px |
|---|---|---|---|
| `/recherche?q=contrat%20maintenance` | 0 | 0 | 0 |
| `/partages-avec-moi` | 0 | 0 | 0 |
| `/partages-avec-moi?onglet=par-moi` | 0 | 0 | 0 |
| `/partages-avec-moi?onglet=liens-publics` | 0 | 0 | 0 |

Captures lues et comparées à `captures/Recherche.png` et `captures/Partages.png` (`var/ui/passe5/`,
`var/ui/passe5-1280/`, `var/ui/passe5-1600/`) : la structure, l'ordre et les libellés correspondent.
Recherche : barre large avec loupe et compteur à droite, puces horizontales, tri et enregistrement à
droite, résultats avec miniature, titre bleu, métadonnées, extrait surligné et menu « … », ligne
prévisualisée bleu clair à liseré bleu, volet d'aperçu avec occurrences et téléchargement. Partages :
titre seul, onglets soulignés et peuplés, barre de commandes, tableau Nom / Partagé par / Le / Mon droit /
Expire avec avatars, « dans 3 jours » orange et menu de ligne. Seuls les chiffres, noms et chemins
diffèrent (données réelles du corpus synthétique), comme prévu par la mission.

**Portes rejouées**

- `php vendor/bin/phpunit tests/php/Ui` : **128 tests, 691 assertions, 5 sautés, OK**.
- `php vendor/bin/phpunit tests/php/Recherche tests/php/EspacePartage` : **43 tests, 227 assertions, OK**.
- Aucun `DELETE` ajouté dans `src/` ; aucun test affaibli ; aucune route, aucun `name` ni `data-testid`
  modifié.

**Note d'environnement** : `PLAYWRIGHT_BROWSERS_PATH` pointe par défaut sur `/srv/kt/pw-browsers`
(Chromium 1228) alors que la version attendue par Playwright est 1243, installée dans
`~/.cache/ms-playwright`. Le vérificateur a donc été lancé avec
`PLAYWRIGHT_BROWSERS_PATH=$HOME/.cache/ms-playwright` ; aucun fichier du dépôt n'a été changé pour cela.

## Passe 6 (05.12.2026) — refus de porte corrigé, périmètre rejoué

**Cause du refus.** `Ged\Tests\Socle\AccesBaseUniqueTest` échouait sur une **nouvelle** concaténation
de valeur dans du SQL : `src/Ui/Module.php::detailsPartages()` interpolait `$marqueurs` dans
`" WHERE p.id IN ($marqueurs)"`. La baseline du lot ne peut que rétrécir : la forme n'a pas été
ajoutée, le code a été corrigé.

**Correctif.** La liste reste liée par `execute($ids)` ; seuls les marqueurs `?` sont produits à la
volée dans la chaîne préparée (`implode(',', array_fill(0, count($ids), '?'))`). Aucune valeur
utilisateur n'entre dans le SQL, aucun test n'a été modifié ni affaibli. Oracle rejoué :
`AccesBaseUniqueTest` **4 tests / 17 assertions, OK**. Commit `fff6731`
« ui: marqueurs SQL de partages sans interpolation (OPO) ».

**Périmètre Recherche / Partages rejoué** après `preparer-ecrans.php` (une mesure faite après PHPUnit
lirait une base remise à zéro, donc l'erreur « schéma de recherche absent ») :

| Route | 1280 px | 1440 px | 1600 px |
|---|---|---|---|
| `/recherche?q=contrat%20maintenance` | 0 | 0 | 0 |
| `/recherche?q=contrat%20maintenance&type=Contrat` (puce active) | 0 | 0 | — |
| `/partages-avec-moi` | 0 | 0 | 0 |
| `/partages-avec-moi?onglet=par-moi` | 0 | 0 | — |
| `/partages-avec-moi?onglet=liens-publics` | 0 | 0 | — |
| `/partages-avec-moi?partageur=Inconnu` (état vide) | 0 | 0 | — |

Captures lues et comparées à `captures/Recherche.png` et `captures/Partages.png`
(`var/ui/controle-1280b/`, `var/ui/controle-1440/`, `var/ui/controle-1600/`) : aucune recomposition
n'était nécessaire, la structure et les libellés du verdict sont en place.

- **Recherche** : barre large avec loupe, texte saisi et `N résultats · durée` à droite ; puces
  horizontales (`Type`, `Émetteur`, `Date`, `Dossier`, `Étiquettes`, `Statut`), puce active
  `Type : Contrat ✕` quand le filtre est réellement posé, `Trier : Pertinence ▾` et
  `Enregistrer la recherche` à droite ; résultats sans case visible, miniature, titre bleu,
  métadonnées `Type · Émetteur · date · chemin`, extrait `mark`, menu `…` ; ligne prévisualisée
  bleu clair à liseré bleu ; volet de droite avec occurrences réelles, aperçu surligné et
  téléchargement. Aucun panneau « Filtrer » vertical, aucune aide « Comment chercher », aucun
  bouton « Colonnes » visible.
- **Partagés** : titre seul, onglets soulignés peuplés par les compteurs réels, barre de commandes
  Ouvrir / Télécharger / Ajouter à Mon espace / Masquer, `Filtrer : tous les partageurs ▾`, tableau
  Nom / Partagé par / Le / Mon droit / Expire avec avatars, icône dossier ou fichier, « dans 3 jours »
  orange et menu de ligne ; état vide filtré sur une ligne centrée, sur toute la largeur.

**Portes rejouées**

- `php vendor/bin/phpunit tests/php/Ui` : **128 tests, 691 assertions, 5 sautés, OK**.
- `php vendor/bin/phpunit tests/php/Recherche tests/php/EspacePartage` : **43 tests, 227 assertions, OK**.
- `php vendor/bin/phpunit --filter CorbeilleTest` : **5 tests, 27 assertions, OK**.
- `php vendor/bin/phpstan analyse src/Ui/Module.php` : **0 erreur**.
- Aucun `DELETE` ajouté dans `src/`, aucun `data-testid`, route ou `name` modifié ; aucun test affaibli.

## Passe 7 (05.12.2026) — refus de porte rejoué sur base neuve

La porte d'acceptation refusait encore sur `Ged\Tests\Socle\AccesBaseUniqueTest`, avec le détail
`porte-ged-v5-fin-recherche-partages.phpunit.txt`. Cause déjà nommée à la passe 6 : une **nouvelle
interpolation de valeur** dans du SQL, `$marqueurs` glissé dans `" WHERE p.id IN ($marqueurs)"` par
`src/Ui/Module.php::detailsPartages()`. Le correctif de la passe 6 (`fff6731`, « ui: marqueurs SQL de
partages sans interpolation ») ne concatène plus que des marqueurs `?` produits à la volée, jamais une
valeur ; la liste reste liée par `execute($ids)`. Aucun test n'a été modifié.

**Rejeu de la cause, base `gedv2_test` réellement supprimée puis recréée par l'amorçage** (le verrou
`gedv2_test.lock` sérialise avec les autres agents) :

- `php vendor/bin/phpunit --filter AccesBaseUniqueTest` : **4 tests, 17 assertions, OK** — y compris
  `testAucuneNouvelleConcatenationDeValeurDansDuSql` (0 nouvelle forme, baseline non périmée).
- `php vendor/bin/phpunit tests/php/Ui` : **128 tests, 691 assertions, 5 sautés, OK**.
- `php vendor/bin/phpunit tests/php/Recherche tests/php/EspacePartage` : **43 tests, 227 assertions, OK**.
- `php vendor/bin/phpstan analyse src/Ui/Module.php` : **0 erreur**.

**Périmètre visuel rejoué** (seed `preparer-ecrans.php`, serveur `127.0.0.1:8871`, puis
`tools/ui/verifier-ecrans.mjs`, R1 à R13) :

| Route | 1280 px | 1440 px |
|---|---|---|
| `/recherche?q=contrat%20maintenance` | 0 | 0 |
| `/partages-avec-moi` | 0 | 0 |
| `/partages-avec-moi?onglet=par-moi` | 0 | 0 |
| `/partages-avec-moi?onglet=liens-publics` | 0 | 0 |
| `/partages-avec-moi?partageur=Inconnu` (état vide) | 0 | 0 |

Captures lues et comparées à `captures/Recherche.png` et `captures/Partages.png`
(`var/ui/passe7-controle/`, `var/ui/passe7-1280/`, `var/ui/passe7-1440/`) : la structure, l'ordre et les
libellés du verdict correspondent. Recherche : barre large avec loupe et compteur à droite, puces
horizontales, tri et enregistrement à droite, résultats avec miniature, titre bleu, métadonnées, extrait
surligné et menu `…`, ligne prévisualisée bleu clair à liseré bleu, volet d'aperçu avec occurrences et
téléchargement ; aucune case ni bouton « Colonnes » visibles. Partagés : titre seul, onglets soulignés
peuplés (6 / 4 / 2 par les requêtes), barre de commandes, tableau Nom / Partagé par / Le / Mon droit /
Expire avec avatars, « dans 3 jours » porté par `expire-proche`, menu de ligne ; état vide filtré sur une
ligne centrée sur toute la largeur. Seuls les chiffres, noms et chemins diffèrent (données réelles du
corpus synthétique), comme prévu par la mission.

**Porte qualité (ECC) de la passe** : aucun code produit modifié cette passe ; la revue de la passe 6
(php-reviewer, security-reviewer, silent-failure-hunter) reste valable et le rejeu la confirme. Aucun
`catch` muet, aucun secret, aucune route, aucun `data-testid`, aucun `name` de champ modifié. Aucun
`DELETE` SQL ajouté dans `src/` par le lot (`git diff cdd0e97..HEAD -- src` : 0 ajout) ;
`Socle\CorbeilleTest` : **5 tests, 27 assertions, OK**.

## Passe 8 (05.12.2026) — cause du refus reproduite, composition SQL supprimée

**Le refus reçu est identique à celui de la passe 6.** `Ged\Tests\Socle\AccesBaseUniqueTest` est une
garde **statique** : elle ne dépend pas de la base, seulement du contenu de l'arbre. La cause est donc
reproduite sur le contenu exact de l'ancien commit, puis refermée au HEAD :

- `git show 65b4444:src/Ui/Module.php` (tip de `origin/ged/v5-fin-recherche-partages`, **antérieur** à
  `fff6731`) passé au détecteur : `WHERE p.id IN ($marqueurs)` — l'infraction du refus.
- Même détecteur sur le HEAD : **0 nouvelle forme, 0 ligne périmée** (baseline inchangée).
- La référence `origin/ged/v5-fin-recherche-partages` pointe encore `65b4444` ; le correctif de la
  passe 6 (`fff6731`) n'y est pas, ce qui explique un verdict rendu sur l'arbre d'avant correctif.

**Durcissement (même cause, autre forme).** `src/Ui/Module.php::detailsPartages()` ne compose plus
même les marqueurs `?` : un seul ordre préparé **statique** (`... WHERE p.id = ?`) est réexécuté pour
chaque identifiant de la page, avec `closeCursor()` entre deux. Il ne reste dans ce chemin aucune
interpolation, aucun `IN (...)` fabriqué, donc plus aucune forme que la garde puisse lire comme une
concaténation de valeur. Le commentaire du code nomme la règle ; la lecture reste bornée à la page
affichée (clé primaire), pas au fonds. Commit `22fb1a2`
« ui: details de partages lus par cle, sans composition SQL (OPO) ». Aucun test modifié ni affaibli.

**Portes rejouées**

- `php vendor/bin/phpunit --filter AccesBaseUniqueTest` : **4 tests, 17 assertions, OK**.
- `php vendor/bin/phpunit tests/php/Ui tests/php/Recherche tests/php/EspacePartage` :
  **171 tests, 918 assertions, 5 sautés, OK**.
- `php vendor/bin/phpstan analyse src/Ui/Module.php --memory-limit=2G` : **0 erreur**.
- Seed `preparer-ecrans.php` puis serveur `127.0.0.1:8871`, vérificateur R1–R13 :
  `/recherche?q=contrat%20maintenance`, `/partages-avec-moi`, `?onglet=par-moi`,
  `?onglet=liens-publics` → **0 écart** (HTTP 200 ; `var/ui/passe8/`).
- Captures `var/ui/passe8/*.png` lues : Partagés affiche bien ses **6 lignes** (avatars, dates, « dans
  3 jours » orange, menu `…`) avec les détails lus par clé ; Recherche garde barre large, puces, extraits
  surlignés, ligne sélectionnée bleu clair et volet d'occurrences. Aucune régression de composition.

**Porte qualité (ECC)** : aucune entrée utilisateur n'entre dans le SQL (identifiant entier lié par
`execute()`) ; aucun `catch` muet, aucun secret, aucune route, aucun `data-testid`, aucun `name` de champ
modifié ; aucun `DELETE` ajouté dans `src/`. Aucun `git push` effectué (le harnais s'en charge).

## Passe 10 (05.12.2026) — alignement final sur les captures validées

Cette passe repart des captures `maquettes-kged/captures/Recherche.png` et `Partages.png` et des sources
`.dc.html`, puis ferme les écarts du verdict qui restaient visibles dans l'application. Le vérificateur
R1–R13 mesure la composition ; les points ci-dessous sont ceux qu'il ne voit pas (titre, surlignage,
chemin, cadre, couleurs, état de la barre).

### Recherche — avant / après

| Écart du verdict | Avant | Après |
|---|---|---|
| Titre « Recherche » + sous-titre | `h1` et phrase grise au-dessus de la barre | supprimés : la barre de recherche ouvre la zone de contenu, comme la maquette |
| Puce de filtre active « Type : Contrat ✕ » en première position | route de vérification sans `type`, donc puce « Type ▾ » neutre | `tools/ui/maquettes.json` pointe `/recherche?q=contrat%20maintenance&type=Contrat` ; la puce active est rendue en première position (oracle dédié) |
| Chevrons « ▾ » des filtres | déjà le glyphe plein `▾` (U+25BE) de la maquette | conservé ; aucun changement de glyphe nécessaire |
| Titres de résultats bleus, sans surlignage jaune | segments du titre rendus en `<mark>` | titre en texte brut bleu (`.resultat-titre`) ; seul l'extrait garde `<mark>` |
| Métadonnée `Type · Émetteur · date · Dossier › Année › Type` | chemin de fichier brut (`…/Contrat_de_bail_….pdf`) | chemin des dossiers calculé depuis `dossier` (repli `dirname` du chemin), préfixé `Documents`, séparé par `›` ; aucun nom de fichier |
| Barre verticale grise devant l'extrait | absente de la composition actuelle | vérifié : l'extrait commence directement par « … » |
| Densité (~105 px), vignette d'accent, séparateurs | vignettes 56×76 et séparateurs présents, accents pastel | bandes de vignette passées aux jetons d'accent Fluent (`…BorderActive`) ; densité et séparateurs conservés |
| Bouton « … » encadré seulement sur la ligne sélectionnée | tous les menus avaient un cadre | `.resultat .resultat-menu .btn` sans cadre ; cadre rendu sur `[aria-selected="true"]` / `.resultat-apercu` |
| Pied d'aperçu (chemin mono + « Ouvrir ») | présent en bas du volet | pied masqué (`hidden`) ; les `data-testid="details-recherche-chemin"` et `"…-ouvrir"` restent dans le DOM pour les parcours |
| Aperçu sur toute la hauteur, sans cadre fermé | volet arrêté avant le bas, marge droite | volet étiré (`height: 100%`), composition pleine largeur jusqu'au bord droit et au bas de page, sans bord arrondi |
| Compteurs / nombre de résultats | données différentes de la maquette | non forcés (écart de données assumé) |
| Icônes Accueil / Workflows | — | non touchées : traitées par le lot `v5-fin-documents` (consigne du pilote) |

### Partages — avant / après

| Écart du verdict | Avant | Après |
|---|---|---|
| Liste vide | l'état vide est conservé (vraie absence de partages) ; le jeu de test sème 6 partages avec moi, 4 par moi et 2 liens publics | état vide aligné : une ligne centrée, tableau pleine largeur ; les trois onglets restent peuplés après `preparer-ecrans.php` |
| Cadre arrondi autour du tableau, en-têtes blancs | `<section class="carte card">` + `table-responsive` | `section.partages-tableau` sans bord ni rayon, pleine largeur ; en-têtes sur `--colorNeutralBackground3` |
| Sous-titre de ligne = chemin de fichier | `Partages › Demo › Contrat_de_bail.pdf` | `Documents › Partages › Demo` : chemin des dossiers, jamais le nom du fichier (calculé dans `Module::donneesPartages`) |
| Pastilles rondes colorées avec initiales | fonds pastel `…Background2` avec texte blanc peu lisible | fonds d'accent `…BorderActive` et texte `--colorNeutralBackground1`, contraste inverse clair/sombre |
| « Mon droit » codé en dur | toujours « Lecture » | lu dans l'ACL (`DroitsDossiers::autorise` : Contrôle total / Modification / Dépôt / Lecture) ; le compte de test administrateur voit « Contrôle total », ce qui est la donnée réelle |
| Barre de commandes grisée faute de sélection | `opacity: .45` | texte foncé (`opacity: 1`) comme la maquette ; les actions restent inactives tant qu'aucune ligne n'est choisie, et s'activent au clic sur la ligne (règle « l'arrivée repart sans sélection ») |
| Menu « … » de ligne | encadré sur chaque ligne | sans cadre, encadré seulement sur la ligne sélectionnée |
| Titre et onglets plus haut et serrés | espacements de page plus larges | `padding-top: 12px`, `gap: 8px`, onglets collés au titre ; onglet actif gras + soulignement bleu conservé |
| Icône Accueil du rail | — | non touchée : lot `v5-fin-documents` |

### Oracles ajoutés (rouge → vert)

`tests/php/Ui/RecherchePartagesCompositionTest.php` : dix oracles de rendu couvrent les écarts ci-dessus
(absence de titre, route de la puce active, première position de la puce, titre sans `<mark>`, métadonnée
de dossier sans `.pdf`, menu encadré sur la seule ligne sélectionnée, pied d'aperçu masqué + volet étiré,
tableau sans carte et en-têtes clairs, avatars/vignettes d'accent, commandes en texte foncé).
`tests/e2e/listes-v2.spec.ts` vérifie désormais le chemin `2026 › Contrat › Partenaire_Fictif_SA` et
l'absence de `.pdf` dans la métadonnée ; le comportement vérifié (le dossier du document est affiché)
reste le même.

### Portes rejouées

- `php vendor/bin/phpunit tests/php/Ui` : **144 tests, 756 assertions, 5 sautés, OK**.
- `php vendor/bin/phpunit tests/php/Recherche tests/php/EspacePartage` : **43 tests, 227 assertions, OK**.
- `php vendor/bin/phpunit --filter 'AccesBaseUniqueTest|CorbeilleTest'` : **9 tests, 44 assertions, OK**.
- `php vendor/bin/phpstan analyse src/Ui/Module.php --memory-limit=2G` : **0 erreur**.
- Playwright ciblé `listes-v2.spec.ts -g "recherche"` : **1 passed**.
- Vérificateur R1–R13, après `preparer-ecrans.php`, à **1280, 1440 et 1600 px** :
  `/recherche?q=contrat%20maintenance&type=Contrat`, `/partages-avec-moi`,
  `?onglet=par-moi`, `?onglet=liens-publics`, `?partageur=Inconnu` (état vide) → **0 écart** partout.
- Captures lues et comparées : `var/ui/final-rejeu-1280/`, `final-rejeu-1440/`, `final-rejeu-1600/`.
  Recherche : barre en tête, puce `Type : Contrat ✕`, titre bleu sans surlignage, métadonnée à chevrons,
  extrait surligné, menu encadré sur la ligne bleue, aperçu plein cadre jusqu'au bord. Partages : tableau
  pleine largeur sur fond clair, commandes en texte foncé, avatars saturés, sous-titres de dossiers,
  « dans 3 jours » orange, menu de ligne, état vide centré.

### Porte qualité (ECC)

- **Analyse statique** : PHPStan 0 erreur sur le contrôleur modifié ; les gabarits Twig compilent (suite Ui verte).
- **php-reviewer** : `declare(strict_types=1)` conservé, aucun style en ligne, aucune nouvelle couleur
  (jetons Fluent uniquement), aucun `data-testid`, route, `name` de champ ni action POST retiré.
- **security-reviewer** : aucun secret, aucune route ni droit modifié ; `Mon droit` est désormais lu dans
  l'ACL au lieu d'un libellé en dur ; le seed reste borné à `gedv2_test` et au corpus synthétique.
- **silent-failure-hunter** : aucun `catch` muet ajouté ; les erreurs de partages continuent d'être nommées.
- **Zéro suppression** : aucun `DELETE` SQL ajouté dans `src/` ; `Socle\\CorbeilleTest` rejoué vert.
- Aucun `git push` effectué. Commits : `e018021` (Recherche), `2f3d6bf` (Partages).

## Passe 11 (05.12.2026) — trois restes de spécificité CSS fermés

La composition était conforme au vérificateur, mais trois propriétés visibles du verdict restaient perdantes
à l'exécution, sans que le balisage change : les règles du lot étaient écrasées par des sélecteurs plus
spécifiques de Bootstrap / de l'habillage. Mesure `getComputedStyle` sur la route réelle avant correction :

| Écart du verdict | Avant (valeur calculée) | Après | Cause |
|---|---|---|---|
| Partages : « dans 3 jours » en orange | `rgb(36, 36, 36)` (#242424, noir) malgré la classe `expire-proche` | `rgb(196, 53, 1)` (`--colorPaletteDarkOrangeForeground1`) | Bootstrap 5.3 colore chaque cellule par `.table > :not(caption) > * > *` (0,1,1), qui bat `.expire-proche` (0,1,0) |
| Partages : nom en gras | `font-weight: 400` malgré la règle `.partage-nom` | `font-weight: 600` | `.table a { font-weight: 400 }` (0,1,1) bat `.partage-nom` (0,1,0) |
| Recherche : aperçu sans cadre fermé | bordure 1 px sur les quatre côtés (la règle ne surchargeait que `border-left`, `.carte` posait les trois autres) | filet gauche seul ; haut, droite et bas à 0 | `.carte { border: 1px solid }` (0,1,0) restait actif sur les côtés non surchargés |

Correctifs : `.table-partages .expire-proche`, `.table-partages .partage-nom` et `border: 0` puis
`border-left` dans `.volet-details-recherche` (jetons Fluent existants, aucun style en ligne). Commits
`365b160` « ui: partages au modèle SharePoint (R1..R6 à 0) » et `15a52ea`
« ui: recherche au modèle SharePoint (R1..R6 à 0) ».

**Oracles ajoutés (rouge → vert)** dans `tests/php/Ui/RecherchePartagesCompositionTest.php` :
`testLEcheanceProcheResteOrangeDansUneCelluleDeTableau`, `testLeNomDuPartageEstEnGrasMalgréLeLienDeTableau`,
`testLeVoletDApercuNAPasDeCadreFerme`. Écrits d'abord **rouges** (3 échecs, 101 assertions), puis verts.
Aucun test existant modifié ni affaibli ; aucun `data-testid`, route ou `name` touché.

**Portes rejouées**

- `php vendor/bin/phpunit tests/php/Ui` : **147 tests, 759 assertions, 5 sautés, OK**.
- `php vendor/bin/phpunit tests/php/Recherche tests/php/EspacePartage` : **43 tests, 227 assertions, OK**.
- `php vendor/bin/phpunit --filter 'AccesBaseUniqueTest|CorbeilleTest'` : **9 tests, 44 assertions, OK**.
- `php vendor/bin/phpstan analyse tests/php/Ui/RecherchePartagesCompositionTest.php` : **0 erreur**.
- Vérificateur R1–R13, après `preparer-ecrans.php`, à **1280, 1440 et 1600 px** :
  `/recherche?q=contrat%20maintenance&type=Contrat`, `/partages-avec-moi`, `?onglet=par-moi`,
  `?onglet=liens-publics`, `?partageur=Inconnu` (état vide) → **0 écart partout**.
- Captures lues et comparées à `captures/Recherche.png` et `captures/Partages.png`
  (`var/ui/passe11b-1280/`, `passe11b-1440/`, `passe11b-1600/`) : noms de partages en gras, échéance
  « dans 3 jours » orange, tableau sans cadre ; aperçu de recherche ouvert jusqu'au bord, sans pied.
  Seuls les chiffres, noms et droits diffèrent (données réelles du corpus synthétique et ACL du compte).

**Porte qualité (ECC)** : aucun SQL, aucune route, aucun droit, aucun secret, aucun `catch` muet ajouté ;
aucun `DELETE` dans `src/` ; seules deux feuilles de style et trois oracles de rendu changent.
Aucun `git push` effectué.

## Passe 12 (05.12.2026) — rejeu de contrôle, aucun élément restant

La cible du verdict était déjà commitée à l'ouverture de cette passe (branche
`ged/v5-fin2-recherche-partages`, HEAD `fe33f46`). Le rejeu complet n'a révélé **aucun écart d'écran** :
aucun gabarit, script, style, route ni test n'a été modifié. Seul ce rapport change.

**Rejeu de la boucle courte** (`preparer-ecrans.php` sur `gedv2_test`, serveur `127.0.0.1:8871`,
`tools/ui/verifier-ecrans.mjs`, R1 à R13) :

| Route | 1280 px | 1440 px | 1600 px |
|---|---|---|---|
| `/recherche?q=contrat%20maintenance&type=Contrat` | 0 | 0 | 0 |
| `/partages-avec-moi` | 0 | 0 | 0 |
| `/partages-avec-moi?onglet=par-moi` | 0 | 0 | — |
| `/partages-avec-moi?onglet=liens-publics` | 0 | 0 | — |
| `/partages-avec-moi?partageur=Inconnu` (état vide) | 0 | — | — |

Captures lues et comparées à `maquettes-kged/captures/Recherche.png` et `Partages.png`
(`var/ui/passe12-1280/`, `passe12-1440/`, `passe12-1600/`) :

- **Recherche** : pas de titre ni de sous-titre, la barre ouvre la zone de contenu ; puce active
  `Type : Contrat ✕` en première position, fond bleu clair et bordure bleue ; filtres à flèche pleine
  (`Émetteur ▾`, `Date ▾`, `Dossier ▾`, `Étiquettes ▾`, `Statut ▾`, `Pertinence ▾`) ; titres de résultats
  bleus sans surlignage, extrait seul surligné ; métadonnée `Type · Émetteur · date · Documents › …`
  sans nom de fichier ; pas de barre verticale devant l'extrait ; « … » encadré sur la seule ligne
  sélectionnée ; aperçu plein cadre jusqu'en bas, sans pied. Seuls les compteurs et le nombre de
  résultats diffèrent (2 au lieu de 23, données réelles ; non forcé, comme décidé).
- **Partagés** : titre seul et onglets serrés ; onglet actif gras souligné de bleu, compteurs réels
  `(6)`, `(4)`, `(2)` ; barre de commandes en texte foncé ; tableau pleine largeur, sans carte ni bord
  arrondi, en-têtes sur fond clair ; six lignes avec nom en gras, sous-titre de dossier, pastille
  d'initiales colorée, date, `Mon droit` lu dans l'ACL et `Expire` (« dans 3 jours » orange, sinon `—`) ;
  menu `…` par ligne ; état vide filtré sur une ligne centrée. Les icônes du rail ne sont pas touchées
  (lot `v5-fin-documents`, consigne du pilote).

**Portes rejouées**

- `php vendor/bin/phpunit tests/php/Ui` : **147 tests, 759 assertions, 5 sautés, OK**.
- `php vendor/bin/phpunit tests/php/Recherche tests/php/EspacePartage` : **43 tests, 227 assertions, OK**.
- `php vendor/bin/phpunit --filter 'AccesBaseUniqueTest|CorbeilleTest'` : **9 tests, 44 assertions, OK**.
- `php vendor/bin/phpstan analyse src/Ui/Module.php src/Ui/Ecrans.php tests/php/Ui/RecherchePartagesCompositionTest.php` :
  **0 erreur**.
- Aucun test affaibli, aucun `data-testid`, route, `name` de champ ni action POST modifié ; aucun
  `DELETE` SQL ajouté dans `src/` ; aucun `git push` effectué.

**Porte qualité (ECC)** : aucun code produit modifié cette passe ; la revue des passes 10 et 11 reste
valable et le rejeu la confirme (aucune erreur console, aucun 500, aucune attente persistante). Le seul
changement est ce rapport.

## Passe 13 (05.12.2026) — continuation, rejeu et clôture

La cible du verdict était déjà commitée à l'ouverture de cette passe (HEAD `d60b679`, branche
`ged/v5-fin2-recherche-partages`, arbre propre). Aucun gabarit, script d'écran, style, route ni
test n'a été modifié : tous les écarts du verdict sont déjà fermés, rien ne restait à composer.

**Rejeu de la boucle courte** (`preparer-ecrans.php` sur `gedv2_test`, serveur `127.0.0.1:8871`,
`tools/ui/verifier-ecrans.mjs`, R1 à R13) :

| Route | 1280 px | 1440 px |
|---|---|---|
| `/recherche?q=contrat%20maintenance&type=Contrat` | 0 | 0 |
| `/partages-avec-moi` | 0 | 0 |
| `/partages-avec-moi?onglet=par-moi` | 0 | 0 |
| `/partages-avec-moi?onglet=liens-publics` | 0 | 0 |
| `/partages-avec-moi?partageur=Inconnu` (état vide) | 0 | 0 |

Captures lues et comparées à `maquettes-kged/captures/Recherche.png` et `Partages.png`
(`var/ui/passe13-1280/`, `passe13-1440/`) : la structure, l'ordre et les libellés correspondent.

- **Recherche** : barre qui ouvre la zone de contenu, puce active `Type : Contrat ✕` en première
  position, filtres à flèche pleine, résultats avec vignette d'accent, titre bleu sans surlignage,
  métadonnée à chevrons sans nom de fichier, extrait seul surligné, `…` encadré sur la seule ligne
  sélectionnée ; volet d'aperçu à filet gauche seul, étiré jusqu'au bord droit et au bas de page
  (mesuré : `y=160 → bottom=900`, largeur jusqu'à 1440), pied masqué. Le second résultat du jeu de
  test n'a ni émetteur ni date : donnée du corpus, non forcée (consigne du pilote).
- **Partagés** : titre seul, onglets serrés et peuplés (6 / 4 / 2 par les requêtes), commandes en
  texte foncé, tableau pleine largeur sans carte, en-têtes sur fond clair, six lignes avec nom en
  gras, sous-titre de dossier, pastille d'initiales, date, droit lu dans l'ACL, « dans 3 jours »
  orange, menu de ligne ; état vide filtré centré sur toute la largeur.

**Portes rejouées**

- `php vendor/bin/phpunit tests/php/Ui tests/php/Recherche tests/php/EspacePartage` :
  **190 tests, 986 assertions, 5 sautés, OK**.
- `php vendor/bin/phpunit --filter 'AccesBaseUniqueTest|CorbeilleTest'` : **9 tests, 44 assertions, OK**.
- `php vendor/bin/phpstan analyse src/Ui/Module.php src/Ui/Ecrans.php tests/php/Ui/RecherchePartagesCompositionTest.php`
  : **0 erreur**.
- Aucun test affaibli, aucun `data-testid`, route, `name` de champ ni action POST modifié ; aucun
  `DELETE` SQL ajouté dans `src/` par le lot ; aucun `git push` effectué.

**Porte qualité (ECC)** : aucun code produit modifié cette passe ; la revue des passes 10 et 11
reste valable et le rejeu la confirme (aucune erreur console, aucun 500, aucune attente
persistante). Le seul changement de cette passe est ce rapport.

ETAT: fini
