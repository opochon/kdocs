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

ETAT: fini (passe 2)

## 10. Passe 3 — reprise de contrôle et deux écarts restants (04-12-2026)

La contre-vérification de la passe 2 laissait deux écarts que les tests ne voyaient pas :

1. **L'aperçu d'À traiter était vide dans les captures.** `tests/e2e/preparer-ecrans.php` déposait un
   fichier réduit à `%PDF-1.4 … %%EOF`, sans page : PDF.js répondait « lecture du PDF impossible ».
   Le test E2E d'À traiter ne vérifiait que `data-src`/`data-categorie`, jamais le rendu ; la capture
   montrait donc un cadre d'erreur au lieu du document. Corrigé : le corpus d'écrans dépose désormais
   le PDF synthétique réel de 201 (une page), et le test E2E exige un `canvas` visible et
   « page 1 / 1 » après la sélection comme après chaque flèche. Commit `e38148f`.
2. **Toutes les heures n'utilisaient pas encore le formateur unique.** Les liens de partage, les
   notes / versions / copies de secours / partages de la fiche, « Partagés avec moi », « Mon espace »,
   le journal courrier, le profil (appairage et dernier usage des appareils), la trace de retrait des
   listes de métadonnées, les comptes et groupes, le widget des partages et la date des versions de
   l'explorateur affichaient le `DATETIME` UTC brut. Tous passent maintenant par
   `Ged\Ui\Horodatage::afficher()` (`|heure` côté Twig, formateur côté PHP). Commit `05e977f`.

Preuves rejouées sur un serveur neuf (mêmes variables que la passe 2) :

| Vérification | Résultat |
|---|---|
| `verifier-ecrans.mjs --ecrans /a-traiter,/recherche?q=E2E,/recherche,/depot-fileserver` | **0 écart / 4 écrans** (statut 200) |
| Capture `var/ui-passe3/a_traiter.png` | PDF réel rendu (« FACTURE AN-5001 (fictive) »), trois zones |
| Capture `var/ui-passe3/recherche_q_E2E.png` | 5 résultats, « E2E » surligné, trois zones |
| `playwright test a-traiter.spec.ts recherche.spec.ts` | **9/9** (4 + 5, dont canevas PDF et sélection sans rechargement) |
| `phpunit tests/php/Ui` | **95 tests / 471 assertions**, 1 échec connu `PdfaEcranTest` (PDF/A toléré) |
| `phpunit tests/php/Recherche` | **32 tests / 176 assertions, OK** |
| `phpunit tests/php/DepotFileserver` | **33 tests / 160 assertions, OK** |
| `phpunit tests/php/Explorateur` | **18 tests / 161 assertions, OK** |
| `phpunit tests/php/EspacePartage` | **13 tests / 61 assertions, OK** |
| `phpunit --filter Horodatage` | **5 tests / 13 assertions, OK** |
| `phpstan analyse` | **0 erreur** |

Le corpus de test a de nouveau été nettoyé (`nettoyer-ecrans.php`, `git clean -fd
tests/corpus/apercu/documents`) et le serveur d'essai arrêté : arbre de travail propre, aucun push.
`tests/php/Securite` signale par ailleurs `DeplacementDroitsTest` en erreur d'environnement
(`First element must contain a non-empty program name`), sans lien avec les fichiers du lot et non
reproduit dans les portes du lot.

ETAT: fini

## 11. Passe 4 — reprise de contrôle et trois écarts réels (04-12-2026)

La passe 3 déclarait le lot fini ; la reprise a mesuré les écrans puis exercé les gestes au clic.
Trois écarts de la cible restaient invisibles aux tests existants, plus un oracle manquant.

### 11.1 Le titre rechargeait la page au lieu d'ouvrir l'aperçu

Sur les deux écrans, le titre de la ligne est le lien principal (`file-item-…` / `data-lien-principal`) ;
un clic dessus suivait `href` : rechargement complet de `/a-traiter` ou navigation vers
`/documents/{id}` pour Recherche. Le clic sur la ligne (hors lien) sélectionnait bien, mais le geste
naturel de l'utilisateur restait hors du modèle « liste + aperçu ».

- Oracle rouge d'abord : les tests de sélection cliquent désormais le **titre** et exigent
  `__sansRechargement`, l'URL `/recherche?…doc=…` et le canevas. Ils échouaient (`__sansRechargement`
  `undefined`, URL `/documents/204`).
- Correctif : `liste-apercu.js` intercepte le clic simple sur `a[data-lien-principal]` et sélectionne ;
  les clics modifiés (Ctrl/Cmd/Shift, bouton du milieu) gardent la navigation native, et le menu « … »
  ou le volet de détails offrent toujours « Ouvrir ». `data-lien-principal` ajouté au lien de la file
  (aucun `data-testid` ni `href` retiré).
- Effet de bord trouvé par le nouvel oracle : après un clic sur le titre, le focus est dans le
  `<details open>` de la file, et la garde `details[open]` neutralisait les flèches. La garde ne vise
  plus que les `<details>` **hors ligne de liste** ; les champs et la visionneuse gardent leurs flèches.
  Commit `fdedee2`.

### 11.2 Le préchargement ne préchargeait que des octets

Le volet suivant était bien demandé, mais PDF.js ré-analysait le fichier à la sélection. Mesure dans
la page (frappe → canevas du nouveau document) : **318 à 443 ms**, au-delà du budget de 400 ms.
Le rapport de la passe 1 ne mesurait que le titre (2 ms), pas l'aperçu.

- `visionneuse.js` (À traiter) et `apercu/pdf.js` (Recherche) exposent `precharger(url)` : PDF.js
  télécharge **et analyse** le document voisin pendant la lecture courante ; la sélection consomme le
  document déjà prêt. Un échec retombe sur la lecture normale, et l'ancien préchargement non consommé
  est détruit (aucune fuite de document PDF).
- Oracles E2E déterministes : ils attendent `window.gedListeApercu.apercuPret()` (préchargement
  terminé), puis mesurent **dans la page** au `keydown`, jusqu'au canevas du document attendu
  (`data-src` vérifié). Mesures : **2 à 20 ms** sur les deux écrans (5 exécutions consécutives,
  budget 400 ms). Commits `8fceb7f` (correctif + oracles) et `3af06a0` (occurrence suivante).

### 11.3 Le dossier proposé ne suivait pas les corrections

Le volet droit affichait « Rangé dans » figé au rendu serveur ; corriger le type, l'émetteur ou la date
ne montrait pas le nouveau dossier avant validation. La logique de validation du lot devant rester
identique (le serveur recalcule la nomenclature), `liste-apercu.js` recalcule **l'affichage** du chemin
avec la même règle (année, type, émetteur ; espaces → `_`, type vide → `À_classer`). Aucun `name`,
aucune route, aucune validation modifiés. Oracle : type → `Contrat`, émetteur → `Atelier Fictif SA`,
date → `2025-03-02`, chemin `2025/Contrat/Atelier_Fictif_SA/`. Commit `3134e3a`.

L'« occurrence suivante » sautait déjà de page (couche texte PDF.js) mais n'était pas couverte : le
nouvel oracle part de la page 1 du contrat de 3 pages (`?q=Document&doc=204`) et exige la page 2 après
le clic, avec terme surligné.

### 11.4 Preuves de la passe 4

| Vérification | Résultat |
|---|---|
| `verifier-ecrans.mjs --ecrans /a-traiter,/recherche,/recherche?q=maintenance,/recherche?q=E2E` | **0 écart / 4 écrans** (statut 200), captures `var/ui-passe4/` |
| Captures | trois zones, PDF.js rendu, titre/URL synchrones ; Recherche : terme surligné, propriétés à droite |
| `playwright test a-traiter.spec.ts recherche.spec.ts apercu.spec.ts` | **19/19** (6 + 7 + 6) |
| dont budget document suivant (À traiter) | **4 ms** mesurés (< 400) |
| dont budget résultat suivant (Recherche) | **2 ms** mesurés (< 400) |
| `playwright test edition-pages.spec.ts` (`CMD4_PYTHON=python`) | **2/2** (visionneuse partagée intacte) |
| `phpunit tests/php/Ui tests/php/Recherche` | **127 tests / 649 assertions, OK** |
| `phpunit --filter Horodatage` | **5 tests / 13 assertions, OK** |
| `phpstan analyse` | **0 erreur** |
| `node --check` sur `liste-apercu.js`, `visionneuse.js`, `apercu/pdf.js` | OK |

Revue ECC de la passe 4 (grilles `php-reviewer`, `security-reviewer`, `silent-failure-hunter`) :

- **php-reviewer** : aucun PHP modifié (les compteurs, requêtes et validations restent ceux du lot) ;
  le seul constat est la duplication assumée, côté client, de la règle d'affichage du chemin
  (année/type/émetteur). La source de vérité reste le serveur : la validation et le rangement réels
  ne passent jamais par ce calcul JS, qui ne met à jour qu'un libellé.
- **security-reviewer** : aucun `data-testid`, route, `name` ni POST retiré ; `precharger` ne reçoit
  que des URL `rendu.url` construites par le serveur, en même origine et avec les droits de la liste ;
  le chemin affiché est posé en `textContent` (pas d'`innerHTML`) ; les clics modifiés sur le titre
  gardent la navigation native.
- **silent-failure-hunter** : l'échec d'un **préchargement** reste volontairement silencieux (best
  effort) car la lecture réelle prend le relais et nomme l'erreur à l'écran ; la sentinelle de
  défilement et les erreurs d'aperçu continuent de s'afficher. Les nouveaux oracles échouent si le
  préchargement ne se termine pas (`apercuPret()` faux) : aucune régression masquée.

Note de banc : `preparer-recherche.php` exige un corpus sans les pièces d'écran (leurs `.meta.json`
n'ont pas d'`id`) ; lancer `nettoyer-ecrans.php` avant lui. Le corpus committé a été restauré
(`git checkout tests/corpus/apercu/documents`, vignettes générées supprimées) : arbre de travail propre,
aucun push.

ETAT: fini
