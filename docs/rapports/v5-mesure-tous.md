# Lot v5-mesure-tous — journal et mesures

PROPRIETAIRE : transposeur, gabarits régénérés, valeurs d'affichage des fournisseurs.
PARTAGE : CSS Fluent et manifeste, modifications localisées seulement.
ACCEPTATION : chaque zone mesurable ≥ 85 %, aucun changement métier ni affaiblissement de test.
VERIFS : ecart-maquette, captures, PHPUnit Ui, PHPStan, revue ECC.
RETOUR : revert des seuls commits de ce lot.

R19 — local : `ecart-maquette.mjs`, `rendre-maquette.php`, `transposer.py`, `capture-page.cjs` et tests Maquette existants ; git : ces outils sont présents au commit initial d73e25e2 ; ailleurs : références validées hors dépôt. VERDICT : PARTIE, réutiliser les instruments et corriger uniquement les causes mesurées.

## Journal en cours

- Consignes transverses, boîtes tous/ged, secteur interface, règles R1–R13 et porte qualité lus. Boîtes hors racines inscriptibles : aucun changement effectué.
- Dépendance Playwright absente : `npm ci --ignore-scripts --no-audit --no-fund`, 3 paquets installés, sans modification du manifeste.
- Le manifeste contient **22** entrées, toutes incluses. L'outil compare un rendu Twig avec valeurs de référence, pas les routes HTTP : ses scores ne prouvent pas le branchement des fournisseurs.
- L'outil ne distingue que `entete`, `rail`, `corps`, `volet` ; `volet` est un rectangle fixe de 320 px même sur les écrans sans volet. La zone commandes demandée nécessite une mesure complémentaire ; aucun seuil ni instrument existant modifié.
- Première exécution globale arrêtée sur MatricePermissions (valeurs absentes). Poursuite écran par écran : SourcesDistantes n'a pas non plus de gabarit/valeurs/référence ; Pièces n'a pas de référence normalisée 1600×892. Ces absences restent INCONCLUANTES, jamais vertes.
- Rouge avant correction : Accueil contenu 81,1 ; MonEspace contenu 84,4 / volet 83,1 ; Instantanes contenu 82,8 / volet 82,2.
- Comparaison visuelle ouverte : ces trois écrans montrent des métriques de texte et dimensions différentes de la référence. Le rendu ne reprend pas la base typographique et le modèle de boîte du visualiseur (constat déjà documenté dans `Ecran.php` pour DepotSurveille). Régénération à blanc identique pour Accueil et MonEspace : une régénération ciblée préservera leurs gestes.

ETAT: en cours
