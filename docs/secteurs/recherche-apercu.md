# Secteur RECHERCHE & APERÇU — visionneuse, miniatures, plein texte, API

Agent : DeepCode · Juge : Codex · Lot en cours : V2-05b

## Mission
Voir un document sans le télécharger (PDF, images, bureautique), vite ; le retrouver par son texte et ses métadonnées.

## Chemins
`src/Apercu/` (dont `src/Apercu/Module.php` : routes du secteur, appelé par `src/Kernel.php` — ne jamais modifier Kernel), `src/Recherche/`, `public/assets/js/visionneuse.js`, `public/assets/vendor/pdfjs/`,
`templates/partiels/visionneuse.twig`, `tools/miniatures.php` (commande hors requête nommée par le lot), `tests/php/Apercu/`, `tests/e2e/apercu.spec.ts`, `tests/corpus/apercu/`

Chemins ajoutés au lot V2-05b : `tests/php/Recherche/`, `tests/oracles/recherche/`, `tests/e2e/recherche.spec.ts`,
`tools/indexer-recherche.php` (indexation hors requête). Branchement minimal demandé à Interface (3 lignes, repli maquette conservé) :
`src/Ui/Ecrans.php::recherche()` et `templates/ecrans/recherche.twig` (mêmes classes et mêmes `data-testid`).


## Reprendre de GEDv1
`app/Services/ThumbnailGenerator.php` et `OfficeThumbnailService.php` (adaptateurs de rendu, détection des outils).
`SearchService.php` pour V2-05b (FULLTEXT + repli LIKE + extraits), pas pour ce lot.
