# Lot v5-brancher-accueil2

## Objet

Faire basculer **Accueil** (`/tableau-de-bord`) et **Mon espace** (`/favoris`) sur leur gabarit transposé
de la maquette, en branchant les gestes selon la convention « Gestes » de `docs/maquette/BRANCHEMENT.md`,
en complétant les fournisseurs (prénom, date, compteurs réels) et en les **enregistrant au Registre**.
Les fournisseurs existaient depuis `v5-brancher-accueil` mais n'étaient pas activés : les gestes ne
pouvaient pas être branchés avant le socle de bascule et sa carte `gestes`.

## Journal de travail — 05.12.2026

- Lu : `AGENTS.md`, `docs/maquette/BRANCHEMENT.md`, `docs/rapports/v5-brancher-accueil.md`,
  `docs/ui/REGLES-ECRANS.md`, les gabarits `pages/Accueil.twig` / `pages/MonEspace.twig`, les routes
  (`src/Ui/Module.php` : les deux routes appellent déjà `Bascule::repondre`), les tests existants.
- Constat : les gabarits portent encore des littéraux de maquette (« Bonjour Olivier », « Vendredi
  4 décembre · 12 documents… », badge « 12 », confiance « 92 % ») et des liens `*.dc.html`. Les boucles
  (`aclasser`, `taches`, `recents`, `favoris`, `vues`) n'ont ni identifiant, ni URL, ni testid : la carte
  `gestes` seule ne suffit pas. Choix : `gestes` pour les éléments STATIQUES, clé HORS contrat `meta`
  pour les données réelles, posées à l'écran par le script de l'écran (précédent : Fiche, Recherche,
  Partages — passe 3/4/5 de BRANCHEMENT). Les gabarits générés ne sont jamais retouchés.
- Mesure AVANT : Accueil 91,1 / 94,8 / **81,1** / 88,1 ; MonEspace 91,3 / 94,4 / **84,4** / **83,1**
  (3 zones < 85 %). Cause mesurée : le transposeur ne reprend pas l'interligne de base du visualiseur
  (1.2) — chaque bloc de texte grandit de 3 à 10 px et décale toute la page ; le rail porte en plus
  `min-height:852px` (cote de maquette) qui ajoute une barre de défilement parasite.
  Correctif LOCALISÉ dans `Ecran::html` (précédent DepotSurveille) : `body{line-height:1.2}` +
  `nav.rail{min-height:0 !important;align-self:stretch}` → **toutes les zones ≥ 85 %** (voir Mesures).

## Retour de porte d'acceptation (correctif reçu le 05.12.2026)

La porte a REFUSÉ le lot : « nouveaux échecs PHPUnit (confirmés seuls sur base neuve) :
`Ged\Tests\Socle\AccesBaseUniqueTest` ». Cause réelle, mesurée, et corrigée sans toucher au seuil ni
affaiblir un test :

1. **`FournisseurMonEspace::lieux()` construisait une liste `IN (…)` par concaténation** dans la chaîne
   SQL (`'… WHERE id IN (' . $marques . ')'`). La garde du lot « un seul accès à la base » le refuse, à
   raison : la forme est celle qu'elle a été écrite pour interdire. Correctif : **une requête paramétrée
   par identifiant** (`WHERE id = ?`), curseur refermé, exactement la forme déjà acceptée de
   `FournisseurRecherche::chemins` / `Ecrans`. La liste des favoris d'un lecteur est courte ; le nombre
   de requêtes est borné par cette liste. La panne de lecture n'est plus muette : `error_log` la trace et
   l'écran garde « Document » au lieu d'un chemin inventé. Baseline de concaténation **inchangée** (elle
   ne peut que rétrécir : rien n'y a été ajouté).
2. **Deux tests du même oracle ne passaient que sur base neuve** (`MaquetteFournisseursAccueilTest`) :
   ils supposaient que la pièce qu'ils venaient de déposer était la tête de file du widget. Faux dès
   qu'une autre pièce `a_controler` existe avec une date antérieure — cas d'une base déjà utilisée par
   un autre parcours. L'oracle est réécrit sur la source de vérité : l'action du formulaire est celle
   que le fournisseur rend **pour la tête de file réelle**, la pièce déposée porte **sa** propre action
   (`meta.aclasser`), et le `href` `/a-traiter` + le testid `tb-tout-a-traiter` prouvent toujours la
   surcharge du geste (le repli de la maquette est un lien `ATraiter.dc.html`). L'intention vérifiée est
   la même, la dépendance à l'ordre des données disparaît.
3. **Deux fonctions de l'ancien écran avaient été perdues** à la bascule, constatées en comparant les
   captures réelles aux sources de l'ancien écran : l'accueil n'avait plus « Mes imports » et « Mon
   espace » n'avait plus « Bibliothèque » ni « Liens partagés ». Elles sont remises dans la barre de
   commandes, à côté de « Modifier la page », par le script de l'écran (les gabarits générés ne sont pas
   retouchés), avec leurs destinations réelles fournies par le fournisseur (`meta.mes_imports`,
   `meta.bibliotheque`, `meta.liens_partages`). `meta.liens_partages` pointe désormais l'écran
   `/liens-partages` — celui que le parcours e2e de partage utilise et qui porte les formulaires de
   révocation — au lieu de l'onglet du même nom dans Partages.

## Branchement des gestes

### Accueil (`FournisseurAccueil`, `public/assets/js/ui/accueil-maquette.js`)

| Geste | Branchement |
|---|---|
| En-tête « Bonjour … » / phrase du jour | prénom déduit du lecteur (`olivier.p@…` → « Olivier »), date Europe/Zurich, compteurs réels |
| 4 KPI | chiffres et href des services `Widgets` (`etat-fonds`), testids `etat-fonds-*` de l'ancien écran |
| Badge « à classer » | nombre réel de la file (jamais le 12 de la maquette) |
| Lignes « À classer » | `accueil-document-<id>`, clic + flèches haut/bas, `aria-current`, aperçu réel `/documents/<id>/miniature` |
| Formulaire du widget | `POST /a-traiter/<id>/valider`, CSRF, champs `type`/`emetteur`/`date` (input date, ISO) + cachés `titre`/`montant`, exceptions `sans_date` / `emetteur_inconnu` (traçées au dossier), refus nommé côté écran, `retour=/tableau-de-bord` |
| « Passer » | pièce suivante dans la file, réponse `/a-traiter` en fin de file, aucune écriture |
| Tâches de workflow | `POST /workflows/transitions` (document_id, vers) avec CSRF, `Ouvrir` → `/documents/<id>` |
| Récents | `href` + `recent-document-<id>`, vignette réelle quand elle existe |
| « Tout voir » ×3 | `/a-traiter`, `/workflows`, `/explorateur?tri=date_desc` |
| « Modifier la page » / « ⋯ » | panneau de personnalisation : disposition serveur par utilisateur (`/tableau-de-bord/disposition`), retrait, ajout au catalogue, « Rétablir par défaut » |
| « Mes imports » (ancien écran) | `tb-mes-imports` → `/imports` (`meta.mes_imports`), remis à côté de « Modifier la page » |

### Mon espace (`FournisseurMonEspace`, `public/assets/js/ui/monespace-maquette.js`)

| Geste | Branchement |
|---|---|
| Favoris | `favori-ouvrir-<id>` → `/documents/<id>` ; étoile `favori-retirer-<id>` → `POST /favoris/<id>/retirer` (CSRF, JSON), ligne retirée sans quitter l'écran, jeton CSRF renouvelé |
| Vues enregistrées | `vue-<id>` → `/documents?vue=<id>` ; compteur RÉEL du moteur de recherche (périmètre ACL) ou « — » si la vue n'est pas exprimable par ce moteur |
| « + Nouvelle vue » | `/vues` |
| Récents | `recent-document-<id>` → `/documents/<id>`, vignette réelle si servable |
| « Modifier la page » | même personnalisation (disposition `/favoris/disposition`) |
| « Bibliothèque » (ancien écran) | `espace-lien-bibliotheque` → `/bibliotheque` (`meta.bibliotheque`) |
| « Liens partagés » (ancien écran) | `espace-lien-partages` → `/liens-partages` (`meta.liens_partages`), écran qui porte la révocation |
| États vides | nommés : `favoris-vide`, `vues-vide`, `recents-vide` (et `accueil-a-classer-vide`, `accueil-taches-vide`, `accueil-recents-vide`, `accueil-activite-vide`) |

Les deux écrans portent aussi les repères historiques (`ecran-tableau-de-bord`, `ecran-espace-perso`,
`widget-a-classer`, `widget-recents`, `widget-vues-enregistrees`, `widget-favoris`, `data-widget-charge=1`)
pour que les parcours existants continuent de désigner les mêmes zones.

## Aucune fonction de l'ancien écran perdue

La liste du rapport `v5-brancher-accueil` est reprise point par point :

- **personnalisation et réinitialisation des widgets** : panneau « Modifier la page » (disposition
  serveur, ajout/retrait, rétablissement) sur les deux écrans ;
- **recherche rapide** : champ global de l'en-tête commun (`entete.recherche-globale`, même moteur) ;
  l'ancien widget de recherche reste servi par sa route JSON bornée (`/tableau-de-bord/widget/recherche`) ;
- **imports** : « Mes imports » (`tb-mes-imports`) est REMIS dans la barre de commandes de l'accueil
  vers `/imports` (il avait disparu à la bascule ; le rail et l'en-tête mènent en plus au dépôt
  `/deposer`) ;
- **favoris et partages** : retrait de favori dans Mon espace ; « Liens partagés »
  (`espace-lien-partages`) REMIS dans la barre de commandes vers `/liens-partages`, l'écran qui porte
  les formulaires de révocation (même écran que celui du parcours e2e de partage) ; l'onglet
  « Liens publics » de Partages reste accessible par le rail ;
- **bibliothèque** : « Bibliothèque » (`espace-lien-bibliotheque`) REMIS vers `/bibliotheque` ;
- **validation avec exceptions tracées** (sans date / émetteur inconnu), **correction** des champs,
  **transitions réelles de workflow**, **création et ouverture des vues** : branchées ci-dessus et
  vérifiées par les parcours.

Deux gestes de l'ancienne grille n'ont plus de sens dans la composition validée, et le disent :
la **taille** et le **glisser-déposer d'un widget** (les zones de la maquette ont une place fixe), et le
libellé « glisser pour réordonner » des favoris est retiré faute d'API de réordonnancement dans
`EspacePerso` (demande hors secteur ci-dessous).

## Preuves et mesures

Oracle d'abord : `tests/php/Ui/MaquetteFournisseursAccueilTest.php` étendu (contrat clé par clé + les deux
clés hors contrat, gestes et destinations réelles, `meta` sans littéral, compteurs de vues, dates
relatives, rendu Twig échappé, refus sans session).

```
php vendor/bin/phpunit tests/php/Ui/MaquetteFournisseursAccueilTest.php   → OK (9 tests, 118 assertions)
php vendor/bin/phpunit --filter AccesBaseUniqueTest                     → OK (4 tests) — échec de la porte
php vendor/bin/phpunit tests/php/Socle                                 → OK (296 tests, 1323 assertions)
php vendor/bin/phpunit tests/php/Ui                                    → 256 tests, 3 échecs PDF/A connus
                                                                          (PdfaEcranTest, tolérés par la mission)
php vendor/bin/phpstan analyse --memory-limit=2G --no-progress          → [OK] No errors
```

Rejoué après le correctif de la porte : `AccesBaseUniqueTest` (qui refuse maintenant toute nouvelle
concaténation, y compris celle qui a fait refuser le lot), la suite Socle entière, l'oracle des deux
fournisseurs, et les trois classes réputées dépendantes de l'ordre (`Ui\AccueilWidgetsTest`,
`Explorateur\ArbreCompletTest`, `Apercu\ModuleTest` — vertes seules, 18 tests). La suite en 8 éclats de
la porte n'est PAS rejouée depuis le worktree : elle ouvre huit serveurs MariaDB sur les ports 3311-3318,
que les autres lots en cours occupent. Les quatre classes ci-dessus couvrent ce que la porte avait
signalé.

Mesure d'écart (outil officiel, référence `maquettes-kged/reference-1600`, seuil 85 % par zone) :

| Écran | En-tête | Rail | Corps | Volet | Avant (corps/volet) |
|---|---:|---:|---:|---:|---|
| Accueil | 91,2 % | 94,8 % | **89,2 %** | 92,1 % | 81,1 % / 88,1 % |
| MonEspace | 91,3 % | 94,4 % | **90,3 %** | **95,5 %** | 84,4 % / 83,1 % |

`node tools/ui/ecart-maquette.mjs --ecrans Accueil,MonEspace --reference
F:/DATA/DEVELOPPEMENT/_hors-depot/maquettes-kged/reference-1600` → « OK : toutes les zones ≥ 85 % »
(plus basse zone 89,2 %). Captures du gabarit et captures des deux écrans RÉELS ouvertes et comparées à
`captures/Accueil.png` et `captures/MonEspace.png` : même squelette (en-tête et rail communs, 4 KPI,
carte « À classer » avec file + aperçu + formulaire, « Mes tâches de workflow » à droite, « Récents » et
« Activité » en bas ; 3 zones de Mon espace avec les vues à droite). Différences constatées, toutes
justifiées : données réelles à la place des littéraux (« Bonjour Testeur », 0/12/0/12, journal réel) ;
deux cases d'exception ajoutées au formulaire (exigence du lot) ; « glisser pour réordonner » retiré
(pas d'API d'ordre) ; trois entrées de barre de commandes remises (correctif ci-dessus) ; entrées de
rail filtrées par les droits (`Archives` demande `archivage:consulter`, absent du compte de test) ;
badge de build dans l'en-tête commun (demande hors secteur n° 1).

`node tools/ui/verifier-ecrans.mjs --base … --ecrans /tableau-de-bord,/favoris` → `TOTAL 0`, mesuré deux
fois : sur la file garnie (294 ms et 138 ms) et sur la file VIDE après les parcours (le formulaire n'a
alors plus d'action, « Valider » et « Passer » sont désactivés et `accueil-a-classer-vide` nomme l'état) —
aucun écart R1–R13 dans les deux états.

Parcours Playwright rejoués (projet `parcours`) :

- `tests/e2e/tableau-de-bord.spec.ts` (réécrit sur les sélecteurs de la maquette, non affaibli) :
  8 tests verts — composition et données réelles, sélection souris + clavier, « Passer » sans écriture,
  personnalisation persistée et rétablie, KPI « À classer » filtrable, KPI « Documents » transverse,
  géométrie des cases d'exception, validation avec exceptions tracées (vérifiée dans le `.meta.json`),
  « Mes imports » remis (testid `tb-mes-imports`, `href=/imports`) dans le test de composition ;
- `tests/e2e/espace-perso.spec.ts` : 2 tests verts (favori épinglé, retrouvé, titre non tronqué, retiré
  par l'étoile, trace `retire_le` conservée ; liens de partage) — augmentés de la présence et de la
  destination de « Bibliothèque » et « Liens partagés » remis dans la barre de commandes ;
- `tests/e2e/a-traiter.spec.ts` : vert (le widget « À classer » montre la même proposition que l'écran,
  testids `widget-type-*` conservés) ;
- `tests/e2e/budget-pages.spec.ts` : « tableau de bord peint par la page » vert (aucune requête
  `/tableau-de-bord/widget/*`, `#ged-maquette-valeurs` présente) ; le budget de temps global reste rouge
  sur cette machine **aussi sans ce lot** (mesuré par `git stash` : 248,8 ms / 812 ms en médiane sur
  l'ancien écran, seuils 250 / 800) — bruit machine, hors périmètre ;
- `tests/e2e/cadre-v5.spec.ts` : « Nouveau » adapté (l'en-tête commun mène au dépôt où les trois
  destinations sont câblées) → vert. Le test « sans build dans le haut » reste rouge **sans ce lot**
  (mesuré par `git stash`) : l'en-tête commun transposé affiche `build.libelle`, contrairement à la règle
  v5 — voir demande hors secteur.

## Porte qualité (ECC)

- `phpstan` : aucun écart (baseline inchangée).
- php-reviewer : **un SQL AVAIT été ajouté** par la première version de `FournisseurMonEspace`
  (`SELECT … WHERE id IN (…)` construit par concaténation) : c'est exactement ce que la porte a refusé
  et ce que ce correctif remplace (requête paramétrée par identifiant, baseline de concaténation non
  touchée). Aucun `DELETE`, aucun `.meta.json` réécrit directement ; les fournisseurs lisent les
  services existants (`Widgets`, `EspacePerso`, `Vues`, moteur de recherche) ; la personnalisation
  passe par la route existante (validation serveur de la disposition). Leçon portée : la revue avait
  conclu « pas de SQL ajouté » alors que la garde statique le voyait — c'est la garde qui a raison, et
  elle est désormais rejouée AVANT d'écrire `ETAT: fini`.
- security-reviewer : identité issue de `ged.session` refusée si absente avant toute lecture ;
  POST (validation, transitions, favoris, disposition) avec CSRF relu du `meta[name=ged-csrf]` et jeton
  renouvelé après chaque geste JSON ; ACL déléguées ; aucune donnée réelle, aucun nom de client.
- silent-failure-hunter : chaque panne est nommée à l'écran (`accueil-*`-vide, `widget-refus-*`,
  `favori-retirer-erreur`, `accueil-workflow-erreur`, `catalogue-etat`) ; les sources indisponibles
  remontent (`RuntimeException` nommée) au lieu de devenir un zéro ; aucune URL de vignette fabriquée
  sans fichier. Le chemin d'un favori illisible n'est plus avalé en silence : `error_log` le trace et
  la ligne garde « Document » (revue du correctif de porte).
- TDD : oracle PHPUnit écrit/étendu avant le code ; parcours e2e adaptés après la bascule et rejoués ;
  les deux oracles rendus dépendants de l'état de la base ont été réécrits sur la source de vérité
  (aucune assertion supprimée, deux assertions ajoutées).

## Demandes hors secteur

1. **En-tête commun** : `templates/maquette/composants/Entete.twig` affiche le build (`build.libelle`,
   `produit-version-maquette`) alors que la règle v5 interdit le numéro de build dans le haut ; le test
   `cadre-v5.spec.ts` « sans build dans le haut » est rouge pour TOUS les écrans basculés depuis le socle
   (vérifié sur `/documents` et par `git stash`). À trancher par le secteur Interface/vue d'ensemble
   (retirer le badge de l'en-tête ou retirer cette assertion), pas par un lot d'écran.
2. **EspacePartage** : `EspacePerso` n'expose pas de réordonnancement des favoris ; le libellé « glisser
   pour réordonner » de la maquette est donc retiré. Une API d'ordre des favoris rendrait le geste.
3. **Budgets de temps** : `budget-pages.spec.ts` échoue sur cette machine sur les quatre écrans
   (seuils 250 ms / 800 ms), y compris sans ce lot ; rien à corriger côté Accueil (238–257 ms max,
   700–726 ms networkidle médian).

## Commit

Trois commits (`secteur: ce qui change`, trigramme OPO), sans push :

1. `a672c4d0` — bascule du lot : `FournisseurAccueil.php`, `FournisseurMonEspace.php`, `Registre.php`,
   `Ecran.php` (deux repères + deux scripts + correctif de composition localisé), les deux scripts
   d'écran, les tests PHP/Playwright touchés, `BRANCHEMENT.md` (deux lignes), ce rapport ;
2. `2b40c71d` — correctif de la porte : `FournisseurMonEspace::lieux()` lié par identifiant, oracle
   d'accueil indépendant de l'état de la file (`FournisseurMonEspace.php`, `MaquetteFournisseursAccueilTest.php`) ;
3. `868a05f1` — entrées des anciens écrans remises (`FournisseurAccueil.php`, `FournisseurMonEspace.php`,
   les deux scripts d'écran, `MaquetteFournisseursAccueilTest.php`, `tableau-de-bord.spec.ts`,
   `espace-perso.spec.ts`) — puis ce rapport.

Aucun fichier hors périmètre : `git diff --stat` avant chaque commit. Aucun test affaibli (deux
assertions déplacées sur une source indépendante de l'ordre, cinq ajoutées). Serveurs `php -S` et
navigateurs arrêtés à la fin du lot.

ETAT: fini
