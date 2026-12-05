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

## Avancement mesuré

- Oracle de structure : rouge (module absent), puis trois tests verts ; identité = 100 %, suppression/inversion = refus. Blocs de 16 px, grille interne de moyennes 4 px et gradients, seuils internes publiés dans le JSON.
- Cadre : oracle Twig rouge (Administration repliée, pied absent), puis vert. SVG de Rail transposés ; styles centralisés, aucune route ni action supprimée.
- Mesure de référence : 19 captures avant réalisées ; première passe stricte en niveaux de gris. Diagnostic ultérieur : Chromium headless ajoute `--hide-scrollbars`, contrairement aux références. Retrait de ce seul argument pour les mesures définitives, et rejeu avant nécessaire avec la même configuration.
- Jeu : base `kged_maquette_calque`, fonds `C:/ged-local/run/v5-calque-instance`, séparés de l'usage. 65 pièces source/contextes, dont les neuf factures et huit pièces À traiter ; cinq variantes de Piece en PDF, six partages, six favoris, sept éléments à la corbeille, dix scellements à TSA simulée, instantané applicatif et conflit réel de versions. Métadonnées des autres contextes conservées dans `.ged/maquette-sources.json`.
- PHPStan : 0 erreur. Première suite Ui : 170 tests, deux anciens attendus incompatibles avec la consigne actuelle (Administration repliée et anciens tracés SVG). Adaptés en conservant les vérifications de destination et de présence des actions ; rejeu en cours.
- États par URL : oracle rouge avant nouveau module commun ; contrôle du dossier/document par les paramètres existants, ouverture de ligne et d'onglet. Une redirection vers un autre écran est désormais un refus, pas une capture recevable.
- Aucun résultat intermédiaire ne vaut acceptation du lot. Main reste incompatible avec le cadre commun demandé ; les données non définies par les sources ne sont pas inventées.

ETAT: en cours
