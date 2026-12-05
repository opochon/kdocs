# v5-calque — mesures du 05.12.2026

**Lot non accepté.** En-tête et rail passent ensemble sur **12 écrans sur 19**. Sept écrans restent sous 85 % ; Workflows est également refusé car son état « Mes tâches » n'existe pas encore. Porte globale : **11 acceptations, 8 refus**. Le corpus est dédié et rejouable, mais sa correspondance complète aux maquettes reste à terminer. Aucun visa du juge indépendant n'est revendiqué.

## Contrat et périmètre

PROPRIETAIRE : composants communs `templates/partiels/{entete,rail}.twig`, `src/Ui/`, outillage `tools/ui/`, commande `bin/ged`, tests associés.
PARTAGE : bloc v5-calque ajouté à `fluent-ged.css`, couture minimale dans `layout.twig`, registre `maquettes.json`, largeur initiale du rail Documents.
ACCEPTATION : captures 1600 × 892 ; en-tête et rail ≥ 85 % pour chaque référence ; autres zones mesurées sans seuil exigible dans ce lot.
RETOUR : revert des commits du lot ; fonds de démonstration séparé de l'usage. Aucun push.

Sources consultées : `F:/DATA/DEVELOPPEMENT/_hors-depot/maquettes-kged/sources/*.dc.html`, Entete/Rail/Piece, `reference-1600/*.png` et LISEZMOI. Sources et images de maquette hors git. Les 19 références et les 19 captures de l'application ont été ouvertes et comparées visuellement en complément des scores.

## R19 et journal de travail

- Gouvernance transverse, boîtes tous/GED, secteur Interface, règles d'écran et porte qualité lus avant modification. Boîtes hors racines inscriptibles : acquittement consigné ici.
- Départ `b299762d`, arbre propre. Recherche dans les gabarits, Ui/Rail, capture-page, verifier-ecrans, registre, préparation e2e et services métier. Historique d'ecart-maquette absent ; juge externe consulté en lecture. VERDICT : PARTIE ; réutiliser authentification, dépôt, permissions et Playwright, ajouter semeur isolé et mesure par zones.
- Oracles rouges avant code : module de comparaison absent ; Administration repliée et pied absent ; état URL non rejoué ; rail redimensionné à 200 px qui restait physiquement à 240 px ; anciens SVG plus/cloche. Passages au vert consignés dans les sorties de tests locales.
- Première mesure sensible aux glyphes : protocole fixé à des moyennes internes de 4 px et gradients dans chaque bloc de 16 px. Contre-épreuves conservées. Tous les scores avant/après ont été recalculés avec les mêmes paramètres définitifs.
- Chromium headless ajoute `--hide-scrollbars` : retiré pour les deux séries. Essai de hauteur minimale et diagnostic de défilement conservés hors dépôt, sans variante par écran dans le produit.
- Formulaire de Métadonnées visible à tort : cause identifiée dans son gabarit, demande hors secteur consignée, aucune exception ajoutée au vérificateur.

## Livrables présents

- En-tête commun : proportions, recherche, grille d'application, SVG Nouveau/notifications, avatar avec initiales du compte réel. Menus et actions conservés.
- Rail : 240 px par défaut, SVG de Rail, Administration ouverte pour l'administrateur, pied Mes réglages, élément actif et badges vivants. Le redimensionnement conserve la limite rail/contenu ; aucun compteur remplacé par une constante de présentation.
- Styles : police et couleurs de référence, composants `k-btn`, `k-puce`, `k-table`, panneaux plats au niveau commun. Les widgets qui sont des cartes conservent leur forme. Les compositions métier anciennes ne sont pas présentées comme transposées.
- `php bin/ged demo:maquette --base=kged_maquette_<nom> --fonds=<dossier>` : extraction DCLogic, vrais PDF/vignettes depuis Piece, marqueur de destination et verrou, journaux/caches/courriels/versions/secours isolés. Usage dans `tools/ui/MAQUETTES.md`, serveur dédié `servir-maquette.ps1`.
- Registre URL avec dossier/document, ligne sélectionnée, deux cases de corbeille, onglet ou import. Les sélections consultent les composants existants ; une route finale ou un état non atteint produit un refus.
- `ecart-maquette.mjs` : capture, comparaison par zones, superposition et JSON par écran. `porte-maquette.ps1 -Ecrans A,B` : sortie 0/1, seuil configurable. Script central du pilote inchangé.

## Protocole et preuves avant/après

Chromium, 1600 × 892, facteur de pixels 1, fr-CH, Europe/Zurich, thème clair. Réseau, widgets, images et polices attendus, puis 1,5 seconde de stabilisation. Capture du viewport, sans redimensionnement, masque, recadrage correcteur ni remplacement par une maquette.

Niveaux de gris Rec.709 ; blocs de 16 px avec moyennes internes de 4 px. Concordance : écart moyen de luminance ≤ 8/255 et écart moyen des gradients horizontaux/verticaux ≤ 6/255. Score = proportion de blocs concordants. Seuil final **85 %**, inchangé. Rectangles issus des références et sources, jamais du DOM testé. Zones absentes/hors champ : « — ».

Avant : `entete.twig`, `rail.twig`, `fluent-ged.css`, `Ui/Rail.php` et initialisation de largeur `documents.js` temporairement remis à `b299762d`, puis restaurés dans un `finally`. Même serveur dédié, jeu, URL et outil que l'après. Les autres gabarits n'ont pas été réécrits. Identité des URL avant/après contrôlée sur les 19 lignes.

Preuves locales : `var/ui/v5-calque/{avant,apres}/rapport.json`, JSON et PNG par écran, superpositions `<Ecran>.difference.png`. Images ignorées par git. Tous les chiffres suivants sont extraits des JSON, en pourcentage.

| Écran | En-tête avant → après | Rail avant → après | Commandes avant → après | Contenu avant → après | Volet avant → après | Porte | Différence |
|---|---:|---:|---:|---:|---:|---|---|
| Accueil | 65.67 → 81.00 | 80.63 → 86.29 | 0.78 → 0.59 | 44.22 → 42.67 | — | REFUS score | [diff](../../var/ui/v5-calque/apres/Accueil.difference.png) |
| ATraiter | 65.67 → 81.00 | 80.50 → 86.42 | 73.33 → 74.71 | 21.78 → 20.18 | — | REFUS score | [diff](../../var/ui/v5-calque/apres/ATraiter.difference.png) |
| Main | 61.33 → 73.00 | 54.50 → 67.15 | 75.41 → 75.20 | 70.10 → 70.42 | 56.60 → 56.60 | REFUS score | [diff](../../var/ui/v5-calque/apres/Main.difference.png) |
| Recherche | 66.67 → 90.33 | 79.62 → 85.28 | 68.53 → 68.97 | 69.39 → 71.39 | 66.21 → 66.12 | ACCEPTÉ | [diff](../../var/ui/v5-calque/apres/Recherche.difference.png) |
| Partages | 66.67 → 90.33 | 79.62 → 85.28 | 87.19 → 88.24 | 77.65 → 77.62 | — | ACCEPTÉ | [diff](../../var/ui/v5-calque/apres/Partages.difference.png) |
| MonEspace | 66.67 → 90.33 | 79.12 → 85.16 | 7.53 → 5.88 | 50.42 → 48.86 | — | ACCEPTÉ | [diff](../../var/ui/v5-calque/apres/MonEspace.difference.png) |
| Workflows | 66.67 → 90.33 | 79.12 → 85.16 | 65.10 → 65.88 | 71.38 → 71.52 | 76.24 → 75.71 | REFUS état | [diff](../../var/ui/v5-calque/apres/Workflows.difference.png) |
| Corbeille | 66.67 → 90.33 | 79.62 → 85.16 | 66.32 → 67.21 | 66.12 → 66.07 | — | ACCEPTÉ | [diff](../../var/ui/v5-calque/apres/Corbeille.difference.png) |
| Metadonnees | 66.67 → 90.00 | 74.59 → 85.91 | 61.85 → 62.52 | 77.12 → 77.25 | — | ACCEPTÉ | [diff](../../var/ui/v5-calque/apres/Metadonnees.difference.png) |
| Personnes | 65.67 → 81.00 | 74.47 → 85.91 | 69.18 → 70.24 | 76.68 → 76.04 | 67.80 → 67.33 | REFUS score | [diff](../../var/ui/v5-calque/apres/Personnes.difference.png) |
| DepotSurveille | 66.67 → 90.33 | 74.34 → 85.28 | 67.06 → 68.24 | 45.10 → 46.45 | 53.23 → 52.98 | ACCEPTÉ | [diff](../../var/ui/v5-calque/apres/DepotSurveille.difference.png) |
| Journaux | 66.67 → 90.33 | 74.72 → 85.28 | 67.06 → 67.53 | 53.17 → 52.63 | 76.98 → 77.27 | ACCEPTÉ | [diff](../../var/ui/v5-calque/apres/Journaux.difference.png) |
| Instantanes | 66.67 → 90.33 | 74.34 → 85.28 | 63.14 → 63.84 | 41.07 → 41.77 | 47.76 → 47.54 | ACCEPTÉ | [diff](../../var/ui/v5-calque/apres/Instantanes.difference.png) |
| Archives | 66.67 → 90.33 | 74.09 → 85.28 | 63.32 → 63.85 | 61.70 → 61.97 | 51.26 → 50.97 | ACCEPTÉ | [diff](../../var/ui/v5-calque/apres/Archives.difference.png) |
| Application | 65.67 → 81.00 | 74.09 → 85.91 | 86.76 → 86.76 | 78.73 → 78.26 | — | REFUS score | [diff](../../var/ui/v5-calque/apres/Application.difference.png) |
| Reglages | 66.67 → 90.33 | 76.98 → 82.64 | 74.71 → 75.29 | 72.11 → 72.52 | — | REFUS score | [diff](../../var/ui/v5-calque/apres/Reglages.difference.png) |
| Fiche | 65.67 → 81.00 | 78.87 → 84.28 | 57.21 → 58.38 | 31.18 → 29.51 | 54.89 → 54.71 | REFUS score | [diff](../../var/ui/v5-calque/apres/Fiche.difference.png) |
| Conflit | 66.67 → 90.33 | 79.62 → 85.16 | 45.44 → 46.62 | 73.91 → 76.09 | — | ACCEPTÉ | [diff](../../var/ui/v5-calque/apres/Conflit.difference.png) |
| BilanImport | 66.67 → 90.33 | 76.98 → 85.16 | 73.10 → 74.48 | 80.68 → 82.40 | 57.61 → 57.95 | ACCEPTÉ | [diff](../../var/ui/v5-calque/apres/BilanImport.difference.png) |


Workflows : pixels mesurés, mais `onglet=mes-taches` échoue explicitement ; ses bonnes zones communes ne suffisent pas à accepter l'écran. Concepteur n'a pas de PNG ; MatricePermissions n'a ni source ni PNG dans ce dossier. Ils ne sont pas comptés parmi les 19 mesures.

### Écarts restant à résoudre

- Accueil, À traiter, Personnes, Application et Fiche : en-tête à 81 %. La gouttière réduit la barre de ces références à 1585 px ; le cadre courant garde 1600 px et fait défiler son contenu. Recherche et d'autres références ont une barre de 1600 px. Résoudre la composition et le défilement communs ; aucune compensation par nom d'écran ni référence retouchée.
- Main : rail de **260 px**, Administration repliée, arbre dans le rail et en-tête sans Nouveau/cloche. Cela contredit Rail **240 px**, Administration ouverte, et Entete demandés par ce lot. Cadre demandé conservé ; le pilote doit adopter une référence commune cohérente pour Main.
- Réglages et Fiche : rail sous le seuil (pied, hauteur disponible et rendu à corriger). La contradiction Main n'explique pas ces défauts restants de l'implémentation.
- Contenus visiblement éloignés : ancien Tableau de bord, ancien À traiter, ancienne fiche, etc. Scores publiés, aucun visa de fidélité de contenu.

## Corpus dédié : résultat et limites

Base **`kged_maquette_calque`**, fonds **`C:/ged-local/run/v5-calque-instance`**, serveur **127.0.0.1:8871**. Instance d'Olivier, bases et fonds d'usage non utilisés. Le semeur refuse `gedv2`, `gedv2_test`, `kged_local`, tout nom hors préfixe dédié, un fonds peuplé sans marqueur correspondant et une base peuplée sans fonds associé. La mesure refuse la connexion sans `X-GED-Maquette` validé par configuration et marqueur.

**76 documents** avant/après rejeu : 9 factures Main, 8 À traiter, 6 partagés, 6 favoris, 7 récents, 7 corbeille, 10 archives, 6 recherche, 5 prototypes Piece, 1 fiche, 8 classés du bilan et 3 à vérifier. Six comptes fictifs, six partages, sept mises à la corbeille, trois tâches assignées, un import de 12 fichiers (8 classés / 3 à vérifier / 1 doublon). Compteurs strictement identiques au rejeu (`compteurs-avant-rejeu.json`, `compteurs-apres-rejeu.json`). Plusieurs contextes peuvent représenter des occurrences distinctes ; 76 n'est pas le total du fonds complet de la maquette.

PDF/vignettes depuis Piece : facture QR, courrier, contrat, relevé, scan. Sidecars, vrais favoris/partages/ACL et corbeille, dix scellements à TSA simulée, un instantané applicatif, conflit réel de versions. Ces scellements ne prouvent pas une conversion PDF/A. Définitions source et empreintes conservées dans `.maquette/sources.json` et `.ged/maquette-sources.json` du fonds.

**Non terminé pour un corpus exactement identique :**

- À traiter définit huit pièces pour douze annoncées. Deux factures proposées et trois pièces du bilan à vérifier portent le compteur applicatif à 13 ; il n'est pas forcé à 12.
- Dossiers 2022…2026 créés ; documents non détaillés des autres années et compteurs manquants. Arbre source : 143, KPI Accueil : 131. Aucune pièce de remplissage attribuée à ces sources.
- Favoris de dossier, vues, sources du dépôt surveillé, partages sortants/externes et historique complet des instantanés à adapter. Un instantané applicatif n'est pas les 168 annoncés.
- Types source ajoutés aux types métier (14 affichés, pas exactement 12), sans tous leurs champs. Événements normaux des services ajoutés aux douze événements source ; journal non figé artificiellement à douze lignes.
- Fiche/conflit en PDF, version courante 4 ; la fiche de référence montre un DOCX en version 3. Métadonnées non définies de certains PDF de contexte génériques. Dates, groupes, initiales secondaires et droits pas tous identiques à chaque source.
- Mes tâches de Workflows absent du secteur métier ; trois tâches en base ne créent pas cet écran.

## Porte qualité

Diff relu contre les grilles ECC locales `php-reviewer`, `security-reviewer`, `silent-failure-hunter`. SQL paramétré, aucun SQL DELETE ajouté dans src, connexion métier partagée, baseline PHPStan inchangée, échappement Twig conservé. Export Node borné à 120 s et sortie à 64 Kio, statut contrôlé, processus/pipes fermés en `finally`. Navigateur fermé en `finally`. Erreurs de route, état, référence ou mesure toujours refusées.

| Contrôle | Résultat |
|---|---|
| PHPUnit Ui, final | **170 tests / 907 assertions, vert** (`var/phpunit-v5-calque.txt`) |
| PHPUnit Socle CorbeilleTest | **5 tests / 27 assertions, vert** |
| Node : mesure, URL, largeur | **7 tests, vert** (`var/ui/v5-calque/node-tests.txt`) |
| PHPStan niveau 6, src complet | **0 erreur**, 419 fichiers (`var/phpstan-v5-calque.txt`) |
| verifier-ecrans, 19 routes, largeur 1600 | **3 écarts**, tous R1 Métadonnées ; autres routes à 0 (`regles-final.json`) |
| Navigation → load, même rejeu | maximum **1255 ms**, hors stabilisation visuelle |
| Porte autonome Partages | **sortie 0**, zones communes ≥ 85 (`porte-verte/rapport.json`) |
| Porte autonome Main | **sortie 1**, scores et image présents (`porte-rouge/rapport.json`) |
| Rejeu du semeur | Compteurs identiques, aucun doublon supplémentaire |
| npm audit | **0 vulnérabilité** |
| composer audit | **refus : 8 avis PHPMailer v6.12.0**, dépendance/lock inchangés (`composer-audit.json`) |

Deux anciens attendus de `DocumentsFinitionTest` adaptés à la consigne (Administration ouverte, Mes réglages au pied, SVG source), avec vérifications de destinations et actions conservées. Aucun test supprimé. Tracés Nouveau/cloche vérifiés après rouge constaté. Harness global non annoncé vert : mesure, composition Métadonnées et audit Composer rouges.

## Demandes hors secteur et reprise

Consignées dans `docs/secteurs/interface.md` : référence Main cohérente au pilote ; définitions manquantes du corpus ; conteneur Bootstrap `modal-nouveau-type` à Métadonnées (`templates/ecrans/metadonnees.twig:366`) ; Mes tâches à Workflows ; qualification des huit avis Composer au Socle. Appel de porte-maquette par porte-lot2 à brancher par le pilote comme demandé.

Fin de recette : serveur PHP dédié arrêté par Ctrl+C ; contrôle HTTP sur 8871 = connexion impossible (000). Processus Node de préparation/tests/mesure terminés et navigateurs Playwright fermés. Diff limité aux 25 chemins nécessaires au lot, `git diff --check` sans erreur.

Git : les points intermédiaires automatiques sont présents. Tentative de commit final `interface: consigne les scores et les limites du calque` empêchée lors du `git add` : accès refusé à `F:/DATA/DEVELOPPEMENT/GEDv2/.git/worktrees/v5-calque/index.lock` (métadonnées Git hors racines inscriptibles). Rapport et complément de documentation restent dans l'arbre de travail ; aucun push.

Reprise : corriger défilement/pied communs sans variantes d'écran ; compléter adaptateurs du corpus et états dans leurs secteurs ; rejouer les 19 références avec les seuils publiés ; faire rejouer la porte par le juge indépendant. La livraison fournit des outils et des preuves rouges exploitables, pas l'acceptation demandée.

## Reprise après refus de rebase — 05.12.2026

Priorité demandée : résoudre le rebase sur `origin/v2` avant de reprendre le périmètre. Départ propre sur `9301b1faef516300afa428e8fa33a4f674db8418`, amont local `19adae9ed5caaf89cfe4632588f3be3aa5ad52d0` ; aucun rebase en cours. Aucun fetch effectué : ces identifiants désignent les références présentes au départ de cette reprise.

Commande réellement tentée : `git rebase origin/v2`. Sortie :

```text
error: could not create temporary F:/DATA/DEVELOPPEMENT/GEDv2/.git/worktrees/v5-calque/rebase-merge: Permission denied
```

Le bac à sable autorise les écritures dans le worktree, mais pas dans les métadonnées Git communes situées sous `F:/DATA/DEVELOPPEMENT/GEDv2/.git`. La politique de cette session interdit toute élévation. Le code retour de Git observé est 0 malgré cette erreur : il ne constitue donc pas une preuve de rebase réussi. Aucun contournement des permissions ni copie de dépôt n'a été entrepris.

Diagnostic en lecture seule : `git merge-tree <ancêtre commun> HEAD origin/v2` repère deux fichiers avec marqueurs de conflit. Résolutions préparées hors dépôt dans `C:/ged-local/run/v5-calque-resolution/` :

- `public/assets/css/fluent-ged.css` : conserver intégralement le CSS amont, y compris le bloc `v5-suggestion-regles`, puis le bloc localisé `v5-calque` ; aucun bloc de l'autre lot réécrit.
- `tools/ui/maquettes.json` : conserver les routes et états du jeu dédié du lot, ajouter `SourcesDistantes: /sources-distantes` de l'amont ; 21 entrées.

Préparation reproductible : `python C:/ged-local/run/v5-calque-preparer-resolution.py`. Vérifications exécutées : les deux blocs CSS sont intégraux et présents une seule fois ; chaque route du lot est inchangée ; SourcesDistantes est conservé ; aucun marqueur de conflit dans les deux résultats. Identifiants et résultat dans `C:/ged-local/run/v5-calque-resolution/preuve.json`. Ces fichiers sont une proposition de résolution des deux conflits identifiés, **pas un rebase exécuté ni une preuve de rejeu des huit commits**. Les fusionnements automatiques des autres fichiers restent à effectuer par Git.

Aucun fichier produit ni test modifié pendant cette reprise ; aucun serveur ou navigateur lancé. Les chiffres visuels et limites ci-dessus sont ceux de la précédente recette, non rejouée. La reprise du socle et du corpus reste à faire après le rebase dans une session pouvant écrire les métadonnées Git. Aucun nouvel `ETAT: fini` ni visa de porte n'est revendiqué.

ETAT: bloqué: rebase impossible dans cette session, écriture refusée des métadonnées Git hors racines autorisées ; périmètre visuel et corpus toujours incomplets
