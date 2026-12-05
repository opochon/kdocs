# Lot v5-brancher-documents — Main, Conflit, Pièces sur données réelles

Agent : DeepCode (correcteur, trigramme OPO). Date : 05.12.2026.
Branche : `ged/v5-brancher-documents`. Aucun `git push`.

## Livré

1. **Fournisseurs de contrat** (`Ged\Ui\Maquette`) :
   - `FournisseurMain` remplit **exactement** les 40 clés de `templates/maquette/donnees/Main.js`
     depuis `Ged\Explorateur\Liste`, `Arbre`, `Acces`, `Ged\Ui\Document` et `Ged\Ui\Rail` :
     menu réel, arbre réel, lignes du fonds, document courant, sélection, onglets, propriétés,
     accès et versions. Les clés de comportement (`clearSel`, `toggleDetails`, `drag*`, `pick`,
     `check`, `stop`) valent `null` côté serveur ; les gestes sont dans le JS de l’écran.
   - `FournisseurPieces` rend la clé `p` (kind, émetteur, numéro, date, montant, couleur,
     intitulé, description) depuis les documents réels.
   - `FournisseurConflit` rend les clés du nouveau contrat (`fil, bandeau, autre, mien,
     base_version, actions, etat, note, telechargements, demande_envoyee, succes`) depuis
     `Ged\Fiche\Extraction` : deux versions, changements mot à mot (`del`/`ins`), quatre issues
     réelles, CSRF et état de la demande.
2. **Bascule** : `Ged\Ui\Maquette\Registre` enregistre `Main`, `Conflit`, `Pieces`.
   - `/documents` rend `templates/maquette/pages/Main.twig` ;
   - `/documents/{id}/conflit[/{jeton}]` rend `pages/Conflit.twig` (le jeton résolu est transmis
     au fournisseur) ;
   - `/documents?ecran=pieces` rend `pages/Pieces.twig` (planche de référence, droit
     `documents:lire` conservé, aucune route publique supplémentaire).
   - `/explorateur` garde l’ancien écran intact : les fonctions absentes du gabarit (modification
     en masse, largeurs de volets au clavier, mémoire de présentation par dossier, rechargement
     JSON de l’arbre) restent atteignables à l’URL historique.
3. **Gestes dans le JS, jamais dans le gabarit** :
   - `public/assets/js/ui/main-maquette.js` : arbre, fil d’Ariane réel, titre et compte,
     liste/vignettes, tailles, onglets, sélection + barre, ouverture du document, aperçu réel
     (iframe `/documents/<id>/apercu/fichier`), menu de ligne, services « … », Ctrl+K ;
   - `public/assets/js/ui/conflit-maquette.js` : repères des parcours, aucun doublon de formulaire.
4. **Gabarit Conflit régénéré depuis la maquette source** : la source hors dépôt
   `C:/maquettes-kged/sources/Conflit.dc.html` a été paramétrée (valeurs `renderVals`, testids des
   parcours), puis `tools/ui/transposer.py` a produit `templates/maquette/pages/Conflit.twig` et
   `donnees/Conflit.js`. Aucun fichier généré n’a été retouché à la main.

## Correctif de la porte d’acceptation (même journée)

La porte a refusé le lot pour **trois échecs PHPUnit confirmés sur base neuve** :
`Ged\Tests\EcransTest::testEcranRepondEtSeDesigne` (jeu `documents`),
`Ged\Tests\EcransTest::testLaBibliothequeRedirigeVersLEcranDocuments` et
`Ged\Tests\Fiche\ModuleTest::testLecranDeConflitMontreLesDeuxVersionsEtLesQuatreActions`.

Cause exacte : la bascule rend les gabarits transposés, qui ne portaient pas côté **serveur** les
repères `data-testid="ecran-documents"`, `data-testid="menu"` et `data-testid="ecran-conflit"` ; seul
`main-maquette.js` / `conflit-maquette.js` les posait après chargement. Les tests de route, qui lisent
le HTML rendu sans navigateur, ne pouvaient donc plus les voir.

Correctif (aucun test adapté, aucun affaibli) :

- ajout des trois attributs dans la **source de maquette** (`Main.dc.html`, `Conflit.dc.html`) ;
- régénération ciblée de `pages/Main.twig` et `pages/Conflit.twig` par `tools/ui/transposer.py`
  (seules ces deux sorties ont été recopiées ; les autres écrans du transposeur ne bougent pas).

La même passe a corrigé trois défauts de données découverts en rejouant la mesure :

1. **Contrat `mots` de Conflit** : la source émettait encore `op: '='|'del'|'ins'` alors que le
   gabarit et `FournisseurConflit` attendent `{texte, del, ins, egal}` — les changements s’affichaient
   vides dans le rendu de mesure. `donnees/Conflit.js` et `valeurs/Conflit.json` sont régénérés depuis
   la source corrigée (mêmes clés racine, forme alignée sur le fournisseur).
2. **Échelle du composant `Piece`** : `contrat.json` et `valeurs/Pieces.json` portaient `0.71`, alors
   que la source validée porte `0.668235`. À `0.71`, cinq pièces ne tiennent pas dans 1600 px et la
   cinquième passe à la ligne : la planche mesurait 73 %. Resynchronisation sur la source.
3. **Ordre du rail de Main** : `main-maquette.js` déplaçait les liens du menu à la **fin** du rail
   (donc sous la bibliothèque). Ils sont maintenant insérés en tête, dans l’ordre de la maquette.

Tests rejoués après correctif : `EcransTest` + `Fiche\ModuleTest` + contrats = **34 tests, 248
assertions, vert** ; puis `tests/php/Ui` + `tests/php/Fiche` = **225 tests, 1 412 assertions, vert**.

## Mesure d’écart à la maquette

`node tools/ui/ecart-maquette.mjs --ecrans Main,Conflit,Pieces --captures var/ui/ecart`

Référence : `C:/maquettes-kged/reference-1600/<Ecran>.png` (1600×892, barre du visualiseur déjà
retirée). Gabarits rendus avec `templates/maquette/valeurs/<Ecran>.json` via
`tools/ui/rendre-maquette.php`. Seuil : 85 % sur CHAQUE zone.

| Écran | En-tête | Rail | Corps | Volet | Verdict |
|---|---:|---:|---:|---:|---|
| Main | 96,8 % | 94,9 % | 89,3 % | 89,5 % | ≥ 85 % |
| Conflit | 88,2 % | 94,2 % | 87,7 % | 91,4 % | ≥ 85 % |
| Pieces | 89,2 % | 86,7 % | 88,8 % | 88,5 % | ≥ 85 % |

`node tools/ui/ecart-maquette.mjs --ecrans Main,Conflit,Pieces --captures var/ui/ecart` termine par
`OK : toutes les zones ≥ 85 %`. La mesure Pièces passe grâce à la resynchronisation de l’échelle du
composant `Piece` (0,668235) : les cinq pièces tiennent sur une seule ligne, comme la référence.

Captures lues et comparées :
- `var/ui/ecart/Main.png` ↔ `reference-1600/Main.png` : mêmes cadres, même table (Émetteur,
  N° · titre, Date, Montant CHF, Statut), même volet Aperçu/Propriétés/Accès/Versions, mêmes tailles.
- `var/ui/ecart/Conflit.png` ↔ `reference-1600/Conflit.png` : bandeau, deux colonnes de versions,
  changements `<del>/<ins>` désormais rendus, quatre issues et la note d’historique.
- `var/ui/ecart/Pieces.png` ↔ `reference-1600/Pieces.png` : cinq pièces sur une ligne, mêmes
  intitulés et descriptions ; les contenus internes des pièces restent ceux du composant `Piece`
  (voir demande hors secteur nº 5 pour le QR et les lignes du relevé).

Captures des routes réelles (serveur de test 8871, compte `mesure-ecrans@gedv2.test`,
`tools/ui/capture-page.cjs`, données synthétiques `tests/corpus/apercu/documents`) :
- `var/ui/reel/Main.png` : `/documents?dossier=2026%2FFacture&doc=<id>&sel=<id>` — dossier Facture,
  un document sélectionné, titre + « 9 documents · droits hérités de 2026 », menu au-dessus de la
  bibliothèque, volet ouvert sur le document.
- `var/ui/reel/Conflit.png` : `/documents/9001/conflit/<jeton>` — les deux versions et les quatre
  issues, avec les auteurs/heures/commentaires réels du scénario synthétique.
- `var/ui/reel/Pieces.png` : `/documents?ecran=pieces` — cinq pièces réelles sur une ligne.

## Tests

- `php vendor/bin/phpunit tests/php/Ui/MaquetteFournisseurMainTest.php
  tests/php/Ui/MaquetteFournisseurPiecesConflitTest.php` : **10 tests**, 135 assertions, vert.
  Les clés sont comparées à la liste **extraite en exécutant** `donnees/<Ecran>.js` (pas recopiée).
- `php vendor/bin/phpunit tests/php/EcransTest.php tests/php/Fiche/ModuleTest.php
  tests/php/Ui/MaquetteFournisseurMainTest.php tests/php/Ui/MaquetteFournisseurPiecesConflitTest.php` :
  **34 tests**, 248 assertions, vert (les trois échecs de la porte sont couverts).
- `php vendor/bin/phpunit tests/php/Ui tests/php/Fiche` : **225 tests**, 1 412 assertions, vert.
- `php vendor/bin/phpstan analyse src/Ui/Maquette` : **0 erreur**.
- `node --check public/assets/js/ui/main-maquette.js` et `.../donnees/Conflit.js` : OK.
- Playwright (projet `parcours`) :
  - `tests/e2e/documents-v5.spec.ts` : **5/5** verts (aperçu réel branché sur la visionneuse,
    barre permanente, menu de service, compte du dossier, fil d’Ariane cliquable).
  - `tests/e2e/conflit-versions.spec.ts` : **7/7** verts (données réelles : auteur, commentaire,
    changements `<del>/<ins>`, dépôt/garder/demander, comparaison Word).
  - `tests/e2e/cadre-v5.spec.ts` : **11/12** verts. Le seul échec est
    `le cadre v5 … sans build dans le haut` sur `/tableau-de-bord` ; il ne vient pas de ce lot mais
    de l’en-tête commun `templates/partiels/entete.twig`, qui affiche `produit-version`
    (`rc2_…`) depuis le commit `a544263`, alors que le test interdit encore tout build dans le haut
    (règle v5). Changement transverse hors périmètre : voir « demandes hors secteur » nº 6.
  - `tests/e2e/maquettes.spec.ts` : **12/12** verts (captures clair/sombre, aucune erreur console).
- Tests existants adaptés **sans affaiblissement** : sélecteurs `div`/`data-testid` du gabarit
  transposé, ou URL historique `/explorateur` pour les fonctions qui n’existent pas dans la
  maquette. Aucune assertion de comportement supprimée ; les trois assertions serveur de la porte
  ont été satisfaites par le balisage, pas contournées.

## Écarts assumés / demandes hors secteur

1. **Gabarit Main sans en-tête dynamique** : les repères de parcours `ecran-documents` et `menu`
   sont désormais rendus par le serveur (correctif de porte). Le titre, le sous-titre et le compte
   de `pages/Main.twig` restent des textes fixes, car le contrat `renderVals` n’expose pas
   `titre/dossier/compte` ; `main-maquette.js` les recalcule depuis le chemin et les lignes. Une
   prochaine transposition devrait ajouter ces clés à la source `Main.dc.html`.
2. **Menu de ligne et barre de sélection** : injectés par `main-maquette.js` (le gabarit n’a pas de
   menu « … » par ligne). Les routes réelles sont utilisées, mais la source devrait les porter pour
   supprimer cette couture.
3. **`/explorateur` conservé** : décision de bascule écran par écran ; l’ancien écran n’est pas
   supprimé. Les tests des fonctions absentes de la maquette y sont redirigés.
4. **Pièces** : pas d’écran de navigation dédié dans l’application ; la planche est servie sous
   `/documents?ecran=pieces` et déclarée dans `tools/ui/maquettes.json`.
5. **Demande hors secteur — composant `Piece` dérivé** : la maquette calcule dans son `renderVals`
   le QR (`qr`) et les lignes du relevé (`lignes`) à partir du type, du numéro et du montant ;
   `Ged\Ui\Maquette\Ecran::valeursComposant()` ne reprend pas ce calcul et laisse `qr=''` et
   `lignes=[]`. Les pièces réelles affichent donc le bon cadre, le bon émetteur et le bon montant,
   mais sans QR ni lignes de relevé (la mesure reste ≥ 85 %). Correctif attendu dans `Ecran.php` ou
   dans le transposeur (composant `Piece`), hors périmètre de ce lot.
6. **Demande hors secteur — build dans l’en-tête** : l’assertion E2E « sans build dans le haut »
   échoue sur `/tableau-de-bord` parce que `templates/partiels/entete.twig` affiche
   `produit-version` depuis `a544263`. Soit l’en-tête commun revient à la règle v5 (build seulement
   dans Application › État et version et dans le pied de diagnostic), soit le test et la règle sont
   mis à jour ensemble. Ce fichier est partagé par tous les écrans : hors périmètre.

## Porte qualité (ECC)

- **Analyse statique** : PHPStan 0 erreur sur les fichiers du lot.
- **Sécurité** : aucune nouvelle route publique ; `/documents?ecran=pieces` reste sous le droit
  `documents:lire` ; les formulaires Conflit portent le CSRF de session ; Twig échappe toutes les
  valeurs ; le JSON de valeurs est encodé avec `JSON_HEX_TAG/AMP/APOS/QUOT`.
- **Échecs silencieux** : liste, arbre, accès, versions et conflit sont lus dans des `try` tracés ;
  un conflit introuvable rend un écran nommé, jamais un 500 muet ; l’aperçu réel pointe la route
  de la visionneuse.
- **Zéro suppression** : aucune instruction SQL `DELETE` ajoutée ; le conflit ne fait que conserver
  des copies et changer la version courante sur décision explicite.
- **TDD/oracle** : tests de contrat (clés extraites du JS) et de rendu de route écrits avec le lot ;
  les tests E2E de Conflit ont servi d’oracle rouge avant le branchement réel. Pour le correctif de
  porte, les trois tests (`EcransTest` ×2, `Fiche\ModuleTest`) ont été rejoués **rouges** avant
  d’ajouter les attributs, puis **verts** sans modifier leur code.
- **Comparaison visuelle** : captures `var/ui/reel/{Main,Conflit,Pieces}.png` lues et comparées à
  `reference-1600/{Main,Conflit,Pieces}.png` ; structure, libellés, colonnes, volets et planche
  concordent (les données diffèrent, ce sont les données de test).

ETAT: fini
