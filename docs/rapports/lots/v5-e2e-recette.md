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

## Demandes hors secteur

- `src/Instantanes/Fusion.php` lit tout `audit.ndjson` avec `file()` : une lecture bornée serait
  à porter par le secteur Instantanés.

ETAT: fini
