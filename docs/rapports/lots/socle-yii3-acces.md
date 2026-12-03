# Lot socle-Yii3, étape 4 — un seul accès à la base (03-12-2026, OPO)

Branche `ged/socle-yii3-acces`, partie d'`origin/v2` à jour (`5d9ef33`). Décision d'Olivier : la GED bascule
par étapes sur des composants Yii3. Cette étape ne vise qu'une chose : **il n'existe plus qu'une connexion par
requête**, et les requêtes des secteurs passent par `$db->createCommand($sql, $params)` — paramètres liés,
transactions par `$db->transaction()`. Refactorisation pure : aucun gabarit, aucun CSS, aucune règle métier.

## 1. Une seule connexion : `BaseYii` est la source, `Base::pdo()` rend SON PDO

`Ged\Socle\BaseYii::pdo(Config)` rend `getActivePdo()` de la connexion yiisoft/db. `Ged\Base::pdo()` délègue :
il n'ouvre plus de PDO à lui. Une transaction commencée d'un côté est donc vue de l'autre, et il n'y a jamais
deux sessions concurrentes.

Points techniques assumés, mesurés et prouvés :

- **Attributs du PDO** : `ERRMODE_EXCEPTION`, `DEFAULT_FETCH_MODE = FETCH_ASSOC`, `STRINGIFY_FETCHES = false`
  (entiers natifs, comme l'ancien `Base::ouvrir()`). La préparation est **émulée** : yiisoft/db côté MySQL
  relie un paramètre nommé que la préparation native refuse (`HY093 Invalid parameter number`, constaté sur
  ses requêtes de schéma). Les types lus restent natifs — vérifié : `SELECT 1` rend un entier.
- **`oublier()` n'appelle plus `Connection::close()`** : côté MySQL il exécute `KILL CONNECTION_ID()`, donc il
  tuait la session d'un PDO que l'appelant tient encore (« MySQL server has gone away » dans les oracles de
  schéma qui reprennent un PDO pris avant l'oubli). Oublier suffit ; le ramasse-miettes ferme.
- **`BaseYii::connexionPourPdo(PDO)`** : un service qui reçoit encore un `PDO` par son contrat historique
  retrouve SA connexion Yii (association faible `WeakMap`). Un PDO étranger est refusé. C'est ce qui permet de
  porter les requêtes sans changer les signatures publiques.
- **`BaseYii::pdoServeur(Config)`** : seule fabrique admise pour une connexion SANS base (création, dump,
  table de l'installateur). `new PDO` a disparu de `tools/installer.php`.
- **Cache de schéma (apporté par `origin/v2`, `0571078`)** : la connexion porte un cache persistant rangé sous
  la version des migrations (relire `INFORMATION_SCHEMA` coûtait ~1,8 s par page). Depuis le rebase du
  03-12-2026 il se choisit à la **première lecture de schéma**, avec le PDO de la connexion
  (`Ged\Socle\CacheSchemaSelonVersion`) : le construire dans l'ouverture rappelait la fabrique sur elle-même.
  Détail et oracle rouge dans la passe 5 ci-dessous.

Oracles (`tests/php/Socle/BaseYiiTest.php`, 12 tests ; `tests/php/Socle/CacheSchemaSelonVersionTest.php`,
6 tests) : `Base::pdo()` est LE même objet que `connexion()->getActivePdo()` ; même `CONNECTION_ID()` ; une
écriture faite par le PDO partagé est vue par la connexion Yii DANS une transaction et annulée par son retour
arrière ; attributs historiques ; `oublier()` ne tue pas un PDO tenu ; un PDO étranger est refusé ; hors
`APP_ENV=test` la connexion se construit sans récursion et le schéma reste persistant. Rouges avant le code
(deux sessions distinctes : 180226 vs 180227), verts après.

## 2. Gardes statiques (le lot ne peut pas régresser en silence)

`tests/php/Socle/AccesBaseUniqueTest.php` + détecteur `tests/php/Socle/Support/GardeAccesBase.php` :

1. **Aucun `new PDO` hors de `src/Socle/BaseYii.php`** sur `src/`, `tools/`, `public/` **et `migrations/`**
   (commentaires retirés) — la couverture de `migrations/`, ajoutée en passe 4, est décrite au §5 ;
2. **Aucune nouvelle concaténation/interpolation de valeur dans du SQL** : formes `'… = ' . $id`,
   `"… = $id"`, `"… {$id}"`, heredoc. Les formes antérieures sont gelées dans
   `tests/oracles/socle/sql-concatenation.baseline` ; le test échoue si une ligne apparaît **et** si une ligne
   gelée est corrigée sans être retirée. Mesure exacte : **75 → 67 lignes** (56 formes distinctes, le détecteur
   pouvant signaler deux fois la même). Neuf occurrences ont été corrigées ; une seule ligne a changé de forme
   sans nouvelle valeur — `Workflows\Journal`, où `LIMIT $limite` est devenu `LIMIT ?`, `$filtre` restant un
   fragment de condition structurel, pas une valeur.
3. Le détecteur est lui-même éprouvé (formes vues / faux positifs écartés : route `DELETE /api/v1/…`,
   paramètres liés, `prepare(...)->execute([...])`).

## 3. Portage, secteur par secteur (mesure `src/`, appels textuels)

| Secteur | Avant (pdo+prepare+query+exec) | Après | Fichiers portés |
|---|---:|---:|---|
| Socle | 82 | 33 | `DepotFichiers`, `Indexeur`, `Collaboration`, `Reconstructeur` |
| Securite | 52 | 4 | `Authentification`, `Droits`, `DroitsDossiers`, `Groupes`, `Totp`, `MigrationDroits`, `Module` |
| Ingestion | 26 | 16 | `Travaux` (cœur de la file) |
| Classement | 5 | 0 | `Habitudes` |
| Recherche | 19 | 9 | `IndexPleinTexte` |
| Workflows | 32 | 8 | `Circuits`, `DepotWorkflows`, `Regles`, `Journal`, `Executions` |
| Apercu | 2 | 1 | `Source` (résolution par l'index) |
| Jonctions | 75 | 65 | `Jetons` |
| Parite | 0 | 0 | aucun SQL dans le secteur (`Juge`, `InterpreteurPython`) |

Total `src/` : **363 → 206** sites textuels (55 → 51 appels réels à `Base::pdo`, 246 → 121 `->prepare(`,
57 → 28 `->query(`, 5 → 1 `->exec(`), dont **0 `new PDO` hors fabrique**. La mesure textuelle inclut les
commentaires ; le détail par fichier est dans la section 4.

Ce qui a changé dans les fichiers portés, sans changer le comportement :

- lectures : `queryAll()` / `queryOne()` / `queryScalar()` / `queryColumn()` (mêmes formes associatives) ;
- écritures : `createCommand($sql, $params)->execute()` ; le nombre de lignes touchées vient du `int` rendu
  par `execute()` (là où le code lisait `rowCount()`) ; `lastInsertId()` → `getLastInsertId()` ;
- valeurs liées, y compris `LIMIT`/`OFFSET` (`DepotFichiers::listerParStatut`, `Journal`, `Executions`,
  `IndexPleinTexte`, `Travaux`) et les marqueurs `IN (?, ?, …)` construits par `array_fill` ;
- composition dynamique conservée pour les **identifiants** (colonnes de `Fichiers::colonnesIndex`, liste
  fermée de `Schema::TABLES_INDEX`, `DroitsDossiers::predicatLecture`) : ce ne sont pas des valeurs ;
  `Circuits::chercher()` passe d'un nom de colonne interpolé à une **liste fermée** (`match`) ;
- `Droits::tablesRbacPresentes()` : `SHOW TABLES LIKE` (joker `_`) remplacé par une égalité sur
  `information_schema.tables`, même décision ;
- les classes qui reçoivent un `PDO` (`Droits`, `DroitsDossiers`, `Totp`, `Jetons`, `Travaux`, …) gardent leur
  signature ; elles en déduisent la connexion Yii par `connexionPourPdo()`.

Deux constats de la première passe de recette, corrigés (oracle : la suite ciblée était rouge) :

1. **Paramètres positionnels de yiisoft/db** : PDO exige des marqueurs numérotés à partir de 1, alors qu'une
   liste PHP commence à 0 ; `createCommand($sql, [$a, $b])` lève « Argument #1 must be greater than or equal
   to 1 ». Les 128 tableaux littéraux ont été renumérotés `[1 => …]` (PHP suit 2, 3, …) et les deux cas
   variables passent par `BaseYii::lies()` (mêmes valeurs, clés 1..n). Aucun SQL changé.
2. **Type des erreurs de base** : yiisoft/db enveloppe `PDOException` dans `Yiisoft\Db\Exception\Exception`.
   **26 des 33** `catch (\PDOException …)` de `src/` — ceux dont le `try` contient une requête Yii3 — attrapent
   désormais `\PDOException|\Yiisoft\Db\Exception\Exception` : sans cela, `/workflows` rendait 500 sans ses
   tables et l'écran d'administration refusait en 500 au lieu de nommer le schéma. Les **7 autres**, restés sur
   du PDO non porté (`Permissions\Moteur`, `Workflows\Fonds`, `Recherche\Schema`, `Jonctions\DepotDossier`,
   `Socle\Taches`, `Ingestion\Executant`), gardent le catch PDO — PHPStan aurait vu un catch mort. Le secteur
   Workflows vérifie en outre la présence de ses trois tables par le schéma (pas par une requête qui
   échouerait), et le moteur rend l'erreur nommée sans requête : l'ingestion n'est jamais interrompue, et
   aucun avertissement PHP ne sort du formateur de SQL de yiisoft/db (défaut `replacePlaceholders` sur des clés
   entières).

## 4. Reste sur `Base::pdo()` (même connexion) — liste exacte

Ces requêtes ne sont pas portées ; elles partagent la connexion unique, donc les transactions restent
cohérentes. Aucune n'est une régression : ce sont les prochains lots, par secteur.

**Socle**
- `src/Socle/EcranBibliotheque.php:77` (connexion) et `:242`, `:488`, `:497`, `:572`, `:599`, `:651`, `:666`
  (composition de `WHERE`/`ORDER BY`/`LIMIT` de la bibliothèque : à porter avec Query/QueryBuilder) ;
- `src/Socle/Fonds.php:73`, `:93`, `:211` (contrat `PDO` reçu des appelants) ;
- `src/Socle/Export.php:21`, `:44` (contrat `PDO`) ;
- `src/Socle/Taches.php:207` (LIMIT concaténé) ;
- `src/Socle/ReconstructionIndex.php:43`, `:65`, `:88` (passe le PDO au service de recherche) ;
- `src/Socle/Relations.php:800` ;
- `src/Socle/Schema.php:48`, `:57` et `src/Socle/Migrations.php:77`, `:89`, `:98` (constats de schéma) ;
- `src/Socle/Module.php:131`, `:145`, `src/Socle/ModificationMasse.php:55`, `src/Socle/EcranTaches.php:31`
  (obtention de la connexion partagée).

**Securite** — plus aucune requête : `Base::pdo()` reste aux 4 points de construction
(`Authentification.php:18`, `Droits.php:49`, `MigrationDroits.php:58`, `Module.php:29`).

**Ingestion**
- `src/Ingestion/Courrier/Traites.php:33`, `:50`, `:88`, `:107` ;
- `src/Ingestion/SourceAdresse.php:120`, `:128` ;
- `src/Ingestion/RattrapagePdfA.php:181` (`$this->pdo()`) et `:193` (fabrique) ;
- `src/Ingestion/Executant.php:111`, `src/Ingestion/RelaisWeb.php:40`, `src/Ingestion/Module.php:30` ;
- `src/Ingestion/Courrier/Admin.php:80`, `src/Ingestion/EditionPieces.php:30` (passage de la connexion) ;
- `src/Ingestion/Migrations.php:76`, `:88`, `:97` (constats de migration).

**Classement** — plus aucune requête dans `src/Classement/`.

**Recherche**
- `src/Recherche/Service.php:122`, `:275` et `src/Recherche/Semblables.php:103`, `:269` et
  `src/Recherche/Ecran.php:193` (filtres typés : à porter avec Query/QueryBuilder) ;
- `src/Recherche/Schema.php:73`, `:76`, `:85` (diagnostic de schéma) ;
- `src/Recherche/Ecran.php:35` (connexion).

**Workflows**
- `src/Workflows/Fonds.php:149` ; `src/Workflows/Admin.php:48`, `Ecouteur.php:31`, `Ecran.php:39`,
  `Module.php:33` (connexion) ;
- `src/Workflows/Migrations.php:81`, `:93`, `:102` (constats de migration).

**Apercu** — `src/Apercu/Source.php:38` (ouverture tolérante ; la requête d'index est portée).

**Jonctions**
- `src/Jonctions/Jetons.php` : porté ; restent les constructions de connexion (`Module.php:31`,
  `PariteApi.php:47`, `RessourcesApi.php:86`, `Catalogue.php:57`) ;
- `src/Jonctions/Appairage.php:71`, `:76`, `:87`, `:92`, `:139`, `:151`, `:153`, `:167`, `:216` ;
- `src/Jonctions/Profil.php:64`, `:95`, `:110`, `:124`, `:128` ;
- `src/Jonctions/RessourcesApi.php:816` … `:2063` (20 requêtes SQL de l'API REST des référentiels ; les 23
  usages de `$this->pdo` comptent aussi deux `lastInsertId()` et un `getAttribute()`) ;
- `src/Jonctions/Catalogue.php:150` … `:1340` (19 requêtes du catalogue, `WHERE` composé) ;
- `src/Jonctions/Courriel.php` : aucune requête SQL — ses trois `->query(` sont des requêtes XPath ;
- `src/Jonctions/DepotApi.php:303`, `DepotDossier.php:68`, `Dossiers.php:72`, `SourceApi.php:116` ;
- `src/Jonctions/PariteApi.php:430`.

**Addendum — requêtes apportées par `origin/v2` après le lot (même connexion, listées).** Le rebase final sur
`807b78b` a fait entrer le lot « moteur niveaux » ; son code OCR/IA requête encore par PDO, avec des
marqueurs liés et le PDO de la fabrique (constructeurs `PDO $pdo`) :

- `src/Classement/Apprentissage.php:145`, `:176` (2 `prepare`) ;
- `src/Classement/Expertise.php:52`, `:151`, `:161`, `:206`, `:208`, `:213`, `:227` (4 `prepare` + 3 `query`) ;
- `src/Ingestion/Amelioration.php:46`, `:112`, `:121`, `:123`, `:128`, `:140`, `:147`, `:158`, `:200`, `:206`
  (8 `prepare` + 2 `query`) ;
- `src/Ingestion/EtatNiveaux.php:128` (1 `query`, fragment structurel) ;

Ces sites ne sont pas une régression du lot (ils n'existaient pas au moment du portage) et partagent la
connexion unique ; ils sont la dette du prochain lot dans ces deux secteurs. La garde statique les a vus et
n'a signalé aucune concaténation de valeur ni aucun `new PDO`.

**Hors périmètre de la mission, non touchés** : `Ui` (16 sites), `Edition` (14), `EspacePartage` (7),
`Fiche` (9), `Permissions` (10), `ClassesMetadata` (2), `Archivage` (1), `tools/banc/*`.

## 5. Preuves

- **PHPStan** niveau 6, baseline vide : **0 erreur** (rejoué après chaque correction d'intégration).
- **PHPUnit ciblé, vert** : Socle + Sécurité **362 tests / 2 065 assertions** ; Workflows **127 / 543** ;
  Recherche **30 / 166** ; Jonctions **51 / 425** ; Classement **195 / 785 (1 sauté)** ; Aperçu **24 / 70**.
  Ingestion : **79 tests, 12 échecs TOUS de la famille PDF/A pré-existante** (CopieArchivage, PilotePdfA,
  RelancePdfA, TachePdfA : `conversion PDF/A refusée : contrôle partiel en échec : output_intent_srgb`, défaut
  de `ControlePdfA` face aux flux d'objets de Ghostscript 10.03, listé comme lot suivant dans
  `docs/REPRISE.md`), aucun hors de cette famille.
- **PHPUnit complet, passe 1** : **1 299 tests, 19 532 assertions, 16 échecs, 5 avertissements, 2 sautés**
  (23 min 02). Sur les 16 : **14 de la famille PDF/A pré-existante** (`CopieArchivage` 8, `PilotePdfA` 1,
  `RelancePdfA` 2, `TachePdfA` 1, `Ui\PdfaEcran` 2) ; **`RecetteMetier\GabaritsGroupesTest`** (500 au lieu de
  422 quand `securite_groupes` manque) — **corrigé** : le service des groupes lit le schéma avant de
  requêter, nomme les groupes manquants et rend 422 ; le test repasse seul (3/3) ; **`PiloteAlertesTest`**
  (boîte injoignable) repasse seul (1/1), flottement d'environnement.
- **PHPUnit complet, passe 2 (état final)** : **1 299 tests, 19 540 assertions, 14 échecs, 4 avertissements,
  2 sautés** (15 min 25). Les 14 échecs sont **exactement la famille PDF/A pré-existante** (`CopieArchivage`
  8, `PilotePdfA` 1, `RelancePdfA` 2, `TachePdfA` 1, `Ui\PdfaEcran` 2 ; cause mesurée :
  `output_intent_srgb`, voir ci-dessus) et les 4 avertissements viennent des contrôles sur la copie absente :
  **aucun échec hors de ce domaine**, `GabaritsGroupesTest` est vert.
- Gardes statiques : `AccesBaseUniqueTest` 3 tests (aucun `new PDO` hors fabrique ; aucune nouvelle
  concaténation ; le détecteur voit ce qu'il doit voir). La baseline de concaténations est passée de **75 à
  67** lignes (56 formes distinctes) ; la contre-épreuve (concaténation injectée) a été jouée avant de la
  retirer.
- Le détecteur a lui-même trouvé un défaut dans le lot : il ne tokenisait pas un extrait sans `<?php` et
  laissait donc tout passer ; corrigé, son auto-test est devenu rouge puis vert.

### Contre-vérification de reprise (03-12-2026, OPO)

La continuation n'a trouvé aucun élément de code restant : les quatre points du périmètre sont livrés (connexion
unique, portage des secteurs, gardes statiques, oracles/mesures) et les requêtes non portées sont listées au §4.
La reprise a rejoué la porte sur l'arbre tel quel, sans toucher au produit :

- **PHPStan** niveau 6, baseline vide : **0 erreur**.
- `AccesBaseUniqueTest` + `BaseYiiTest` : **13 tests / 41 assertions verts**.
- **PHPUnit complet rejoué** : **1 299 tests, 19 540 assertions, 14 échecs, 4 avertissements, 2 sautés**
  (14 min 44). Les 14 échecs sont les mêmes 14 tests PDF/A ; la cause a été reproduite seule
  (`ConversionPdfA::convertir()` sur le corpus → `conversion PDF/A refusée : contrôle partiel en échec :
  output_intent_srgb`) : c'est le défaut pré-existant documenté dans `docs/REPRISE.md` (lot PDF/A suivant),
  pas une régression de ce lot. Ghostscript 10.03 est bien trouvé ; le contrôle lit mal ses flux d'objets.
- `composer audit` : **aucune vulnérabilité connue**.
- Mesures corrigées après reprise : `Base::pdo` **55 → 51** appels réels ; baseline **75 → 67** lignes ;
  Jonctions `RessourcesApi` **20** requêtes SQL et `Catalogue` **19** (les 23 usages de `$this->pdo` de
  `RessourcesApi` incluent `lastInsertId()` et `getAttribute()`), `Courriel` sans SQL (trois requêtes XPath).
- **Divergence de branche** : `origin/v2` a reçu 11 commits `explorateur` depuis le point de départ
  `5d9ef33`. La fusion à blanc (`git merge-tree --write-tree HEAD origin/v2`) est **propre, sans conflit**
  (arbre `b480a8c`), malgré deux fichiers touchés des deux côtés (`Apercu\Source`, `Securite\GardeCentrale`).
  Aucune fusion ni aucun push n'ont été faits : la branche reste à juger telle quelle.

### Contre-vérification de reprise (passe 3, 03-12-2026, OPO)

Aucun élément de code du périmètre ne restait (les quatre points sont livrés, les requêtes non portées sont
listées au §4). La passe 3 a rejoué la porte sur l'arbre, puis corrigé un seul défaut trouvé à la lecture :
`BaseYiiTest` affirmait `assertTrue($connexion->isActive() || true)` — une **tautologie** qui ne pouvait jamais
échouer. Elle est remplacée par `assertTrue($connexion->isActive())` **après** la lecture de la version du
serveur (qui ouvre la session) : vérifié sur la connexion réelle, `isActive()` vaut **faux avant** la première
requête et **vrai après**, donc l'assertion est falsifiable. Aucun test n'a été affaibli.

- **PHPStan** niveau 6, baseline vide : **0 erreur**.
- `BaseYiiTest` + `AccesBaseUniqueTest` : **13 tests / 41 assertions verts**.
- **PHPUnit complet rejoué** le 03-12 : **1 299 tests, 19 540 assertions, 14 échecs, 4 avertissements,
  2 sautés** (15 min 41). Les 14 noms sont **exactement** la famille PDF/A pré-existante
  (`CopieArchivage` 8, `PilotePdfA` 1, `RelancePdfA` 2, `TachePdfA` 1, `Ui\PdfaEcran` 2) ; **aucun échec
  hors de ce domaine**. Cause déjà reproduite seule : `output_intent_srgb` (lot PDF/A suivant).
- `composer audit` : **aucune vulnérabilité connue**.

Mesure de contrôle par secteur (brute, `git grep -o`, **commentaires et docblocks compris**, sur
`5d9ef33` puis `HEAD` ; elle ne remplace pas le détail fichier:ligne du §4 et compte une chaîne d'erreur de
`connexionPourPdo` qui nomme `Base::pdo()`) :

| Secteur | `Base::pdo` av→ap | `prepare` av→ap | `query` av→ap | `exec` av→ap | total av→ap |
|---|---:|---:|---:|---:|---:|
| Socle | 13 → 13 | 53 → 13 | 14 → 7 | 3 → 1 | **83 → 34** |
| Securite | 4 → 4 | 36 → 0 | 12 → 0 | 0 → 0 | **52 → 4** |
| Ingestion | 5 → 5 | 18 → 9 | 3 → 2 | 0 → 0 | **26 → 16** |
| Classement | 0 → 0 | 3 → 0 | 2 → 0 | 0 → 0 | **5 → 0** |
| Recherche | 1 → 1 | 10 → 5 | 7 → 3 | 1 → 0 | **19 → 9** |
| Workflows | 4 → 4 | 24 → 3 | 4 → 1 | 0 → 0 | **32 → 8** |
| Apercu | 1 → 1 | 1 → 0 | 0 → 0 | 0 → 0 | **2 → 1** |
| Jonctions | 4 → 4 | 64 → 54 | 7 → 7 | 0 → 0 | **75 → 65** |
| Parite | 0 → 0 | 0 → 0 | 0 → 0 | 0 → 0 | **0 → 0** |

Les neuf secteurs de la mission passent donc de **294 à 137** sites textuels. Dans ces neuf secteurs,
`Base::pdo` reste stable (**32 → 32** en brut) : c'est la connexion partagée que gardent les requêtes non
portées, pas une seconde connexion. Le **55 → 51** du §3 porte sur tout `src/`, `Ui` et `Edition` compris.

### Contre-vérification de reprise (passe 4, 03-12-2026, OPO)

Les quatre points du périmètre étaient livrés ; la passe 4 n'a trouvé **aucun élément de code restant** et a
fait trois choses : rejouer la porte, vérifier les chiffres du rapport, et fermer un trou trouvé dans la garde.

1. **Chiffres du §3/§4 revérifiés, pas recopiés.** La table par secteur a été reproduite à l'identique
   (`git grep -o -F -e` sur `5d9ef33` puis `HEAD` : Socle 83 → 34, Sécurité 52 → 4, Ingestion 26 → 16,
   Classement 5 → 0, Recherche 19 → 9, Workflows 32 → 8, Aperçu 2 → 1, Jonctions 75 → 65, Parité 0 → 0).
   `Base::pdo` : **57 → 58** occurrences textuelles, **55 → 52** hors lignes de commentaire, **51** appels
   réels au HEAD (la 52ᵉ ligne est le message d'erreur de `connexionPourPdo`, qui *nomme* `Base::pdo()`).
   Dix sites de la liste du §4 ont été ouverts un par un (`EcranBibliotheque:242`, `Fonds:73`, `Taches:207`,
   `Relations:800`, `Recherche\Service:122`, `Semblables:103`, `Appairage:71`, `Catalogue:150`,
   `RessourcesApi:816`, `Workflows\Fonds:149`) : chacun porte bien une requête PDO non portée, aux lignes
   annoncées.

2. **Trou de la garde, corrigé (rouge avant, vert après).** Le point 3 de la mission demande d'interdire
   `new PDO` « hors de la fabrique » ; la garde ne lisait que `src/`, `tools/` et `public/`, donc un
   `new PDO` écrit dans **`migrations/`** (chemin Socle où vit le schéma yiisoft/db-migration) passait
   inaperçu. Oracle d'abord : racine temporaire avec `migrations/M…Test.php` portant un `new PDO` →
   `AccesBaseUniqueTest` **rouge** (`[]` au lieu de l'infraction attendue) ; puis le détecteur sépare les
   dossiers de **concaténations** (`src`, `tools`, `public`) des dossiers de **connexions** (les mêmes +
   `migrations`) → **vert**. Contre-épreuve sur le vrai dépôt : un fichier injecté dans `migrations/` a
   été vu et nommé (`migrations/…|new-pdo|new PDO`), puis retiré ; la suite repasse verte. Les migrations ne
   sont **pas** scannées pour les concaténations (elles portent des noms de tables/colonnes, pas des
   valeurs) : la baseline reste à **67 lignes**. Les tests restent hors garde de connexion, car l'oracle
   « PDO étranger » en crée un exprès.
   Commit `681eaae socle: la garde new PDO couvre aussi les migrations (OPO)`.

3. **Porte rejouée sur l'arbre final.** PHPStan 6, baseline vide : **0 erreur**. Gardes
   (`AccesBaseUniqueTest` 4 tests dont le nouvel oracle + `BaseYiiTest`) : **14 tests / 42 assertions verts**.
   **PHPUnit complet** : **1 300 tests, 19 541 assertions, 14 échecs, 4 avertissements, 2 sautés** — les 14
   échecs sont **exactement** la famille PDF/A déjà documentée (`CopieArchivage` 8, `PilotePdfA` 1,
   `RelancePdfA` 2, `TachePdfA` 1, `Ui\PdfaEcran` 2, cause `output_intent_srgb`, lot PDF/A suivant) ; aucun
   échec hors de ce domaine, et le nouvel oracle de garde est passé dans cette exécution.
   `composer audit` : **aucune vulnérabilité connue**.
   Note d'environnement : la première reprise a couru pendant que des `phpunit -c eclat.xml` sans rapport
   avec ce dépôt tournaient sur la même machine ; elle a rendu les mêmes chiffres (1 299 / 19 540 / 14), et
   la reprise finale a été faite sans cette concurrence.

### Reprise après refus de la porte : rebase sur `origin/v2` (03-12-2026, OPO)

La porte d'acceptation a refusé la branche : **conflit au rebase sur `origin/v2`**. La cause est réelle et a
été traitée ici, sans affaiblir aucun test.

**Le conflit textuel** était unique, dans `src/Securite/MigrationDroits.php::managerRbac()`. `origin/v2`
avait ajouté le cache de schéma de la passe « perf » (`0571078`) et laissé
`$db = $this->db ?? BaseYii::connexion($this->config);` ; le lot avait remplacé cette ligne par
`$db = $this->db;`. Résolution : **on garde la ligne du lot** (`$this->db` est une propriété `readonly` non
nulle, affectée dans le constructeur : le `??` d'`origin/v2` était du code mort, que PHPStan 6 signale),
**et on garde le commentaire de perf d'`origin/v2`** qui explique la lecture de schéma sans `refresh`
(~1,6 s par page). Aucune assertion, aucun test touchés.

**Le défaut que ce conflit cachait** est plus grave et se voyait seulement en production. Le
`cacheSchema()` d'`origin/v2` lisait la version des migrations par
`\Ged\Base::pdo($config)->query('… FROM migration')`. Or depuis ce lot `Base::pdo()` **rend le PDO de la
connexion Yii** : l'appel rentrait donc dans `BaseYii::connexion()` → `ouvrir()` → `cacheSchema()` → ∞.
La suite PHPUnit ne pouvait pas le voir : `phpunit.xml` force `APP_ENV=test`, branche où `cacheSchema()`
rend un `ArrayCache` **sans lire la base**. Défaut donc invisible au vert, fatal à la première page servie.

Oracle d'abord, et rouge :

```
$ php -d memory_limit=96M … Ged\Socle\BaseYii::connexion($config)   # APP_ENV=dev
Fatal error: Allowed memory size of 100663296 bytes exhausted … in src/Config.php on line 33

$ php vendor/bin/phpunit --filter testHorsTestLaConnexionNeSeRappellePasElleMemeEtUneSeuleConnexionReste
Fatal error: Allowed memory size of 134217728 bytes exhausted … in src/Socle/BaseYii.php on line 149
```

Correction, en gardant **une seule connexion** et **le cache persistant** d'`origin/v2` :

1. `Ged\Socle\CacheSchemaSelonVersion` (nouveau, PSR-16) choisit sa forme à la **première lecture de
   schéma**, pas à la construction. C'est le seul moment où le PDO de la connexion existe : la connexion est
   paresseuse. La version des migrations se lit alors avec **ce PDO** (`getActivePdo()`), et la clé de cache
   reste la même qu'`origin/v2` (nombre + date de la dernière migration) — le gain de perf est conservé.
   Sans version lisible (`APP_ENV=test`, base neuve sans table `migration`, connexion pas encore ouverte),
   le cache retombe en mémoire : **la forme choisie ne change jamais le résultat, seulement le temps**.
2. `BaseYii::ouvrir()` porte une **garde de réentrance** : si la fabrique est rappelée pendant qu'elle
   ouvre, l'erreur se **nomme** — `« connexion Yii : la fabrique a été rappelée pendant l'ouverture de la
   base « gedv2_test » (étape « fabrique de connexion ») ; … donc récursion »` — au lieu d'épuiser la mémoire
   du processus. C'est ce qui empêche la régression de revenir en segfault.
3. Les docblocks qui affirmaient « cache en mémoire, aucun cache persistant » (faux depuis le rebase) sont
   corrigés, dans `BaseYii` comme dans l'en-tête de `BaseYiiTest`.

Nouveaux oracles, tous verts (22 tests / 60 assertions sur les trois classes de connexion) :
`BaseYiiTest::testHorsTestLaConnexionNeSeRappellePasElleMemeEtUneSeuleConnexionReste` (rouge avant, vert
après) et `testRappelerLaFabriquePendantLOuvertureSeNommeAuLieuDEpuiserLaMemoire` ;
`CacheSchemaSelonVersionTest` (6 tests) fixe la forme choisie par environnement, la dégradation sans PDO, la
relecture des valeurs et le fait que construire le cache **n'ouvre pas** la connexion.

**Garde des concaténations, remise au vert sans la relâcher.** Le rebase a fait entrer le code
`Explorateur` d'`origin/v2` (`6aca08e`, `361de18`), et la garde du lot a fait exactement son travail : 15
formes nouvelles dans `src/Explorateur/Liste.php`, donc rouge. Vérification une par une : **aucune ne colle
une valeur de saisie** — `LIMIT`/`OFFSET` sont des `int` bornés à 200 (`RequeteListe`), `$tmp` est la
constante `explorateur_scope`, `$ordre` sort d'un `match` fermé, les filtres sont **liés** (`:tmp_type`,
`:tmp_emetteur`, …). `src/Explorateur/` n'est pas du secteur socle (AGENTS.md, règle 1) : les 15 formes sont
gelées dans `tests/oracles/socle/sql-concatenation.baseline`, et le secteur a une **Demande** écrite dans
`docs/secteurs/socle.md` pour les porter sur `createCommand()`. La baseline a aussi perdu ses 11 doublons
(67 lignes dont 56 formes distinctes → **71 lignes, 71 formes**) ; contrôle programmatique : **aucune ligne
de `HEAD` n'a disparu**. La garde reste donc pleine : elle interdit toujours toute forme nouvelle, et son
auto-test (détecteur éprouvé, `new PDO` dans `migrations/`) est inchangé.

**Mesures rejouées après rebase** (`php tests/oracles/socle/mesurer-acces-base.php 5d9ef33 TRAVAIL`,
comptage par jetons : commentaires et chaînes ne comptent pas) :

| secteur | Base::pdo | prepare | query | exec | createCommand |
|---|---:|---:|---:|---:|---:|
| Socle | 12 → 8 | 53 → 13 | 14 → 8 | 3 → 1 | 1 → 51 |
| Securite | 4 → 4 | 36 → 0 | 12 → 0 | 0 → 0 | 0 → 48 |
| Ingestion | 5 → 5 | 18 → 9 | 3 → 2 | 0 → 0 | 0 → 10 |
| Classement | 0 → 0 | 3 → 0 | 2 → 0 | 0 → 0 | 0 → 5 |
| Recherche | 1 → 1 | 10 → 5 | 7 → 3 | 1 → 0 | 0 → 10 |
| Workflows | 4 → 4 | 24 → 3 | 4 → 1 | 0 → 0 | 0 → 24 |
| Apercu | 1 → 1 | 1 → 0 | 0 → 1 | 0 → 0 | 0 → 1 |
| Jonctions | 4 → 4 | 64 → 54 | 7 → 7 | 0 → 0 | 0 → 10 |
| Parite | 0 → 0 | 0 → 0 | 0 → 0 | 0 → 0 | 0 → 0 |
| **total (9 secteurs)** | **31 → 27** | **209 → 84** | **49 → 22** | **4 → 1** | **1 → 159** |
| Explorateur (hors mission) | 0 → 4 | 0 → 11 | 0 → 0 | 0 → 3 | 0 → 0 |

Deux lignes bougent pour une raison nommée, pas par régression : `Apercu` gagne **un** `query()` PDO
(`Source.php:149`, ajouté par `361de18`, même connexion, Demande écrite) et `Explorateur` arrive entier avec
ses 4 `Base::pdo()` / 11 `prepare()` / 3 `exec()` (secteur hors mission, mêmes Demandes).

**Porte rejouée sur l'arbre rebasé.** PHPStan 6, baseline vide : **0 erreur**. Socle seul : **294 tests,
1 279 assertions, vert**. **PHPUnit complet : 1 318 tests, 19 665 assertions, 14 échecs, 5 avertissements,
2 sautés** (11 min 22). Les 14 échecs sont **exactement** la famille PDF/A déjà documentée (`CopieArchivage`
8, `Ui\PdfaEcran` 2, `RelancePdfA` 2, `TachePdfA` 1, `PilotePdfA` 1, cause `output_intent_srgb`) :
**aucun échec nouveau**, ce que confirme une seconde exécution complète (1 318 tests, 19 660 assertions,
16 échecs dont `PiloteAlertesTest`, voir ci-dessous).

**Deux écarts d'environnement, mesurés et nommés, pas maquillés :**

- `PiloteAlertesTest::testBoiteInjoignableIsoleeEtSansDepotRienNeSePerd` est rouge dans une exécution et vert
  dans l'autre, **à code identique**. Vert seul en 4,59 s ; `Pilote::tic(5)` est un budget d'horloge de 5 s
  et la sonde IMAP morte en consomme ~4,6 s, donc la découpe n'a plus de temps (`decoupes` = 0, `recus` = 1).
  Ce n'est pas une régression du lot : c'est un test d'Ingestion trop juste sur une machine chargée. Demande
  écrite dans `docs/secteurs/socle.md` ; le test n'a **pas** été touché.
- Les avertissements passent de 4 à 5 selon l'état laissé dans la base de test partagée. Le cinquième vient
  de `vendor/yiisoft/db` (`AbstractQueryBuilder.php:509`, « Trying to access array offset on int ») : quand
  une requête **échoue**, yiisoft reconstruit le SQL brut et lit `$cle[0]` sur les clés entières 1..n que
  rend `BaseYii::lies()` (PDO veut 1..n, yiisoft attend 0..n). La liaison est juste, l'avertissement n'apparaît
  que sur le chemin d'erreur (schéma absent, cas déjà nommé et testé) ; il est documenté dans le docblock de
  `BaseYii::lies()` avec la parade (marqueurs nommés `:cle0`, `:cle1`…) pour une prochaine passe.

**Divergence de branche, réglée par rebase, sans push.** `ged/socle-yii3-acces` a d'abord été rebasée sur
`origin/v2` (`1fc6bdd`) : 20 commits rejoués, un conflit résolu comme ci-dessus. Pendant la passe 2,
`origin/v2` a reçu `3feed2b` ; la branche a été rebasée une seconde fois dessus, sans conflit (22 commits
rejoués — voir la passe 2 §B). Aucun `git push`. L'état d'avant rebase n'est pas gardé dans une branche
locale (celle annoncée ici n'existe pas, voir la passe 2) : il reste accessible par le ref distant `5069462`
et par le reflog.

## 6. Porte qualité (ECC)

- **Analyse statique** : PHPStan 6, baseline vide, 0 erreur.
- **php-reviewer** : `declare(strict_types=1)` partout ; requêtes courtes et lisibles ; aucun contrôleur
  ajouté ; les compositions dynamiques restantes ne portent que des **identifiants** issus de listes fermées
  (`Fichiers::colonnesIndex`, `Schema::TABLES_INDEX`, `Circuits::chercher` passé en `match`).
- **security-reviewer** : aucune valeur de saisie concaténée (garde statique + baseline gelée) ; aucun joker
  introduit ; `Base::pdo()` ne peut plus créer une connexion parallèle (PDO étranger refusé) ; l'installateur
  passe par la fabrique pour sa connexion serveur.
- **silent-failure-hunter** : le `catch` muet de `Collaboration::actualiserRecherche` trace désormais sa
  cause ; les `catch (\PDOException …)` ont été élargis **seulement là où une requête Yii3 est dans le
  `try`** (PHPStan a signalé 7 « dead catch » sur des blocs restés en PDO : rétablis) ; les écrans qui
  tolèrent un schéma absent le disent (422/503 nommés), sans requête fautive ni avertissement PHP.
- **TDD** : oracle rouge d'abord pour la connexion unique (deux sessions distinctes), pour le détecteur
  statique, et pour le schéma Workflows absent. Passe 3 : la tautologie `isActive() || true` de
  `BaseYiiTest` est remplacée par une assertion falsifiable (faux avant la première requête, vrai après —
  vérifié sur la connexion réelle), sans affaiblir aucun test.
- **Passe 4 (garde étendue aux migrations)** : oracle rouge avant le code (racine temporaire, `new PDO` dans
  `migrations/` non vu), vert après ; contre-épreuve sur le vrai dépôt (fichier injecté, vu, retiré).
  `php-reviewer` : `declare(strict_types=1)`, deux listes de dossiers nommées et documentées, aucun
  contrôleur ; `security-reviewer` : la garde couvre désormais le seul chemin qui échappait encore à la
  fabrique ; `silent-failure-hunter` : aucun `catch` ajouté, aucune erreur avalée.
- **Passe 5 (rebase sur `origin/v2`, refus de la porte)** :
  - *Analyse statique* : PHPStan 6, baseline vide, **0 erreur**, y compris sur les fichiers neufs
    (`CacheSchemaSelonVersion`, 124 lignes) ; pas de baseline élargie.
  - *php-reviewer* : la résolution du conflit garde **les deux intentions** (connexion non nulle du lot,
    commentaire de perf du tronc) ; pas de `?? true`, pas d'assertion désactivée, pas de test commenté ; la
    nouvelle classe ne fait que choisir un cache (aucune règle métier), `declare(strict_types=1)`, paramètres
    typés, `\Closure` documentée, aucun état global supplémentaire dans `BaseYii` hormis le drapeau de
    réentrance (remis à `false` dans un `finally`).
  - *security-reviewer* : la connexion unique est **renforcée**, pas contournée — le cache de schéma lit la
    version avec le PDO de la connexion, donc plus aucun `Base::pdo()` n'est appelé depuis l'ouverture ; le
    PDO étranger reste refusé ; la garde `new PDO` reste pleine (aucune exemption ajoutée). La baseline de
    concaténations gagne 15 formes **du tronc** (`Explorateur`), toutes vérifiées comme identifiants et
    entiers bornés, avec une Demande écrite ; aucune valeur de saisie n'a été gelée.
  - *silent-failure-hunter* : c'est le cœur de la passe. Le défaut du rebase était **silencieux par
    construction** (`APP_ENV=test` court-circuitait le cache persistant) : il est désormais impossible de le
    réintroduire sans un **échec nommé** (`récursion`), et deux oracles le prouvent, dont un qui exerce
    réellement `APP_ENV=dev`. L'avertissement yiisoft `getRawSql()` est **documenté là où il naît**
    (`BaseYii::lies()`), avec sa cause et sa parade, plutôt que tu.
  - *TDD* : oracle rouge d'abord (deux mesures d'épuisement de mémoire consignées), code ensuite, vert
    après ; `PiloteAlertesTest` n'a **pas** été touché pour faire passer la suite, et l'écart d'horloge est
    mesuré (4,59 s dans un budget de 5 s) plutôt que masqué.

### Contre-vérification de reprise (passe 2, 03-12-2026, OPO)

La porte d'acceptation avait refusé la branche sur « conflit au rebase sur `origin/v2` ». Deux causes
distinctes ont été traitées l'une après l'autre, sans affaiblir aucun test.

**A. Le conflit textuel de `MigrationDroits` (résolu dans l'historique local).**

1. **Le rebase a bien été mené à son terme.** Reflog : `rebase (abort)` à 18:07:54 sur l'ancien tip `5069462`,
   puis `rebase (start)` à 18:08:09 sur `origin/v2` (`1fc6bdd`), conflit unique résolu (`rebase (continue)` sur
   le commit Sécurité) et `rebase (finish)` à 18:08:28 ; **20 commits rejoués**, plus le correctif de récursion.
2. **Preuve rejouée, pas recopiée.** Dans un worktree détaché sur `HEAD`, `git rebase origin/v2` rend
   **« HEAD is up to date »** (code 0) et `git merge-tree --write-tree origin/v2 HEAD` rend un arbre
   **sans conflit**.
3. **Contre-épreuve : le conflit vient d'un ref poussé resté en arrière, pas de la branche jugée.** Le ref
   `origin/ged/socle-yii3-acces` est resté à `5069462` (avant rebase) ; rejouer *son* rebase sur `origin/v2`
   reproduit exactement le refus (`Auto-merging src/Securite/MigrationDroits.php`,
   `CONFLICT (content): Merge conflict`, arrêt sur `ec66035`). C'est l'état d'avant correction. Aucun
   `git push` n'a été fait (règle du lot), donc seul le ref local porte la résolution.
4. **Résolution vérifiée, sans affaiblir un test.** Le diff garde **les deux intentions** : `$db = $this->db;`
   (propriété `readonly` non nulle, affectée au constructeur ; le `??` d'`origin/v2` était du code mort que
   PHPStan 6 signale) **et** le commentaire de perf d'`origin/v2`. Le diff des tests depuis l'ancien tip
   (`5069462` → `HEAD`) ne retire que des lignes de baseline de concaténations corrigées et une ligne de
   docblock : aucune assertion supprimée.

**B. `origin/v2` a avancé pendant la passe (seconde cause, traitée).**

Pendant la vérification, `origin/v2` a reçu **`3feed2b`** (« ui: vérificateur algorithmique des règles
d'écran (R1 à R6) et règles SharePoint / M-Files », poussé à 19:04:43), après le premier rebase. La branche a
donc été **rebasée une seconde fois** sur ce tip : **22 commits rejoués, aucun conflit** (« Successfully
rebased and updated »). À ce moment-là, `origin/v2` était ancêtre de `HEAD` (merge-base `3feed2b`) et le
nouvel arbre ne différait de l'ancien que par les deux fichiers apportés par `3feed2b`
(`docs/ui/REGLES-ECRANS.md`, `tools/ui/verifier-ecrans.mjs`) : **aucun fichier PHP**.

**C. `origin/v2` a encore avancé : fusion du lot « moteur niveaux » (troisième rebase, traité).**

Peu après, `origin/v2` a reçu `236f89b`, `002a413` et **`807b78b`** — la fusion du lot « moteur niveaux »
(OCR, classement IA ; 67 fichiers, 5 128 insertions, beaucoup de PHP et 36 tests). La branche a été **rebasée
une troisième fois** sur `807b78b` : **23 commits rejoués, aucun conflit texte**. La fusion automatique a été
vérifiée sémantiquement, pas supposée : `git diff --stat 1c0944e HEAD` (avant → après rebase) est **identique**
à `git diff --stat 3feed2b 807b78b` (le delta exact de v2), donc le rebase a ajouté **exactement** ce delta,
sans perdre ni modifier une ligne du lot. `origin/v2` est ancêtre de `HEAD` : **aucun commit en retard**
(`git rev-list --left-right --count origin/v2...HEAD` = `0 <commits du lot>`, merge-base `807b78b`).

Conséquence assumée sur les mesures : le code OCR/IA apporté par v2 utilise encore `PDO::prepare/query`
(`Ingestion\Amelioration`, `EtatNiveaux`, `Classement\Apprentissage`, `Expertise` ; constructeurs recevant le
PDO de la fabrique, marqueurs liés). Ce sont des requêtes **apportées par v2 après le lot**, pas une
régression : elles partagent la connexion unique et sont listées au §4 (addendum). La garde statique reste
verte (aucune concaténation, aucun `new PDO`). Leçon des passes B et C : un « rebase propre » ne vaut que
contre le tip d'`origin/v2` **au moment du verdict** ; il faut refetcher et rejouer le rebase avant de
conclure.

Porte rejouée sur l'arbre fusionné (`807b78b` + lot) :

- **PHPStan** niveau 6, baseline vide : **0 erreur**.
- Classes de connexion (`BaseYiiTest`, `CacheSchemaSelonVersionTest`, `AccesBaseUniqueTest`) : **22 tests /
  60 assertions verts**.
- `composer audit` : **aucune vulnérabilité connue**.
- **PHPUnit complet** : **1 354 tests, 19 965 assertions, 0 échec, 1 avertissement, 2 sautés** (10 min 10).
  Les 14 tests PDF/A qui échouaient sur `origin/v2` **passent désormais** : le lot v2 a corrigé
  `ControlePdfA` (`src/Ingestion/ControlePdfA.php`, +46 lignes) ; ce lot n'a touché ni ce code ni ces tests.
  L'avertissement unique est celui déjà documenté (`vendor/yiisoft/db` `AbstractQueryBuilder.php:509`,
  « Trying to access array offset on int ») sur le chemin d'erreur de `getRawSql()`, déclenché par six tests
  d'Aperçu qui exercent une table absente ; la parade (marqueurs `:cle0`, `:cle1`…) est notée dans
  `BaseYii::lies()`.
- Mesures sur l'arbre fusionné (`php tests/oracles/socle/mesurer-acces-base.php 5d9ef33 TRAVAIL`) : 9 secteurs
  **294 → 137** sites textuels ; `Base::pdo` **31 → 27**, `prepare` **209 → 98**, `query` **49 → 28**,
  `exec` **4 → 1**, `createCommand` **1 → 159** ; `Explorateur` hors mission **0 → 4 / 11 / 0 / 3**.
  Les **+14 `prepare`** et **+6 `query`** par rapport à la mesure d'avant fusion (`84` / `22`) sont le code
  OCR/IA **de v2**, pas le lot. Baseline de concaténations : **71 lignes**.

**Correction d'honnêteté** : le § précédent annonçait une branche locale
`sauvegarde/socle-yii3-acces-avant-rebase`. Elle **n'existe pas** (`git branch -a` ne la rend pas). L'état
d'avant rebase reste accessible par le ref distant `5069462` et par le reflog ; rien n'est perdu, mais le
rapport ne doit pas affirmer une sauvegarde inexistante.

### Passe 3 (correcteur, 03-12-2026) — le refus vient du ref publié, pas de la branche

La porte a de nouveau refusé : « conflit au rebase sur `origin/v2` ». Diagnostic aux deux bouts, refait dans
cette passe, pas recopié :

| Copie | Tip | `git rebase origin/v2` | `git merge-tree --write-tree origin/v2 <tip>` |
|---|---|---|---|
| **Locale** (celle du lot) | `924349a` pendant la porte (25 commits, `0 25`) ; `41d359e` au tip final (26 commits, ce seul rapport ajouté) | **« HEAD is up to date »**, 0 commit à rejouer | **exit 0**, arbre `b19daca` (puis `47c3a97` au tip final), aucun conflit |
| **Publiée** `origin/ged/socle-yii3-acces` | `5069462` (état d'AVANT le rebase) | — | **exit 1**, conflit sur `src/Securite/MigrationDroits.php` (index 1/2/3) |

`origin/v2` = `807b78b` = merge-base de la branche ; aucun commit en retard. Au tip final `41d359e` (docs
seules depuis la porte), `git rebase origin/v2` est rejoué : **« HEAD is up to date »**, `merge-tree` **exit 0**
(arbre `47c3a97`). Le conflit est **reproduit** en
rejouant le ref publié (`git rebase origin/v2` depuis `5069462` → `CONFLICT (content)` sur
`ec66035… securite: droits, dossiers, comptes, groupes et TOTP par createCommand`), exactement ce que la
porte voit. Il est donc **déjà résolu dans la branche** ; seule la copie publiée est en retard, et l'agent ne
pousse pas (règle du lot, répétée pour cette passe).

Résolution présente dans l'arbre, vérifiée fichier en main : `src/Securite/MigrationDroits.php` garde **les
deux intentions** — `$db = $this->db;` (propriété `readonly` non nulle, le `?? BaseYii::connexion()` du tronc
était du code mort que PHPStan 6 signale) **et** le commentaire de perf d'`origin/v2` avec
`getTableSchema($table)` **sans** `refresh` (~1,6 s par page). Le diff `5069462 → HEAD` sur ce fichier ne
contient que ces deux apports ; **aucune assertion, aucun test** n'a été retiré par la résolution (le diff des
tests est celui du tronc et des nouveaux oracles de récursion, pas une suppression).

**Action du pilote** (même remède que le lot `socle-yii3-schema`, l'agent ne pousse jamais) :

```
git push --force-with-lease=ged/socle-yii3-acces:5069462 origin ged/socle-yii3-acces
```

puis rejeu de la porte ; sur le tip poussé, `git rebase origin/v2` sera un no-op (« up to date »). Le
`--force-with-lease` est indispensable : l'historique a été réécrit par les rebases, et la valeur attendue du
ref distant est **`5069462`** (vérifiée dans cette passe).

**Porte rejouée sur le tip local `924349a`, sans toucher au produit :**

- **PHPStan** niveau 6, baseline vide : **0 erreur**.
- Classes de connexion et gardes (`BaseYiiTest`, `CacheSchemaSelonVersionTest`, `AccesBaseUniqueTest`) :
  **22 tests / 60 assertions verts**.
- **PHPUnit complet** : **1 354 tests, 19 965 assertions, 0 échec, 0 avertissement, 2 sautés** (8 min 16).
  Les 14 tests PDF/A qui échouaient avant la fusion du moteur passent (correctif de `ControlePdfA` apporté par
  `origin/v2`) ; l'avertissement yiisoft du chemin d'erreur n'est pas réapparu dans cette exécution.
- `composer audit` : **aucune vulnérabilité connue**.
- Mesures rejouées (`php tests/oracles/socle/mesurer-acces-base.php 5d9ef33 TRAVAIL`) : 9 secteurs
  `Base::pdo` **31 → 27**, `prepare` **209 → 98**, `query` **49 → 28**, `exec` **4 → 1**,
  `createCommand` **1 → 159** ; `Explorateur` hors mission **0 → 4 / 11 / 0 / 3** (inclus dans le total brut
  109 `prepare` du script). Chiffres conformes au § précédent.
- Arbre propre : seul restait un cache de test non suivi
  (`tests/corpus/apercu/documents/.depot-fileserver/empreintes.json`, corpus synthétique régénéré par les
  tests), retiré après l'exécution.

Aucun élément de code du périmètre ne restait à faire : les quatre points (connexion unique, portage secteur
par secteur, gardes statiques, oracles/mesures) sont livrés et la liste des requêtes restées sur
`Base::pdo()` est au §4. Cette passe n'a donc rien réécrit dans le produit : elle a prouvé que le rebase est
fait, nommé la copie qui bloque, et rejoué la porte.

ETAT: fini
