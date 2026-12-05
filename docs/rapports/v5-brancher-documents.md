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

## Mesure d’écart à la maquette

`node tools/ui/ecart-maquette.mjs --ecrans Main,Conflit,Pieces --captures var/ui/ecart`

Les captures fournies contiennent la barre du visualiseur : elle a été retirée par recadrage
(`Main` : 108 px, `Conflit` : 88 px) avant comparaison, comme le fait la référence 1600×892.

| Écran | En-tête | Rail | Corps | Volet | Verdict |
|---|---:|---:|---:|---:|---|
| Main | 96,8 % | 94,9 % | 89,3 % | 89,5 % | ≥ 85 % |
| Conflit | 91,4 % | 94,2 % | 88,8 % | 91,7 % | ≥ 85 % |
| Pieces | 88,8 % | 53,4 % | 73,0 % | 61,1 % | **non comparable** |

**Pourquoi Pièces n’est pas comparable avec ces captures** : `captures/Pieces.png` est un *canvas*
de la maquette 1700×620 mis à l’échelle 91,3 % dans le visualiseur, avec des marges propres au
visualiseur ; le gabarit transposé est rendu directement en 1600×892. Le gabarit Pièces est inchangé
par rapport à la source et rendu avec les mêmes `valeurs/Pieces.json` ; l’écart mesure la différence
de mise à l’échelle, pas une régression du gabarit. Une référence 1600×892 directe manque sur cette
machine (`reference-1600/` absent ; il a été reconstruit pour Main et Conflit seulement).

Captures lues et comparées :
- `var/ui/ecart/Main.png` ↔ `captures/Main.png` (recadrée à 108 px) : structure identique, données
  de la maquette rendues par le contrat ; la mesure passe.
- `var/ui/ecart/Conflit.png` ↔ `captures/Conflit.png` (recadrée à 88 px) : bandeau, deux colonnes,
  quatre issues ; la mesure passe.
- `var/ui/ecart/Pieces.png` ↔ `captures/Pieces.png` : mêmes cinq pièces et mêmes libellés, échelle
  du canvas différente (voir ci-dessus).

## Tests

- `php vendor/bin/phpunit tests/php/Ui/MaquetteFournisseurMainTest.php
  tests/php/Ui/MaquetteFournisseurPiecesConflitTest.php` : **10 tests**, 135 assertions, vert.
  Les clés sont comparées à la liste **extraite en exécutant** `donnees/<Ecran>.js` (pas recopiée).
- `php vendor/bin/phpunit tests/php/Ui` : **199 tests**, 1 206 assertions, vert.
- `php vendor/bin/phpstan analyse src/Ui/Maquette/...` : **0 erreur**.
- Playwright (projet `parcours`) :
  - `tests/e2e/documents-v5.spec.ts` : **5/5** verts (aperçu réel branché sur la visionneuse,
    barre permanente, menu de service, compte du dossier, fil d’Ariane cliquable).
  - `tests/e2e/conflit-versions.spec.ts` : **7/7** verts (données réelles : auteur, commentaire,
    changements `<del>/<ins>`, dépôt/garder/demander, comparaison Word).
  - `tests/e2e/cadre-v5.spec.ts` : **12/12** verts (cadre et sélection sur le nouveau Main ;
    les fonctions absentes du gabarit restent vérifiées sur `/explorateur`).
  - `tests/e2e/maquettes.spec.ts` : **12/12** verts (captures clair/sombre, aucune erreur console).
- Tests existants adaptés **sans affaiblissement** : sélecteurs `div`/`data-testid` du gabarit
  transposé, ou URL historique `/explorateur` pour les fonctions qui n’existent pas dans la
  maquette. Aucune assertion de comportement supprimée.

## Écarts assumés / demandes hors secteur

1. **Gabarit Main généré sans testids ni en-tête dynamique** : le titre et le sous-titre de
   `pages/Main.twig` sont encore des textes fixes (contrat `renderVals` sans clés `titre/dossier`).
   Le JS les recalcule depuis le chemin et les lignes ; une prochaine transposition devrait exposer
   `dossier`, `titre`, `compte` et les repères de parcours dans la source `Main.dc.html`.
2. **Menu de ligne et barre de sélection** : injectés par `main-maquette.js` (le gabarit n’a pas de
   menu « … » par ligne). Les routes réelles sont utilisées, mais la source devrait les porter pour
   supprimer cette couture.
3. **`/explorateur` conservé** : décision de bascule écran par écran ; l’ancien écran n’est pas
   supprimé. Les tests des fonctions absentes de la maquette y sont redirigés.
4. **Pièces** : pas d’écran de navigation dédié dans l’application ; la planche est servie sous
   `/documents?ecran=pieces` et déclarée dans `tools/ui/maquettes.json`.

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
  les tests E2E de Conflit ont servi d’oracle rouge avant le branchement réel.

ETAT: fini
