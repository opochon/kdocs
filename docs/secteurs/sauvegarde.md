# Secteur SAUVEGARDE — sauvegarde et restauration de K-GED

Agent : DeepCode · Lot : v5-sauvegarde (prérequis de mise en production)

## Mission

Décision d'Olivier (02.12) : l'archivage peut se faire par sauvegarde de la base et des dossiers.
Le secteur produit une archive complète et cohérente, planifiée par le planificateur existant, et
une restauration qui ne peut JAMAIS écraser silencieusement une instance en service.

## Chemins (seuls modifiables par ce secteur)

`src/Sauvegarde/`, `tests/php/Sauvegarde/`, `tests/oracles/sauvegarde/`, `tools/sauvegarde.php`,
`templates/` (bloc localisé de la section Sauvegardes), `public/assets/` (aucune modification pour
ce lot), `.env.example` (bloc localisé).

Le secteur n'a **aucune table** (`Schema::installer` ne fait rien) : archives, manifestes, registre
et état de planification vivent à côté des sauvegardes, jamais dans l'index reconstructible.

## Contrat

- Archive `.tar.gz` nommée `kged-<base>-AAAAMMJJ-HHMMSS.tar.gz` contenant :
  - `base.sql` : `mariadb-dump --single-transaction` (InnoDB, sans verrou de table bloquant) ;
  - `documents/` : le fonds tel quel (fichiers, `.meta.json`, `.ged/`, `.versions/`, `.corbeille/`) ;
  - `configuration/.env` : configuration SANS secret en clair (AES-256-GCM avec `SAUVEGARDE_CLE`,
    ou mention explicite « non sauvegardé » si la clé manque) ;
  - `journal/audit.ndjson` : copie du journal d'audit ;
  - `manifeste.json` : format, date, base, version, build, nombre de documents, liste
    `chemin / taille / SHA-256` de chaque fichier.
- Destination configurable : dossier local ou partage UNC (`SAUVEGARDE_DESTINATION`, surchargeable
  par `var/sauvegarde.json` depuis l'écran).
- Rétention configurable : N quotidiennes (7), N hebdomadaires (4), N mensuelles (12). Les archives
  hors quota sont **rangées** sous `<destination>/.anciennes/` (jamais supprimées, journalisées).
- Garde-fou disque : refus AVANT écriture si l'espace libre descendrait sous le seuil (20 % par
  défaut), cause nommée (destination, pourcentage, seuil, taille estimée).
- Planification : `Ged\DepotFileserver\Ordonnanceur` (tâche Windows / crontab), réveil horaire,
  `tools/sauvegarde.php --auto` ne sauvegarde qu'une fois par jour après `SAUVEGARDE_HEURE` (02:00).
- Restauration complète : instance VIDE exigée (0 document en base, 0 fichier dans le fonds),
  confirmation explicite, manifeste vérifié AVANT toute écriture ; sinon refus nommé.
- Restauration d'un document : si le fichier vivant existe, la copie restaurée part sous
  `.restaurations/<horodatage>/` ; le fichier vivant n'est jamais remplacé.
- Écran Application : section « Sauvegardes » (dernière réussite, taille, documents, prochaine,
  destination, disque, secrets, échec visible), rétention/destination modifiables, boutons
  « Lancer une sauvegarde maintenant » et « Planifier chaque nuit », restauration complète et
  restauration d'un document. La ligne « Sauvegarde » des tâches planifiées porte un vrai `Lancer`.
