# Secteur DEPOT FILESERVER — archivage, versions, réversibilité (« le dossier fait foi »)

Agent : DeepCode (lot pilote `ged-mfiles-oracle-1`) · Juge : Claude sur le poste principal.

## Mission

Porter la famille **archivage / versions** de `docs/ARCHIVAGE-FILESERVER.md`, dictée par Olivier le
13.10.2026, SANS transformer la GED en coffre substitué au système de fichiers :

- **scan initial** avec empreinte sha256 de **tous** les fichiers du dépôt ;
- **veille** qui détecte et trace ce qui a été fait **hors GED** : modification, déplacement,
  suppression, apparition ;
- **versions** dans un dossier masqué `.<nom du fichier>` à côté du fichier (le confort) **doublées**
  d'un **dépôt séparé** adressé par contenu (la garantie), avec la correspondance vers l'emplacement
  d'origine ;
- **réversibilité** vers une gestion de fichiers classique (export propre, sans élément interne) ;
- code **portable Windows/Linux**, écrans, droits, tests. Zéro suppression de donnée.

Ce secteur **ne remplace pas** le stockage de versions du Socle (`.versions/`), qui reste branché à
l'index et à la reconstruction. Il ajoute la couche file-server demandée (dossier masqué `.<fichier>`,
garantie séparée, journal, export). La réconciliation des deux conventions de dossier est une
**demande au juge** (voir « Demandes »).

## Chemins (seuls modifiables par ce secteur)

`src/DepotFileserver/`, `tests/php/DepotFileserver/`, `tests/oracles/depot-fileserver/`,
`tests/e2e/depot-fileserver.spec.ts`, `tests/e2e/preparer-depot-fileserver.php`.

**Oracle M-Files** (même lot) : `tools/parite/extraire-mfiles.py`,
`tools/parite/corriger-correspondance-mfiles.php`, `tools/parite/juge-mfiles.php`,
`src/Parite/` (partagé, non modifié ici), `tests/parite/vecteurs/mfiles-*.json`,
`tests/php/Parite/Mfiles*.php`, `docs/parite/inventaire-mfiles.json`,
`docs/parite/mfiles-rest-api.capture.json`, `docs/parite/correspondance.json`.

## Modifications minimales signalées (hors chemins du secteur)

Comme les lots précédents, quelques lignes partagées ont été posées et sont signalées :

- `src/Kernel.php` : `'DepotFileserver'` ajouté à la liste des modules (une ligne).
- `src/Securite/DroitsRoutes.php` : quatre permissions `application:administrer` pour
  `GET /depot-fileserver` et ses trois mutations.
- `src/Ui/Rail.php` : entrée « Dépôt fichier » sous Administration.
- `templates/ecrans/depot-fileserver.twig` (nouveau) et `templates/layout.twig` (onglet bas
  « Plus » pour le téléphone).
- `tools/banc/sonde-securite.php` : trois charges CSRF défensives (les gestes exigent une
  confirmation explicite, la sonde ne déclenche donc aucun scan ni export).
- `tools/harness.ps1` : couche `9-parite-mfiles` (le juge Paperless reste inchangé).
- `.env.example` : `DEPOT_SEPARE`, `DEPOT_EXPORT`.
- **Lot v3-depot-veille** : `tools/installer.php` (premier relevé + planification),
  `tools/mettre-a-niveau.php` (réenregistre la planification), `tools/tache.php` (tâches
  `veille` / `etat-veille`, options `--etat`, `--poser`, `--retirer`, `--base`) et
  `templates/ecrans/depot-fileserver.twig` (état de la veille). Aucun autre chemin partagé.

## Modèle de données (le dossier fait foi)

- `<dépôt>/.depot-fileserver/empreintes.json` : manifeste `chemin → {empreinte, taille, mtime, vu_le, etat, absent_depuis, versionnee, garanti}`.
- `<dépôt>/.depot-fileserver/journal.ndjson` : journal des écarts (type, chemin, ancien chemin, empreinte).
- `<dépôt>/.depot-fileserver/dernier-releve.json` : résumé du dernier passage (instant, début/fin, durée ms, fichiers vus, compteurs, erreurs nommées).
- `<dépôt>/.depot-fileserver/planification.json` : dernière pose de la tâche (système, nom, intervalle, cause d'échec).
- `<dépôt>/<chemin>/.<fichier>/vNNN_<empreinte8>.<ext>` : versions de confort.
- `<DEPOT_SEPARE>/objets/<ab>/<cd>/<sha256>` + `<DEPOT_SEPARE>/correspondance/<sha256>.json` : la garantie.

## Demandes

- **Au juge (vue d'ensemble)** : la famille ajoute un second emplacement de versions (`.<fichier>`)
  à côté de `.versions/<fichier>/` du Socle. Faut-il unifier (adopter `.<fichier>` partout, ou
  brancher la veille sur `.versions/`) ? Décision de vue d'ensemble, hors périmètre de l'agent.
- **Au Socle** : brancher la veille DepôtFileserver sur les mêmes déplacements que l'`Indexeur`
  (aujourd'hui indépendants) éviterait deux passages ; à voir après décision ci-dessus.
- **Au juge** : les 103 opérations `mfiles:*` restées `absent` sont proposées, aucune exclusion
  posée par l'agent.

## Journal `ged-mfiles-oracle-1` — 13.10.2026

Voir `docs/lots/ged-mfiles-oracle-1.md` (chiffres par couche, porte qualité, `ETAT:`).

## Journal `v3-depot-veille` — 04.12.2026

Constat sur une instance installée : l'écran Dépôt fichier affichait « 0 contenu garanti » et
« aucun dernier relevé ». La veille n'avait jamais tourné et rien ne la planifiait.

- `Planification` + `Ordonnanceur` (Windows `schtasks`, Linux `crontab`, neutre en test) :
  tâche `\GED\<base>-veille` ou ligne `*/5` marquée, toutes les 5 minutes, IDEMPOTENTE
  (réinstaller remplace) et désinstallable (`php tools/tache.php veille --retirer`). État dans
  `.depot-fileserver/planification.json`.
- `Installation` : manifeste de départ → premier relevé complet AVEC progression → planification.
  `tools/installer.php` l'appelle ; `tools/mettre-a-niveau.php` réenregistre la planification sans
  relancer le fonds. En `APP_ENV=test` / base `gedv2_test`, seul le manifeste est bâti et aucune
  tâche système n'est posée (le corpus partagé reste en lecture seule).
- `Veille::passer()` mesure sa durée, compte les fichiers vus, nomme ses erreurs et écrit tout dans
  `dernier-releve.json`. Une panne sur un fichier n'arrête plus le passage : l'erreur est tracée,
  l'entrée précédente reste.
- `Scanner::scan($manifestePrecedent, $debutPrecedent)` réutilise empreinte + taille + `mtime` :
  un second relevé sans changement ne relit pas 2 000 fichiers (test : < 10 s).
- `DepotSepare::conserver()` ne recalcule plus l'empreinte quand l'objet est déjà là et ne réécrit
  plus les correspondances inchangées (les vues ne gonflent plus à chaque passage).
- Écran Dépôt fichier : dernier relevé (date, durée, fichiers vus), fichiers suivis, contenus
  garantis (empreinte vérifiée / manquants), écarts DU dernier relevé, prochaine exécution,
  planification et bouton « Relever maintenant » (même route, même `data-testid`). R1..R6 à 0.
- Commandes de contrôle : `php tools/tache.php veille --etat` (dernière exécution, durée, fichiers
  vus, erreurs, prochaine exécution), `--poser`, `--retirer`, `--base=<nom>`.

Tests : `tests/php/DepotFileserver/VeillePlanifieeTest.php` (5 tests) sur 2 000 fichiers FICTIFS ;
`tests/php/DepotFileserver` 33/33 ; `tests/php/Ui` 68/68 (5 ignorés connus) ; E2E dépôt 5/5 ;
porte `tests/oracles/depot-fileserver/porte.php` 6/6. Détails et chiffres dans
`docs/rapports/lots/v3-depot-veille.md`.
