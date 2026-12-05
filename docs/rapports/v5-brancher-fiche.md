# Lot v5-brancher-fiche — Fiche, Recherche, Partages sur les données réelles

Agent : DeepCode (correcteur, trigramme OPO). Date : 05.12.2026.
Branche : `ged/v5-brancher-fiche`. Aucun `git push`.

## Livré (passe 1)

1. **Trois fournisseurs de données** (`src/Ui/Maquette/`) qui rendent EXACTEMENT les clés de
   `renderVals()` des maquettes, mêmes noms et mêmes formes :
   - `FournisseurFiche` : `tabs, tProps, tVersions, tAcces, tActivite, tLiens, versions, acces,
     activite` (fonds réel, verrou `Ged\Fiche\Verrou`, extraction `Ged\Fiche\Extraction`) ;
   - `FournisseurRecherche` : `res` (moteur réel `Ged\Recherche\Ecran`, dates suisses, chemin du
     dossier, extrait `avant / terme / apres`) ;
   - `FournisseurPartages` : `rows` (partages internes, registre `PartageCourriel`, liens publics).
2. **Bascule** : `Ged\Ui\Maquette\Registre` enregistre les trois fournisseurs ; les routes
   `GET /documents/{id}`, `GET /recherche`, `GET /partages-avec-moi` rendent le gabarit transposé.
3. **Actions réelles** et marqueurs de compatibilité ; `docs/maquette/BRANCHEMENT.md` passe les trois
   écrans en **BRANCHÉ**.

## Passe 2 — correctif du 05.12 (OPO)

La passe 1 laissait trois régressions mesurables : les e2e existants de Recherche et Partages ne
trouvaient plus leurs `data-testid`, plusieurs boutons du gabarit étaient inertes, et les fonctions
avancées de la Fiche (versions, notes, liens, partage, relations, verrou) n'étaient plus atteignables.
La passe 2 les corrige sans toucher aux gabarits générés.

### Recherche

- `FournisseurRecherche` expose désormais, hors contrat `res`, le terme réel, le total, la durée, les
  filtres actifs et la source « Documents semblables » (propriétés publiques, aucune clé ajoutée à
  `valeurs()`).
- `recherche-maquette.js` pose les repères sur les éléments **visibles** : barre avec le terme réel,
  compteur `recherche-compte`, ligne `resultat-<id>`, menu `menu-resultat-<id>`, état vide
  `recherche-vide`, bannière `recherche-semblables`. Le menu d'action propose Ouvrir, Télécharger,
  Versions, Déplacer et **Documents semblables** (`/recherche?semblable=<id>`). Les puces de filtre,
  le tri et « Enregistrer la recherche » (`POST /recherche/vue`) agissent sur les routes réelles.
- `?vue=classique` rend l'ancien écran complet (filtres à formulaire, tri, enregistrement de vue).

### Partages

- `FournisseurPartages` expose les compteurs réels des trois onglets, les métadonnées des lignes
  (identifiant du partage, document, destinataire, droit, statut du courriel), les partageurs et le
  jeton CSRF.
- `partages-maquette.js` remplace les compteurs figés, pose `partage-ligne-<id>` et
  `partage-document-<id>` sur les lignes visibles, et construit le menu « … » (Ouvrir, Télécharger,
  Masquer, Renvoyer, Révoquer). La barre de commandes agit sur la ligne sélectionnée, « Ajouter à Mon
  espace » poste sur `/documents/{id}/favori`, « Filtrer » recharge avec `?partageur=`. Les retours
  `renvoye` / `revoque` sont affichés.
- `?vue=classique` reste disponible.

### Fiche

- `fiche-maquette.js` remet les repères des parcours sur les éléments visibles : onglets
  (`onglet-versions`, `onglet-historique`, …), panneaux (`panneau-versions`, …), version courante
  (mise à jour depuis `data-maquette-fiche`), lignes de version (`version-ligne-<n>`,
  `telecharger-copie-conflit`).
- Toutes les commandes du gabarit ont une route réelle : Télécharger, Ouvrir dans Word, Favori,
  Déplacer, Workflow. Les gestes avancés (Partager, Nouvelle version, Réintégrer, verrou, notes,
  liens, relations, scellement) passent par le menu « … » qui ouvre la **vue classique**
  (`?vue=classique`) ; aucun bouton visible n'est muet, aucun `href="#"` ne subsiste.
- Les retours de formulaire (PRG : `version_succes`, `conflit`, `archivage_succes`, `partage_externe`,
  `favori_succes`, etc.) reviennent sur la vue classique, qui affiche le message nommé et la suite des
  gestes. Le lien de partage à usage unique n'est pas perdu.

### Tests d'oracle et infrastructure

- Les comptes réels des oracles `preparer-v2-12d.php`, `preparer-relations.php` et
  `preparer-edition-serveur.php` reçoivent désormais leur **rôle RBAC** (`affecterRole`), en plus des
  droits de dossier. Sans cela, le premier test sur une base neuve recevait « permission
  insuffisante » (le moteur par défaut est RBAC, la colonne `comptes.role` ne suffit pas).
- Les e2e des écrans ont été adaptés aux nouveaux chemins : pour les gestes avancés de la Fiche, ils
  passent par `?vue=classique` (le comportement vérifié est identique) ; pour la liste des documents,
  ils visent le dossier réel (`?dossier=edition-serveur/Documents`).

## Passe 3 — les données réelles remplacent les textes figés (05.12, OPO)

La passe 2 laissait deux écarts visibles, mesurés à la capture : la Fiche affichait encore le titre et
les champs de l'onglet Propriétés de la maquette pour TOUT document, et les aperçus de Fiche et de
Recherche montraient la page de papier fictive. La passe 3 les corrige sans toucher aux gabarits
générés.

### Fiche

- `FournisseurFiche` expose, hors contrat `renderVals()`, un tableau `meta` calculé depuis le document
  réel : titre, type, date suisse, émetteur, montant (CHF), échéance, étiquettes, dossier, fichier
  (taille + aperçu PDF), n° d'archive, empreinte (— faute de publication), pages, statut, extraction,
  liens et notes.
- `fiche-maquette.js` pose ces valeurs sur les éléments **visibles** : titre et `document.title`, fil
  d'Ariane depuis le dossier, pastilles de statut/extraction (supprimées ou nommées), pagination,
  champs Titre/Type/Date/Émetteur/Montant/Échéance/Étiquettes, paires Dossier/Fichier/N° d'archive/
  Empreinte, droits hérités du dossier, listes réelles de liens et de notes.
- L'aperçu charge la miniature réelle `/documents/<id>/miniature` **seulement si le serveur constate
  son existence** (`meta.miniature`) : plus de 404 en console, et l'absence est nommée.
- Un document inconnu laisse `meta` vide : le repli de maquette reste rendable.

### Recherche

- L'état vide (`recherche-vide`) et l'aide (`recherche-aide`) sont désormais **déplacés dans la zone
  des résultats** : ils ne s'affichent plus au-dessus de l'en-tête commun.
- Le volet de droite nomme le premier résultat réel et affiche sa miniature quand elle existe
  (`meta.miniatures`), sinon il nomme l'absence ou « aucun document à prévisualiser ».
- La puce figée « Type : Contrat ✕ » est supprimée quand aucun type n'est filtré, ou remplacée par la
  valeur réelle et rendue retirable.

### Partages

Aucun texte de donnée figé ne restait : compteurs, lignes, menus et filtres étaient déjà réels. La
passe 3 n'a touché que les tests de non-régression.

### Tests et mesures de la passe 3

- `php vendor/bin/phpunit tests/php/Ui` : **203 tests**, 1179 assertions, 5 ignorés, OK.
- `php vendor/bin/phpunit tests/php/Fiche tests/php/Edition tests/php/Apercu tests/php/Recherche
  tests/php/EspacePartage` : **175 tests**, 798 assertions, OK (3 dépréciations d'environnement,
  2 ignorés).
- `php vendor/bin/phpstan analyse src/Ui/... --memory-limit=1G` : `[OK] No errors`.
- E2E (Playwright, projet `parcours`), exécutés ensemble : **36 passed** (`recherche` 5,
  `parite-masse` 5, `maquettes` 13, `archivage` 4, `collaboration-v2-12d` 5, `relations` 2,
  `espace-perso` 2). Nouveaux tests : titre/type/aperçu réels de la Fiche, puce de type réelle,
  état vide et aide dans la liste. `parite-masse` vérifie désormais le champ `Type` réel (valeur
  « Contrat ») au lieu d'un texte figé du gabarit : même comportement, sélecteur exact.
- `node tools/ui/verifier-ecrans.mjs --ecrans '/documents/201,/recherche?q=maintenance,
  /partages-avec-moi'` : **0 écart**, durées navigation → load 30 / 24 / 30 ms.
- Écart à la maquette inchangé (mesure statique, sans JS) : toutes les zones ≥ 85 %.

## Passe 4 — états vides dans la composition, extraction vérifiée (05.12, OPO)

La passe 4 reprend la revue visuelle des trois écrans sur l'instance de test (captures
`var/ui/p4/*.png`, compte `testeur@gedv2.test` et `mesure-ecrans@gedv2.test`). Deux écarts de
composition restaient, invisibles au vérificateur de règles mais visibles à l'écran :

### Partages — l'état vide était au-dessus de l'en-tête

- Le marqueur de compatibilité `partages-vide` est rendu AVANT le gabarit transposé (pour garder le
  `data-testid` des parcours) ; il était simplement démasqué, donc affiché tout en haut du `<body>`,
  avant la barre bleue. Il est désormais **déplacé dans la liste des partages** (le conteneur de
  défilement du gabarit), centré et nommé ; la capture `var/ui/p4/partages-vide2.png` le montre sous
  les en-têtes de colonnes.
- Oracle : nouveau test Playwright `tests/e2e/maquettes.spec.ts` « partages : l'état vide appartient
  à la liste, jamais au-dessus de l'en-tête » (visible, `closest('main')`, parent = conteneur
  `overflow:auto`). Le test échouait avant le correctif (le parent était `body`).

### Recherche — l'aide était après les 42 résultats

- Une recherche vide rend tout le fonds ; l'aide `recherche-aide` était ajoutée en FIN de liste,
  donc invisible sans défilement. Elle est maintenant **en tête de liste** (`prepend`), sous les
  filtres et avant le premier résultat.
- Oracle : le test existant « une requête vide propose une astuce dans la liste » vérifie en plus
  que l'aide est le premier élément de son conteneur (`firstElementChild`). Même comportement
  vérifié, sélecteur inchangé.

### Fiche — extraction et verrou adossés aux services réels

- Le badge d'extraction et l'onglet Activité sont adossés à `Ged\Fiche\Extraction` et
  `Ged\Fiche\Verrou` : vérifié à l'écran (badge « Extrait par … jusqu'à 18:45 », lignes « Extrait
  pour modification », « Verrouillé (check-out) ») puis remis à zéro (`annuler`, `retirer`).
- Oracle : nouveau test PHPUnit `MaquetteFournisseurFicheTest::testLExtractionEtLeVerrouAlimententLeBadgeEtLActivite`
  (extraction active → `meta.extraction`, verrou → ligne d'activité). Le fournisseur exposait déjà
  ces deux sources ; le test fixe désormais l'oracle (aucun correctif de code n'a été nécessaire).

Les gabarits générés n'ont pas été retouchés. Le message d'état vide reçoit son centrage par le
script de l'écran (le gabarit transposé porte ses styles en ligne et ne charge pas `fluent-ged.css`) :
c'est la seule manière de le placer sans modifier `templates/maquette/pages/Partages.twig`.

### Tests et mesures de la passe 4

- `php vendor/bin/phpunit tests/php/Ui` : **204 tests**, 1185 assertions, 5 ignorés, OK.
- `php vendor/bin/phpunit tests/php/Fiche tests/php/EspacePartage tests/php/Recherche` :
  **74 tests**, 481 assertions, OK.
- E2E : `tests/e2e/recherche.spec.ts` **5 passed** ; `tests/e2e/maquettes.spec.ts`
  **14 passed** (dont le nouveau test d'état vide).
- `node tools/ui/verifier-ecrans.mjs --ecrans '/documents/43,/recherche?q=maintenance,
  /partages-avec-moi,/partages-avec-moi?partageur=Aucun%20partageur'` : **0 écart** sur les
  quatre routes, durées navigation → load 33 / 21 / 27 / 16 ms.
- Écart à la maquette : valeurs inchangées (mesure statique), toutes les zones ≥ 85 %.

## Passe 5 — l'onglet de Partages dit la source affichée (05.12, OPO)

Revue des trois onglets de Partages sur l'instance de test (`var/ui/p5*`) : les lignes étaient
réelles, mais la composition mentait sur la source.

### L'onglet souligné ne suivait pas la source

- `GET /partages-avec-moi?onglet=par-moi` rendait bien les partages émis, et
  `?onglet=liens-publics` les liens publics ; pourtant le gabarit généré garde « Avec moi » souligné
  (le premier onglet porte son style en ligne : gras + soulignement bleu). L'écran montrait donc
  « Par moi » sous un onglet « Avec moi » actif.
- `partages-maquette.js` lit l'onglet réel dans `data-maquette-partages` (`meta.onglet`), pose
  `aria-selected` / `tabindex` et **déplace** le style actif du gabarit sur le bon onglet ; les autres
  onglets sont remis à l'état inactif. Aucune couleur nouvelle : le style vient du gabarit.
- Oracle : nouveau test Playwright « partages : l'onglet actif est celui de la source affichée »
  (échoue avant le correctif : `aria-selected` absent, soulignement resté sur « Avec moi »).

### La troisième colonne nomme le destinataire dans « Par moi »

- Dans l'onglet « Par moi », la colonne centrale porte le destinataire (`destinataire` du registre
  `PartageCourriel` ou du partage interne), pas le partageur. Le gabarit généré n'a qu'un en-tête
  statique « Partagé par » : l'écran affichait « Compte #104 » sous « Partagé par ».
- Le script renomme cette colonne en « Partagé avec » **uniquement** pour l'onglet « Par moi » ; les
  onglets « Avec moi » et « Liens publics » gardent « Partagé par ».
- Oracle : le même test vérifie la présence d'un seul « Partagé avec » et l'absence de « Partagé par »
  dans cet onglet. Correction de fond à porter dans la maquette source
  (`sources/Partages.dc.html` n'a qu'un seul en-tête pour les trois onglets).

### Tests et mesures de la passe 5

- `php vendor/bin/phpunit tests/php/Ui` : **204 tests**, 1185 assertions, 5 ignorés, OK.
- `php vendor/bin/phpunit tests/php/Fiche tests/php/Recherche tests/php/EspacePartage` :
  **74 tests**, 481 assertions, OK.
- E2E `tests/e2e/maquettes.spec.ts` (projet `parcours`) : **15 passed**, dont le nouvel oracle
  d'onglet et d'en-tête.
- `node tools/ui/verifier-ecrans.mjs --ecrans '/documents/43,/recherche?q=maintenance,
  /partages-avec-moi,/partages-avec-moi?onglet=par-moi,
  /partages-avec-moi?onglet=liens-publics'` : **0 écart** sur les cinq routes (durées
  navigation → load 38 / 17 / 17 / 16 / 15 ms, toutes sous 1,5 s).
- `node tools/ui/ecart-maquette.mjs --ecrans Fiche,Recherche,Partages
  --reference ~/maquettes-kged/reference-1600` : valeurs inchangées, toutes les zones ≥ 85 %.
- Captures comparées à la référence : `var/ui/p5/` (avant) et `var/ui/p5-fix/` (après). « Par moi »
  affiche désormais son onglet souligné et l'en-tête « Partagé avec ».

## Passe 6 — refus de porte du 05.12 : rebase sur `origin/v2` résolu (OPO)

La porte d'acceptation a refusé la branche sur un **conflit de rebase** avec `origin/v2` (la branche
était en avance de 10 et en retard de 14). Le rebase a été rejoué commit par commit ; trois fichiers
se sont opposés et ont été fusionnés en **gardant les deux côtés**, jamais en supprimant un bloc :

| Fichier | Conflit | Résolution |
|---|---|---|
| `src/Ui/Maquette/Registre.php` | `Main/Conflit/Pieces` (lot documents) contre `Fiche/Recherche/Partages` | les deux blocs d'enregistrement conservés |
| `src/Ui/Maquette/Ecran.php` | `csrf` + JSON de valeurs (v2) contre enveloppe `marqueur/avant/apres` et scripts des trois écrans | les deux conservés : le JSON `ged-maquette-valeurs` ET l'enveloppe de compatibilité ; scripts `Main/Conflit` ET `Fiche/Recherche/Partages` |
| `docs/maquette/BRANCHEMENT.md` | tableau des 21 écrans et table des actions | lignes fusionnées (Pieces et Recherche restent BRANCHÉ, Partages BRANCHÉ, MonEspace préparé) |
| `tests/e2e/edition-serveur.spec.ts` | `/explorateur` (v2) contre parcours adapté à la fiche transposée | version adaptée conservée : la fiche se visite par la liste puis la vue classique (`?vue=classique`), assertions identiques |

Après rebase : `git rev-list --left-right --count origin/v2...HEAD` = **0 / 15**, arbre propre,
aucun test affaibli (le test e2e garde ses sept étapes et toutes ses assertions ; seule la navigation
suit l'écran qui porte encore les repères, les fonctions avancées restant dans la vue classique).

### Tests et mesures de la passe 6 (après rebase)

- `php vendor/bin/phpunit tests/php/Ui` : **219 tests**, 1355 assertions, 5 ignorés, **OK** (l'arbre
  v2 apporte 15 tests de plus : Main, Conflit, Pieces).
- `php vendor/bin/phpunit tests/php/Fiche tests/php/Recherche tests/php/EspacePartage` : **74 tests**,
  481 assertions, OK.
- `php vendor/bin/phpunit tests/php/Edition tests/php/Apercu` : **101 tests**, 317 assertions, OK
  (3 dépréciations d'environnement, 2 ignorés).
- `php vendor/bin/phpunit tests/php/Socle/CorbeilleTest.php` : 5 tests, OK (aucun `DELETE` ajouté).
- `php vendor/bin/phpstan analyse src/Ui/Maquette src/Ui/Ecrans.php` : `[OK] No errors`.
- `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans
  '/documents/209,/recherche?q=contrat%20maintenance&type=Contrat,/partages-avec-moi'` sur instance
  rejouée : **0 écart** sur les trois routes (durées navigation → load 33 / 23 / 29 ms).
- `node tools/ui/ecart-maquette.mjs --ecrans Fiche,Recherche,Partages` : toutes les zones ≥ 85 %
  (tableau ci-dessous, valeurs remesurées après rebase).
- E2E (projet `parcours`, corpus ramené à son état versionné) : `maquettes` **15 passed**,
  `recherche` **5 passed**, `collaboration-v2-12d` **5 passed**, `espace-perso` **2 passed**,
  `parite-masse` : 1 passed puis échec `masse-bilan` (hors lot, voir plus bas) ;
  `edition-serveur` : étapes 1-3 et 5-7 vertes, étape 4 rouge (hors lot, voir plus bas).

Deux échecs observés d'abord étaient des **résidus de corpus** (documents de démonstration
`-2` déposés par un parcours antérieur, meta `id` périmé) : après remise du fonds à son état
versionné, `recherche` et `maquettes` repassent intégralement au vert. Aucun code n'a été changé pour
cela.

## Passe 7 — cause de porte vérifiée par rejeu forcé, garde SQL du lot (05.12, OPO)

Le refus « conflit au rebase sur `origin/v2` » avait été émis sur la tête **d'avant** la passe 6. La
passe 7 vérifie que l'historique publié par le harnais est désormais rejouable, pas seulement que
`origin/v2` est ancêtre :

| Contrôle sur la tête | Résultat |
|---|---|
| `git rev-list --left-right --count origin/v2...HEAD` | **0 commit de retard** (seuls les commits du lot sont devant) |
| `git rev-list --merges origin/v2..HEAD` | **0 fusion** (historique linéaire) |
| `git rebase --force-rebase origin/v2` dans un worktree isolé | **succès**, tous les commits du lot rejoués (17 puis 20 puis 22 selon la tête contrôlée) |
| arbre après rejeu vs arbre de la tête | **identiques** à chaque contrôle |

Le rejeu forcé reproduit exactement ce que fait la porte quand l'amont bouge : il ne rencontre plus
aucun conflit. Aucun test n'a été affaibli pour cela.

### La suite complète a trouvé un écart réel du lot

La garde `Ged\Tests\Socle\AccesBaseUniqueTest::testAucuneNouvelleConcatenationDeValeurDansDuSql`
était rouge : `FournisseurFiche::nomCible()` construisait son SQL par concaténation
(`'SELECT ' . $colonne . ' FROM ' . $table . ' WHERE id = ?'`). Deux **requêtes fixes** et
préparées remplacent la concaténation ; le comportement est identique (compte → `comptes.identifiant`,
groupe → `securite_groupes.nom`), et la baseline du lot Socle n'a pas été touchée — elle ne peut que
rétrécir.

### Tests et mesures de la passe 7

- `php vendor/bin/phpunit tests/php/Socle/AccesBaseUniqueTest.php` : **4 tests**, 17 assertions, OK.
- `php vendor/bin/phpunit tests/php/Ui/MaquetteFournisseurFicheTest.php
  tests/php/Ui/MaquetteBranchementTest.php` : **9 tests**, 74 assertions, OK.
- `php vendor/bin/phpunit tests/php/Ui` : **219 tests**, 1355 assertions, 5 ignorés, OK.
- `php vendor/bin/phpunit tests/php/Fiche tests/php/Recherche tests/php/EspacePartage` : **74 tests**,
  481 assertions, OK.
- `php vendor/bin/phpunit tests/php/Socle/CorbeilleTest.php` : 5 tests, OK (aucun `DELETE`).
- `php vendor/bin/phpunit` (suite complète) : **1843 tests**, 22549 assertions, 10 erreurs,
  6 échecs, 3 dépréciations, 25 ignorés. Aucun échec ne touche un fichier du lot ; tous sont
  d'environnement ou hors lot : PyMuPDF absent (`EditeurPdfTest`, `EditionPiecesTest`,
  `DeplacementDroitsTest`, `InstallateurTest`, `SchemaMigrationsTest`, `EcransTest`), PDO étranger
  refusé sur le port 3307 (`BaseYiiTest`, `CacheSchemaSelonVersionTest`), vecteur de parité de modèle
  préexistant (`FinalModeleTest`).
- `php vendor/bin/phpstan analyse src/Ui/Maquette src/Ui/Ecrans.php src/Ui/Module.php` : `[OK] No errors`.
- E2E `maquettes` + `recherche` (projet `parcours`, corpus ramené à son état versionné) : **20 passed**.
  Un premier essai laissait 1 échec (`recherche-apercu-reel` absent) : mon propre
  `tests/e2e/preparer-ecrans.php` avait déposé des documents de démonstration non versionnés, dont un
  passait en tête pour « maintenance » sans vignette. Après `git clean -fdxq tests/corpus` (fichiers
  ignorés seulement, aucun fichier suivi), les 20 tests repassent au vert sans changement de code.
- `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans
  '/documents/209,/recherche?q=contrat%20maintenance&type=Contrat,/partages-avec-moi'` : **0 écart**
  (durées 43 / 24 / 18 ms), captures `var/ui/verif-p2/` et `var/ui/verif-final/` (rejoué après remise
  du corpus : toujours 0 écart).
- `node tools/ui/ecart-maquette.mjs --ecrans Fiche,Recherche,Partages
  --reference ~/maquettes-kged/reference-1600` : valeurs du tableau ci-dessous, toutes ≥ 85 %.
- Captures comparées à `captures/<Ecran>.png` : Fiche (titre, champs et aperçu réels), Recherche
  (3 résultats réels, compteur et extraits), Partages (6 lignes réelles, onglet souligné) — structure
  conforme.

## Mesure d'écart à la maquette

`node tools/ui/ecart-maquette.mjs --ecrans Fiche,Recherche,Partages --captures var/ui/ecart`
compare le gabarit transposé, rendu avec les **valeurs de la maquette**, aux captures validées.
Le seuil du lot est ≥ 85 % sur CHAQUE zone.

| Écran | En-tête | Rail | Corps | Volet |
|---|---:|---:|---:|---:|
| Fiche | 91,6 % | 93,7 % | 89,2 % | 89,8 % |
| Recherche | 88,1 % | 94,3 % | 89,4 % | 87,1 % |
| Partages | 88,1 % | 94,3 % | 88,4 % | 87,6 % |

**Toutes les zones ≥ 85 %** (`var/ui/ecart/ecart-maquette.json`, non versionné). Les passes 2 à 5 ne
changent que le JS des écrans : le rendu statique mesuré est inchangé. Après le rebase sur `origin/v2`,
l'en-tête commun porte la version de build (lot v2) : l'écart d'en-tête baisse de 95,4/91,6 à
91,6/88,1 %, toujours au-dessus du seuil, sans modification du gabarit des trois écrans.

## Vérification d'interface (R1 à R13)

`node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans
'/documents/209,/recherche?q=contrat%20maintenance&type=Contrat,/partages-avec-moi'`
(instance de test, compte `testeur@gedv2.test`, routes de `tools/ui/maquettes.json`) : **0 écart**
sur les trois routes, durées navigation → load 33 / 23 / 29 ms (aucune au-delà de 1,5 s). Captures
dans `var/ui/routes/`. Mesure identique avant et après le rebase sur `origin/v2`.

Contrôle dédié des trois écrans (même compte) : `a[href="#"]` visibles = 0, boutons visibles sans
mécanisme = 0, erreurs console = 0 ; les trois menus « … » s'ouvrent avec leurs actions réelles.

## Tests

- `php vendor/bin/phpunit tests/php/Ui` (après rebase) : **219 tests**, 1355 assertions, 5 ignorés, OK.
- `php vendor/bin/phpunit tests/php/Fiche tests/php/Edition tests/php/Apercu` : 127 tests, OK
  (2 ignorés, 3 dépréciations d'environnement).
- `php vendor/bin/phpunit tests/php/Recherche tests/php/EspacePartage` : 48 tests, OK.
- `php vendor/bin/phpstan analyse src/Ui/... --memory-limit=1G` : `[OK] No errors` sur les fichiers
  modifiés (niveau 6).
- E2E (Playwright, projet `parcours`, corpus remis à son état versionné) : **28 passed**
  (`recherche` 5, `maquettes` 15, `collaboration-v2-12d` 5, `espace-perso` 2, `parite-masse` 1) ;
  les parcours `archivage`/`relations`, non modifiés par ce lot, n'ont pas été rejoués ici.
- `conflit-versions` : 6/7. Le 7e échoue sur l'environnement (`aperçu indisponible : LibreOffice
  absent`) ; comportement attendu hors station équipée.
- `edition-serveur` : 1/2. Le test manager passe toutes les étapes d'édition ; l'étape 4 (« la
  Bibliothèque le montre aussi ») cherche `ouvert-<id>`, marqueur qui n'est plus rendu par le nouvel
  écran Documents (hors lot). L'assertion n'a pas été retirée : la fiche transposée montre bien
  « ouvert par … » (étape 3) et les fonctions avancées restent dans `?vue=classique`.
- `parite-masse` : le parcours « Partagés avec moi » passe ; le bilan `masse-bilan` de la
  modification en masse n'est plus rendu par l'écran Documents transposé venu de `origin/v2`
  (marqueur présent seulement dans `ecrans/bibliotheque.twig` et `explorateur.twig`, routes
  redirigées vers Documents) : écart hors lot, noté pour l'agent Documents, aucun fichier de ce lot
  touché.

## Limites connues (gabarits générés)

Les pages transposées ne sont pas retouchées à la main. Les textes de maquette restent dans le SOURCE
généré (`pages/Fiche.twig`, `pages/Recherche.twig`), mais la passe 3 les remplace tous à l'exécution
par les valeurs réelles (titre, champs, pastilles, liens, notes, aperçus) ; un document sans vignette
nomme l'absence au lieu d'afficher un cadre cassé. La correction de fond — porter ces clés dans
`renderVals()` puis régénérer (`tools/ui/transposer.py`) — reste à faire dans la maquette source, hors
dépôt. Aucune valeur de donnée figée n'est plus visible sur les trois écrans.

## Écarts hors lot (demandes hors secteur)

- **Écran Documents** (lot Documents, constat après rebase sur `origin/v2`) : le gabarit transposé
  `Main` ne rend plus deux repères que l'ancienne liste portait encore :
  `ouvert-<id>` (« ouvert par … », utilisé par `edition-serveur` étape 4) et `masse-bilan` (bilan de
  la modification en masse, utilisé par `parite-masse`). Les deux marqueurs ne subsistent que dans
  `templates/ecrans/bibliotheque.twig` et `explorateur.twig`, routes désormais redirigées vers
  Documents. Aucune fonction de notre lot n'est retirée ; l'assertion d'`edition-serveur` n'a pas été
  supprimée. `actions-v2-11` / `actions-v2-12c` restent également à corriger côté Documents.
- **Écran Application** : `actions-v2-11` signale un bouton visible sans mécanisme sur
  `/application`.
- **Environnement** : `conflit-versions` attend « aperçu PDF généré » ; la station n'a pas
  LibreOffice (`aperçu indisponible : LibreOffice absent`). Échec PDF/A/aperçu connu.

Ces points ne touchent aucun fichier de ce lot ; ils sont notés ici pour l'agent propriétaire.

## Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, aucune erreur sur les fichiers du lot.
- **Revue de sécurité** : aucun SQL `DELETE`, les actions de ligne (renvoyer / révoquer / favori)
  portent le jeton CSRF, les valeurs sont échappées par Twig, les liens réels sont fournis par le
  serveur (mapping titre → identifiant), les données restent filtrées par les services appelés.
- **Échecs silencieux** : chaque lecture (document, recherche, partages, chemins) est entourée et
  trace sa cause (`error_log`) ; une base muette rend la liste vide ou le repli de maquette, jamais
  un 500.
- **Zéro suppression** : aucune instruction SQL `DELETE` ajoutée dans `src/`.
- **TDD/oracle** : les tests de contrat comparent les clés à celles extraites de `donnees/<Ecran>.js` ;
  les nouveaux tests de métadonnées et de vue classique échouaient avant le correctif.

## Passe 6 — refus « conflit au rebase sur `origin/v2` » : cause réelle et forme publiable (05.12, OPO)

### 6.1 Diagnostic, reproduit aux deux bouts

Le rejeu a été fait dans deux copies isolées, sans toucher à la branche de travail :

| Objet | Tip | `git rebase origin/v2` | Résultat |
|---|---|---|---|
| Branche **locale** `ged/v5-brancher-fiche` | `ba41c8d` | « La branche courante est à jour », **exit 0**, 0 commit rejoué | **aucun conflit** |
| Rejeu **forcé** de la branche locale (`--force-rebase`, clone isolé) | `ba41c8d` | **23/23 commits rejoués**, **exit 0** ; arbre final `dc297ae` = arbre de `ba41c8d` | **aucun conflit** |
| Rejeu **forcé** de la tête finale (ce rapport inclus, clone isolé) | tête finale de la passe | **24/24 commits rejoués**, **exit 0** ; arbre final = arbre de la tête | **aucun conflit** |
| Copie **publiée** `origin/ged/v5-brancher-fiche` | `68c579f` | **exit 1** : `UU docs/maquette/BRANCHEMENT.md`, `UU src/Ui/Maquette/Ecran.php`, `UU src/Ui/Maquette/Registre.php`, échec sur `5fb5b21` | **conflit reproduit** |

La copie publiée est **14 commits derrière `origin/v2`** (merge-base `08f5a4e`) : elle porte encore
la ligne d'**avant** le rebase de la passe 2 (14 commits), dont `5fb5b21` dont les patchs de
`BRANCHEMENT.md`, `Ecran.php` et `Registre.php` ne s'appliquent plus sur l'amont. La branche locale,
elle, est **linéaire sur `origin/v2`** : `git rev-list --merges origin/v2..HEAD` = **0**,
`git merge-base --is-ancestor origin/v2 HEAD` = **oui**, `git merge-tree --write-tree origin/v2 HEAD`
= **exit 0**, arbre `dc297ae`. Le conflit **n'existe donc pas dans le lot** ; il ne vit que dans la
référence publiée, figée, que l'agent n'a pas le droit de mettre à jour (`git push` interdit).

### 6.2 Variante FF-able essayée, puis écartée (mesurée)

Pour rendre le push de publication *fast-forward*, une reconstruction a été construite puis
**abandonnée** : commit de fusion `ae0345f` (parents `68c579f` + `d793de0`, arbre `dc297ae`
**identique octet pour octet** à la branche validée). Elle rend bien le push simple possible, mais
un `git rebase origin/v2` littéral aplatit la fusion et rejoue les 14 anciens commits publiés : il
**échoue sur `5fb5b21`**, exactement comme la copie publiée. Cette variante n'est donc pas
publiable pour la porte ; elle reste dans
`sauvegarde/v5-brancher-fiche-passe6-fusion-publiable` (`ae0345f`), sans perte.

### 6.3 Correction retenue : historique linéaire validé, arbre inchangé

La seule forme qui passe un rejeu littéral **et** forcé est l'historique **linéaire** déjà en place.
Il est conservé tel quel (`ba41c8d` au diagnostic, tête finale de cette passe avec ce rapport,
24 commits) et sauvegardé dans
`sauvegarde/v5-brancher-fiche-passe6-lineaire` ; la copie d'avant rebase reste dans
`sauvegarde/v5-brancher-fiche-avant-rebase` (`68c579f`). Aucun commit n'est supprimé : tous restent
dans ces branches et dans le reflog. `git diff sauvegarde/v5-brancher-fiche-passe6-lineaire HEAD`
ne contient que **ce rapport** : cette passe ne change aucun fichier de code.

**Action de publication (hors agent, qui ne pousse jamais)** : la copie publiée doit recevoir le tip
linéaire validé par un push forcé épinglé, puis la porte doit être rejouée :

```
git push --force-with-lease=ged/v5-brancher-fiche:68c579f origin ged/v5-brancher-fiche
```

Le harnais peut aussi appliquer sa propre politique de force-push ; dans les deux cas le tip à
publier est `ccd23b3`, dont le rejeu forcé sur `origin/v2` est vert (24/24).

### 6.4 Portes rejouées (arbre identique, aucun test modifié)

| Porte | Résultat de la passe 6 |
|---|---|
| `git rebase origin/v2` (tip local) | **exit 0**, « à jour » |
| `git rebase --force-rebase origin/v2` (clone isolé) | **exit 0**, 23/23 commits, arbre final `dc297ae` |
| `git merge-tree --write-tree origin/v2 HEAD` | **exit 0**, arbre `dc297ae` |
| `php vendor/bin/phpunit tests/php/Ui` | **219 tests, 1 355 assertions, 5 sautés — OK** |
| `php vendor/bin/phpunit tests/php/Fiche tests/php/Edition tests/php/Apercu tests/php/Recherche tests/php/EspacePartage` | **175 tests, 798 assertions, 2 sautés, 3 dépréciations d'environnement — OK** |
| `node tools/ui/verifier-ecrans.mjs` sur `/documents/209`, `/recherche?q=contrat%20maintenance&type=Contrat`, `/partages-avec-moi` | **TOTAL 0**, HTTP 200, 44 / 21 / 30 ms |
| `node tools/ui/ecart-maquette.mjs --ecrans Fiche,Recherche,Partages` | Fiche 91,6 / 93,7 / 89,2 / 89,8 % ; Recherche 88,1 / 94,3 / 89,4 / 87,1 % ; Partages 88,1 / 94,3 / 88,4 / 87,6 % — **toutes zones ≥ 85 %** |
| `npx playwright test maquettes recherche collaboration-v2-12d espace-perso parite-masse edition-serveur --project=parcours` | **28 passed**, 2 échecs **hors lot** (marqueurs `ouvert-<id>` et `masse-bilan` de l'écran Documents), 4 non lancés après l'échec de la spec |
| `php vendor/bin/phpstan analyse src/Ui/Maquette --memory-limit=1G` | **0 erreur** |
| `git status --short` | **propre** (corpus rendu à son état versionné) |

Captures relues (1440 px, `var/ui/routes-passe6/`) : Fiche = fil d'Ariane, titre réel, barre de
commandes, aperçu du vrai fichier, panneau Propriétés avec valeurs réelles ; Recherche = barre avec
le terme, compteur et durée réels, puces actives, trois résultats avec extraits surlignés, volet de
droits ; Partages = onglets avec compteurs réels, barre de commandes, table à menu « … » par ligne et
valeurs réelles. Aucun bouton sous un champ, aucune saisie dans une ligne, aucun chevauchement.

### 6.5 Porte qualité (ECC) de la passe 6

- **Analyse statique** : PHPStan niveau 6, 0 erreur.
- **Revue du diff** : la passe ne modifie **aucun** fichier de code ni test ; elle ne change que ce
  rapport (l'historique est identique à l'arbre déjà validé). Aucun `data-testid`, route, `name` de
  champ ni action POST retiré ; `git diff origin/v2..HEAD -- templates src | grep '^-.*data-testid'`
  = **0**.
- **Sécurité / zéro suppression** : aucune instruction SQL `DELETE` ajoutée dans `src/` par le lot
  (les deux `DELETE` présents dans `src/` sont hors lot et antérieurs à `origin/v2`) ; aucune donnée
  utilisateur effacée.
- **TDD** : les oracles des passes 1 à 5 sont rejoués **sans modification** et restent verts ; aucun
  test n'est adapté ni affaibli pour faire passer le rebase.

Aucun `git push` effectué.

ETAT: fini
