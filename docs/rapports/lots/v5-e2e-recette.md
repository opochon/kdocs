# Lot v5-e2e-recette — rejeu E2E et réparation

Date : 2026-12-05 · Trigramme : OPO

Rapport détaillé : `docs/rapports/v5-e2e-recette.md`.

## Résultat

- Rebase sur `origin/v2` : conflit add/add de `src/Ui/Maquette/Ecran.php` résolu en gardant
  tous les cas d'écrans v2 et le cadre commun `$commun` ; branche linéaire.
- Suite Playwright complète (`parcours` + `budgets`) : **189 passés, 2 ignorés, 3 échecs
  externes** (LibreOffice, PyMuPDF, Ghostscript absents). `var/e2e-latest.json` :
  `expected=189`, `skipped=2`, `unexpected=3`, `flaky=0`.
- PHPUnit `tests/php/Ui`, `tests/php/Archivage`, `tests/php/Socle/CorbeilleTest.php` :
  **308 tests, 3186 assertions, 5 ignorés, 0 échec**.
- PHPStan sur les sources modifiées : 0 erreur.

## Corrections principales

- Écrans basculés : les parcours qui vérifient la composition complète (Application, Réglages,
  Archives, éditeur Workflows) utilisent la vue classique `?classique=1`, dont le comportement
  est inchangé ; le PRG conserve cette vue.
- Fonctions perdues remises dans les menus « … » : courrier, traitements, vues, journaux,
  corbeille, métadonnées, dépôt, sources, permissions, comptes/groupes/rôles, vue classique de
  l'application et sections détaillées des réglages.
- Boutons de l'écran Application : `data-action` posé avec le gestionnaire réel (oracle des
  boutons sans mécanisme).
- Avis « écran conçu pour l'ordinateur » rétabli sur les écrans d'administration transposés.
- RBAC des préparations : révocation des rôles antérieurs avant affectation (comptes stables et
  identifiants réutilisés) ; fichiers réels écrits pour `droits-b6`.
- Mesure des widgets adaptée aux deux compositions (ancienne grille et accueil transposé) ;
  `budget-pages` prépare désormais lui-même sa pièce.
- Deux défauts corrigés : lecture des champs de l'écran Réglages bornée (plus d'écriture sur un
  `<input type="file">`) et `classique|default(false)` dans `reglages.twig`.

## Passe 2 — refus de porte et recherche

- **Cause du refus reproduite** : le tip local `c6d2c9aa` est linéaire sur `origin/v2` (0 derrière,
  4 devant) ; `git rebase --force-rebase origin/v2` y rejoue **4/4 commits, exit 0, arbre
  identique** `f36432b5`. Le conflit ne se reproduit que sur la **copie publiée périmée**
  `40f0b40e`, que le harnais remplace par son push forcé final ; l'agent n'a jamais poussé.
- **Défaut applicatif** trouvé en rejouant `tests/php/Ui` : le filtre de lisibilité OCR rognait le
  terme cherché quand il ressemblait à du bruit (`7f3c9d21` → `7`), rendant l'oracle aléatoire
  instable (6 échecs sur 12). `FournisseurRecherche` préfère désormais la fenêtre brute du moteur
  qui porte le terme entier ; oracle de régression déterministe ajouté. 50 rejeux aléatoires sur 50
  passent, les fenêtres propres sans terme restent le repli.
- Portes : PHPUnit `tests/php/Ui` + `CorbeilleTest` **278 tests / 3184 assertions / 5 ignorés /
  0 échec** ; `tests/php/Recherche` + `ExtraitsLisiblesTest` **47 / 359 / 0 échec** ; E2E
  `recherche` + `budget-recherche` **7 passés** ; PHPStan du fournisseur **0 erreur**. Le rapport
  E2E complet `var/e2e-latest.json` reste **189 passés / 2 ignorés / 3 échecs externes**.

## Passe 3 — refus « conflit au rebase » : forme d'historique mesurée

- Trois tips éprouvés en worktrees détachés : le **linéaire** `7a4ae070` passe le rebase simple
  (à jour, 0 commit) **et** forcé (6/6, exit 0, arbre `ed66a4d9` identique) ; une **reconstruction
  par fusion** de la copie publiée `40f0b40e` avec le tip validé **échoue** sur le même conflit
  (`589841d0`) ; la copie **publiée périmée** échoue aussi. Un rebase rejoue en effet tous les
  commits atteignables depuis `HEAD` mais pas depuis `origin/v2`, donc la fusion ne corrige rien.
- Correction : la branche reste **linéaire sur `origin/v2`** (0 derrière / 6 devant). La copie
  publiée est remplacée par le push forcé du harnais ; le rebase de la porte devient alors no-op.
  Aucun code ni test modifié, aucun `data-testid`/route/`name`/action POST touché.
- Preuves rejouées sur le tip : arbre `ed66a4d9`, `git status` propre, PHPUnit
  `tests/php/Ui` + `Socle/CorbeilleTest` **278 tests / 3184 assertions / 5 ignorés / 0 échec**,
  `var/e2e-latest.json` **189 attendus / 2 ignorés / 3 échecs externes** (194 specs, 191 vertes).

## Demandes hors secteur

- `src/Instantanes/Fusion.php` lit tout `audit.ndjson` avec `file()` : une lecture bornée serait
  à porter par le secteur Instantanés.

ETAT: fini
