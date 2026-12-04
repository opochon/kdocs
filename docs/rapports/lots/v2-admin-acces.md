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

## Commits

- `8db695a` — `ui: comptes au modele SharePoint et socle liste-volet (OPO)`
- `a7525d5` — `ui: groupes au modele SharePoint (R1..R6 a 0) (OPO)`
- `02f34b8` — `ui: roles au modele SharePoint (R1..R6 a 0) (OPO)`
- `b2869a1` — `ui: permissions au modele SharePoint, volet et matrice (R1..R6 a 0) (OPO)`
- `fe0ea78` — `ui: cases de selection des listes d administration (OPO)`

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
  règle écrit rouge puis vert. Aucune assertion retirée ou affaiblie.

ETAT: fini
