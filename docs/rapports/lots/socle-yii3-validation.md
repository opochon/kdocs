# Lot socle-Yii3 — étape 3 : validation des saisies par yiisoft/validator

Branche `ged/socle-yii3-validation`, partie d'`origin/v2` (droits RBAC et schéma par migrations déjà fusionnés).
Nuit du 02 au 03-12-2026. Trigramme OPO. Aucun push.

## Mission

Remplacer la validation ad hoc dispersée dans les contrôleurs par des **règles déclarées**, jugées par
`Yiisoft\Validator\Validator`, avec des **messages français** et des **erreurs par champ**, sans modifier les
gabarits Twig. L'API rend un **422** avec la carte des erreurs par champ.

## Décisions

- **Un seul service** : `Ged\Socle\Validation` enveloppe le validateur du paquet. Le paquet ne livre pas le
  français : une catégorie de traduction `yii-validator` porte le dictionnaire français, donc les règles
  gardent leurs messages par défaut et la traduction se fait au rendu. Les mêmes règles servent aux écrans
  et à l'API.
- **Formes de sortie existantes conservées** : `ResultatValidation::message()` rend la chaîne unique déjà
  attendue par `erreur.twig` et les redirections `?erreur=` ; `erreurs()` rend la carte champ → messages
  pour l'API (422). Aucun gabarit n'a été modifié.
- **Objets de formulaire** : contraintes statiques en attributs PHP (`#[Required]`, `#[Length]`,
  `#[Email]`, `#[In]`, `#[DateReelle]`, `#[Montant]`), contraintes dynamiques (existence d'un rôle, d'un
  type, d'une étiquette, d'un dossier) en règles `Callback` fournies par `Validation::existe()`.
  `Formulaire::getRules()` ne rend QUE les règles dynamiques : `ObjectDataSet` fusionne déjà les attributs,
  les rendre deux fois dupliquait chaque message (constaté et corrigé pendant l'oracle rouge).
- **Règles métier** : date civile réelle `AAAA-MM-JJ` (`checkdate`, sans dépendre d'`intl`) ; montant
  numérique positif, point décimal ; listes fermées pour nature de champ, niveau de droit, langue, thème,
  mode, tri, algorithme d'appariement, type de partage ; existence vérifiée avant toute écriture.
- **Refus nommés** : les contrôleurs rendent `erreur.twig` avec l'étape et la cause française (HTTP 400
  pour l'administration, 422 pour les métadonnées/API), jamais « Erreur interne » quand la saisie est fausse.
  L'API ajoute `erreur.erreurs` (carte par champ) à la charge existante `etape`/`cause`/`reference`.

## Ce qui est branché

| Famille | Formulaire | Contrôleur / route |
|---|---|---|
| Comptes | `CompteCreation` | `POST /administration/comptes`, `POST /api/v1/comptes` |
| Groupes | `GroupeCreation` | `POST /administration/groupes`, `POST /api/v1/groupes` |
| Droits de dossier | `DroitDossier` | `POST /dossiers/{id}/droits` |
| Types de la nomenclature | `TypeNom`, `ReferenceExistante` | `POST /metadonnees/type` |
| Champs personnalisés | `ChampCreation`, `ReferenceExistante` | `POST /metadonnees/champ` |
| Étiquettes | `EtiquetteCreation`, `EtiquetteCouleur`, `ReferenceExistante` | `POST /metadonnees/etiquette` |
| Émetteurs | `EmetteurCreation` | `POST /application/emetteur` |
| Fiche document | `FicheDocument` | `POST /a-traiter/{id}/valider` |
| Métadonnées API | `MetadonneesDocument` | `POST /api/v1/documents[/{id}]`, `POST /api/v1/depots` |
| Mes réglages | `ReglagesSaisie` | `POST /reglages` |
| Vues enregistrées | `VueNom` | `POST /vues`, `POST /bibliotheque/vue`, `POST /recherche/vue` |
| Partage externe | `PartageExterne` | `POST /documents/{id}/partages/externe` |
| Workflows | `WorkflowNom` | `POST /workflows/circuits`, `POST /workflows/regles`, `POST /workflows/admin/{id}` |

Les services existants (Nomenclature, Champs, Etiquettes, Vues, Collaboration, `ATraiter`, `Catalogue`)
gardent leurs contrôles de défense en profondeur : la validation d'entrée précède, elle ne les supprime pas.

## Oracles (TDD)

- Rouge d'abord, enregistré :
  - `ValidationTest` : `Class "Ged\Socle\Formulaire" not found` avant le service, puis vert ;
  - `ValidationMetadonneesTest` : anciens messages/statuts refusés avant le branchement des formulaires ;
  - `DocumentsApiTest::testUneMetadonneeInvalideRend422…` : `400` et absence de `erreur.erreurs` avant le
    code, puis `422` par champ.
- Nouveaux fichiers d'oracles :
  - `tests/php/Socle/ValidationTest.php` (9 tests) : valide acceptée, champ vide, trop long, courriel
    invalide, date impossible, montant non numérique, valeur hors liste, identifiant inexistant, erreurs
    multiples par champ.
  - `tests/php/Securite/ValidationAdministrationTest.php` (10 tests) : comptes, groupes, droits de dossier,
    refus avant écriture, créations valides.
  - `tests/php/Socle/ValidationMetadonneesTest.php` (10 tests) : type, champ, nature, étiquette, couleur.
  - `tests/php/Socle/ValidationFicheDocumentTest.php` (16 tests) : fiche document, dates, montants,
    partage externe (réelle/future), réglages, vues, workflows.
  - `tests/php/Ui/ValidationEcransTest.php` (7 tests) : réglages, émetteurs, vues, en HTTP.
  - `DocumentsApiTest` (+1), `DepotApiTest` (+1), `ApiTroisAdministrationTest` (+1) : 422 et carte
    `erreur.erreurs` par champ, aucune écriture sur refus.
- Total nouveau : **55 tests / 132 assertions** environ (voir sorties ciblées ci-dessous).

## Porte qualité

- **PHPStan** niveau 6, baseline vide : **0 erreur** (`php -d memory_limit=1G vendor/bin/phpstan analyse`).
- **PHPUnit ciblé** :
  - `ValidationTest` : 9 tests / 19 assertions, OK ;
  - `ValidationAdministrationTest` : 10 / 24, OK ;
  - `ValidationMetadonneesTest` : 10 / 31, OK ;
  - `ValidationFicheDocumentTest` : 16 / 16, OK ;
  - `ValidationEcransTest` : 7 / 25, OK ;
  - `DocumentsApiTest` + `DepotApiTest` : 18 / 159, OK ;
  - `Workflows\ModuleTest` : 10 / 88, OK ;
  - `Securite\V213DroitsRolesTest` + oracles du lot : 21 / 168, OK.
- **PHPUnit complet, hors PDF/A** (exclusion des 5 classes d'Ingestion/UI de conversion PDF/A) :
  **1128 tests, 18794 assertions, 2 skips, sortie 0 — vert**.
- **PHPUnit complet avec PDF/A** : 1151 tests, 18906 assertions, **14 échecs, tous dans le domaine PDF/A**
  (`CopieArchivageTest`, `PilotePdfATest`, `RelancePdfATest`, `TachePdfATest`, `PdfaEcranTest`) et 4
  avertissements PHP produits par ces mêmes tests. Ce rouge est **antérieur au lot** : le premier rejeu
  avant toute modification échouait déjà sur `CopieArchivageTest::testUnPdfTexteDonneUneCopiePdfA2b…`
  (`ok` attendu, `echec` obtenu — outil de conversion externe indisponible). Aucun échec dans le périmètre
  du lot.
- **Revue du diff (grilles ECC)** :
  - `security-reviewer` : aucune requête SQL construite depuis une saisie ; `entiteExiste()` choisit sa
    requête par `match` sur une liste fermée. Les jetons API restent hors session et hors CSRF comme avant.
  - `silent-failure-hunter` : un refus est toujours nommé (étape + cause française) ; aucun `catch` nouveau
    n'avale une erreur. `Validation::existe()` ne juge pas une valeur vide (règle de présence séparée).
  - `php-reviewer` : `declare(strict_types=1)` partout, docblocks de types, méthodes courtes, aucun gabarit
    modifié, un seul service de validation.
- **Hors secteur touché, par mission explicite** : `src/Securite/Module.php`, `src/Ui/Module.php`,
  `src/Workflows/Module.php`, `src/Jonctions/{DocumentsApi,DepotApi,RessourcesApi,ErreurApi}.php`. Ces
  contrôleurs sont nommés dans la mission « contrôles qui reçoivent des saisies ». Aucun changement de
  permission, de route ou de gabarit.

## Commits (OPO)

- `7781a8d` socle: service de validation Yii3, messages fr et erreurs par champ
- `1963226` socle: comptes, groupes et droits de dossier validés par règles déclarées
- `c22b516` socle: types, champs et étiquettes validés par règles déclarées
- `e1e04d1` socle: fiche document, réglages, vues, émetteurs et workflows validés par règles
- `4aa8bbb` socle: API documents et dépôt, 422 avec erreurs par champ
- `1e5bbdc` socle: API comptes et groupes, 422 par champ

## Points de périmètre explicitement traités

- **Rôles** : il n'existe pas de route de création de rôle (la matrice RBAC est posée par la migration) ;
  l'existence et l'activité d'un rôle sont validées à chaque affectation (compte, groupe, API) par la règle
  `Validation::existe()`.
- **Dépôt de fichier** : le transport (fichier présent, extension admise, taille maximale, nombre borné)
  reste contrôlé par la porte d'upload, avec ses refus nommés ; les métadonnées qui accompagnent le dépôt
  sont jugées par `MetadonneesDocument` (API documents et dépôt). Un fichier n'est pas une valeur de
  formulaire : le forcer dans `yiisoft/validator` aurait dupliqué la porte d'upload sans rien prouver de plus.

## Limites et suite

- **Résolu en passe 2** : les autres verbes de `RessourcesApi` (étiquettes, types, champs, vues,
  émetteurs, emplacements, comptes, groupes, partages, profil, jetons, préférences) sont désormais
  jugés par des formulaires et rendent 422 avec `erreur.erreurs` par champ (voir la passe 2 ci-dessous).
- Le rouge PDF/A (outil de conversion externe) reste à traiter par le secteur Ingestion ; il n'est ni
  causé ni aggravé par ce lot.
- `Reglages::valeurs()` garde ses contrôles : la validation d'entrée les précède, elle ne les remplace pas
  (défense en profondeur sur un service aussi appelé hors HTTP).

## Passe 2 (correcteur, 03.12) — tous les verbes REST

**Constat.** La passe 1 s'arrêtait aux verbes du tableau ci-dessus ; les autres verbes de
`RessourcesApi` gardaient des refus 400 ad hoc. La mission exige « API : mêmes règles, réponse 422
avec erreurs par champ » : la passe 2 les branche sur les mêmes formulaires.

**Fait.**
1. Formulaires `ApiEtiquette`, `ApiType`, `ApiChamp`, `ApiVue`, `ApiEmetteur`, `ApiEmplacement`,
   `ApiCompte`, `ApiGroupe`, `ApiPartageCreation`, `ApiPartageModification`, `ApiProfil`, `JetonApi`
   et règles `PreferencesApi` : obligatoire, longueur, courriel, date réelle/future, nombre,
   liste fermée (nature, type de donnée Paperless, algorithme, portée, langue, thème, mode, tri,
   colonnes), existence (type, étiquette parente, document, rôle actif).
2. `Formulaire::obligatoire()` : présence conditionnelle selon le verbe (POST/PUT exige, PATCH ne juge
   que les clés reçues), message français.
3. `Emetteurs::algorithmeNormalise()` expose la normalisation des alias Paperless (`none`, `any`,
   `fuzzy`…) ; la règle `In(Matching::ALGORITHMES)` juge ensuite la valeur normalisée.
4. `RessourcesApi` : `entier()`, `booleen()`, `exigerRoleActif()` et `parentEtiquette()` supprimés au
   profit des formulaires ; `exigerValide()` rend **422** avec `erreur.erreurs` par champ ;
   les règles métier des services (gabarit de chemin, doublon) restent des 400 nommés.
5. Aucun gabarit Twig modifié.

**Oracles.**
- `ValidationApiReferentielsTest` (5 tests) : émetteurs, emplacements, comptes, groupes — saisie
  valide acceptée, nom vide/trop long, algorithme inconnu, chemin manquant, mot de passe court, rôle
  inconnu, PUT contre PATCH ; le refus métier du gabarit de chemin reste un 400 nommé.
- `ValidationApiRessourcesTest` (11 tests) : étiquettes, types, champs, vues, partages, profil,
  jetons, préférences — saisie valide acceptée, couleur fausse, type/nature/`data_type` inconnus,
  date impossible ou passée, document inexistant, courriel invalide, portée inconnue, réglage inconnu.
- **16 tests / 101 assertions** verts.
- `ApiQuatrePartageTest` (parité) : l'échéance passée passe de 400 à **422 avec
  `erreur.erreurs.expiration`** ; le refus reste prouvé et l'assertion est renforcée (carte par champ),
  pas affaiblie.
- Suite API élargie (13 classes : documents, dépôt, parité, oracles) : **49 tests / 399 assertions**,
  verte. `ValidationTest` (service pur) : 9 / 19, vert.

**Porte qualité.**
- PHPStan niveau 6, baseline vide : **0 erreur**.
- PHPUnit complet hors pdf/A (les 5 classes d'environnement exclues) : **1 144 tests, 18 896
  assertions, 2 sautés, sortie 0 — vert** en 15 min 10.
- PHPUnit ciblé après nettoyage des oracles : 16 / 101, vert.
- Revue ECC (`php-reviewer`, `security-reviewer`, `silent-failure-hunter`) : aucune requête SQL
  construite depuis une saisie (la vérification d'existence du partage est une requête préparée) ;
  un refus est toujours nommé (422 par champ, ou 400 métier) ; aucun `catch` nouveau n'avale une
  erreur ; `declare(strict_types=1)` partout ; aucun gabarit modifié.
- Limite assumée, inchangée : le fichier déposé reste jugé par la porte d'upload (transport), pas par
  le validateur ; seules ses métadonnées le sont.

Commits : `3f3fcfc` (API REST), `da8a4b3` (nettoyage des oracles). Aucun push.

## Passe 3 (correcteur, 03.12) — verbes d'écran restants et valeurs des champs

**Constat.** La passe 2 couvrait les verbes REST de `RessourcesApi` ; six saisies d'écran restaient
jugées par conversion ad hoc puis exception du service, avec des messages différents de la forme
déclarée :

- `POST /documents/{id}/partages` (partage interne) ;
- `POST /vues/{id}` (réglages d'une vue enregistrée) ;
- `POST /workflows/admin` (création de workflow, qui contournait `WorkflowNom`) ;
- `POST /metadonnees/liste` et `POST /metadonnees/liste/valeur` (listes de valeurs) ;
- `POST /application/emplacement` (emplacements de l'écran Application) ;
- `POST /documents/champ` (valeurs des champs personnalisés).

**Fait.** Sept formulaires : `PartageInterne`, `VueReglages`, `WorkflowCreation`, `ListeNom`,
`ListeValeur`, `EmplacementSaisie`, `ChampsDocument`. Règles déclarées : listes fermées (action,
type de destinataire, mode d'affichage, champs affichés, types de déclencheur et d'action, filtres,
champs d'action, état d'emplacement), obligatoire, longueur, courriel, date/nombre/montant, existence
(document, compte, groupe, partage, liste, valeur, emplacement). `WorkflowCreation` valide aussi le
destinataire d'un courriel et l'URL d'un webhook ; le retrait du titre reste refusé.

**Écriture partielle corrigée.** `ChampsDocument` juge TOUTES les valeurs avant la première écriture :
une valeur invalide en fin de formulaire ne laisse plus les précédentes écrites dans le `.meta.json`.
La grammaire des natures reste celle de `Champs::valider()` (source unique), appelée par une règle
déclarée ; rien n'est recopié.

**Oracles : 61 tests / 96 assertions.**
- `ValidationPartageInterneTest` 8, `ValidationPartageInterneEcranTest` 2 ;
- `ValidationVuesReglagesTest` 6, `ValidationVuesReglagesEcranTest` 3 ;
- `ValidationWorkflowCreationTest` 12 ;
- `ValidationListesMetadonneesTest` 12 ;
- `ValidationEmplacementTest` 7, `ValidationEmplacementEcranTest` 2 ;
- `ValidationChampsDocumentTest` 9.

Rouge d'abord : le formulaire absent (erreur fatale) ou, sur l'ancien code, des messages que les
nouveaux oracles refusent — « partage interne : destinataire invalide », « vue : mode d’affichage
inconnu », « le nom du workflow est requis », « liste : nom vide ou trop long », « emplacement : nom
vide ou trop long ». Vert après branchement. Ciblé : **61 / 96** verts.

**Porte qualité.**
- PHPStan niveau 6, baseline vide : **0 erreur** après chaque famille.
- PHPUnit complet hors les 5 classes PDF/A d'environnement (filtre négatif explicite) :
  **1 205 tests, 18 992 assertions, 2 sautés, sortie 0 — vert** en 14 min 08.
- Revue ECC : aucune requête SQL construite depuis une saisie (les tables d'existence du partage
  interne sont choisies par `match` sur une liste fermée, puis requête préparée) ; un refus est
  toujours nommé (422, ou 400 métier) ; aucun `catch` nouveau n'avale une erreur ;
  `declare(strict_types=1)` partout ; aucun gabarit Twig modifié.
- Limite inchangée : le fichier déposé reste jugé par la porte d'upload (transport) ; seules ses
  métadonnées le sont. La configuration applicative, les tâches, la corbeille et le TOTP, hors des
  familles nommées par la mission, gardent leurs contrôles de service.

Commits : `60a8c5a` (partage interne), `0d9ad28` (réglages de vue), `5553f11` (création de workflow),
`4a156bb` (listes de valeurs), `dcc1fb1` (emplacements), `e349c58` (valeurs des champs personnalisés).
Aucun push.


## Passe 4 (correcteur, 03.12) — règles de permission

**Constat.** Audit des modules à routes `POST` après la passe 3 : `Securite`, `Ui`, `Workflows` et les
trois Jonctions passent par les formulaires ; il restait **un** contrôleur de saisie sans règle
déclarée, `POST /permissions/regles` (famille « rôles / permissions » nommée par la mission, valeur
« permission existante »). `Permissions\Ecran::creer()` recopiait les champs à la main puis laissait
`Regles::valider()` refuser : un **rôle inconnu**, un **groupe inexistant** ou une **classe absente de
la nomenclature** étaient acceptés et stockés sans effet, et les messages (« nom requis », « au moins
une cible autorisée requise ») n'étaient pas ceux de la forme déclarée.

**Fait.** Formulaire `Ged\Socle\Formulaires\ReglePermission` (attributs + règles dynamiques) et
branchement dans `Permissions\Ecran::creer()` :

- `nom` obligatoire, 128 caractères au plus (`Length`) ;
- `groupe` : identifiant présent dans `securite_groupes` (requête préparée) ;
- `role` : rôle existant et **actif** — même source que la création de comptes ou de groupes
  (`securite_roles WHERE code = ? AND actif = 1`) ;
- `classe` : nom présent dans la nomenclature (facultatif = règle toutes classes) ;
- `champ` : clé possible `[A-Za-z0-9_-]` (`Regex`), `valeur` obligatoire quand un champ est visé ;
- `cible` : au moins un groupe ou un rôle (pseudo-champ, règle déclarée) ;
- `capacite` : au moins « voir » ou « modifier » (règle qui ne protégerait rien = refus) ;
- refus AVANT toute écriture, cause française nommant le champ, HTTP 400 rendu par `erreur.twig`
  (forme inchangée, aucun gabarit modifié). Un schéma indisponible reste une cause nommée.

**Oracle rouge d'abord.** `tests/php/Socle/ValidationReglePermissionTest.php`, joué sur l'ancien code :
**7 échecs sur 11** (rôle inconnu accepté en 303, classe fantôme acceptée, capacité absente avec
« lecture/modification », messages « requis » au lieu de « obligatoire »). Après branchement :
**11 tests / 49 assertions verts**.

**Non-régression ciblée.** `ValidationReglePermissionTest` + `tests/php/Permissions` (ModuleTest,
MoteurTest, vecteurs) : **21 tests / 99 assertions, vert**. Le scénario E2E existant
(`tests/e2e/permissions.spec.ts`) poste le rôle `utilisateur` proposé par la liste et une classe de la
nomenclature : les deux sont acceptés par les nouvelles règles.

**Porte qualité.**
- PHPStan niveau 6, baseline vide : **0 erreur** (une remontée `nullCoalesce.offset` corrigée, pas
  contournée).
- PHPUnit complet sur la tête de branche (mon nouveau fichier compris) : **1 239 tests,
  19 153 assertions, 2 sautés, 4 avertissements ; 14 échecs, tous dans les 5 classes PDF/A
  d'environnement** (`CopieArchivageTest` 8, `PilotePdfATest` 1, `RelancePdfATest` 2, `TachePdfATest` 1,
  `PdfaEcranTest` 2), cause connue et antérieure (outil de conversion externe absent). **Aucun échec
  hors de ce domaine** : le lot est vert sur tout son périmètre.
- Revue ECC : `security-reviewer` — les trois vérifications d'existence sont des requêtes préparées à
  paramètre lié, aucune requête construite depuis une saisie ; `silent-failure-hunter` — un refus est
  toujours nommé (400 avec étape, cause, référence), un schéma indisponible n'est pas avalé ;
  `php-reviewer` — `declare(strict_types=1)`, docblocks de types, méthodes courtes, un seul service de
  validation, aucun gabarit touché.

**Hors secteur touché, par mission explicite.** `src/Permissions/Ecran.php` (famille « rôles /
permissions » nommée par la mission), signalé dans `docs/secteurs/socle.md`. Aucune route, permission,
gabarit ni donnée modifiée ; la défense en profondeur de `Regles::valider()` est conservée pour les
appelants hors HTTP (même choix que les autres services du lot).

Commits : `75d861e` (règles de permission). Aucun push.

**Note d'environnement (03.12, 12:20).** Le verrou exclusif d'amorce (`tests/bootstrap.php`, fichier
`%TEMP%/gedv2_test.lock`) est tenu par **trois processus phpunit d'une autre session** (PID 27272 et
48420 depuis 12:44, PID 11100 depuis 12:59), arrêtés avant toute exécution. Tout nouveau rejeu attend
ce verrou : le rejeu ciblé de clôture n'a pas pu être relancé. Le code n'a pas changé depuis le rejeu
vert de 12:24 (**21 tests / 99 assertions**, PHPStan 0) ni depuis le PHPUnit complet de 12:26–12:40
(**1 239 tests**, seuls les 14 échecs PDF/A). Aucun processus d'une autre session n'a été tué ici ;
le verrou est à libérer côté poste avant le prochain passage du juge.

## Passe 5 (correcteur, 03.12) — actions d'état des émetteurs et des étiquettes

**Constat.** L'audit des branches `POST` des familles nommées, après la passe 4, a trouvé deux
saisies qui passaient encore par une conversion ad hoc puis par l'exception du service :

- `POST /application/emetteur`, actions `regle` et `actif` : l'émetteur visé n'était pas vérifié
  avant l'écriture, l'algorithme hors liste et un état forgé n'étaient refusés qu'en 400 par le
  service, et `valeur` hors `0`/`1` valait silencieusement « faux » ;
- `POST /metadonnees/etiquette`, actions `parent`, `boite` et `actif` : l'étiquette était vérifiée
  mais la parente ne l'était pas (400 du service), et l'état forgé valait silencieusement « faux ».

**Fait.** Quatre formulaires, sans modifier les gabarits :

- `EmetteurRegle` : identifiant existant, algorithme dans `Matching::ALGORITHMES` (alias Paperless
  normalisés comme l'API), motif borné à 255 caractères, insensibilité explicite ;
- `EmetteurActif` : identifiant existant, état dans la liste fermée `0`/`1` ;
- `EtiquetteParent` : étiquette et parente existantes, parente numérique, refus d'une étiquette
  comme sa propre parente ; la valeur vide reste « racine » ;
- `EtiquetteEtat` : identifiant existant, action `boite`/`actif`, état dans `0`/`1`.

Les routes `/application/emetteur` et `/metadonnees/etiquette` utilisent désormais les valeurs
validées ; les services `Emetteurs` et `Etiquettes` gardent leurs contrôles de défense en profondeur
pour les appelants hors HTTP. Aucune route, permission ni gabarit modifié.

**Oracles (11 tests).**
- `ValidationEcransTest` (+6) : règle sur émetteur inconnu, algorithme inconnu, règle valide
  enregistrée, bascule sur émetteur inconnu, état hors liste, mise en veille valide ;
- `ValidationMetadonneesTest` (+5) : parente inconnue, auto-parenté, parente existante acceptée,
  état d'étiquette hors liste, boîte de réception valide.

Sur l'ancien code, les refus attendus étaient des 400 (ou des 303 pour un état forgé) : les oracles
sont rouges avant le branchement. Après branchement, les deux classes ciblées passent :
**28 tests / 107 assertions, vert**. Une vérification pure des formulaires (sans base) a couvert
15 cas supplémentaires.

**Porte qualité.**
- PHPStan niveau 6, baseline vide : **0 erreur** sur les six fichiers modifiés
  (`phpstan analyse` ciblé) ; le passage complet de la branche était vert avant cette passe.
- PHPUnit ciblé : **28 tests / 107 assertions**, sortie 0, en 13,3 s après obtention du verrou.
- Revue ECC : `security-reviewer` — aucune requête SQL construite depuis une saisie, l'existence
  est un callback de service (requête préparée côté service) ; `silent-failure-hunter` — chaque refus
  est un 422 nommé par champ, aucun `catch` muet ajouté ; `php-reviewer` — `declare(strict_types=1)`,
  règles déclarées uniquement, aucun gabarit touché.
- PHPUnit complet, hors les 5 classes PDF/A d'environnement (filtre négatif explicite) :
  **1 227 tests, 19 092 assertions, 2 sautés, sortie 0 — vert** en 9 min 49.
- Environnement : le verrou `gedv2_test` était tenu par des passages concurrents d'autres
  sessions ; le ciblé a attendu 9 minutes, le complet a démarré dès qu'il l'a obtenu. Aucun
  processus d'une autre session n'a été tué. Les 14 échecs PDF/A connus (outil de conversion
  externe) restent hors de ce filtre et hors du périmètre du lot.

Commits : `1ff5a87` (émetteurs), `9d6d5b2` (étiquettes). Aucun push.

ETAT: fini
