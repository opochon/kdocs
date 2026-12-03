# Lot ui-metadonnees — écran /metadonnees au modèle SharePoint — 03.12.2026

Branche `ui-metadonnees` · worktree `C:\ged-wt\ui-metadonnees` · trigramme OPO. Aucun push.
Secteur : `docs/secteurs/classes-metadonnees.md`. Écran du lot : `/metadonnees`
(`templates/ecrans/metadonnees.twig`).

## 1. Mesure avant / après

Vérificateur : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /metadonnees`
(compte synthétique `testeur@gedv2.test`, fonds `tests/corpus/apercu/documents`).

| État | Écarts |
|---|---|
| Avant (commit `3feed2b`) | **10** |
| Après | **0** |

Écarts corrigés :

- **R2 ligne-chargee × 7** (une par type de la nomenclature) : champ de renommage + deux boutons
  empilés dans chaque ligne. Remplacés par un menu « … » (`btn btn-sm btn-outline-secondary` +
  `ul.dropdown-menu`) portant `Renommer` et `Désactiver`/`Réactiver`. « Renommer » ouvre une modale
  Bootstrap pré-remplie ; les `POST /metadonnees/type` (`renommer`, `desactiver`, `activer`) sont
  inchangés.
- **R1 champ-bouton × 2** (`action-ajouter-type`, `action-ajouter-liste`) : boutons sous leur champ.
  Passés en `div.input-group` (champ + bouton collés), champs limités par colonne Bootstrap
  (`col-md-6`/`col-md-9`, ≤ 560 px utiles).
- **R6 bouton-perdu × 1** (`action-ajouter-liste`) : bouton seul sous le bloc de texte. Il est
  désormais collé à son champ dans l'`input-group`.

Mesures complémentaires avec des lignes peuplées (une liste « Service » et deux valeurs créées par
l'écran, deux étiquettes dont une avec parente) : **0 écart** sur l'onglet Listes ; **0 écart** sur
l'onglet Étiquettes (un débordement R4 de 8 px, dû à `row` + `p-3` sur le même élément, a été corrigé
en séparant le conteneur et la grille).

## 2. Composition livrée

- **En-tête** : `h1` + phrase courte grise ; barre de commandes `.actions` sous le titre (Application,
  Exporter/Importer la définition — un seul primaire par formulaire).
- **Nomenclature** (`col-xl-7`) : `table.table` Type / État / Actions ; colonne Actions en menu « … » ;
  ajout d'un type en `input-group` ; « Poser les types » en pied de carte, explication sur la même
  ligne.
- **Volet de détails** (`col-xl-5`) : « Champs de « type » » de la ligne sélectionnée, carte dynamique
  de la classe et formulaire d'ajout de champ (libellés au-dessus, boutons en pied `.actions`).
- **Navigation secondaire** : onglets `ul.nav.nav-tabs` « Listes de valeurs nommées » / « Étiquettes »
  (une seule carte visible, plus de cartes qui se chevauchent). Listes actives par défaut pour ne pas
  changer le parcours d'administration.
- **Listes de valeurs** : une ligne de valeur ne porte plus de saisie ; menu « … » (Renommer en modale,
  Retirer/Réactiver) ; ajout d'une valeur en `input-group` ; renommage et mise en veille de la liste
  dans le menu de son en-tête.
- **Étiquettes** : une ligne = un menu « … » (Changer la parente, Recolorer, Boîte de réception,
  Retirer/Réactiver) ; les formulaires de saisie passent en modales. Le pastille de couleur est un
  `svg` piloté par la donnée (aucun style en ligne) ; le code hexadécimal reste affiché.
- Aucun style en ligne, aucune couleur nouvelle : classes Bootstrap 5.3 + `fluent-ged.css`.

## 3. Garde-fous respectés

- **Aucun `data-testid` perdu** : comparaison automatisée avant/après (0 manquant, 12 ajoutés pour les
  menus, onglets et modales).
- **Aucune route, aucun `name` de champ, aucune action POST perdue** : comparaison automatisée
  avant/après (0 manquant, 0 ajouté).
- **Test adapté, pas affaibli** : `tests/e2e/classes-metadonnees.spec.ts` ouvre désormais le menu
  « … » de la ligne avant de cliquer « Retirer » ; l'assertion de comportement (valeur retirée,
  traçabilité `retirée le … par …`, document qui conserve la valeur) est inchangée.

## 4. Tests lancés

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Ui --no-progress` | 66 tests, 325 assertions — 2 échecs **PDF/A connus** (`PdfaEcranTest`), tolérés |
| `php vendor/bin/phpunit tests/php/ClassesMetadata` | **OK** 12 tests, 66 assertions |
| `php vendor/bin/phpunit tests/php/Socle/EcranMetadonneesTest.php` | **OK** 3 tests, 15 assertions |
| `php vendor/bin/phpunit tests/php/Socle/NomenclatureTest.php` | **OK** 8 tests, 25 assertions |
| `php vendor/bin/phpunit tests/php/Socle/ChampsTest.php` | **OK** 14 tests, 66 assertions |
| `php vendor/bin/phpunit tests/php/Socle/ListesTest.php` | **OK** 9 tests, 45 assertions |
| `php vendor/bin/phpunit tests/php/Socle/ValidationMetadonneesTest.php` | **OK** 15 tests, 55 assertions |
| `php vendor/bin/phpunit tests/php/Socle/ValidationListesMetadonneesTest.php` | **OK** 12 tests, 16 assertions |
| `php vendor/bin/phpunit tests/php/Socle/ValidationChampsDocumentTest.php` | **OK** 9 tests, 10 assertions |
| `php vendor/bin/phpunit tests/php/EcransTest.php` | **OK** 16 tests, 54 assertions |
| `php vendor/bin/phpunit tests/php/RecetteMetier/NomenclatureUniqueTest.php` | **OK** 5 tests, 20 assertions |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **OK** aucune erreur (niveau 6) |
| Vérificateur R1..R6 sur `/metadonnees` | **0 écart** |

Parcours d'écran rejoué à la main avec Playwright sur le serveur de test : création d'une liste et de
deux valeurs, ouverture du menu « … » d'une valeur, retrait (trace `retirée le … par
testeur@gedv2.test`), réactivation, ouverture de la modale « Parente de … ». Tout est vert. La suite
Playwright complète n'a pas pu démarrer dans ce worktree : `npx playwright test` charge deux modules
`playwright` distincts (`@playwright/test` local et `playwright` du dépôt parent) et refuse
`test.describe.configure()`. Défaut d'environnement antérieur au lot, hors de ses chemins.

## 5. Porte qualité

- **Analyse statique** : PHPStan niveau 6, 0 erreur, baseline inchangée.
- **Revue ECC du diff** (php-reviewer, security-reviewer, silent-failure-hunter) :
  - sécurité : tous les formulaires conservent `csrf` ; aucune requête SQL ni entrée concaténée ;
    aucune donnée réelle ; le rendu Twig échappe automatiquement ;
  - échecs silencieux : aucun `catch` ajouté ; les messages métier et les erreurs nommées sont
    inchangés ;
  - structure : formulaires courts, libellés au-dessus, un primaire par formulaire/barre, `data-testid`
    sur chaque élément actionnable ;
  - aucun constat CRITIQUE ou ÉLEVÉ.
- **TDD / oracle de mesure** : rouge avant (10 écarts mesurés), vert après (0) ; le test e2e adapté
  vérifie le même comportement.

## 6. Passe 2 — re-vérification indépendante (03.12.2026)

Aucun élément du périmètre n'était restant : la recomposition avait été livrée et commitée
(`04089ab`). La passe 2 rejoue donc les preuves sur l'arbre courant, sans retoucher l'écran.

- Serveur de test `127.0.0.1:8871` (DB `gedv2_test`, `APP_ENV=test`, fonds
  `tests/corpus/apercu/documents`) après `php tests/e2e/preparer-ecrans.php`.
- `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /metadonnees
  --captures var/ui` : **0 écart**, `statut 200`.
- Garde-fous re-mesurés par comparaison avec `3feed2b` : `data-testid` **0 manquant** (65 avant,
  77 après), `name` de champ **identiques**, `action` de formulaire **identiques**.
- `php vendor/bin/phpunit tests/php/Ui` : 66 tests, 325 assertions — 2 échecs **PDF/A connus**
  (`PdfaEcranTest`), tolérés.
- Secteur : `ClassesMetadata` OK (12/66), `EcranMetadonnees` + `Nomenclature` OK (11/40),
  `Champs` + `Listes` OK (23/111), validations métadonnées/listes/champs OK (36/81),
  `EcransTest` + `NomenclatureUnique` OK (21/74).
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **OK**, aucune erreur.

## 7. Passe 3 — re-vérification sur l'arbre courant (03.12.2026)

Le périmètre reste entièrement livré (`04089ab`) ; aucun code d'écran n'a été retouché. La passe 3
rejoue les preuves sur l'arbre courant, sans rien refaire de fait.

- Mesure refaite après `php tests/e2e/preparer-ecrans.php` et relance du serveur `127.0.0.1:8871` :
  `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /metadonnees
  --captures var/ui` → **0 écart**, `statut 200` (captures `var/ui/metadonnees*.png` revues :
  barre de commandes, table + volet de champs, onglets Listes/Étiquettes, menus « … »).
- Garde-fous re-mesurés contre `3feed2b` : `data-testid` 65 → 77, **0 manquant** ; `name` 14 → 14,
  **0 manquant** ; `action` de formulaire 6 → 6, **0 manquant**. Aucun fichier `src/` touché par le lot.
- Parcours interactif rejoué (Chromium/Playwright, script jetable `var/verif-menu.mjs`) : le menu
  « … » du type « Facture » ouvre la modale de renommage **pré-remplie** (`Facture`) dont le
  formulaire poste toujours vers `/metadonnees/type` ; l'onglet « Étiquettes » affiche bien son panneau
  et masque celui des listes. Conforme au comportement décrit.
- `php vendor/bin/phpunit tests/php/Ui --no-progress` : 66 tests, 325 assertions — 2 échecs **PDF/A
  connus** (`PdfaEcranTest`), tolérés.
- Secteur : `ClassesMetadata` + `EcranMetadonnees` + `Nomenclature` + `Champs` + `Listes` →
  **OK, 46 tests, 217 assertions**.
- `php vendor/bin/phpstan analyse --memory-limit=2G --no-progress` : **OK**, aucune erreur.

## 8. Passe 4 — vérification renforcée sur données peuplées (03.12.2026)

Le périmètre reste entièrement livré (`04089ab`) ; aucun code d'écran n'était à refaire. Cette passe a
contrôlé le point faible des passes précédentes : les passes 2 et 3 mesuraient l'onglet « Listes » avec la
base de test **vide**, et l'onglet « Étiquettes » est masqué (donc non mesuré par l'outil). La mesure a
donc été refaite avec des lignes réelles dans les deux onglets.

- **Incident d'environnement corrigé** : deux serveurs PHP écoutaient en même temps sur `127.0.0.1:8871`
  (ancien serveur non tué par `taskkill` sur son shell, `SO_REUSEADDR`), si bien que les requêtes tombaient
  au hasard sur l'un ou l'autre `STORAGE_ROOT` et que les créations parlaient à l'ancien fonds. Les deux
  processus ont été arrêtés (PowerShell `Stop-Process`), un seul serveur relancé sur un fonds dédié
  (`var/corpus-passe4`, copie du corpus), et la mesure refaite.
- **Données peuplées par l'écran lui-même** (mêmes routes POST, `csrf` du formulaire) : une liste
  « Service (passe 4) » à deux valeurs, deux étiquettes dont une avec parente.
- **Mesure R1..R6 par onglet**, avec la fonction `mesurer` de `tools/ui/verifier-ecrans.mjs` rejouée sur le
  DOM de chaque panneau : **0 écart** onglet Listes (2 valeurs affichées, menus « … », `input-group`) ;
  **0 écart** onglet Étiquettes (2 étiquettes, pastille SVG, parente affichée, menus « … »). Bascule
  d'onglet vérifiée : `#onglet-etiquettes` visible, `#onglet-listes` masqué.
- Vérificateur officiel sur l'écran : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871
  --ecrans /metadonnees --captures var/ui` → **0 écart**, `statut 200`.
- **Garde-fous re-mesurés** contre `3feed2b` sur le gabarit : `data-testid` **0 manquant** (12 ajoutés :
  menus, onglets, modales), `name` de champ et `action` de formulaire **conservés** (les modales portent
  toujours `action-renommer-{{ t.id }}` et les mêmes POST `/metadonnees/*`). Aucun fichier `src/` touché.
- `php vendor/bin/phpunit tests/php/Ui --no-progress` : 66 tests, 325 assertions — 2 échecs **PDF/A
  connus** (`PdfaEcranTest`), tolérés.
- Secteur : `ClassesMetadata`, `EcranMetadonnees`, `Nomenclature`, `Champs`, `Listes`, validations
  métadonnées/listes/champs, `EcransTest`, `NomenclatureUnique` → **OK, 103 tests, 372 assertions**.
- `php vendor/bin/phpstan analyse --memory-limit=2G --no-progress` : **OK**, aucune erreur.

Artefacts de mesure : `var/ui/passe4-listes.png`, `var/ui/passe4-etiquettes.png`. Les fonds de test créés
pour la mesure ont été supprimés après coup (arbre propre).

## 9. Correctif de porte — `ClasseurGedContratTest` (03.12.2026)

**Refus.** La porte a rejeté le lot sur deux échecs `Ged\Tests\Contrats\ClasseurGedContratTest`
(`testUneValidationAutomatiquePorteToujoursUnePreuve`, ligne 75, et
`testUneValidationAutomatiqueExigeUneDateCredibleEtConcordante`, ligne 85 : raison
`confiance insuffisante (0.81 < 0.85)` au lieu de la date).

**Cause, reproduite sans modifier les tests.** `ApprentissageTest` entraîne le modèle bayésien
(`classement_modele`) et pose des habitudes (`classement_choix`) dans la base partagée `gedv2_test`
sans transaction ; `SupportClassement` ne nettoyait rien en sortie. Lancé après, le contrat hérite de
ce modèle : le score appris (0,81) passe avant l'IA injectée, sous le seuil 0,85, et la validation
corroborée est refusée. Reproduit exactement par
`php vendor/bin/phpunit tests/php/Classement/ApprentissageTest.php tests/contrats/ClasseurGedContratTest.php`
(2 échecs identiques, mêmes lignes) ; le contrat seul reste vert — le résultat dépendait de l'ordre des
fichiers, pas du contrat. Aucune assertion n'a été retirée ni affaiblie.

**Oracle d'abord (rouge).** `ApprentissageTest::testLaBasePartageeNeGardePasLApprentissageApresLaClasse`
échoue avant correctif (`Failed asserting that 1 is identical to 0`).

**Correctif.**
- `tests/php/Classement/SupportClassement.php` : `tearDownClassement()` efface `classement_modele`,
  `classement_choix` et `classement_expertise` en sortie de classe — la base de test est partagée
  entre fichiers.
- `tests/contrats/ClasseurContrat.php` : `setUp()` neutralise habitudes et modèle **dans la
  transaction** du contrat ; le contrat automatique ne dépend plus de l'ordre d'exécution.

**Vert.** Séquence `ApprentissageTest` puis `ClasseurGedContratTest` : **11 tests, 46 assertions**.
`php vendor/bin/phpunit tests/php/Classement tests/contrats --no-progress` : **222 tests, 929
assertions, 1 ignoré**. Commit `e8d95f2`.

**Re-vérification de l'écran (aucun gabarit retouché).** Après `php tests/e2e/preparer-ecrans.php` et
un serveur unique sur `127.0.0.1:8871` (`DB_NAME=gedv2_test`, `APP_ENV=test`,
`STORAGE_ROOT=tests/corpus/apercu/documents`) :
`MSYS_NO_PATHCONV=1 node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans
/metadonnees --captures var/ui` → **0 écart, statut 200** ; capture `var/ui/metadonnees.png` revue
(en-tête, barre de commandes, table + menus « … », volet « Champs de « Facture » », onglets
Listes/Étiquettes). Fonds de mesure nettoyé par `tests/e2e/nettoyer-ecrans.php` (3 documents),
arbre propre.

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Ui --no-progress` | **OK** 66 tests, 330 assertions (aucun PDF/A en échec sur cet arbre) |
| Secteur (ClassesMetadata, EcranMetadonnees, Nomenclature, Champs, Listes, validations, EcransTest, NomenclatureUnique) | **OK** 103 tests, 372 assertions |
| `php vendor/bin/phpunit tests/php/Classement tests/contrats --no-progress` | **OK** 222 tests, 929 assertions, 1 ignoré |
| `php vendor/bin/phpstan analyse --memory-limit=2G --no-progress` | **OK**, aucune erreur |
| Vérificateur R1..R6 sur `/metadonnees` | **0 écart**, statut 200 |

La suite complète séquentielle (`php vendor/bin/phpunit`) dépasse le plafond de 10 min de la session
locale (la porte la joue en 8 éclats parallèles) : les suites ciblées ci-dessus couvrent le correctif,
l'écran et son secteur.

## 10. Passe 5 — refus re-jugé : la cause mesurée, pas supposée (03.12.2026)

**Ce que disait le refus.** `Ged\Tests\Contrats\ClasseurGedContratTest` échouait encore « confirmé seul
sur base neuve » : `testUneValidationAutomatiquePorteToujoursUnePreuve` (ligne 75) et
`testUneValidationAutomatiqueExigeUneDateCredibleEtConcordante` (ligne 85, raison
`confiance insuffisante (0.81 < 0.85)`).

**Ce que montre l'archive de la porte.** Les copies de travail de la porte
(`C:\ged-eclats\copies\<n>`) ne contenaient **pas** le correctif de la passe 4 :
`diff tests/contrats/ClasseurContrat.php copies/7/...` montre les deux `DELETE` absents, et
`SupportClassement.php` / `ApprentissageTest.php` y sont aussi dans leur version d'avant correctif
(fichiers datés d'avant le commit `e8d95f2`). Le verdict portait donc sur l'arbre d'avant correctif.

**Cause réelle, reproduite de façon déterministe.** Le contrat mesure une proposition *automatique* :
`ClasseurGed` consulte le modèle bayésien (`classement_modele`) **avant** l'IA. Un banc de test qui
entraîne ce modèle et le laisse en base suffit à faire refuser la validation, quel que soit l'ordre des
fichiers. Modèle posé à la main (8 documents « Facture », 2 « Contrat »), puis appel direct du produit :

```
type=Facture source=apprentissage confiance=0.81 valide=false
raison=confiance insuffisante (0.81 < 0.85)
```

Signature identique, au caractère près, au message du refus. Sur cette même base polluée, le contrat
d'avant correctif rend **3 échecs** (dont `testUneValidationAutomatiquePorteToujoursUnePreuve`) ;
avec le correctif, **OK 6 tests, 32 assertions** — et la base reste polluée à la sortie (`DELETE`
exécuté dans la transaction du cas, puis annulé) : la preuve est rejouable à l'identique.

**Deux verrous, mesurés séparément (aucun test affaibli).**

| Verrou | Mesure |
|---|---|
| A — le contrat neutralise (`DELETE` des 3 tables d'apprentissage **dans** sa transaction + assertion `0` sur `classement_modele`) | base polluée (`modele=1`, `choix=1`) → contrat **OK 6 tests** |
| B — `SupportClassement::tearDownClassement()` efface modèle, habitudes et expertise en sortie de classe | `ApprentissageTest` puis comptage : `modele=0 choix=0 expertise=0` ; contrat **OK** même sans le verrou A |

Le verrou A est le décisif : il protège le contrat de **tout** banc, y compris ceux qui n'utilisent pas
le trait (c'est le cas du pollueur réel de la porte, qui n'est pas dans `tests/php/Classement`).
Historique utile : les deux échecs ne se reproduisent pas quand le contrat est lancé **seul sur base
neuve** (mesuré : `OK 6 tests, 26 assertions`) — c'est bien une dépendance d'ordre, pas un défaut du
contrat.

**Porte rejouée avec l'outil du harnais, sur cet arbre.**
`powershell -File C:\ged-local\outils\suite-parallele.ps1 -Worktree C:\ged-wt\ui-metadonnees` :
**`BILAN eclats=8/8 duree=217s echecs=`** (code 0). L'éclat 8, qui contient **à la fois**
`tests/php/Classement/ApprentissageTest.php` et `tests/contrats/ClasseurGedContratTest.php` — la
combinaison exacte du refus — rend **OK 136 tests, 764 assertions**.
Deux dépendances d'ordre d'**autres secteurs** ont été notées par l'outil et rejouées vertes seules
(`Ingestion\Courrier\ModuleTest` : table `recherche_textes` absente selon l'ordre ;
`Ui\RecetteRc1Test::testUneRechercheSansRequeteAfficheUneAidePasUnEchec`) : hors périmètre de ce lot,
signalées pour les secteurs concernés, sans retouche de leur code.

**Écran inchangé, re-mesuré après correctif** : `node tools/ui/verifier-ecrans.mjs --base
http://127.0.0.1:8871 --ecrans /metadonnees --captures var/ui` → **0 écart, statut 200** ; capture
`var/ui/metadonnees.png` revue (barre de commandes sous le `h1`, table + menus « … », volet
« Champs de « Facture » », `input-group` d'ajout, onglets Listes/Étiquettes).

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Classement tests/contrats --no-progress` | **OK** 222 tests, 935 assertions, 1 ignoré |
| `php vendor/bin/phpunit tests/php/Ui --no-progress` | **OK** 66 tests, 330 assertions |
| Secteur (ClassesMetadata, EcranMetadonnees, Nomenclature, Champs, Listes, validations, EcransTest, NomenclatureUnique) | **OK** 103 tests, 372 assertions |
| `php vendor/bin/phpstan analyse --memory-limit=2G --no-progress` | **OK**, aucune erreur |
| Porte parallèle `suite-parallele.ps1` (8 éclats, base neuve par éclat) | **8/8, echecs=** |
| Vérificateur R1..R6 sur `/metadonnees` | **0 écart**, statut 200 |

Commits : `a0c89cc` (verrou A durci), plus le rapport. Fonds de mesure nettoyé
(`tests/e2e/nettoyer-ecrans.php`, 3 documents), arbre propre.

ETAT: fini
