# LOT v5-zero-factice — aucune donnée de la maquette affichée comme réelle

Date : 05.12.2026 — trigramme OPO.

## Constats et corrections

### (a) `/documents/209` rendait une fiche complète de maquette

**Cause** : `Ecrans::document()` retombait sur `Ui\Maquette::document($id)` quand le document
n'existait pas, puis `FournisseurFiche` retombait elle aussi sur `templates/maquette/valeurs/Fiche.json`.
Sur l'instance réelle (base arrêtée à l'id 133), `/documents/209` affichait donc « Contrat de maintenance
informatique 2027 », « Informatique des Monts Sàrl », « ARC-2026-00412 », etc.

**Correction** :
- `src/Ui/Ecrans.php` : un identifiant absent du fonds répond **404** par l'écran d'erreur commun
  (`templates/erreur.twig`, `data-testid="erreur"`), avec l'étape et la cause nommées.
  Le repli `Maquette::document()` a disparu de la route de la fiche ; la route continue de rendre
  la fiche réelle quand elle existe (`?vue=classique` compris).
- `src/Ui/Maquette/FournisseurFiche.php` : un identifiant inconnu rend le contrat avec des listes
  vides (`versions`, `acces`, `activite`) et `meta = []`. Plus aucune valeur de `Fiche.json`.

Vérification sur l'instance de test (`php -S 127.0.0.1:8871`, compte `testeur@gedv2.test`) :
`GET /documents/209` → **404**, cause « aucun document ne porte l’identifiant 209 », aucune chaîne
de la maquette dans le corps.

### (b) « Ouvrir dans Word » sur un PDF

**Cause** : le libellé du bouton était figé dans le gabarit transposé ; seul le clic était câblé.

**Correction** :
- `src/Ui/Ecrans.php` expose dans les métadonnées de la fiche un bloc `ouverture`
  (`poste`, `libelle`, `lien`) calculé avec le secteur `Edition` :
  - format éditable (liste blanche `Formats`) → `Ouvrir dans Word|Excel|PowerPoint` +
    `kdocs://ouvrir/<id>` (`Pieces::lien`) ;
  - autre format → `Ouvrir` + `/documents/<id>/apercu`.
- `public/assets/js/ui/fiche-maquette.js` applique ce libellé et cette action au bouton visible,
  sans toucher au gabarit généré. Le data-testid `ouvrir-dans-word` est conservé (repère de parcours
  existant) ; le libellé seul suit le type.

Vérification navigateur réelle sur la fiche PDF `9010` : bouton visible **« Ouvrir »**,
action `/documents/9010/apercu`. Le test PHPUnit couvre aussi un `.docx` :
`Ouvrir dans Word` + `kdocs://ouvrir/<id>`.

### (c) `tools/ui/maquettes.json` pointait la Fiche sur 209

`tests/e2e/preparer-ecrans.php` donne désormais un identifiant **fixe 9010** à la facture PDF
synthétique du parcours (mêmes gestes que `preparer-conflit.php` pour 9001 : tables filles, méta
voisine, libération de l'ancien 9010). `tools/ui/maquettes.json` pointe `Fiche` sur
`/documents/9010`, un document réel produit par la préparation. Les parcours E2E continuent de
lire l'identifiant dans `var/e2e-ecrans.json`.

## Garde-fou général — `Ged\Ui\Maquette\Ecran`

Quand `Registre::branche($ecran)` est vrai, le rendu commun (`Ecran::html()`) :

1. Ne rend **aucune valeur de repli** de la maquette : les chaînes de
   `templates/maquette/valeurs/<Ecran>.json` (générées depuis `donnees/<Ecran>.js`) sont retirées
   du HTML si elles ne viennent pas des valeurs réelles du fournisseur.
   Une chaîne incluse dans une valeur réelle (« Facture » dans « Facture n° 4471 ») est conservée.
2. Ne retire que dans les **textes affichés** et les attributs `value="…"` : jamais dans
   `data-testid`, `class`, `style`, `href`, `name`, pour ne pas casser la structure ni les gestes.
3. Neutralise la pièce de démonstration : l'inclusion `Piece` sans données réelles passe à vide, et
   les textes figés de `composants/Piece.twig` (adresses, « Prestation principale », etc.) sont
   retirés des textes affichés. Les écrans qui passent de vraies données à `composant('Piece', …)`
   continuent de les afficher.
4. Les inclusions `Entete` et `Rail` ne sont jamais concernées : leurs libellés viennent du
   fournisseur commun `Contexte` (compteurs et initiales réels).

`CLES_TECHNIQUES` (styles, icônes, couleurs, URL, testids) est public pour que l'oracle
transversal applique exactement le même filtre que le rendu.

## Test transversal

`tests/php/Ui/MaquetteZeroFacticeTest.php` :

- pour **chaque écran présent au Registre** et ayant un gabarit, appelle son fournisseur avec des
  données réelles de test (document synthétique déposé, base `gedv2_test`, fonds éphémère) ;
- extrait la liste des chaînes de `templates/maquette/donnees/<Ecran>.js` en exécutant le JS
  (`renderVals()`), valeurs texte de plus de 6 caractères, sans aucune liste recopiée ;
- pour les écrans qui incluent `Piece`, ajoute les chaînes de `donnees/Piece.js` ;
- retire les chaînes réellement fournies par le fournisseur et les libellés communs du rail ;
- vérifie que le **texte affiché** (nœuds texte + valeurs de champs) ne contient aucune des chaînes
  restantes.

Une seconde assertion ciblée vérifie le constat : la fiche d'une pièce réelle ne contient ni
« Informatique des Monts Sàrl », ni « Exemple Sàrl », ni « Prestation principale », ni « 4 800.00 »
ni « CM-2027-04 » ; les initiales affichées sont celles du lecteur (`TE`), jamais `OP`.

## Résultats des vérifications

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpstan analyse --memory-limit=2G --no-progress` | **0 erreur** |
| `php vendor/bin/phpunit --filter 'MaquetteZeroFacticeTest|MaquetteBranchementTest|MaquetteFournisseurFicheTest|EcransTest|MaquetteSocleBasculeTest|MaquetteGabaritsTest|MaquetteBasculeTest'` | **70 tests / 1116 assertions, vert** |
| `php vendor/bin/phpunit tests/php/Ui` | **249 tests / 2387 assertions**, 3 échecs **PDF/A connus et tolérés** (`PdfaEcranTest`) |
| `php vendor/bin/phpunit tests/php/Edition` | **67 tests / 219 assertions, vert** |
| `php tests/e2e/preparer-ecrans.php` | document `9010` déposé, `.meta.json` porte `id: 9010` |
| Navigateur réel `/documents/9010` compte testeur | H1 = titre réel, bouton visible **« Ouvrir »**, aucune chaîne de la maquette (vérifié : titre, émetteur, ARC, extraction, « vérifiée ce matin », initiales OP) |
| `curl /documents/209` connecté | **404**, écran d'erreur commun |

## Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, 0 erreur (4 erreurs introduites puis corrigées :
  comparaisons de null devenues impossibles après le retour 404, offset de `preg_match_all`).
- **php-reviewer** : pas de `catch (Throwable)` muet ajouté ; les erreurs de préparation E2E sont
  nommées ; `declare(strict_types=1)` partout ; pas de SQL construit avec une entrée client.
- **security-reviewer** : le 404 ne distingue pas « inexistant » de « hors droits » (pas de fuite) ;
  aucune entrée utilisateur n'entre dans une requête SQL de la préparation (identifiant fixe).
- **silent-failure-hunter** : les pans de lecture (Document, Piece, règles) continuent de tracer ;
  aucune erreur avalée dans le garde-fou ; les `@unlink` de la préparation ne masquent qu'un
  artefact synthétique déjà absent.
- **TDD** : oracles adaptés/ajoutés (404, ouverture par type, transversal zéro-factice) ; aucun test
  affaibli. Les deux tests qui attendaient un 200 sur un document inexistant vérifient désormais le
  404 et l'absence de données de maquette.

## Fichiers touchés

- `src/Ui/Ecrans.php` (retour 404 de la fiche, métadonnées d'ouverture)
- `src/Ui/Maquette/Ecran.php` (garde-fou localisé)
- `src/Ui/Maquette/FournisseurFiche.php` (contrat vide pour un document inconnu)
- `public/assets/js/ui/fiche-maquette.js` (libellé/action d'ouverture)
- `tools/ui/maquettes.json` (`Fiche` → `/documents/9010`)
- `tests/e2e/preparer-ecrans.php` (document 9010)
- `tests/php/EcransTest.php`, `tests/php/Ui/MaquetteBranchementTest.php`,
  `tests/php/Ui/MaquetteFournisseurFicheTest.php`, `tests/php/Ui/MaquetteZeroFacticeTest.php` (nouveau)

## Reste / demandes hors secteur

- Les textes figés de `templates/maquette/pages/Fiche.twig` (titre, ARC, « Extrait par vous… ») sont
  remplacés **après chargement** par `fiche-maquette.js` ; le HTML serveur les porte encore un
  instant. Les supprimer côté serveur demanderait de régénérer les gabarits ou de faire porter les
  métadonnées de fiche au contrat `Fournisseur` (hors périmètre de ce lot). Le 404 et le garde-fou
  couvrent le cas « document inexistant » et les données de `donnees/*.js` / `valeurs/*.json`.
- 3 échecs `PdfaEcranTest` connus et tolérés (liste du lot), sans lien avec ce changement.

ETAT: fini
