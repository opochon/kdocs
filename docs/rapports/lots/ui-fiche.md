# Lot ui-fiche — fiche document au modèle SharePoint / M-Files

Agent : DeepCode (OPO) · Date : 03-12-2026 · Écran du lot : `/documents/<id>` (`templates/ecrans/document.twig`).

## Composition livrée

- **En-tête** : icône du type, titre h1, badges, fil d'Ariane cliquable vers `/explorateur?dossier=…`
  (un lien par dossier), puis une ligne courte grise (type · pages · date).
- **Barre de commandes** sous le titre : Favori, **Ouvrir** (seul primaire), Télécharger, Nouvelle version
  (champ fichier + Envoyer), Historique des versions, Déplacer, Partager, menu « … ».
- Le menu « … » porte les gestes rares : retour à la bibliothèque, verrouiller / libérer, sceller
  (confirmation explicite), avec leurs actions POST et `data-testid` d'origine.
- **Aperçu à gauche** (pleine hauteur, pied « Aperçu · page 1 / N »), **volet de détails à droite** :
  Propriétés (libellé au-dessus de la valeur), édition dans le même volet avec champ + Enregistrer /
  Annuler collés, puis onglets Propriétés / Versions / Activité / Notes / Liens / Partager / Relations.
- **Versions** : table à colonnes ; aucune action dans la ligne, un menu « … » par version
  (Restaurer, Télécharger). La route de téléchargement d'une version est servie par `Ui\Module`.
- Aucun style en ligne, aucune nouvelle couleur : Bootstrap 5.3 + `fluent-ged.css` uniquement. Tous les
  `data-testid`, noms de champs, actions POST et routes d'origine sont conservés (120 testids rendus,
  comparaison automatique ancien/nouveau : aucune suppression).

## Écarts mesurés

| Moment | Écran | Résultat `tools/ui/verifier-ecrans.mjs` |
|---|---|---|
| Avant | `/documents/1` (document préparé) | 0 écart R1..R6, mais composition hors cible : commandes en vrac, formulaire de version dans l'en-tête, cartes d'état en pleine largeur, actions dans la liste des versions |
| Après | `/documents/2` (document réel préparé, `preparer-ecrans.php`) | **0 écart** (R1..R6) |
| Après | `/documents/201` (corpus committé, repli maquette) | **0 écart** (R1..R6) |

Captures : `var/ui/documents_2.png`, `var/ui/documents_201.png` (hors dépôt).

Le passage à 0 n'a pas suffi : la composition a été contrôlée à l'œil sur les captures (en-tête, barre de
commandes, aperçu plein cadre, volet Propriétés, onglets, menu de version) et sur émulation iPhone 13
(largeur 390/390, aucun débordement horizontal).

## Tests lancés

- `php vendor/bin/phpunit tests/php/Ui tests/php/Fiche tests/php/Edition` : **148 tests, 608 assertions,
  5 sautés — OK**.
- `php vendor/bin/phpunit tests/php/Ui/VersionFichierTest.php` : **2/2** (archive v1 réellement servie ;
  version absente = 404 nommé, sans fuite technique).
- `php tools/banc/contrat.php` : **VERT** (la nouvelle route est déclarée et couverte).
- `php tools/banc/sonde-securite.php` : **VERT**.
- `php vendor/bin/phpstan analyse src/Ui/Module.php src/Ui/Document.php src/Securite/DroitsRoutes.php` :
  **OK**. Analyse complète : 1 erreur préexistante `Apercu/Outils.php:116` (hors lot).
- Playwright, specs rejouées seules avec migration RBAC active :
  - `actions-v2-11.spec.ts` : **3/3** ;
  - `actions-v2-12c.spec.ts` : **5/5** (restauration via le menu de version) ;
  - `collaboration-v2-12d.spec.ts` : **5/5** ;
  - `relations.spec.ts` : **2/2** ;
  - `edition-serveur.spec.ts` : **2/2** ;
  - `espace-perso.spec.ts` : **2/2** ;
  - `maquettes.spec.ts` : **11/12** (seul rouge : route inconnue attendue 403, reçue 404 — hors lot) ;
  - `personas/comptable.spec.ts` : **4/4** (le parcours ouvre désormais le menu « … » avant Sceller) ;
  - `archivage.spec.ts` : test de scellement **VERT** (menu « … » ouvert avant la confirmation) ; le test
    iPhone échoue ensuite sur `archives-verifier` à 28 px, bouton de l'écran Archives hors lot.
- `php vendor/bin/phpunit` complet : 1336 tests, 8 erreurs / 6 échecs **tous hors lot** (moteur PDF/PyMuPDF
  absent : `EditeurPdfTest`, `InstallateurTest`, `SchemaMigrationsTest`, `EcransTest::Application…`,
  `FinalModeleTest`, `DeplacementDroitsTest`).

## Fichiers touchés

- `templates/ecrans/document.twig` — recomposition complète.
- `public/assets/js/ged.js` — les commandes « Historique des versions » et « Partager » ouvrent leur onglet.
- `public/assets/css/fluent-ged.css` — 3 lignes : le bloc titre / fil d'Ariane peut rétrécir (R4).
- `src/Ui/Module.php` — `GET /documents/{id}/versions/{n}/fichier` (archive lue de l'index, `basename`
  imposé, 404 nommé).
- `src/Securite/DroitsRoutes.php` — permission `document.voir` de cette route (fichier partagé, signalé).
- `tests/php/Ui/VersionFichierTest.php` — oracle de la route de version.
- `tests/e2e/archivage.spec.ts`, `tests/e2e/actions-v2-12c.spec.ts`,
  `tests/e2e/personas/comptable.spec.ts` — ouverture du menu « … » avant le geste ; le comportement
  vérifié reste le même (sceller, restaurer, trouver le scellement).

## Passe 2 — rejeu de vérification (03-12-2026)

- `preparer-ecrans.php` rejoué sur `gedv2_test` : document de test **id 8** (`var/e2e-ecrans.json`,
  corpus synthétique, jeton `568d30f5`).
- `verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /documents/8 --captures var/ui` :
  statut 200, **0 écart R1..R6** ; capture `var/ui/documents_8.png` revue à l'œil (en-tête + fil
  d'Ariane, barre de commandes à un seul primaire, aperçu large, volet Propriétés à droite).
- PHPUnit rejoué : `tests/php/Ui tests/php/Fiche` = **83 tests, 398 assertions, 5 sautés — OK** ;
  `tests/php/Edition` = **67 tests, 219 assertions — OK**.
- PHPStan sur `src/Ui/Module.php`, `src/Ui/Document.php`, `src/Securite/DroitsRoutes.php` :
  **aucune erreur**. `tools/banc/contrat.php` : **OK**. `tools/banc/sonde-securite.php` : **OK**.
- Aucun code modifié pendant cette passe : le commit `896c424` tient tel quel. Les artefacts générés
  dans `tests/corpus/apercu/documents/` par le préparateur ont été retirés (hors dépôt).

## Passe 3 — rejeu indépendant (03-12-2026)

- `preparer-ecrans.php` rejoué sur `gedv2_test` : document de test **id 66** (`var/e2e-ecrans.json`,
  corpus synthétique, jeton `41a0e2cb`).
- `verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /documents/66 --captures var/ui` :
  statut 200, **0 écart R1..R6** ; capture `var/ui/documents_66.png` revue à l'œil (fil d'Ariane
  cliquable, un seul primaire Ouvrir, aperçu large, volet Propriétés à droite, menus « … »).
- Émulation iPhone 13 (390 × 844) : titre réel affiché, `scrollWidth = clientWidth = 390`
  (aucun débordement horizontal), barre de commandes et onglets qui passent à la ligne sans
  recouvrement ; capture `var/ui/documents_66_mobile.png`. L'aperçu reste « lecture du PDF
  impossible » dans cet environnement (PyMuPDF absent), cause hors lot déjà connue.
- **Défaut corrigé** : les états de verrou du menu « … » dupliquaient les `data-testid`
  `verrou-detenteur` / `verrou-libre` déjà portés par l'état de verrou du volet « Fiche & rendu ».
  Les deux attributs en double (ajoutés par la recomposition, aucun test ne s'y appuie) ont été
  retirés du menu ; le crochet d'origine reste unique dans le volet. Contrôle au rendu :
  **126 `data-testid`, 0 doublon**.
- `verifier-ecrans.mjs` rejoué après correctif : toujours **0 écart**.
- PHPUnit : `tests/php/Ui tests/php/Fiche tests/php/Edition` = **150 tests, 617 assertions,
  5 sautés — OK**.
- Aucun autre code modifié ; les artefacts du préparateur restent hors dépôt.

## Passe 4 — rejeu indépendant et menu de version rogné (03-12-2026)

- `preparer-ecrans.php` rejoué sur `gedv2_test` : document de test **id 105** (`var/e2e-ecrans.json`,
  corpus synthétique, jeton `4a544c6d`), puis `tools/migrer-droits-rbac.php` (demande de la passe 3).
- `verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /documents/105 --captures var/ui` :
  statut 200, **0 écart R1..R6** ; capture `var/ui/documents_105.png` revue à l'œil.
- **Défaut corrigé — le menu « … » d'une version était invisible.** Le vérificateur R1..R6 ne pouvait
  pas le voir (il ne mesure pas le rognage d'un menu ouvert) : au clic, le menu déroulant était
  entièrement rogné par `overflow: hidden` de `.table td` (puis par `.volet-corps` et `.volet`) et le
  test de collision `document.elementFromPoint` retombait sur la table, pas sur le menu. Un menu
  « … » illisible rend Restaurer / Télécharger inatteignables à la souris.
- **Correctif** : le bouton « … » de version déclare
  `data-bs-config='{"popperConfig":{"strategy":"fixed"}}'` ; le menu passe en `position: fixed`
  (mesuré : `position: fixed`, les trois points de collision tombent dans `UL.dropdown-menu.show`).
  Aucun `data-testid`, route, nom de champ ni action POST modifié.
- **Oracle d'abord** : ajout dans `tests/e2e/actions-v2-12c.spec.ts` (test de restauration v1) d'une
  mesure `menuHittable` qui exige qu'un point du menu de version reçoive réellement le pointeur.
  Rouge avant correctif (`Received: false`), vert après.
- Tests : `actions-v2-12c.spec.ts` = **5/5** ; `php vendor/bin/phpunit tests/php/Ui tests/php/Fiche
  tests/php/Edition` = **150 tests, 617 assertions, 5 sautés — OK**.
- Captures : `var/ui/documents_105.png` (écran), menu de version ouvert contrôlé à l'œil
  (`Restaurer v1`, `Télécharger` réellement visibles). Les artefacts du préparateur ont été retirés
  par `tests/e2e/nettoyer-ecrans.php`.

## Porte qualité

- **Analyse statique** : PHPStan niveau 6, 0 erreur sur les fichiers du lot (passes 1 à 4).
- **Revue du diff de la passe 3** : retrait de deux attributs `data-testid` en double dans le menu
  « … » ; le crochet d'origine du volet reste, aucun test ne visait le doublon, aucun changement de
  route, de nom de champ ni d'action POST.
- **Revue du diff de la passe 4** : un attribut de configuration Bootstrap en plus sur le bouton
  « … » de version et un oracle e2e qui mesure la réception du pointeur ; aucun nom de champ, route,
  `data-testid` ni action POST changé, aucun catch silencieux, aucune donnée utilisateur touchée.
- **Revue du diff** (`896c424`) contre les grilles php-reviewer / security-reviewer /
  silent-failure-hunter : la route de version borne le nom d'archive par `basename()`, sert en
  `attachment`, est déclarée en `document.voir` ; absence ou document en corbeille = 404 nommé
  (étape + cause), aucun catch silencieux ; aucun SQL concaténé ; échappement Twig automatique.
  Aucun constat critique ou élevé ouvert.
- **TDD** : `tests/php/Ui/VersionFichierTest.php` (oracle de la route de version) vert ; les specs
  e2e adaptées ouvrent le menu « … » mais vérifient toujours le même comportement (sceller,
  restaurer, trouver le scellement).
- **Échecs hors lot assumés** : erreurs unitaires du moteur PDF absent de l'environnement
  (`CMD4_PYTHON` / PyMuPDF) ; cible tactile 28 px de l'écran Archives.

## Demandes

- **Harness / Socle** : les comptes de test créés par les préparateurs APRÈS la migration RBAC n'ont aucune
  affectation (rôle `admin` sans permissions) ; les specs qui préparent un compte neuf échouent alors en
  403. Rejouer `tools/migrer-droits-rbac.php` juste après chaque préparation (ou affecter le rôle dans le
  préparateur) rend la couche 4 déterministe. constaté hors de ce lot.
- **Aperçu** : `Apercu/Outils.php:116` déclenche « Left side of && is always true » hors baseline PHPStan.
- **Archives / mobile** : `archives-verifier` mesure 28 px sur iPhone 13 ; cible tactile de l'écran Archives.
- **Qualité** : les erreurs unitaires complètes viennent du moteur PDF absent de l'environnement
  (`CMD4_PYTHON` / PyMuPDF), pas de la fiche.

ETAT: fini
