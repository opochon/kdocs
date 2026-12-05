# v5-calque — 05.12.2026

PROPRIETAIRE : composants communs `templates/partiels/{entete,rail}.twig`, `src/Ui/`, outillage `tools/ui/`, commande `bin/ged`, tests associés.
PARTAGE : ajout localisé v5-calque dans `fluent-ged.css`, couture minimale de `layout.twig`, registre `maquettes.json`.
ACCEPTATION : captures 1600 × 892 ; en-tête et rail ≥ 85 % pour chaque référence ; contenus mesurés sans condition dans ce lot.
VERIFS : contre-épreuves de la mesure et de la commande, PHPUnit Ui, PHPStan, captures et règles R1–R13.
RETOUR : revert des commits du lot ; fonds de maquette distinct, aucune écriture dans l'instance utilisateur.

## R19

- Local : `partiels/entete.twig`, `partiels/rail.twig`, `Ui/Rail`, `capture-page.cjs`, `verifier-ecrans.mjs`, `maquettes.json`, `tests/e2e/preparer-ecrans.php`, services de dépôt et migrations.
- Git/ailleurs : historique de `tools/ui/ecart-maquette.mjs` vide ; `C:/ged-local/juge-maquette.ps1` et captures existantes consultés ; sources et références hors dépôt.
- Réutilisable : rendu, authentification, stockage, permissions et capture Playwright ; préparation existante impropre à un fonds dédié (base et fonds codés en dur).
- VERDICT : PARTIE. Étendre le cadre et ajouter une mesure par zones et un semeur dédié ; ne pas dupliquer les écrans métier.

## Journal en cours

- Gouvernance transverse, boîtes tous/GED, secteur Interface, règles d'écran et porte qualité lus. Boîtes hors racines inscriptibles : acquittement consigné ici.
- Départ : `b299762d`, arbre propre. Références hors dépôt lues, Accueil et Main ouverts en taille native.
- Écart des références à conserver visible : Main embarque un rail de 260 px avec Administration repliée et arbre ; Rail.dc.html prescrit 240 px et Administration dépliée. Le cadre demandé par ce lot est celui d'Entete/Rail ; aucune retouche des images de référence.
- Autre écart source : ATraiter annonce 12 pièces mais son tableau D n'en contient que 8. Ne pas inventer quatre pièces en prétendant les avoir lues.

## Porte qualité

Mesures et revue en cours.

ETAT: en cours
