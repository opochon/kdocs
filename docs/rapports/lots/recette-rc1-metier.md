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

_(à venir)_

## Point 3 — Groupes cibles des gabarits de workflow

_(à venir)_

## Point 4 — Diagramme du circuit depuis les transitions réelles

_(à venir)_

## Point 5 — Seuil d'auto-classement 0,85

_(à venir)_

## Porte qualité

_(à venir)_
