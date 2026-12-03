# Lot socle-Yii3 — étape 2 : le schéma par migrations yiisoft/db-migration

Branche `ged/socle-yii3-schema` (partie d'`origin/v2`, étape droits rbac fusionnée) — nuit du 02 au 03.12.2026
— trigramme OPO. Base de test : `gedv2_test` uniquement ; aucune donnée réelle ni nom de client dans ce rapport.

## Ce qui est fait

| Point | Livré | Preuve |
|---|---|---|
| 1. Migrations Yii | `migrations/` (namespace `Ged\Migrations`, autoload composer) : une migration « état initial » par secteur — `Socle`, `Sécurité`, `Ingestion`, `Classement`, `Recherche`, `Workflows`, `Jonctions` — dont les chaînes SQL sont recopiées À L'IDENTIQUE des anciens `Schema::installer` (tables, colonnes, types, index, moteurs, commentaires). Les deux migrations officielles `vendor/yiisoft/rbac-db` font partie du même historique (`migration`). Moteur unique `Ged\Socle\ApplicateurMigrations` (yiisoft/db-migration) : adoption sans DDL d'une base déjà au schéma, convergence idempotente d'une base plus ancienne (les `up()` sont idempotents). | `tests/php/Socle/SchemaMigrationsTest.php` : 4 tests / 125 assertions (dont la commande réelle `tools/installer.php` comparée à la fixture). 10 migrations appliquées sur une base neuve, historique complet. |
| 2. Mise à niveau | `tools/mettre-a-niveau.php [base]` : applique les migrations en attente sur la base du `.env` (ou de l'argument), garde `BasesAutorisees` AVANT toute connexion, idempotent, sortie courte (« n migration(s) appliquee(s) », « a jour »), code de sortie non nul en cas d'échec. Exécute ensuite la migration des données de droits vers rbac PUIS sa vérification : toute divergence est nommée (compte, permission) et rend le code de sortie 1. | `tests/php/Socle/MiseANiveauTest.php` : **7 tests / 34 assertions** sur la commande réelle (à jour, migration en attente puis relance, base refusée code 1, divergence de droits nommée avec code de sortie 1, **échec de l'étape migrations code 1**, chemin SANS argument = base de la configuration puis relance, forme `--base=`) ; passages réels ci-dessous (`kged_niveau`). |
| 3. Installateur | `tools/installer.php` pose le schéma d'une base neuve EN APPLIQUANT les mêmes migrations ; plus aucun `Schema::installer` n'est appelé par l'outil. `--migrer` reste un alias de l'application idempotente et renvoie vers `mettre-a-niveau.php` pour la mise à niveau complète. Les classes `Ged\<Secteur>\Schema` sont réduites à des délégations vers la migration (elles ne contiennent plus aucun DDL) ; les anciennes migrations versionnées par secteur (Socle/Ingestion/Workflows, avec `retour()`) appellent les mêmes définitions. | `tests/php/Socle/InstallateurTest.php` : 5 tests / 25 assertions ; `SchemaMigrationsTest` : schéma neuf identique. |
| 4. Aucun DDL sur HTTP | Tout le DDL du dépôt est dans `migrations/` ; `src/` n'en contient plus un seul (une exception motivée : `Base::assurerBase()` crée la BASE, appelée uniquement par les outils CLI et les tests). `Totp::assurer()` — création de `securite_totp` pendant une requête HTTP — est supprimé ; la table vient de la migration `M261203000250SecuriteTotp` et l'activation nomme l'absence (outil à lancer) au lieu de créer. | `tests/php/Socle/DdlHorsHttpTest.php` : **12 tests / 38 assertions** — analyse statique de `src/` et de l'entrée HTTP `public/` (littéraux SQL, méthodes de construction de schéma Yii/PDO, ET points d'entrée indirects `Base::assurerBase`, `ApplicateurMigrations`, `RbacSchema`, `Migrations::monter`, commentaires retirés ; détecteurs eux-mêmes testés), compteurs de session `Com_create_table` / `Com_alter_table` / `Com_drop_table` avant/après l'activation TOTP et avant/après une adoption. |
| 5. Oracles | (a) base neuve : schéma comparé à une fixture `information_schema` prise AVANT la bascule (ancien installateur) ; (b) copie peuplée `kged_niveau` issue du dump `kged_local-coque.sql`, mise à niveau, lignes recomptées table par table, équivalence droits, relance, suppression. | Chiffres ci-dessous. |

## Chiffres

### Oracle (a) — schéma neuf identique à l'ancien

Fixture `tests/oracles/migrations/schema-initial-2026-12-03.json` : **25 tables**, photographiées depuis une
installation faite par l'ANCIEN installateur d'`origin/v2` avant la bascule (moteur, collation, colonnes, types,
nullité, défauts, commentaires, index avec préfixes, clés étrangères).

- Schéma produit par les migrations : **25 / 25 tables identiques** (`assertSame` table par table), 0 écart de
  colonne, de type, d'index ou de clé étrangère.
- Une seule table en plus : **`securite_totp`**, dont la forme est exactement l'ancien `CREATE TABLE` de
  `Totp::assurer()` (6 colonnes vérifiées). C'est la table qui était créée à la demande par un chemin HTTP ;
  elle devient versionnée pour satisfaire le point 4. Plafond porté de 25 à **26** tables.
- Adoption : sur une base déjà au schéma, **8 migrations du dépôt adoptées sans un seul DDL** (compteurs de
  session identiques avant/après), 2 migrations rbac déjà présentes, 0 migration rejouée ; second passage :
  **10 déjà, 0 appliquée, 0 adoptée**.

### Oracle (b) — base peuplée copiée puis mise à niveau

Source : `C:\ged-local\sauvegardes\kged_local-coque.sql` importé dans `kged_niveau` (base autorisée
`kged_<nom>`), puis **supprimée à la fin**.

| Mesure | Avant | Après |
|---|---|---|
| Tables | 21 | 26 (+2 rbac, +`migration`, +`securite_totp`) |
| Lignes (21 tables d'origine) | **771** | **771** |
| Écarts de comptage par table | — | **0** |
| Schéma des 21 tables d'origine | — | identique (0 écart ; les 25 de référence + TOTP sont conformes) |
| Droits (1 compte × 29 permissions) | — | **29 couples, 0 divergence** |

- Premier passage : `3 migration(s) appliquee(s)` (2 rbac + TOTP), `7 adoptee(s)` (schéma déjà en place).
- Second passage : **`Base « kged_niveau » : a jour`**.
- Base de travail supprimée après relevé (`kged_niveau`, ainsi qu'une base d'essai `kged_essai`).

### Tests et analyse statique

- `SchemaMigrationsTest` 4 tests / **125 assertions** (les migrations seules, puis la commande réelle d'installation) ; `DdlHorsHttpTest` 9 / 19 ; `InstallateurTest` 5 / 25 ; `MiseANiveauTest` 4 / 17 ;
  `RbacSchemaTest` 2 / 13 ; migrations historiques Socle 4/17, Courrier 4/23, Workflows 3/15 ; Recherche 2/8 ;
  droits rbac 7/122, service 6/32, écritures 5/27 ; parité TOTP 4/17 ; contrats 8/42.
- `php vendor/bin/phpstan analyse --memory-limit=1G` : **0 erreur**, niveau 6, baseline vide inchangée.
- Suite complète (passe 3, 26 min 19) : **1 048 tests, 18 545 assertions, 14 échecs, 4 avertissements, 2 sautés**.
  Les 14 échecs sont tous la famille PDF/A (`CopieArchivageTest` ×8, `PilotePdfATest`, `RelancePdfATest` ×2,
  `TachePdfATest`, `PdfaEcranTest` ×2 : conversion PDF/A en « echec », `filemtime` sur un fichier non produit) ;
  aucun ne touche le schéma, les migrations ou les droits. Même famille qu'au lot précédent (moteur PDF/A du poste).

## Décisions et points de vigilance

- **26 tables, pas 25.** La seule différence de schéma est `securite_totp` : elle existait déjà en pratique sur
  les bases où quelqu'un avait activé la 2FA (elle est présente dans `gedv2_test`), mais elle était créée par une
  requête HTTP. La versionner est la seule façon de tenir le point 4 sans perdre la fonction. Les 21 tables
  métier et les 3 tables rbac sont, elles, strictement identiques.
- **Adoption, pas rejeu.** Une migration « état initial » est marquée appliquée si toutes ses tables existent ET
  si les évolutions connues (colonnes `version`, `actif`, `proprietaire_id`, colonnes courrier, `ordre`,
  `absent_le`, index `k_statut`, `k_vivant`, `k_genre_ordre`, `ft_recherche`) sont présentes. L'index
  `ft_recherche` doit en outre couvrir EXACTEMENT `(titre, emetteur, contenu)` : un index `(titre, contenu)`
  d'une base plus ancienne n'est pas adopté, `up()` le remplace. Une base plus ancienne n'est PAS adoptée :
  son `up()` idempotent la fait converger (mêmes gardes que l'ancien code d'`origin/v2`).
- **Une seule source de vérité.** `installer.php` et `mettre-a-niveau.php` appellent le même
  `ApplicateurMigrations` ; les classes `Schema` ne portent plus que des constantes, des lectures et des
  délégations (contrats de tests et anciens appelants).
- **`mettre-a-niveau.php` écrit les droits.** Il exécute la migration des données rbac (idempotente) puis la
  vérification ; sur une copie de production, il faut donc une base accessible en écriture. La vérification seule
  reste possible par `tools/migrer-droits-rbac.php --verifier` (ou `--simuler` en lecture seule).
- **Anciens `Migrations` conservés.** Socle/Ingestion/Workflows gardent leur `monter`/`retour` (seul chemin de
  retour arrière, avec refus motivé en cas de perte de trace) ; ils appellent désormais les définitions des
  migrations. Les nouvelles migrations n'exposent pas de `down` : aucune descente destructrice n'est proposée.
- **Chargement des migrations.** La liste vient des fichiers `migrations/M<12 chiffres>*.php` du dépôt (tri par
  nom), plus les deux classes rbac connues ; une classe absente est nommée et fait échouer l'outil. Aucune entrée
  utilisateur n'entre dans les noms de classes ni dans le SQL.
- **Verrou de test.** `SchemaMigrationsTest` vide `gedv2_test` et la laisse dans un état d'installation fraîche ;
  il est soumis au verrou de `tests/bootstrap.php` comme le reste de la suite.

## Passe 2 — rejoué par le correcteur (02.12, 22 h)

Le lot était déclaré fini ; cette passe ne refait rien de fait : elle rejoue les oracles et ajoute le seul
test qui manquait — l'outil de mise à niveau, jusqu'ici prouvé par des passages manuels.

- Oracles ciblés : **18 tests / 169 assertions** verts (`SchemaMigrationsTest` 4/125, `InstallateurTest`
  5/25, `DdlHorsHttpTest` 9/19).
- `MiseANiveauTest` (nouveau, **3 tests / 13 assertions**) sur la commande réelle : base à jour → « a jour »
  et 0 divergence ; table TOTP retirée et migration dé-marquée → « 1 migration(s) appliquee(s) », table
  reposée, relance « a jour » ; base `kn_courrier` → refus nommé, code 1, avant toute connexion.
- Oracle (a) rejoué par la commande réelle : `tools/installer.php kged_neuf` → **26 tables**, puis
  `mettre-a-niveau.php kged_neuf` → **« a jour »**, 0 divergence ; base supprimée.
- Oracle (b) rejoué depuis le dump : `kged_niveau` = **21 tables / 771 lignes** ; premier passage
  « **3 migration(s) appliquee(s), 7 adoptee(s)** » ; après : 26 tables, **771 / 771 lignes**, **0 écart par
  table**, **1 compte × 29 permissions, 29 couples, 0 divergence** ; relance **« a jour »**. Base supprimée.
- PHPStan niveau 6 : 0 erreur. Suite complète après ajout du test : 1 047 tests / 18 541 assertions,
  14 échecs tous PDF/A (moteur du poste), 4 avertissements, 2 sautés.
- `kged_local` n'a PAS été ouverte ni modifiée par cette passe ; les seules bases de travail créées
  (`kged_niveau`, `kged_neuf`) ont été supprimées.

## Passe 3 — audit du périmètre et oracle manquant (03.12)

Le lot restait déclaré fini ; cette passe ne refait rien : elle vérifie chaque point et comble le seul
trou de preuve trouvé — le code de sortie non nul **quand les droits divergent**.

- **Point 2, branche non prouvée** : `MiseANiveauTest` couvrait « a jour », migration en attente et base
  refusée, mais aucune divergence > 0. Nouveau test `testUneDivergenceDeDroitsRendLeCodeDeSortieNonNul` :
  panne injectée au niveau du SGBD (trigger `BEFORE INSERT` sur `yii_rbac_assignment` qui déplace
  l'affectation vers un compte voisin), le compte réel reste sans droits ; la vérification relève
  **15 divergences**, les nomme (compte, permission, ancien/rbac) et rend le **code 1**. Oracle prouvé
  rouge en neutralisant volontairement la garde de sortie, puis vert après restauration.
- **Oracle (a) rejoué par les commandes réelles** : `tools/installer.php kged_neuf --admin=…` →
  **26 tables** ; comparaison `information_schema` à la fixture : **25 / 25 tables identiques, 0 écart**,
  `securite_totp` présente ; `mettre-a-niveau.php kged_neuf` → **« a jour »**, 0 divergence, code 0.
  Base supprimée.
- **Oracle (b) rejoué depuis le dump** : `kged_niveau` = **21 tables / 771 lignes** ; premier passage
  **3 appliquées, 7 adoptées**, puis 26 tables ; **771 / 771 lignes, 0 écart par table** ; schéma des
  25 tables de référence **identique (0 écart)** + TOTP ; **1 compte × 29 permissions, 29 couples,
  0 divergence** ; relance **« a jour »** ; `migrer-droits-rbac.php --verifier` : 0 divergence.
  Base supprimée.
- **Suite complète** : **1 048 tests / 18 545 assertions**, 14 échecs tous PDF/A d'environnement (les
  mêmes 14 qu'en passe 2), 4 avertissements, 2 sautés. Oracles ciblés : `MiseANiveauTest` **4 / 17** vert
  (mesuré à part) ; les trois autres classes (4/125, 5/25, 9/19) sont vertes dans la suite complète
  (un run ciblé groupé a été interrompu par le verrou partagé de `gedv2_test`, tenu par une autre
  session ; sans incidence, ces classes sont couvertes par la suite). PHPStan niveau 6 : 0 erreur.
- `kged_local` n'a PAS été ouverte ni modifiée ; les seules bases créées (`kged_niveau`, `kged_neuf`)
  ont été supprimées ; aucun push.

## Passe 4 — l'audit des chemins d'exploitation (03.12, 00 h)

Le lot restait déclaré fini ; cette passe ne refait rien : elle cherche les branches du périmètre encore
non prouvées. Deux trous de preuve trouvés, un oracle pour chacun, rouge d'abord.

- **Point 2, chemin par défaut non prouvé** : tous les tests passaient un nom de base explicite, alors que
  le geste d'exploitation est `php tools/mettre-a-niveau.php` **sans argument** (base de la configuration).
  Nouveau test `testSansArgumentLoutilViseLaBaseDeLaConfiguration` : la commande est lancée sans base,
  avec un environnement enfant **explicite** (`DB_NAME=gedv2_test`, jamais une instance), puis relancée ;
  sortie « Base « gedv2_test » : a jour », 0 divergence, code 0 les deux fois. Un second test couvre la
  forme `--base=gedv2_test`. Oracle prouvé **rouge** en neutralisant volontairement le chemin par défaut
  (« oracle rouge : chemin par defaut neutralise », code 1), puis vert après restauration de l'outil
  (l'outil lui-même n'a pas changé).
- **Point 4, détecteur de DDL incomplet** : l'analyse statique de `src/` ne voyait que les littéraux
  `CREATE/ALTER/DROP TABLE|DATABASE|INDEX|VIEW` ; une construction de schéma par l'API Yii/PDO
  (`->createTable`, `->dropColumn`, …) serait passée. Le détecteur est extrait et testé sur les deux
  formes ; oracle prouvé **rouge** en injectant une ligne `->createTable(...)` factice dans
  `src/Socle/Schema.php` (le test nomme le fichier fautif), puis vert après `git checkout` du fichier.
  `TRUNCATE` d'un index dérivé reste volontairement hors détection : ce n'est pas un changement de schéma.

**Chiffres** : oracles mesurés séparément, tous verts — `SchemaMigrationsTest` 4 / **125**,
`InstallateurTest` 5 / **25**, `MiseANiveauTest` **6 / 30** (contre 4/17), `DdlHorsHttpTest`
**10 / 28** (contre 9/19) : **25 tests / 208 assertions**. `phpstan analyse` niveau 6 : **0 erreur**.
La suite complète n'a pas été relancée dans cette passe : la famille PDF/A (déjà connue, 14 échecs
d'environnement) dépasse à elle seule le délai d'un test ciblé (une tentative sur `CopieArchivageTest`
a dépassé 10 minutes) ; aucun fichier de ce lot ne touche l'archivage PDF/A. `kged_local` n'a PAS été
ouverte ni modifiée ; `kged_niveau` et `kged_neuf` restent supprimées (vérifié : absentes de
`SHOW DATABASES`).

## Passe 5 — les deux dernières preuves du périmètre (03.12, 01 h)

Le lot restait déclaré fini ; cette passe ne refait rien : elle comble les deux branches du périmètre encore
non prouvées, puis rejoue les oracles de bout en bout.

- **Point 2, échec de l'étape migrations** : `MiseANiveauTest` couvrait « à jour », migration en attente,
  base refusée et divergence de droits, mais pas une panne de la migration elle-même. Nouveau test
  `testUneMigrationEnEchecRendLeCodeDeSortieNonNul` : historique `migration` volontairement illisible (table
  sans les colonnes attendues) ; l'outil nomme l'échec (`mise à niveau : SQLSTATE[42S22]…`), rend **code 1**
  et n'affiche pas l'étape « Equivalence ». Oracle prouvé **rouge** en neutralisant la garde de sortie du
  `catch` (code 0), puis vert après restauration.
- **Point 4, DDL indirect** : le scan statique ne voyait que les littéraux SQL et les méthodes Yii ; un écran
  pouvait encore appeler `Base::assurerBase` (CREATE DATABASE), `ApplicateurMigrations`
  (`mettreAJour`/`appliquer`) ou `RbacSchema::installer` sans être vu. `DdlHorsHttpTest` scanne désormais
  `src/` ET l'entrée HTTP `public/`, sur ces points d'entrée indirects, commentaires PHP retirés
  (`token_get_all`), et se teste lui-même. Oracle prouvé **rouge** par deux appels injectés
  (`src/Socle/Collaboration.php` et `public/index.php`) : les deux fichiers sont nommés, puis vert après
  `git checkout`.
- **Oracles rejoués** (chiffres ci-dessous) ; `kged_local` n'a PAS été ouverte ni modifiée, les bases de
  travail (`kged_neuf`, `kged_niveau`) ont été supprimées après relevé, aucun push.

### Chiffres de la passe 5

- Oracles ciblés mesurés séparément : `SchemaMigrationsTest` 4 / 125, `InstallateurTest` 5 / 25,
  `MiseANiveauTest` **7 / 34** (contre 6 / 30), `DdlHorsHttpTest` **12 / 38** (contre 10 / 28) —
  **28 tests / 222 assertions** verts. PHPStan niveau 6 : **0 erreur**.
- **Oracle (a)** : `tools/installer.php kged_neuf` → **26 tables** ; comparaison `information_schema` à la
  fixture : **25 / 25 tables identiques, 0 écart**, seule table ajoutée `securite_totp` ;
  `mettre-a-niveau.php kged_neuf` → **« a jour »**, 1 compte × 29 permissions, **0 divergence**, code 0.
  Base supprimée.
- **Oracle (b)** : `kged_niveau` importée du dump `kged_local-coque.sql` → **21 tables / 771 lignes**.
  Premier passage : **3 migration(s) appliquee(s), 7 adoptee(s)**, droits **1 compte × 29 permissions,
  29 couples, 0 divergence**. Après : **26 tables** ; les 21 tables d'origine gardent **771 / 771 lignes,
  0 écart par table** ; les 5 tables ajoutées sont `migration`, `securite_totp`, `yii_rbac_*` (total 864
  lignes, nouvelles tables comprises) ; schéma des 21 tables d'origine **21 / 21 identique à la fixture,
  0 écart**. Relance : **« a jour »** ; `migrer-droits-rbac.php --verifier` : **0 divergence**. Base
  supprimée.
- Suite PHPUnit complète : **1 054 tests, 18 581 assertions, 14 échecs, 4 avertissements, 2 sautés**
  (23 min 18). Les 14 échecs sont TOUS la famille PDF/A d'environnement, les mêmes qu'aux passes 2 et 3
  (`CopieArchivageTest` ×8, `PilotePdfATest`, `RelancePdfATest` ×2, `TachePdfATest`, `PdfaEcranTest` ×2) :
  le contrôle de surface `output_intent_srgb` ne voit pas l'OutputIntent parce que le Ghostscript 10.03 du
  poste l'écrit dans un flux d'objets compressé (vérifié sur une conversion manuelle : les objets 1 et 5
  portent bien `/OutputIntent`, `/GTS_PDFA1` et `/DestOutputProfile`). Aucun échec ne touche le schéma, les
  migrations ou les droits ; l'ingestion est hors périmètre de ce lot.

## Passe 6 — rebase sur `origin/v2` et index plein texte de la recette rc2 (03.12, 02 h)

La porte d'acceptation avait refusé le lot : **conflit au rebase sur `origin/v2`**. Le rebase est fait ;
aucun test n'a été affaibli, et la seule évolution de schéma arrivée entre-temps est reportée dans la migration.

- **Conflit résolu** (2 fichiers) :
  - `src/Recherche/Schema.php` : `origin/v2` (recette rc2) a ajouté `COLONNES_PLEIN_TEXTE = [titre, emetteur,
    contenu]` et fait remplacer un index `(titre, contenu)` trop court. Le comportement est conservé, mais le
    DDL reste dans la migration `M261203000500RechercheEtatInitial` (aucun `ALTER` dans `src/`) : `Schema`
    délègue `assurerIndexPleinTexte`, `assurerMoteur`, `assurerColonneAbsence`, `colonnesIndexPleinTexte`,
    et garde les lectures (`indexPleinTextePresent`, `pleinTexteUtilisable`).
  - `tools/installer.php` : le bloc « schéma par les migrations » (notre lot) et le bloc « manifeste
    d'empreintes dès l'installation » (`origin/v2`) coexistent ; plafond attendu **26 tables**, inchangé.
- **Adoption, pas rejeu** : une base qui porte l'ancien index `(titre, contenu)` n'est PAS adoptée —
  `manques()` compare les colonnes de `ft_recherche` à `COLONNES_PLEIN_TEXTE` et `up()` remplace l'index.
  Une base déjà à `(titre, emetteur, contenu)` est adoptée sans DDL.
- **Fixture recapturée, pas retouchée à la main** : `schema-initial-2026-12-03.json` est la photographie
  `information_schema` d'une base neuve posée par l'**ancien installateur d'`origin/v2`** (worktree détaché,
  `kged_fixture` supprimée ensuite). Diff sémantique avec l'ancienne fixture : **une seule section**,
  `recherche_textes.index` (`ft_recherche` passe de `(titre, contenu)` à `(titre, emetteur, contenu)`).
- **Oracle (a) rejoué** : `tools/installer.php kged_neuf` → **26 tables** ; comparaison à la fixture :
  **25 / 25 tables identiques, 0 écart**, seule table ajoutée `securite_totp` ;
  `mettre-a-niveau.php kged_neuf` → **« a jour »**, 1 compte × 29 permissions, **0 divergence**, code 0.
  Base supprimée.
- **Oracle (b) rejoué** : `kged_niveau` importée du dump `kged_local-coque.sql` → **21 tables / 771 lignes**.
  Premier passage : **4 migration(s) appliquee(s), 6 adoptee(s)** — les 4 appliquées sont les 2 rbac, TOTP et
  la migration Recherche (index remplacé) ; les 6 autres sont adoptées. Après : **26 tables** ; les 21 tables
  d'origine gardent **771 / 771 lignes, 0 écart par table** ; **droits 1 compte × 29 permissions, 29 couples,
  0 divergence**. Schéma : les 25 tables de référence sont **identiques à la fixture (0 écart)** + TOTP ;
  sur les 21 tables d'origine, la seule évolution est `recherche_textes` (index `ft_recherche`), c'est la
  convergence voulue, identique au schéma d'`origin/v2`. Relance : **« a jour »** ;
  `migrer-droits-rbac.php kged_niveau --verifier` → **1 compte, 29 couples, 0 divergence**. Base supprimée.
- **Tests** : oracles ciblés **30 tests / 230 assertions** verts (`SchemaMigrationsTest` 4/125,
  `InstallateurTest` 5/25, `MiseANiveauTest` 7/34, `DdlHorsHttpTest` 12/38, `Recherche\SchemaTest` 2/8) ;
  PHPStan niveau 6 : **0 erreur**.
- **Suite complète** : **1 096 tests, 18 764 assertions, 14 échecs, 0 erreur, 4 avertissements, 2 sautés**
  (48 min 07, machine chargée). Les 14 échecs sont TOUS la famille PDF/A d'environnement déjà connue
  (`CopieArchivageTest` ×8, `PilotePdfATest`, `RelancePdfATest` ×2, `TachePdfATest`, `PdfaEcranTest` ×2),
  aucun ne touche le schéma, les migrations ou les droits.
- **Deux incidents de test, tracés et corrigés** :
  1. Un premier passage complet a produit une cascade d'erreurs à partir de
     `ClassesMetadata\CarteTest` (« Column 'version' already exists »). Le même préfixe (262 tests) rejoué
     seul, puis un stress de 40 cycles installer/relance sur une base dédiée, ne l'ont pas reproduit : c'était
     une pollution de `gedv2_test` par une exécution concurrente (base de test partagée), pas un défaut du
     schéma. Le passage final est à **0 erreur**.
  2. Le passage suivant a révélé **3 erreurs réelles** : `Parite\ApiQuatreJetonTest` et
     `ApiQuatreTotpTest` activent TOTP en installant le seul schéma de Sécurité, qui ne posait pas
     `securite_totp` (avant, `Totp::assurer()` la créait à la demande). Correctif dans le périmètre du lot :
     `Ged\Securite\Schema::installer()` applique aussi la migration `M261203000250SecuriteTotp`
     (chemin de compatibilité des anciens appelants et des amorces de test) ; le chemin HTTP, lui, ne crée
     toujours rien. Oracles ciblés après correctif : **17 tests / 64 assertions** verts
     (les deux classes Parite + `DdlHorsHttpTest`).
- `kged_local` **non ouverte ni modifiée** ; seules `kged_fixture`, `kged_neuf`, `kged_niveau` (et une base
  de stress) ont existé, puis ont été supprimées.

## Passe 7 — le conflit de rebase ne vit plus que sur la branche PUBLIÉE (03.12, 05 h)

La porte d'acceptation a de nouveau refusé le lot : « conflit au rebase sur `origin/v2` ». Le diagnostic a été
fait aux deux bouts — la branche locale et la copie publiée sur `origin`.

| Objet | Valeur | Rebase / fusion sur `origin/v2` |
|---|---|---|
| `origin/v2` (cible) | `bd87a6d` — « classement: reprise passe 2 » (03.12 01:32) | — |
| Copie **publiée** de la branche (`refs/heads/ged/socle-yii3-schema`) | **`f6cced7`** = l'état d'AVANT le rebase de la passe 6 | `git merge-tree --write-tree origin/v2 f6cced7` → **CONFLIT** : `src/Recherche/Schema.php`, puis `tools/installer.php` |
| Copie **locale** (celle du lot) | `1736785`, 17 commits au-dessus d'`origin/v2` | `git rebase origin/v2` → « Current branch ged/socle-yii3-schema is up to date » (0 commit à rejouer) ; `git merge-tree --write-tree origin/v2 HEAD` → **aucun conflit**, aucune marque de conflit dans l'arbre |

Conclusion : **le conflit est résolu dans la branche** (passe 6). Ce que la porte a rejoué est l'ancienne copie
publiée, que l'agent n'a pas le droit de mettre à jour (aucun push dans ce lot). La passe 6 a réécrit l'historique
(17 commits rejoués) : la publication est donc un **force-push protégé**, action du pilote, puis rejeu de la porte.

> **Action du pilote** — publier le tip vérifié (`--force-with-lease` épinglé au vieux tip, pour ne rien écraser
> d'autre), puis rejouer la porte :
> `git push --force-with-lease=ged/socle-yii3-schema:f6cced7 origin ged/socle-yii3-schema`

### Ce que la résolution du conflit préserve d'`origin/v2` (vérifié fichier par fichier)

- **`src/Recherche/Schema.php`** : la recette rc2 d'`origin/v2` (émetteur dans l'index plein texte) est conservée —
  `COLONNES_PLEIN_TEXTE = [titre, emetteur, contenu]` vit dans la migration `M261203000500RechercheEtatInitial` et
  `Schema` y délègue par constante ; `colonnesIndexPleinTexte`, `indexPleinTextePresent`, `pleinTexteUtilisable`
  restent des lectures. Aucun `ALTER` ne subsiste dans `src/`.
- **`tools/installer.php`** : le bloc rc2 « manifeste d'empreintes dès l'installation » est intact (ligne 145) et
  coexiste avec le bloc « schéma par les migrations » du lot ; plafond 26 tables.
- **Fixture** `tests/oracles/migrations/schema-initial-2026-12-03.json` : 25 tables, `recherche_textes.index.ft_recherche`
  couvre bien `titre, emetteur, contenu` (3 colonnes FULLTEXT, relu dans le fichier).
- **Aucun test affaibli** : les diffs de `tests/` contre `origin/v2` n'ajoutent que des tests ; le seul chiffre qui
  bouge est le plafond 25 → 26 tables (`InstallateurTest`), justifié par la table TOTP versionnée.

### Oracles et analyses rejoués sur le tip final

- `SchemaMigrationsTest` + `DdlHorsHttpTest` : **16 tests / 163 assertions** verts.
- `InstallateurTest` + `MiseANiveauTest` : **12 tests / 59 assertions** verts.
- `Recherche\SchemaTest` : **2 tests / 8 assertions** verts.
- Total ciblé : **30 tests / 230 assertions**, 0 échec.
- `phpstan analyse --memory-limit=1G` : **0 erreur**, niveau 6, baseline vide inchangée.
- Scan `src/` + `public/` : aucun `CREATE/ALTER/DROP TABLE`, aucune méthode de construction de schéma, aucun appel
  indirect (`Base::assurerBase`, `ApplicateurMigrations`, `RbacSchema::installer`, `Migrations::monter`) — seul
  reste `Base::assurerBase` **défini** dans `src/Base.php`, appelé uniquement par les outils CLI et les tests.
- **Suite complète** (38 min 59, lancée sur ce tip) : **1 096 tests, 18 764 assertions, 14 échecs, 0 erreur,
  4 avertissements, 2 sautés** — exactement les mêmes 14 échecs PDF/A d'environnement qu'aux passes 2 à 6
  (`CopieArchivageTest` ×8, `PilotePdfATest`, `RelancePdfATest` ×2, `TachePdfATest`, `PdfaEcranTest` ×2 :
  conversion PDF/A en échec, `filemtime` sur un fichier non produit). Aucun échec de schéma, de migration ou de droits.
- Aucune base créée dans cette passe ; `kged_local` **non ouverte ni modifiée** ; aucun push.

## Reste (hors périmètre de ce lot)

- **Échecs PDF/A de la suite complète** (14) : environnement du poste (conversion PDF/A en échec), famille déjà
  connue ; aucun rapport avec le schéma. À rejouer sur un poste dont le moteur PDF/A est complet.
- **Déploiement de `k-ged.local`** : la base de l'instance n'a PAS été touchée par ce lot (seule `kged_niveau`,
  copie de travail, l'a été puis supprimée). La mise à niveau réelle se fait par
  `php tools/mettre-a-niveau.php kged_local`, après un dump, quand Olivier le décide.
- **Migrations descendantes** : non exposées (aucun `down` destructeur) ; les anciens `Migrations::retour` par
  secteur restent le seul retour arrière, avec refus motivé.
- **Validation des formulaires, écrans, CSS, gabarits** : hors périmètre, inchangés.

## Porte qualité (ECC)

- Analyse statique : PHPStan niveau 6, **0 erreur**, baseline vide inchangée.
- Revue du diff (php-reviewer, security-reviewer, silent-failure-hunter) :
  - **Injection** : le DDL est constitué de constantes recopiées ; les rares valeurs dynamiques sont des noms de
    tables/colonnes de constantes du code ou des identifiants de base validés (`^[A-Za-z0-9_]+$` + garde
    `BasesAutorisees`). Les données (rôles, permissions) passent par des marqueurs liés.
  - **Aucun `catch` muet** ajouté : `mettre-a-niveau.php` nomme l'échec (stderr « mise à niveau : … », code 1) ;
    l'activation TOTP sans table lève une erreur nommée qui dit l'outil à lancer.
  - **Zéro suppression** : aucune donnée utilisateur supprimée ; le code de migration ne fait que copier (anciennes
    tables de collaboration) comme avant. La seule suppression nouvelle est la suppression de la BASE d'essai par
    l'opérateur, hors produit.
  - **DDL hors HTTP** prouvé par analyse statique de `src/` et par compteurs de session ; plus aucun service ne
    crée de table.
  - `declare(strict_types=1)` partout, méthodes courtes, aucune donnée réelle dans la fixture (schéma seul).
- TDD : oracles écrits avant le code (fixture capturée avant bascule, tests `SchemaMigrationsTest` rouges tant que
  l'Applicateur n'existait pas — classe absente — puis rouges sur un type de colonne TOTP, corrigé), puis verts.

## Demandes aux autres secteurs

- **Jonctions** : `RessourcesApi` appelle `Totp::activer()` ; la table vient désormais des migrations. Aucune
  modification de code demandée, mais un poste qui n'a pas reçu `tools/mettre-a-niveau.php` répondra une erreur
  nommée au lieu de créer la table. À faire au déploiement de `k-ged.local`.
  - Constat de rebase, hors secteur : `src/Jonctions/Catalogue.php` (`idsRecherche`) interroge
    `MATCH(t.titre, t.contenu)` alors que l'index `ft_recherche` d'`origin/v2` couvre `(titre, emetteur,
    contenu)` ; MySQL refuse alors le MATCH, l'exception est attrapée et le repli LIKE répond. Le repli est
    correct, mais le chemin plein texte de cette API est systématiquement court-circuité. À aligner côté
    Jonctions sur `MATCH(t.titre, t.emetteur, t.contenu)` (aucune modification faite ici : hors périmètre).
- **Exploitation** : la mise à niveau d'une instance déployée se fait par `php tools/mettre-a-niveau.php kged_local`
  (jamais par un écran). Un dump préalable reste recommandé, comme pour `--remplacer`.
- **Interface** : rien (gabarits, CSS, écrans inchangés).

## État des commits

1. `c4b34ed` — migrations yiisoft d'état initial par secteur (SQL identique), applicateur et adoption,
   installateur sur les mêmes migrations, fixture de schéma et oracles (`SchemaMigrationsTest`, `InstallateurTest` 26).
2. `b9f323a` — `tools/mettre-a-niveau.php` : migrations puis migration des droits rbac et vérification
   d'équivalence, code de sortie non nul au moindre écart.
3. `262b135` — plus aucun DDL sur un chemin HTTP : `Totp::assurer()` supprimé (table par migration),
   `DdlHorsHttpTest` étendu (analyse statique de `src/`, compteurs de session).
4. `7307634` — ce rapport et le journal du secteur.
5. `ca246ce` — oracle supplémentaire : la commande réelle `tools/installer.php` comparée table par table à la fixture.
6. `682971f` — passe 2 : `MiseANiveauTest` (oracle de `tools/mettre-a-niveau.php` : à jour, migration en
   attente puis relance, base hors périmètre refusée).
7. `06d251b` — passe 2 : rapport et journal, oracles rejoués et chiffres du relevé final.
8. `9173709` — passe 3 : oracle du code de sortie non nul quand les droits divergent (divergence
   injectée au niveau du SGBD, nommée, code 1).
9. `5b9d30f` — passe 3 : rapport et journal, oracles (a) et (b) rejoués par les commandes réelles.
10. `0fbcb7d` — passe 4 : oracle du chemin par défaut de `tools/mettre-a-niveau.php` (base de la
    configuration, sans argument, puis `--base=`), prouvé rouge puis vert.
11. `2cd601f` — passe 4 : le détecteur de DDL de `DdlHorsHttpTest` voit aussi les méthodes de
    construction de schéma Yii/PDO, et il est lui-même testé (rouge sur une infraction injectée).
12. `1b8ebb6` — passe 4 : rapport et journal.
13. `70b48d4` — passe 5 : oracle de l'échec de l'étape migrations (code de sortie 1), prouvé rouge puis vert.
14. `ca76d6b` — passe 5 : le détecteur de DDL voit les points d'entrée indirects et l'entrée HTTP `public/`,
    commentaires retirés ; prouvé rouge par deux appels injectés.
15. `32ee13d` — passe 5 : rapport et journal, oracles (a) et (b) rejoués.
16. `c4b34ed` (réécrit au rebase) — passe 6 : rebase sur `origin/v2` (conflit `Recherche/Schema.php` et
    `tools/installer.php` résolu), index FULLTEXT `(titre, emetteur, contenu)` reporté dans la migration,
    fixture recapturée, oracles (a) et (b) rejoués.
17. `aa0e8e1` — passe 6 : `Ged\Securite\Schema::installer()` applique aussi la migration
    `M261203000250SecuriteTotp` (les amorces de test et anciens appelants retrouvent la table TOTP ; le
    chemin HTTP ne crée toujours rien). Corrige les 3 erreurs de Parite de la suite complète.
18. `1736785` — passe 6 : rapport et journal, chiffres du passage complet (0 erreur, 14 échecs PDF/A).
19. ce commit — passe 7 : diagnostic du refus de la porte (le conflit ne subsiste que sur le tip PUBLIÉ
    `f6cced7` ; le tip local se rebase et se fusionne sans conflit), vérification fichier par fichier de ce que
    la résolution préserve d'`origin/v2`, oracles ciblés (30 tests / 230 assertions) et suite complète
    (1 096 / 18 764 / 14 échecs PDF/A, 0 erreur) rejoués sur le tip final ; rapport et journal.

Aucun push (le pilote pousse). **La publication du tip réécrit exige un
`git push --force-with-lease=ged/socle-yii3-schema:f6cced7`, sinon la porte rejoue l'ancienne copie en conflit.**

ETAT: fini
