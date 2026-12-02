# Lot socle-Yii3 — étape 1 : les droits sur yiisoft/rbac

Branche `ged/socle-yii3` — 02.12.2026 — trigramme OPO.
Base de test : `gedv2_test` uniquement. Aucune donnée réelle ni nom de client dans ce rapport.

## Ce qui est fait

| Point | Livré | Preuve |
|---|---|---|
| 1. Connexion Yii | `Ged\Socle\BaseYii` : `yiisoft/db` + `db-mysql` depuis `Config` (mêmes `DB_*` que `Base::pdo`), `ArrayCache` en mémoire (aucun cache de schéma persistant), garde `BasesAutorisees` avant ouverture, une connexion par base dans le processus. | `tests/php/Socle/BaseYiiTest.php` : 4 tests / 8 assertions. Version serveur lue (`11.5.2-MariaDB`), base `kdocs` refusée. |
| 2. Tables rbac | `Ged\Securite\RbacSchema` joue les migrations OFFICIELLES de `vendor/yiisoft/rbac-db/migrations` via `yiisoft/db-migration` (table d'historique `migration`). Appelé UNIQUEMENT par `tools/installer.php` (pose neuve) et par son mode idempotent `--migrer` ; aucun chemin HTTP. Adoption sans recréation d'une table déjà posée. Moteur InnoDB forcé en session (le serveur local a MyISAM par défaut : la clé composite dépasserait 1 000 octets). | `tests/php/Securite/RbacSchemaTest.php` : 2 tests / 13 assertions. `InstallateurTest` : 5 tests / 25 assertions, plafond **25 tables** (21 métier + 3 rbac + `migration`). |
| 3. Migration des données | `Ged\Securite\MigrationDroits` + `tools/migrer-droits-rbac.php` : `securite_roles` → rôles, `securite_permissions` → permissions, `securite_roles_permissions` → enfants, `comptes.role` + groupes → affectations (`user_id` = id du compte). L'administrateur ne reçoit AUCUN joker : il porte explicitement toutes les permissions déclarées dans `DroitsRoutes` (et les codes historiques). Anciennes tables intactes et lisibles. Journal `var/securite/audit.ndjson` (`migration_droits`). `--verifier` ne fait que des SELECT. | `tests/php/Securite/MigrationDroitsTest.php` : 7 tests / 122 assertions. Deux passages = mêmes compteurs ; tables anciennes inchangées ; `*` absent des items rbac. |
| 4. Équivalence | Pour CHAQUE compte × CHAQUE permission déclarée (29 permissions canoniques, dont 14 publiques traitées comme ouvertes des deux côtés), comparaison ancien modèle / `Manager::userHasPermission`. Jeu synthétique : admin, rôle simple, rôle hérité d'un groupe, compte sans rôle, compte désactivé, permission inconnue. | `gedv2_test` : **5 comptes × 29 permissions = 145 couples, divergences = 0**. `--verifier` et `--verifier --simuler` : 0 divergence. **Copie d'instance `kged_coque` en lecture seule** : **1 compte × 29 = 29 couples, divergences = 0**, 21 tables avant et après (aucune écriture). |
| 5. Bascule de la décision | `Ged\Securite\Droits` : `autoriseCompte()` / `autorise(session)` appellent `Manager::userHasPermission` ; `permissionsPourCompte()` (liste de session) vient du Manager et garde le marqueur `*` pour l'interface quand le compte porte le rôle administrateur ; `compteActif()` refuse un compte désactivé. `GardeCentrale` et `Authentification` reçoivent ce service par le Module. `DroitsRoutes` reste la table route → permission. Drapeau `DROITS_MOTEUR=rbac` (défaut) / `ancien`. Les droits par DOSSIER ne changent pas. | `tests/php/Securite/DroitsServiceTest.php` : 6 tests / 31 assertions (dont GardeCentrale 200 admin / 403 rôle simple, et ancien moteur sans tables rbac). |
| 6. Écritures | `Droits::creerRole`, `modifierRole`, `donnerPermission`, `retirerPermission`, `affecterRole` : Manager rbac puis ancienne table (double écriture tant qu'elle existe). `POST /administration/comptes` affecte le rôle par le service ; `GET /administration/roles` et l'écran Permissions lisent les rôles par le service. Gabarits Twig inchangés. Le joker `*` est refusé à l'écriture. | `tests/php/Securite/EcrituresDroitsTest.php` : 5 tests / 27 assertions (rôle créé, affecté, décision vraie ; permission donnée puis retirée ; libellé/actif dans les deux modèles ; joker refusé). |

## Chiffres

- PHPStan niveau 6 : **0 erreur**, baseline vide inchangée.
- Oracles du lot : BaseYii 4/8, RbacSchema 2/13, MigrationDroits 7/122, DroitsService 6/32, EcrituresDroits 5/27, Installateur 5/25.
- Équivalence : gedv2_test **145 couples / 0 divergence** ; kged_coque **29 couples / 0 divergence**, lecture seule vérifiée.
- Suites ciblées toutes vertes : oracles du lot **29 tests / 227 assertions** (BaseYii 4/8, RbacSchema 2/13, MigrationDroits 7/122, DroitsService 6/32, EcrituresDroits 5/27, Installateur 5/25) ; `Ui` + `Permissions` 32/185 ; `Corbeille` 5/27.
- Suite complète rejouée (02-12, 11 min 56) : **1 038 tests, 18 221 assertions, 20 erreurs, 19 échecs, 4 avertissements, 4 notices, 2 sautés**.
  Aucune de ces rouges n'est imputable au lot :
  - 7 erreurs `ValueError: First element must contain a non-empty program name` et 5 échecs PDF/A : moteur PyMuPDF absent du poste (`EditeurPdf`, `CopieArchivage`, `TachePdfA`, `PdfaEcran`, `DeplacementDroits`) ;
  - 4 échecs `InfomaniakClientTest` : API externe indisponible ;
  - 13 erreurs `No space left on device` / `No more room in record file` : le disque `C:` est à 100 % (3,4 Go libres) pendant le passage, MariaDB ne peut plus créer de table (`jonctions_jetons`, `documents`, `securite_groupes`…) ;
  - 1 échec `ApiTroisRessourcesClassementTest::testRejoueLesVecteursDeClassement` apparu pendant la saturation disque, **vert rejoué seul** (1 test / 2 assertions).
  Le premier passage complet avait aussi révélé deux défauts du lot, corrigés depuis : `putenv('DB_NAME')` laissait la suite sans base (196 échecs en cascade) et la garde « zéro suppression » refusait la suppression du seul lien de permission. La garde `Corbeille` et les tests de droits repassent verts après correction.

## Décisions et points de vigilance

- **Plafond de tables : 25.** Justification : 3 tables officielles rbac + l'historique officiel des migrations. Ce ne sont pas des tables métier ; le plafond de 21 tables métier reste tenu.
- **Pas de joker caché.** Le rôle administrateur reçoit toutes les permissions déclarées à la migration. Une permission AJOUTÉE plus tard doit être ajoutée à ce rôle (rejouer `tools/migrer-droits-rbac.php`, idempotent) ; le joker n'est jamais réintroduit dans la décision.
- **Compte désactivé.** `Manager` ne connaît pas l'état du compte : `Droits` vérifie `comptes.actif` avant la décision et la vérification d'équivalence applique la même porte aux deux modèles (l'ancien modèle refusait la connexion).
- **Compte synthétique de test.** Sans identifiant en base, sa liste de session fait foi UNIQUEMENT sous `APP_ENV=test` ; en production une session sans compte est refusée.
- **Retour arrière.** `DROITS_MOTEUR=ancien` suffit (même base, même code) ; les anciennes tables n'ont jamais été modifiées par la migration.
- **Écritures croisées.** Les deux modèles vivent sur deux connexions : la double écriture n'est pas atomique entre elles. En cas d'échec de la seconde, l'erreur remonte (jamais avalée) et `tools/migrer-droits-rbac.php` resynchronise.
- **Environnement de recette saturé.** Le disque `C:` était à 100 % (3,4 Go libres) pendant le dernier passage complet ; MariaDB a refusé des `CREATE TABLE`. Ce n'est pas un défaut du lot, mais la porte complète reste à rejouer sur un poste avec de l'espace et PyMuPDF pour obtenir un vert global.
- **Risque résiduel hors secteur (demande ci-dessous)** : l'API Jonctions crée/modifie encore des comptes et groupes par SQL direct, sans passer par `Droits` ; un compte créé ainsi n'a pas d'affectation rbac tant que la migration n'est pas rejouée. À traiter par le secteur Jonctions.

## Demandes aux autres secteurs

- **Jonctions** : dans `src/Jonctions/RessourcesApi.php`, les créations/mises à jour de comptes et groupes doivent appeler `Ged\Securite\Droits::affecterRole($role, $compte)` (comptes) et synchroniser le rôle des membres (groupes), pour que la double écriture ancienne table / rbac reste vraie sur ce chemin d'administration.
- **Interface** : aucune modification demandée dans ce lot (gabarits inchangés). Un lot ultérieur pourra exposer les gestes « créer/modifier un rôle, donner/retirer une permission » sur les écrans Comptes/Rôles/Permissions ; le service est prêt.

## Porte qualité (ECC)

- Analyse statique : `php vendor/bin/phpstan analyse --memory-limit=1G` → 0 erreur (niveau 6, baseline vide).
- Revue du diff (php-reviewer, security-reviewer, silent-failure-hunter) :
  - Aucun SQL construit depuis une entrée : les codes de rôle/permission sont validés (`^[A-Za-z0-9_.:-]{1,64}$`) ou passés en paramètres liés ; les colonnes/tables dynamiques sont des constantes du code.
  - Aucun `catch` muet ajouté ; les erreurs de schéma sont nommées (« table « … » absente (étape « migration des droits ») ; exécutez tools/installer.php --migrer »).
  - Pas de joker implicite : `*` refusé à l'écriture, absent des items rbac, et la décision centrale n'a aucune branche `*`.
  - `declare(strict_types=1)` partout ; méthodes courtes ; aucun secret journalisé.
  - Garde « zéro suppression SQL » : constat CORRIGÉ. Retirer une permission exige la suppression du LIEN `securite_roles_permissions` ; la garde de `CorbeilleTest` est resserrée (un seul fichier autorisé, `Securite/Droits.php`, uniquement cette table), avec commentaire motivé. Aucune donnée utilisateur (compte, document, version, journal) n'est supprimée.
  - Constat CORRIGÉ : le premier `tearDown` de `BaseYiiTest` faisait `putenv('DB_NAME')` (variable retirée). La suite complète l'a révélé (196 échecs en cascade, `DB_NAME` vide). Restauration explicite de la valeur initiale, puis suite complète rejouée.
  - Point relevé et motivé : la double écriture n'est pas transactionnelle entre PDO et la connexion Yii (deux connexions) ; erreur remontée, resynchronisation par le script de migration.
- TDD : oracles écrits avant le code pour les points 1 et 2 (rouges constatés : classe absente) ; pour les points 3 à 6, premiers passages rouges constatés (compteur d'administrateur, isolation du jeu synthétique, `updated_at` nul à la modification de rôle), puis verts.

## État des commits

1. `afd20bc` — connexion Yii3, cache mémoire, garde BasesAutorisees.
2. `9d8b238` — tables rbac par migrations officielles, installateur seul, idempotent.
3. `fa05c73` — migration des droits, sans joker, anciennes tables intactes, `--verifier`.
4. `600db86` — équivalence sur chaque compte × permission déclarée.
5. `9983efc` — garde et session sur le service de droits, `DROITS_MOTEUR`.
6. `a725c2c` — écritures par le Manager, double écriture ancienne table.
7. `a6881fe` — écrans de rôles sans alias historiques, codes de permission validés.
8. `15233d7` — restauration de DB_NAME en test, réconciliation d'un rôle rbac absent à l'affectation.
9. `1ac210d` — garde « zéro suppression » limitée au lien de permission, test de réconciliation.
10. `4c49684` — traçage de l’indisponibilité de l’ancienne table dans la liste des rôles.

Aucun push (le pilote pousse).

ETAT: fini
