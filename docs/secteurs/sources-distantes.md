# Secteur SOURCES DISTANTES — K-GED sans copie

Agent : DeepCode (correcteur) · Lot : `v5-sources-distantes` · Branche : `ged/v5-sources-distantes`
Documentation API : `docs/sources-distantes.md` (pages officielles citées) · Rapport : `docs/rapports/lots/v5-sources-distantes.md`

## Mission

Connecter K-GED à OneDrive/SharePoint, Google Drive et kDrive d'Infomaniak **sans copier les fichiers** :
les éléments restent dans leur drive, K-GED les indexe (métadonnées, texte extrait, empreinte, vignette
bornée), les classe, les cherche et les affiche. Trois gestes explicites : **Connecter** (défaut,
indexation sans copie), **Rapatrier** (copie locale après contrôle d'espace disque et quota), **Envoyer
en ligne** (seule écriture vers un drive, à la demande, journalisée). Lecture seule par défaut.

## Chemins

- `src/Contrats/SourceDistante.php` — interface commune (lister, delta, flux, lien, droits).
- `src/Contrats/Publicateur.php` — écriture explicite « Envoyer en ligne ».
- `src/SourcesDistantes/` — adaptateurs Graph / Google / kDrive, transport cURL + double, limiteur,
  secrets AES-256-GCM, schéma, indexeur delta reprenable, cache vignettes LRU, rapatriement, envoi,
  recherche, écran, routes.
- `migrations/M261205000100SourcesDistantes.php` — schéma + permission `sources:consulter`.
- `tools/charge/sources-distantes.php` — banc 200 000 éléments (doubles, dossier temporaire vidé).
- `templates/ecrans/sources-distantes.twig` — écran Administration › Sources distantes.
- `tests/php/SourcesDistantes/` — 36 tests (adaptateurs, limiteur, secrets, indexeur, cache,
  rapatriement, envoi, recherche, écran, routes/OAuth).

## Décisions

- **Jamais de copie en mode Connecter** : le contenu est lu en flux, haché, extrait, puis le temporaire
  est supprimé. Seul le texte borné et une vignette SVG de quelques centaines d'octets restent.
- **Jeton delta opaque** : Graph `@odata.deltaLink` (jamais `@odata.nextLink`), Google
  `newStartPageToken`, kDrive `cursor`. Le jeton n'est écrit qu'après traitement complet de la page.
- **Limitations** : `Retry-After` prioritaire, backoff exponentiel avec gigue, 5 tentatives, 403/404
  jamais rejoués, `410`/jeton refusé = reprise complète.
- **Droits** : élément `lisible` seulement indexé ; recherche filtrée par `lisible = 1` et par la
  source du compte K-GED (administrateur excepté). « Ouvrir » pointe vers le drive d'origine.
- **Espace disque** : quota de rapatriement (10 Go par défaut) + marge de 20 % de disque libre ;
  refus nommé avant toute copie. Cache plafonné à 2 Go avec éviction LRU (microsecondes), occupation
  affichée.
- **Secrets** : jetons OAuth chiffrés AES-256-GCM, clé hors dépôt (`GED_SECRETS_CLE` ou
  `var/secrets/sources.key` 0600), jamais dans un journal. `ErreurSource` masque URL/Bearer/token.
- **Cadre v5** : l'écran utilise `layout.twig`, le rail commun et `fluent-ged.css`, aucun style en
  ligne ; mesure R1–R13 à 0 écart (`verifier-ecrans.mjs`).

## Modifications minimales hors secteur (signalées)

- `src/Kernel.php` : `SourcesDistantes` ajouté à la liste des modules (une ligne).
- `src/Ui/Rail.php` : entrée Administration « Sources distantes » (`sources:consulter`).
- `src/Securite/DroitsRoutes.php` : déclarations de routes + correspondance paramétrée.
- `src/Securite/Schema.php` et `migrations/M261203000200SecuriteEtatInitial.php` : permission
  `sources:consulter` dans la matrice et son libellé.
- `src/Socle/EcranTaches.php` + `templates/ecrans/taches.twig` : section lecture des tâches
  `sources_taches` (aucune écriture).
- `templates/ecrans/application.twig` : deux liens vers l'écran (Connecteurs et Administration).
- `tools/tache.php` : action `sources-distantes` (tranche courte planifiée).
- `tools/ui/maquettes.json` : `SourcesDistantes` → `/sources-distantes`.

## Demandes

- **Vue d'ensemble** : confirmer la ligne `SourcesDistantes` dans `Kernel.php` (contrat des modules).
- **Socle** : la section « Tâches » lit `sources_taches` en lecture seule ; si le socle préfère un
  registre unique des tâches, la table peut être remplacée sans changer l'écran.
- **Recherche & aperçu** : la recherche distante a son propre index `sources_textes` (MyISAM FULLTEXT) ;
  une fusion dans `/recherche` demanderait un contrat commun de résultats (hors lot).
- **Droits & sécurité** : `sources:consulter` doit être synchronisée dans rbac par
  `tools/mettre-a-niveau.php` (la migration met à jour les tables historiques ; `MigrationDroits`
  ajoute la permission aux rôles).

## Journal

Voir `docs/rapports/lots/v5-sources-distantes.md` (oracles, preuves, chiffres du banc, porte qualité).

## Journal (suite)

- **07.12.2026 — lot v5-phpunit-memoire.** La suite complète tombait à `AdaptateurKDrive.php:180`
  (`mime_content_type`) : ce n'était pas une fuite de l'adaptateur mais la base libmagic (6 Mo)
  demandée sur une arène PHP saturée par ~1 800 tests. L'envoi déduit désormais le type MIME de
  l'extension (`TYPES_MIME`, aucune lecture de fichier) et décode la réponse d'envoi une seule fois ;
  oracle `tests/php/SourcesDistantes/EnvoiKDriveMemoireTest.php` (pic < 4 Mo pour un fichier de 16 Mo).
  La libération de l'arène entre deux tests appartient à l'amorce de tests (`tests/bootstrap.php`).
  Rapport : `docs/rapports/v5-phpunit-memoire.md`.

### Suite du journal — 07.12.2026 (relecture du diff)
- Le corps multipart kDrive utilisait des octets **CR CR LF** (un CR de trop dans les littéraux du
  fichier) : remis en **CRLF exact** (`"\r\n"`), type MIME déduit du **nom publié** et non du
  temporaire local (qui peut n'avoir aucune extension).
- Oracle renforcé : `EnvoiKDriveMemoireTest::testLeCorpsMultipartGardeSesCrLfEtLeTypeMimeDeLExtension`
  capture le corps pendant l'envoi et vérifie frontière, en-têtes, `\r\n\r\n`, contenu et fin
  `\r\n--frontière--\r\n`, sans `\r\r`.

### Suite du journal — 07.12.2026 (tentative 2, après refus de la porte)
- Les littéraux multipart contenaient de vrais octets CR/LF dans le source : le corps n'était en
  CRLF que parce que le fichier avait des fins de ligne Windows. Un rebase ou un
  `git add --renormalize` les ramenait à LF et cassait le protocole d'envoi (oracle rouge sur un
  arbre normalisé). Les séparateurs sont désormais des **échappements explicites** `"\r\n"` / `"\r"` /
  `"\n"`, sur une seule ligne : le comportement ne dépend plus des fins de ligne du fichier.
- Preuve : oracle vert avec le source en CRLF **et** normalisé en LF ; suite complète
  2 071 tests / 0 échec / pic 104 Mo, limite par défaut. Détail : `docs/rapports/v5-phpunit-memoire.md` §7.
