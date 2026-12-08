# Secteur SOCLE — dossier, métadonnées, versions, index, installateur

Agent : GLM · Juge : Codex · Lot en cours : V2-01

## Mission
Le dossier fait foi. Chaque document = un fichier + `<fichier>.meta.json` à côté ; versions dans `.versions/` à côté du
fichier ; la base MariaDB est un index que l'on peut **supprimer puis reconstruire à l'identique** depuis le dossier.

## Chemins (seuls modifiables par ce secteur)
`src/Socle/` (dont `src/Socle/Module.php` si le secteur expose des routes ; `src/Kernel.php` l'appelle, ne le modifie jamais),
`database/`, `migrations/` (schéma versionné, yiisoft/db-migration), `tools/installer.php`, `tools/mettre-a-niveau.php`,
`tools/reconstruire-index.php`, `tests/php/Socle/`, `tests/oracles/socle/`, `tests/oracles/migrations/`.
Tu IMPLÉMENTES le contrat `src/Contrats/Depot.php` (classe `Ged\Socle\DepotFichiers`) ; tu ne modifies pas l'interface.

## Reprendre de GEDv1 (audit 29-09, `GEDv1/var/audit-v2/deepcode-stockage.md`)
- `app/Services/FilesystemIndexer.php` : indexation, dédoublonnage par hash, `.versions/` (fonctionne, prouvé) — porter,
  en corrigeant la liste d'extensions (xls, xlsx, odt, rtf manquaient).
- `app/Services/StoragePathGenerator.php` + `ConsumeFolderService::createAndMoveToPath()` : rangement année/type/émetteur,
  assainissement des noms Windows.
- `app/Services/Storage/StorageRootResolver.php` : racines multiples par préfixe le plus long.
- `app/Services/DocumentMovementService.php` + `tests/integration/test_tracabilite_deplacement.php` : trace des déplacements.
- `tools/schema/*` : l'idée (schéma de référence + vérification colonne par colonne), pas les 126 tables.
- NE PAS reprendre : le second moteur d'indexation, l'API de versions concurrente (`nom_vN.ext` à la racine), les deux
  corbeilles, `restoreSnapshot()` (mort).

## Note V2-11 — versions téléversées — 02-10-2026

- Modification minimale signalée depuis Interface : `DepotFichiers::remplacerContenu()` conserve le même nom et les mêmes métadonnées, refuse le changement de type MIME, passe par `Archivage\Garde::interdireMutation()` puis archive le contenu entrant dans `.versions/` et met à jour empreinte/taille/MIME de l’index. Si le contenu sortant n’était pas encore archivé, il est archivé avant remplacement. Aucun fichier utilisateur n’est supprimé par le produit.
- Oracle : `RangementTest::testNouvelleVersionConserveLaPrecedenteEtIndexeLeNouveauContenu` (v1 + v2 archivées, index et courant = v2).

## Note V2-12c — restauration versionnée et navigation indexée — 02-10-2026

- Modification minimale signalée depuis Interface : `DepotFichiers::restaurerVersion()` reprend une archive `.versions/` comme une nouvelle version via `remplacerContenu()`, donc ne détruit aucune version, respecte le scellement et trace `restauration`.
- Modification minimale signalée depuis Interface : `EcranBibliotheque` utilise uniquement l'index `k_vivant` pour former l'arbre et filtre un dossier/ses descendants par préfixe SQL; aucun fichier du fonds n'est lu au GET.
- Oracle : `V212cTest` prouve v1 → v2 → restauration v1 = v3, et un dossier parent qui compte et filtre ses deux descendants.
