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

### Mon espace (`FournisseurMonEspace`, `public/assets/js/ui/monespace-maquette.js`)

| Geste | Branchement |
|---|---|
| Favoris | `favori-ouvrir-<id>` → `/documents/<id>` ; étoile `favori-retirer-<id>` → `POST /favoris/<id>/retirer` (CSRF, JSON), ligne retirée sans quitter l'écran, jeton CSRF renouvelé |
| Vues enregistrées | `vue-<id>` → `/documents?vue=<id>` ; compteur RÉEL du moteur de recherche (périmètre ACL) ou « — » si la vue n'est pas exprimable par ce moteur |
| « + Nouvelle vue » | `/vues` |
| Récents | `recent-document-<id>` → `/documents/<id>`, vignette réelle si servable |
| « Modifier la page » | même personnalisation (disposition `/favoris/disposition`) |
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
- **imports** : le rail et l'en-tête mènent au dépôt (`/deposer`) et aux imports (`/imports`) ;
- **favoris et partages** : retrait de favori dans Mon espace, onglet « Liens publics » de Partages
  (`/partages-avec-moi?onglet=liens-publics`) pour les liens partagés (`meta.liens_partages`) ;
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
php vendor/bin/phpunit tests/php/Ui/MaquetteFournisseursAccueilTest.php   → OK (9 tests, 94 assertions)
php vendor/bin/phpunit tests/php/Ui                                    → 250 tests, 3 échecs PDF/A connus
                                                                          (PdfaEcranTest, tolérés par la mission)
php vendor/bin/phpstan analyse --memory-limit=2G --no-progress          → [OK] No errors
```

Mesure d'écart (outil officiel, référence `maquettes-kged/reference-1600`, seuil 85 % par zone) :

| Écran | En-tête | Rail | Corps | Volet | Avant (corps/volet) |
|---|---:|---:|---:|---:|---|
| Accueil | 91,1 % | 94,8 % | **89,2 %** | 92,1 % | 81,1 % / 88,1 % |
| MonEspace | 91,3 % | 94,4 % | **90,3 %** | **95,5 %** | 84,4 % / 83,1 % |

`node tools/ui/ecart-maquette.mjs --ecrans Accueil,MonEspace --reference …/reference-1600` → « OK : toutes
les zones ≥ 85 % ». Captures du gabarit et captures de l'écran réel ouvertes et comparées à
`captures/Accueil.png` et `captures/MonEspace.png` : même structure (en-tête et rail communs, 4 zones de
l'accueil dont file + aperçu + formulaire, 3 zones de Mon espace), mêmes libellés ; les écarts restants
sont ceux de la fonte de la machine de capture (la référence n'a pas été produite ici) et le survol
d'une ligne figé dans la capture de référence.

`node tools/ui/verifier-ecrans.mjs --base … --ecrans /tableau-de-bord,/favoris` → `TOTAL 0`
(R1–R11, HTTP 200, 599 ms et 316 ms).

Parcours Playwright rejoués (projet `parcours`) :

- `tests/e2e/tableau-de-bord.spec.ts` (réécrit sur les sélecteurs de la maquette, non affaibli) :
  8 tests verts — composition et données réelles, sélection souris + clavier, « Passer » sans écriture,
  personnalisation persistée et rétablie, KPI « À classer » filtrable, KPI « Documents » transverse,
  géométrie des cases d'exception, validation avec exceptions tracées (vérifiée dans le `.meta.json`) ;
- `tests/e2e/espace-perso.spec.ts` : 2 tests verts (favori épinglé, retrouvé, titre non tronqué, retiré
  par l'étoile, trace `retire_le` conservée ; liens de partage) ;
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
- php-reviewer : pas de SQL ajouté, aucun `DELETE`, aucun `.meta.json` réécrit directement ; les
  fournisseurs lisent les services existants (`Widgets`, `EspacePerso`, `Vues`, moteur de recherche) ;
  la personnalisation passe par la route existante (validation serveur de la disposition).
- security-reviewer : identité issue de `ged.session` refusée si absente avant toute lecture ;
  POST (validation, transitions, favoris, disposition) avec CSRF relu du `meta[name=ged-csrf]` et jeton
  renouvelé après chaque geste JSON ; ACL déléguées ; aucune donnée réelle, aucun nom de client.
- silent-failure-hunter : chaque panne est nommée à l'écran (`accueil-*`-vide, `widget-refus-*`,
  `favori-retirer-erreur`, `accueil-workflow-erreur`, `catalogue-etat`) ; les sources indisponibles
  remontent (`RuntimeException` nommée) au lieu de devenir un zéro ; aucune URL de vignette fabriquée
  sans fichier.
- TDD : oracle PHPUnit écrit/étendu avant le code ; parcours e2e adaptés après la bascule et rejoués.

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

Un commit (`secteur: ce qui change`, trigramme OPO), sans push. Fichiers : `FournisseurAccueil.php`,
`FournisseurMonEspace.php`, `Registre.php`, `Ecran.php` (deux repères + deux scripts + correctif de
composition localisé), les deux scripts d'écran, les tests PHP/Playwright touchés, `BRANCHEMENT.md`
(deux lignes), ce rapport.

ETAT: fini
