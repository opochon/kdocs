# Lot v5-chirurgie-1 — trois corrections ciblées

Agent : DeepCode (correcteur, OPO) · Date : 07.12.2026 · Branche : `ged/v5-chirurgie-1`
Instance de recette visée : `k-ged.localhost`, build `rc2_261207_0016` (`rc2_261207_0952` au rejeu local).
Périmètre : les trois points demandés par Olivier, aucun autre changement fonctionnel.

## Correction de l'échec de porte (préalable)

La porte d'acceptation refusait le lot sur
`Ged\Tests\Ui\ApplicationSauvegardeTest::testLEcranRendLaSectionSauvegardesAvecSesGestes`.

**Cause.** Le test, écrit le 06.12 à 22:56, attendait le littéral `07.12.2026` comme « prochaine exécution ». Le
service calcule, à raison, le prochain 02:00 Europe/Zurich : le 07.12 après 02:00, c'est le **08.12.2026**. Le test
n'était donc vert qu'un seul jour ; aucune régression produit.

**Correction.** L'attente est calculée à l'exécution avec la même règle métier (prochain 02:00, lendemain s'il est
déjà passé) et l'assertion vérifie en plus, par expression régulière, que l'écran rend bien une date `JJ.MM.AAAA`
dans `data-testid="sauvegarde-prochaine"`. Le comportement vérifié n'est ni retiré ni affaibli.

**Preuve.** `php vendor/bin/phpunit tests/php/Ui/ApplicationSauvegardeTest.php` →
**OK (3 tests, 35 assertions)**. Rejeu isolé **sur base neuve** (copie de porte `C:\ged-eclats\copies\8`,
MariaDB dédiée 3318, `gedv2_test` recréée par `C:\ged-local\outils\base-test-neuve.php` puis schéma de la
branche appliqué) → **OK (3 tests, 35 assertions)**. Le refus de porte avait été produit à 13:17, avant le
correctif commité à 13:46 ; il ne se reproduit plus sur une base recréée.

**Passe 3 (durcissement).** Le refus transmis (`C:\ged-local\run\porte-ged-v5-chirurgie-1.phpunit.txt`, mtime
13:17) est bien celui d'avant le correctif : il cite l'assertion `'07.12.2026'` à la ligne 120 du test, version
de `64ecf8bf`, et les éclats partagent `C:\ged-eclats\copies`. Pour qu'aucune horloge ni réglage ne puisse le
refaire virer au rouge, l'attendu ne code plus `02:00` en dur : il lit l'heure réellement réglée
(`Sauvegarde\Reglages::lire()['heure']`, donc `SAUVEGARDE_HEURE` ou `var/sauvegarde.json`, la même source que
l'écran), puis vérifie le format complet `JJ.MM.AAAA HH:MM` par assertion de chaîne ET par expression régulière.
Preuves : exécution par défaut → **OK (3 tests, 35 assertions)** ; exécution avec `SAUVEGARDE_HEURE=5` →
**OK (3 tests, 35 assertions)** (l'ancienne version codée sur 02:00 aurait échoué).

## 1. Menu « Sources distantes »

**Constat.** Le lien du rail portait déjà `/sources-distantes` et la route répondait 200 (journal Apache du
07.12 : `GET /sources-distantes` → 200). Le défaut était l'**état du cadre** : le fournisseur composait le rail
avec `rail('application')`, donc l'entrée « Application » restait marquée courante sur l'écran Sources
distantes, et le titre du document restait la clé de gabarit `SourcesDistantes` (sans espace).

**Correction.**
- `src/Ui/Maquette/FournisseurSourcesDistantes.php` : rail composé avec `rail('sources-distantes')` et
  `_meta.titre_ecran = 'Sources distantes'`.
- `src/Ui/Maquette/Contexte.php` : `ACTIF['sources']` et `ACTIF['sources-distantes']` → `sources-distantes`.
- `src/Ui/Maquette/Ecran.php` : le titre du document peut être un libellé métier (`_meta.titre_ecran`) ;
  aucun changement pour les autres écrans.
- Aucune redirection n'a été ajoutée. Sans source configurée, l'écran existant dit « Aucune source connectée »
  et le bouton « Connecter une source » reste visible pour un administrateur.

**Test e2e.** `chirurgie-1.spec.ts` : clic sur `menu-sources-distantes` depuis Application → URL
`/sources-distantes`, `<h1>` « Sources distantes », `aria-current="page"` sur Sources distantes et jamais sur
Application ; la liste ou l'état vide est visible.

Captures : `var/ui/chirurgie1-avant-application.png` (l'écran s'annonçait Application) et
`var/ui/chirurgie1-apres-sources.png` (entrée Sources distantes courante).

## 2. Aperçu « À traiter » et fiche trop petit

**Cause.** Dans `ATraiter.twig`, l'enveloppe du composant `Piece` était un enfant flex sans `flex:1` : elle se
réduisait à la largeur intrinsèque de la page (≈ 320 px) et restait centrée dans une zone de 670 px à
1600×900. La visionneuse plafonnait en plus le rendu à 860 px (`Math.min(860, …)`), ce qui laissait la fiche
incomplète sur les grands écrans.

**Correction.**
- `templates/maquette/pages/ATraiter.twig` : l'enveloppe prend toute la largeur utile (`flex:1; width:100%`).
- `public/assets/js/visionneuse.js` : ajustement par défaut à la largeur utile réelle (rembourrage déduit),
  sans plafond arbitraire ; les images suivent la même largeur. Le zoom −/+ part de cette taille, « Ajuster »
  revient à cet ajustement.

**Mesure.** À 1600×900 sur `/a-traiter`, la page rendue passe de ≈ 320 px dans une zone de 670 px (≈ 48 %) à
≈ 600 px (≈ 90 %). Sur la fiche à 1920×900, la page suit désormais la zone centrale au-delà de 860 px.
Test e2e : largeur de la page ≥ 85 % de la largeur de la zone d'aperçu, sur À traiter (1600×900) et sur la
fiche (1920×900).

Captures : `var/ui/chirurgie1-avant-a-traiter.png` et `var/ui/chirurgie1-apres-a-traiter.png` ;
`var/ui/chirurgie1-apres-fiche.png`.

## 3. Recherche

### a) Vignette réelle ou icône du type

**Cause.** Le gabarit transposé affichait un rectangle de papier vide (bande + traits gris) à gauche de chaque
résultat. Le fournisseur connaissait pourtant déjà l'existence de la vignette (`miniatures`).

**Correction.** `FournisseurRecherche` expose, hors contrat `res`, l'extension réelle par identifiant
(`extensions`) ; `Ecrans::compatibiliteRecherche` la pose dans le marqueur `data-maquette-recherche`.
`recherche-maquette.js` remplace le rectangle par :
- `<img src="/documents/{id}/miniature">` quand la vignette existe (service existant, comme Documents) ;
- à défaut, l'icône de fichier avec le type réel (`PDF`, `PNG`, `TIFF`…) ; si l'image échoue, l'icône prend le
  relais.

### b) Liste / Vignettes, choix mémorisé

**Correction.** Même composant que Documents (`role="group" aria-label="Affichage"`, deux boutons avec leurs
icônes) dans la barre de recherche. `recherche-maquette.js` applique `data-affichage="liste|vignettes"` au
conteneur des résultats, mémorise le choix dans `?affichage=` et dans `localStorage`
(`ged-recherche-affichage`). Le mode tuiles est une grille `repeat(auto-fill, minmax(200px,1fr))` ; le mode
liste conserve la composition existante. Le choix survit au rechargement.

### c) Volet d'aperçu tronqué

**Cause.** Le volet affichait la miniature PNG de première page agrandie : texte flou, page coupée, et le volet
s'allongeait avec le document au lieu de défiler.

**Correction.** Le volet rend la **page entière** avec la visionneuse existante (`visionneuse.js`, ajoutée aux
scripts de Recherche) : PDF/image servi par `/documents/{id}/apercu/fichier`, ajusté à la largeur du volet,
défilement vertical interne. La mise en page de Recherche est bornée à la hauteur de la fenêtre (bureau), le
volet défile pour lui-même. Les repères historiques `recherche-apercu-reel` et
`details-recherche-miniature` restent présents (miniature réelle, masquée) pour les parcours existants.

**Tests e2e.** Vignette ou icône sur chaque résultat (les deux chemins du corpus sont exercés), bascule
Liste → Vignettes → rechargement → Liste, et volet d'aperçu avec page ≥ 85 % de la largeur, `overflow-y:auto`
et défilement réel sur un PDF de 3 pages.

Captures : `var/ui/chirurgie1-avant-recherche.png`, `var/ui/chirurgie1-apres-recherche.png` et
`var/ui/chirurgie1-apres-recherche-vignettes.png`.

## Porte qualité

- **Analyse statique** : PHPStan niveau 6 sur les cinq fichiers PHP modifiés → **0 erreur** ; le fichier de
  test corrigé passe `php -l`.
- **PHPUnit porte** : `ApplicationSauvegardeTest` → **3 tests, 35 assertions, OK** (échec de porte corrigé),
  y compris avec une heure réglée autre que 02:00 (`SAUVEGARDE_HEURE=5` → **OK, 3 tests, 35 assertions**).
- **PHPUnit ciblé** : `MaquetteFournisseurRechercheTest`, `MaquetteFournisseursResteTest`,
  `SourcesDistantes/EcranTest`, `SourcesDistantes/RoutesEtOauthTest` → **21 tests, 573 assertions, OK**.
- **PHPUnit UI étendu** : `MaquetteBranchementTest`, `MaquetteBasculeTest`, `MaquetteGabaritsTest`,
  `MaquetteTransposeurTest`, `MaquetteZeroFacticeTest`, `MaquetteSocleBasculeTest`,
  `MaquetteRoutesAdmin2Test`, `RecherchePartagesCompositionTest` → **57 tests, 2 327 assertions, OK**.
- **PHPUnit sauvegarde (passe 3)** : `tests/php/Sauvegarde` + `ApplicationSauvegardeTest` →
  **28 tests, 161 assertions, OK** (aucune régression du service après durcissement de l'oracle).
- **Playwright** : `tests/e2e/chirurgie-1.spec.ts` → **6/6 verts** (54,8 s, ports dédiés 8891/8892).
  Passe 3 : rejoué après durcissement du test de porte → **6/6 verts (17,9 s, ports 8871/8872)** ; les huit
  vignettes réécrites par `preparer-ecrans.php` ont été restaurées (`git checkout -- tests/corpus`), aucun
  binaire de test ne reste modifié.
- **Vérificateur R1–R13** (`tools/ui/verifier-ecrans.mjs`, compte `mesure-ecrans@gedv2.test`, 1440 px) :
  `/a-traiter` **0 écart**, `/sources-distantes` **0 écart**, `/documents/204` **0 écart** (relevé 200),
  `/recherche?q=facture` **0 écart**. Relevé `var/ui/verif-chirurgie1.json`. Le compte `testeur@…`, qui n'a
  pas `sources:consulter`, reçoit 403 sur `/sources-distantes` et ne voit pas l'entrée dans le rail : le
  droit est bien la seule autorité, sans redirection silencieuse.
- **Non-régression** : aucun test d'écran existant n'a été affaibli ni supprimé ; seul le littéral de date du
  test de la porte a été remplacé par son calcul. La préparation e2e (`tests/e2e/preparer-ecrans.php`) réécrit
  huit vignettes synthétiques du corpus pendant les parcours : le commit de reprise `64ecf8bf` les avait
  capturées par mégarde, toutes identiques (2418 octets). Elles sont restaurées à leur contenu d'avant le lot
  (empreintes distinctes `e2664ac1…`, `30713903…`, `544e1852…`, `4c358aca…`, `d5b47db6…`, `38870070…`,
  `69c89fa1…`, `01bdffb7…`) et le correctif est commité séparément (`f2d8d354`) : aucun binaire de test modifié
  ne reste dans le lot.
- **Isolation** : `MaquetteZeroFacticeTest` passé dans la liste groupée des sources échoue une fois sur la
  chaîne « 23 changements » parce que le relevé plateforme vaut alors « 623 changements » (sous-chaîne) ;
  rejoué seul et dans le groupe UI étendu, il passe (57/57). Défaut d'ordre préexistant, hors des trois
  points, non touché.

## Fichiers touchés

`src/Ui/Maquette/Contexte.php`, `src/Ui/Maquette/Ecran.php`, `src/Ui/Ecrans.php`,
`src/Ui/Maquette/FournisseurRecherche.php`, `src/Ui/Maquette/FournisseurSourcesDistantes.php`,
`templates/maquette/pages/ATraiter.twig`, `templates/maquette/pages/Recherche.twig`,
`public/assets/js/visionneuse.js`, `public/assets/js/ui/recherche-maquette.js`,
`public/assets/css/fluent-ged.css` (bloc localisé en fin de fichier), `tests/e2e/chirurgie-1.spec.ts`,
`tests/php/Ui/ApplicationSauvegardeTest.php` (date de la prochaine exécution, échec de porte).

ETAT: fini
