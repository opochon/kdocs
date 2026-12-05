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

- Nouveau `tests/php/Ui/VisionneuseReelleTest.php` (4 tests, 37 assertions) : pages
  `/a-traiter`, `/documents/{id}`, `/documents?doc={id}` avec un document réel → présence de
  `data-visionneuse` et de `data-src="/documents/{id}/apercu/fichier"`, absence de
  « Exemple S », « Prestation principale », « Facture n° 107 » ; repli sans aperçu → titre et
  type réels.
- `php vendor/bin/phpunit tests/php/Ui` : **231 tests, 1 454 assertions, 5 sautés — OK**.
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

Aucun `git push`.

ETAT: fini
