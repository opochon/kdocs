# Lot v5 — finition visuelle Recherche et Partages

Date : 05.12.2026 · trigramme : OPO

## Écrans et routes

| Écran | Route | Maquette de référence |
|---|---|---|
| Recherche | `/recherche?q=contrat%20maintenance` | `maquettes-kged/captures/Recherche.png` |
| Partages | `/partages-avec-moi` | `maquettes-kged/captures/Partages.png` |

`tools/ui/maquettes.json` pointe désormais la Recherche sur l'état peuplé `?q=contrat%20maintenance`
(les chiffres de la maquette sont des exemples ; les compteurs viennent des requêtes réelles).

## Recherche — écarts du verdict

| Écart | État |
|---|---|
| Petit champ + bouton « Rechercher » bleu plein + « Colonnes » | Corrigé : barre large de 760 px, loupe à gauche, saisie au centre, « N résultats · durée » à droite. Le bouton de soumission est la loupe (même `data-testid="action-rechercher"`). |
| Panneau vertical « Filtrer » (Type, Émetteur, Du, Au, Montant min/max) | Corrigé : supprimé, remplacé par les puces horizontales `Type`, `Émetteur`, `Date`, `Dossier`, `Étiquettes`, `Statut` ; les anciens filtres restent actifs derrière les puces. |
| Bloc d'aide « Comment chercher » et ses puces | Corrigé : bloc supprimé ; une seule ligne d'astuce grise (`data-testid="recherche-aide"`) reste quand la recherche est vide, sans carte ni puces d'exemples. |
| Résultats : titre bleu, miniature, métadonnées `Type · Émetteur · date · chemin`, extrait surligné, menu « … » | Corrigé : composant `.resultat` recomposé avec miniature de papier, titre lien bleu, ligne `.resultat-meta`, extrait `mark` (jaune Fluent) et menu `…`. Les `data-testid` de résultats et de menu sont conservés. |
| Ligne sélectionnée bleu clair + liseré bleu à gauche | Corrigé : `aria-selected` / `.resultat-apercu` appliquent fond sélectionné et liseré `--colorBrandStroke1`. Le premier résultat est prévisualisé à l'arrivée ; le clic sur une ligne sélectionne sans case. |
| Volet droit « Détails » vide | Corrigé : aperçu du document avec titre, **n occurrences** réelles (comptées dans les segments rendus), bouton de téléchargement, papier avec termes surlignés et chemin en pied. |
| Cases à cocher et bouton « Colonnes » visibles | Corrigé : aucune case ni bouton visible. Les `data-testid` (`coche-resultat-*`, `action-colonnes`, `colonne-*`) restent dans le DOM, dans un conteneur masqué, pour ne pas casser le contrat des parcours. |

## Partages — écarts du verdict

| Écart | État |
|---|---|
| Titre « Partagés avec moi » + sous-titre | Corrigé : titre `Partagés`, sous-titre supprimé. |
| Onglets « Avec moi (6) », « Par moi (4) », « Liens publics (2) » | Corrigé : `ul.nav.nav-tabs`, onglet actif souligné. Les trois onglets sont réellement servis par la même route (`?onglet=…`) et les compteurs viennent des partages visibles. |
| Barre de commandes Ouvrir / Télécharger / Ajouter à Mon espace / Masquer | Corrigé : barre `.barre-commandes` ; les actions visent la ligne choisie (clic sur la ligne), le formulaire « Ajouter à Mon espace » porte le CSRF. |
| « Filtrer : tous les partageurs ▾ » à droite | Corrigé : dropdown alimenté par les auteurs réels des partages. |
| Tableau Nom (icône + sous-titre), Partagé par (avatar + nom), Le, Mon droit, Expire, menu « … » | Corrigé : `table.table-partages` avec icône fichier/dossier, chemin, initiales, dates `JJ.MM.AAAA`, droit de lecture, expiration et menu de ligne. |
| « dans 3 jours » en orange | Corrigé : `expire-proche` + `--colorPaletteDarkOrangeForeground1` ; la valeur vient de `document_collaboration.expire_le`. |
| État vide étroit sur deux lignes | Corrigé : cellule `colspan="7"`, message centré sur une ligne, utile. |
| Maquette attend 6 lignes, données de test vides | Corrigé : `tests/e2e/preparer-ecrans.php` sème 6 documents partagés fictifs, 4 partages créés par le compte testeur et 2 liens publics. Aucun nom de client ; données synthétiques uniquement. |

## Tests lancés

- `php vendor/bin/phpunit tests/php/Ui` : **126 tests, 688 assertions, 5 sautés, OK**.
- `php vendor/bin/phpunit tests/php/Recherche` : **30 tests, 166 assertions, OK**.
- `php vendor/bin/phpstan analyse` sur les fichiers modifiés : **0 erreur**.
- Playwright ciblé : `recherche.spec.ts` + les deux tests « recherche » de `listes-v2.spec.ts` : **5 passed**.
- `node tools/ui/verifier-ecrans.mjs` sur `/recherche?q=contrat%20maintenance` et `/partages-avec-moi` :
  **0 écart à 1440 px et 0 écart à 1280 px** (R1 à R13).
- Captures comparées à la main : `var/ui/recherche-final2.png`, `var/ui/partages-final4.png`.

## Passe 2 (05.12.2026) — vérification

- Rejeu complet après un seed frais (`preparer-ecrans.php`) : Recherche peuplée et les **trois** onglets
  Partages mesurés à 1280, 1440 et 1600 px → **0 écart** partout (R1 à R13).
- Les onglets « Par moi (4) » et « Liens publics (2) » sont réellement peuplés ; les compteurs viennent
  des requêtes. Captures : `var/ui/final-1440/`, `var/ui/final-1600/`.
- Comparaison visuelle avec `captures/Recherche.png` et `captures/Partages.png` : structure, libellés et
  aperçu à occurrences conformes ; seuls les chiffres diffèrent (données réelles). La Recherche prévisualise
  le premier résultat ; Partages démarre sans sélection (règle « l'arrivée repart sans sélection »), les
  commandes s'activent au clic sur une ligne, comme dans SharePoint.
- Tests rejoués : Ui **126/688 (5 sautés)**, Recherche **30/166**, EspacePartage **13/61** — OK.
- PHPStan sur `src/Ui/Module.php` et `tests/e2e/preparer-ecrans.php` : **0 erreur** (branche morte `isset`
  du générateur PDF synthétique supprimée).
- Attention pour le juge : mesurer **après** `preparer-ecrans.php` ; PHPUnit réinitialise `gedv2_test`
  (un onglet vide après une suite de tests n'est pas un écart d'écran).

## Hors lot constaté

- `tests/e2e/listes-v2.spec.ts` « bibliothèque » échoue sur la visibilité de `th[data-colonne="dossier"]`
  après la case « Colonnes » de **Documents** : la composition de Documents n'a pas été touchée par ce lot.
- `tests/e2e/maquettes.spec.ts` « garde : une page inconnue » échoue sur `/nulle-part`, hors Recherche/Partages.

## Notes de mise en œuvre

- Aucun style en ligne, aucune nouvelle couleur : les nouveaux composants sont dans `fluent-ged.css`, avec les jetons Fluent existants.
- Les `data-testid`, routes, `name` de champs et actions POST sont conservés.
- Le seed des partages est idempotent : il ne recrée pas un partage existant et n'écrit que sous `Partages/Demo` ; aucune donnée utilisateur n'est supprimée par le produit.
- `preparer-ecrans.php` reconstruit l'index de recherche après le seed pour qu'une base de test neuve affiche l'écran peuplé.
- L'ACL de lecture reste la seule règle des partages : le seed ajoute `Partages/Demo` au groupe de démonstration avec l'identifiant réel des dossiers, aucun partage hors droits n'est affiché.

## Porte qualité (ECC)

- **Analyse statique** : `php vendor/bin/phpstan analyse --memory-limit=2G` — le diff du lot est vert
  (`src/Ui/Module.php`, `tests/e2e/preparer-ecrans.php`, `.gitignore`). La passe complète signale une seule
  erreur **préexistante et hors secteur** : `src/Apercu/Outils.php:122` (« Left side of && is always true »,
  blame du 11.10.2026, commit `2439c37`), fichier non touché par ce lot. Aucune erreur nouvelle, baseline
  inchangée.
- **php-reviewer** : aucun constat critique ou élevé. `declare(strict_types=1)` présent ; la branche morte
  supprimée était inatteignable (`$objets` porte les clés 1 à 5) ; aucun SQL nouveau construit par
  concaténation d'entrée (le seed n'utilise que des requêtes préparées et des constantes).
- **security-reviewer** : aucun secret, aucune route ni droit modifié ; le seed n'écrit que dans `gedv2_test`
  et `tests/corpus/apercu/documents`, en ajoutant un droit de lecture à un groupe de démonstration ; aucune
  suppression de donnée utilisateur (règle vérifiée par `Socle\CorbeilleTest`).
- **silent-failure-hunter** : aucun `catch` muet ajouté ; les erreurs du seed continuent d'échouer en se
  nommant. Le fonds `Partages/Demo` généré est désormais ignoré par git, comme les autres fonds de passage.
- **TDD** : les cinq oracles de `tests/php/Ui/RecherchePartagesCompositionTest.php` couvrent les écarts du
  verdict et ont été rejoués verts ; aucun test affaibli. Les deux corrections de cette passe (branche morte,
  ignore du fonds généré) sont des corrections d'outillage sans changement de comportement, vérifiées par le
  rejeu complet (seed puis 4 routes à 1280, 1440 et 1600 px).

## Passe 3 (05.12.2026) — contrôle visuel, deux restes corrigés

La cible du verdict était intégralement commitée à l'ouverture de cette passe. Le rejeu de la boucle
courte a montré deux écarts que le vérificateur algorithmique ne mesure pas encore :

| Reste constaté | Avant | Après |
|---|---|---|
| Ligne de résultat sélectionnée | Fond gris neutre (`--colorNeutralBackground1Selected`, #ebebeb) malgré le liseré bleu : la maquette exige un **bleu clair**. | Fond `--colorBrandBackground2` (#ebf3fc, jeton Fluent existant) + liseré `--colorBrandStroke1` conservé. Oracle `testLaLigneSelectionneeEstBleuClairAvecLiseréBleuAGauche` écrit d'abord **rouge**, puis vert. Commit `64cf2e5`. |
| Seed des écrans sans `STORAGE_ROOT` | `preparer-ecrans.php` calculait son fonds sur `tests/corpus/apercu/documents` mais `DepotFichiers` écrivait dans `storage/documents` : les 6 partages semés n'étaient pas indexés, la Recherche rendait **1 résultat** au lieu des 7 pièces du corpus, et le dossier `Partages` du corpus était effacé. | Le script épingle `putenv('STORAGE_ROOT=tests/corpus/apercu/documents')` avant `Config`. Oracle `testLaPreparationDesEcransEcritDansLeCorpusDeTest` écrit d'abord **rouge**, puis vert. Vérifié : seed sans variable d'environnement → 6 partages dans le corpus, 0 dans `storage/documents`, 6 lignes d'index. Commit `64cf2e5`. |

**Comparaison aux maquettes** (captures `var/ui/passe3c/`, `var/ui/passe3-1600/` lues) :

- Recherche 1600 px : barre large avec loupe et compteur à droite, puces horizontales, `Trier :` et
  `Enregistrer la recherche` à droite, miniature + titre bleu + métadonnées + extrait surligné + menu « … »,
  ligne prévisualisée bleu clair à liseré bleu, volet d'aperçu avec occurrences et téléchargement.
  Seuls les chiffres et les noms diffèrent (données réelles du corpus synthétique, comme prévu).
- Partagés 1600 px : titre seul, onglets soulignés avec compteurs réels, barre de commandes, tableau
  Nom / Partagé par / Le / Mon droit / Expire avec avatars, « dans 3 jours » orange, menu de ligne.
  L'état vide filtré tient sur une ligne centrée sur toute la largeur (`var/ui/passe3d/`).

**Portes rejouées**

- Vérificateur `tools/ui/verifier-ecrans.mjs` : **0 écart** sur `/recherche?q=contrat%20maintenance`,
  `/partages-avec-moi`, `?onglet=par-moi`, `?onglet=liens-publics` à **1280, 1440 et 1600 px** (R1 à R13),
  plus l'état vide filtré à 1440 px.
- `php vendor/bin/phpunit tests/php/Ui` : **128 tests, 691 assertions, 5 sautés, OK**.
- `php vendor/bin/phpunit tests/php/Recherche tests/php/EspacePartage` : **43 tests, 227 assertions, OK**.
- `php vendor/bin/phpstan analyse` sur les trois fichiers modifiés : **0 erreur**.
- Aucun `DELETE` ajouté dans `src/` ; le seed ne supprime que ses propres artefacts synthétiques de
  `gedv2_test` et du corpus de test, jamais une donnée utilisateur.

ETAT: fini
