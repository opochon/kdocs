# Rejeu mesuré des maquettes — v5-calque

Les fichiers de référence restent hors dépôt. Aucun rendu de maquette n'est servi à la place de l'application.

```powershell
$env:GED_MAQUETTES = 'F:/DATA/DEVELOPPEMENT/_hors-depot/maquettes-kged'
php bin/ged demo:maquette --base=kged_maquette_calque --fonds=C:/ged-local/run/v5-calque-instance
powershell -File tools/ui/servir-maquette.ps1 -Base kged_maquette_calque -Fonds C:/ged-local/run/v5-calque-instance
```

Dans un second terminal :

```powershell
powershell -File tools/ui/porte-maquette.ps1 -Ecrans Accueil,Main -Maquettes $env:GED_MAQUETTES -Sortie var/ui/maquette
node tools/ui/ecart-maquette.mjs --maquettes $env:GED_MAQUETTES --sortie var/ui/maquette
```

Le serveur reste au premier plan et s'arrête avec Ctrl+C. Compte fictif : `olivier.p@exemple.test`, mot de passe de test `MotDePasse-Test-2026!` (surcharges `GED_UI_COMPTE` / `GED_UI_MOT_DE_PASSE`). Ces valeurs n'ouvrent aucun compte d'usage.

La commande refuse `gedv2`, `gedv2_test`, `kged_local`, tout nom hors `kged_maquette_<nom>`, un fonds déjà peuplé sans marqueur correspondant, ou une base peuplée sans ce fonds. Les journaux, caches, secours, courriels et instantanés sont isolés avec le fonds. Les courriels utilisent le transport fichier ; aucun exécutant d'ingestion n'est lancé.

La mesure refuse l'authentification si le serveur n'annonce pas `X-GED-Maquette`, fourni seulement pour une configuration et un marqueur dédiés concordants. Elle vérifie également la route finale et l'état demandé. Le serveur de la recette est `127.0.0.1:8871`.

## Contrat de mesure

- `maquettes.json` : URLs de l'application, y compris les paramètres d'état. `doc=4` ouvre la facture 4471 ; les identifiants du jeu figurent aussi dans `<fonds>/.maquette/manifest.json`.
- États communs : `ligne=premiere`, identifiant ou titre stable de volet ; `coches=37,38` pour deux sélections explicites ; `onglet=Propriétés` pour un onglet client, ou la valeur native de son lien serveur. Aucun POST n'est rejoué. Un état introuvable est refusé ; `Workflows?onglet=mes-taches` reste actuellement non atteint, comme indiqué au rapport.
- `zones-maquettes.json` : rectangles de référence, jamais déduits des dimensions du DOM testé. Main possède effectivement un rail de 260 px dans sa référence ; les autres ont 240 px. Les volets absents ou hors champ ne reçoivent aucun score artificiel.
- Capture Chromium : 1600 × 892, facteur de pixels 1, français suisse, Europe/Zurich, thème clair, barres de défilement visibles. Attente du réseau, des widgets, des images et des polices, puis 1,5 s. Aucune capture de page complète ni réduction des images.
- Niveaux de gris : luminance Rec.709. Chaque bloc de 16 px contient une grille de moyennes de 4 px. Concordance si la moyenne des écarts absolus de luminance est au plus 8/255 et celle des gradients horizontaux/verticaux au plus 6/255. Le score est la proportion de blocs concordants. Les paramètres, rectangles et nombres de blocs figurent dans le JSON.
- Différence : superposition référence/application à 50 %, blocs divergents encadrés en rouge.
- Porte : `0` si toutes les zones exigées passent pour tous les écrans demandés ; `1` si un score est sous le seuil, une précondition manque ou une erreur empêche la mesure. Défaut : `-Seuil 85 -Zones entete,rail`. Les autres zones deviennent exigibles avec `-Zones entete,rail,commandes,contenu,volet` lorsqu'elles existent dans la référence.

Le dossier de sortie contient `<Ecran>.png`, `<Ecran>.difference.png`, `<Ecran>.json` et `rapport.json`. Il reste hors git. Le mode `--captures <dossier>` permet de recalculer des scores sur des captures existantes ; la porte PowerShell n'expose pas ce mode et capture toujours l'application.

Sans `--ecrans`, tous les écrans du zonage sont exigés : une image de référence manquante doit échouer, jamais réduire le nombre d'écrans comparés. Concepteur n'a pas de PNG dans `reference-1600` ; MatricePermissions n'a ni source ni PNG dans ce dossier. Ils ne sont pas annoncés comme mesurés.

## Limites du jeu source

L'exporteur exécute les `DCLogic` des sources locales validées dans un contexte VM borné et transforme Piece en vrais PDF. Les sources complètes, empreintes et métadonnées non encore adaptées vivent dans le fonds, jamais dans git. Un export est borné à 120 secondes et une erreur remonte avec son étape.

Le jeu connu est rejouable sans doublon de documents, mais ne reproduit pas encore tous les états des maquettes : ATraiter définit huit pièces pour un compteur de douze ; les compteurs d'arbre totalisent 143 alors qu'Accueil annonce 131 ; les pièces des autres années ne sont pas détaillées ; certains objets (favoris de dossier, sources de veille, vues, historique d'instantanés) ne sont pas encore adaptés aux services métier. Le rapport du lot détaille ces limites. Un succès du semeur n'est pas une acceptation visuelle.

```powershell
node --test tests/ui/*.test.mjs
php vendor/bin/phpunit tests/php/Ui
php vendor/bin/phpstan analyse --memory-limit=2G
```

Le pilote peut appeler `porte-maquette.ps1` depuis sa porte de lot. Aucun branchement au script hors dépôt `C:/ged-local/porte-lot2.ps1` n'est fait par ce lot.
