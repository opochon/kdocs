# K-GED — reprise (mis à jour le 08.12.2026)

Point d'entrée unique pour reprendre la GED. Les règles de travail sont dans `AGENTS.md`.
**Plan de finalisation jusqu'à la RC : `docs/PLAN-FINALISATION.md`** (fait foi pour l'ordre des lots).

## Où est quoi
- **Code** : `F:\DATA\DEVELOPPEMENT\GEDv2` (seul dépôt de travail), branche `main` locale = `origin/v2`
  sur GitHub `opochon/kdocs`. `origin/main` est l'ancienne GEDv1, on n'y touche pas. Aucune autre branche.
- **Test** : http://k-ged.localhost/ — WAMP sert **directement cette source** (vhost K-GED, PHP 8.4).
  Une modification enregistrée est visible au rechargement. Base `kged_local`, documents `C:\ged-local\fonds`.
- **Configuration** : `.env` = développement (base `gedv2`) ; `C:\ged-local\instance.env` = instance
  k-ged.localhost, chargée par la variable `GED_ENV` (posée par le vhost et par les tâches).
  Les tests (phpunit.xml) imposent `gedv2_test` et n'utilisent jamais l'instance.
- **Tâches planifiées** : `\GED\kged-local-ingestion` (ingestion du dossier `C:\ged-local\entrant`),
  `\GED\kged_local-veille`, `\GEDv2-sauvegarde-push` (pousse `main` sur `origin/v2` chaque heure).
  Scripts et journaux : `C:\ged-local\` (`journal\`).
- **Maquettes de référence** : `F:\DATA\DEVELOPPEMENT\_hors-depot\maquettes-kged`.
- La fabrique automatique (pilote, superviseur, lots sur M2/M3/M4) est **arrêtée et retirée** depuis le 08.12.

## Contrôles
- `php -d memory_limit=4G vendor\bin\phpstan analyse` : niveau 6, zéro erreur.
- `php -d memory_limit=4G vendor\bin\phpunit` : base `gedv2_test`, un verrou évite deux passes simultanées.
- Code mort : `php -d memory_limit=4G vendor\bin\phpstan analyse -c phpstan-mort.neon`.

## Interface : deux moteurs de rendu, à réduire à un
Chaque écran existe en double :
1. **Écran maquette** (cible, servi par défaut sur ordinateur) : `templates/maquette/pages/*.twig`,
   source de l'interface (modifiés directement, aucun générateur), remplis par
   `src/Ui/Maquette/Fournisseur*.php`, JS `public/assets/js/ui/*-maquette.js`, CSS `fluent-ged.css`.
   Point de bascule : `src/Ui/Maquette/Bascule.php`.
2. **Écran classique** (à supprimer) : `templates/ecrans/*.twig`, `templates/explorateur.twig`, `src/Ui/Ecrans.php`,
   JS `ged.js`, `widgets.js`, `liste-volet*.js`, `documents/documents.js`, CSS `ged.css`, `documents.css`,
   Bootstrap (`bootstrap-ged.css` + vendor). Encore servi : sur **téléphone** (la maquette n'a pas de version
   mobile), en repli, et par `?classique=1` / `?vue=classique`.

Pour supprimer le classique, il faut : (a) une version mobile du cadre maquette ; (b) porter dans les écrans
maquette les fonctions qui n'existent encore que dans le classique : 129 actions sur 12 écrans
(Concepteur 31, Fiche 18, Main 18, Application 14, Metadonnees 13, Workflows 10, ATraiter 8 — édition des
pages —, DepotSurveille 5, Instantanes 4, Recherche 3, Reglages 3, Archives 2). Liste détaillée :
`C:\ged-local\reprise\a-porter.md`. Ensuite seulement on retire les fichiers classiques écran par écran.

## État des fonctions (à compléter écran par écran)
| Domaine | Testable sur k-ged.localhost | Remarque |
|---|---|---|
| Documents, À traiter, Recherche, Fiche | oui | écrans maquette ; actions manquantes listées ci-dessus |
| Classement automatique | oui | jugé insuffisant (objectif ≥ 50 % sans erreur grossière) |
| Instantanés, corbeille, versions | oui | |
| Workflows, concepteur | partiel | 41 actions encore seulement en classique |
| Sources distantes (365, Google, kDrive) | non | à brancher |
| Mobile | classique seulement | pas de maquette mobile |

## Lots et chantiers ouverts
- Chantiers en cours (08.12 soir) : `chantier/interface` (M2, C:\gedv2), M3 libre (classement fusionné le 08.12 ; mesure niveau 1 à rejouer depuis M1),
  M4 libre (chantiers socle Linux et sécurité fusionnés) ; état de chacun dans CHANTIER-ETAT.md sur sa machine ; centralisés toutes les
  30 min sur M1 et GitHub (`C:\ged-local\centraliser-chantiers.ps1`).
- Mode objectif : chaque chantier a un contrôle automatique (objectif.ps1 / objectif.sh, hors dépôt). Une boucle toutes les 10 min le rejoue ; tant qu'un critère est rouge et qu'aucune session ne tourne, elle ouvre une session `/goal` OpenCode 2.4 (modèle DeepSeek flash, serveur local 127.0.0.1:4097) dont l'objectif est « le contrôle sort avec 0 » ; au plus 25 relances. Journal objectif.log et goal-session.txt sur chaque machine.
- `lot/l03-tests` (M1, C:\ged-wt\l03-tests) : boucle de tests < 10 min.
- `lot/membres-morts` : fusionné le 08.12 (24 membres retirés).
- Code mort encore à trier : 283 membres signalés par l'analyse mais cités ailleurs (à vérifier un par un).
  Les classes jamais branchées `Ingestion\CodeBarres`, `Ingestion\Surcharges`, `Ingestion\GabaritTitre`,
  `Classement\MesureEmetteur`, `Socle\ModeleDroits` ont été retirées du produit le 08.12 : elles ne
  vivent plus que comme support des preuves de parité, sous `tests/php/*/Support/`.

## État du matin — 09.12.2026, 7 h 55
- Fusionné dans v2 cette nuit : sécurité (D), classement (B), classement niveau 1 (B2 : vision + IA de la GMKtec, 131 pièces, catégorie 97 %, 55,7 % classés seuls, 0 erreur grossière, porte franchie), tour rapide (noms de fichiers téléchargés en UTF-8).
- Interface (A, M2) : contrôle atteint à 00 h 00 après ajout du critère de parité (actions de a-porter.md hors concepteur). NON fusionné : les actions portées sont présentes dans les gabarits, mais leur fonctionnement réel (formulaires, routes, droits) n'est pas encore prouvé par un parcours e2e.
- Lot L0.3 (tests < 10 min, M1) : à juger.
- À trancher par Olivier : concepteur de workflows (retiré ou porté).
- Propositions du tour : /sante public expose chemins et base ; version produit.json à aligner (0.7.0-rc2) ; un seul helper Content-Disposition.
