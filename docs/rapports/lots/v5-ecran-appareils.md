# Lot v5-ecran-appareils — note de lot

L'écran Appareils reliés (`/reglages/appareils`) est branché sur la maquette :
`FournisseurAppareilsRelies`, entrée au `Registre`, `Bascule::repondre` dans
`EcranAppareils::afficher()`, gabarit composé `pages/AppareilsRelies.twig`.

Rapport complet (écarts, mesures, portes, limites) :
[`docs/rapports/v5-ecran-appareils.md`](../v5-ecran-appareils.md).

- `verifier-ecrans.mjs` : 0 écart à 1440 et 1280 px (R1–R13).
- `ecart-maquette` : entête 88,0 / rail 89,5 / corps 91,8 / volet 95,7 % (référence locale
  du cadre validé Réglages, capture AppareilsRelies absente sur M4 — voir le rapport).
- `phpunit tests/php/Edition` : 81 tests / 321 assertions OK.
- `phpunit tests/php/Edition + les quatre oracles Ui du lot` (rejeu tentative 1) : 108 tests / 2 526 assertions OK.
- `phpunit tests/php/Ui tests/php/Edition` (tentative 3, après rebase sur `origin/v2` `c6eaa0c7`) :
  **387 tests / 4 739 assertions OK** — plus aucun échec.
- `phpstan analyse --memory-limit=2G` (projet complet) : 0 erreur.
- Conflit de rebase supprimé : le lot ne modifie plus `tests/php/Ui/ApplicationSauvegardeTest.php`
  (oracle du lot v5-chirurgie-1, qui vit dans `origin/v2`) ; `fluent-ged.css` porte les deux blocs
  localisés (sélecteurs disjoints). Détail et preuves : rapport §10.
- Correctif d'outil trouvé au rejeu : `tools/ui/rendre-maquette.php` n'injecte plus les 5 feuilles
  dans les pages transposées (21 gabarits identiques octet à octet à `origin/v2`) ; seul
  `AppareilsRelies` les reçoit.

ETAT: fini
