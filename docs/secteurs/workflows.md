# Secteur WORKFLOWS — déclencheurs, actions, états, designer

Agent : DeepCode · Juge : Claude Code (GLM est pris par V2-04) · Lot : V2-06 (après V2-03 et V2-07a)

## Mission
Deux niveaux, un seul moteur :
- **Règles** (Paperless) : un déclencheur (document reçu, ajouté, modifié, échéance planifiée) + des conditions
  (type, émetteur, étiquette, montant, texte) → des actions (poser type/émetteur/étiquettes/champs, assigner, notifier,
  demander une validation, appeler une jonction). Couvre 80 % des besoins sans dessin.
- **Circuits à états** (M-Files) : un document traverse des états (reçu → à valider → validé → payé / refusé), chaque
  transition a ses droits et sa trace. Gabarits livrés : *facture à seuil* (montant → rôle qui valide) et
  *contrat à échéance* (rappel avant la date de résiliation).
- **Designer** : les deux se dessinent au même endroit ; **essai à blanc** sur un vrai document du fonds, qui montre ce
  qui se passerait sans rien écrire.

## Chemins
`src/Workflows/`, `templates/ecrans/workflows*.twig`, `tests/php/Workflows/`, `tests/e2e/workflows*.spec.ts`

## Reprendre de GEDv1
Selon l'audit `GEDv1/var/audit-v2/glm-workflows-interface.md` (29-09) : s'inspirer de `app/Workflow/ExecutionEngine.php`
(machine à états start/step/resume/cancel, attentes, journal par nœud), du catalogue introspectif `NodeExecutorFactory`
(24 nœuds), de la boucle d'approbation par courriel à jeton (`WorkflowApprovalController` + `ApprovalWait`), du modèle
`approval_rules` (montant → rôle, délai) et de l'éditeur `workflow-designer.js`. Ne PAS reprendre : le double système
(linéaire + designer), le pont d'événements à FQCN mort, `WorkflowWorker`/`WorkflowScheduler` (morts). L'essai à blanc
n'a jamais existé : il est à écrire.

## Note reçue de ARCHIVAGE (V2-09, DeepCode, 29-09) — les actions du moteur n'écrivent pas un document scellé
Les actions `poser` / `etiqueter` du moteur passent déjà par `Ged\Contrats\Depot::mettreAJour()` : la garde
du secteur Archivage est donc branchée dans `DepotFichiers::mettreAJour()` et une règle qui viserait un
document scellé échoue **nommée** (le moteur la rattrape et la journalise, le document n'est pas touché).
Aucune modification de ce secteur n'est requise ; test de non-régression côté Archivage (`GardeTest`).
