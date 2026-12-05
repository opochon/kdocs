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



## Résultat livré et limites

Correction CSS limitée au contenu de **Accueil, Main, Fiche, MonEspace et Instantanes** : `line-height:1.2`. Le bloc est défini une seule fois dans `fluent-ged.css` puis embarqué par le transposeur, car les pages transposées ne chargent pas cette feuille. Aucun gabarit n'a été retouché à la main. La régénération à blanc de ces cinq pages n'avait aucune autre différence avec le dépôt. Aucun fournisseur, route, test, donnée métier, en-tête ou rail modifié.

Sur les **quatre zones de l'instrument existant**, 16/19 écrans mesurables passaient avant ; **17/19 passent après**. Les cinq zones rouges initiales deviennent deux : MonEspace/volet et Instantanes/volet, toutes deux à 83,8 %. Cela ne vaut pas validation des 22 routes : l'instance de test et les gabarits de référence sont distingués ci-dessous.

## Tableau complet avant → après (%)

Le manifeste contient 22 entrées, alors que les 21 gabarits incluent Concepteur et n'incluent ni MatricePermissions ni SourcesDistantes. Aucun écran retiré du manifeste pour améliorer le résultat.

Mesure existante : viewport 1600×892, tolérance RGB 8, entête `(0,0,1600,48)`, rail `(0,48,240,844)`, corps `(240,48,1360,844)`, volet `(1280,48,320,844)`. Le corps inclut le volet ; certains écrans n'ont pas de volet sémantique.

**Complément exploratoire** : même algorithme, avec deux rectangles ajoutés dans une copie temporaire de l'outil, sans toucher à l'oracle du dépôt : bande commandes `(240,96,1360,80)` et contenu `(240,176,1360,716)`. Ces bandes fixes ne délimitent pas les commandes de chaque écran et ne remplacent pas une segmentation DOM validée. Les chiffres sont rendus pour transparence, leurs écarts restent ouverts. NM = non mesurable, jamais assimilé à 0 % ou à un succès.

| Écran | En-tête | Rail | Commandes (bande) | Contenu (bande) | Corps (outil) | Volet (outil) |
|---|---:|---:|---:|---:|---:|---:|
| Accueil | 91.1 → 91.1 | 95 → 95 | 89.8 → 95.6 | 79.2 → 88 | 81.1 → 89.2 | 88.1 → 92.1 |
| ATraiter | 86.9 → 86.9 | 95 → 95 | **83.1 → 83.1** | 90.2 → 90.2 | 89.7 → 89.7 | 93.7 → 93.7 |
| Main | 86.4 → 86.4 | 86.1 → 86.1 | 80.8 → 85.4 | 87 → 90.6 | 86.6 → 90.1 | 87.4 → 87.4 |
| Recherche | 88.2 → 88.2 | 94.6 → 94.6 | 93.5 → 93.5 | 88.3 → 88.3 | 89.2 → 89.2 | 87.6 → 87.6 |
| Partages | 88.2 → 88.2 | 94.5 → 94.5 | 90.7 → 90.7 | 87.6 → 87.6 | 88.4 → 88.4 | 87.7 → 87.7 |
| MonEspace | 88.2 → 88.2 | 94.6 → 94.6 | 92.2 → 92.4 | **82.8 → 83.7** | 84.4 → 85.2 | **83.1 → 83.8** |
| Workflows | 88.2 → 88.2 | 94.6 → 94.6 | 86.1 → 86.1 | 88.8 → 88.8 | 89 → 89 | 90.5 → 90.5 |
| Corbeille | 88.2 → 88.2 | 94.6 → 94.6 | **84.1 → 84.1** | 88.3 → 88.3 | 88.4 → 88.4 | 86.3 → 86.3 |
| Metadonnees | 91.1 → 91.1 | 94.3 → 94.3 | 95.1 → 95.1 | 91.3 → 91.3 | 91.8 → 91.8 | 91.3 → 91.3 |
| Personnes | 91.1 → 91.1 | 94.3 → 94.3 | 88.4 → 88.4 | 87.6 → 87.6 | 88.2 → 88.2 | 90.8 → 90.8 |
| MatricePermissions | NM → NM | NM → NM | NM → NM | NM → NM | NM → NM | NM → NM |
| DepotSurveille | 91.3 → 91.3 | 94.2 → 94.2 | 93.2 → 93.2 | **84.9 → 84.9** | 86 → 86 | 87.6 → 87.6 |
| Journaux | 88.2 → 88.2 | 94.3 → 94.3 | 86.6 → 86.6 | 88.5 → 88.5 | 88.6 → 88.6 | 89.6 → 89.6 |
| Instantanes | 88.2 → 88.2 | 94.3 → 94.3 | 85.3 → 88.8 | 81.8 → 85.1 | 82.8 → 85.9 | **82.2 → 83.8** |
| Archives | 88.2 → 88.2 | 94.3 → 94.3 | 95.3 → 95.3 | 87.8 → 87.8 | 88.8 → 88.8 | 89.4 → 89.4 |
| Application | 91.1 → 91.1 | 94.3 → 94.3 | 86.1 → 86.1 | 92.6 → 92.6 | 92.2 → 92.2 | 91.9 → 91.9 |
| Reglages | 88.2 → 88.2 | 92 → 92 | 92.4 → 92.4 | 92.4 → 92.4 | 92.6 → 92.6 | 97.3 → 97.3 |
| Fiche | 91.1 → 91.1 | 94 → 94 | 83.5 → 85.6 | 90.1 → 91.7 | 89.7 → 91.3 | 89.9 → 90.4 |
| Conflit | 88.2 → 88.2 | 94.6 → 94.6 | **78.2 → 78.2** | 88.6 → 88.6 | 87.7 → 87.7 | 91.4 → 91.4 |
| Pieces | NM → NM | NM → NM | NM → NM | NM → NM | NM → NM | NM → NM |
| BilanImport | 91.2 → 91.2 | 94.6 → 94.6 | 94.7 → 94.7 | 95.3 → 95.3 | 95.3 → 95.3 | 89.3 → 89.3 |
| SourcesDistantes | NM → NM | NM → NM | NM → NM | NM → NM | NM → NM | NM → NM |

## Causes nommées et ce qui manque

| Écran / zone restant sous 85 % | Cause, preuve et correction nécessaire |
|---|---|
| MonEspace contenu 83,7 / volet 83,8 | **Transposeur / cadre commun**. Le rail généré impose `min-height:852px` sous 48 px d'en-tête : à 892 px, le document fait 900 px, sa largeur utile tombe de 1600 à 1585. La référence n'a pas cette barre verticale. Sonde isolée sans défilement externe, interligne identique : corps 90,3 et volet 95,5. Corriger le minimum du rail dans le cadre commun avec défilement interne accessible ; ne pas masquer le débordement écran par écran. |
| Instantanes volet 83,8 | **Transposeur / cadre commun**, même décalage de 15 px : volet réel x=1202 contre x≈1217 dans la référence. Sonde isolée sans barre externe : volet 86,5. La largeur 350 px est en content-box, soit 383 px avec padding/bordure ; changer arbitrairement en border-box ferait régresser le corps à 81,8. Il faut corriger le cadre, pas cette largeur. |
| ATraiter bande commandes 83,1 | **CSS / transposeur**. Interligne seul : bande 89,1 et corps 92,1 dans la sonde. Mais la régénération à blanc remplace 91 lignes (27 ajouts / 64 retraits), dont les branchements de formulaire déjà livrés. Il manque la retranscription de ces branchements dans le transposeur avant régénération sûre. Aucun écrasement fait. |
| Corbeille bande commandes 84,1 | **CSS + cadre commun**. Interligne seul 84,5 ; sans la barre externe 85,2 dans la sonde. Le gabarit a des branchements spécifiques ; ne pas le remplacer par sa source brute. Correction du cadre requise puis mesure sémantique des commandes. |
| Conflit bande commandes 78,2 | **CSS + cadre commun**. Interligne seul 84,1 ; sans barre externe 85,6. Même demande de cadre commun, puis régénération ciblée préservant les gestes. |
| DepotSurveille bande contenu 84,9 | **CSS du moteur de rendu**. `Ecran::html()` pose déjà un reset propre à ce seul écran, force des lignes à 41 px et ajoute 4 px à la seconde ligne. L'interligne de la sonde ne change pas le résultat. Il manque une correction de cette compensation dans `src/Ui/Maquette/Ecran.php`, hors périmètre, puis une mesure de contenu qui exclut réellement le volet. Les quatre zones de l'outil restent ≥85. |

La sonde sans défilement externe est uniquement un diagnostic dans le navigateur ; aucune règle `overflow:hidden` n'a été livrée pour cacher du contenu ou fabriquer un vert.

### Références absentes

- **MatricePermissions** : ni `sources/MatricePermissions.dc.html`, ni capture, ni gabarit, ni valeurs. La matrice est une variante de Personnes mais l'outil rend un nom de gabarit, il n'interprète pas la route du manifeste. Il manque l'oracle de cette variante ; aucun renommage ni référence inventée.
- **SourcesDistantes** : route présente, mais aucune source/capture/gabarit/valeurs de maquette. Il manque une référence validée pour cet écran ajouté.
- **Pieces** : source, gabarit et valeurs présents ; capture originale présente, mais `reference-1600/Pieces.png` absente. Il faut produire la référence normalisée avec le même procédé que les 19 autres, sans confondre les 88/108 px du visualiseur avec l'application.

### Demandes hors secteur — cadre, branchements et état du fonds

Ces changements restent ouverts conformément à la consigne de ne pas réécrire un bloc partagé d'un autre lot.

1. **Cadre commun / transposeur** : remplacer le minimum absolu de 852 px du rail par une disposition liée au viewport, avec défilement interne ; rejouer les 22 routes et R9–R11. Supprimer le build visible du haut appartient également au cadre commun (le test existant exige encore `produit-version-maquette` : il n'a pas été affaibli ici).
2. **Bascule** : `Registre.php` n'enregistre pas Accueil, MonEspace, Instantanes, Archives, Application ou Reglages. Leurs routes continuent à servir les anciens écrans ; ajouter uniquement du CSS aux gabarits ne peut pas corriger ces routes. L'ajout de fournisseurs et de branchements sort des seules valeurs d'affichage autorisées ici.
3. **Fonds de vérification / manifeste** : Main pointe vers `/documents`, alors que la référence montre `2025/Facture` et un document ouvert. Le fournisseur lit `dossier` et `doc` (voir `FournisseurMain.php`). Le corpus de préparation contient une arborescence 2026 différente : aucun identifiant ou chemin fictif n'a été introduit dans le manifeste. Il faut semer le dossier de référence et son document, puis écrire leur route réelle. `/documents/209` laisse les textes de référence lorsque le document manque : HTTP 200 et une capture ressemblante ne prouvent pas le fournisseur. Le conflit nécessite lui aussi un document et un jeton de conflit effectivement semés.
4. **À traiter / transposeur** : réintégrer les 64 lignes de branchement qui disparaissent lors d'une transposition brute avant de générer à nouveau cette page. La comparaison est conservée dans `var/ui/v5-mesure-tous/regeneration/pages/ATraiter.twig`.
5. **Mesure HTTP sur instance maquette** : l'outil demandé ne prend aucun `--base` et ignore les URL ; `rendre-maquette.php` injecte directement `templates/maquette/valeurs/*.json`. Il manque un mode HTTP avec état de vérification reproductible et segmentation des cinq zones. L'instance de test ci-dessous ne doit pas être présentée comme cette instance maquette.

## Captures vues et vérification des routes

Toutes les pages touchées ont été capturées après chargement complet via `tools/ui/capture-page.cjs`, sur l'instance isolée `127.0.0.1:8871` avec `DB_NAME=gedv2_test`, `APP_ENV=test`, `STORAGE_ROOT=tests/corpus/apercu/documents`. Références et captures ont été ouvertes, pas seulement produites. Aucune base déployée touchée.

| Écran touché | Comparaison visuelle du gabarit et de la route |
|---|---|
| Accueil | Espacement des KPI et cartes rapproché de la référence (corps +8,1 points) ; HTTP sert encore le tableau de bord classique, sans la composition des cinq récents et des tâches de la maquette. |
| Main | Liste et commandes plus proches ; le rail reste différent de la référence Main (Administration développée et arbre repoussé). HTTP ouvre la racine, sans volet : état d'URL différent, pas une régression de la correction CSS. |
| Fiche | Commandes et hauteur des champs rapprochées ; même aperçu du contrat, onglets encore serrés à droite. HTTP sur 209 garde les libellés du contrat de référence : document non démontré dans le fonds. |
| MonEspace | Hauteurs des favoris et récents rapprochées ; la barre externe décale toujours le panneau droit. HTTP affiche l'ancien espace en widgets et favoris vides, pas le gabarit transposé. |
| Instantanes | En-tête de contenu, filtres et lignes rapprochés ; volet encore décalé. HTTP affiche l'ancien écran, le bandeau d'audit inactif et les événements du fonds semé, état différent de la référence. |

Le vérificateur R1–R13 a visité **les 22 routes** : 22 réponses HTTP 200, **30 écarts**. Un 200 ou zéro écart sur une page classique ne vaut pas ressemblance à la maquette.

| Écran | HTTP | Écarts R1–R13 |
|---|---:|---|
| Accueil | 200 | 0 : 0 |
| ATraiter | 200 | 2 : R10 cadre-identique |
| Main | 200 | 2 : R10 cadre-identique |
| Recherche | 200 | 2 : R10 cadre-identique |
| Partages | 200 | 2 : R10 cadre-identique |
| MonEspace | 200 | 0 : 0 |
| Workflows | 200 | 2 : R10 cadre-identique |
| Corbeille | 200 | 2 : R10 cadre-identique |
| Metadonnees | 200 | 2 : R10 cadre-identique |
| Personnes | 200 | 2 : R10 cadre-identique |
| MatricePermissions | 200 | 0 : 0 |
| DepotSurveille | 200 | 2 : R10 cadre-identique |
| Journaux | 200 | 2 : R10 cadre-identique |
| Instantanes | 200 | 0 : 0 |
| Archives | 200 | 0 : 0 |
| Application | 200 | 0 : 0 |
| Reglages | 200 | 0 : 0 |
| Fiche | 200 | 2 : R10 cadre-identique |
| Conflit | 200 | 0 : 0 |
| Pieces | 200 | 6 : R9 rail-commun ; R11 cadre-obligatoire ; R10 cadre-identique |
| BilanImport | 200 | 2 : R10 cadre-identique |
| SourcesDistantes | 200 | 0 : 0 |

## Commandes et preuves de rejeu

```powershell
npm ci --ignore-scripts --no-audit --no-fund
$ecrans = ((Get-Content tools/ui/maquettes.json -Raw | ConvertFrom-Json).PSObject.Properties.Name -join ',')
node tools/ui/ecart-maquette.mjs --ecrans $ecrans --reference F:/DATA/DEVELOPPEMENT/_hors-depot/maquettes-kged/reference-1600 --captures var/ui/v5-mesure-tous/avant
# Cette commande s'arrête sur MatricePermissions ; poursuivre les autres noms séparément.
python tools/ui/transposer.py F:/DATA/DEVELOPPEMENT/_hors-depot/maquettes-kged/sources templates/maquette --ecrans Accueil,Main,Fiche,MonEspace,Instantanes
php vendor/bin/phpunit tests/php/Ui
php vendor/bin/phpunit tests/php/Ui --filter 'MaquetteGabaritsTest|MaquetteTransposeurTest'
php vendor/bin/phpstan analyse --memory-limit=2G --no-progress
```

Preuves non commitées : `var/ui/v5-mesure-tous/avant-complet/ecart-maquette.json`, `apres-complet/ecart-maquette.json`, `apres-correction/*.png`, `instance/*.png`, `regles.json` et `phpunit-ui.xml`. La copie exploratoire `ecart-zones.mjs` ajoute seulement les deux rectangles documentés au littéral `zones` de l'outil d'origine. `sonder-style.mjs`, `sonder-geometrie.mjs`, `sonder-volet.mjs` et `sonder-commandes.mjs` conservent les diagnostics, sans modification de fichiers applicatifs.

## Porte qualité

- Oracle existant rouge avant correction ; après, Accueil entier vert, contenus Main/Fiche/MonEspace/Instantanes améliorés ; **deux volets encore rouges**, donc aucune déclaration de conformité globale.
- PHPUnit Ui : **246 tests, 1686 assertions, 3 échecs**, tous dans PdfaEcranTest (tolérance explicitement donnée par le contrat), 243 réussites. Aucun test modifié ni ignoré par ce lot.
- Après la dernière régénération : **5 tests / 77 assertions verts** (MaquetteGabaritsTest et MaquetteTransposeurTest).
- PHPStan niveau du dépôt : **0 erreur**. Aucun PHP modifié.
- Revue du diff contre php-reviewer, security-reviewer et silent-failure-hunter : aucun constat critique/élevé introduit. Bloc CSS sans entrée utilisateur ; autoéchappement Twig, CSRF, gestes, routes et attributs conservés. Une absence de section CSS fait échouer le transposeur explicitement (`index`), sans repli silencieux.
- `git diff d73e25e2 --check` : aucun défaut d'espacement. Régénération limitée à cinq pages, aucun reformatage transverse. Captures et maquettes hors git ; aucun push.
- Rejeu indépendant non réalisé par l'auteur ; les résultats ci-dessus ne se substituent pas au juge du lot.
- Processus : les deux serveurs lancés par ce lot sont terminés (session initiale sortie, PID du second absent au contrôle final). Chaque navigateur Playwright est fermé dans `finally`.
- Commit final tenté après contrôle des huit chemins : refus d'écriture de `F:/DATA/DEVELOPPEMENT/GEDv2/.git/worktrees/v5-mesure-tous/index.lock`. Les checkpoints d35387de, f6dd2cac et 5c099646 ont été produits automatiquement par l'environnement ; le rapport final reste à commiter par le pilote. Aucune permission supplémentaire demandée, aucun push.

ETAT: bloqué: deux volets sous 85 %, références manquantes pour trois entrées, commandes non segmentées sémantiquement et branchements/états de l'instance maquette à compléter hors périmètre.
