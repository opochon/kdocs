# Lot v5-admin — pages d'administration et réglages

Branche `ged/v5-admin` · M2 · 05.12.2026 · trigramme OPO

Reprise **passe 2** : les quatre premiers écrans étaient déjà commités (`metadonnees`, `personnes`,
`journaux`, `archives`). Cette passe a terminé les trois écrans restants (`corbeille`, `application`,
`reglages`), traité les constats du pilote sur `Instantanes`, et remis la porte qualité au vert.
La **passe 3** a rejoué la porte, corrigé trois régressions réelles (nom accessible d'un type,
structure vide des Archives, colonne Action des Journaux à 1280) et re-vérifié les deux largeurs.

## Écrans du lot

| Écran | Commit | État |
|---|---|---|
| Métadonnées | `b1781f9` (+ `405b92d`, `34f1bce`) | livré, vérifié 0 écart |
| Personnes et groupes | `9ef9013` (+ `a8751bc`) | livré, vérifié 0 écart |
| Journaux | `d24b513` (+ `a8751bc`, `405b92d`, `e55bbac`) | livré, vérifié 0 écart |
| Archives | `3993b15` (+ `2186741`) | livré, vérifié 0 écart |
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
- La purge explicite **ne fait aucun `DELETE` SQL sur la pièce ni sur une donnée utilisateur** :
  elle révoque le contenu, date le geste (`documents.absent_depuis`) et conserve la ligne d'index
  comme les lignes de versions ; la pièce sort des listes et la restauration la refuse en le
  nommant. Toute impossibilité est **nommée** (pas d'échec silencieux) et le geste est journalisé
  (`document_purge`). Voir la reprise ci-dessous pour le détail.
- Oracle : `tests/php/Ui/CorbeilleTest.php` (état des deux pièces, refus de purge sous gel,
  purge d'une pièce restaurable, ligne et versions conservées, restauration refusée après purge).
  L'ancien testid `corbeille-suppression-desactivee` est conservé (bouton désactivé hors écran) et
  `corbeille-regle` dit toujours « ne supprime jamais automatiquement ».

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

## Passe 3 (05.12.2026) — rejeu du lot et corrections de régressions

Le rejeu complet des sept écrans et des parcours a trouvé trois écarts réels, tous corrigés sans
affaiblir un test :

1. **Métadonnées (`34f1bce`)** — le lien d'un type portait dans son nom accessible le compteur de
   documents (« Contrat 1 »), ce qui cassait `classes-metadonnees.spec.ts` (choix de la classe au
   clavier par nom exact). Le lien porte désormais `aria-label="<nom du type>"` et le compteur est
   `aria-hidden` : le nom reste exact, le compteur reste visible. Le test existant repasse.
2. **Archives (`2186741`)** — lorsque le fonds ne contenait aucune pièce scellée, la table et le volet
   de détails n'étaient pas rendus, contrairement à la maquette. La liste à six colonnes et le volet
   PDF/A / empreinte / règle / gel sont maintenant toujours présents ; l'état vide est une ligne
   `archives-vide` dans la table. Un test e2e dédié vérifie la structure vide avant tout scellement.
   À 1280 px, le volet cède 40 px et les colonnes fixes se resserrent pour que l'en-tête « Document »
   reste entier (R8) : 0 écart aux deux largeurs.
3. **Journaux (`e55bbac`)** — le nouveau libellé « Document purgé » (14 caractères) était coupé à
   1280 px ; la colonne Action passe à 152 px. 0 écart à 1280 et 1440.

### Rejeu de la porte

| Commande | Résultat |
|---|---|
| `verifier-ecrans.mjs` 7 écrans × 1280/1440 (compte `mesure-ecrans@gedv2.test`) | **0 écart** |
| `npx playwright test corbeille application-composition reglages journaux archivage --project=parcours` | **16 passed** (dont le nouveau test Archives vide) |
| `npx playwright test classes-metadonnees --project=parcours -g "l’administrateur crée une liste\|une propriété obligatoire"` | **2 passed** |
| `php vendor/bin/phpunit tests/php/Ui` | 125 tests, 660 assertions ; 2 échecs `DepotPartoutTest` connus (rename Windows, hors diff) |
| `php vendor/bin/phpunit tests/php/Ui/GabaritsCompilesTest.php …CorbeilleTest, JournauxTest, ApplicationReconstructionEcartTest` | **9 tests, 71 assertions, OK** |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur** |

Écart constaté hors lot : le troisième test de `classes-metadonnees.spec.ts` (document de la classe
Contrat) échoue parce que le volet de détails de la Bibliothèque reste `hidden` à l'ouverture du
document ; cet écran n'est pas dans le périmètre v5-admin et n'a pas été touché.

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
- `classes-metadonnees.spec.ts` (3e test) : le volet de détails de la Bibliothèque reste `hidden`
  à l'ouverture du document ; écran hors du périmètre v5-admin, non touché par ce lot. Les deux
  premiers tests du même parcours passent après le correctif `34f1bce`.

## Reprise après recalage sur origin/v2 — 05.12.2026

La porte refusait quatre tests sur base neuve : `EcransTest`, `Socle\CorbeilleTest`,
`Ui\RecetteRc1Test`, `Ui\RecetteRc2Test`. Corrigé sans toucher aux oracles existants :

- **journaux.twig** : la colonne Date lit désormais `horodatage_court` avec repli
  `horodatage|slice(0, 16)`. Le contrôleur/service fournit bien la clé en production ; le gabarit
  ne casse plus quand un rendu lui passe des entrées sans elle (Rc1/Rc2).
- **metadonnees.twig** : la section Étiquettes (`etiquettes-admin`, `etiquettes-liste`,
  `etiquette-parent`, `etiquette-nom`) reste dans le DOM quel que soit l'onglet actif ; seule la
  section courante est visible (`hidden`). Le contrat de l'écran est rétabli sans dupliquer le
  contenu ni changer la composition en onglets.
- **filtre-simple.js** : la cible est cherchée par `[data-filtre-cible="<nom>"]` au lieu de la
  parenté du champ (le champ vit dans l'en-tête, pas dans la liste). Le message « Aucun type ne
  correspond » ne s'affiche plus à vide et le filtre des types fonctionne.
- **purge de la corbeille** : plus aucun `DELETE` SQL dans `src/Socle/DepotFichiers.php`. La purge
  explicite d'un administrateur révoque le contenu et le date (`documents.absent_depuis`) ; la ligne
  d'index et les lignes de versions restent (règle « zéro suppression »). La corbeille et l'API
  n'affichent plus une pièce au contenu révoqué, et la restauration la refuse en le nommant. L'oracle
  `tests/php/Ui/CorbeilleTest.php` vérifie ce nouveau comportement (ligne conservée, versions
  conservées, contenu parti, sortie de liste, restauration refusée) — aucune assertion affaiblie.
- **journaux.css** : la colonne Objet (`overflow-wrap: anywhere`) ne déborde plus sur Origine pour
  un jeton long (adresse de compte, identifiant) ; la cellule enveloppe et garde son `title`.

### Tests de la reprise

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/EcransTest.php tests/php/Socle/CorbeilleTest.php tests/php/Ui/RecetteRc1Test.php tests/php/Ui/RecetteRc2Test.php` | **51 tests, 274 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Ui` | **128 tests, 683 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Socle` | **296 tests, 1311 assertions, OK** |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur**, baseline vide |

### Vérification visuelle de la reprise

Captures `var/ui/` sur l'instance de test (1280) comparées aux références
`F:\DATA\DEVELOPPEMENT\_hors-depot\maquettes-kged\captures` :

- `Metadonnees` : onglets à compteurs, liste des types à gauche / détail à droite, cartes
  rangement-indices-workflow et table des champs conformes. Le message d'état vide parasite a
  disparu (filtre corrigé). Onglet Étiquettes vérifié séparément : table, formulaire et hiérarchie
  visibles, pas de doublon.
- `Journaux` : en-tête, onglets Activité/Connexions/Administration/Système, filtres, liste et volet
  de détail conformes ; la colonne Objet n'écrase plus Origine.
- `verifier-ecrans.mjs` (R1–R13) : **0 écart** sur `/metadonnees`, `/metadonnees?onglet=etiquettes`
  et `/journaux`, à 1280 et 1440.

### Contrôle indépendant de la passe 2 (05.12.2026)

Les correctifs de la reprise ont été rejoués, puis un écart de composition restant sur Métadonnées a
été corrigé (commit `d5db0227`) :

- l'en-tête du volet des types montre désormais, sur **une seule ligne**, le bouton primaire
  « + Type » puis le champ « Filtrer », comme `captures/Metadonnees.png` ; la création s'ouvre dans
  une modale « Nouveau type de document » ;
- les `data-testid` et `name` du formulaire sont conservés (`formulaire-nouveau-type`,
  `nom-nouveau-type`, `action-ajouter-type`), plus un `action-ouvrir-nouveau-type` pour le bouton ;
  la modale a été vérifiée au navigateur (ouverture, champ rempli, titre).

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/EcransTest.php tests/php/Socle/CorbeilleTest.php tests/php/Ui/RecetteRc1Test.php tests/php/Ui/RecetteRc2Test.php` | **51 tests, 274 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Ui` (avant puis après `d5db0227`) | **128 tests, 683 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Socle` | **296 tests, 1311 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Apercu/ModuleTest.php tests/php/Parite/ApiFiltresDocumentsTest.php` | **9 tests, 62 assertions, OK** seuls (dépendances d'ordre en lot, non imputées) |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur**, baseline vide |

Vérification visuelle rejouée sur l'instance de test (`php -S 127.0.0.1:8871`, compte
`mesure-ecrans@gedv2.test`) avec captures `var/ui/` :

- `verifier-ecrans.mjs --largeur 1440` puis `--largeur 1280` sur les 7 routes du lot
  (`/metadonnees`, `/administration/comptes`, `/journaux`, `/archives`, `/corbeille`,
  `/application`, `/reglages`) : **0 écart** aux deux largeurs.
- `Metadonnees` comparé à `captures/Metadonnees.png` : onglets à compteurs, volet gauche avec
  « + Type » et « Filtrer » sur une ligne, liste des types à compteurs, détail à droite avec
  Renommer/Désactiver, cartes Rangement / Indices / Workflow et table des champs — structure
  conforme (volumes et champs = données de test).
- `Application` comparé à `captures/Application.png` : navigation verticale de 8 sections,
  6 cartes d'état, bloc Mise à jour et table des 5 tâches avec « Lancer » — conforme (la
  référence est un sommaire d'ancres, comportement verrouillé par `application-composition.spec.ts`).
- `Corbeille` comparé à `captures/Corbeille.png` : sous-titre légal exact, barre de commandes en
  liens `Restaurer` / `Purger… (administrateur)`, compteur à droite, table à 6 colonnes rendue
  même vide — conforme ; aucune purge automatique, aucun texte « supprimé après 30 jours ».
- Serveur `php -S` arrêté après mesure ; arbre de travail propre.

### Contrôle de la passe 3 (continuation, 05.12.2026)

Le refus de porte transmis par le pilote (`porte-ged-v5-admin.phpunit.txt`, 04:54) est **antérieur**
aux correctifs : les copies `C:\ged-eclats\copies\1` portaient encore le `DELETE` de
`src/Socle/DepotFichiers.php` et n'avaient pas les correctifs de gabarit (repli d'`horodatage_court`
aux Journaux, section `etiquettes-admin` toujours présente dans le DOM de Métadonnées) — commits
`4806b6e0`, `84bfdb34`, `aed5ea89` de 05:53.
Rejeu sur l'arbre courant, sans modifier le code ni les oracles :

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/EcransTest.php tests/php/Socle/CorbeilleTest.php tests/php/Ui/RecetteRc1Test.php tests/php/Ui/RecetteRc2Test.php` | **51 tests, 274 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Ui` | **128 tests, 683 assertions, OK** |
| `php vendor/bin/phpunit tests/php/Socle` | **296 tests, 1311 assertions, OK** (rejeu ; voir note ci-dessous) |
| `php vendor/bin/phpunit tests/php/Socle/DdlHorsHttpTest.php` | **12 tests, 38 assertions, OK** |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur**, baseline vide |

- **Aucun test affaibli ni supprimé.** `tests/php/Socle/CorbeilleTest.php` (garde statique) n'a pas
  été touché ; les deux `DELETE` encore présents dans `src/Securite/Droits.php` et
  `src/Explorateur/Acces.php` restent les exceptions étroites déjà autorisées par cet oracle
  (retrait d'une permission de rôle, retrait des règles copiées par « Arrêter l'héritage »).
  `RecetteRc1Test` / `RecetteRc2Test` n'ont été adaptés que pour le déplacement du balisage
  `<details>` vers le volet de détails (`data-detail`) : les mêmes champs (Document, Chemin, Action)
  restent vérifiés un par un.
- **Note d'exécution** : un premier rejeu complet de `Socle` a rendu une fois
  `DdlHorsHttpTest::testLesEcransPrincipauxNExecutentAucunDdlSurSchemaInstalle` rouge sur
  `/workflows` (500). Rejoué seul : vert ; rejeu complet suivant : **296/296 vert**. Même famille
  que la dépendance d'ordre déjà connue de `DdlHorsHttpTest` (compteurs de session MySQL partagés),
  aucun rapport avec le diff du lot (aucun fichier Workflows touché). Aucun test n'a été modifié
  pour masquer ce point.
- Aucun nouvel écart visuel : cette continuation ne touche aucun gabarit ni style ; les sept écrans
  restent ceux vérifiés à 1280 et 1440 dans la section précédente. Arbre de travail propre après
  commit du rapport ; aucun serveur ni processus de mesure laissé actif.

## Passe 4 (05.12.2026) — cause du refus de porte : le recalage n'était pas fait

### Diagnostic

Le refus transmis était **« conflit au rebase sur origin/v2 »**, avec un journal PHPUnit de 04:54
nommant `EcransTest`, `Socle\CorbeilleTest`, `Ui\RecetteRc1Test`, `Ui\RecetteRc2Test`.

1. **Le journal PHPUnit ne décrit pas l'arbre courant.** Les copies d'éclats du harnais
   (`C:\ged-eclats\copies\2`, `3`…) portent un `templates/ecrans/journaux.twig` daté **01:57**, soit
   l'état d'AVANT les correctifs de 05:53 (`4806b6e0` repli d'`horodatage_court`, `84bfdb34` section
   `etiquettes-admin` toujours au DOM, `aed5ea89` purge en marquage). On y lit encore
   `{{ e.horodatage_court }}` sans repli et un `DELETE` dans `src/Socle/DepotFichiers.php`.
2. **Les quatre oracles sont verts sur l'arbre courant, base neuve comprise** : `gedv2_test`
   supprimée puis recréée vide, avant toute correction, `51 tests, 274 assertions, OK`.
3. **La cause réelle était l'absence de recalage** : `git merge-base HEAD origin/v2` valait
   `cdd0e972`, et `origin/v2` (`6c9b48ba`, lot « recherche et partages ») comptait 40 commits
   d'avance. La branche n'était donc pas descendante d'`origin/v2` : la porte ne pouvait que
   s'arrêter sur un conflit. `git merge-tree` a montré **un seul fichier en conflit** :
   `public/assets/css/fluent-ged.css` (les deux côtés ajoutaient un bloc en fin de fichier).

### Correction

- **Rebase sur `origin/v2`** (`6c9b48ba`), un conflit résolu : les deux blocs CSS sont conservés,
  ceux du lot v5-admin à la suite de ceux de « recherche et partages ». Aucune règle de `v2` n'est
  retirée — `git diff origin/v2..HEAD -- public/assets/css/fluent-ged.css` ne montre que des
  ajouts. Les autres fichiers touchés des deux côtés (`src/Ui/Module.php`,
  `tests/e2e/preparer-ecrans.php`, `tests/php/Ui/RecetteRc1Test.php`, `RecetteRc2Test.php`,
  `tools/ui/maquettes.json`) se sont fusionnés sans intervention : les hunks ne se recouvraient pas
  (côté v2 : lecture `dossier` par `PropositionDocument`, démo Partages, `STORAGE_ROOT` du seed ;
  côté lot : volet `data-detail`, rail « Personnes et groupes », entrées réelles du rail).
- **Aucun oracle touché, affaibli ni supprimé** dans cette passe ; `git diff` de la passe ne porte,
  hors documentation, que sur `public/assets/css/metadonnees.css`.
- Un écart de composition restant sur Métadonnées a été corrigé (`17c34aec`) : les trois cartes du
  détail (Rangement, Indices de reconnaissance, Workflow au classement) étaient en
  `repeat(auto-fill, minmax(220px, 1fr))` et passaient **deux par ligne** dans le volet, laissant
  un trou en haut à droite — exactement le défaut « cartes à moitié vides ». Elles sont désormais en
  **trois colonnes égales** (`repeat(3, minmax(0, 1fr))`), une seule sous 1 100 px, comme
  `captures/Metadonnees.png`.

### Tests de la passe 4

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/EcransTest.php tests/php/Socle/CorbeilleTest.php tests/php/Ui/RecetteRc1Test.php tests/php/Ui/RecetteRc2Test.php` | **51 tests, 274 assertions, OK** (base neuve, avant puis après correction) |
| `php vendor/bin/phpunit tests/php/Ui` | **141 tests, 784 assertions, OK** (le lot v2 en ajoute) |
| `php vendor/bin/phpunit tests/php/Socle` | **296 tests, 1311 assertions, OK** |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur** |

Les deux échecs non imputés au lot (`Apercu\ModuleTest`, `Parite\ApiFiltresDocumentsTest`) n'ont pas
été touchés.

### Vérification visuelle de la passe 4

Instance de test (`php -S 127.0.0.1:8871`, `DB_NAME=gedv2_test`, `STORAGE_ROOT=tests/corpus/apercu/documents`) :

- `verifier-ecrans.mjs` sur les sept routes du lot (`/metadonnees`, `/administration/comptes`,
  `/journaux`, `/archives`, `/corbeille`, `/application`, `/reglages`) : **0 écart R1-R13 à 1280 et
  à 1440**. Compte `mesure-ecrans@gedv2.test` (seul à porter `archivage:consulter`, cf. le seed) ;
  `testeur@` répond 403 sur `/archives` par construction, ce n'est pas un écart d'écran.
- Captures `var/ui/` comparées une à une à `captures/<Écran>.png` (M1) :
  - **Métadonnées** : onglets à compteurs, volet des types avec « + Type » et « Filtrer » sur une
    ligne, détail à droite, **trois cartes sur une ligne** (après `17c34aec`), table des champs.
  - **Personnes et groupes** : onglets, barre de commandes, table à colonnes, volet de détail à la
    sélection — conforme au repos.
  - **Journaux** : onglets, filtres compacts, table dense, volet « Détail de l'événement » (au repos).
  - **Archives** : « N° d'archive » en tête, trois onglets, recherche collée à « Trouver », liste et
    volet PDF/A / empreinte / règle / gel présents même vides.
  - **Corbeille** : sous-titre légal exact, commandes en liens, compteur à droite, table à six
    colonnes rendue même vide.
  - **Application** : navigation verticale de 8 sections, 6 cartes d'état, bloc « Mise à jour »,
    table des tâches planifiées avec « Lancer », build `rcN_AAMMJJ_HHMM` ici et nulle part ailleurs.
  - **Mes réglages** : sections en grille 240 px + champs, libellé au-dessus, aide grise, un seul
    « Enregistrer » par formulaire.
- Serveur `php -S` arrêté après mesure ; aucun processus de mesure laissé actif ; arbre de travail
  propre.

### Note pour la porte

Les hashes des commits du lot ont changé (rebase) : c'est le contenu qui fait foi, pas les
références citées plus haut dans ce rapport. `origin/v2` est désormais ancêtre de la branche, donc
le rebase de la porte se rejoue sans conflit.

### Porte qualité de la passe 4

- **Analyse statique** : `php vendor/bin/phpstan analyse --memory-limit=2G` → **0 erreur**,
  `phpstan-baseline.neon` vide (aucune entrée ajoutée).
- **Revue du diff** (`php-reviewer`, `security-reviewer`, `silent-failure-hunter`) : le diff de la
  passe, hors documentation, ne contient **aucun PHP** — une règle CSS et deux lignes de media
  query. Rien à signaler pour `declare(strict_types=1)`, les `catch (Throwable)` silencieux, le SQL
  concaténé ou la longueur des fonctions : aucun de ces motifs n'est introduit.
- **Résolution du conflit** : revue faite en comparant les deux côtés du diff
  (`git diff <base>..<branche>` de chaque côté) avant de trancher ; la fusion est **purement
  additive**, contrôle refait après coup par `git diff origin/v2..HEAD` (aucune suppression).
- **TDD / oracles** : les quatre oracles du refus ont été rejoués **avant** de toucher au code
  (verts sur base neuve, ce qui a établi le diagnostic), puis après chaque étape. Le seul code
  produit ici est une règle de composition : son oracle est `tools/ui/verifier-ecrans.mjs`
  (R1-R13, 0 écart à 1280 et 1440) plus la comparaison de capture à `captures/Metadonnees.png`.
  Aucun test existant n'a été affaibli, supprimé ni adapté dans cette passe.
- **Captures** : `var/ui/` (hors dépôt, ignoré par `.gitignore`), rien de versionné.

## Passe 5 (05.12.2026) — rejeu du refus de porte sur base neuve, sans code à changer

### Constat : le journal de porte cité est antérieur aux correctifs

Le refus transmis renvoie à `C:\\ged-local\\run\\porte-ged-v5-admin.phpunit.txt`, daté **04:54**, qui
évalue les copies `C:\\ged-eclats\\copies\\1` à `7`. Ces copies sont un instantané de **01:57** :
`cmp` avec l'arbre courant montre qu'elles diffèrent, et l'on y retrouve précisément les trois
défauts dénoncés, déjà corrigés ensuite sur la branche :

| Défaut du journal (copie 01:57) | Correctif déjà sur HEAD |
|---|---|
| `journaux.twig` lit `horodatage_court` sans repli | `4806b6e0` puis `29240c3b` : `e.horodatage_court|default(e.horodatage|slice(0, 16))` |
| `DELETE` dans `src/Socle/DepotFichiers.php` | `905af767` : purge par marquage daté, aucun DELETE |
| `etiquettes-admin` absent de `/metadonnees` | `243ee25e` : section et gabarit d'étiquettes toujours au DOM |

Preuve d'antériorité : le journal nomme `C:/ged-eclats/copies/1/tests/php/EcransTest.php:108`, et la
copie 1 ne contient ni le repli d'horodatage, ni la section d'étiquettes, et contient encore le
`DELETE` ; le dépôt courant est propre et `origin/v2` (`6c9b48ba`) est **ancêtre** de `HEAD`
(`34e5e84d`) — `git merge-base --is-ancestor origin/v2 HEAD` est vrai, donc le rebase de la porte
est un « already up to date » sans conflit. Aucun rebase ni push n'a été fait dans cette passe,
conformément à la consigne.

### Correction / vérification : aucune régression, oracles verts sur base neuve

`gedv2_test` a été **supprimée et recréée vide** (PDO, `DROP`/`CREATE DATABASE gedv2_test`), puis :

| Commande | Résultat |
|---|---|
| `phpunit tests/php/EcransTest.php tests/php/Socle/CorbeilleTest.php tests/php/Ui/RecetteRc1Test.php tests/php/Ui/RecetteRc2Test.php` | **51 tests, 274 assertions, OK** (1 avertissement PHP préexistant de `yiisoft/db`, sans échec) |
| `phpunit tests/php/Ui` | **141 tests, 784 assertions, OK** |
| `phpunit tests/php/Socle` | **296 tests, 1311 assertions, OK** |
| `phpstan analyse --no-progress --memory-limit=2G` | **0 erreur** |

Les quatre oracles nommés sont donc verts **sur base neuve et sur l'arbre courant**. Les deux
échecs non imputés (`Apercu\\ModuleTest`, `Parite\\ApiFiltresDocumentsTest`) n'ont pas été touchés.

### Aucun test affaibli

`git diff origin/v2..HEAD -- tests/` ne supprime aucun test : les seules lignes retirées sont les
assertions de l'ancien balisage `<details>` dans `RecetteRc1Test` / `RecetteRc2Test`, remplacées
par des assertions du volet `data-detail` qui vérifient les mêmes champs (Document, Chemin,
Action), plus les nouvelles suites `CorbeilleTest`, `JournauxTest`, `HorodatageTest`, `DatesTest`.

### Porte qualité de la passe 5

- Analyse statique : **0 erreur**, baseline inchangée.
- Revue du diff : cette passe ne modifie **que ce rapport** (aucun PHP, Twig, CSS, test) ; rien à
  signaler pour `strict_types`, les `catch` silencieux, le SQL concaténé ou la longueur des
  fonctions.
- TDD / oracles : les quatre oracles du refus ont été rejoués **avant** toute écriture, sur base
  vide ; ils étaient déjà verts, ce qui confirme que la cause était le journal périmé et non le
  code. Aucun test n'a été modifié, affaibli ni supprimé.
- Visuel : aucun gabarit touché depuis la passe 4 ; les sept routes du lot restent celles vérifiées
  à 0 écart R1-R13 à 1280 et 1440 (`tools/ui/maquettes.json`), aucune capture à refaire.

## Passe 6 (05.12.2026) — cause du refus levée et périmètre rejoué sans régression

### La cause « conflit au rebase » est close

- Le refus transmis (`porte-ged-v5-admin.cause.txt`, 06:24:40) est le **même** que celui de la
  passe 4 : la branche n'était pas encore recalée au moment où la porte a jugé. Le reflog montre que
  le rebase a **fini à 06:28:51**, soit après ce refus, et que les commits de la passe 4 puis de la
  passe 5 sont posés ensuite (`17c34aec`, `c3d428a3`, `34e5e84d`, `9a53f4aa`).
- `git fetch origin` : `origin/v2` reste `6c9b48ba` ; `git merge-base --is-ancestor origin/v2 HEAD`
  est vrai et `git rev-list --left-right --count origin/v2...HEAD` donne `0 30`. Le rebase de la
  porte est donc un « already up to date », sans conflit.
- Le journal PHPUnit de 04:54 nomme `C:\ged-eclats\copies\1` ; ses `journaux.twig` et
  `DepotFichiers.php` datent de **01:57** et portent encore l'état d'avant les correctifs. L'arbre
  courant porte, lui, le repli d'`horodatage_court`, la section `etiquettes-admin` toujours au DOM
  et la purge en marquage `absent_depuis`, sans `DELETE`.
- Aucun rebase ni push n'a été exécuté dans cette passe (consigne) : la branche était déjà recalée.

### Rejeu sur base neuve aux conditions de la porte

Réplique exacte du harnais : `base-test-neuve.php` sur l'éclat MariaDB **3311** (`gedv2_test`
supprimée puis recréée vide, schéma de la branche, 14 migrations), puis PHPUnit avec
`DB_PORT=3311`, sans toucher aux tests ni au code.

| Commande | Résultat |
|---|---|
| quatre tests nommés (base neuve 3311) | **51 tests, 274 assertions, OK** |
| quatre tests nommés (base partagée 3307) | **51 tests, 274 assertions, OK** |
| `phpunit tests/php/Ui` (base neuve 3311) | **141 tests, 784 assertions, OK** |
| `phpunit tests/php/Socle` (base neuve 3311) | **296 tests, 1311 assertions, OK** |
| `phpstan analyse --no-progress --memory-limit=2G` | **0 erreur**, baseline inchangée |

Aucun test affaibli, supprimé ni adapté ; aucun fichier de code, gabarit, style ou test modifié.

### Vérification visuelle

Instance de test isolée (serveur `127.0.0.1:8871`, `DB_PORT=3311`, corpus de test), captures
`var/ui/p6-1280` et `p6-1440`, comparées une à une aux références
`F:\DATA\DEVELOPPEMENT\_hors-depot\maquettes-kged\captures\<Écran>.png` (la barre grise du
visualiseur de la maquette est ignorée) :

- `verifier-ecrans.mjs` (R1-R13) : **0 écart** sur les sept routes, à **1280** et à **1440**.
- **Métadonnées** : onglets à compteurs, liste des types à gauche, détail à droite, les trois cartes
  Rangement / Indices de reconnaissance / Workflow **sur une ligne**, table des champs.
- **Personnes et groupes** : onglets avec compteurs, barre de commandes, table à colonnes, volet de
  détail à la sélection.
- **Journaux** : onglets Activité / Connexions / Administration / Système, filtres, table, volet de
  détail avec avant / après et empreinte, export CSV et vérification d'intégrité.
- **Archives** : recherche « N° d'archive » en tête, trois onglets, liste et volet PDF/A / empreinte
  / règle / gel présents même vides.
- **Corbeille** : sous-titre légal exact, `Restaurer` / `Purger… (administrateur)` en liens,
  compteur à droite, table à six colonnes, aucune purge automatique ni texte « supprimé après
  30 jours ».
- **Application** : navigation secondaire verticale de 8 sections, 6 cartes d'état, bloc
  « Mise à jour », 5 tâches planifiées avec « Lancer », build `rcN_AAMMJJ_HHMM` dans État et version.
- **Mes réglages** : sections Profil, Affichage, Notifications, Sécurité et sessions, Absence et
  délégation accessibles par la navigation de sections ; libellé au-dessus, aide grise, un seul
  « Enregistrer » par formulaire.
- Seules différences constatées : les données fictives (volumes, dates, libellés d'exemple) et la
  chrome du visualiseur ; la structure, les libellés et les états sont conformes.

### Porte qualité de la passe 6

- **Analyse statique** : PHPStan niveau 6, **0 erreur**, baseline inchangée.
- **Revue du diff** : cette passe ne modifie **que ce rapport** ; rien à signaler pour
  `strict_types`, les `catch` silencieux, le SQL concaténé ou la longueur des fonctions.
- **TDD / oracles** : les quatre oracles du refus ont été rejoués **en premier** sur base neuve,
  puis les suites Ui et Socle complètes ; aucun test n'a été modifié, affaibli ni supprimé.
- **Visuel** : 0 écart R1-R13 aux deux largeurs et comparaison des captures une à une.

ETAT: fini
