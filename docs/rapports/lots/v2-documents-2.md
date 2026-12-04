# Lot v2-documents-2 — Documents après la vague 2 (instance k-ged.localhost, v2 c1214f2)

Branche de travail : `C:\ged-wt\v2-documents-2`. Trigramme : OPO. Aucun push.

## Écrans du lot

- `/documents` (bibliothèque Documents, route historique `/explorateur`)
- `/documents/3` (fiche document)

## Défauts constatés et corrigés

| # | Défaut | Cause mesurée | Correction |
|---|---|---|---|
| 1 | Arbre : « Chargement… » indéfini en dépliant `2026` | l’événement `toggle` de `fluent-tree-item` part **avant** que l’attribut `expanded` soit reflété ; le test `hasAttribute('expanded')` renvoyait faux et le chargement paresseux ne partait jamais | l’état est lu dans `e.detail.newState` (`documents.js`) ; les enfants du nœud sont chargés et rendus |
| 2 | Rail et en-tête propres à l’écran, avatar « U » au lieu des initiales | `templates/explorateur.twig` était une page autonome (`<html>`, barre de suite, rail maison) | le gabarit étend `layout.twig` : rail commun (entrée **Documents** surlignée via `ecran = 'explorateur'`) et en-tête commun (version, avatar OP). Seule la navigation secondaire « Dossiers » reste dans l’écran |
| 3 | Colonne Taille : « 2 élém… » tronqué | 79 px de contenu dans 70 px, table `fixed` avec des largeurs fixes trop courtes | largeurs calculées (Taille 108 px, Modifié 112 px, etc.) et requêtes de conteneur sur `.liste-hote` : les colonnes larges (Émetteur, puis Catégorie/Statut) s’effacent quand le volet de détails réduit la liste ; seul le Nom s’ellipse, avec `title=` |
| 4 | Dossiers : colonne « Modifié » vide | l’arbre ne rendait que le compte des pièces | `MAX(d.date_document)` ajouté au **même** `GROUP BY` que le compte (`Arbre::enfants`) : une seule requête pour tous les enfants, aucune requête par dossier ; un dossier sans date rend une chaîne vide, jamais une fausse date |

## Outil de mesure

`tools/ui/verifier-ecrans.mjs` attend désormais `networkidle` puis 1,5 s avant de mesurer et de capturer.

Règles ajoutées, documentées dans `docs/ui/REGLES-ECRANS.md` :

- **R7 chargement-persistant** : aucun texte visible « Chargement… » / « Chargement... » après stabilisation.
- **R8 cellule-tronquee** : dans un `td`/`th` visible, un texte de moins de 16 caractères n’est pas coupé (`scrollWidth > clientWidth`). Le texte des icônes SVG et des libellés lecteur d’écran est exclu de la mesure.
- **R9 rail-commun** : tout écran authentifié contient `nav.rail[data-testid="menu"]` (rail de `layout.twig`), visible.

## Mesures avant / après

### Écrans du lot

| Écran | R1–R6 avant | R7–R9 avant | R7–R9 après |
|---|---:|---:|---:|
| `/documents` | 0 | **2** (1 × R8 « 2 éléments » 79/70 px, 1 × R9 rail absent) | **0** |
| `/documents/3` | 0 | 0 | **0** |

Le défaut d’arbre n’est pas visible au simple chargement : il a été reproduit puis revérifié par interaction.
Sur un nœud `2026` déplié :

- avant : texte `2026 / Chargement…`, **0** enfant ;
- après : texte `2026 / Contrat / Courrier / Facture`, **3** enfants, aucun enfant d’attente sans `data-chemin`.

La ligne du dossier `2026` affiche après correction `03 oct. 2026` (date de la pièce la plus récente).
Avec le volet de détails ouvert (liste réduite), aucune cellule courte n’est coupée et le Nom reste lisible
(largeur mesurée 314 px).

### Tous les écrans (R7–R9, compte administrateur, 1440 × 900)

| Écran | Statut | R7 | R8 | R9 |
|---|---:|---:|---:|---:|
| `/tableau-de-bord`, `/a-traiter`, `/recherche`, `/metadonnees`, `/reglages`, `/application`, `/journaux`, `/corbeille`, `/workflows`, `/permissions`, `/administration/comptes`, `/administration/groupes`, `/administration/roles`, `/partages-avec-moi`, `/depot-fileserver` | 200 | 0 | 0 | 0 |
| `/explorateur` | 200 | 0 | 0 | 0 |
| `/documents`, `/documents/3` | 200 | 0 | 0 | 0 |
| `/bibliotheque` | 200 | 0 | **3** | 0 |
| `/archives` | **403** | 0 | 0 | **1** |
| `/favoris` | 200 | 0 | 0 | 0 |

Écarts R7–R9 hors lot, laissés aux lots qui travaillent ces écrans :

- `/bibliotheque` — R8 : `03.10.2026` (90 px dans 86 px), `01.10.2026` (90 px dans 86 px), `Document RH` (127 px dans 104 px).
- `/archives` — R9 : la route rend une page d’erreur 403 sans rail pour ce compte ; aucun rail commun à mesurer.
- Les anciennes entrées `/comptes`, `/groupes`, `/roles` rendent 404 (elles n’existent pas ; les vraies routes `/administration/*` passent R7–R9 à 0).
- Hors R7–R9, constaté mais non traité : `/favoris` porte 2 écarts R3 (cartes vides), hors périmètre de ce lot.

## Tests lancés

- `php vendor/bin/phpunit tests/php/Ui` : **68 tests / 339 assertions, 0 échec** au rejeu de la passe 2
  (à la première exécution, 1 échec PDF/A connu et toléré — `PdfaEcranTest` : `pdfa-statut-ok` absent du
  rendu de test ; il n’apparaît plus).
- `php vendor/bin/phpunit tests/php/Explorateur` : **OK, 18 tests / 161 assertions**.
- `php vendor/bin/phpunit tests/php/Fiche` (écran `/documents/3`) : **OK, 15 tests / 81 assertions**.
- `php vendor/bin/phpstan analyse --no-progress --memory-limit=2G` : **0 erreur**.
- `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours` : **7 passed**, deux exécutions
  consécutives avec le délai par défaut (20 s) — 27 s et 24 s pour la spec entière.
  - dont un test ajouté : dépliage du nœud d’arbre, absence d’enfant d’attente, `title=` du Nom de dossier.
- Oracle PHP ajouté : `PointsEntreeTest::testArbreChargeLesEnfantsDUnNoeudSeulement` vérifie les dates de dossier
  (`Contrat` = 2026-06-15, `Facture` = 2026-02-01) calculées dans la requête groupée.
- Vérificateur : `node tools/ui/verifier-ecrans.mjs --ecrans /documents,/documents/3` → **TOTAL 0**.

## Contre-vérification (DeepCode, correcteur)

- **Mesure refaite depuis zéro** : `preparer-ecrans.php`, puis
  `verifier-ecrans.mjs --ecrans /documents,/documents/3` → **TOTAL 0** (captures `var/ui/documents.png`,
  `var/ui/documents_3.png`). Rejouée aussi sur le corpus **plat** de `preparer-recherche.php` → **0** : la
  conformité ne dépend pas du jeu de données.
- **Défaut d’arbre rejoué par interaction** : clic sur le nœud `2026` → `Contrat / Courrier / Facture`
  (3 enfants porteurs de `data-chemin`), **0 enfant d’attente**, aucun « Chargement… » visible.
- **Colonnes mesurées** (volet de détails ouvert) : Modifié 112 px, Taille 108 px (« 3 éléments » non coupé),
  Nom 314 px ; aucune cellule courte coupée (R8 = 0), y compris à 1440 × 900.
- **Tous les écrans** (21 routes réelles, 1440 × 900) : R7 = 0 partout. Écarts hors lot, inchangés et laissés
  aux lots concernés : `/bibliotheque` **3 × R8** (`03.10.2026`, `01.10.2026` : 90 px dans 86 px ; `Document RH` :
  127 px dans 104 px), `/archives` **403 → 1 × R9**, `/favoris` **2 × R3**. Les routes `/comptes`, `/groupes`,
  `/roles` du jeu par défaut rendent 404 ; mesurées aux vraies routes `/administration/comptes|groupes|roles`,
  elles passent à 0.
- **Défaut de reproductibilité trouvé et corrigé** dans le test ajouté : il attendait le dossier `2026`, absent
  du corpus de `preparer-recherche.php` (corpus plat) et créé seulement par `preparer-ecrans.php` ; il ne passait
  donc qu’après une exécution préalable. Le test fabrique désormais son dossier
  (`E2E_Arbre_Bibliotheque/Enfant`) et le retire dans un `finally`. La recherche du parcours attend la
  **réponse** de `/explorateur/liste` pour le filtre (débounce compris) au lieu d’un délai fixe de 500 ms :
  même comportement vérifié, plus de course quand le serveur mono-processus est lent.
- **Piège d’environnement** : sous Git Bash, `--ecrans /documents` est converti en chemin Windows
  (`C:/Program Files/Git/documents`) ; le vérificateur rend alors une erreur de navigation comptée **0 écart**.
  Lancer avec `MSYS_NO_PATHCONV=1` (ou sous PowerShell). Constaté, non corrigé ici pour ne pas changer le
  contrat de sortie de l’outil partagé.

### Passe 2 — rejeu indépendant du 04.12.2026 (sur l’état 11f9d28)

- **Mesure rejouée à partir d’un état frais** : `preparer-ecrans.php` (nouveau jeton `1d40dbe5`), serveur
  `php -S 127.0.0.1:8871` (DB_NAME=gedv2_test), puis
  `verifier-ecrans.mjs --ecrans /documents,/documents/3 --captures var/ui/passe2` → **TOTAL 0**, statuts 200.
  Captures relues : rail commun, en-tête commun (version, avatar OP), titre + phrase grise, une seule action
  primaire, table sans saisie, colonne Taille lisible, dossier `2026` daté `03 oct. 2026`.
- **Les 21 routes rejouées** : 15 écrans à 0, plus `/explorateur`, `/documents`, `/documents/3` à 0 ; les
  **6 écarts hors lot** sont identiques à ceux du tableau ci-dessus (`/bibliotheque` 3 × R8, `/archives` 1 × R9
  sur 403, `/favoris` 2 × R3). Aucun R7 nulle part.
- **Tests rejoués** : `phpunit tests/php/Ui` → 68 tests / 339 assertions, 0 échec ; `tests/php/Explorateur`
  + `tests/php/Fiche` → 33 tests / 242 assertions, 0 échec ;
  `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours` → **7 passed** (54,6 s).
- **Course partagée** : une première exécution de la spec a échoué au clic `action-connexion` (délai 15 s)
  pendant que la base `gedv2_test` commune était sollicitée par un autre processus ; le test seul puis la
  spec entière ont repassé **7/7**. Aucun code de l’écran en cause.
- **Hygiène du corpus** : `preparer-ecrans.php` dépose ses pièces sans `$.id` dans leur `.meta.json` (l’id est
  celui de la base). `preparer-recherche.php` reconstruit puis fait
  `UPDATE documents SET id = JSON_EXTRACT(meta,'$.id')` : lancé sur un corpus d’écrans non nettoyé, il échoue en
  `SQLSTATE[23000] 1048` (id NULL). Le nettoyage prévu existe (`nettoyer-ecrans.php`, qui relit
  `var/e2e-ecrans.json`) ; il a été exécuté en fin de passe (« nettoyé : 3 document(s) ») et l’arbre de travail
  est propre. Rien à corriger dans le lot ; à retenir pour l’ordre des préparations.

### Passe 3 — rejeu indépendant du 04.12.2026 (sur l’état 8ead58c)

- **Mesure rejouée depuis un état frais** : `preparer-ecrans.php` (nouveau jeton `b0c0740d`, 3 pièces
  synthétiques), serveur `php -S 127.0.0.1:8871` avec `DB_NAME=gedv2_test`, `APP_ENV=test`,
  `STORAGE_ROOT=tests/corpus/apercu/documents`, puis
  `verifier-ecrans.mjs --ecrans /documents,/documents/3 --captures var/ui/passe3` → **TOTAL 0**, statuts 200.
- **Captures relues** (`var/ui/passe3/documents.png`, `documents_3.png`) : rail commun (`Documents` surligné
  sur `/documents` ; `Bibliothèque` sur la fiche, entrée de rail historique de la fiche), en-tête commun
  (version `0.7.0-rc2`, avatar `OP`), titre + phrase grise, un seul bouton primaire
  (`Nouveau`) ; table sans saisie ni pile de boutons dans les lignes ; colonne Taille lisible
  (`2 éléments`, `31,7 Ko`), dossier `2026` daté `03 oct. 2026` ; fiche `/documents/3` avec fil d’Ariane,
  action primaire `Ouvrir`, onglets de propriétés.
- **Défaut d’arbre rejoué par interaction** : spec `explorateur.spec.ts`, tests « arbre » → **2 passed** ;
  le nœud fabriqué se déplie, son enfant porte `data-chemin`, **0 enfant d’attente**, la ligne du dossier
  garde sa colonne `Modifié` (vide sans pièce datée) et son `title`.
- **Les 21 routes rejouées** : 15 écrans à 0, plus `/explorateur`, `/documents`, `/documents/3` à 0 ; les
  **6 écarts hors lot** sont identiques à ceux des passes précédentes (`/bibliotheque` 3 × R8,
  `/archives` 1 × R9 sur 403, `/favoris` 2 × R3). Aucun R7 nulle part.
- **Tests rejoués** : `phpunit tests/php/Ui tests/php/Explorateur tests/php/Fiche` → **OK, 101 tests /
  581 assertions** ; `phpstan analyse` → **0 erreur** ;
  `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours` (port 8873) → **7 passed** (40,2 s).
- **Piège d’ordre des préparations reconfirmé** : la spec échoue en `SQLSTATE[23000] 1048` si
  `preparer-recherche.php` tourne sur un corpus d’écrans non nettoyé ; `nettoyer-ecrans.php`
  (« nettoyé : 3 document(s) ») puis la spec entière repassent **7/7**. Même constat qu’en passe 2, hors
  code de l’écran ; l’artefact généré `.depot-fileserver/` a été retiré de l’arbre de travail.
- Aucun changement de code nécessaire : cette passe ne modifie que le rapport.

### Passe 4 — rejeu de clôture du 04.12.2026 (sur l’état fd66a04)

- **Mesure rejouée depuis un état frais** : `preparer-ecrans.php` (nouveau jeton `42ed8218`, 3 pièces
  synthétiques), serveur `php -S 127.0.0.1:8871` avec `DB_NAME=gedv2_test`, `APP_ENV=test`,
  `STORAGE_ROOT=tests/corpus/apercu/documents`, puis
  `verifier-ecrans.mjs --ecrans /documents,/documents/3 --captures var/ui/passe4` → **TOTAL 0**, statuts 200.
- **Captures relues** : `/documents` — rail commun avec `Documents` réellement surligné (mesuré dans le DOM :
  `menu-explorateur[aria-current="page"]`), en-tête commun (version `0.7.0-rc2`, avatar `OP`), titre + phrase
  grise, une seule action primaire (`Nouveau`), table sans saisie ; colonne Taille lisible (`1.5 Ko`,
  `31.7 Ko`, `2 éléments`) et dossier `2026` daté `03 oct. 2026`. `/documents/3` — fil d’Ariane, action
  primaire `Ouvrir`, onglets de propriétés.
- **Précision de rail sur la fiche** : `/documents/3` surligne `Bibliothèque`. C’est l’entrée de rail
  historique de la fiche, conservée volontairement (`layout.twig` : la fiche se retire de l’avis ordinateur
  « sans changer son entrée de rail »). Le rapport de la passe 3 disait à tort « Documents surligné » pour
  la fiche ; la phrase est corrigée ci-dessus, aucun code n’a été changé.
- **Menu « … » de ligne non rogné** : mesuré dans le DOM (`fluent-button[data-menu]`), bouton `1394 → 1426`,
  cellule `1388 → 1428`, table `450 → 1428`, hôte `438 → 1440` et `scrollWidth == clientWidth` (1002 px) :
  l’icône est collée au bord droit sans être coupée (la capture le fait paraître limite).
- **Défaut d’arbre** rejoué par la spec `explorateur.spec.ts` (7 parcours, dont le dépliage de l’arbre) →
  **7 passed** (40,5 s, ports 8873/8874).
- **Les 21 routes rejouées** : 15 écrans à 0 plus `/explorateur`, `/documents`, `/documents/3` à 0 ; les
  **6 écarts hors lot** sont identiques aux passes précédentes (`/bibliotheque` 3 × R8 : `03.10.2026` et
  `01.10.2026` à 90 px dans 86 px, `Document RH` à 127 px dans 104 px ; `/archives` 1 × R9 sur une réponse
  403 ; `/favoris` 2 × R3). Aucun R7 nulle part.
- **Tests rejoués** : `phpunit tests/php/Ui tests/php/Explorateur tests/php/Fiche` → **OK, 101 tests /
  581 assertions** ; `phpstan analyse --no-progress --memory-limit=2G` → **0 erreur**.
- **Piège d’ordre des préparations reconfirmé** : la spec Playwright échoue en `SQLSTATE[23000] 1048` si
  `preparer-recherche.php` tourne sur un corpus d’écrans non nettoyé ; `nettoyer-ecrans.php`
  (« nettoyé : 3 document(s) ») puis la spec entière repassent **7/7**. Même constat qu’en passes 2 et 3,
  hors code de l’écran ; l’artefact généré `.depot-fileserver/` a été retiré de l’arbre de travail.
- Aucun changement de code nécessaire : cette passe est un rejeu de contrôle, seul le rapport change.

## Porte qualité (ECC)

- **Analyse statique** : `php vendor/bin/phpstan analyse --no-progress --memory-limit=2G` → **0 erreur**, baseline inchangée.
- **php-reviewer** : `declare(strict_types=1)` conservé, SQL toujours paramétré (`:debut_groupe`, `:prefixe`),
  aucune entrée concaténée ; Twig auto-échappe (aucun `|raw` ajouté) ; pas de style en ligne ; seules des classes
  Bootstrap/Fluent existantes et `documents.css` sont employées. Le gabarit ne redessine plus son en-tête ni son rail.
- **security-reviewer** : aucune route, aucun `name` de champ, aucun `data-testid` supprimé ; aucune nouvelle écriture ;
  `templates/layout.twig` ne gagne qu’un bloc vide `{% block tete %}`, sans effet sur les autres écrans.
- **silent-failure-hunter** : aucun `catch (Throwable)` avaleur ajouté. Le `catch` du chargement d’arbre nomme déjà
  l’échec (`Indisponible`). Le `try { networkidle } catch` du vérificateur est borné et documenté : la règle R7
  reste seule juge d’un chargement persistant.
- **TDD** : règles R7–R9 et test d’arbre écrits/reproduits avant correction ; le test PHP des dates échouait avant
  l’ajout de `MAX(date_document)` (l’API ne rendait pas de clé `date`). Le correcteur a rejoué le test d’arbre
  **rouge sur un corpus propre** (il dépendait d’un dossier laissé par une exécution précédente), puis vert après
  la fabrication de son propre dossier.

## Notes de mise en œuvre

- `documents.css` ne pose plus de style global `html`/`body` : l’écran vit dans `main.contenu` de `layout.twig`.
- La visionneuse propre à la bibliothèque porte `data-visionneuse-docs` pour ne plus entrer en collision avec la
  visionneuse partagée chargée par `layout.twig`.
- La recherche « Rechercher dans cette bibliothèque » reste dans la barre de commandes de l’écran
  (`data-testid="explorateur-recherche"`) ; celle de l’en-tête commun reste la recherche globale de la GED.

ETAT: fini
