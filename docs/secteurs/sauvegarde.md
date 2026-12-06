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

## Demandes hors secteur (faites, signalées)

- **Kernel** : ajout de `'Sauvegarde'` à la liste des modules appelés (une entrée).
- **Sécurité (`DroitsRoutes`)** : cinq routes POST sous `application:administrer`, en bloc localisé :
  `lancer`, `configurer`, `planifier`, `restaurer`, `restaurer-document`.
- **Interface** : `src/Ui/Application.php` (clé `sauvegardes`, ligne de tâche, carte « Dernière
  sauvegarde »), `templates/ecrans/application.twig` (bloc localisé section s-3),
  `templates/maquette/pages/Application.twig` (Lancer réel + alerte pour la seule ligne Sauvegarde),
  `src/Ui/Maquette/FournisseurApplication.php` (échec exposé), `src/Ui/Ecrans.php` (message d'issue).

## Journal du lot

1. Documentation lue : `AGENTS.md`, `docs/PLAN-GEDV2.md` (F12), `docs/instantanes.md`,
   `docs/ui/REGLES-ECRANS.md`, `docs/qualite/README.md`, maquette `Application` (capture + source).
2. Oracles écrits d'abord (vus rouges : classes absentes), puis implémentation :
   `Sauvegarde`, `Manifeste`, `Archive`, `Retention`, `GardeDisque`, `Secrets`, `RegistreSauvegardes`,
   `Reglages`, `DumperMariaDb`, `RestaurateurMariaDb`, `Processus`, `Binaires`, `Restauration`,
   `Planification`, `Module`, `Schema`.
3. Aller-retour réel prouvé sur `gedv2_test` : `mariadb-dump` + client MariaDB, table sonde
   supprimée puis restaurée à l'identique.
4. Écran : vérificateur `tools/ui/verifier-ecrans.mjs` sur `/application` et
   `/application?classique=1` → **0 écart** ; captures comparées à
   `maquettes-kged/captures/Application.png` (même cadre, même table de tâches, la ligne Sauvegarde
   ajoutée est celle de la maquette).
5. Porte qualité : PHPStan niveau 6 → 0 erreur ; PHPUnit secteur 28 tests / 160 assertions vert ;
   `tests/php/Ui` complet : seuls les 3 échecs PDF/A connus et tolérés (PdfaEcranTest).
6. Constat hors secteur : `.env.example` porte des valeurs d'API ressemblant à de vrais secrets
   (préexistant). À traiter par le secteur Sécurité/Harness ; le présent lot ne les recopie jamais
   en clair dans une archive.
7. Correction tentative 1 (refus de porte). Cause nommée : `ArbreCompletTest` (1 504 ms > 500 ms).
   Ce test n'est pas dans un chemin du lot (diff nul) et la porte a rejoué un oracle PÉRIMÉ : la
   mesure `assertLessThan(0.5, …)` y a été remplacée sur `origin/v2` par `f5d22473` (médiane de cinq
   passes + plancher « parcours nu » de la machine, budget absolu conservé) ; la branche repose sur
   ce commit et le test rejoué est vert. Défaut réel du lot, révélé par la porte sous « dépendances
   d'ordre » : `RestaurationTest` vidait la table `documents` de `gedv2_test` par un `DELETE` hors
   transaction, privant `Apercu\ModuleTest` (sans `setUp`, lit l'index) de ses lignes. Le vidage se
   fait désormais dans une TRANSACTION annulée en `finally` : l'oracle « instance vide » est
   inchangé, la base partagée garde ses lignes. Preuve par sonde (id 424242) : 0 document après le
   test avant correctif, 1 après ; `Apercu\ModuleTest` redevient vert après la correction.

## Porte qualité (ECC)

- Analyse statique : `php vendor/bin/phpstan analyse --memory-limit=2G` → `[OK] No errors`.
- Revue sécurité : argv en tableau (aucun shell), mot de passe MariaDB dans un fichier d'options
  temporaire supprimé aussitôt, archive sans secret en clair (test dédié), chemins de restauration
  refusant `..` et les chemins absolus, archive de restauration réduite à un nom de fichier de la
  destination configurée, aucune suppression de donnée utilisateur (les archives hors rétention sont
  rangées, pas effacées ; aucune instruction `DELETE` dans `src/`).
- Revue silence : chaque panne est nommée (étape, cause) et journalisée ; le registre de la
  destination reste lisible même si le journal d'audit est indisponible (cause tracée par
  `error_log`, jamais avalée).
- TDD : oracles rouges avant le code, non affaiblis ensuite.
