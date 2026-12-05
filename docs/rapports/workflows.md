# Rapport de lot — Workflows (verdict visuel v5, 05.12.2026)

Agent : DeepCode (correcteur, OPO) · Secteur : Workflows · Référence : `maquettes-kged/captures/Workflows.png`
et `maquettes-kged/sources/Workflows.dc.html` (lues avant de coder ; maquettes hors dépôt, non commitées).

## Écarts du verdict et traitement

| # | Écart du verdict | Traitement |
|---|---|---|
| 1 | Onglets « Mes tâches (3) », « Suivis par moi (5) », « Circuits (4) » sous le titre, avec « + Nouveau circuit » à droite. L'application n'avait aucun onglet et affichait « 1 circuit · 2 règles ». | **Corrigé.** Barre d'onglets `ul.nav.nav-tabs` rendue par le serveur (`?onglet=taches|suivis|circuits`), compteurs issus de requêtes réelles (`workflow_instances`, `workflow_definitions`), et primaire `action-ouvrir-creation` aligné à droite de la barre. |
| 2 | Remplacer la barre de boutons (Catalogue des composants, Administration des workflows, Réinstaller, Installer). | **Déplacé, jamais retiré.** La barre a quitté `/workflows`. Le catalogue, l'installation des gabarits et l'administration vivent désormais dans `/workflows/admin` (section « Administration » du rail commun, droit `workflow.gerer`). Les `data-testid` `lien-catalogue` et `action-installer-*` sont conservés sur leur nouvel écran. |
| 3 | Liste « Mes tâches » : vignette, titre, « Circuit … · Étape 2/3 : … · demandé par … », échéance (« aujourd'hui » en rouge), boutons Approuver / Refuser / « … ». Absente. | **Corrigé.** `workflow_instances` × `documents` × `workflow_definitions`, ACL de lecture appliquée dans la requête ; demandeur lu dans `workflow_journal` (`demarrage`) ; échéance lue dans le `.meta.json` réel (`echeance` / `champs.echeance`) et affichée en rouge si aujourd'hui ; actions de ligne branchées sur `POST /workflows/transitions` et menu « … ». |
| 4 | Section « Circuits actifs » : nom, « déclenché par : … », chaîne d'étapes en puces, « n en cours », pastille Actif/Brouillon. L'application avait un tableau Circuit / Gabarit / État / Transitions. | **Corrigé.** Lignes `wf-circuit-row` : nom + déclencheur réel (première règle rattachée), chaîne des états de travail (les états finaux Validé/Refusé ne sont pas des étapes traversées), nombre réel d'instances, pastille Actif/Brouillon. |
| 5 | Volet de droite : détail de la tâche sélectionnée (titre, circuit, étapes avec coche ou numéro, zone Commentaire, Approuver / Refuser / Déléguer). L'application affichait « Nouveau circuit ». | **Corrigé.** Volet `volet-tache` : titre, circuit, pas-à-pas (coche pour les étapes franchies, numéro pour l'étape courante, attente pour la suite), commentaire, et les trois décisions. Le commentaire est journalisé avec la transition ; « Déléguer » poste sur `POST /workflows/instances/{id}/deleguer` (assignation seule, journalisée, droit `workflow.transition`). La création de circuit est passée dans une boîte de dialogue Bootstrap ouverte par le primaire. |
| 6 | Retirer les sections « Règles » et « Journal » de l'écran (elles ne figurent pas dans la maquette) ; les déplacer vers l'administration. | **Déplacé.** `/workflows/admin` porte désormais « Gabarits prêts à l'emploi », « Règles », « Journal », le lien catalogue et la liste Paperless existante. Aucune règle, aucun journal, aucun bouton d'installation ne subsiste sur l'écran utilisateur. |

Aucun `data-testid`, route, `name` de champ ni action POST n'a été supprimé ; les tests qui visaient l'ancien balisage ont été adaptés en conservant le comportement vérifié (voir « Tests »).

## Données de démonstration (fictives, seed de test)

`tests/e2e/preparer-ecrans.php` sème, dans le seul fonds `tests/corpus/apercu/documents` et la base
`gedv2_test` : 4 circuits (Facture à seuil, Contrat à échéance, Notes de frais, Assurances), 3 tâches
assignées au compte `testeur@gedv2.test`, 5 circuits suivis, des échéances réelles dans les
`.meta.json`. Aucun nom de client, aucune donnée réelle ; le seed est idempotent et ne touche que ses
propres pièces de démonstration.

## Comparaison des captures

- `var/ui/final-workflows/workflows.png` (1440 × 900) comparée à `maquettes-kged/captures/Workflows.png` :
  même structure (titre, onglets + primaire, liste de tâches avec vignette/étape/décision, section
  Circuits actifs, volet de droite titre + circuit + pas-à-pas + commentaire + 3 décisions).
- Différences **de données** (explicitement hors écarts) : ordre des tâches par dernière mise à jour,
  libellés d'étapes et totaux (2/2 au lieu de 2/3 pour les circuits de test), millésime/noms des pièces.
- Onglets secondaires capturés : `var/ui/final-workflows/workflows_onglet_suivis.png` et
  `var/ui/final-workflows/workflows_onglet_circuits.png`. Administration :
  `var/ui/final-workflows/workflows_admin.png`.

## Tests et mesures

| Vérification | Résultat |
|---|---|
| `node tools/ui/verifier-ecrans.mjs --ecrans /workflows,/workflows?onglet=suivis,/workflows?onglet=circuits,/workflows/admin` | **0 écart**, R1–R13, HTTP 200 |
| Vérificateur sur les routes du cadre commun | 0 écart hors `/archives` 403 pour `testeur@` (droit `archivage:consulter` absent, état de droits connu) ; `/bibliotheque` 0 écart au rejeu |
| `php vendor/bin/phpunit tests/php/Workflows` | **136 tests, 626 assertions, OK** (dont `EcranCompositionTest` : 3 tests de rendu HTML) |
| `php vendor/bin/phpunit tests/php/Ui` | **161 tests, 861 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Ui/RecetteRc1Test.php tests/php/Ui/RecetteRc2Test.php` | **29 tests, 184 assertions, OK** |
| `npx playwright test tests/e2e/listes-v2.spec.ts --grep workflows` | **1/1** |
| `npx playwright test tests/e2e/workflows-admin.spec.ts` | **1/1** |
| `npx playwright test tests/e2e/workflows.spec.ts` | **2/2** |
| `npx playwright test tests/e2e/parite-masse.spec.ts --grep "catalogue des workflows"` | **1/1** |
| `npx playwright test tests/e2e/personas/comptable.spec.ts --grep workflows-liste --project=personas` | **1/1** (preuve `recette/preuves/personas/comptable-workflows-liste.json` mise à jour) |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur** |
| `php vendor/bin/phpunit tests/php/Securite` | 88 tests, 974 assertions, **1 erreur préexistante** `DeplacementDroitsTest` (« First element must contain a non-empty program name »), hors périmètre Workflows |
| `php vendor/bin/phpunit tests/php/Workflows tests/php/Ui` (rejeu groupé) | 297 tests, 1 485 assertions, **1 échec PDF/A connu** `PdfaEcranTest` (toléré par la porte du lot) |

## Porte qualité (ECC)

- **TDD** : `EcranCompositionTest` et le test de commentaire `TransitionsTest` ont été écrits pour les
  nouveaux contrats (onglets, lignes, volet, commentaire, déplacement des règles/journal), puis verts.
  Les tests existants n'ont pas été affaiblis : les attentes qui visaient l'ancien écran ont été
  déplacées vers l'écran où le comportement vit désormais.
- **php-reviewer** : aucune requête SQL construite par concaténation d'une entrée utilisateur ; les
  identifiants sont liés par `?`, l'ACL de lecture reste dans la requête (fail-closed), aucun `DELETE`
  dans `src/`.
- **security-reviewer** : aucun `data-testid`, route, nom de champ ni action POST retiré ; CSRF
  inchangé ; la délégation est une route déclarée (`workflow.transition`) et la sonde CSRF la couvre ;
  la section Administration du rail ne s'affiche que selon le droit de sa route.
- **silent-failure-hunter** : une lecture de tâches en échec est nommée (`workflows-erreur-taches`),
  les états vides sont nommés, la délégation invalide ou non autorisée est refusée avec étape et cause.

## Fichiers partagés signalés

- `src/Securite/DroitsRoutes.php` : une ligne `POST /workflows/instances/{id}/deleguer` + reconnaissance
  du patron (délégation).
- `tools/banc/sonde-securite.php` : une charge CSRF défensive pour la délégation.
- `src/Ui/Rail.php` : une entrée d'administration « Workflows (administration) » (`workflow.gerer`),
  porte d'accès aux fonctions déplacées.
- `public/assets/css/fluent-ged.css` : composants `wf-*` de composition (jetons Fluent, aucune couleur
  en dur, aucun style en ligne).
- `tests/e2e/preparer-ecrans.php` : seed de démonstration FICTIF du secteur.

## Passe 3 (correcteur) — volet de droite au panneau de la maquette

Reprise sans refaire : rapport et journal relus, état du dépôt propre. L'oracle de la passe 3 était déjà
écrit et commité en travail (`659923f`) ; il était **ROUGE** sur le dernier reste du verdict.

**Élément restant trouvé et corrigé** : le volet de droite portait encore une carte flottante
(`carte`) et un bandeau `card-header` « Détail du circuit ». La maquette (`sources/Workflows.dc.html`)
montre un simple panneau séparé par un filet gauche, dont le titre est le nom de la tâche ou du circuit
(aucun bandeau redondant).

- `templates/ecrans/workflows.twig` : les quatre états du volet (tâche, tâche vide, circuit, circuit vide)
  sont désormais `volet volet-details wf-details`, sans `carte` ; le bandeau « Détail du circuit » est
  retiré, le `h2` du circuit nomme le volet.
- `public/assets/css/fluent-ged.css` : `.wf-details` devient un panneau plat (filet gauche
  `--colorNeutralStroke2`, sans bordure ni rayon, fond `--colorNeutralBackground1`) — jetons Fluent,
  aucun style en ligne, aucun `data-testid` ni route ni action POST touché.

| Vérification (passe 3) | Résultat |
|---|---|
| `php vendor/bin/phpunit --filter testLeVoletDeDroiteEstUnPanneauSansBandeauDeCarte tests/php/Workflows/EcranCompositionTest.php` | **ROUGE avant** (`class="volet volet-details wf-details"` absent), **VERT après** |
| `php vendor/bin/phpunit tests/php/Workflows/EcranCompositionTest.php` | **6 tests, 69 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Workflows` | **139 tests, 643 assertions, OK** |
| `node tools/ui/verifier-ecrans.mjs --ecrans /workflows,/workflows?onglet=suivis,/workflows?onglet=circuits&circuit=1,/workflows/admin` | **0 écart**, R1–R13, HTTP 200 |
| Captures `var/ui/passe3-workflows/workflows_testeur.png` (tâches) et `workflows_circuits.png`, comparées à `maquettes-kged/captures/Workflows.png` | **structure conforme** : onglets + primaire, lignes de tâches, circuits actifs, volet plat à filet gauche sans bandeau ; les nombres, libellés d'étapes et pièces diffèrent (données, hors écarts) |

Porte qualité (ECC) : TDD respecté (rouge puis vert, test non affaibli) ; aucun PHP modifié, donc PHPStan
inchangé ; aucun `data-testid`, route, `name` de champ ni action POST retiré ; aucune donnée réelle.
Fichier partagé signalé : `public/assets/css/fluent-ged.css`.

## Passe 4 (correcteur) — rejeu du 05.12, aucun élément restant

Reprise sans refaire : note de reprise et rapport relus, arbre propre au commit `09b0909`. Aucun écart
de l'extrait du verdict n'était restant ; cette passe rejoue donc les mesures sur une instance
fraîchement préparée (`php tests/e2e/preparer-ecrans.php`, serveur `127.0.0.1:8871`, `gedv2_test`,
fonds `tests/corpus/apercu/documents`) et refait les captures de contrôle en 1440 × 900.

**Mesures de la passe 4 :**

- `node tools/ui/verifier-ecrans.mjs` sur les quatre routes Workflows : **0 écart**, R1–R13, HTTP 200
  (`/workflows`, `/workflows?onglet=suivis`, `/workflows?onglet=circuits`, `/workflows/admin`) ;
  captures dans `var/ui/passe4-workflows/` ;
- capture principale comparée à `maquettes-kged/captures/Workflows.png` : **structure conforme**
  (h1, onglets à compteurs réels, primaire « + Nouveau circuit » à droite, lignes de tâches avec
  vignette/titre/circuit/étape/demandeur/échéance rouge et décisions, section « Circuits actifs »
  avec déclencheur/chaîne en puces/charge/pastille, volet de droite titre + circuit + pas-à-pas +
  commentaire + trois décisions). Les seules différences sont des **données** (pièces du seed,
  libellés d'étapes, totaux, badge À traiter à 0), explicitement hors écarts ;
- aucun bouton d'administration, aucune section Règles ni Journal ne subsiste sur `/workflows` ; les
  fonctions déplacées sont présentes sur `/workflows/admin` (capture `workflows_admin.png`) ;
- `php vendor/bin/phpunit tests/php/Workflows` : **139 tests, 643 assertions, OK** ;
- `php vendor/bin/phpunit tests/php/Ui` : **161 tests, 861 assertions, OK** ;
- `npx playwright test tests/e2e/workflows.spec.ts tests/e2e/workflows-admin.spec.ts tests/e2e/listes-v2.spec.ts --grep "workflows|catalogue|Workflows"` :
  **4 / 4 passed** ;
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur**.

Aucun code n'a changé dans cette passe : les six écarts de l'extrait sont déjà traités (tableaux
ci-dessus) et verrouillés par `EcranCompositionTest`. Aucun `data-testid`, route, `name` de champ ni
action POST touché, aucun test affaibli ou supprimé, aucune donnée réelle, `tools/ui/maquettes.json`
inchangé (`Workflows → /workflows`).

## Passe 5 (correcteur) — refus de la porte d'acceptation corrigé

La porte a refusé deux tests PHPUnit, confirmés seuls sur base neuve
(`RecetteMetier\DiagrammeCircuitTest`, `Socle\AccesBaseUniqueTest`). Cause et correction, sans
affaiblir aucun test :

1. `AccesBaseUniqueTest` — `src/Workflows/Ecran.php` composait le `WHERE` et l'`ORDER BY` par
   concaténation de chaînes (`' WHERE ' . $conditions`, `$conditions . ' ORDER BY …'`), forme
   nouvellement interdite par la garde « un seul accès à la base ». `instances()` reçoit désormais la
   **liste des fragments constants** et compose par `sprintf`/`implode` ; toutes les valeurs restent
   des marqueurs liés (`?`). Oracle : le test de garde lui-même, inchangé, rouge avant, vert après.
2. `DiagrammeCircuitTest` — le verdict v5 a déplacé le schéma du circuit du listing par défaut
   (« Mes tâches ») vers le volet de droite de l'onglet « Circuits ». Le test, resté sur `/workflows`,
   ne trouvait plus `diagramme-transition-*`. Il vise maintenant
   `/workflows?onglet=circuits&circuit=<id>` ; **les trois assertions sont identiques** (un lien par
   transition réelle, aucun lien `valide-refuse` inventé), comme `EcranCompositionTest` et le parcours
   `listes-v2.spec.ts` l'avaient déjà acté. Comportement vérifié, pas d'affaiblissement.

**Mesures de la passe 5 :**

- `php vendor/bin/phpunit --filter 'DiagrammeCircuitTest|AccesBaseUniqueTest'` : **6 tests,
  29 assertions, OK** (rouge avant) ;
- `php vendor/bin/phpunit tests/php/Workflows tests/php/Ui tests/php/RecetteMetier tests/php/Socle` :
  **624 tests, 2969 assertions, OK** ;
- `node tools/ui/verifier-ecrans.mjs` sur `/workflows`, `/workflows?onglet=suivis`,
  `/workflows?onglet=circuits`, `/workflows?onglet=circuits&circuit=1`, `/workflows/admin` :
  **0 écart**, R1–R13, HTTP 200 ; captures dans `var/ui/gate-fix-workflows/`, comparées à
  `maquettes-kged/captures/Workflows.png` — structure conforme, seules les données diffèrent ;
- `npx playwright test tests/e2e/workflows.spec.ts tests/e2e/workflows-admin.spec.ts
  tests/e2e/listes-v2.spec.ts --project=parcours` : **7 / 7 passed** ;
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur**.

Commit : `7cb902c` — `workflows: SQL a parametres lies et diagramme verifie dans l'onglet Circuits (OPO)`.
Aucun `data-testid`, route, `name` de champ ni action POST touché ; aucune donnée réelle ;
`tools/ui/maquettes.json` inchangé (`Workflows → /workflows`).

## Limites / non fait

- Aucun écart du verdict n'est laissé « non fait ».
- Les écarts de **données** (ordre, compteurs, nombres d'étapes, millésime) ne sont pas corrigés,
  conformément à la règle du lot.
- La suite `Securite` conserve son erreur préexistante d'environnement (`DeplacementDroitsTest`),
  indépendante de ce lot et non masquée.

ETAT: fini
