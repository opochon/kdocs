# Secteur SOCLE — dossier, métadonnées, versions, index, installateur

Agent : GLM · Juge : Codex · Lot en cours : V2-01

## Mission
Le dossier fait foi. Chaque document = un fichier + `<fichier>.meta.json` à côté ; versions dans `.versions/` à côté du
fichier ; la base MariaDB est un index que l'on peut **supprimer puis reconstruire à l'identique** depuis le dossier.

## Chemins (seuls modifiables par ce secteur)
`src/Socle/` (dont `src/Socle/Module.php` si le secteur expose des routes ; `src/Kernel.php` l'appelle, ne le modifie jamais),
`database/`, `migrations/` (schéma versionné, yiisoft/db-migration), `tools/installer.php`, `tools/mettre-a-niveau.php`,
`tools/reconstruire-index.php`, `tests/php/Socle/`, `tests/oracles/socle/`, `tests/oracles/migrations/`.
Tu IMPLÉMENTES le contrat `src/Contrats/Depot.php` (classe `Ged\Socle\DepotFichiers`) ; tu ne modifies pas l'interface.

## Lot V2-01 — porte (rejouée par le juge)
1. Installateur : `php tools/installer.php gedv2_test --admin=admin` pose un schéma neuf (≤ 20 tables au départ), refuse
   une base peuplée sans `--remplacer` (et fait alors un dump d'abord).
2. `Socle\Depot::deposer(fichier, métadonnées)` range le fichier, écrit le `.meta.json`, indexe.
3. Modifier le fichier hors application → au passage suivant de l'indexeur, v2 archivée dans `.versions/`, v1 intacte.
4. Déplacer/renommer un dossier hors application → l'index suit (la base suit le dossier, jamais l'inverse).
5. `php tools/reconstruire-index.php` : base vidée puis reconstruite depuis le dossier = même contenu (hash de l'export).
6. Aucun `DELETE` sur une donnée utilisateur : corbeille = dossier `.corbeille/` + drapeau, restauration testée.

## Reprendre de GEDv1 (audit 29-09, `GEDv1/var/audit-v2/deepcode-stockage.md`)
- `app/Services/FilesystemIndexer.php` : indexation, dédoublonnage par hash, `.versions/` (fonctionne, prouvé) — porter,
  en corrigeant la liste d'extensions (xls, xlsx, odt, rtf manquaient).
- `app/Services/StoragePathGenerator.php` + `ConsumeFolderService::createAndMoveToPath()` : rangement année/type/émetteur,
  assainissement des noms Windows.
- `app/Services/Storage/StorageRootResolver.php` : racines multiples par préfixe le plus long.
- `app/Services/DocumentMovementService.php` + `tests/integration/test_tracabilite_deplacement.php` : trace des déplacements.
- `tools/schema/*` : l'idée (schéma de référence + vérification colonne par colonne), pas les 126 tables.
- NE PAS reprendre : le second moteur d'indexation, l'API de versions concurrente (`nom_vN.ext` à la racine), les deux
  corbeilles, `restoreSnapshot()` (mort).

## Demandes aux autres secteurs
- (vue d'ensemble, 29-09) L'installateur appelle `Ged\<Secteur>\Schema::installer(\PDO)` pour chaque secteur dont la classe
  existe (Securite, Socle, Ingestion, Classement, Apercu, Recherche, Workflows, Jonctions), après ton propre schéma.
  Connexion : `Ged\Base::pdo($config)` et `Ged\Base::assurerBase($config)` (déjà écrits).
- (socle, 29-09) La reconstruction vide puis refait les tables `documents`, `document_versions`,
  `document_deplacements`. Toute table qui référence `documents.id` (ex. `ingestion_travaux.document_id`) casse au
  passage : le secteur Demandes/Jonctions devra re-liar par `chemin_relatif` ou `empreinte`, jamais par l'id.
- (socle, 29-09) Pour lire le fonds : passer par `Ged\Contrats\Depot` (`Ged\Socle\DepotFichiers`), jamais par SQL direct —
  l'index peut être reconstruit à tout moment, seul le dossier fait foi.
- (socle, 03-12, lot schéma) **Jonctions** : `src/Jonctions/Catalogue.php::idsRecherche` interroge
  `MATCH(t.titre, t.contenu)` alors que l'index `ft_recherche` couvre `(titre, emetteur, contenu)` depuis la
  recette rc2. MySQL refuse un MATCH qui ne couvre pas exactement l'index ; l'exception est attrapée et le repli
  LIKE répond, mais le plein texte est court-circuité. À aligner sur `MATCH(t.titre, t.emetteur, t.contenu)`.
  Non modifié ici : `src/Jonctions/` est hors du secteur socle.
- (socle, 03-12, lot validation) **Permissions** : la création d'une règle (`POST /permissions/regles`)
  passe désormais par le formulaire `Ged\Socle\Formulaires\ReglePermission` (socle) avant
  `Regles::enregistrer()`. Conséquence pour le secteur : un **rôle inconnu ou inactif**, un **groupe
  inexistant** et une **classe absente de la nomenclature** sont refusés (400 nommé) au lieu d'être
  stockés sans effet ; au moins une cible et au moins une capacité (`voir`/`modifier`) restent exigées.
  `Regles::valider()` garde ses contrôles de défense en profondeur pour les appelants hors HTTP. L'écran
  et son gabarit sont inchangés ; le scénario E2E `tests/e2e/permissions.spec.ts` reste valable (rôle
  `utilisateur` et classe de la liste). Signalé ici parce que `src/Permissions/` est hors du secteur socle.
- (socle, 03-12, lot accès unique à la base) **Explorateur** : `src/Explorateur/Liste.php`, arrivé avec
  `origin/v2` pendant le lot (`6aca08e`, `361de18`), garde **11 `prepare()`** et **3 `exec()`** PDO directs et
  **15 formes** de SQL composé par concaténation, gelées dans
  `tests/oracles/socle/sql-concatenation.baseline` (la garde du socle les voit, et ne les aurait pas laissées
  passer si elles étaient arrivées après le lot). Vérifié une par une : aucune ne colle une **valeur de
  saisie** — `LIMIT`/`OFFSET` sont des `int` bornés (`RequeteListe`, max 200), `$tmp` vaut la constante
  `explorateur_scope`, `$ordre` sort d'un `match` fermé, les filtres (`type`, `emetreur`, `annee`, `statut`,
  `etiquettes`) sont **liés** en paramètres nommés (`:tmp_*`). Demande : au prochain passage sur ces fichiers,
  passer à `$db->createCommand($sql, $params)` (le `PDO` reste le même, `Base::pdo()` rend celui de la
  connexion Yii) ; la garde du socle pourra alors rétrécir sa baseline de 71 à 56 lignes.
- (socle, 03-12, lot accès unique à la base) **Apercu** : `src/Apercu/Source.php:149` (ajouté par `361de18`)
  fait `$this->pdo->query('SELECT id FROM documents …')`. C'est la **même connexion** (aucune valeur
  concaténée, aucun risque d'injection), mais c'est le seul `query()` PDO resté dans le secteur ; à porter sur
  `createCommand()` pour que la mesure « aucun `query()` PDO » puisse servir de porte.
- (socle, 03-12, lot accès unique à la base) **Ingestion** : `PiloteAlertesTest::
  testBoiteInjoignableIsoleeEtSansDepotRienNeSePerd` est **vert seul** (4,59 s mesurées) mais **rouge en suite
  complète** quand la machine est chargée. Cause mesurée, pas une régression : `Pilote::tic(5)` est un budget
  d'**horloge** de 5 s, et la sonde IMAP morte (`127.0.0.1:9`) en consomme ~4,6 s, donc il ne reste plus de
  temps pour la découpe (`decoupes` = 0 alors que `recus` = 1). Demande, hors secteur socle : soit un budget
  dédié à la sonde, soit une source morte qui lève immédiatement (`Source` de test), soit un `tic()` qui ne
  facture pas l'attente réseau au budget de découpe.

## Journal V2-01 (29-09)

**Fait, clause par clause**
1. `tools/installer.php` : pose le schéma du socle puis celui de chaque secteur présent (ordre du Kernel), refuse une base
   peuplée sans `--remplacer`, fait alors un dump SQL complet en PHP pur sous `var/sauvegardes/` AVANT de remplacer,
   refuse toute base autre que `gedv2`/`gedv2_test`, pose le compte admin (mot de passe haché, affiché une fois).
   Garde ≤ 20 tables au départ (8 aujourd'hui).
2. `DepotFichiers::deposer()` : copie la pièce, la range en `année/type[/émetteur]/Nom.pdf` (assainissement Windows repris
   de GEDv1, accents conservés, noms réservés suffixés), écrit `<fichier>.meta.json` (JSON canonique), archive la v1 dans
   `.versions/<fichier>/v001_<hash8>.<ext>`, indexe la ligne. Le nom de fichier est FIXÉ au dépôt ; `mettreAJour()` ne
   déplace que le rangement et trace le déplacement (cause `mise_a_jour`).
3. `Indexeur::passer()` : deux relevés de stabilité `taille:mtime` dans `.index/etat.json` (un fichier en cours d'écriture
   n'est jamais lu à moitié) ; contenu changé → l'ancienne version part en `.versions/` avant mise à jour de l'index,
   v1 intacte. Passe bornée par budget (`passer(int $budgetS = 20)`), marquage `absent_depuis` seulement sur passe complète.
4. Renommage/déplacement hors application : même `empreinte` à un nouveau chemin + ancien chemin disparu → la ligne suit
   (même id), `.versions/` et `.meta.json` suivent, le déplacement est tracé dans `document_deplacements`
   (cause `indexeur`). La base suit le dossier, jamais l'inverse.
5. `tools/reconstruire-index.php` + `Socle\Reconstructeur` : TRUNCATE des trois tables puis reconstruction depuis le dossier
   (fonds + `.corbeille/`). Preuve d'égalité par le hash sha256 d'un export canonique (`Socle\Export`) — sans ids ni
   horodatages, sinon l'égalité serait fausse par construction. Refuse de partir si un document vivant manque au dossier.
6. Zéro suppression : aucun `DELETE FROM` dans `src/` (garde statique dans `CorbeilleTest`), `TRUNCATE` uniquement chez
   le Reconstructeur. Corbeille = déplacement sous `.corbeille/<chemin>` (arborescence conservée) + drapeaux
   `supprime_le`/`supprime_par` ; `restaurer()` remet le fichier octet pour octet et lève le drapeau.

**Preuves**
- PHPUnit : 28 tests / 159 assertions verts (`tests/php/Socle/` : RangementTest 8, IndexeurTest 7, CorbeilleTest 5,
  ReconstructionTest 4, InstallateurTest 4).
- Porte rejouable sans PHPUnit : `php tests/oracles/socle/porte-v2-01.php` → les six clauses OK, code de sortie 0,
  base de test remise en installation fraîche à la fin.
- Commits : b1c3d86 (rangement + .meta.json + v1), fa68d97 (indexeur : versions et suivi du dossier), d690470 (corbeille,
  zéro suppression), f9063c6 (reconstruction, porte F12), 96d73e4 (les tests restituent STORAGE_ROOT), 26582be
  (installateur), 92507cb (oracle de porte).

**Décisions retenues (divergences assumées d'avec GEDv1)**
- Pas de dédoublonnage de contenu dans l'indexeur : le dossier fait foi, deux fichiers identiques à deux endroits sont
  deux documents. L'Ingestion dédoublonne déjà en amont (`uq_empreinte_parent`).
- Journal des déplacements non reconstruisable : `document_deplacements` est une trace d'histoire, pas une donnée du
  fonds ; une reconstruction le vide. Si le secteur Demandes veut une trace durable, elle devra vivre dans le dossier.
- MIME : carte d'extensions AVANT `finfo` (déterministe, et corrige les xls/xlsx/odt/rtf manquants de GEDv1).

**Reste hors du lot (signalé, non bloquant)**
- Le verrou des passages concurrents de l'indexeur (deux processus en même temps sur le même fonds) : le harness est
  séquentiel, le sujet est pour le lot exploitation.
- Les tests Selenium/E2E dynamiques (ids de documents instables) relèvent du secteur Interface.

ETAT: fini

## Jugement V2-01 (Claude Code, 29-09) — porte franchie
Oracle `tests/oracles/socle/porte-v2-01.php` rejoué : 6 clauses OK ; banc F1 de bout en bout (53/53 dans le fonds). Réserve : la trace des déplacements est perdue à la reconstruction — à écrire aussi dans le dossier (journal NDJSON) quand le journal d'audit V2-07b sera là.
ETAT: fini (jugé)

## Demande reçue de WORKFLOWS (V2-06, DeepCode, 29-09) — point d'accroche « document déposé / mis à jour »
Le secteur Workflows expose l'écouteur ci-dessous, à appeler **après** le rangement et l'indexation,
depuis `DepotFichiers::deposer()` (événement `document_depose`) et `mettreAJour()` (`document_modifie`) :
```php
if (class_exists(\Ged\Workflows\Ecouteur::class)) {
    \Ged\Workflows\Ecouteur::prevenir($config, 'document_depose', $id, $meta);
}
```
`Ecouteur::prevenir(Config, string $evenement, int $idDocument, array $meta, string $auteur = 'systeme')`
ne lève **jamais** : une règle en erreur est signalée et journalisée, le document continue — l'ingestion
ne doit donc pas être enveloppée dans un `try/catch` de ce côté.
Second point, constaté en V2-06 : le `.meta.json` écrit au dépôt ne contient pas `id` (la ligne d'index
n'existe qu'après l'`INSERT`). `Apercu\Source` et `Workflows\Fonds` le résolvent par `chemin_relatif`
(lecture seule) en attendant ; réécrire l'`id` dans le `.meta.json` après l'indexation rendrait le
dossier auto-descriptible. Détail complet dans `docs/secteurs/workflows.md`, rubrique « Demandes ».

## Demande reçue de ARCHIVAGE (V2-09, DeepCode, 29-09) — garde d'écriture branchée au niveau du service
Le lot Archivage ajoute `Ged\Archivage\Garde` et l'a branchée par appels d'une ligne **clairement signalés** :
```php
if (class_exists(\Ged\Archivage\Garde::class)) {
    \Ged\Archivage\Garde::interdireMutation($this->cheminAbsolu($relatif), 'mise à jour', $idDocument);   // ou 'corbeille'
}
```
- `DepotFichiers::mettreAJour()` et `miseALaCorbeille()` : refus 403 nommé si le document est scellé (le
  point d'entrée unique du service couvre donc écran, API et actions de workflow).
- `Indexeur::passer()` : si le contenu d'un document scellé change sur disque, `Garde::constaterAlteration()`
  est appelée et le passage renvoie `scelles_alteres` ; aucune version n'est archivée silencieusement.
Le scellement vit dans le dossier (`.scellement/<fichier>.json` + `.tsr`), jamais en base : rien à changer
au schéma ni à la reconstruction. Merci de confirmer ces appels au prochain lot Socle (garde `class_exists`,
le Socle ne dépend pas du tout du secteur Archivage).

## Demande reçue de DROITS & SÉCURITÉ (R1, DeepCode, 01-10) — rattachement aux dossiers de droits

Correction minimale signalée dans `src/Socle/DepotFichiers.php` et `src/Socle/Indexeur.php`, exactement
pour le rattachement au dossier (le Socle ne dépend pas du secteur Droits, garde `class_exists`, une base
sans schéma d'ACL ne fait jamais échouer un dépôt ni une indexation) :
```php
(new \Ged\Securite\DroitsDossiers($this->pdo))->assurerDossierPourChemin($cheminRelatif);
```
- appelé par `DepotFichiers::enregistrer()` (dépôt, indexeur d'un fichier posé à la main, reconstruction F12),
  `mettreAJour()` (changement de rangement) et `restaurer()` ;
- appelé par `Indexeur::passer()` sur un document DÉJÀ indexé (branche « intouché ») et après un déplacement,
  pour rattraper les fonds repris d'une version antérieure.

Sans ce rattachement, `GardeCentrale` refuse l'aperçu de tout document rangé à tout compte réel. À
reprendre tel quel au prochain lot Socle. **Installateur** : `--admin` exige désormais une adresse de
courriel valide (l'écran de connexion a un champ `type=email`) ; `tests/php/Socle/InstallateurTest.php` a
suivi (`--admin=admin@gedv2.test`, identifiant attendu `admin@gedv2.test`), modification minimale signalée.



## Journal V2-04 (30-09) — métadonnées, types, champs personnalisés, vues

**Reprise après interruption.** La session du 29-09 (18:21) avait bâti le lot sur trois tables
(`socle_types`, `socle_champs`, `socle_vues`) et relevé le plafond à 24. Le juge (30-09, 10:15) a imposé
deux corrections avant tout jugement — appliquées d'abord, tout le reste suit :
1. **Plafond de tables : il RESTE 20.** `tools/installer.php` et `tests/php/Socle/InstallateurTest.php`
   remis TELS QUE COMMITÉS (git restore) ; les trois tables ont disparu du schéma. La nomenclature
   (types et champs) et les vues vivent désormais dans le FONDS : dossier réservé `.ged/` à la racine
   documentaire, JSON canonique écrit de façon atomique (`Ged\Socle\Registre`), lu avec un cache par
   requête rafraîchi par la signature du fichier (mtime+ctime+taille — le preparer d'oracle et le serveur
   peuvent se suivre d'un processus à l'autre). Cohérent avec « le dossier fait foi » : la configuration
   survit à F12 et suit un déménagement du fonds. Zéro table nette de plus : la base de test tient à 20.
2. **Corpus en lecture seule.** Les restes de tests (`tests/corpus/apercu/documents/essais/`, et le
   `.ged/` que le contrat HTTP y avait fait écrire au premier regard de `/metadonnees`) sont déplacés
   dans `var/restes/` (var/ est ignoré). L'écran Métadonnées est devenu une lecture PURE — un GET
   n'écrit jamais dans le fonds ; la graine des six types se pose par l'action d'administration
   « graine » (POST). Rejoué : le harness complet ne laisse plus rien dans `tests/corpus/`.

**Fait, clause par clause**
1. Nomenclature livrée (Facture, Note de crédit, Reçu, Contrat, Courrier, Document RH), modifiable par
   l'administrateur : ajouter, renommer, activer/désactiver — jamais supprimer. Lecture exposée aux
   autres secteurs : `Nomenclature::types()` / `lister()` (demande écrite dans la fiche Classement ;
   `Regles::TYPES_CONNUS` n'est PAS touché, fichier d'un autre secteur).
2. Champs personnalisés typés (texte, nombre, montant CHF, date, liste, oui/non) rattachés à un type ;
   définition dans `.ged/nomenclature.json`, clé = slug stable du nom. Les VALEURS vivent dans le
   `.meta.json` à côté du fichier (le dossier fait foi) et sont portées par la colonne `meta` de l'index
   (`DepotFichiers::rapporterMeta()`, sans déplacer la pièce) — l'indexeur reprend aussi un `.meta.json`
   édité hors application.
3. Vues enregistrées = filtres typés COMPILÉS (type, émetteur, période, étiquette, champ) dans
   `.ged/vues.json` ; la compilation valide tout à l'enregistrement (opérateur cohérent avec la nature,
   dates réelles, valeurs typées) ; `filtrerDocs()` est pure : JAMAIS un déplacement de fichier.
4. Reconstruction (F12) : hash d'export identique avec des champs posés (ChampsTest).
5. Bibliothèque (`templates/ecrans/bibliotheque.twig`) : les vraies vues (volet, comptes) et les vrais
   documents du fonds (liste par l'index, panneau d'aperçu relu du `.meta.json`, filtres typés dans le
   bandeau, formulaire de champs du document retenu), au système visuel existant ; écran Métadonnées
   neuf (`templates/ecrans/metadonnees.twig`).

**Preuves**
- PHPUnit : Socle 65 tests / 291 assertions verts (RegistreTest 5, NomenclatureTest 8, ChampsTest 9,
  VuesTest 10, EcranMetadonneesTest 2, suites V2-01 intactes) ; suite entière du dépôt : 276 tests,
  1340 assertions verts.
- Oracle de porte rejouable : Playwright `tests/e2e/bibliotheque.spec.ts` (connexion par
  `tests/e2e/connexion.ts`) — le persona crée SANS AIDE le champ « Échéance » (date) sur Contrat, pose
  sa valeur, enregistre « Contrats à échéance < 90 j » ; la vue ne garde que les contrats à échéance
  proche et AUCUN fichier ne bouge (chemin du panneau identique avant/après). 2 passed.
- `harness.ps1 -SansBanc` : 1-unitaire, 4-ecrans (34 passed), 7-securite, 2-contrat, 6-charge VERTS
  (3-banc sautée par -SansBanc, 5-personas pas encore écrite — hors de mon secteur) ;
  `tests/corpus/` reste vierge après le passage.
- Commits : 83b8d26 (registre .ged/), 0df9df0 (nomenclature en fichier), 2c4b53f (champs typés),
  b9f7e81 (vues compilées), c527e47 (écrans + routes), f0fe4b7 (oracle du persona), puis la fiche.

**Décisions retenues**
- Configuration dans le fonds plutôt qu'en base (piste du juge) : `.ged/` est interne (nom en point :
  indexeur, reconstructeur et Fonds l'ignorent, comme `.versions/`), ids attribués sous verrou
  (l'équivalent déterministe de l'auto-incrément), écriture tmp+rename sous flock dédié.
- Un GET n'écrit jamais : la graine des six types est une action d'administration (bouton « Poser les
  six types livrés » sur un fonds vide) ; l'installateur des oracles la pose dans LEUR fonds.
- `typesSansEchec`/`champsSansEchec` (bibliothèque) attrapent aussi RuntimeException : un `.ged/`
  illisible ne rend jamais l'écran muet.
- Couture signalée : `Ui\Ecrans::bibliotheque()` délègue à `Ged\Socle\EcranBibliotheque` par
  `class_exists` (le pattern de /recherche et /workflows ; FastRoute refuse deux routes identiques),
  avec repli maquette si la base manque — 28 lignes dans le fichier d'Interface, le gabarit garde son
  contrat visuel.
- `recette/registre.json` et `recette/preuves/charge/*` modifiés par le harness : non commités
  (gérés par le juge, comme les livraisons précédentes).

**À commiter par le juge (fichiers partagés — je n'y commite pas)**
- `src/Securite/DroitsRoutes.php` — 6 lignes après `'GET /application'` :
  `'GET /metadonnees'`, `'POST /metadonnees/type'`, `'POST /metadonnees/champ'` → `application:administrer` ;
  `'POST /bibliotheque/vue'` → `documents:lire` ; `'POST /documents/champ'` → `documents:traiter`
  (+ 1 ligne de commentaire « Socle V2-04 »).
- `tools/banc/sonde-securite.php` — 5 lignes dans les charges défensives : `POST /metadonnees/type`
  (`action=inconnue`), `POST /metadonnees/champ` (`type=0&nom=`), `POST /bibliotheque/vue` (`nom=`),
  `POST /documents/champ` (`doc=0`) — refusées par le métier sans écrire (+ 1 ligne de commentaire).

ETAT: fini

### Jugement V2-04 (juge, 30-09 16:55, copie propre sur 8416e6a)

- Le juge a commité les lignes du secteur dans `DroitsRoutes.php` et `sonde-securite.php` (8416e6a), conformes à la liste « À commiter par le juge ».
- Plafond tenu sans y toucher : 20 tables. Nomenclature, champs et vues sont des fichiers du fonds (`.ged/`) via `Registre` : verrou exclusif, écriture temporaire puis renommage, cache invalidé par signature. Les valeurs de champs vont dans les `.meta.json` et l'index. `InstallateurTest` et `tools/installer.php` sont inchangés.
- Corpus : rien n'est écrit dans `tests/corpus` au commit jugé.
- Harness : 0, 1 (276 tests), 2, 3 (53/53, F1 franchie), 4 (34/34, dont le parcours persona « Échéance » et la vue « Contrats à échéance < 90 j »), 6 (p95 lecture 922 ms) et 7 verts. Le test F12 (`ChampsTest::testLaReconstructionRendToujoursLeMêmeHashAvecDesChampsPosés`) est vert.
- Demande au Classement déposée dans `classement.md` : lire la nomenclature, avec repli sur `TYPES_CONNUS`.
- Note du juge : la session GLM arrêtée à 10:15 lisait encore (journal actif jusqu'à 10:09) ; ce n'était pas un blocage. Désormais, l'activité d'un agent se juge sur son journal de session.
- Verdict : **V2-04 franchi.**

### Note R2b (Classement, 01-10)

- La liste par défaut de `Nomenclature` est étendue à Décompte, Relevé, Attestation, Police d’assurance, Avis d’impôt et Décision. Elle ne modifie jamais une nomenclature déjà posée dans le fonds : l’administrateur garde ses choix.
- `DepotFichiers` range une pièce sans date sous `Sans_date/` et ne crée pas de sous-dossier depuis un émetteur manifestement bruité lorsque la proposition est automatique ; une validation humaine demeure crédible.

### Note R2c (Classement, 01-10)

- `ReconstructionTest` suit le rangement sans date : son oracle d’absence vise désormais `Sans_date/A_classer/Unique.pdf` (changement de chemin seulement).

## Note V2-11 — versions téléversées — 02-10-2026

- Modification minimale signalée depuis Interface : `DepotFichiers::remplacerContenu()` conserve le même nom et les mêmes métadonnées, refuse le changement de type MIME, passe par `Archivage\Garde::interdireMutation()` puis archive le contenu entrant dans `.versions/` et met à jour empreinte/taille/MIME de l’index. Si le contenu sortant n’était pas encore archivé, il est archivé avant remplacement. Aucun fichier utilisateur n’est supprimé par le produit.
- Oracle : `RangementTest::testNouvelleVersionConserveLaPrecedenteEtIndexeLeNouveauContenu` (v1 + v2 archivées, index et courant = v2).

## Note V2-12c — restauration versionnée et navigation indexée — 02-10-2026

- Modification minimale signalée depuis Interface : `DepotFichiers::restaurerVersion()` reprend une archive `.versions/` comme une nouvelle version via `remplacerContenu()`, donc ne détruit aucune version, respecte le scellement et trace `restauration`.
- Modification minimale signalée depuis Interface : `EcranBibliotheque` utilise uniquement l'index `k_vivant` pour former l'arbre et filtre un dossier/ses descendants par préfixe SQL; aucun fichier du fonds n'est lu au GET.
- Oracle : `V212cTest` prouve v1 → v2 → restauration v1 = v3, et un dossier parent qui compte et filtre ses deux descendants.

## Journal V2-12d — données de collaboration et reconstruction — 03-10-2026

- `document_notes`, `document_liens`, `document_partages`, `document_collaboration_evenements` et `reconstruction_index_jobs` sont installées idempotemment par `Socle\Schema`. Aucune donnée utilisateur n'est supprimée : retrait/révocation sont datés.
- `Collaboration` garde les jetons externes uniquement sous empreinte SHA-256, vérifie expiration/révocation, journalise sans secret, actualise la ligne du même index Recherche après une note, et vérifie les ACL existantes avant lien ou partage interne.
- `ReconstructionIndex` vide logiquement le cache Recherche, puis le reprend par lots au plus 100 (25 depuis l'écran). Une tâche `en_cours` est son point de reprise et empêche un lancement concurrent ; aucun GET de consultation n'est bloqué.
- Oracle : `V212dTest` 5 tests / 34 assertions verts (notes, index, historique, liens, ACL de partage interne, faux/expiré/révoqué/sans fuite externe, reprise d'index).

**Demande au juge Droits/Sécurité** : voir les routes et charges de sonde exactes dans `docs/secteurs/interface.md`, Journal V2-12d. Les mutations de note/lien/partage interne doivent être évaluées avec l'action de dossier `lire` afin de respecter le modèle Utilisateur ; le lien externe demeure réservé au Manager/Administrateur jusqu'à V2-13.

ETAT: fini

## Journal V2-12d6 — reprise installation et session — 03-10-2026

- L'oracle rouge de suppression SQL est vert : `JetonPartageSession` prend le flash par renommage atomique puis supprime son fichier temporaire, sans instruction SQL destructive.
- L'installation contrôle strictement les 25 tables de secteurs présentes, dont `document_notes`, `document_liens`, `document_partages`, `document_collaboration_evenements` et `reconstruction_index_jobs`. La réinitialisation est vérifiée contre cette même liste exacte.
- Preuves ciblées : Corbeille 1/2, Installateur 4/21, PERF-1 2/9 et porte V2-01 (6 clauses) verts. Commits `84bb905`, `2732cf1`, `dd93dc1`.
- Rejeux `harness.ps1 -SansBanc` : 434/2 466/1 puis 434/2 465/1 côté unitaire ; charge p95 lecture 27 895 ms puis 2 795 ms. La machine hébergeait de nombreux processus PHP/Node externes ; la porte globale est à rejouer stabilisée.

ETAT: bloqué — le double harness ne respecte pas encore l'unique rouge mobile admis.

## Journal V2-12d7 — consolidation imposée par le juge — 03-10-2026

**Décision appliquée**

- La porte V2-01 et l’installateur contrôlent exactement **21 tables** et le plafond explicite de **21**. Motif du juge : les données de collaboration sont consolidées, aucune table superflue n’est ajoutée.
- `document_collaboration` remplace `document_notes`, `document_liens`, `document_partages` et `document_collaboration_evenements`. Son type est `note`, `lien`, `partage` ou `evenement`; les index couvrent fiche, liens des deux côtés, destinataires, révocation et empreinte SHA-256 unique du jeton. Notes, recherche plein texte, historique, Partagés avec moi et liens externes restent inchangés fonctionnellement.
- L’état de reconstruction vit dans `.ged/reconstruction-index.json` via `Registre` : verrou exclusif, fichier temporaire puis renommage. Le second lancement est refusé et la reprise après coupure demeure visible.
- La migration V2-12d est idempotente : elle marque chaque ligne copiée par sa table/id source, vérifie les comptes avant retrait, conserve les empreintes de jeton et les révocations, publie le dernier état de reconstruction dans le fonds puis seulement retire les cinq anciennes tables.

**Oracles**

- Rouge confirmé avant code : la liste 21 tables et `document_collaboration` étaient absents; le test de migration échouait sur l’absence de la cible.
- Vert : `V212dTest` **7 tests / 49 assertions**; `InstallateurTest` **5 tests / 25 assertions**. La migration de `gedv2` a repris **1 note, 1 lien, 1 partage révoqué, 3 événements**; les cinq anciennes tables n’existent plus.

**Rejeux globaux**

- Les deux essais lancés n’ont pas atteint la production de `recette/registre.json` (le dernier reste celui de 15:29:50 sur `dd93dc1`). Les processus PHP/Node externes restent présents; aucun chiffre de rejeu global n’est donc prétendu.

ETAT: bloqué — harness global non exécutable jusqu’à disponibilité d’un poste stabilisé; résultats ciblés et migration verts.

## Journal lot ged-parite-masse (10-10)

- Nouveau `src/Socle/ModificationMasse.php` : un lot de documents reçoit la MÊME opération, mais CHAQUE
  document passe par le service unitaire (`DepotFichiers::mettreAJour` / `miseALaCorbeille`) : même
  `.meta.json`, mêmes versions, même trace `document_deplacements`, zéro suppression (corbeille). Actions :
  `type`, `emetteur`, `etiquettes_ajouter`, `etiquettes_retirer`, `dossier`, `corbeille`. ACL `modifier`
  vérifiée par document (`DroitsDossiers`), bilan `traites`/`refuses` avec raisons ; journal d'audit
  `modification_masse` en ajout seul. Traitement par paquets courts (50 par défaut, 100 max) avec curseur
  dans `.ged/modification-masse.json` via `Registre` : 500 documents passent, une coupure reprend au
  dernier point publié.
- `src/Socle/EcranBibliotheque.php` : résolution unique des filtres (`resoudre`) partagée par la liste
  paginée et par la sélection « tout le résultat filtré » (`idsFiltres`) — la sélection applique la MÊME
  clause ACL que la liste ; état `?masse=` exposé au gabarit ; lien « droits du dossier » du dossier actif
  (permission `dossiers:gerer` ou `*`). `src/Socle/Module.php` : `POST /bibliotheque/masse` (premier
  paquet + bilan) et `POST /bibliotheque/masse/{id}/tranche` (paquet suivant), refus nommés.
- Preuves : `tests/php/Socle/ModificationMasseTest.php` (4 tests / 86 assertions : refus lecture seule,
  effets unitaires, 500 docs en tranches de 50 avec service neuf à chaque tranche, corbeille) ;
  E2E `tests/e2e/parite-masse.spec.ts` (5 parcours). `tests/oracles/` et le contrat `Contrats\Depot`
  ne changent pas.

## Journal lot ged-socle-reconstruction (11-10) — compteur cohérent de la reconstruction (constat personas)

- `src/Socle/ReconstructionIndex.php` : le total de `lancer()` est désormais le périmètre réellement relu
  (`IndexPleinTexte::aRelire()`), plus jamais le nombre de lignes `documents`. Les documents vivants hors
  fonds sont comptés et nommés à part (`absents`, `absents_noms`) et remontés par `etat()`. La fin forcée
  `faits === 0 ? total : 0` de `avancer()` disparaît : l'avancement se cumule, sans tranche fantôme.
- Oracle : `tests/php/Socle/ReconstructionCompteurTest.php` (rouge avant code : total 7 au lieu de 6,
  4 tranches au lieu de 3 ; vert après, 2 tests / 22 assertions). Oracle E2E par l'écran :
  `tests/e2e/reconstruction-index.spec.ts` (+ `preparer-reconstruction-index.php`), fonds de 27 documents
  dont un absent, mutation vérifiée.
- **Fichiers hors du secteur strict, touchés par cette correction transversale** (mission du lot, tracés
  ici plutôt qu'en Demandes) :
  - `src/Recherche/IndexPleinTexte.php` — ajoute `aRelire()`, unique définition du périmètre partagée par
    `synchroniser()` et la reconstruction. Aucun autre comportement de la synchronisation ne change ;
  - `src/Ui/Application.php` + `templates/ecrans/application.twig` — exposent la barre/pourcentage et le
    bilan des absents. À reprendre par le secteur Interface au prochain passage sur cet écran.
- Preuves : PHPUnit complet 565 tests / 3131 assertions / 1 skip ; PHPStan niveau 6, 0 erreur, baseline
  vide ; E2E ciblé vert (1 passed), rouge sous mutation. Détail : `docs/lots/ged-socle-reconstruction.md`.

(fin du journal du lot ged-socle-reconstruction)


### Jugement lot ged-socle-reconstruction (juge, 11-10) — fusionné

- Copie du juge : PHPStan 0, PHPUnit 565 tests vert. Le total de la reconstruction est désormais le périmètre que `synchroniser()` relit (`IndexPleinTexte::aRelire`, définition unique), les documents vivants absents du fonds sont comptés et nommés à part.
- Défaut trouvé à la relecture et corrigé par le juge, oracle d'abord : un fichier qui disparaît APRÈS le lancement laissait la tâche « en cours » pour toujours (plus aucune tranche ne relisait rien). Elle se termine désormais et compte l'`ecart`. Reste à l'afficher dans le bilan de l'écran Application (petit ajout, prochain lot Interface).
- **Fait au lot ged-finitions-1 (11-10)** : le bilan de l'écran Application affiche l'`ecart` non nul (`data-testid="reconstruction-ecart"`) en plus des absents nommés — oracle de rendu `tests/php/Ui/ApplicationReconstructionEcartTest.php` et parcours E2E où un fichier disparaît pendant la reconstruction (journal dans `docs/secteurs/interface.md`).
## Journal lot ged-parite-modele-3 (12-10) — reste du modele Paperless et categories voisines

- `src/Socle/Fichiers.php` : `nomPublic()` (nom public « AAAA-MM-JJ titre.ext », extension deduite du
  MIME, comme `Document.get_public_filename`) et `extensionSupportee()` (liste fermee, deterministe).
- `src/Socle/Champs.php` : natures `url` et `lien` (DOCUMENTLINK), validation par valeur quel que soit
  le type PHP (`validerValeur`), schemas URL admis bornes ; la nature ne se change toujours pas apres
  creation et les valeurs vivent dans le `.meta.json`.
- `src/Socle/Vues.php` : reglages d'affichage d'une vue enregistree (`SavedView` : `display_fields`,
  `display_mode`, `page_size`, `show_on_sidebar`, `show_on_dashboard`, `sort_field`, `sort_reverse`),
  listes fermees `AFFICHAGES`, `MODES`, `TRIS`, et `tableauDeBord()` / `barreLaterale()`.
- `src/Socle/Etiquettes.php` : etiquette = nom + couleur `#RRGGBB` + boite de reception (`Tag.color`,
  `Tag.is_inbox_tag`), dans `.ged/etiquettes.json` ; jamais de suppression.
- `src/Socle/Preferences.php` : preferences d'interface par utilisateur (`UiSettings`) a cles bornees,
  dans `.ged/preferences.json`.
- `src/Socle/Matching.php` : `MatchingModel` (nom, motif, algorithme, `is_insensitive`) qui delegue la
  decision a `Classement\Correspondance` (algorithmes Paperless deja rejoues).
- `src/Socle/Taches.php` + `src/Socle/EcranTaches.php` : suivi des traitements (`PaperlessTask`,
  `TaskName`, `TaskType`) SANS Celery/Redis ; journal en ajout seul dans `.ged/taches.json` et reflet de
  la file reelle `ingestion_travaux`. Ecran `/taches` (statut, horodatage, resultat, acquittement).
- `src/Socle/EcranVues.php` + `/vues` : creer et nommer une vue, choisir les champs affiches, le mode,
  la taille de page, le tri, le tableau de bord et le menu lateral.
- `src/Socle/ModeleDroits.php` : traduction des permissions Django (`PaperlessObjectPermissions`) vers
  les niveaux GEDv2 (`lire`, `deposer`, `modifier`, `gerer`) ; le controle reste dans `DroitsDossiers`.
- `src/Socle/ModificationMasse.php` : action `proprietaire` (adaptation GEDv2 de `set_permissions`).
- `src/Socle/Collaboration.php` + `src/Socle/Migrations.php` et `Schema::assurerColonneVersionPartage` :
  version partagee d'un lien externe (`ShareLink.file_version`), migration versionnee non destructive
  (montee idempotente, retour refuse si un partage vise une version precise).
- Preuves : rejeu `tests/php/Parite/ModeleResteTest.php` (64 vecteurs Paperless, 9 familles, 100 %),
  `tests/php/Socle/ModelesResteTest.php` (8 tests), `tests/php/Socle/MigrationModeleTest.php` (4 tests),
  E2E `tests/e2e/taches.spec.ts` et `tests/e2e/vues.spec.ts` (menus, liens, boutons de l'ecran).
- Parite : `tools/parite/extraire-modele-reste.py` (lecture seule) et 64 vecteurs commis ;
  `tools/parite/corriger-correspondance-modele-reste.php` ; phase 7 du rapport. Mesure : 529 / 780
  couverts, parite stricte 67,82 %, hors exclusions 72,17 %. Modele 310/313, permissions 11/12,
  masse 17/17, correspondance 13/13, commande 13/17, chaine 57/60.

## Demandes du lot ged-parite-modele-3

- **Securite** : `src/Securite/DroitsRoutes.php` a recu cinq lignes (Socle) — `POST /metadonnees/etiquette`,
  `GET /taches`, `POST /taches/{id}/accuser`, `GET /vues`, `POST /vues`, `POST /vues/{id}` et leur
  resolution parametree. Aucune autre ligne n'a bouge ; a relire au prochain passage sur les droits.
- **Interface** : `templates/ecrans/application.twig` a recu deux liens d'administration (suivi des
  traitements, vues enregistrees) et `templates/ecrans/metadonnees.twig` une section Etiquettes. A
  reprendre au prochain passage sur l'ecran Application.

## Journal lot socle-Yii3, étape 1 — les droits sur yiisoft/rbac (02-12-2026, OPO)

Branche `ged/socle-yii3`, rapport détaillé `docs/rapports/lots/socle-yii3-droits.md`. Décision d'Olivier :
la GED bascule par étapes sur des composants Yii3 ; les droits passent en premier car ils seront partagés
avec K-Time.

**Fait**
1. `src/Socle/BaseYii.php` : connexion `yiisoft/db` + `db-mysql` depuis `Config` (mêmes `DB_*`), `ArrayCache`
   en mémoire, garde `BasesAutorisees` avant ouverture, une instance par base.
2. `src/Securite/RbacSchema.php` : les 3 tables officielles rbac par les migrations de `vendor/yiisoft/rbac-db`
   (via `yiisoft/db-migration`, historique `migration`), appelées UNIQUEMENT par `tools/installer.php`
   (pose neuve et nouveau mode idempotent `--migrer`). Aucun chemin HTTP. Adoption sans recréation.
   Le plafond passe de 21 à **25 tables** (21 métier + 3 rbac + historique) ; `InstallateurTest` et
   l'installateur suivent. Moteur InnoDB forcé en session (MyISAM par défaut sur le poste : clé composite
   > 1 000 octets), et contrôles de clés étrangères coupés le temps du `--remplacer`.
3. `src/Securite/MigrationDroits.php` + `tools/migrer-droits-rbac.php` : rôles, permissions, enfants,
   affectations (compte + groupes), journalisés ; `--verifier` sans écriture ; `--verifier --simuler` pour
   une copie d'instance en lecture seule. L'administrateur porte explicitement toutes les permissions
   déclarées : **aucun joker**. Anciennes tables intactes.
4. Équivalence : gedv2_test **145 couples (5 comptes × 29 permissions), 0 divergence** ; copie `kged_coque`
   en lecture seule **29 couples (1 compte × 29), 0 divergence**, 21 tables avant/après.
5. `src/Securite/Droits.php` : décision centrale sur `Manager::userHasPermission`, liste de session issue
   du Manager, refus des comptes désactivés ; `GardeCentrale` et `Authentification` branchés par le Module ;
   `DROITS_MOTEUR=rbac` (défaut) / `ancien`. `DroitsRoutes` inchangé, droits par dossier inchangés.
6. Écritures `creerRole`, `modifierRole`, `donnerPermission`, `retirerPermission`, `affecterRole` par le
   Manager puis ancienne table ; `POST /administration/comptes`, `GET /administration/roles` et la couche
   données de l'écran Permissions passent par le service. Gabarits Twig inchangés.

**Preuves** : oracles BaseYii 4/8, RbacSchema 2/13, MigrationDroits 7/122, DroitsService 6/31,
EcrituresDroits 5/27, Installateur 5/25 ; PHPStan niveau 6 à 0 erreur. Suite complète rejouée : 1 038 tests /
18 221 assertions, 20 erreurs et 19 échecs TOUS d'environnement (PyMuPDF absent, API Infomaniak, disque C: à
100 % — MariaDB « No space left on device » ; un échec de parité repasse seul). Aucune régression imputable au
lot après correction de deux défauts qu'elle avait révélés (DB_NAME non restauré, garde zéro suppression).

**Porte qualité (ECC)** : analyse statique verte ; revue php/security/silent-failure appliquée (SQL
paramétré, codes validés, aucune erreur avalée, `*` refusé à l'écriture) ; constat motivé : double écriture
PDO/Yii non atomique entre deux connexions (erreur remontée, resynchronisation par le script).

**Demandes**
- **Jonctions** : les créations/mises à jour de comptes et groupes de `RessourcesApi` doivent appeler
  `Droits::affecterRole` (et synchroniser les membres), sinon un compte créé par l'API reste sans
  affectation rbac tant que la migration n'est pas rejouée.
- **Interface** : rien dans ce lot (gabarits intacts) ; un lot ultérieur pourra exposer les gestes
  créer/modifier un rôle et donner/retirer une permission, le service est prêt.

Commits : `afd20bc`, `9d8b238`, `fa05c73`, `600db86`, `9983efc`, `a725c2c`, `a6881fe`, `15233d7`, `1ac210d`, `4c49684`. Aucun push.

ETAT: fini

## Journal lot socle-Yii3, étape 2 — le schéma par migrations (03-12-2026, OPO)

Branche `ged/socle-yii3-schema`, rapport détaillé `docs/rapports/lots/socle-yii3-schema.md`.

**Fait**
1. `migrations/` : une migration « état initial » par secteur (Socle, Sécurité, Ingestion, Classement, Recherche,
   Workflows, Jonctions), chaînes SQL reprises à l'identique des anciens `Schema::installer`, plus les migrations
   officielles rbac. Une nouvelle migration résout l'écart constaté : `securite_totp` (auparavant créée par une requête
   HTTP) ; aucune autre table n'est ajoutée.
2. `Ged\Socle\ApplicateurMigrations` : moteur unique (yiisoft/db-migration, historique `migration`), adoption sans DDL
   d'une base déjà au schéma, convergence idempotente d'une base plus ancienne.
3. `tools/mettre-a-niveau.php` : LE chemin de mise à niveau (migrations puis droits rbac et vérification d'équivalence,
   code de sortie non nul au moindre écart) ; `tools/installer.php` pose une base neuve par les mêmes migrations.
4. Plus aucun DDL dans `src/` : `Schema::*` délègue aux migrations ; `Totp::assurer()` supprimé (table par migration).
   `DdlHorsHttpTest` le prouve par analyse statique et par compteurs de session.

**Preuves** : `SchemaMigrationsTest` 4/125 (schéma neuf = 25/25 tables identiques à la fixture prise avant la bascule,
+ `securite_totp` ; adoption 8 migrations sans un seul DDL) ; `DdlHorsHttpTest` 9/19 ; `InstallateurTest` 5/25
(26 tables) ; oracles de base peuplée ci-dessous ; PHPStan niveau 6 à 0 erreur.

**Oracle base peuplée** : `kged_niveau` importée du dump `kged_local-coque.sql` (21 tables, 771 lignes) →
`tools/mettre-a-niveau.php` : 3 migrations appliquées (2 rbac + TOTP), 7 adoptées, **771 lignes avant / 771 après,
0 écart par table**, droits **1 compte × 29 permissions, 0 divergence** ; relance : « a jour ». Base supprimée ensuite.

**Décision assumée** : le plafond passe de 25 à **26** tables (21 métier + `securite_totp` + 3 rbac + historique).
La table TOTP existait déjà en pratique, créée à la demande ; elle devient versionnée pour supprimer le DDL HTTP.

**Passe 2 (correcteur, 02.12 22 h)** : oracles rejoués à l'identique — `kged_niveau` 21 tables / 771 lignes →
3 appliquées, 7 adoptées, **771/771 lignes, 0 écart**, 1 compte × 29 permissions, 0 divergence, relance « a jour » ;
`kged_neuf` installée (26 tables) puis « a jour » ; base `kn_courrier` refusée (code 1) ; bases de travail
supprimées, `kged_local` intacte. Nouveau `MiseANiveauTest` 3/13 sur la commande réelle (à jour, migration en
attente puis relance, base refusée). Oracles ciblés 18/169 ; PHPStan 0 ; suite complète 1 047 tests /
18 541 assertions, 14 échecs PDF/A d'environnement.

**Passe 3 (correcteur, 03.12)** : audit du périmètre ; seul trou de preuve comblé — `MiseANiveauTest` prouve
désormais qu'une divergence de droits (affectation déviée par un trigger, 15 divergences) est nommée et rend
le code de sortie 1 (oracle rouge en neutralisant la garde, puis vert). Oracles (a) et (b) rejoués par les
commandes réelles : `kged_neuf` 26 tables / 25-25 identiques / « a jour » ; `kged_niveau` 21 tables /
771 lignes → 3 appliquées, 7 adoptées, 771/771, 0 écart, 0 divergence, relance « a jour » ; bases
supprimées, `kged_local` intacte. `MiseANiveauTest` 4/17 mesuré à part, autres classes d'oracle vertes
dans la suite ; PHPStan 0 ; suite complète 1 048 tests / 18 545 assertions, 14 échecs PDF/A
d'environnement. Commit `9173709` + ce rapport/journal. Aucun push.

**Passe 4 (correcteur, 03.12 00 h)** : audit des branches d'exploitation encore non prouvées, sans refaire
l'existant. (1) `MiseANiveauTest` couvre désormais le geste réel `php tools/mettre-a-niveau.php` SANS
argument (base de la configuration, environnement enfant explicite `DB_NAME=gedv2_test`) puis la relance,
et la forme `--base=` ; oracle prouvé rouge en neutralisant le chemin par défaut, puis vert (outil inchangé).
(2) Le détecteur de DDL statique de `DdlHorsHttpTest` voit aussi les méthodes de construction de schéma
Yii/PDO (`createTable`, `dropColumn`, …) et il est lui-même testé ; oracle prouvé rouge par une infraction
injectée dans `src/Socle/Schema.php`, puis vert après restauration. Chiffres mesurés séparément :
`SchemaMigrationsTest` 4/125, `InstallateurTest` 5/25, `MiseANiveauTest` 6/30, `DdlHorsHttpTest` 10/28 —
**25 tests / 208 assertions** verts ; PHPStan niveau 6 à 0 erreur. Suite complète non relancée (famille
PDF/A d'environnement, un test ciblé dépasse 10 min) ; `kged_local` intacte, bases de travail supprimées.
Commits `0fbcb7d`, `2cd601f` + ce rapport/journal. Aucun push.

**Passe 5 (correcteur, 03.12 01 h)** : deux dernières branches du périmètre prouvées, sans refaire l'existant.
(1) `MiseANiveauTest` couvre l'ÉCHEC de l'étape migrations (historique `migration` illisible) : l'outil nomme
l'erreur et rend le code 1, sans afficher « Equivalence » ; oracle rouge en neutralisant la garde de sortie,
puis vert. (2) `DdlHorsHttpTest` scanne aussi les points d'entrée INDIRECTS (`Base::assurerBase`,
`ApplicateurMigrations`, `RbacSchema`, `Migrations::monter`) et l'entrée HTTP `public/`, commentaires PHP
retirés ; oracle rouge par deux appels injectés dans `src/Socle/Collaboration.php` et `public/index.php`,
puis vert après `git checkout`. Oracles (a) et (b) rejoués : `kged_neuf` 26 tables, 25/25 identiques,
0 écart, « a jour », 1 compte × 29 permissions, 0 divergence ; `kged_niveau` 21 tables / 771 lignes →
3 appliquées, 7 adoptées, 771/771 lignes sur les 21 tables d'origine, 0 écart, schéma 21/21 identique,
0 divergence, relance « a jour » ; bases supprimées, `kged_local` intacte. Oracles ciblés
`SchemaMigrationsTest` 4/125, `InstallateurTest` 5/25, `MiseANiveauTest` 7/34, `DdlHorsHttpTest` 12/38 —
**28 tests / 222 assertions** verts ; PHPStan niveau 6 à 0 erreur. Suite complète : **1 054 tests /
18 581 assertions, 14 échecs d'environnement PDF/A (mêmes classes qu'aux passes 2-3), 4 avertissements,
2 sautés**, en 23 min 18 ; aucun échec de schéma, migration ou droits.
Commits `70b48d4`, `ca76d6b` + ce rapport/journal. Aucun push.

**Passe 6 (correcteur, 03.12 02 h) — rebase sur `origin/v2`** : la porte avait refusé le lot pour un conflit
au rebase. Rebase fait sans affaiblir un test. Conflit résolu sur deux fichiers :
`src/Recherche/Schema.php` (la recette rc2 d'`origin/v2` impose `COLONNES_PLEIN_TEXTE = [titre, emetteur,
contenu]` et le remplacement d'un index trop court ; le DDL reste dans la migration, `Schema` délègue) et
`tools/installer.php` (bloc migrations + bloc manifeste d'empreintes d'`origin/v2`, plafond 26 tables).
Adoption : un index `(titre, contenu)` n'est pas adopté, `up()` le remplace ; un index déjà à trois colonnes
est adopté sans DDL. Fixture **recapturée** depuis l'ancien installateur d'`origin/v2` (worktree détaché) :
`schema-initial-2026-12-03.json`, une seule section modifiée (`recherche_textes.index`). Oracles rejoués :
(a) `kged_neuf` 26 tables, **25/25 identiques, 0 écart**, « a jour », 1 compte × 29 permissions, 0 divergence ;
(b) `kged_niveau` 21 tables / 771 lignes → **4 appliquées, 6 adoptées**, **771/771 lignes, 0 écart par table**,
25 tables de référence identiques à la fixture + TOTP, droits **1 compte × 29 permissions, 29 couples,
0 divergence**, relance « a jour », `--verifier` 0 divergence ; bases `kged_fixture`, `kged_neuf`,
`kged_niveau` supprimées, `kged_local` intacte. Oracles ciblés **30 tests / 230 assertions** verts ;
PHPStan niveau 6 à 0 erreur. Constat hors secteur noté en Demandes : `Jonctions\Catalogue` interroge
`MATCH(titre, contenu)` sur un index à trois colonnes (repli LIKE, à aligner côté Jonctions).
**Suite complète** : **1 096 tests, 18 764 assertions, 14 échecs, 0 erreur, 4 avertissements, 2 sautés**
(48 min, machine chargée) ; les 14 échecs sont la famille PDF/A d'environnement, aucun de schéma/migration/droits.
Deux incidents tracés : (1) une cascade d'erreurs depuis `ClassesMetadata\CarteTest` (« version » déjà
présente) au premier passage, **non reproduite** par le préfixe seul (262 tests) ni par 40 cycles
installer/relance — pollution de `gedv2_test` par une exécution concurrente, pas un défaut du schéma ;
(2) **3 erreurs réelles** de Parite (`ApiQuatreJetonTest`, `ApiQuatreTotpTest`) : leurs amorces installent
le seul schéma de Sécurité, qui ne posait pas `securite_totp` (avant, `Totp::assurer()` la créait à la
demande). Correctif : `Ged\Securite\Schema::installer()` applique aussi la migration
`M261203000250SecuriteTotp` (compatibilité des anciens appelants et des tests) ; le chemin HTTP ne crée
toujours rien. Ciblé après correctif : **17 tests / 64 assertions** verts (2 classes Parite +
`DdlHorsHttpTest`). Commit de cette passe + rapport/journal. Aucun push.

**Passe 7 (correcteur, 03.12 05 h) — d'où vient le refus de la porte** : la porte a re-refusé le lot pour un
conflit au rebase sur `origin/v2`, alors que le rebase de la passe 6 est fait. Diagnostic aux deux bouts :
`origin/v2` = `bd87a6d` ; le tip **publié** de la branche = `f6cced7`, c'est-à-dire l'état d'AVANT le rebase ;
`git merge-tree --write-tree origin/v2 f6cced7` → conflit sur `src/Recherche/Schema.php` et
`tools/installer.php`, exactement ce que la porte a vu. Le tip **local** (`1736785`) : `git rebase origin/v2` →
« up to date » (0 commit à rejouer) et `git merge-tree --write-tree origin/v2 HEAD` → **aucun conflit**. Le
conflit est donc résolu dans la branche ; seule la copie publiée est en retard, et l'agent ne pousse pas.
**Action du pilote** : `git push --force-with-lease=ged/socle-yii3-schema:f6cced7 origin ged/socle-yii3-schema`
(l'historique a été réécrit), puis rejeu de la porte. Vérifié que la résolution ne perd rien d'`origin/v2` :
`COLONNES_PLEIN_TEXTE` (titre, emetteur, contenu) dans la migration + fixture ; bloc « manifeste d'empreintes »
de `tools/installer.php` intact (ligne 145) ; plafond 26 tables ; aucun test affaibli. Rejoué sur le tip final :
oracles ciblés **30 tests / 230 assertions** verts (`SchemaMigrationsTest`+`DdlHorsHttpTest` 16/163,
`InstallateurTest`+`MiseANiveauTest` 12/59, `Recherche\SchemaTest` 2/8) ; PHPStan niveau 6 **0 erreur** ; scan
`src/`+`public/` sans DDL ni point d'entrée indirect ; **suite complète : 1 096 tests, 18 764 assertions,
14 échecs (famille PDF/A d'environnement, les mêmes qu'aux passes 2-6), 0 erreur, 4 avertissements, 2 sautés**
(38 min 59). Aucune base créée, `kged_local` non ouverte, aucun push. Commit de cette passe + rapport/journal.

ETAT: fini

## Journal lot socle-Yii3, étape 3 — validation des saisies (03-12-2026, OPO)

Branche `ged/socle-yii3-validation`, rapport détaillé `docs/rapports/lots/socle-yii3-validation.md`.

**Fait.** Un service `Ged\Socle\Validation` enveloppe `Yiisoft\Validator\Validator` (messages français par
catégorie de traduction, erreurs par champ dans la forme déjà lue par les gabarits) ; les saisies des
écrans et de l'API passent par des formulaires à règles déclarées (attributs + règles dynamiques
d'existence) ; l'API rend **422** avec `erreur.erreurs`. Aucun gabarit Twig modifié.

**Passe 2 (correcteur).** Tous les verbes REST restants sont branchés : étiquettes, types, champs,
vues, émetteurs, emplacements, comptes, groupes, partages, profil, jetons, préférences. Les aides ad hoc
`entier()`, `booleen()`, `exigerRoleActif()`, `parentEtiquette()` sont supprimées ; `Formulaire::obligatoire()`
gère la présence selon le verbe ; `PreferencesApi` borne les réglages connus ; `Emetteurs::algorithmeNormalise()`
expose la normalisation Paperless. L'oracle de parité du partage passe de 400 à 422 **avec la carte par
champ** (assertion renforcée, pas affaiblie).

**Preuves.** Oracles ciblés : `ValidationTest` 9/19 ; `ValidationApiReferentielsTest` +
`ValidationApiRessourcesTest` 16/101 ; suite API élargie 49/399. **PHPUnit complet hors pdf/A : 1 144 tests,
18 896 assertions, 2 sautés, sortie 0** (15 min 10 ; les 5 classes PDF/A restent l'échec d'environnement
connu, hors périmètre). PHPStan niveau 6, baseline vide : **0 erreur**. Revue ECC : aucune requête SQL
construite depuis une saisie, refus toujours nommés, aucun `catch` muet, `declare(strict_types=1)` partout.

**Commits.** `7781a8d`, `1963226`, `c22b516`, `e1e04d1`, `4aa8bbb`, `1e5bbdc` (passe 1) ; `3f3fcfc`
(API REST, passe 2), `da8a4b3` (nettoyage des oracles). Aucun push.

**Passe 3 (correcteur).** Six saisies d'écran restaient hors formulaires : partage interne
(`POST /documents/{id}/partages`), réglages de vue (`POST /vues/{id}`), création de workflow
(`POST /workflows/admin`), listes de valeurs (`/metadonnees/liste[/valeur]`), emplacements
(`POST /application/emplacement`) et valeurs des champs personnalisés (`POST /documents/champ`).
Sept formulaires les jugent désormais par règles déclarées (listes fermées, obligatoire, longueur,
courriel, date/nombre/montant, existence) ; `ChampsDocument` valide toutes les valeurs avant la
première écriture, donc plus d'écriture partielle du `.meta.json`. Oracles : **61 tests / 96
assertions** verts. **PHPUnit complet hors 5 classes PDF/A : 1 205 tests, 18 992 assertions, 2 sautés,
sortie 0** (14 min 08). PHPStan 0 erreur. Commits `60a8c5a`, `0d9ad28`, `5553f11`, `4a156bb`,
`dcc1fb1`, `e349c58`. Aucun push.


## Journal lot socle-Yii3, étape 3 — passe 4 : règles de permission (03-12-2026, OPO)

Dernier contrôleur de saisie sans formulaire : `POST /permissions/regles`. `ReglePermission` juge le
nom (obligatoire, 128), l'existence du groupe, d'un rôle **actif**, de la classe dans la nomenclature,
la clé de métadonnée et sa valeur, au moins une cible et au moins une capacité — refus avant écriture,
cause française nommée. Oracle rouge d'abord : **7 échecs sur 11** sur l'ancien code (rôle inconnu et
classe fantôme acceptés), puis **11 tests / 49 assertions verts** ; ciblé avec `tests/php/Permissions` :
**21 / 99**. PHPStan 0. PHPUnit complet sur la tête de branche : **1 239 tests, 19 153 assertions, 2
sautés, 14 échecs tous PDF/A d'environnement (antérieurs), aucun hors de ce domaine**. Commit
`75d861e`. Aucun push.

## Journal lot socle-Yii3, étape 3 — passe 5 : états d'émetteur et d'étiquette (03-12-2026, OPO)

Audit des branches `POST` des familles nommées après la passe 4 : deux saisies restaient hors
formulaires. `POST /application/emetteur` (`regle`, `actif`) et `POST /metadonnees/etiquette`
(`parent`, `boite`, `actif`) laissaient le service refuser en 400, et un état hors `0`/`1` valait
silencieusement « faux ». Quatre formulaires déclarés les remplacent : `EmetteurRegle` (identifiant
existant, algorithme dans la liste fermée avec alias Paperless normalisés, motif borné),
`EmetteurActif` (identifiant existant, état `0`/`1`), `EtiquetteParent` (les deux étiquettes
existantes, parente numérique, refus de l'auto-parenté, vide = racine) et `EtiquetteEtat`
(identifiant existant, état `0`/`1`). Les services gardent leurs contrôles pour les appelants hors
HTTP ; aucun gabarit modifié.

Oracles : **11 tests** ajoutés (6 émetteurs, 5 étiquettes), refus attendus en 422 par champ ;
ciblé `ValidationEcransTest` + `ValidationMetadonneesTest` : **28 tests / 107 assertions verts**
(13,3 s). **PHPUnit complet hors 5 classes PDF/A : 1 227 tests, 19 092 assertions, 2 sautés,
sortie 0 — vert** (9 min 49). PHPStan 0 erreur sur les six fichiers modifiés. Le verrou
`gedv2_test`, tenu par des passages concurrents, a imposé 9 minutes d'attente au ciblé ; aucun
processus d'une autre session n'a été tué. Commits `1ff5a87`, `9d6d5b2`. Aucun push.

ETAT: fini

## Journal lot socle-Yii3, étape 4 — un seul accès à la base (03-12-2026, OPO)

Branche `ged/socle-yii3-acces`, rapport détaillé `docs/rapports/lots/socle-yii3-acces.md`. Objet : une seule
connexion par requête, les requêtes des secteurs par `$db->createCommand($sql, $params)` (paramètres liés) et
`$db->transaction()`. Aucun gabarit, aucune règle métier, aucun schéma.

**Fait**
1. `Ged\Socle\BaseYii` est la SOURCE de connexion : `pdo()` rend `getActivePdo()`, `Base::pdo()` délègue.
   Même PDO des deux côtés (même `CONNECTION_ID`), transaction cohérente ; `oublier()` n'appelle plus
   `Connection::close()` (le `KILL CONNECTION_ID` de db-mysql tuait le PDO que l'appelant tient encore).
   `connexionPourPdo()` retrouve la connexion d'un PDO rendu par la fabrique (refus d'un PDO étranger) ;
   `pdoServeur()` est la seule fabrique de connexion sans base (installateur, dump). `new PDO` a disparu de
   `tools/installer.php`.
2. `BaseYii::lies()` : clés 1..n pour les paramètres POSITIONNELS (PDO refuse le marqueur 0) ; les tableaux
   littéraux sont écrits `[1 => …]`.
3. Gardes : `AccesBaseUniqueTest` interdit `new PDO` hors fabrique et toute NOUVELLE concaténation de valeur
   dans du SQL ; baseline `tests/oracles/socle/sql-concatenation.baseline` gelée, **75 → 67** lignes (56
   formes distinctes ; neuf occurrences corrigées, et `Workflows\Journal` passe `LIMIT $limite` en `LIMIT ?`,
   `$filtre` restant un fragment de condition). Le détecteur est éprouvé (formes vues, routes et paramètres
   liés écartés).
4. Portage mesuré (`pdo+prepare+query+exec`, texte) : Socle **82 → 33** (`DepotFichiers`, `Indexeur`,
   `Collaboration`, `Reconstructeur`), Sécurité **52 → 4** (plus aucune requête : `Authentification`,
   `Droits`, `DroitsDossiers`, `Groupes`, `Totp`, `MigrationDroits`, `Module`), Ingestion **26 → 16**
   (`Travaux`), Classement **5 → 0** (`Habitudes`), Recherche **19 → 9** (`IndexPleinTexte`), Workflows
   **32 → 8** (`Circuits`, `DepotWorkflows`, `Regles`, `Journal`, `Executions`), Aperçu **2 → 1** (`Source`),
   Jonctions **75 → 65** (`Jetons`), Parité 0/0 (aucun SQL). Total `src/` : **363 → 206** sites ; **159**
   `createCommand` ; **55 → 51** appels réels à `Base::pdo`. **26 des 33** `catch (\PDOException …)` — ceux
   dont le `try` contient une requête Yii3 — attrapent aussi `Yiisoft\Db\Exception\Exception` (sinon un schéma
   absent rendait 500) ; les 7 restés sur du PDO non porté gardent le catch PDO (PHPStan aurait vu un catch
   mort). Workflows vérifie ses trois tables par le schéma, sans requête.

**Preuves**
- `BaseYiiTest` 11 tests : PDO unique, attributs, transaction partagée, `oublier()`, PDO étranger — rouge
  avant le code (deux sessions 180226/180227), vert après.
- PHPStan niveau 6, baseline vide : **0 erreur**.
- PHPUnit par secteur, vert : Socle + Sécurité **362 tests / 2 065 assertions**, Workflows **127 / 543**,
  Recherche **30 / 166**, Jonctions **51 / 425**, Classement **195 / 785 (1 sauté)**, Aperçu **24 / 70** ;
  Ingestion **79 tests, 12 échecs TOUS PDF/A pré-existants** (CopieArchivage, PilotePdfA, RelancePdfA,
  TachePdfA : `contrôle partiel en échec : output_intent_srgb`, défaut de `ControlePdfA` face aux flux
  d'objets de Ghostscript 10.03, lot suivant de `docs/REPRISE.md`), aucun hors de cette famille.
- **Suite complète, passe 1** : 1 299 tests / 19 532 assertions, 16 échecs — 14 PDF/A pré-existants,
  `GabaritsGroupesTest` (500 au lieu de 422 sans `securite_groupes`) **corrigé** (le schéma est lu avant de
  requêter, les groupes manquants sont nommés), `PiloteAlertesTest` repasse seul. **Passe 2 (état final) :
  1 299 tests / 19 540 assertions, 14 échecs TOUS PDF/A pré-existants, 4 avertissements de la même
  famille, 2 sautés — aucun échec hors PDF/A.**
- **Contre-vérification de reprise 2 (03-12, OPO)** : arbre inchangé, aucun code à reprendre. PHPStan 0 ;
  ciblé 13 tests / 41 assertions ; suite complète 1 299 / 19 540, 14 échecs PDF/A, cause reproduite seule
  (`ConversionPdfA::convertir()` → `output_intent_srgb`, 14 min 44) ; `composer audit` propre. Mesures :
  `Base::pdo` 55 → 51, baseline 75 → 67, `RessourcesApi` 20 requêtes SQL, `Catalogue` 19, `Courriel` sans
  SQL (trois `->query(` XPath).
- **Contre-vérification de reprise 3 (03-12, OPO)** : aucun code du périmètre ne restait. Un défaut de test
  corrigé : `BaseYiiTest` affirmait `isActive() || true` (tautologie, jamais rouge possible) → assertion
  falsifiable **après** l'ouverture de la session (vérifié sur la connexion réelle : faux avant la première
  requête, vrai après ; commit `60d54c7`). PHPStan 0 ; ciblé 13 tests / 41 assertions ; **suite complète
  rejouée : 1 299 tests / 19 540 assertions, 14 échecs PDF/A, 4 avertissements, 2 sautés (15 min 41)**,
  aucun échec hors PDF/A ; `composer audit` propre. Mesure brute par secteur (base `5d9ef33`) : les neuf
  secteurs passent de **294 à 137** sites textuels (`prepare` 209 → 84, `query` 49 → 20, `exec` 4 → 1,
  `Base::pdo` 32 → 32 — connexion partagée, pas une seconde session) ; détail au §3 du rapport.

**Reste sur `Base::pdo()` (même connexion, donc transactions cohérentes)** : la liste exacte fichier:ligne
est dans le rapport (§4). Principaux : `EcranBibliotheque` (composition de `WHERE/ORDER BY/LIMIT`),
`Fonds`/`Export` (contrat `PDO` reçu), `Recherche\Service|Semblables|Ecran` (filtres typés),
`Jonctions\Catalogue|RessourcesApi|Appairage|Profil`, `Ingestion\Courrier\Traites|SourceAdresse`,
constats de schéma et de migration. Hors périmètre de la mission : `Ui`, `Edition`, `EspacePartage`,
`Fiche`, `Permissions`, `ClassesMetadata`, `Archivage`, `tools/banc/*`.

**Porte qualité (ECC)** : analyse statique verte ; revue php/security/silent-failure appliquée (valeurs
toujours liées, aucun joker, identifiants seuls concaténés depuis des listes fermées ; le `catch` muet de
`Collaboration::actualiserRecherche` trace désormais sa cause) ; TDD (oracle rouge d'abord, y compris le
détecteur statique — il ne voyait rien avant d'ajouter `<?php` à son analyse, défaut trouvé par son propre
test).

**Passe 3 (correcteur, 03.12) — refus de la porte, ref publié en retard** : la porte a re-refusé pour un
conflit au rebase sur `origin/v2`, alors que le rebase est fait. Diagnostic aux deux bouts : tip **local**
`924349a` (25 commits au-dessus d'`origin/v2` `807b78b`, 0 en retard) → `git rebase origin/v2` = « up to
date », `git merge-tree --write-tree origin/v2 HEAD` = **exit 0**, arbre `b19daca` ; tip **publié**
`origin/ged/socle-yii3-acces` = `5069462` (avant rebase) → `merge-tree` = **exit 1**, conflit unique sur
`src/Securite/MigrationDroits.php`, reproduit en rejouant `git rebase origin/v2` depuis `5069462`
(`CONFLICT` sur `ec66035`). La résolution est donc bien dans la branche (`$db = $this->db;` **et** le
commentaire de perf d'`origin/v2`, `getTableSchema()` sans `refresh` ; aucun test affaibli). **Action du
pilote** : `git push --force-with-lease=ged/socle-yii3-acces:5069462 origin ged/socle-yii3-acces`, puis rejeu
de la porte. Porte rejouée sur le tip local : PHPStan 6 **0 erreur** ; connexion + gardes **22 tests /
60 assertions** verts ; **suite complète 1 354 tests, 19 965 assertions, 0 échec, 0 avertissement, 2 sautés**
(8 min 16) ; `composer audit` propre ; mesures inchangées (9 secteurs `prepare` **209 → 98**, `query`
**49 → 28**, `Base::pdo` **31 → 27**, `createCommand` **1 → 159**). Détail :
`docs/rapports/lots/socle-yii3-acces.md`, § « Passe 3 ».

ETAT: fini
