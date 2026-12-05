# Lot v5-gabarits — l'interface est la maquette, on branche les données dessus

Agent : DeepCode (correcteur, trigramme OPO). Date : 05.12.2026.
Branche : `ged/v5-gabarits`. Aucun `git push`.

## Livré

1. **Transposeur dans le dépôt** : `tools/ui/transposer.py`, copie de travail de `transpile.py`
   (lot v5-calque). Il transpose mécaniquement `sources/*.dc.html` en Twig (`sc-for` → `for`,
   `sc-if` → `if`, `dc-import` → `include`/`composant()`, attributs d'aide retirés) et écrit
   `donnees/<Ecran>.js`, `contrat.json` et les définitions d'inclusions.
2. **Gabarits générés** : `templates/maquette/pages/*.twig` (21 écrans) et
   `templates/maquette/composants/{Entete,Rail,Piece}.twig`. Chaque fichier porte l'en-tête
   « Transpose de maquettes-kged/sources/… ; ne pas retoucher a la main : regenerer ».
3. **Rendu** : `Ged\Ui\Maquette\Ecran` rend `pages/<Ecran>.twig` avec un tableau de valeurs,
   tolère une clé absente (`strict_variables` faux), et expose la fonction Twig
   `composant(nom, props)` pour le composant `Piece` appelé dans une boucle. `_inc` est calculé
   depuis `contrat.json` par le fournisseur commun `Contexte` : initiales du lecteur, entrées du
   rail avec leurs routes réelles, compteurs réels « À traiter » et « Workflows », élément actif.
4. **Fournisseurs** : interface `Ged\Ui\Maquette\Fournisseur::valeurs(Requete $r): array`.
   `FournisseurJournaux` et `FournisseurCorbeille` rendent exactement les clés de `renderVals()`
   (mêmes noms, mêmes formes), calculées depuis `Ged\Ui\Journaux` (audit NDJSON) et
   `Ged\Ui\Corbeille` (fonds réel + `DepotFichiers`). Les textes figés de la maquette sont devenus
   des valeurs : compteur « N événements », état d'intégrité, onglets, filtres, volet de détail
   (avant/après, empreinte chaînée), sélection, poids total, état de chaque pièce.
5. **Bascule** : `Ged\Ui\Maquette\Registre` est le seul point d'enregistrement. Les routes
   `GET /journaux` et `GET /corbeille` rendent le gabarit transposé ; les 19 autres écrans gardent
   leur ancien gabarit intact, sans suppression.
6. **Actions** : chaque lien/bouton de ces écrans pointe sa vraie route — export CSV, vérification
   d'intégrité (POST + CSRF), filtres GET, onglets, ouverture de fiche, restauration et purge par
   ligne (POST + CSRF), recherche globale (`GET /recherche`), « Nouveau » (`/deposer`), rail réel
   (`menu-<id>`).
7. **Feuille de route** : `docs/maquette/BRANCHEMENT.md` — pour les 21 écrans, les clés du contrat
   (tirées de `donnees/<Ecran>.js`) et le service qui les fournira, ou « à créer ».

## Mesure d'écart à la maquette

`node tools/ui/ecart-maquette.mjs --ecrans Journaux,Corbeille --captures var/ui/ecart`
compare le gabarit généré, rendu avec les **valeurs de la maquette** (`valeurs/*.json`), à
`maquettes-kged/reference-1600/<Ecran>.png`, zone par zone (pixels identiques, tolérance 8/255).

| Écran | En-tête | Rail | Corps | Volet |
|---|---:|---:|---:|---:|
| Journaux | 91,3 % | 93,9 % | 88,6 % | 89,6 % |
| Corbeille | 91,3 % | 94,2 % | 88,4 % | 86,3 % |

Seuil du lot : **≥ 85 % sur chaque zone** — atteint. Les captures et le JSON de mesure sont dans
`var/ui/ecart/` (non versionnés).

## Tests

- `php vendor/bin/phpunit tests/php/Ui/MaquetteGabaritsTest.php` : les **21** gabarits rendent avec
  des valeurs vides, l'en-tête « généré » est présent, `composant()` rend bien `Piece`.
- `tests/php/Ui/MaquetteFournisseurJournauxTest.php` : contrat de clés exact, compteur, avant/après,
  empreinte, filtre par action, intégrité vérifiée.
- `tests/php/Ui/MaquetteFournisseurCorbeilleTest.php` : contrat de clés exact, route réelle de
  restauration/purge par ligne, volet de détail, état de sélection.
- `npx playwright test tests/e2e/journaux.spec.ts tests/e2e/corbeille.spec.ts --project=parcours` :
  **4/4** verts (aucun test adapté ni affaibli ; les `data-testid`, routes, `name` et actions POST
  existants sont conservés).
- `php vendor/bin/phpunit tests/php/Ui` : **189 tests**, 2 échecs Windows préexistants
  `DepotPartoutTest` (`rename` impossible sur `%TEMP%`, hors lot, reproductibles sans ces
  changements). Aucun autre échec.
- `php vendor/bin/phpstan analyse` (niveau 6) : **0 erreur**.

## Porte qualité (ECC)

- **Analyse statique** : PHPStan 0 erreur ; aucune baseline ajoutée.
- **Revue de sécurité** : aucune nouvelle route, aucun SQL ; les actions POST passent par les
  routes et la garde CSRF existantes ; les données sont échappées par Twig (`autoescape` html) ;
  la CSP autorise les scripts du dépôt (`script-src 'self'`) et les styles en ligne
  (`style-src 'unsafe-inline'`), aucun script en ligne ajouté.
- **Échecs silencieux** : `Journaux` et `Corbeille` nomment déjà leurs erreurs ; le rendu transposé
  ne lève jamais sur une clé absente ; une base muette rend la corbeille vide avec
  `corbeille-indisponible`, un journal illisible rend `journaux-erreur`.
- **TDD/oracle** : les tests du contrat de données et du rendu vide sont ajoutés avec le lot ; ils
  échouent si une clé du contrat disparaît ou si un gabarit cesse de rendre.
- **Zéro suppression** : aucune instruction SQL `DELETE` ajoutée dans `src/` ; la corbeille
  restaure et ne purge que sur geste explicite d'administrateur, comme avant.

## Point de vigilance (sources hors dépôt)

Quatre maquettes sources ont été adaptées le 05.12 pour porter leurs valeurs : `Entete`, `Rail`,
`Journaux`, `Corbeille` (initiales, testids de menu, tableaux de données, volet, formulaires). Les
maquettes ne sont **jamais commitées** (règle du lot). Les gabarits générés commités sont la vérité
du dépôt ; une régénération exige les sources adaptées de `C:/maquettes-kged/sources`. Toute
correction se fait dans ces sources ou dans `tools/ui/transposer.py`, jamais dans
`templates/maquette/`.

## Reste à faire (lots suivants)

Les 19 écrans non branchés ont leurs clés et le service pressenti dans `docs/maquette/BRANCHEMENT.md`.
Les écrans « Main » (40 clés, dont des comportements) et « Fiche » demandent un fournisseur dédié
par écran, sans toucher aux gabarits générés.

ETAT: fini
