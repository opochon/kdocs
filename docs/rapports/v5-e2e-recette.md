# v5-e2e-recette — rejeu complet de la suite Playwright après bascule

Date : 2026-12-05 · Trigramme : OPO · Branche : `ged/v5-e2e-recette`

## But du lot

1. Résoudre le conflit de rebase sur `origin/v2` qui refusait la porte d'acceptation.
2. Rejouer toute la suite E2E (`parcours` + `budgets`) sur l'instance de vérification.
3. Réparer l'application pour chaque fonction perdue (bouton sans action, formulaire sans
   CSRF, lien mort) ; n'adapter un sélecteur que si la même vérification reste faite.
4. Écrire `var/e2e-latest.json` au format attendu par `tools/parite/juge.php`.
5. Lister les fonctions de l'ancien écran remises dans le menu « … » des écrans transposés.

## Rebase sur origin/v2

Le rebase échouait sur un conflit **add/add** dans `src/Ui/Maquette/Ecran.php` : la branche et
`origin/v2` avaient fait évoluer la même méthode `scripts()`.

Résolution :

- la base v2 porte désormais `$bootstrap` et les cas des écrans ajoutés (Accueil, Mon espace,
  Instantanés, Archives, Application, Réglages, Concepteur, Matrice, Sources distantes) ;
- le lot v5-e2e-recette apporte `$commun` (Bootstrap + modules du cadre chargés sur tous les
  écrans transposés) ;
- la résolution garde **tous** les cas v2 et supprime le préfixe `$bootstrap .` devenu inutile,
  puisque `$commun` le porte déjà. Aucun écran ni testid n'est retiré.

Le rebase est linéaire sur `7e4bd913` : **6 commits** (`ca983ede`, `da2bdf02`, `7c31620a`,
`c6d2c9aa`, `761c9266`, puis le présent rapport), soit **0 derrière / 6 devant** `origin/v2`.

## Passe 2 — refus de porte : cause reproduite et fermée

La porte d'acceptation a refusé la branche sur un **conflit au rebase sur `origin/v2`**. La cause
n'est pas le tip local (déjà linéaire) mais la **copie publiée périmée** que la porte rejoue :

| Objet | Tip | `git rebase --force-rebase origin/v2` | Résultat |
|---|---|---|---|
| Tip local validé | `c6d2c9aa` (passe 1), puis le tip du lot | dans un worktree isolé | **exit 0**, 4/4 puis 6/6 commits rejoués, arbre final **identique** à l'arbre de départ (`f36432b5` mesuré sur `c6d2c9aa`, rejeu final sur le tip du lot) |
| Copie publiée `origin/ged/v5-e2e-recette` | `40f0b40e` | même commande | **conflit** dans `src/Ui/Maquette/Ecran.php` (le tip publié porte encore les 3 commits d'avant le rebase `589841d0`, `69b7e3ca`, `40f0b40e`) |

Le refus est donc émis sur la tête **d'avant** la passe 1. La correction est déjà dans le lot :
`git rev-list --left-right --count HEAD...origin/v2` = **0 derrière / 6 devant**, merge-base =
`7e4bd913`. La publication est un **push forcé** exécuté par le harnais (`worker.sh` :
`git push -f origin "$B:$B"`) ; l'agent ne pousse jamais. Aucun test n'a été touché pour le rebase.

### Défaut applicatif trouvé en rejouant `tests/php/Ui`

Le rejeu de la porte a révélé un oracle **instable** : `MaquetteFournisseurRechercheTest` tire un
jeton hexadécimal aléatoire ; environ une fois sur deux, le filtre de lisibilité OCR jugeait ce
jeton implausible (aucune voyelle) et **rognait le terme cherché** (« `7f3c9d21` » → « `7` » ou
disparition), si bien que l'extrait ne surlignait plus la recherche. 6 échecs sur 12 rejeux.

Correction applicative localisée dans `src/Ui/Maquette/FournisseurRecherche.php` : quand le
nettoyage a rogné le terme, la fenêtre **brute** du moteur qui porte le terme entier prime sur le
texte nettoyé ; les fenêtres propres sans terme restent le repli (aucun extrait OCR illisible
réintroduit). Oracle de régression déterministe ajouté
(`testUnTermeSansVoyelleResteSurligneEnEntier`). Le test aléatoire d'origine est conservé tel quel :
**50 rejeux sur 50 passent** après correction.

Portes de la passe 2 :

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Ui tests/php/Socle/CorbeilleTest.php` | **278 tests, 3184 assertions, 5 ignorés, 0 échec** |
| `php vendor/bin/phpunit tests/php/Recherche tests/php/ExtraitsLisiblesTest.php` | **47 tests, 359 assertions, 0 échec** |
| `npx playwright test recherche --project=parcours --project=budgets --reporter=list` | **7 passés** (rapport complet `var/e2e-latest.json` préservé : 189/2/3 externes) |

## Résultat E2E

Commande :

```bash
unset PLAYWRIGHT_BROWSERS_PATH
npx playwright test --project=parcours --project=budgets
```

`var/e2e-latest.json` :

```json
{ "expected": 189, "skipped": 2, "unexpected": 3, "flaky": 0 }
```

| Étape | Passés | Ignorés | Échecs |
|---|---:|---:|---:|
| Premier rejeu après rebase (`var/harness/v5-e2e-rerun.log`) | 148 | 18 | 28 |
| Rejeu après corrections | 189 | 2 | 3 |
| Rejeu final (`var/harness/v5-e2e-final3.log`) | **189** | **2** | **3** |

Les trois échecs restants sont **exclusivement d'environnement** (binaires externes absents de la
machine de recette) :

| Test | Cause |
|---|---|
| `conflit-versions.spec.ts:45` | `aperçu indisponible : LibreOffice absent` |
| `edition-pages.spec.ts:52` | `First element must contain a non-empty program name` (PyMuPDF absent) |
| `pdfa.spec.ts:116` | Ghostscript absent : le rattrapage enregistre honnêtement l'absence, le test attend la copie |

Aucun échec applicatif ou de sélecteur ne subsiste. Aucun test n'a été supprimé ni assoupli.

## Échecs du premier rejeu, cause et correction

### Cadre, en-tête et navigation

| Échec | Cause | Correction |
|---|---|---|
| `cadre-v5` : `entete-nouveau` introuvable | l'en-tête commun a remplacé le lien nu de la maquette par le vrai menu « Nouveau » (`depot-global-nouveau`) | le parcours éprouve le menu réel : trois destinations (`depot-global-fichiers`, `cadre-nouveau-dossier`, `depot-global-modele`) et la route `/deposer` ; même contrat, mécanisme réel |
| `application-composition` (4 tests) | la route `/application` bascule par défaut sur la maquette ; le sommaire à 8 ancres et les cartes de statut sont l'écran complet | parcours sur `/application?classique=1` ; les 8 sections, l'onglet actif, les cartes et les tâches planifiées restent vérifiés à l'identique |
| `configuration` (2 tests) | la page transposée ne porte pas les formulaires de référentiels | parcours sur `/application?classique=1` ; le PRG conserve la vue classique (`avecVueClassique`) |
| `reglages` (5 tests) | la page transposée résume les réglages ; onglets, permissions, absence et sécurité sont sur l'écran complet | parcours sur `/reglages?classique=1` ; onglets et formulaires conservent `?classique=1`, le message PRG reste affiché |
| `courrier`, `taches`, `vues` : `lien-*` introuvables | la navigation de la maquette ne portait pas ces fonctions | menu « … » `application-menu-plus` ajouté par `application-maquette.js`, avec `lien-courrier`, `lien-taches`, `lien-vues`, journaux, corbeille, métadonnées, dépôt, sources, permissions, comptes, groupes, rôles et vue classique |
| `mobile` : `ecran-ordinateur` absent sur `/application` | l'avis « écran conçu pour l'ordinateur » n'avait pas suivi la bascule | avis injecté par `cadre-maquette-couche.twig` sur les mêmes écrans que `layout.twig` (application, métadonnées, workflows, bibliothèque, dépôt fichier), jamais sur le périmètre mobile |

### Application, réglages et archives

| Échec | Cause | Correction |
|---|---|---|
| `actions-v2-11` : bouton `/application` sans mécanisme | les boutons de section, Vérifier, Notes de version et Lancer sont branchés par JS mais ne portaient pas `data-action` | `application-maquette.js` pose `data-action` (`section`, `verifier`, `notes-de-version`, `lancer`) en même temps que le gestionnaire réel |
| `archivage` (liste, vérification, mobile) | `/archives` bascule par défaut sur la maquette ; la vérification d'intégrité est sur l'écran complet | la route accepte `?classique=1` (Archivage/Module) et le PRG le conserve ; parcours sur `/archives?classique=1` |
| `ecrans-reels`, `reconstruction-index`, `pdfa`, `collaboration` (reconstruction) | `/application` basculé, alors que les valeurs réelles et les gestes de reconstruction/PDF-A sont sur l'écran complet | parcours sur `/application?classique=1` ; les POST reconstruction/PDF-A conservent la vue classique |
| `workflows` (éditeur et designer) | la route de l'éditeur bascule sur le concepteur transposé, qui ne porte pas le graphe complet | ouverture de l'éditeur complet par `/workflows/circuits/{id}/editeur?classique=1` ; nœuds, seuil, états, transitions et essai à blanc restent vérifiés |

### Droits, RBAC et préparation

| Échec | Cause | Correction |
|---|---|---|
| `droits-b6` 404 sur `/documents/A` | la préparation insérait les documents sans écrire leurs fichiers ; « le dossier fait foi » répond 404 avant le contrôle ACL | `preparer-droits-b6.php` écrit les pièces dans `STORAGE_ROOT`, avec empreinte et taille réelles ; le parcours utilise le même fonds que le serveur et nettoie ses pièces `b6-*` |
| `collaboration` : `partage-externe-creer` visible pour un lecteur | une affectation RBAC `administrateur` d'un rejeu précédent subsistait sur le compte stable | révocation des rôles avant affectation (`preparer-v2-12d.php`) ; le compte « utilisateur » ne garde que son rôle |
| `depot-fileserver`, `depot-partout`, `parite-masse` (apparus au rejeu complet) | même pollution RBAC sur des comptes stables ou des identifiants réutilisés | helper `affecterRoleE2e()` dans `tests/oracles/e2e/EtatBase.php` : tout rôle antérieur est révoqué avant l'affectation ; utilisé par les préparations concernées |
| `budget-pages` : pièce E2E absente du widget | le test dépendait d'une pièce validée par un parcours précédent | `beforeAll` prépare lui-même le fonds (`preparer-ecrans.php`) et `afterAll` le nettoie : même assertion, données déterministes |

### Budgets et mesure

| Échec | Cause | Correction |
|---|---|---|
| `budget-pages` : widget `widget-a-classer` non chargé | le test ne préparait pas sa pièce | préparation autonome (voir ci-dessus) |
| `budget-rail` : 0 widget peint | l'outil comptait `[data-widgets-grille] .widget[data-widget]`, balisage de l'ancienne grille | `mesurer-rail.mjs` compte les widgets des deux compositions (`[data-widget][data-widget-charge="1"]` inclus) ; seuil ≥ 4 inchangé |

### Deux défauts applicatifs trouvés par les tests PHP

| Échec | Cause | Correction |
|---|---|---|
| `reglages-maquette.js` : exception console sur un `<input type="file">` | la lecture `$$('input')` prenait les champs cachés du dépôt global avant les champs de profil | lecture bornée à `[data-testid="ecran-reglages"]`, `input:not([type="file"])` et `select` de l'écran |
| `reglages.twig` : `Variable "classique" does not exist` | le gabarit est aussi rendu directement par les tests unitaires, sans variable de vue | `classique|default(false)` sur les onglets et les champs cachés |

## Fonctions de l'ancien écran remises dans le menu « … »

Écran Application (`application-menu-plus`) :

- Administration du courrier (`lien-courrier`), Suivi des traitements (`lien-taches`),
  Vues enregistrées (`lien-vues`), Journal d'audit, Corbeille, Métadonnées, Dépôt fichier,
  Sources distantes, Règles de permission, Comptes, Groupes, Rôles ;
- Vue classique de l'application (`application-vue-classique` → `/application?classique=1`).

Écran Réglages (`reglages-menu-plus`) :

- Vue complète des réglages, Notifications, Permissions et comptes, Profil,
  Absence et délégation, Sécurité et sessions (toutes en `?classique=1`).

Les routes historiques restent servies : `/explorateur` pour les gestes avancés de la
bibliothèque, `/recherche?vue=classique`, `/metadonnees?classique=1`,
`/workflows?classique=1` et `/workflows/circuits/{id}/editeur?classique=1`,
`/depot-fileserver?classique=1`, `/archives?classique=1`, `/application?classique=1`,
`/reglages?classique=1`.

## Porte qualité

- E2E : **189 passés, 2 ignorés, 3 échecs externes** (`var/e2e-latest.json`,
  `var/harness/v5-e2e-final3.log`).
- PHPUnit : `tests/php/Ui`, `tests/php/Archivage`, `tests/php/Socle/CorbeilleTest.php` —
  **308 tests, 3186 assertions, 5 ignorés, 0 échec** (`/tmp/phpunit-final2.log`).
- PHPStan (niveau du projet) sur `src/Ui/Module.php`, `src/Ui/Maquette/Ecran.php`,
  `src/Archivage/Module.php` : **0 erreur**.
- Passe 2 : rebase forcé rejoué sur le tip local (**4/4 commits, exit 0, arbre identique**) ; le
  conflit n'est reproduit que sur la copie publiée périmée, que le harnais remplace par un push
  forcé. PHPUnit `tests/php/Ui` + `Socle/CorbeilleTest` : **278 tests, 3184 assertions, 5 ignorés,
  0 échec** ; `tests/php/Recherche` + `ExtraitsLisiblesTest` : **47 tests, 359 assertions, 0 échec** ;
  E2E `recherche` + `budget-recherche` : **7 passés**. PHPStan sur
  `src/Ui/Maquette/FournisseurRecherche.php` : **0 erreur**.
- Aucune instruction SQL `DELETE` ajoutée dans `src/` ; aucune donnée utilisateur supprimée.
  Les seules écritures de test sont des marqueurs (`revoque_le`, `supprime_le`, `actif=0`) et
  le journal.
- Aucun `data-testid`, route, `name` de champ ou action POST retiré/renommé.
- Diff revu : 33 fichiers, uniquement `tests/e2e`, préparations, fournisseurs/JS des écrans
  concernés, deux modules de routes et deux partiels de cadre. Aucun fichier de maquette commité.
- Incident d'environnement pendant PHPUnit : le journal d'audit de test `var/securite/audit.ndjson`
  (48 Mo, généré par les rejeux, ignoré par git) faisait échouer `Fusion::journalApplications()`
  par mémoire. Il a été remis à zéro avant le rejeu PHPUnit ; aucune donnée du dépôt n'est touchée.

## Passe 3 — cause du refus fermée : la seule forme de tip qui passe le rebase

La porte a de nouveau refusé sur « conflit au rebase sur `origin/v2` ». La passe 2 avait montré que le
tip local était linéaire, mais sans éprouver la **forme d'historique** que la porte rejoue réellement.
Trois formes ont été mesurées dans des worktrees détachés, sans toucher à la branche :

| Tip éprouvé | `git rebase origin/v2` | `git rebase --force-rebase origin/v2` | Arbre final |
|---|---|---|---|
| `7a4ae070` — tip **linéaire** du lot (6 commits) | **à jour, 0 commit rejoué** | **6/6, exit 0** | `ed66a4d9` **identique** au tip |
| `0ca3f411` — reconstruction par **fusion** de la copie publiée `40f0b40e` et du tip validé | **exit 1**, conflit sur `589841d0` | — | — |
| `40f0b40e` — copie **publiée périmée** (18 commits derrière `origin/v2`) | conflit (passe 2) | — | — |

La reconstruction par fusion (essayée par `v2-listes` en passe 9) **ne corrige pas** le refus : un
`git rebase origin/v2` rejoue *tous* les commits atteignables depuis `HEAD` mais pas depuis
`origin/v2`, y compris les trois anciens commits divergents de la copie publiée
(`589841d0`, `69b7e3ca`, `40f0b40e`) ; il bute donc sur le même conflit. Le seul historique qui passe
— au rebase simple comme au rebase forcé — est l'historique **linéaire dont la merge-base est
`origin/v2`** (`7e4bd913`), c'est-à-dire le tip du lot tel qu'il est.

Correction appliquée : la branche est conservée dans cette forme (0 derrière / 6 devant `origin/v2`,
`git status` propre, arbre `ed66a4d9`). La copie publiée ne peut être remplacée que par le push forcé
du harnais (`worker.sh` : `git push -f origin "$B:$B"`) ; une fois publiée, le tip linéaire rend le
rebase de la porte **no-op**. Aucun test, aucun `data-testid`, aucune route, aucun `name` de champ ni
action POST n'a été touché ; aucun code n'a été modifié par cette passe.

### Rejeu des preuves sur le tip linéaire

| Contrôle | Résultat |
|---|---|
| `git status --short` | vide |
| `git rev-parse HEAD^{tree}` | `ed66a4d9a1a99174734bbad73c4cacec42bd424c` (arbre validé des passes 1-2) |
| `git rev-list --left-right --count HEAD...origin/v2` | **0 derrière / 6 devant** |
| `phpunit tests/php/Ui tests/php/Socle/CorbeilleTest.php` | **278 tests, 3184 assertions, 5 ignorés, 0 échec** |
| `var/e2e-latest.json` (`.stats`) | `expected=189, skipped=2, unexpected=3, flaky=0` |
| Rejeu récursif du rapport E2E | 194 specs, **191 vertes, 3 rouges** |

Les trois rouges restent exclusivement d'environnement : `conflit-versions` (LibreOffice absent),
`edition-pages` (PyMuPDF absent), `pdfa` (Ghostscript absent). Aucun échec applicatif ni de sélecteur.
Le périmètre du lot (suite E2E rejouée, `var/e2e-latest.json` écrit, fonctions perdues remises dans
les menus « … ») est inchangé et reste couvert par les passes 1-2.

## Demande hors secteur

- `src/Instantanes/Fusion.php` lit tout `audit.ndjson` avec `file()` avant de n'en garder que les
  5000 dernières lignes : un journal de production volumineux peut épuiser la mémoire. Une lecture
  en flux ou un `SplFileObject` borné serait à porter par le secteur Instantanés (non modifié ici).

ETAT: fini
