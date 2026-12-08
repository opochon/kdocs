# Secteur ARCHIVAGE LÉGAL — scellement, horodatage, rétention

Agent : DeepCode · Juge : Claude Code · Lot : V2-09

## Mission
Un document scellé devient intouchable pendant sa durée légale (10 ans par défaut, CO art. 958f ; OLICO pour la forme) :
- **Scellement** : empreinte sha256 du fichier et de son `.meta.json`, jeton d'horodatage RFC 3161 (TSA) sur cette
  empreinte, le tout écrit dans le dossier (`.scellement/<fichier>.tsr` + `.json`) — le dossier fait foi.
- **Intouchable** : toute écriture (mise à jour des métadonnées, nouvelle version, corbeille, déplacement) sur un document
  scellé est refusée **au niveau du service** (Socle `DepotFichiers`, corbeille, workflows), pas route par route — c'est
  le défaut exact de GEDv1 (5 routes gardées, le reste ouvert).
- **Vérification** : un outil rejoue l'empreinte et le jeton ; un fichier altéré hors application est signalé.
- **Rétention** : échéance calculée par type (table de durées modifiable), liste « à échéance », jamais d'effacement
  automatique — la fin de rétention propose, un humain décide (et le journal le trace).

## Chemins
`src/Archivage/`, `tests/php/Archivage/`, `tests/oracles/archivage/`, `tools/verifier-scellements.php`,
`tools/sceller.php`, `src/Ui/`, `templates/`, `public/assets/`, `tests/e2e/`, `.env.example`

## Reprendre de GEDv1 (lecture seule, audit `GEDv1/var/audit-v2/deepcode-stockage.md`)
`app/Services/Compliance/TsaService.php` (client RFC 3161 réel et testé, jamais câblé : le câbler),
`RetentionPolicyService` (table de durées), l'idée de `LegalArchiveService` — mais la garde au niveau du service.
