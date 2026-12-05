# Lot v5-admin — pages d'administration et réglages

Branche `ged/v5-admin` · M2 · 05.12.2026 · trigramme OPO

Reprise **passe 2** : les quatre premiers écrans étaient déjà commités (`metadonnees`, `personnes`,
`journaux`, `archives`). Cette passe a terminé les trois écrans restants (`corbeille`, `application`,
`reglages`), traité les constats du pilote sur `Instantanes`, et remis la porte qualité au vert.

## Écrans du lot

| Écran | Commit | État |
|---|---|---|
| Métadonnées | `b1781f9` (+ `405b92d`) | livré, vérifié 0 écart |
| Personnes et groupes | `9ef9013` (+ `a8751bc`) | livré, vérifié 0 écart |
| Journaux | `d24b513` (+ `a8751bc`, `405b92d`) | livré, vérifié 0 écart |
| Archives | `3993b15` | livré, vérifié 0 écart |
| Corbeille | `13fd93a` | livré, vérifié 0 écart |
| Application | `e5d230c` | livré, vérifié 0 écart |
| Mes réglages | `62624c0` | livré, vérifié 0 écart |

### Métadonnées (`b1781f9`)
Quatre onglets à compteurs (Types de document, Listes de valeurs, Étiquettes, Règles de rangement),
liste des types à gauche avec filtre et « + Type », détail à droite (Rangement, Indices de
reconnaissance, Workflow au classement), tableau des champs avec menu « … ». Plus de formulaire
d'ajout permanent ni de nomenclature en bas de page. **0 écart** R1-R13.

### Personnes et groupes (`9ef9013`, `a8751bc`)
Onglets Personnes / Groupes / Rôles / Matrice des permissions avec compteurs, barre de commandes
(Inviter, Modifier, Réinitialiser, Désactiver), table à colonnes et volet de détail (groupes, rôle,
sécurité, accès effectifs). Les titres d'onglet navigateur sont désormais distincts (Personnes,
Groupes, Rôles, Matrice des permissions) ; la navigation secondaire pointe sur la matrice et non
plus sur l'ancien écran Permissions. **0 écart** à 1280 et 1440.

### Journaux (`d24b513`, `a8751bc`, `405b92d`)
Onglets Activité / Connexions / Administration / Système et tâches, filtres compacts, table dense,
volet de détail avec valeurs avant / après et empreinte chaînée, export CSV, vérification
d'intégrité. À 1280 px, les colonnes fixes se resserrent (volet 280 px) : « document:1 » et les
libellés d'action ne sont plus coupés, et l'action porte son `title`. **0 écart** à 1280 et 1440.

### Archives (`3993b15`)
Recherche par N° d'archive EN TÊTE, onglets Documents archivés / Échéances de conservation /
Paquets exportés, liste avec fin de conservation et volet PDF/A, empreinte, règle, gel juridique,
certificat d'intégrité. **0 écart** R1-R13.

### Corbeille (`13fd93a`) — comportement produit décidé
- Sous-titre légal de la maquette : « Rien n'est effacé automatiquement… ».
- Barre de commandes sobre : `↻ Restaurer` (lien) et `Purger… (administrateur)` (lien), compteur
  « N sélectionnés sur M · taille » à droite ; plus de bouton primaire ni de retour Bibliothèque.
- Table : case, icône, **Nom**, **Emplacement d'origine**, **Supprimé le**, **Par**, **État**
  (`restaurable` / `conservation légale` en ocre), menu « … » par ligne. Le volet de détails ne
  s'ouvre qu'à la sélection (donc absent de la capture au repos, comme la maquette).
- **Aucune purge automatique** : aucun texte « supprimé après 30 jours », aucune tâche de purge
  n'existait dans le code. La purge est un **geste explicite d'administrateur** (`POST
  /corbeille/{id}/purger`) avec confirmation nommant le document.
- **Refus nommé** sur une pièce sous conservation légale : gel juridique du `.meta.json` ou
  scellement actif. Le service revérifie, même si l'écran offrait la commande par erreur.
- La suppression explicite efface fichier + `.meta.json` + `.versions/` + `.scellement/`, puis la
  ligne d'index ; toute impossibilité d'effacement est **nommée** (pas d'échec silencieux) et le
  geste est journalisé (`document_purge`).
- Oracle : `tests/php/Ui/CorbeilleTest.php` (état des deux pièces, refus de purge sous gel,
  purge d'une pièce restaurable, versions parties). L'ancien testid `corbeille-suppression-desactivee`
  est conservé (bouton désactivé hors écran) et `corbeille-regle` dit toujours « ne supprime jamais
  automatiquement ».

### Application (`e5d230c`)
- Navigation secondaire **verticale** de 8 entrées (État et version, Général, Stockage et
  sauvegardes, Reconnaissance (OCR, classement), E-mail entrant et sortant, Sécurité et connexion,
  Partages externes, Intégrations et API), titre « Application » dans le rail.
- « État et version » : 6 cartes de statut réelles (Version, Base de données, Stockage, Dernière
  sauvegarde, Index de recherche, File de traitement), bloc « Mise à jour » et **tableau des tâches
  planifiées** (5 lignes, dernier passage réel, pastille OK/Attention, bouton **Lancer** qui appelle
  la route existante du secteur).
- **Le build `rcN_AAMMJJ_HHMM` vit ici** (`application-build`), plus dans l'en-tête commun.
- Tous les réglages et data-testid antérieurs sont conservés (identité, émetteurs, emplacements,
  stockage/reconstruction/PDF-A, IA, ingestion, connecteurs, comptes/groupes/rôles/permissions).
- **0 écart** à 1280 et 1440 ; test de composition adapté (8 sections au lieu de 7) et enrichi
  (6 cartes, 5 tâches, « Lancer » actionnable).

### Mes réglages (`62624c0`)
- Titre « Mes réglages », phrase « Ces choix ne concernent que vous. », sections en grille
  240 px + champs (libellé au-dessus, aide grise).
- **Profil** (nom affiché, e-mail de connexion en lecture seule, avatar initiales), **Affichage**
  (vue des dossiers, densité, thème, page d'accueil, langue, documents par page, colonnes),
  **Notifications**, **Sécurité et sessions** (mot de passe via Mon profil, session courante,
  déconnexion), **Absence et délégation** (délégué issu des comptes réels, dates JJ.MM.AAAA via le
  composant `champ-date`), **Mes permissions**, **Vues enregistrées**.
- Préférences bornées (`nom_affiche`, `densite`, `page_accueil`, `absence_*`), validation nommée,
  écriture par POST seulement. **0 écart** à 1280 et 1440 ; parcours profil + absence + session vert.

## Constats du pilote — Instantanés (corrigés par `38b20eb`, vérifiés ici)

- **Heures cohérentes Europe/Zurich** : `Dates::afficherBase()` relit les DATETIME MariaDB en heure
  locale (le journal d'audit reste en ISO UTC) ; la capture montre `03:38` des deux côtés.
- **Champs de période** : composant `champ-date` (JJ.MM.AAAA), plus de texte d'aide anglais.
- **Colonnes Quoi / Qui** : `title=` sur la cellule et le lien ; le titre du volet de détail est
  ellipsé avec `title` et ne déborde plus.
- Vérificateur : **0 écart** sur `/instantanes`.

## Vérification visuelle

- `tools/ui/maquettes.json` contient les 7 écrans du lot (Chemins : `/metadonnees`,
  `/administration/comptes`, `/journaux`, `/archives`, `/corbeille`, `/application`, `/reglages`).
- Captures `var/ui/*.png` produites à 1440 et 1280, comparées aux `captures/<Ecran>.png` de
  `C:\maquettes-kged` : structure, libellés et états conformes (le menu de gauche de référence est
  le composant commun `Rail` du cadre, comme demandé).
- `verifier-ecrans.mjs` : **0 écart** sur les 7 écrans, à **1280** et **1440**.

## Tests lancés

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur**, baseline vide |
| `php vendor/bin/phpunit tests/php/Ui/CorbeilleTest.php tests/php/Ui/JournauxTest.php tests/php/Ui/ApplicationReconstructionEcartTest.php tests/php/Ui/ValidationVuesReglagesEcranTest.php tests/php/Classement/ClassementFiableTest.php tests/php/Securite/SecuriteTest.php` | **31 tests, 408 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Instantanes` | 172 tests, 859 assertions ; 2 échecs `DepotPartoutTest` (voir écarts connus) |
| `npx playwright test corbeille application-composition reglages journaux archivage --project=parcours` | **15 passed** |
| `verifier-ecrans.mjs` 7 écrans × 1280/1440 | **0 écart** |

## Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, `phpstan-baseline.neon` vide, **0 erreur**. Corrections
  apportées : `Application` (offset toujours défini), `Journaux` (méthode privée inutilisée retirée,
  type de `$requete` documenté), `Classement\Regles` (`array_values` inutile).
- **php-reviewer** : `declare(strict_types=1)` partout, fonctions courtes, SQL statique dans
  `Reglages::comptes()` (aucune concaténation d'entrée). Vue de détail construite en JSON et rendue
  par le module partagé, pas de HTML dans le PHP.
- **security-reviewer** : la purge est réservée à `application:administrer`, refuse un chemin hors
  fonds (`..`), revérifie le gel juridique et le scellement, journalise le geste. La route est
  déclarée dans `DroitsRoutes` et couverte par `SecuriteTest`. Aucune donnée réelle, aucun nom de
  client.
- **silent-failure-hunter** : plus aucun `@unlink` silencieux dans la purge ; un fichier ou dossier
  non effaçable lève une erreur nommée avant la suppression de la ligne d'index. Les lectures de
  base/registre continuent de nommer l'indisponibilité, jamais un 500.
- **TDD** : oracle `CorbeilleTest` écrit rouge (purge inexistante) puis vert ; tests e2e ajoutés pour
  Application (cartes/tâches) et Réglages (profil/absence/session). Aucun test affaibli : les
  assertions de balisage ancien ont été remplacées par des assertions de **comportement** (contexte
  dans le volet, icônes des entrées réelles du rail, titres d'onglet distincts).

## Écarts connus (hors lot)

- `DepotPartoutTest` : 2 échecs + 2 avertissements dus à `rename()` refusé entre deux fichiers
  temporaires Windows (`UploadedFile.php:158`, accès refusé). Environnemental, sans rapport avec le
  diff (aucun fichier de dépôt global modifié par ce lot).
- `DeplacementDroitsTest::testLaRetoucheDePagesRefuseUneArriveeSansDroit` : `ValueError` sur un
  programme vide (outil PDF absent du poste), même famille que les échecs PDF/A connus.
- Les échecs PDF/A connus (`CopieArchivage`, `PilotePdfA`, `RelancePdfA`, `TachePdfA`, `PdfaEcran`)
  restent tolérés comme prévu.

ETAT: fini
