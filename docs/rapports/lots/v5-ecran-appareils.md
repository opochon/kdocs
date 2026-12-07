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
- `phpunit tests/php/Ui` : 305 tests, 2 échecs **antérieurs au lot et variables** (`ApplicationSauvegardeTest`,
  date écrite en dur — reproduit sur `origin/v2` ; puis `PdfaEcranTest` ou `JournauxPerformanceTest` selon
  la charge du poste, verts isolément). Détail et preuves : rapport §9.

ETAT: fini
