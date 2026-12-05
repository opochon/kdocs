# Lot v5-visionneuse-reelle — la visionneuse montre le vrai document

Date : 05.12.2026 · trigramme OPO.

## Symptôme constaté

Sur `/a-traiter`, la zone centrale rendait le composant `Piece` de la maquette : facture
d'exemple « Exemple Sàrl », « Facture n° 107 », ligne « Prestation principale 0.00 », QR de
démonstration, alors que le document sélectionné était un courriel ou un PDF réel du fonds.
Le même défaut existait dans le volet Aperçu de `/documents` et, côté client seulement, sur
`/documents/{id}` (la miniature remplaçait la pièce après chargement, mais le HTML serveur
contenait encore la pièce factice).

## Correction

La correction passe par le fournisseur et le composant de framework, pas par une retouche
libre du gabarit généré :

- **Fournisseurs** : `FournisseurATraiter`, `FournisseurMain` et `FournisseurFiche` lisent
  désormais l'aperçu réel décidé par `Ged\Ui\Rendu` (`url`, `catégorie`, `pages`) et
  l'exposent hors du contrat de clés `renderVals()` (les clés rendues restent exactement
  celles de la maquette, vérifiées par les oracles existants).
- **`Ecran`** : le rendu reçoit un tableau `$apercu` optionnel et l'injecte dans les
  inclusions `Piece` qui MONTRENT le document sélectionné. Les inclusions de type vignette
  (`r.*`, `x.*`) ne reçoivent pas cet aperçu.
- **`Piece.twig`** devient un répartiteur :
  1. aperçu réel disponible → `Apercu.twig` (surface `data-visionneuse` servie par
     `Ged\Apercu`, pilotée par `visionneuse.js` : zoom, pages, rotation, plein écran) ;
  2. miniature disponible → `Vignette.twig` (vraie première page) ;
  3. aucun aperçu → `PieceRepli.twig` avec le **titre et le type réels**, sans montant, sans
     émetteur d'exemple, sans QR ;
  4. planche de référence `?ecran=pieces` → `PieceMaquette.twig` (seul usage où la pièce de
     démonstration est attendue).
- **`visionneuse.js`** : la portée des contrôles est le `main` de l'écran transposé (barre de
  la maquette hors de la surface d'aperçu), avec les alias `pivoter` / `plein-ecran` et la
  mise à jour des indicateurs de page de l'écran.
- **Main** : la vue Vignettes ne rend plus de fausses factures ; chaque tuile demande la
  miniature réelle (`/documents/{id}/miniature`) et retombe sur le titre/type réels si elle
  manque.
- **Surlignage « lu sur la pièce »** : le clic d'une justification appelle
  `visionneuse.allerZone(page, zone)` quand la visionneuse est présente ; les coordonnées
  normalisées écrites avec la proposition atteignent la vraie page et le vrai passage.

### Gabarits transposés

Aucune régénération globale n'a été lancée : `tools/ui/transposer.py` produirait un arbre
différent des gabarits déjà localisés par les lots précédents (data-testid, scripts, focus).
Les modifications sont localisées aux seules zones visionneuse :

- `ATraiter.twig` : la barre indique le nombre réel de pages (`N page(s)`), et l'ancien
  conteneur `[data-testid="apercu"]` ne duplique plus la racine de la visionneuse.
- `Main.twig` : la tuile Vignettes reçoit `titre`, `type` et l'URL de miniature du bon
  document (identifiant lu dans le style `--ged-id` de la ligne, sans nouvelle clé de
  contrat).

Ces deux modifications sont l'équivalent de ce qu'émettrait le transposeur pour une pièce
« document réel » ; le détail est dans le diff et le composant `Piece`.

## Mesures d'écran (verifier-ecrans, 1440 px)

Chaque écran mesuré seul — `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871
--ecrans <route> --captures var/ui/verif-final-visionneuse` :

| Écran | Avant | Après |
|---|---|---|
| `/a-traiter` | 1 écart (R11, cadre) + pièce factice | **0 écart** |
| `/documents/209` | 0 écart R1-R13, mais miniature cliente | **0 écart**, vrai PDF rendu |
| `/documents?doc=209` | 0 écart R1-R6, pièce factice dans le volet | **0 écart**, vrai PDF + barre zoom/rotation/page/plein écran |

Mesure groupée `/a-traiter` + `/documents/209` : **TOTAL 0** (R10 compris).
Mesure groupée avec `/documents?doc=209` : 2 écarts R10 sur l'en-tête et le menu de Main.
Ce n'est pas la visionneuse : Main conserve son en-tête/menu inline de la maquette
`Main.dc.html`, alors que les autres écrans utilisent `Entete.twig`/`Rail.twig`. C'est le
chantier du lot de cadre commun (`v5-cadre`) ; il est signalé en « demande hors secteur »
ci-dessous, pas corrigé ici pour ne pas modifier un composant partagé en cours de lot.

## Écart-maquette

`node tools/ui/ecart-maquette.mjs --ecrans ATraiter,Fiche --captures var/ui/ecart-visionneuse
--reference <reference-1600>` :

| Écran | En-tête | Rail | Corps | Volet |
|---|---:|---:|---:|---:|
| ATraiter | 87,0 % | 94,6 % | **89,4 %** | 93,7 % |
| Fiche | 91,6 % | 93,7 % | **89,2 %** | 89,8 % |

Toutes les zones restent ≥ 85 %. L'écart attendu dans la zone de la visionneuse (le vrai
document remplace la pièce de démonstration) est absorbé dans le corps : il ne fait pas
descendre la zone sous le seuil. La référence `ATraiter` manquait dans
`~/maquettes-kged/reference-1600` ; elle a été reconstruite pour la mesure à partir de
`captures/ATraiter.png` (recadrage de la barre d'émulateur, 1600 × 892), sans être commitée.

## Tests

- Nouveau `tests/php/Ui/VisionneuseReelleTest.php` (5 tests, 45 assertions) : pages
  `/a-traiter`, `/documents/{id}`, `/documents?doc={id}` avec un document réel → présence de
  `data-visionneuse` et de `data-src="/documents/{id}/apercu/fichier"`, absence de
  « Exemple S », « Prestation principale », « Facture n° 107 » ; repli sans aperçu → titre et
  type réels ; repli sans aperçu **ni titre** → « Document sans titre », jamais la pièce de
  démonstration (passe 2).
- `php vendor/bin/phpunit tests/php/Ui` : **232 tests, 1 463 assertions, 5 sautés — OK**.
- `php vendor/bin/phpunit tests/php/Fiche tests/php/Apercu tests/php/Explorateur` :
  **95 tests, 585 assertions, 2 sautés, 3 dépréciations d'environnement — OK**.
- `php vendor/bin/phpstan analyse src/Ui/Maquette src/Ui/Ecrans.php src/Explorateur/Module.php --memory-limit=1G` :
  **0 erreur**.
- Playwright :
  - `maquettes.spec.ts` + `documents-v5.spec.ts` : **20 passed** (dont la Fiche 201 : vrai
    PDF rendu, plus de miniature factice).
  - `ecrans-reels.spec.ts --grep visionneuse` : À traiter **passed**, Fiche document
    **passed**. Le parcours « Bibliothèque » (`/explorateur`, ancien écran) échoue sur son
    propre lecteur, hors lot et inchangé.
  - `ecrans-reels.spec.ts --grep Accords` : **passed** (`1 page`, `3 pages`, `13 pages`).
  - `apercu.spec.ts` : **6 passed** (visionneuse autonome inchangée : page 2 au clavier,
    zoom, rotation, images).
- Deux tests E2E qui vérifiaient l'ancien balisage ont été **renforcés** : ils exigent
  désormais `data-src` sur la route réelle et un canvas `visionneuse-canvas-1` rendu, au lieu
  d'une miniature ou d'une iframe.

## Porte qualité (ECC)

- Aucun `data-testid`, route, `name` de champ ni action POST retiré : `apercu`, `apercu-pages`,
  `visionneuse-page`, `visionneuse-pages` sont conservés (déplacés dans le composant de
  visionneuse).
- Aucune instruction SQL `DELETE` ajoutée dans `src/` ; aucune donnée utilisateur effacée.
- PHPStan niveau 6 : 0 erreur sur les fichiers touchés.
- `declare(strict_types=1)` conservé ; les erreurs d'aperçu restent nommées par
  `visionneuse.js` (« aperçu indisponible : … »), aucun 500 muet ajouté.
- Le seul `catch` ajouté côté JS (`allerZone(...).catch(() => {})`) évite une promesse
  rejetée non gérée ; la cause d'un échec de rendu reste affichée par `afficherErreur`.

## Passe 2 (correcteur) — fermeture du dernier chemin vers la pièce factice

La passe 1 laissait un cas non couvert par son propre contrat : `Piece.twig` retombait sur
`PieceMaquette.twig` dès que `titre` était vide, et non seulement sur la planche
`?ecran=pieces`. Un document réel sans aperçu **ni titre** (format non rendable, ancienne
fiche) affichait donc encore l'émetteur et le montant du contrat de démonstration
(« Informatique des Monts Sàrl », « 4 800.00 »).

Correction au même endroit que la passe 1 :

- `Piece.twig` : la pièce de démonstration n'est rendue que si le drapeau explicite
  `maquette_demo` est vrai ; sinon le repli `PieceRepli.twig` nomme l'absence
  (« Document sans titre ») et n'invente aucune valeur.
- `Ecran` : `ecranCourant` retient l'écran rendu ; `composant('Piece', …)` ne pose
  `maquette_demo` que pour `Pieces` (planche de référence). Les autres écrans, y compris
  lorsqu'ils réutilisent un `_inc` fourni par `valeurs/Pieces.json`, ne l'obtiennent jamais.
- Test rouge d'abord (`testSansApercuNiTitreLeRepliNEmpruntePasLaPieceDeDemonstration`),
  puis vert : repli présent, « Document sans titre », absence de « Exemple S »,
  « Informatique des Monts » et « 4 800.00 ».

Vérifications de la passe 2 sur le HEAD courant :

- `node tools/ui/verifier-ecrans.mjs` sur `/a-traiter`, `/documents/1173`,
  `/documents?doc=1173` : **0 écart R1-R13** sur les deux premiers, **2 R10** sur Main
  (en-tête/menu inline, demande hors secteur inchangée ci-dessous) ; TOTAL 2.
- Captures relues : le PDF réel du document 1173 s'affiche dans les trois zones, aucun
  libellé de facture fictive.
- `ecart-maquette.mjs` (référence 1600 × 892 reconstruite hors dépôt) : ATraiter
  en-tête 87,0 / rail 94,6 / corps 89,4 / volet 93,7 ; Fiche 91,6 / 93,7 / 89,2 / 89,8 —
  **toutes les zones ≥ 85 %**.
- `php vendor/bin/phpunit tests/php/Ui` : **232 tests, 1 463 assertions, 5 sautés — OK**.
- `php vendor/bin/phpunit tests/php/Fiche tests/php/Apercu` : **60 tests, 304 assertions,
  2 sautés, 3 dépréciations d'environnement — OK**.
- `phpstan analyse src/Ui/Maquette/Ecran.php` : **0 erreur**.

## Passe 3 (correcteur) — deux défauts restants sur le HEAD de la passe 2

### 1. La mesure de gabarit n'était plus comparable aux captures

`ecart-maquette.mjs` ne mesure pas une route : il rend le gabarit avec les VALEURS de la
maquette via `tools/ui/rendre-maquette.php`. Depuis la passe 2, `Piece.twig` ne rendait plus
la pièce de démonstration hors de `Pieces` : ce rendu de référence affichait donc le repli
neutre à la place de la pièce des captures. La valeur annoncée en passe 2 (89,4 %) avait été
mesurée avant ce durcissement et n'était plus vraie.

Remesure avant correction, sur le HEAD :

| Écran | En-tête | Rail | Corps | Volet |
|---|---:|---:|---:|---:|
| ATraiter | 87,0 % | 94,6 % | **59,4 %** | **75,3 %** |
| Fiche | 91,6 % | 93,7 % | **82,2 %** | 89,1 % |

Correction localisée au rendu de MESURE, sans rouvrir la pièce factice aux routes :

- `Ecran::html()` reçoit `$mesureReference` (faux par défaut) et repose le global Twig
  `mesure_reference` à **chaque** rendu : une mesure ne peut pas fuir vers une route.
- `Piece.twig` accepte `mesure_reference` au même titre que `maquette_demo` ; une route
  n'obtient jamais ce global vrai.
- `tools/ui/rendre-maquette.php` passe `true` : c'est le seul appelant.
- Test rouge puis vert `testLeRenduDeMesureGardeLaPieceDeReferenceSansFuirDansLeRenduApplicatif`
  (rendu applicatif sans `class="p-pg"`, mesure avec, rendu applicatif suivant sans).

Après correction :

| Écran | En-tête | Rail | Corps | Volet |
|---|---:|---:|---:|---:|
| ATraiter | 87,0 % | 94,6 % | **89,4 %** | **93,7 %** |
| Fiche | 91,6 % | 93,7 % | **89,2 %** | **89,8 %** |

Toutes les zones sont ≥ 85 %. La route réelle, elle, remplace bien la pièce par l'aperçu
réel : ses captures (`/a-traiter`, `/documents/4`, `/documents?doc=4`) ne contiennent aucune
chaîne factice. L'écart pixel entre une capture applicative et la maquette dans la seule zone
de la visionneuse est attendu (document réel au lieu de la pièce de démonstration) ; il ne se
confond pas avec la mesure de gabarit, qui compare le gabarit à ses propres valeurs.

### 2. Le clic « lu sur la pièce » gelait l'onglet avant la fin du chargement du PDF

`rendreJusqua()` bouclait sur `rendreTranche()` sans jamais progresser quand `documentPdf`
était encore nul (PDF en cours de chargement) ou quand un rendu était déjà en cours : la
boucle tournait en microtâches et affamait le fil principal. Reproduit par
`tests/e2e/traiter-import.spec.ts` (clic de la justification qui expire).

Correction dans `visionneuse.js` :

- le chargement du PDF est retenu (`this.chargement`) et `rendreJusqua()` l'attend ;
- si un rendu est déjà en cours, on lui laisse la main par un timer (25 ms), jamais par une
  boucle de microtâches ;
- si aucune page ne peut être rendue, la boucle sort au lieu de tourner sans fin.

`atraiter-maquette.js` appelle désormais `allerZone(page, null)` pour une justification sans
coordonnées : l'ancien surlignage est retiré et la bonne page est atteinte, sans inventer de
position. L'E2E est renforcé : le montant localisé pose **exactement une** zone visible ;
la date non localisée porte `data-sans-zone="1"` et **zéro** zone.

Vérifications de la passe 3 :

- `php vendor/bin/phpunit tests/php/Ui` : **233 tests, 1 467 assertions, 5 sautés — OK**.
- `php vendor/bin/phpunit tests/php/Fiche tests/php/Apercu` : **60 tests, 304 assertions,
  2 sautés, 3 dépréciations d'environnement — OK**.
- `npx playwright test tests/e2e/traiter-import.spec.ts --project=parcours` : **5 passed**.
- `npx playwright test tests/e2e/apercu.spec.ts --project=parcours` : **6 passed**.
- `node tools/ui/verifier-ecrans.mjs` sur `/a-traiter`, `/documents/4`,
  `/documents?doc=4` : **0 écart** sur les deux premiers, **2 R10** sur Main
  (en-tête/menu inline, demande hors secteur inchangée) ; TOTAL 2.
- `node tools/ui/ecart-maquette.mjs --ecrans ATraiter,Fiche` : tableau ci-dessus,
  **toutes les zones ≥ 85 %**.
- `phpstan analyse src/Ui/Maquette/Ecran.php` : **0 erreur**.
- Captures relues : `var/ui/passe3-final2/` (non versionné), document réel 4 du fonds
  `tests/corpus/apercu/documents` ; aucun libellé de facture fictive.

## Demande hors secteur

- Cadre commun (lot `v5-cadre`) : `/documents` conserve l'en-tête et le menu inline de
  `Main.dc.html`, différents de `Entete.twig`/`Rail.twig` ; la mesure groupée des trois écrans
  signale donc 2 R10 sur Main. Passer Main sur les composants communs est un changement de
  gabarit partagé, hors périmètre de ce lot.

## Commits

1. `ui: composant d'aperçu réel et repli documentaire` — composants, `Ecran`, fournisseurs,
   `visionneuse.js`, test d'absence des chaînes factices.
2. `ui: À traiter au modèle SharePoint (R1..R6 à 0)`.
3. `ui: Fiche au modèle SharePoint (R1..R6 à 0)`.
4. `ui: Documents au modèle SharePoint (R1..R6 à 0)`.
5. `ui: repli documentaire sans pièce factice (OPO)` — passe 2 : `Piece.twig` ne rend la
   démonstration que sur la planche `Pieces`, repli neutre « Document sans titre », test
   rouge/vert et rapport.
6. `ui: mesure de maquette sur la piece de reference hors routes (OPO)` — passe 3 :
   `Ecran::html(..., $mesureReference)`, global reposé à chaque rendu, `Piece.twig`,
   `rendre-maquette.php`, test rouge/vert.
7. `ui: clic lu sur la piece sans gel avant chargement du PDF (OPO)` — passe 3 :
   `rendreJusqua()` attend le chargement et ne boucle plus, `allerZone(page, null)` retire
   l'ancien surlignage, E2E `traiter-import` renforcé (montant localisé / date non localisée).

Aucun `git push`.

## Passe 4 (correcteur) — vérification de clôture, aucun élément restant

La passe 3 laissait le lot au vert ; la passe 4 rejoue les oracles sur le HEAD
`sans code à changer` et vérifie chaque exigence de la mission sur des routes réelles.

### État du dépôt

- Arbre de travail propre avant et après la passe ; aucun fichier hors périmètre.
- Aucune instruction SQL `DELETE` ajoutée par le lot dans `src/` (`git grep` : les
  `DELETE` présents sont antérieurs au lot et hors de ses fichiers).
- `PieceMaquette.twig` n'est atteignable que par la planche `?ecran=pieces` et le
  rendu de mesure (`mesure_reference` reposé faux à chaque rendu applicatif).

### Routes réelles contrôlées (compte synthétique, fonds `tests/corpus/apercu/documents`)

| Route | Statut | Visionneuse | Fichier servi | Chaînes factices |
|---|---|---|---|---|
| `/a-traiter` | 200 | `data-visionneuse` | `/documents/4/apercu/fichier` | aucune |
| `/documents/9` | 200 | `data-visionneuse` | `/documents/9/apercu/fichier` | aucune |
| `/documents?doc=9` | 200 | `data-visionneuse` | `/documents/9/apercu/fichier` | aucune |

Chaînes recherchées dans le HTML rendu : « Exemple S », « Prestation principale »,
« Facture n° 107 », « Facture n 107 ». Les captures `var/ui/passe4/` (non versionné)
montrent le PDF réel aux trois emplacements, pas la pièce de démonstration.

### Mesures d'écran

- `node tools/ui/verifier-ecrans.mjs` sur `/a-traiter`, `/documents/9`,
  `/documents?doc=9` : **0 écart** sur les deux premiers ; **2 R10** sur Main
  (en-tête/menu inline de `Main.dc.html`, demande hors secteur `v5-cadre` inchangée).
- `node tools/ui/ecart-maquette.mjs --ecrans ATraiter,Fiche` : ATraiter
  en-tête 87,0 / rail 94,6 / corps 89,4 / volet 93,7 ; Fiche 91,6 / 93,7 / 89,2 /
  89,8 — **toutes les zones ≥ 85 %**.

La mesure de porte reste celle de l'outil désigné : le gabarit rendu avec les
VALEURS de la maquette, ce qui isole la composition. Une mesure pixel de la route
réelle comparerait, elle, des contenus différents (titres, compteurs, montants et
PDF réels au lieu des exemples) : elle n'est pas un critère de composition. L'écart
attendu dans la seule zone de la visionneuse — le document réel remplace la pièce de
démonstration — est donc documenté ici et n'affecte pas la mesure de gabarit.

### Tests rejoués

- `php vendor/bin/phpunit tests/php/Ui` : **233 tests, 1 467 assertions, 5 sautés — OK**.
- `php vendor/bin/phpunit tests/php/Fiche tests/php/Apercu` : **60 tests, 304 assertions,
  2 sautés, 3 dépréciations d'environnement — OK**.
- `phpstan analyse src/Ui/Maquette src/Ui/Ecrans.php src/Explorateur/Module.php` :
  **0 erreur**.
- Playwright `tests/e2e/traiter-import.spec.ts` + `tests/e2e/apercu.spec.ts`
  (`--project=parcours`) : **11 passed** (dont la justification « Pourquoi ? » qui
  atteint le passage réel et les 6 parcours de la visionneuse autonome).
  Premier lancement : `preparer-recherche.php` a rencontré un identifiant laissé par
  `preparer-ecrans.php` ; après `tests/e2e/nettoyer-ecrans.php` (nettoyage du corpus
  synthétique, aucun fichier versionné modifié), le lancement est vert. Ce n'était
  pas un défaut produit, seulement l'état partagé de `gedv2_test`.

### Conclusion

Aucun élément de la mission ne reste ouvert : les quatre points (aperçu réel,
correction par le fournisseur/composant, surlignage sur le vrai passage, oracle et
mesure ≥ 85 %) sont livrés, testés et rejoués sur le HEAD. Aucun commit de code
supplémentaire n'est nécessaire ; cette passe ne modifie que le présent rapport.

ETAT: fini
