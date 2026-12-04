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

- `php vendor/bin/phpunit tests/php/Ui` : **OK, 68 tests / 339 assertions**.
- `php vendor/bin/phpunit tests/php/Explorateur` : **OK, 18 tests / 161 assertions**.
- `npx playwright test tests/e2e/explorateur.spec.ts --project=parcours` : **7 passed**.
  - dont un test ajouté : dépliage du nœud d’arbre, absence d’enfant d’attente, `title=` du Nom de dossier.
- Oracle PHP ajouté : `PointsEntreeTest::testArbreChargeLesEnfantsDUnNoeudSeulement` vérifie les dates de dossier
  (`Contrat` = 2026-06-15, `Facture` = 2026-02-01) calculées dans la requête groupée.
- Vérificateur : `node tools/ui/verifier-ecrans.mjs --ecrans /documents,/documents/3` → **TOTAL 0**.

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
  l’ajout de `MAX(date_document)` (l’API ne rendait pas de clé `date`).

## Notes de mise en œuvre

- `documents.css` ne pose plus de style global `html`/`body` : l’écran vit dans `main.contenu` de `layout.twig`.
- La visionneuse propre à la bibliothèque porte `data-visionneuse-docs` pour ne plus entrer en collision avec la
  visionneuse partagée chargée par `layout.twig`.
- La recherche « Rechercher dans cette bibliothèque » reste dans la barre de commandes de l’écran
  (`data-testid="explorateur-recherche"`) ; celle de l’en-tête commun reste la recherche globale de la GED.

ETAT: fini
