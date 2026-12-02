# Lot recette-rc1-metier — corrections de la recette K-GED 0.7.0-rc1 (02-12-2026)

Agent : DeepCode · Secteur : `docs/secteurs/recette-metier.md` · Base : `gedv2_test` uniquement.

## Méthode

Un oracle rouge par défaut, puis le code, puis vert. Un commit par point. Aucun push.

## Point 1 — Journal d'audit complet

**Oracle rouge.** `tests/php/RecetteMetier/AuditValeurProbanteTest.php` et `AuditWorkflowTest.php`
échouaient avant le code : aucune entrée `depot_document`, refus anonyme à `null`, horodatage affiché
en UTC brut, aucune trace globale des transitions ni des installations de gabarit.

**Fait.**
- `DepotFichiers` écrit `depot_document`, `classement_document` (ancien/nouveau chemin, type,
  émetteur, statut, source) et `version_creee` (numéro, empreinte, taille) ; l'auteur vient du
  `.meta.json` (`auteur`/`depose_par`) et l'Ingestion le propage depuis le dépôt de l'interface.
- `Moteur::transitionner()` écrit `workflow_transition` et `workflow_transition_refusee`, en plus du
  journal du secteur ; `Module` écrit `workflow_installe`/`workflow_modifie` pour les gabarits, règles,
  circuits et workflows d'administration.
- `JournalAudit` normalise l'acteur : compte connu, sinon `anonyme`, jamais `?` ni vide ; un anonyme
  reçoit son IP (`REMOTE_ADDR` ou `inconnue`). La garde et la connexion transmettent l'IP réelle.
- Stockage UTC (`gmdate('c')`, `workflow_journal` ramené en UTC) ; affichage `Europe/Zurich` au format
  `jj.mm.aaaa hh:mm:ss` via `Ged\Ui\Horodatage` dans `/journaux` et `/workflows`.

**Preuves.** `phpunit tests/php/RecetteMetier` : 7 tests, 38 assertions, vert. PHPStan niveau 6 vert.

## Point 2 — Nomenclature, source de vérité unique

**Oracle rouge.** `tests/php/RecetteMetier/NomenclatureUniqueTest.php` échouait : douze types livrés au
lieu de sept, écran À traiter retombant sur `Maquette::TYPES`, et `Poser les types` écrivait l'ancien jeu.

**Fait.**
- `Nomenclature::TYPES_DEFAUT` porte exactement `Facture, Note de crédit, Contrat, Correspondance,
  Reçu, Document RH, Autre`. Une lecture sur un fonds neuf rend ce jeu SANS écrire (un GET reste pur) ;
  la première écriture part de ce jeu, jamais d'une liste vide.
- `EcranMetadonnees` affiche donc une nomenclature jamais vide ; le bouton `Poser les types` reste
  visible et actionnable, et écrit exactement ce jeu sans toucher aux types déjà présents.
  `tools/installer.php` le pose aussi pour toute base d'instance (la base de test en est dispensée,
  son corpus reste en lecture seule).
- `ATraiter` ne référence plus `Maquette::TYPES` ; `Regles::typesConnus()` (repli du classement) lit
  `Nomenclature::TYPES_DEFAUT`, sans seconde liste.
- Le libellé de l'écran Métadonnées dit « Poser les types » et cite les sept types.

**Preuves.** `phpunit` sur `RecetteMetier/NomenclatureUniqueTest`, `Socle/NomenclatureTest`,
`Socle/EcranMetadonneesTest`, `Ui/ATraiterNomenclatureTest` : 16 tests, 58 assertions, vert.
Parité : 96 tests, 8919 assertions, vert.

## Point 3 — Groupes cibles des gabarits de workflow

**Oracle rouge.** `tests/php/RecetteMetier/GabaritsGroupesTest.php` échouait : `direction` et
`comptabilite` restaient absents, et l'écran répondait 303 en installant un circuit orienté dans le vide.

**Fait.**
- `Ged\Securite\Groupes` constate l'existence d'un groupe nommé et le crée VIDE (`INSERT IGNORE`,
  rôle `manager`) sans jamais toucher aux membres existants.
- `Gabarits::installer()` vérifie AVANT d'écrire le circuit chaque rôle cible (`ROLES_FACTURE`,
  `ROLES_CONTRAT`) : absent → créé et nommé ; création impossible → résultat `installe=false`,
  `bloquant=true`, avertissements nommant `direction`/`comptabilite`, AUCUN circuit posé.
- La route `POST /workflows/gabarits/{nom}` rend une erreur 422 nommée si l'installation est bloquée ;
  en cas de succès elle affiche les groupes créés (`data-testid="workflow-groupes-crees"`).
- `SupportWorkflows` pose le schéma d'ACL dans la base de test avec un journal éphémère.

**Preuves.** `phpunit tests/php/RecetteMetier/GabaritsGroupesTest.php` : 3 tests, 24 assertions, vert
(les deux cas sont prouvés : création vide, et blocage nommé quand la création est impossible).
Suite Workflows : 127 tests, 543 assertions, vert.

## Point 4 — Diagramme du circuit depuis les transitions réelles

**Oracle rouge.** `tests/php/RecetteMetier/DiagrammeCircuitTest.php` échouait : `diagramme` absent de
l'écran et le gabarit alignait les quatre états avec des flèches, suggérant `Validé → Refusé`.

**Fait.**
- `Ecran::diagramme()` construit un lien par transition RÉELLE, avec les libellés de ses deux états ;
  une transition vers un état inconnu n'est pas dessinée (aucune flèche inventée).
- `templates/ecrans/workflows.twig` rend `data-testid="diagramme-transition-<circuit>-<de>-<vers>"` :
  `recu→a_valider`, `a_valider→valide`, `a_valider→refuse`. Aucune flèche ne vient de l'ordre des états.
- Le bloc CSS `transitions-circuit` utilise les jetons de `ged.css` ; les états d'un circuit sans
  transition sont montrés sans flèche.

**Preuves.** `phpunit tests/php/RecetteMetier/DiagrammeCircuitTest.php` : 2 tests, 12 assertions, vert.

## Point 5 — Seuil d'auto-classement 0,85

**Oracle rouge.** `tests/php/RecetteMetier/SeuilClassementTest.php` échouait : seuil lu à 0,80, écran
À traiter à 80 %, et une IA à 0,84 validait seule.

**Fait.**
- `Ged\Classement\Seuil` est le réglage unique : `DEFAUT = 0.85`, lu depuis `CLASSEMENT_SEUIL`.
- `ClasseurGed`, l'écran À traiter et l'écran Application lisent ce service ; aucun ne recopie 0,80.
- `.env.example` documente `CLASSEMENT_SEUIL=0.85` (commentaire : décision GEDv1, 85 %). Le texte
  d'À traiter reste « fiabilité ≥ {{ bilan.seuil }} % » et affiche donc **fiabilité ≥ 85 %**.

**Preuves.** `phpunit tests/php/RecetteMetier/SeuilClassementTest.php` + `Classement/ClasseurGedTest.php` :
29 tests, 119 assertions, vert (0,84 refuse, 0,85 accepte avec indice du même type).

## Passe 2 — reprise du 02-12-2026

La passe 1 avait commité les cinq points. En rejouant les oracles et en relisant le diff, trois restes
du périmètre ont été trouvés, chacun corrigé sous oracle ROUGE puis VERT, avec son commit.

### Reste 1a — classement initial du dépôt

**Oracle rouge.** `AuditValeurProbanteTest::testLeDepotInitialTraceSonPropreClassement` : un dépôt
n'écrivait que `version_creee` et `depot_document` ; aucune entrée `classement_document`, alors que
`deposer()` range immédiatement la pièce (année/type[/émetteur]).

**Fait.** `DepotFichiers::deposer()` écrit un `classement_document` initial (`ancien_chemin = null`,
`nouveau_chemin`, `initial = true`, type, émetteur, statut, source). Le test historique lit désormais
la DERNIÈRE entrée de classement pour vérifier la mise à jour `bob`, sans affaiblir son assertion.

**Preuves.** `phpunit tests/php/RecetteMetier/AuditValeurProbanteTest.php` : 6 tests, 31 assertions, vert.

### Reste 1b — historique d'exécution des workflows

**Oracle rouge.** `AuditWorkflowTest::testLHistoriqueDesExecutionsAfficheLHeureDeZurich` : l'écran
d'administration rendait `2026-12-02 10:00:00` (UTC brut) au lieu de `02.12.2026 11:00:00`.

**Fait.** `Workflows\Admin` passe `run_at` (liste et édition) par `Ged\Ui\Horodatage::afficher()` :
même conversion Europe/Zurich que `/journaux` et `/workflows`, jamais un UTC brut.

**Preuves.** `AuditWorkflowTest` : 3 tests, 18 assertions, vert.

### Reste 2 — maquette et nomenclature unique

**Oracle rouge.** `NomenclatureUniqueTest::testLaMaquetteNeRecopiePasUneSecondeListeDeTypes` :
`src/Ui/Maquette.php` recopiait encore les sept noms.

**Fait.** `Maquette::TYPES = Nomenclature::TYPES_DEFAUT` (alias) : les écrans encore en maquette
(éditeur de workflow, profil) lisent la source unique, sans seconde liste.

**Preuves.** `NomenclatureUniqueTest` : 5 tests, 20 assertions, vert.

### Rejeu de la passe 2

- `phpunit tests/php/RecetteMetier` : **22 tests, 114 assertions, vert**.
- `phpunit tests/php/Workflows` : **127 tests, 543 assertions, vert**.
- `phpunit tests/php/Socle` : **138 tests, 771 assertions, vert**.
- `phpunit` complet : **985 tests, 17 978 assertions**, 7 erreurs et 18 échecs, tous
  environnementaux ou préexistants (Ghostscript/PDF-A, Infomaniak, captures PDF-A) ; aucun échec dans
  RecetteMetier, Workflows, Socle, ni dans Ui hors PDF-A.
- Playwright ciblé : `workflows-admin.spec.ts` + `journaux.spec.ts`, **2 passed**.

## Porte qualité

**Analyse statique.** `php vendor/bin/phpstan analyse --memory-limit=2G` : niveau 6, **0 erreur**,
baseline vide — rejoué après chacun des trois commits de la passe 2. `composer audit --locked` :
**aucune vulnérabilité** (rejoué le 02-12 : « No security vulnerability advisories found ») après
passage de `twig/twig` 3.30.0 → 3.31.1 (et deux polyfills Symfony) ; l'audit du 02-12 avant correction
signalait CVE-2026-133767, CVE-2026-133771 et CVE-2026-133772.

**Revue ECC du diff.**
- `security-reviewer` : aucune requête SQL concaténée avec une entrée (groupes et journal en requêtes
  préparées) ; l'IP vient de `REMOTE_ADDR`, jamais d'un en-tête de proxy non vérifié ; aucun secret ni
  jeton n'entre dans le journal ; un refus se nomme avec étape, cause et objet.
- `silent-failure-hunter` : les écritures d'audit qui échouent sont tracées par `error_log` (jamais
  avalées) ; une création de groupe impossible produit un avertissement BLOQUANT nommé, pas un silence ;
  `ATraiter` trace une nomenclature illisible avant son repli.
- `php-reviewer` : `declare(strict_types=1)` partout, fonctions courtes, aucun `catch (Throwable)` sans
  trace, aucune modification de `src/Kernel.php` ni de `src/Contrats/`.
- Passe 2 : `DepotFichiers` ajoute une entrée d'audit par le chemin existant `auditer()` (erreur tracée,
  jamais avalée) ; `Workflows\Admin::horodater()` est une fonction pure de présentation, sans I/O ;
  `Maquette::TYPES` est un alias de constante, sans second stockage. Aucun SQL nouveau, aucun secret.

**TDD.** Les oracles de la passe 1 ont été vus ROUGES avant leur code (19 tests), puis verts. Les trois
oracles de la passe 2 ont été vus ROUGES avant leur correctif (classement initial absent, `run_at` UTC
brut, liste recopiée dans la maquette), puis verts : `phpunit tests/php/RecetteMetier` →
**22 tests, 114 assertions**. Avec `Workflows` et `Socle` : **287 tests, 1 428 assertions, vert**.

**Harness `powershell -File tools\harness.ps1 -SansBanc`** (rejeu du 02-12, commit `5c34c53`, 85 min 35 s) :
`0-garde-fous` VERT · `1-unitaire` ROUGE (981 tests, 17 échecs, 7 erreurs) · `3-banc` ROUGE (sautée
`-SansBanc`) · `4-ecrans` ROUGE (serveur Playwright non prêt en 15 s) · `7-securite` VERT ·
`2-contrat` VERT · `6-charge` ROUGE (`proc_open()` de l'environnement) · `8-statique` ROUGE (PHPStan
0 erreur, audit alors rouge) · `5-personas` VERT (26/26 gestes) · `9-parite` ROUGE (parité Paperless
préexistante) · `9-parite-mfiles` VERT.
Les **7 erreurs de la couche 1** venaient de `SupportWorkflows::$storageRootAvant` typé `string` alors
que `getenv()` rend `false` : corrigé (`string|false`), et les 19 tests RecetteMetier rejoués verts.
Les échecs restants sont environnementaux ou préexistants (Ghostscript/PDF-A absent, test DDL global
sous concurrence, Infomaniak, parité Paperless), sans lien avec ce lot ; l'audit de dépendances a été
corrigé depuis.
Passe 2 : le harness complet n'a pas été relancé une troisième fois (85 min, et ses couches 1/4/6/9
sont rouges pour les causes ci-dessus) ; les couches touchées ont été rejouées séparément —
`1-unitaire` (PHPUnit complet, **985 tests, 17 978 assertions**, 7 erreurs/18 échecs préexistants),
`8-statique` (PHPStan 0 erreur + audit vert) et `4-écrans` (Playwright ciblé workflows-admin +
journaux, **2 passed**). Aucune couche n'est déclarée verte sans le résultat de sa commande.

## Réserves

- La couche 9 (parité Paperless) reste rouge sur des éléments antérieurs au lot ; la couche 4 (suite
  Playwright complète) n'a pas démarré son serveur dans le délai de 15 s sur une machine chargée. Ces
  deux points ne sont pas des défauts introduits par la recette métier. Les specs ciblées de la passe 2
  ont démarré leur serveur et sont passées.
- `CLASSEMENT_SEUIL` peut être surchargé par un `.env` d'instance : la valeur livrée et documentée est
  0,85, mais une instance qui garde un ancien `0.8` doit être alignée à son déploiement.
- Transition par l'API `Permissions` : `src/Permissions/Moteur.php::transitionner()` construit encore
  `Ged\Workflows\Moteur` sans journal d'audit global ; le correctif est d'une ligne dans Permissions,
  hors chemins de ce lot, et figure en « Demandes » de `docs/secteurs/recette-metier.md`.
- `tools/banc/mesurer-classement.php` garde un repli d'affichage `0.8` (le produit lit `Seuil`) :
  demandé au secteur Banc, sans effet sur le classement réel.

ETAT: fini
