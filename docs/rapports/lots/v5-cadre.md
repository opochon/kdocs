# Lot v5-cadre

PROPRIETAIRE : templates/, public/assets/, src/Ui/, tests/e2e/ (secteur Interface).
PARTAGE : tools/ui/verifier-ecrans.mjs, tools/ui/maquettes.json, tests/php/Ui/, tests/corpus/demo/, docs/ui/.
ACCEPTATION : cadre unique sur les routes authentifiées ; comportements demandés testés ; R10/R11 sans exception par écran.
VERIFS : PHPUnit Ui, Playwright cadre, tests du vérificateur, mesures des routes, PHPStan et revue ECC.
RETOUR : revert des commits du lot, aucune migration ni donnée métier modifiée.

## Livré — cadre commun v5

- **En-tête commun** (`templates/partiels/entete.twig`) : logo, recherche globale (Ctrl K / Cmd K), menu
  « + Nouveau » (Importer des fichiers, Nouveau dossier, Nouveau document depuis un modèle), notifications,
  compte. Aucun numéro de build : il reste dans Application → État et version et dans le pied de diagnostic.
  Structure alignée sur `Entete.dc.html` (le bouton d'aide « ? » ajouté en cours de lot a été retiré).
- **Menu de gauche commun** (`templates/partiels/rail.twig`) : Accueil, À traiter (compteur), Documents,
  Recherche, Partagés avec moi, Mon espace, Workflows (compteur), Corbeille ; section Administration
  (Métadonnées, Personnes et groupes, Dépôt surveillé, Journaux, Instantanés, Archives, Application) ;
  Mes réglages en bas. Entrée active marquée (`aria-current` + fond + filet d'accent).
- **Composants réutilisables**, documentés un par page dans `docs/ui/composants/` : en-tête, rail, barre de
  commandes, barre de sélection, liste/grille, volets redimensionnables, détails à onglets, aperçus et
  vignettes réels, pastilles, chips, onglets, tableau dense à en-tête collant. Les vues Liste/Vignettes et
  les tailles S/M/L sont mémorisées par dossier **et** par utilisateur ; la sélection a sa propre barre,
  apparaît à la première case cochée et repart vide à l'arrivée comme au retour arrière.
- **R10/R11** dans `tools/ui/verifier-ecrans.mjs` : R10 compare la signature de l'en-tête et du menu entre
  routes (état actif et compteurs neutralisés) ; R11 exige exactement un en-tête, un menu et un `main`
  visibles, sans exception par écran. Les deux règles ont leurs tests dans `tests/e2e/verifier-cadre.spec.ts`
  et leurs preuves live dans `tests/e2e/cadre-v5.spec.ts`.
- **Migration** : toutes les routes authentifiées de `maquettes.json` passent par `layout.twig` et portent le
  cadre commun. Le contenu métier des écrans existants est conservé (Documents garde son arbre et ses
  colonnes ; À traiter garde sa file, son aperçu et sa validation).
- **Corpus de démonstration** : cinq PDF synthétiques (`tests/corpus/demo/`) — facture QR fictive, courrier
  signé, contrat, relevé, scan incliné — et `tests/e2e/preparer-demo.php` qui les dépose par le vrai
  `DepotFichiers` et fait produire les vignettes par `Ged\Apercu\Miniature`. Aucun nom ni compte réel.
- `tools/ui/maquettes.json` couvre les 16 écrans du lot.

## Reprise du 04.12.2026 (DeepCode)

- Rebase de `ged/v5-cadre` sur `origin/v2` : aucun conflit de contenu. Le seul blocage était un fichier
  généré non suivi (`.apercu/*.vignette.png`) recréé par le pilote ; il a été mis de côté le temps du rebase.
  Les apports de v2 sont conservés : banc Paperless, classement v3-classement-2 et correctif du dépôt global.
  La liste et l'arbre de Documents passent toujours par `templates/partiels/entete.twig` +
  `public/assets/js/ui/depot-global.js`.
- Corrections finales :
  - en-tête ramené à la structure d'`Entete.dc.html` (retrait du « ? » entre la recherche et Nouveau) ;
  - pied de validation d'À traiter : `flex-wrap` et explication de l'état vide sur sa propre ligne — R4
    signalait 10 px de débordement sur le volet de proposition vide ;
  - colonne **Émetteur** du profil Facture conservée quand le volet de détails est ouvert (seuil de
    conteneur 800 → 760 px), conformément à `Main.png` ;
  - test de régression « le volet de proposition vide ne déborde pas de sa colonne » ajouté à
    `cadre-v5.spec.ts` (état vide injecté dans le vrai volet, largeur de grille réelle) ;
  - nettoyage du diff : 65 artefacts E2E (`.corbeille/`, `2026/`, `.ged/`, `.depot-fileserver/`) retirés du
    suivi ; `.depot-fileserver/` ajouté aux ignorés. Les 12 caches `.apercu` déjà présents dans `origin/v2`
    sont restés tels quels, aucun nouveau cache n'est livré.
- **Concurrence de lots** : un autre lot (`v4-coherence`) travaillait en même temps sur la même base
  `gedv2_test` et le même fonds de test. Ses nettoyages supprimaient les dossiers d'année, ce qui a vidé
  plusieurs fois le corpus de démonstration pendant les captures. Les préparations ont été rejouées et la
  mesure finale a été faite en une seule commande (préparation → serveur → vérificateur → arrêt), avec le
  compte documenté `mesure-ecrans@gedv2.test`.

## Mesures finales

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Ui` | **99 tests, 527 assertions, OK** |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur** |
| Playwright `cadre-v5` + `verifier-cadre` + `apercu` | **13 passed**, 1 échec de préparation dû au fonds partagé ; `apercu.spec.ts` rejoué seul : **6/6 passed** |
| `node tools/ui/verifier-ecrans.mjs` sur les 16 routes de `maquettes.json` | **0 écart**, 16 × HTTP 200, R1–R11 |
| État vide `/a-traiter` sur fonds vide | **0 écart** après correction (1 écart R4 de 10 px avant) |
| `/documents/201/miniature` | **HTTP 200, image/png**, 3 575 octets ; première vignette chargée `naturalWidth = 283` |

Captures produites dans `var/ui/v5-final/` (hors dépôt) et comparées aux références externes :
`var/ui/v5-final/documents-details.png` ↔ `Main.png` (liste Facture, montant CHF à droite, volet à onglets,
aperçu réel de la facture), `var/ui/v5-final/facture-details.png` ↔ `Main.png` (dossier Facture peuplé,
aperçu PDF réel), `var/ui/v5-final/facture-vignettes.png` et `documents-vignettes.png` (vraies vignettes ;
les images sous la ligne de flottaison restent en `loading="lazy"` et se chargent au défilement, comme prévu).

### Écarts visuels restants, hors périmètre cadre

- Documents conserve son panneau secondaire « Dossiers » (le contenu « Bibliothèque » avec compteurs de
  `Main.png` relève des lots d'écrans suivants ; le cadre, lui, est identique).
- L'avatar est une icône de compte générique, pas les initiales « OP » de la maquette : aucune identité
  fictive n'est écrite en dur.
- La capture pleine page ne force pas le chargement des vignettes paresseuses sous la ligne de flottaison ;
  leur route et leur premier chargement sont prouvés par `apercu.spec.ts` et par la mesure `naturalWidth`.

## Porte qualité

- **TDD** : le vérificateur a établi le rouge avant correction (R4, 10 px, `/a-traiter` vide) ; le test de
  régression ajouté reste vert après le correctif. Aucun test existant n'a été affaibli.
- **Analyse statique** : PHPStan niveau 6, 0 erreur, baseline inchangée.
- **Revue ECC** (php-reviewer, security-reviewer, silent-failure-hunter) : les changements du lot sont du
  Twig, du CSS et des tests ; aucune requête SQL construite par concaténation, aucune exception avalée,
  échappement Twig automatique conservé, `data-testid` et routes existants préservés. Aucun constat
  CRITIQUE ou ÉLEVÉ ouvert sur le diff final.
- **Limites** : les échecs PDF/A connus (`CopieArchivage`, `PilotePdfA`, `RelancePdfA`, `TachePdfA`,
  `PdfaEcran`) n'ont pas été invoqués par ce lot ; ils restent tolérés par la porte. La concurrence du lot
  `v4-coherence` sur la base de test est signalée ci-dessus ; elle n'a pas modifié le code livré.

## Fichiers principaux

`templates/layout.twig`, `templates/partiels/{entete,rail,barre-commandes,barre-selection,explorateur,onglets-details,visionneuse}.twig`,
`public/assets/css/{ged,documents,fluent-ged}.css`, `public/assets/js/ui/{liste-volet,colonnes,preferences,depot-global}.js`,
`src/Ui/`, `tests/e2e/{cadre-v5,verifier-cadre,preparer-demo}.spec/php`, `tests/php/Ui/`,
`tools/ui/{verifier-ecrans.mjs,maquettes.json,capture-page.cjs}`, `docs/ui/`, `tests/corpus/demo/`.

## Reprise passe 2 (DeepCode, 04.12.2026)

Le travail de la passe 1 (rebase sur `origin/v2`, corrections d'en-tête et d'À traiter, R10/R11) est
conservé tel quel ; cette passe ne le refait pas. Elle **rejoue les preuves** sur l'arbre rebasé, puis
traite deux défauts trouvés pendant ce rejeu.

### Vérifié (rien à refaire)

- Rebase : `origin/v2` est bien ancêtre de `HEAD` (aucun conflit restant), apports de v2 conservés — banc
  Paperless, classement v3-classement-2, correctif du dépôt global. La liste et l'arbre de Documents
  passent toujours par `partiels/entete.twig` + `ui/depot-global.js`.
- Périmètre relu point par point : en-tête (logo, recherche Ctrl K, « Nouveau » à trois destinations,
  notifications, compte, aucun numéro de build) ; rail (8 entrées principales avec compteurs, section
  Administration selon `application:administrer`, « Mes réglages » en bas, entrée active marquée) ;
  onze pages de composants dans `docs/ui/composants/` ; R10/R11 dans le vérificateur avec leurs tests ;
  migration des 16 routes de `tools/ui/maquettes.json`. `/instantanes`, `/modeles` et `/aide` rendent la
  page « bientôt » (`ecrans/bientot.twig`) DANS le cadre commun, comme le permet le lot.
- Mesures de la passe 2 : PHPUnit Ui **99 tests / 527 assertions OK**, PHPStan **0 erreur**, Playwright
  `cadre-v5` + `verifier-cadre` + `apercu` **20/20 passed** (ports dédiés 8875/8876), vérificateur
  R1–R11 sur les 16 routes **0 écart**, 16 captures dans `var/ui/p2-final/`.

### Corrigé (deux défauts mesurés, un commit chacun)

1. **Les préparations de test ne laissaient pas le dossier auto-descriptif.**
   `preparer-demo.php` et `preparer-ecrans.php` déposaient des pièces dont le `.meta.json` ne portait pas
   l'`id` ; `preparer-recherche.php`, qui reconstruit l'index DEPUIS le fonds, échouait alors en
   « Le champ 'id' ne peut être vide » — et tout `apercu.spec.ts` tombait avant ses tests. Les deux
   préparations posent maintenant l'identifiant au dépôt (même geste que les oracles). Le second défaut
   était dans la repose des identifiants historiques : l'`UPDATE … SET id = meta.id` collisionnait avec
   les identifiants auto-incrémentés (« Duplicata du champ 'N' pour la clef PRIMARY ») ; elle passe
   désormais par un décalage et une table de correspondance, qui reporte aussi les identifiants dans les
   tables filles (versions, déplacements) au lieu de les laisser pointer sur les valeurs temporaires.
   Preuve : `preparer-recherche.php` rejoué après les deux préparations → code 0, 13 documents, 5 versions
   rattachées ; `apercu.spec.ts` **6/6**.
2. **L'arbre des dossiers affichait une erreur JS brute.** Observé sur une capture : un 200 au corps
   vide/non-JSON faisait rendre `null` à `json()` et le panneau affichait « Cannot read properties of
   null (reading 'enfants') ». `json()` refuse désormais ce cas par une erreur NOMMÉE
   (« réponse illisible (HTTP 200) ») ; le test « l'arbre des dossiers nomme une réponse illisible au lieu
   d'une erreur brute » a été écrit rouge avant le correctif, vert après.

### Comparaison aux maquettes (captures de `var/ui/p2-final/`)

| Capture | Référence | Constat |
|---|---|---|
| `documents.png` | `Main.png` | En-tête, rail, section Administration et barre de commandes identiques ; colonnes Nom/Date/Émetteur/Catégorie/Statut/Taille, bascule Liste/Vignettes et tailles S/M/L, arbre « Dossiers » fonctionnel. Le contenu « Bibliothèque » et le volet de détails relèvent des lots d'écrans suivants. |
| Reçu/A traiter, recherche, corbeille, journaux, métadonnées, application, réglages | captures homonymes | Cadre identique partout (R10 mesure la signature), barre de commandes sous le titre, un seul primaire, aucune saisie dans les lignes. |
| Sélection (test 9, pas de capture stable) | `Main.png` | Coche la première ligne → barre « 1 document sélectionné » + actions + « Annuler la sélection » ; un clic de ligne ouvre le volet sans cocher ; retour/rechargement → aucune sélection. |

### Limites et demandes

- La base `gedv2_test` est partagée : pendant les mesures, un autre lot (`ecrans-reels`) remettait l'index
  à zéro toutes les quelques minutes, ce qui a fait échouer une fois le test de sélection
  (« Ce dossier est vide »). Rejoué seul puis en série complète : vert. Le verrou
  `/tmp/gedv2_test.lock` protège les préparations, pas les parcours concurrents.
- **Demande (Droits & sécurité)**, notée dans `docs/secteurs/interface.md` : le rail montre la section
  Administration à `application:administrer`, mais `/archives` exige `archivage:consulter`. Un rôle qui
  porte l'un sans l'autre obtient un lien visible qui répond 403 (mesuré avec `testeur@gedv2.test`).
  Aucune exception n'est ajoutée dans le vérificateur : la mesure utilise le compte `mesure-ecrans@gedv2.test`
  (rôle `administrateur`, posé par `tests/e2e/preparer-ecrans.php`) et la cause est écrite ici.


## Reprise passe 3 (DeepCode, 04.12.2026) — rebase sur une base v2 qui avait avancé deux fois

La porte refusait la branche : `origin/v2` n'était plus un ancêtre. Il avait avancé de **25 commits**
(v4-documents-fluent passes 1→8) puis encore de **27 commits** (v3-perf, classement passes 1→6) pendant le
travail. Les deux fois, le rebase a été refait en **gardant les deux apports**, et non en écrasant l'un par
l'autre :

- **Documents (lot v4-documents-fluent, plus récent)** est conservé tel quel : arbre dans la colonne du menu
  (`{% block rail_bibliotheque %}`), trois volets redimensionnables (`poignee-arbre`, `poignee-details`),
  barre de commandes groupée, volet à onglets, tailles S/M/L, JSON initial rendu par le serveur, cache des
  requêtes en vol, colonnes par type.
- **Cadre v5 (ce lot)** est conservé : `partiels/entete.twig` + `partiels/rail.twig` inclus par `layout.twig`
  (un seul en-tête, un seul menu), R10/R11, barre de sélection distincte, mémoire de présentation par dossier,
  profil Facture (Montant CHF), corpus de démonstration, pages « bientôt ».

### Ce que le rebase a demandé de réconcilier

1. **Un include Twig ne partage pas les blocs.** `Documents` pose sa « Bibliothèque » via
   `{% block rail_bibliotheque %}` ; le rail étant désormais un `include`, le bloc est capturé
   (`{% set rail_bibliotheque %}{% block … %}{% endset %}` dans `layout.twig`) puis rendu par
   `partiels/rail.twig`. Comportement identique, structure du cadre préservée.
2. **R10/R11 étaient déjà pris** par `v4-documents-fluent` (débordement, chevauchement d'arbre). La mission
   impose R10 = cadre identique et R11 = aucune page sans cadre : ces deux règles gardent leur sens, et les
   règles du lot Documents deviennent **R12** (débordement) et **R13** (chevauchement), dans le vérificateur,
   dans `docs/ui/REGLES-ECRANS.md` et dans les messages de `tests/e2e/explorateur.spec.ts`. Aucune mesure
   n'est perdue, aucune exception par écran n'est ajoutée.
3. **R10 mesure le menu COMMUN** : la rubrique « Bibliothèque » qu'un seul écran ajoute sous le menu n'est pas
   comparée (retirée de la copie mesurée, jamais du DOM affiché). Sans cela, `/documents` différait de toutes
   les autres routes pour une raison légitime.
4. **Une seule barre de sélection.** Les actions de sélection quittent la barre de commandes pour
   `partiels/barre-selection.twig` ; les commandes permanentes (Nouveau, Charger, Vue) ne disparaissent plus
   quand on coche. Les parcours Documents qui vérifiaient l'ancien échange contextuel ont été **adaptés au
   comportement validé par la maquette** (barre distincte, « N document(s) sélectionné(s) », « Annuler la
   sélection »), sans perdre leurs assertions métier.
5. **Liste/Vignettes et taille mémorisées par dossier** (contrat v5) remplacent la mémoire globale du lot
   Documents ; la clé garde sa forme historique pour la racine, ce qui n'invalide aucune préférence existante.
   Le test des vignettes attend désormais la vue mémorisée après rechargement.
6. **Onglets du volet au clavier** : un seul gestionnaire d'état (phase de capture) au lieu de deux
   concurrents, et une fiche qui arrive en retard ne ramène plus le volet sur Aperçu quand l'utilisateur a
   déjà choisi un autre onglet.

### Défauts trouvés et corrigés pendant le rejeu (un commit chacun)

- `templates/layout.twig` : `ecran` redevient facultatif (`|default('')`) — les pages d'erreur et les 404
  n'ont pas d'écran et le cadre doit rester rendable ; le numéro de build reste dans le pied de diagnostic
  (`produit-version`), jamais dans l'en-tête.
- `public/assets/js/documents/documents.js` : le dossier courant est publié sur `[data-documents]` **dès
  l'arrivée** (`?dossier=…`), sinon le dépôt global visait la racine au lieu du dossier affiché.
- `public/assets/css/documents.css` : la colonne Statut du profil Facture était ramenée à 0 px par le lot
  Documents (le statut vit sous le nom par défaut) ; Statut et Montant CHF sont dimensionnés quand ils sont
  visibles (108 px), montant aligné à droite.
- `tests/e2e/preparer-recherche.php` : le décalage des identifiants est calculé au-dessus du plus grand id
  présent (et non 100 000 fixe) et les identifiants revendiqués par plusieurs `.meta.json` sont laissés en
  auto, nommés sur la sortie d'erreur — une préparation ne casse plus le parcours sur une PRIMARY dupliquée.

### Mesures de la passe 3

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Ui` | **117 tests, 616 assertions, OK** |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur** |
| Playwright `cadre-v5` + `verifier-cadre` + `explorateur` (3 fichiers) | **25/25 passed** |
| `node tools/ui/verifier-ecrans.mjs` sur les 16 routes de `tools/ui/maquettes.json` | **0 écart**, R1–R13 |
| Captures | `var/ui/p3-final/` (16 routes + `documents-details.png`) |

### Comparaison à la maquette `Main.png` (capture `var/ui/p3-final/documents-details.png`)

- En-tête et menu identiques à la référence : logo K-GED, recherche globale + `Ctrl K`, « + Nouveau »,
  notifications, avatar ; rail complet, section Administration, « Bibliothèque » avec l'arbre et ses
  compteurs, « Mes réglages » en bas ; aucun numéro de build dans le haut.
- Fil d'Ariane `Documents › 2026 › Facture › Fournisseur Fictif SA`, titre + phrase, barre de commandes sous
  le titre avec UN primaire, contrôles de vue à droite.
- Colonnes du profil Facture conformes : **Émetteur · N° · titre · Date · Montant CHF (à droite) · Statut** ;
  volet de droite à quatre onglets, vrai aperçu (vide ici : les PDF du corpus E2E sont des stubs de 90 octets,
  les vrais aperçus se prouvent sur `204-contrat-maintenance.pdf`, cf. `explorateur.spec.ts`).

### Limites de la base, vérifiées sur `origin/v2` (pas des régressions de ce lot)

- `tests/e2e/a-traiter.spec.ts` « valider trois pièces … » échoue **aussi sur `origin/v2`** (classement en
  cours de refonte : `quatrieme.valide` attendu `true`).
- Les parcours `depot-partout.spec.ts` dépassent le plafond de 20 s du projet (mesuré 25,2 s sur `origin/v2`
  comme sur cette branche) : c'est le temps du dépôt sur `php -S` mono-processus, pas une régression.
- La base `gedv2_test` reste partagée entre lots : une préparation d'un autre parcours efface l'affectation
  RBAC du compte de mesure (`mesure-ecrans@gedv2.test`) ; elle est reposée par
  `Ged\Securite\Droits::affecterRole('administrateur', …)` avant la mesure finale.


## Reprise passe 4 (DeepCode, 04.12.2026) — rejeu de la porte, aucun correctif nécessaire

Cette passe ne refait rien du périmètre : elle contrôle que l'arbre rebasé de la passe 3 est toujours
intègre et rejoue toutes les preuves sur `origin/v2` tel qu'il est aujourd'hui.

- **Base de départ** : `origin/v2` = `7cc417ac`, ancêtre de `HEAD` ; **0 commit de retard**, 5 commits
  d'avance (ceux du lot). Arbre de travail propre avant et après les mesures. Aucun nouveau rebase n'a
  été nécessaire, aucun conflit.
- **Périmètre relu** : en-tête commun (`partiels/entete.twig`) sans numéro de build, recherche Ctrl K,
  « + Nouveau » à trois destinations, notifications, compte ; rail complet (`partiels/rail.twig`),
  section Administration, « Mes réglages » en bas, entrée active marquée ; 16 routes de
  `tools/ui/maquettes.json` derrière `layout.twig` ; R10/R11 présentes dans le vérificateur avec leurs
  tests. Rien à compléter.

### Mesures de la passe 4 (toutes rejouées, aucune reprise de chiffre)

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Ui` | **117 tests, 616 assertions, OK** |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur** (382 fichiers) |
| Playwright `cadre-v5` + `verifier-cadre` | **14/14 passed** (25,5 s, ports 8871/8872) |
| `node tools/ui/verifier-ecrans.mjs` sur les 16 routes, R1–R13 | **0 écart**, 16 × HTTP 200 |
| Captures | `var/ui/p4-final/` (16 routes, 1440×900) |

La mesure du vérificateur a été faite avec `mesure-ecrans@gedv2.test` sur la base `gedv2_test` préparée par
`tests/e2e/preparer-ecrans.php` (aucune donnée réelle). Détail utile pour la rejouer sous Git Bash :
la liste d'écrans doit passer avec `MSYS_NO_PATHCONV=1`, sinon MSYS réécrit `/tableau-de-bord` en chemin
Windows et le vérificateur mesure une route inexistante (écart R11 « page impossible à mesurer »).

### Contrôle des captures (comparées aux références hors dépôt)

| Capture p4 | Référence | Constat |
|---|---|---|
| `documents.png` | `Main.png` | En-tête bleu (logo, recherche + Ctrl K, « + Nouveau », cloche, compte) et rail identiques ; fil d'Ariane, titre + phrase, barre de commandes sous le titre (un primaire, Charger, Vue à droite), tableau à en-tête collant, volet de droite à quatre onglets. Le corpus de mesure est la racine (0 document) : le contenu « Bibliothèque » compté et le volet sur une pièce relèvent des lots d'écrans suivants. |
| `a_traiter.png` | `ATraiter.png` | Cadre identique ; la file, les trois cartes de synthèse, l'aperçu et le volet de classement sont le contenu métier existant, conservé par ce lot (la recomposition de l'écran est un lot suivant). |
| `recherche.png` | `Recherche.png` | Champ + bouton collés (input-group), panneau de filtres, résultats avec menu « … », volet de détails vide nommé. |
| `metadonnees.png` | `Metadonnees.png` | Cadre et barre de commandes ; nomenclatures et formulaire de champ = contenu métier existant. |
| `application.png` | `Application.png` | Aucun numéro de build dans l'en-tête ; il est dans Application → État et version (`rc2_261204_1631`). Navigation de sections en onglets. |
| `instantanes.png` | `Instantanes.png` | Page « bientôt » dans le cadre commun, comme le permet le lot tant que l'écran n'est pas passé. |

Aucun écart de structure imputable au cadre : les différences restantes sont celles déjà listées en fin de
passe 3 (contenu métier des écrans existants, avatar générique, vignettes paresseuses sous la ligne de
flottaison), hors périmètre du cadre.

### Porte qualité de la passe 4

- Aucun code produit modifié : seules des preuves ont été rejouées, puis ce rapport. Pas de test affaibli,
  pas de `data-testid` ni de route touchés, aucun nouveau fichier de données.
- `git status` propre après les mesures ; les captures et rapports JSON du vérificateur restent dans `var/`
  (hors dépôt).
- Processus arrêtés en fin de passe : serveur `php -S` de mesure (port 8878) coupé, les serveurs Playwright
  sont arrêtés par le harnais.


## Passe 5 (DeepCode, 04.12.2026) — contrôle de clôture, aucun correctif nécessaire

Cette passe ne refait rien du périmètre : elle vérifie que l'arbre rebasé de la passe 3 est toujours
intègre et rejoue toutes les portes sur `origin/v2` tel qu'il est aujourd'hui.

- **Base de départ** : `origin/v2` = `7cc417ac` (inchangé depuis la passe 4), `HEAD` = `a5d16b1b` ;
  **0 commit de retard, 6 d'avance** (ceux du lot). Arbre de travail propre avant et après les mesures.
  Aucun nouveau rebase nécessaire, aucun conflit : le conflit signalé par la porte est bien résolu.
- **Périmètre relu, rien à compléter** : en-tête commun sans numéro de build, recherche Ctrl K,
  « + Nouveau » à trois destinations, notifications, compte ; rail complet avec section Administration,
  « Mes réglages » en bas et entrée active marquée ; 16 routes de `tools/ui/maquettes.json` derrière
  `layout.twig` ; R10/R11 dans le vérificateur et leurs tests ; composants documentés un par page dans
  `docs/ui/composants/` ; corpus de démonstration synthétique.

### Mesures de la passe 5 (toutes rejouées, aucune reprise de chiffre)

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Ui` | **117 tests, 616 assertions, OK** (34,0 s) |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur** (382 fichiers) |
| Playwright `cadre-v5` + `verifier-cadre` | **14/14 passed** (34,7 s, ports 8871/8872) |
| `node tools/ui/verifier-ecrans.mjs` sur les 16 routes, R1–R13 | **0 écart**, 16 × HTTP 200 |
| Captures | `var/ui/p5-final/` (16 routes, 1440×900) et `var/ui/p5-verifier.json` |

La mesure du vérificateur est faite avec `mesure-ecrans@gedv2.test` (rôle `administrateur`) sur
`gedv2_test` préparée par `tests/e2e/preparer-ecrans.php`, avec `MSYS_NO_PATHCONV=1` sous Git Bash,
comme en passe 4. Constat de base partagée, **pas une régression** : le compte `testeur@gedv2.test` porte
encore le rôle historique `admin` et reçoit un 403 sur `/archives` ; avec un compte porteur du rôle RBAC
`administrateur`, la route répond 200 et satisfait R1–R13. Aucun code n'a été modifié pour ce constat.

### Contrôle des captures (comparées aux références hors dépôt)

| Capture p5 | Référence | Constat |
|---|---|---|
| `documents.png` | `Main.png` | En-tête bleu (logo, recherche + Ctrl K, « + Nouveau », cloche, avatar) et rail identiques à la maquette ; fil d'Ariane, titre + phrase, barre de commandes sous le titre (un primaire), tableau à en-tête collant, volet de droite à quatre onglets. Le corpus de mesure est la racine : le contenu « Bibliothèque » et la pièce ouverte relèvent des lots d'écrans suivants. |
| `archives.png` | `Archives.png` | Cadre identique et entrée « Archives » marquée ; filtres et cartes sont le contenu métier existant, conservé par ce lot. |
| 14 autres captures | captures du même écran | Cadre identique sur toutes les routes (R10/R11 à 0), aucun numéro de build dans l'en-tête. |

Les différences restantes sont celles déjà listées en fin de passe 3 (contenu métier des écrans existants,
avatar générique, vignettes paresseuses sous la ligne de flottaison), hors périmètre du cadre.

### Porte qualité de la passe 5

- Aucun code produit modifié : seules des preuves ont été rejouées, puis ce rapport. Pas de test affaibli,
  pas de `data-testid` ni de route touchés, aucun nouveau fichier de données.
- `git status` propre après les mesures ; captures et rapport JSON du vérificateur restent dans `var/`
  (hors dépôt).
- Processus arrêtés en fin de passe : serveur `php -S` de mesure (port 8878) coupé, processus Playwright
  arrêtés (aucun port 8871/8872/8878 en écoute).


## Passe 6 (DeepCode, 04.12.2026) — la cause du refus de la porte, puis reprise des preuves

La porte refusait la branche sur dix classes de tests (68 erreurs « Variable "ecran" does not exist in
"layout.twig" »). **Le diff du lot n'était pas en cause** : c'est le cache des gabarits compilés.

### Cause, prouvée

La porte copie l'arbre en éclats. La copie **garde la date des fichiers suivis** (les gabarits) et
**réécrit celle de `var/`** à l'heure de la copie. Twig ne juge la fraîcheur d'un gabarit compilé que sur
cette date : le cache paraissait plus récent que le gabarit qu'il contenait, et `auto_reload` servait un
`layout.twig` compilé d'une **autre version** — celui d'avant le cadre v5, qui lisait `ecran` sans garde
(la garde `{% set ecran = ecran|default('') %}` n'existe que depuis le rebase). Aucune page d'erreur ni 404
ne passait plus.

Pièces du constat : le fichier compilé `var/cache/twig/c5/c562….php` de l'éclat 1 contient le rail en
ligne et aucun `set ecran` (version d'avant le 04.12 21:12) alors que le gabarit de la même copie contient
`{% include 'partiels/rail.twig' %}` ; sa date est 21:46 (copie) contre 21:32 pour le gabarit (date
d'origine). Le mécanisme se rejoue à volonté : cache plus récent + gabarit d'un autre texte = ancien HTML.

### Correctifs (oracle d'abord, un commit chacun)

1. **Le cache des gabarits porte l'empreinte du contenu** — `src/Ui/LoaderEmpreinte.php`, branché par
   `src/Ui/Vue.php` hors production et dès qu'un cache est configuré. La clé de cache Twig devient
   `chemin#xxh128(texte)` : deux textes n'ont plus jamais le même fichier compilé, donc une copie ne peut
   plus en servir un autre. En production rien ne change (cache servi tel quel, aucun gabarit relu :
   contrat du lot v3-perf, vérifié par un test dédié).
   Oracle `tests/php/Ui/GabaritsCompilesTest.php` — 3 tests, chaque rendu « après copie » dans un
   **processus neuf** comme la porte :
   - rouge avant : après réécriture du gabarit et vieillissement de sa date, le rendu servait encore
     « Version un » ; vert après (« Version deux ») ;
   - le cache reste servi quand le contenu ne bouge pas (aucun fichier compilé réécrit) ;
   - en production le cache est servi tel quel (contrat de performance inchangé).
   Contre-épreuve sur un **cache empoisonné avec celui de l'éclat de la porte** : `EcransTest` 17/17 vert
   après correctif, en erreur avant (`testPageInconnueEstNommee`).
2. **Le menu d'administration suit le droit de chaque route** — `src/Ui/Rail.php`. « Archives »
   s'affichait dès `application:administrer`, alors que `GET /archives` exige `archivage:consulter` : un
   rôle qui portait l'un sans l'autre avait un lien qui répondait 403 (mesuré avec `testeur@gedv2.test`).
   Chaque entrée d'administration porte désormais la permission de **sa** route, et la section disparaît
   si aucune entrée ne reste. L'oracle `RailMenuTest`, qui affirmait « sans lien mort » tout en exigeant
   `/archives`, est corrigé (le lien doit être absent sans le droit) et complété (avec le droit, les sept
   écrans sont là). **La demande « Droits & sécurité » ouverte en passe 2 est close côté Interface.**

### Mesures de la passe 6 (instance démarrée depuis CE worktree, port 8879)

| Vérification | Résultat |
|---|---|
| `node tools/ui/verifier-ecrans.mjs` sur les 16 routes de `tools/ui/maquettes.json` | **0 écart**, 16 × HTTP 200, R1–R13 (compte `mesure-ecrans@gedv2.test`) |
| Captures | `var/ui/p6/` (16 routes, 1440×900) + `var/ui/p6-verifier.json` |
| `php vendor/bin/phpunit tests/php/Ui` (RailMenuTest, RecetteRc1) | **23 tests, 144 assertions, OK** |
| `php vendor/bin/phpunit` — **suite complète** | **1581 tests, 21 079 assertions, 1 échec hors périmètre, 3 ignorés** |
| `npx playwright test cadre-v5 verifier-cadre` | **14/14 passed** (dont les oracles R10 et R11) |
| `php -d memory_limit=2G vendor/bin/phpstan analyse` | **0 erreur** |
| `tests/php/Ui/GabaritsCompilesTest.php` + `EcransTest` + `Perf/VueCacheTest` + `Socle/ValidationReglePermissionTest` sur cache empoisonné | **30 tests, 116 assertions, OK** |

**L'échec unique de la suite complète n'est pas de ce lot** :
`tests/contrats/ClasseurGedContratTest::testUnePropositionRespecteLaFormeDuContrat` attend la liste des clés
d'une proposition sans `justifications`, alors que `Ged\Classement\ClasseurGed` en produit une (lot
v5-classement). Preuve qu'il préexiste : `git diff origin/v2 HEAD -- tests/contrats/ClasseurGedContratTest.php
src/Classement/ClasseurGed.php tests/contrats/ClasseurContrat.php` est **vide** — le producteur comme
l'attendu sont identiques à `origin/v2`. Il appartient au secteur Classement et la porte ne l'a pas classé
en « nouvel échec ». Les dix classes refusées par la porte, elles, sont vertes.


La mesure du vérificateur enchaîne préparation et mesure dans la même commande
(`preparer-ecrans.php` puis le vérificateur) : la base `gedv2_test` est partagée et une autre session y
écrit (un lot voisin, et la porte elle-même, tournaient en parallèle). Le compte `mesure-ecrans@gedv2.test`
est nécessaire pour `/archives` : le compte court `testeur@gedv2.test` n'a pas `archivage:consulter`.

### Comparaison des captures aux références (`F:/DATA/DEVELOPPEMENT/_hors-depot/maquettes-kged`)

| Capture p6 | Référence | Constat |
|---|---|---|
| `documents.png` | `Main.png` | Même cadre : logo, recherche globale + `Ctrl K`, « + Nouveau », notifications, avatar ; rail identique avec compteurs, section Administration, « Bibliothèque › Dossiers » et « Mes réglages » en bas ; fil d'Ariane, titre + phrase, barre de commandes sous le titre (un primaire), bascule Liste/Vignettes, tableau à en-tête collant, volet de droite à quatre onglets. Les colonnes du profil Facture et le contenu du panneau « Bibliothèque » relèvent des lots d'écrans suivants (la mesure est à la racine, sans document). |
| `tableau_de_bord.png` | `Accueil.png` | En-tête et rail **identiques au pixel de structure** à `documents.png` (c'est ce que mesure R10) ; barre de commandes sous le titre, widgets du lot v3-accueil conservés. |
| `a_traiter.png` | `ATraiter.png` | Cadre identique ; file, synthèse à trois cartes, aperçu et volet de classement = contenu métier existant, conservé. |
| `application.png` | `Application.png` | Aucun numéro de build dans l'en-tête ; `rc2_261204_1631` est dans Application › État et version. Sections en onglets. |
| `instantanes.png` | `Instantanes.png` | Page « bientôt » dans le cadre commun, entrée active marquée (admis par le lot tant que l'écran n'est pas passé). |
| `archives.png` | `Archives.png` | Cadre identique, entrée « Archives » marquée, filtres sur une ligne, « Filtrer » collé aux champs. |

### Leçon de mesure (à retenir pour les lots v5 suivants)

Le port 8871 était occupé par le serveur d'un **autre arbre** (une autre session). Les écarts R10 mesurés
d'abord (`body:has([data-documents])`, `documents.css` en plus, rail écrasé) **n'existaient pas dans ce
worktree** : ils venaient de l'autre copie. Toute mesure de ce lot se fait sur une instance démarrée
depuis CE worktree (port 8879 ici), et le vérificateur doit être lancé avec `MSYS_NO_PATHCONV=1` sous Git
Bash.

### Porte qualité de la passe 6

- **TDD** : deux oracles écrits rouges avant correction (`GabaritsCompilesTest` : le rendu servait l'ancien
  texte ; `RailMenuTest` : `/archives` présent sans le droit), verts après. Deux tests seulement sont
  adaptés, et tous deux **renforcés** : `RailMenuTest` vérifie maintenant l'absence du lien sans le droit
  en plus de sa présence avec ; `tests/e2e/cadre-v5.spec.ts` attend la liste exacte des entrées de CE
  compte et prouve, dans le même parcours, que `GET /archives` répond bien 403 — l'ancien attendu
  entérinait le lien mort.
- **Analyse statique** : PHPStan, 0 erreur.
- **Revue ECC** : le diff ne touche ni SQL, ni route, ni `data-testid` ; l'échappement Twig automatique et
  `strict_variables` restent actifs. Le filtre du menu ne fait que **retirer** un lien : l'autorisation
  reste serveur (`aLaPermission`), donc aucun droit n'est ouvert. Aucune exception avalée ; la seule
  nouveauté d'exécution (empreinte du gabarit) n'ajoute aucune I/O en production.
- **Limites** : la base `gedv2_test` est partagée entre lots (une préparation voisine a supprimé le compte
  de mesure au milieu d'une passe : la préparation et la mesure ont été enchaînées). Échecs PDF/A connus
  toujours tolérés par la porte.

## Passe 7 (DeepCode, 04.12.2026) — la cause du refus rejouée, aucun changement de produit

La porte avait refusé la branche sur dix classes de tests, toutes en erreur « Variable \"ecran\" does not
exist in \"layout.twig\" ». La passe 6 a établi la cause (cache Twig d'une autre version, servi parce que la
copie en éclats rend sa date menteuse) et l'a corrigée par `src/Ui/LoaderEmpreinte.php` (clé de cache =
chemin **+ empreinte du texte**) et par le filtrage du lien d'administration. Cette passe ne change **aucun
code produit** : elle rejoue la cause sur une base et un cache neufs, puis toutes les preuves du lot, et
consigne les résultats.

### La cause, mesurée après correction

| Vérification | Résultat |
|---|---|
| Les **dix classes refusées**, seules, sans `var/cache/twig` préexistant (base neuve) | **86 tests, 409 assertions, OK** |
| `tests/php/Ui/GabaritsCompilesTest.php` (le cas exact de la porte, processus neuf) | **3 tests, 27 assertions, OK** |
| Contre-épreuve du chargeur | Le cache plus récent que son gabarit ne sert plus l'ancien texte ; le cache reste servi quand le contenu ne bouge pas ; en production, cache servi tel quel |

Le mécanisme du refus est donc neutralisé **à la source** : deux textes de gabarit n'ont jamais la même clé
de cache, donc la copie en éclats ne peut plus servir un `layout.twig` compilé d'une autre version, quelle
que soit la date des fichiers copiés.

### Mesures complètes de la passe

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit` — suite complète | **1 581 tests, 21 079 assertions, 1 échec, 3 ignorés** (21 min 55 s) |
| `node tools/ui/verifier-ecrans.mjs` — 16 routes de `tools/ui/maquettes.json` | **0 écart**, 16 × HTTP 200, R1–R13 ; captures `var/ui/p7/`, rapport `var/ui/p7-verifier.json` |
| `npx playwright test cadre-v5 verifier-cadre` | **14/14 passed** (dont R10 et R11) |
| `php -d memory_limit=2G vendor/bin/phpstan analyse` | **0 erreur** |

L'échec unique de la suite complète est **hors de ce lot** :
`tests/contrats/ClasseurGedContratTest::testUnePropositionRespecteLaFormeDuContrat` attend la liste des clés
d'une proposition sans `justifications`, alors que `Ged\Classement\ClasseurGed` en produit une. Preuve qu'il
préexiste à la branche : `git diff origin/v2 HEAD -- tests/contrats/ClasseurGedContratTest.php
tests/contrats/ClasseurContrat.php src/Classement/ClasseurGed.php` est **vide** — l'attendu comme le
producteur sont identiques à `origin/v2`. Il appartient au secteur Classement et la porte ne l'a pas classé
en « nouvel échec ». C'est le même échec unique qu'en passe 6, avec le même compte de tests.

**Mesure honnête du premier passage Playwright** : 13/14, l'oracle « Tout le résultat filtré est annulé
quand la page revient du cache navigateur » n'a pas trouvé sa première case dans les 5 s. Rejoué seul : vert
en 1,0 s ; puis les deux fichiers rejoués ensemble : **14/14 en 21,8 s**. La base `gedv2_test` et le fonds de
test sont partagés avec d'autres lots (une préparation voisine peut vider le dossier pendant le parcours) ;
le test n'a **pas** été modifié ni affaibli. C'est la limite de concurrence déjà consignée en passe 6.

### Comparaison des captures

Instance démarrée **depuis ce worktree** (port 8879, `DB_NAME=gedv2_test`, `APP_ENV=test`,
`STORAGE_ROOT=tests/corpus/apercu/documents`), arrêtée à la fin. `var/ui/p7/` contient les 16 routes.

| Capture p7 | Référence | Constat |
|---|---|---|
| `documents.png` | `Main.png` | En-tête, recherche globale et `Ctrl K`, « + Nouveau », notifications, avatar identiques ; rail identique avec compteurs, section Administration, « Bibliothèque › Dossiers », « Mes réglages » en bas ; fil d'Ariane, titre + phrase, barre de commandes (un primaire), bascule Liste/Vignettes, tableau dense, volet à quatre onglets. La mesure est à la racine (0 document, 2 dossiers) : les colonnes du profil Facture et le contenu du volet relèvent des lots d'écrans suivants, comme consigné en passe 6. |
| 15 autres captures | captures du même écran | Cadre identique (R10/R11 à 0), aucun numéro de build dans l'en-tête ; l'état actif diffère légitimement par route. |

### Porte qualité de la passe 7

- **Aucun code produit modifié** dans cette passe : seules des preuves ont été rejouées, puis ce rapport.
  Aucun test affaibli, aucun `data-testid`, route, `name` de champ ni action POST touchés.
- **TDD** : l'oracle du cache (`GabaritsCompilesTest`) reste le juge du correctif ; il est vert, et le cas de
  la porte est reproduit dans un **processus neuf**.
- **Revue ECC** : le correctif de la passe 6 est relu — il n'ajoute aucune I/O en production, ne change ni
  route ni droit, et ne masque aucune erreur (le chargeur retombe sur le comportement Twig standard si le
  cache n'est pas configuré).
- **Processus arrêtés** : serveur `php -S` de mesure (port 8879) coupé ; serveurs Playwright arrêtés par le
  harnais ; aucun port 8871/8872/8879 en écoute en fin de passe.
- **Limites** : base et fonds de test partagés entre lots (voir la mesure Playwright ci-dessus) ; échec
  contrat Classement préexistant ; échecs PDF/A connus toujours tolérés par la porte.

## Passe 8 (DeepCode, 04.12.2026) — refus rejoué une troisième fois, aucune régression, aucun élément restant

La porte a de nouveau présenté **le même refus du 04.12 22:15** (dix classes, 34 erreurs « Variable
`ecran` does not exist in `layout.twig` »). Ce refus est antérieur au correctif ; la cause (cache Twig
d'une autre version, servi parce que la copie en éclats rend sa date menteuse) est corrigée à la source
depuis la passe 6 par `src/Ui/LoaderEmpreinte.php` + `src/Ui/Vue.php` (commit `55466ad5`). Cette passe
ne change **aucun code produit** : elle rejoue la cause et les preuves sur l'arbre actuel, puis consigne.

### La cause, rejouée sur cache neuf puis sur cache chaud

| Vérification | Résultat |
|---|---|
| Dix classes refusées, seules, **cache Twig vide** (`TWIG_CACHE=var/cache/twig.neuf`) | **86 tests, 409 assertions, OK** (37,4 s) |
| Mêmes dix classes, **cache Twig chaud** déjà peuplé | **86 tests, 409 assertions, OK** (36,7 s) |
| `tests/php/Ui` (dont `GabaritsCompilesTest`, le cas exact de la porte en processus neuf) | **121 tests, 645 assertions, OK** (33,4 s) |
| `phpstan analyse` | **0 erreur** |

Aucun test n'a été adapté, affaibli ni ignoré pour obtenir ces résultats.

### Périmètre relu, rien à compléter

En-tête commun sans build, recherche globale `Ctrl K`, « + Nouveau » à trois destinations,
notifications, compte ; rail complet avec compteurs, section Administration filtrée par les droits de
chaque route, « Mes réglages » en bas et entrée active marquée ; douze composants documentés dans
`docs/ui/composants/` ; R10/R11 (et R12/R13 du lot Documents) dans le vérificateur avec leurs oracles
`tests/e2e/verifier-cadre.spec.ts` ; seize routes de `tools/ui/maquettes.json` derrière `layout.twig`.

### Mesures de la passe 8

| Vérification | Résultat |
|---|---|
| Vérificateur R1–R13 sur les 16 routes, compte `mesure-ecrans@gedv2.test` | **0 écart**, 16 × HTTP 200 ; captures `var/ui/p8/`, rapport `var/ui/p8-verifier.json` |
| Playwright `cadre-v5` + `verifier-cadre` (ports dédiés 8882/8883) | **14/14 passed** (44,9 s) |
| Capture `documents.png` ↔ `Main.png` | Même cadre : en-tête bleu (logo, recherche + `Ctrl K`, « + Nouveau », cloche, avatar), rail identique avec Administration et « Mes réglages », fil d'Ariane, titre + phrase, barre de commandes sous le titre, tableau à en-tête collant, volet de droite à quatre onglets. Les colonnes du profil Facture et le contenu « Bibliothèque » restent ceux des lots d'écrans suivants. |

**Mesure honnête du premier passage** : 13 écarts, tous des 403 sur les routes d'administration et un 500
sur `/partages-avec-moi`. Cause mesurée : un lot voisin avait **supprimé le compte
`mesure-ecrans@gedv2.test`** entre la préparation et la mesure (la base `gedv2_test` est partagée). La
préparation et la mesure ont été réenchaînées dans la même commande : **0 écart**. Aucun code n'a été
modifié pour ce constat ; c'est la limite de concurrence déjà consignée aux passes 3, 6 et 7.

### Porte qualité de la passe 8

- **Aucun code produit modifié** : preuves rejouées, puis ce rapport et le journal. Aucun `data-testid`,
  route, `name` de champ ni action POST touchés ; aucun test affaibli.
- **TDD** : l'oracle du cache (`GabaritsCompilesTest`) et les oracles R10/R11 restent les juges ; tous verts.
- **Revue ECC** : pas de nouveau diff produit ; le correctif de la passe 6 est inchangé (aucune I/O en
  production, aucun droit ouvert, aucune erreur avalée).
- **Processus arrêtés** : serveur `php -S` de mesure (port 8881) coupé ; serveurs Playwright arrêtés par le
  harnais ; aucun port 8881/8882/8883 en écoute en fin de passe.

ETAT: fini
