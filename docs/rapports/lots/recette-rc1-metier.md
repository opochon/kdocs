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
- `EcranMetadonnees` affiche donc une nomenclature jamais vide ; le bouton `Poser les types` écrit
  exactement ce jeu. `tools/installer.php` le pose aussi pour toute base d'instance (la base de test
  en est dispensée, son corpus reste en lecture seule).
- `ATraiter` ne référence plus `Maquette::TYPES` ; `Regles::typesConnus()` (repli du classement) lit
  `Nomenclature::TYPES_DEFAUT`, sans seconde liste.
- Le libellé de l'écran Métadonnées dit « Poser les types » et cite les sept types.

**Preuves.** `phpunit` sur `RecetteMetier/NomenclatureUniqueTest`, `Socle/NomenclatureTest`,
`Socle/EcranMetadonneesTest`, `Ui/ATraiterNomenclatureTest` : 15 tests, 54 assertions, vert.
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

## Porte qualité

_(à venir)_
