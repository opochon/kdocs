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

Oracles (`tests/php/Socle/BaseYiiTest.php`, 11 tests) : `Base::pdo()` est LE même objet que
`connexion()->getActivePdo()` ; même `CONNECTION_ID()` ; une écriture faite par le PDO partagé est vue par la
connexion Yii DANS une transaction et annulée par son retour arrière ; attributs historiques ; `oublier()` ne
tue pas un PDO tenu ; un PDO étranger est refusé. Rouges avant le code (deux sessions distinctes : 180226 vs
180227), verts après.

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

ETAT: fini
