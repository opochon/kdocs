# Conflit de versions

Composant : `templates/ecrans/conflit.twig`, CSS `.conflit` dans `public/assets/css/fluent-ged.css`.
Utilisé par l’écran `/documents/{id}/conflit` (lot v5-documents). Structure : bandeau d’avertissement,
deux colonnes de versions (`.conflit-colonne`), changements mot à mot (`<del>` / `<ins>`), barre de
décision `.actions` avec UN primaire (Fusionner dans Word), puis les téléchargements des trois copies.

Les données viennent de `Ged\Fiche\Extraction` : version de départ, version courante de l’autre compte
(auteur, heure, commentaire), heure d’EXTRACTION conservée (distincte de celle de la réintégration) et
copie conservée. Aucun style en ligne ; jetons Fluent uniquement. Les trois textes restent dans
`.versions/` quel que soit le choix.

`data-testid` : `ecran-conflit`, `conflit-bandeau`, `conflit-version-autre`, `conflit-version-mienne`,
`conflit-changements-autre`, `conflit-changements-mien`, `conflit-action-fusionner`,
`conflit-action-deposer`, `conflit-action-garder`, `conflit-action-demander`, `conflit-historique-note`,
`conflit-copie-mienne`, `conflit-copie-autre`, `conflit-copie-base`.

Oracle : `tests/php/Fiche/ExtractionConflitTest.php`, `tests/php/Fiche/ModuleTest.php`,
`tests/e2e/conflit-versions.spec.ts` et le vérificateur R1–R13 sur `/documents/9001/conflit`.
