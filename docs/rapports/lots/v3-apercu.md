# Lot v3-apercu — À traiter et Recherche en trois zones

Date : 04-12-2026 · Agent : DeepCode (OPO) · Branche : `ged/v3-apercu` · Aucun push.

## 1. Mission

Recomposer `/a-traiter` et `/recherche` sur le modèle SharePoint / M-Files déjà installé (coque
Fluent 2) : liste compacte à gauche, aperçu central PDF.js sans iframe, propriétés ou classement à
droite ; largeurs réglables et mémorisées ; sélection sans rechargement avec `pushState` ; flèches
précédent/suivant et préchargement ; défilement continu par pages serveur de 50 ; classement
proposable éditable dans le volet droit d'À traiter ; terme de recherche surligné et occurrence
suivante dans l'aperçu ; dépôt fichier à l'heure de `Europe/Zurich`.

Contraintes respectées : aucun `data-testid`, route, `name` de champ ni action POST retiré ou renommé ;
aucun test affaibli ; aucun écran hors lot modifié (hors corrections transverses indispensables :
formateur d'heure et cibles tactiles) ; aucun `git push`.

## 2. Avant / après

| Écran | Avant le lot | Après le lot |
|---|---|---|
| `/a-traiter` | 0 écart R1..R9, mais file + aperçu + formulaire empilés, pas de sélection sans rechargement, pagination classique | 3 zones, 0 écart R1..R9, sélection instantanée, défilement continu |
| `/recherche` | 0 écart R1..R9, résultats en grande colonne, aperçu absent ou éloigné | 3 zones, 0 écart R1..R9, aperçu PDF.js, terme surligné, défilement continu |
| `/recherche?q=maintenance` | 0 écart | 0 écart |

Mesures finales (`tools/ui/verifier-ecrans.mjs`, captures `var/ui/`) :

```
/a-traiter                 0 écart
/recherche                 0 écart
/recherche?q=maintenance   0 écart
TOTAL 0
```

## 3. À traiter — composition et comportements

- En-tête `h1` + phrase grise, barre `.actions` sous le titre avec UN primaire (« Déposer des
  documents »), bilan en trois cartes puis ligne compacte au pouce.
- Trois zones : `volet-file` (liste), `volet-apercu` (visionneuse PDF.js historique, mêmes commandes
  d'édition que la fiche), `volet-proposition` (classement éditable). Aucun iframe.
- Poignées de redimensionnement dans le volet central ; largeurs `--col-gauche` / `--col-droite`
  mémorisées dans `localStorage` sous une clé par écran, avec `try/catch` (mode privé toléré).
- Sélection d'une ligne : `pushState` sur `?doc=<id>`, fragment serveur `?volet=1` (même partiel que
  le rendu initial), remplacement de `[data-zone-apercu]` et `[data-zone-proposition]`, ré-
  initialisation de la visionneuse. Aucun rechargement de page.
- Flèches haut/bas : pièce précédente/suivante ; le suivant est préchargé (fragment + fichier).
  Mesure : **2 ms** entre la touche et le nouveau titre avec un fragment déjà en cache (budget 400 ms).
- Défilement continu : pages de 50 (`?liste=1&decalage=…`), compteur et bilan toujours ceux de la
  file entière ; sentinelle `data-suite` observée, pas de doublon.
- Classement proposé : champs `type`, `émetteur`, `titre`, `date`, `montant` conservés ; Entrée
  valide et passe au suivant ; « Corriger » et « Passer » conservés ; `data-testid` inchangés.
- Lignes : `table.table` sans champ ni pile de boutons ; date replacée dans la ligne secondaire pour
  laisser le titre respirer ; un seul menu d'actions par ligne.

## 4. Recherche — composition et comportements

- En-tête : champ de recherche dans le bandeau, phrase de résultat, actions (« Rechercher »,
  « Enregistrer comme vue », « Colonnes »).
- Trois zones : résultats à gauche, aperçu au centre, propriétés du résultat à droite. Filtres
  repliés dans un `details` au-dessus des résultats (ouverts au clic), pas en quatrième colonne.
- Sélection : `/explorateur/document/{id}` (mêmes droits `documents:lire`), puis `afficher()` de
  `apercu/aiguilleur.js` sur `[data-apercu-contenu]`. Le terme est pré-rempli dans la recherche
  PDF.js, surligné dans la couche texte (`.bg-warning`), et `apercu-pdf-occurrence` saute à la page
  suivante qui le contient.
- Lien « Documents semblables » visible sous l'extrait (contrat mobile V2-10e), avec le même
  `data-testid` et la même destination ; il n'est plus enfermé dans le menu « … ».
- Défilement continu : `Requete` accepte `decalage` (normalisé ≥ 0), `Service::classer()` rend une
  tranche du même classement ; deux pages de 50 ne se chevauchent pas. Oracle `PaginationTest`
  (60 résultats : 50 + 10, total 60, aucune intersection).

## 5. Heure d'affichage — Dépôt fichier

Un seul formateur : `Ged\Ui\Horodatage::afficher()`.

- fuseau : `APP_FUSEAU_AFFICHAGE`, défaut `Europe/Zurich` ;
- format par défaut `d.m.Y H:i:s`, surchargeable ;
- stockage inchangé (UTC en base) ;
- filtre Twig `|heure(...)` pour les gabarits ;
- `EcranDepot` et les écrans Application / Corbeille / Tableau de bord / Widgets passent par lui ;
- `HorodatageTest` : UTC → Zurich, format court, réglage `UTC`, valeur vide et valeur illisible.

Le défaut constaté (10:28 au lieu de 11:28) est couvert par le test et corrigé.

## 6. Portes qualité (ECC)

| Porte | Résultat |
|---|---|
| Analyse statique | PHPStan niveau 6 : **0 erreur** |
| PHPUnit Ui | **95 tests / 473 assertions, OK** |
| PHPUnit Recherche | **32 tests / 176 assertions, OK** |
| PHPUnit DepotFileserver | **33 tests / 160 assertions, OK** |
| Playwright a-traiter | **4/4** (fonds réel, sélection/flèches sans reload, clavier, Passer) |
| Playwright recherche | **5/5** (dont sélection + aperçu + surlignage, semblables) |
| Playwright listes-v2 | **4/4** |
| Playwright mobile iPhone + Pixel | **2/2** (cibles ≥ 44 px, aperçu au-dessus, file repliable) |
| Playwright edition-pages | **2/2** (`CMD4_PYTHON=python`) |
| Playwright budgets | **4/4** (recherche 830 ms, seuil 1 s) |
| `node --check liste-apercu.js` | OK |
| TDD | oracles rouges d'abord : `ATraiterPaginationTest`, `PaginationTest`, `HorodatageTest`, specs E2E sélection/aperçu |

Revue ciblée ECC :

- **php-reviewer** : pas de duplication de logique de validation (le fragment réutilise le formulaire
  et le POST existants) ; une seule source de pagination par écran ; `Horodatage` central.
- **security-reviewer** : aucune route ni permission ajoutée ; les fragments restent sous le garde de
  `/a-traiter` et `/recherche` ; la fiche d'aperçu passe par `/explorateur/document/{id}` et ses
  droits `documents:lire` ; pas de `innerHTML` avec donnée utilisateur, messages en `textContent` ;
  CSRF du formulaire conservé.
- **silent-failure-hunter** : erreurs de fragment et d'aperçu nommées à l'écran
  (`apercu-erreur`, message explicite), réponse non-200 signalée, pas de `catch` muet ; le jeton de
  génération empêche une réponse lente d'écraser une sélection plus récente.

## 7. Limites et écarts assumés

- L'aperçu d'À traiter utilise la visionneuse PDF.js historique (`visionneuse.moteur`) et non le
  module d'aiguillage : c'est le même moteur PDF.js, sans iframe, et cela conserve le menu d'édition
  de pages et tous ses `data-testid` (exigence du lot). L'aiguilleur est utilisé pour Recherche.
- Le test `maquettes.spec.ts` « page inconnue » reste rouge pour une cause hors lot : la route
  inconnue rend 404 au lieu du 403 attendu. Aucun fichier de routage n'a été touché par ce lot.
- Les vignettes générées par les tests ont été nettoyées ; le corpus n'est pas modifié.

## 8. Commits (branche `ged/v3-apercu`, aucun push)

| Commit | Contenu |
|---|---|
| `71eda90` | `ui: /a-traiter en trois zones, aperçu sans rechargement (OPO)` |
| `20fe0bd` | `recherche: trois zones, aperçu PDF.js et défilement continu (OPO)` |
| `1f26850` | `ui: un seul formateur d'heure en Europe/Zurich (OPO)` |
| ce commit | `docs: rapport du lot v3-apercu (OPO)` |

Preuves : `var/ui/` (captures), `var/ui-final/`, `var/ui-final2/`, `var/ui-final3/`.

## 9. Passe 2 — contre-vérification (04-12-2026)

Reprise sans modification de code : le périmètre était déjà commité. Les preuves ont été rejouées sur
un serveur neuf (`DB_NAME=gedv2_test`, `APP_ENV=test`, `STORAGE_ROOT=tests/corpus/apercu/documents`,
`php -S 127.0.0.1:8871`) après `php tests/e2e/preparer-ecrans.php`.

| Vérification | Résultat |
|---|---|
| `verifier-ecrans.mjs --ecrans /a-traiter,/recherche,/recherche?q=maintenance` | **0 écart** sur les trois écrans (statut 200) |
| `phpunit tests/php/Ui` | **95 tests / 473 assertions, OK** |
| `phpunit tests/php/Recherche` | **32 tests / 176 assertions, OK** |
| `phpunit tests/php/DepotFileserver` | **33 tests / 160 assertions, OK** |
| `phpunit --filter Horodatage` | **5 tests / 13 assertions, OK** |

Le corpus de test a été remis à son état committé (`nettoyer-ecrans.php`, puis suppression des
vignettes générées) : arbre de travail propre. Aucun élément du périmètre ne reste ouvert.

ETAT: fini
