# Lot v2-admin-acces — écrans Comptes, Groupes, Rôles, Permissions au modèle SharePoint / M-Files

Agent : DeepCode (correcteur) · Branche : `ged/v2-admin-acces` · Date : 2026-12-04
Écrans : `/administration/comptes`, `/administration/groupes`, `/administration/roles`, `/permissions`
(et leurs adresses courtes de lecture `/comptes`, `/groupes`, `/roles`).

## Mesure R1..R6 avant / après

Oracle : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans … --captures var/ui`
(compte `testeur@gedv2.test`, base `gedv2_test`, fonds `tests/corpus/apercu/documents`).

| Écran | Avant | Après |
|---|---:|---:|
| `/administration/comptes` et `/comptes` | 0 écart | **0 écart**, HTTP 200 |
| `/administration/groupes` et `/groupes` | 0 écart | **0 écart**, HTTP 200 |
| `/administration/roles` et `/roles` | 0 écart | **0 écart**, HTTP 200 |
| `/permissions` | 0 écart | **0 écart**, HTTP 200 |

Les quatre écrans passaient déjà R1..R6 à 0 : la vague est une recomposition de composition, pas une
correction de mesure. Un écart R2 était apparu pendant la passe (deux boutons par ligne : le nom et le menu
« … ») ; le nom est devenu un lien de volet, la ligne ne porte plus qu'un bouton de menu. Aucun écart résiduel.

Contrôle visuel : captures `var/ui/administration_comptes.png`, `administration_groupes.png`,
`administration_roles.png`, `permissions.png`. Les quatre montrent l'en-tête h1 + phrase grise, une barre de
commandes unique avec **un seul primaire**, des onglets de section, une table à colonnes et le volet de détails
à droite (largeur 360 px).

## Composition livrée

- **Barre de commandes unique** sous le titre : `+ Nouveau` (primaire), `Modifier`, `Désactiver/Réactiver`
  (désactivés tant qu'aucune ligne n'est choisie), puis le champ `Filtrer` en `input-group` à droite.
- **Listes** : `table.table` avec une colonne de cases de sélection (une seule ligne cochée à la fois) ; aucune
  saisie ni pile de boutons dans une ligne. Un menu « … » Bootstrap par ligne (`data-bs-toggle="dropdown"` +
  `ul.dropdown-menu`).
  - Comptes : nom, groupes, rôle, état, date de création. La dernière connexion n'existe pas dans le schéma :
    elle n'est pas inventée (la date de création est la seule date disponible).
  - Groupes : nom, nombre de membres, description lisible du rôle, état, date de création.
  - Rôles : nom, code, nombre de permissions, nombre de comptes, état ; les rôles historiques restent visibles
    pour pouvoir être réactivés (zéro suppression).
  - Permissions : règles nommées en liste (conditions, cibles, droits, état), plus une **matrice rôle × permission**
    à en-têtes figés (`position: sticky`) et premier libellé en deux lignes lisibles.
- **Volet de détails** à droite : propriétés de la ligne sélectionnée, boutons secondaires, fermeture (bouton,
  `Échap`). Le volet bascule en **mode formulaire** pour la création et l'édition ; les formulaires POST existants
  sont déplacés dedans, sans perdre un `name`, un `data-testid` ni une action POST.
- **Navigation secondaire** : onglets `ul.nav.nav-tabs` Comptes / Groupes / Rôles / Permissions.
- **JS partagé** : `public/assets/js/ui/liste-volet.js`, sans dépendance. Contrat de balisage documenté en tête
  (racine `[data-liste-volet]`, `tr[data-ligne]`, modèles `<template data-volet-modele>`, filtre client,
  formulaire d'action sur la sélection). Il est réutilisable par d'autres écrans.
- **CSS** : uniquement des classes Bootstrap et des jetons `fluent-ged.css` (aucune couleur nouvelle, aucun style
  en ligne). Ajouts limités aux classes de composition `.volets.admin`, `.volet-details`, `.col-*`,
  `.table-entetes-fixes`, `.table-matrices`.

## Routes, données et sécurité

- Routes historiques conservées et servies ; alias de lecture ajoutés : `GET /comptes`, `GET /groupes`,
  `GET /roles`. `DroitsRoutes` les déclare en `application:administrer` (le test exhaustif des routes passe).
- Nouvelle mutation `POST /administration/roles` (création, modification de libellé, mise en veille/réactivation),
  déclarée en `application:administrer`, protégée par la garde et le CSRF.
- Les gestes sur la sélection ne suppriment jamais : `actif = 0` pour les comptes, groupes et rôles, bascule pour
  les règles. Aucune suppression SQL dans le code produit.
- Toutes les écritures sont paramétrées ; les listes sont lues en une requête agrégée (groupes, comptes, rôles).
  Un changement de rôle de compte révoque les affectations précédentes avant d'affecter le nouveau rôle.
- Les erreurs de saisie restent des refus nommés (étape + cause) ; aucun `catch` silencieux ajouté.

## Tests et preuves

| Commande | Résultat |
|---|---|
| `php tests/e2e/preparer-ecrans.php` puis `node tools/ui/verifier-ecrans.mjs … --captures var/ui` | **0 écart** sur les 4 routes et les 3 alias, statuts 200 |
| `php vendor/bin/phpunit tests/php/Ui` | **OK 68 tests, 339 assertions** |
| `php vendor/bin/phpunit tests/php/Permissions` | **OK 11 tests, 55 assertions** |
| `php vendor/bin/phpunit tests/php/Securite/AdministrationCompositionTest.php tests/php/Securite/ValidationAdministrationTest.php tests/php/Securite/V213DroitsRolesTest.php` | **OK 28 tests, 241 assertions** (dont le nouvel oracle 7 tests / 53 assertions) |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Securite tests/php/Permissions` | 163 tests, 1264 assertions, **1 erreur d'environnement** : `DeplacementDroitsTest` ne peut pas lancer `CMD4_PYTHON` (variable absente) et PyMuPDF n'est pas installé sur ce poste. Aucun rapport avec le diff ; les suites ciblées ci-dessus sont vertes. |
| `npx playwright test utilisateurs permissions --project=parcours` | **2 passed** |
| `npx playwright test permissions --project=parcours` | **1 passed** |
| `php vendor/bin/phpstan analyse --memory-limit=2G --no-progress` | **0 erreur** |
| `node --check public/assets/js/ui/liste-volet.js` | OK |

Vérifications d'interaction manuelles au navigateur (Playwright, aucune erreur console) : sélection d'une ligne →
volet de détails correct ; `Modifier` → formulaire d'édition prérempli ; `Échap`/Annuler → volet fermé ; filtre
client → 0 ligne pour un terme absent, 1 après effacement ; bouton de barre `Désactiver` sur un groupe →
`actif = 0` et badge « Désactivé », sans suppression.

Adaptations de tests, sans affaiblir le comportement vérifié : les parcours ouvrent désormais le formulaire par
`+ Nouveau` / `+ Nouvelle règle` (il vit dans le volet) ; la bascule d'une règle passe par le menu « … » de sa
ligne. La création, la liste, l'état actif/désactivé et la réactivation restent vérifiés.

Note sur `parite-masse` : le parcours a été adapté à l'ouverture explicite de « Nouveau ». Sa suite n'a pas pu
être rejouée verte dans cet environnement : la préparation pose les comptes `parite-*` sans affectation rbac,
donc le menu Administration est absent avant même le test modifié. Défaut de préparation hors diff, signalé.

## Passe 2 — re-vérification et en-têtes de matrice réellement figés

Reprise du lot après la première passe : les quatre écrans sont remesurés sur le serveur de test, les
interactions du volet sont rejouées, et un écart de composition non couvert par R1..R6 a été corrigé.

- **Mesure R1..R6** : `0 écart` sur `/administration/comptes`, `/administration/groupes`,
  `/administration/roles`, `/permissions` et les alias `/comptes`, `/groupes`, `/roles` (HTTP 200).
  Aucune régression après le correctif CSS.
- **Interactions rejouées** (Playwright, aucune erreur console) : `Modifier` et `Désactiver` désactivés
  sans sélection ; clic sur une ligne → volet ouvert, case cochée, boutons débloqués ; `Modifier` →
  formulaire d'édition prérempli dans le volet ; `Échap` → volet fermé et boutons redésactivés ;
  `Nouveau` → formulaire de création dans le volet, bouton primaire dans le pied `.actions` ; filtre
  client (`bob` → 1 ligne, effacement → toutes les lignes) ; menu « … » de rôle → édition dans le
  volet ; décocher la case ferme le volet.
- **Barre de commandes de `/permissions`** : sélection d'une règle → le formulaire de sélection pointe
  sur `/permissions/regles/<id>/basculer` et le bouton se débloque ; clic → règle « désactivée » ;
  après resélection, libellé « Activer » → règle de nouveau « active ».
- **En-têtes figés de la matrice** : `position: sticky` était sans effet car
  `.table-entetes-fixes` n'avait pas de hauteur bornée (`clientHeight = scrollHeight = 671 px`,
  `scrollTop` restait à 0). Ajout de `max-height: min(640px, calc(100vh - 240px))` : la matrice défile
  dans son cadre et ses en-têtes restent à moins de 2 px de leur position pendant le défilement.
  Oracle E2E ajouté (`la matrice des permissions garde ses en-têtes fixes quand elle défile`), écrit
  rouge (`la matrice défile dans son cadre` attendu `true`, reçu `false`) puis vert.
- **Tests** : `php vendor/bin/phpunit tests/php/Ui tests/php/Permissions tests/php/Securite/AdministrationCompositionTest.php tests/php/Securite/ValidationAdministrationTest.php tests/php/Securite/V213DroitsRolesTest.php`
  → **OK 107 tests, 635 assertions**. `npx playwright test utilisateurs permissions --project=parcours`
  → **3 passed** (dont le nouvel oracle d'en-têtes). `phpstan` → **0 erreur** ;
  `node --check public/assets/js/ui/liste-volet.js` → OK.
- Les parcours E2E supposent le compte `testeur@gedv2.test` : `tests/e2e/preparer-ecrans.php` a été
  rejoué juste avant, car certaines suites PHPUnit vident `comptes` dans `gedv2_test` (nuance
  d'environnement, sans rapport avec le diff).

## Passe 3 — re-mesure sur l'arbre courant et suites ciblées

Le lot est repris sans modification de code : les quatre écrans sont remesurés sur le serveur de test
(`tests/e2e/preparer-ecrans.php`, puis `php -S 127.0.0.1:8871`), et les suites ciblées sont rejouées.

- **Mesure R1..R6** : `0 écart` sur `/administration/comptes`, `/administration/groupes`,
  `/administration/roles` et `/permissions` (HTTP 200), captures régénérées dans `var/ui/`.
  Contrôle visuel : barre de commandes unique avec un seul primaire, onglets de section, table à
  colonnes sans saisie ni pile de boutons, volet de détails à droite (360 px) et matrice de
  permissions à en-têtes figés.
- **Colonnes** : les champs absents du schéma ne sont pas inventés — `comptes.identifiant` est
  l'adresse (aucun nom distinct, aucune date de dernière connexion) et `securite_groupes` n'a pas de
  description libre, d'où la colonne « Description » qui expose le rôle lisible du groupe ; le rôle
  et son code restent visibles dans la liste et le volet. Aucune donnée métier ajoutée.
- **Tests** : `php vendor/bin/phpunit tests/php/Ui` → **OK 68 tests, 339 assertions** ;
  `php vendor/bin/phpunit tests/php/Permissions` → **OK 11 tests, 55 assertions** ;
  `php vendor/bin/phpunit tests/php/Securite/AdministrationCompositionTest.php
  tests/php/Securite/ValidationAdministrationTest.php tests/php/Securite/V213DroitsRolesTest.php`
  → **OK 28 tests, 241 assertions**. Aucun échec.
- Aucun élément de composition du périmètre ne reste ouvert ; aucune assertion affaiblie, aucun
  `data-testid`, `name`, route ou POST retiré.

## Passe 4 — volet réellement fermable et propriétés lisibles

Reprise du périmètre : un élément de composition non couvert par R1..R6 restait ouvert.

- **Constat mesuré** : le volet était visible au chargement (carte vide) et, une fois fermé, la grille
  `.volets.admin` conservait sa colonne de 360 px : la liste s'arrêtait à 774 px et 372 px restaient
  vides à droite. Oracle E2E `tests/e2e/administration-composition.spec.ts` écrit rouge
  (`volet fermé au chargement` : reçu « visible »), puis vert.
- **Correctif** : `hidden` sur les quatre volets ; `liste-volet.js` synchronise l'état réel et pose
  `.volet-ouvert` sur le conteneur ; `.volets.admin` n'a plus qu'une colonne par défaut et reprend
  `minmax(0, 1fr) 360px` seulement quand le volet est affiché. Fermeture : la liste retrouve toute la
  largeur (mesuré à 1 px près).
- **Propriétés** : dans le volet, les `dt` portaient encore `col-4`/`col-5` Bootstrap dans une grille
  `dl.meta` de 110 px : « Adresse » tombait à 36,66 px et se coupait en plein mot. Les classes de
  grille Bootstrap ont été retirées des quatre volets ; le libellé garde la colonne de 110 px et la
  valeur la colonne `1fr`. Oracle E2E complété (largeur du libellé ≥ 80 px), écrit rouge
  (`36.65625` reçu), puis vert.
- **Mesure R1..R6** : `0 écart` sur les quatre routes et les trois alias, HTTP 200, captures
  régénérées. Contrôle visuel : liste pleine largeur sans volet, volet de 360 px ouvert sur la ligne,
  propriétés lisibles.
- **Tests** : `php vendor/bin/phpunit tests/php/Ui tests/php/Permissions
  tests/php/Securite/AdministrationCompositionTest.php tests/php/Securite/ValidationAdministrationTest.php
  tests/php/Securite/V213DroitsRolesTest.php` → **OK 107 tests, 635 assertions** ;
  `npx playwright test administration-composition utilisateurs permissions --project=parcours`
  → **4 passed** ; `phpstan` → **0 erreur** ; `node --check public/assets/js/ui/liste-volet.js` → OK.
- Aucun `data-testid`, `name`, route ou POST retiré ; aucune assertion affaiblie.

## Commits

- `e3eac82` — `ui: volets d administration, liste pleine largeur et proprietes lisibles (OPO)` (passe 4 : JS, CSS, quatre gabarits et oracle E2E)
- `8db695a` — `ui: comptes au modele SharePoint et socle liste-volet (OPO)`
- `a7525d5` — `ui: groupes au modele SharePoint (R1..R6 a 0) (OPO)`
- `02f34b8` — `ui: roles au modele SharePoint (R1..R6 a 0) (OPO)`
- `b2869a1` — `ui: permissions au modele SharePoint, volet et matrice (R1..R6 a 0) (OPO)`
- `fe0ea78` — `ui: cases de selection des listes d administration (OPO)`
- `a1b998c` — `ui: permissions, matrice a en-tetes reellement figes (OPO)` (passe 2 : CSS et oracle E2E)

Aucun `git push`.

## Porte qualité (ECC)

- **php-reviewer** : SQL paramétré ou chaînes fixes ; aucune requête construite depuis une saisie ; listes
  agrégées ; formulaires POST conservés ; pas d'appel DDL ajouté dans un chemin HTTP.
- **security-reviewer** : routes déclarées (`application:administrer`), CSRF porté par les formulaires, garde
  centrale inchangée ; mise en veille au lieu de suppression ; aucun secret, aucune donnée réelle.
- **silent-failure-hunter** : les refus de saisie sont nommés (étape, cause) ; les indisponibilités de schéma
  rendent un 503 nommé ; les rares `error_log` concernent des référentiels incomplets affichés, jamais une
  mutation silencieuse ; aucun `catch (Throwable)` avalé.
- **TDD** : oracle `AdministrationCompositionTest` écrit rouge (7 échecs) puis vert ; oracle de modification de
  règle écrit rouge puis vert ; oracle E2E d'en-têtes de matrice écrit rouge (`la matrice défile dans son
  cadre` reçu `false`) puis vert. Aucune assertion retirée ou affaiblie.

ETAT: fini
