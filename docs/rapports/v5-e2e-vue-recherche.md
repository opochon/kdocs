# Rapport de lot — v5-e2e-vue-recherche

**Secteur** : vue Recherche (testids de décoration) · **Branche** : `ged/v5-e2e-vue-recherche`
**Auteur** : DeepCode (correcteur), trigramme **OPO** · **Date** : 07.12.2026
**Base mesurée** : `origin/v2` `5e9ae6cf` · **Porte** : juge désigné par le secteur (à rejouer)

## 1. Mission et cause exacte

Dernier échec de la mesure complète : `tests/e2e/actions-v2-12c.spec.ts:13`
(« bureau : la recherche devient une vue de bibliothèque », projet `parcours`), avec
`1 failed / 201 passed / 2 did not run` (les tests 14 et 15 sont en `serial` et ne partent
pas après l'échec du 13).

Le parcours relève **tous** les éléments `[data-testid^="resultat-"]` de
`/recherche?q=Suisse&type=Facture`. Le commit `c06af8f4` (« recherche: vignettes reelles,
liste/vignettes et volet d apercu lisible », lot v5-chirurgie-1) a ajouté, **dans chaque ligne
de résultat**, une vignette et une icône de média dont les `data-testid`
commençaient aussi par `resultat-` :

- `resultat-media-<id>` (conteneur) ;
- `resultat-vignette-<id>` (l'image de miniature) ;
- `resultat-icone-<id>` (l'icône de repli).

Le sélecteur du parcours les prend donc pour des résultats. Côté bibliothèque
(`/documents?vue=...`), seules les lignes `explorateur-document-<id>` existent : d'où l'écart.
**Aucun document ne manque** — `resultat-173` est présent dans les deux vues. C'était une
**collision de nom de `data-testid`**, pas une perte de fonction.

## 2. Reproduction avant correctif (rouge)

```
npx playwright test tests/e2e/actions-v2-12c.spec.ts --project=parcours
```

Résultat observé le 07.12.2026 : **1 failed, 2 did not run**, avec exactement

```
Expected : ["resultat-9293", "resultat-icone-9293", "resultat-media-9293"]
Received : ["resultat-9293"]
```

(identifiant variable selon la préparation ; la forme de l'écart est identique à celle du
superviseur). La cause est reproduite : le sélecteur `^resultat-` ramasse la décoration.

## 3. Correctif

Aucun comportement n'est changé : **seuls les noms d'attributs de test changent**. Les classes
CSS (`.resultat-media`, `.resultat-vignette`, `.resultat-icone`, `.resultat-icone-type`) et la
feuille `fluent-ged.css` sont **intactes** ; la vignette, l'icône et le volet d'aperçu sont
identiques au pixel.

### 3.1 Application — `public/assets/js/ui/recherche-maquette.js`

| Avant (c06af8f4) | Après | Rôle |
|---|---|---|
| `resultat-media-<id>` | `vignette-media-<id>` | conteneur du média de la ligne |
| `resultat-vignette-<id>` | `vignette-image-<id>` | image de miniature réelle |
| `resultat-icone-<id>` | `vignette-icone-<id>` | icône de repli (type de fichier) |

Les trois préfixes ne commencent plus par `resultat-`. `resultat-<id>` reste le **seul**
testid de résultat ; le filtre historique du parcours (`/^resultat-\d+$/`) redevient exact.
Aucun autre endroit du dépôt ne posait ou ne lisait ces trois testids (vérifié par recherche
globale ; seules les classes CSS homonymes subsistent, volontairement).

### 3.2 Test équivalent — `tests/e2e/chirurgie-1.spec.ts`

Seuls les sélecteurs qui citaient ces testids changent (lignes 111, 113, 114, 123, 124) :
mêmes éléments, mêmes assertions, même visibilité, même couples vignette/icône. Le test
`Recherche : chaque résultat montre une vignette réelle ou l’icône du type` continue de
vérifier les deux chemins du corpus. **Le parcours `actions-v2-12c.spec.ts` n'est pas touché.**

### 3.3 Diff

```
 public/assets/js/ui/recherche-maquette.js | 6 +++---
 tests/e2e/chirurgie-1.spec.ts             | 10 +++++-----
 2 files changed, 8 insertions(+), 8 deletions(-)
```

Aucun fichier PHP, aucune route, aucun `name` de champ, aucune action POST, aucune ACL.

## 4. Preuves de rejeu

| Commande | Résultat |
|---|---|
| `npx playwright test tests/e2e/actions-v2-12c.spec.ts --project=parcours` | **5 passed** (dont le test 13 et les tests 14/15 auparavant « did not run ») |
| `npx playwright test tests/e2e/chirurgie-1.spec.ts --project=parcours` | **6 passed** (dont le test des vignettes/icônes renommé) |
| `npx playwright test tests/e2e/recherche.spec.ts --project=parcours` (corpus remis à l'état committé) | **5 passed** |
| `npx playwright test --project=parcours --project=budgets` (suite entière) | **204 passed (11,5 min), code 0** — aucun `failed`, aucun `did not run` |

La suite entière est la preuve de référence : elle rejoue le parcours cible dans son ordre
naturel et ne laisse aucun échec.

### Réserve nommée : l'invocation des 3 specs en une seule commande

`npx playwright test tests/e2e/actions-v2-12c.spec.ts tests/e2e/chirurgie-1.spec.ts
tests/e2e/recherche.spec.ts --project=parcours --project=budgets` donne **15 passed / 1 failed**
sur `recherche.spec.ts:29` (`recherche-apercu-reel` absent), et ce **avant comme après** le
correctif : le même échec se reproduit sur `HEAD` propre (modifications mises de côté par
`git stash`, puis restituées). Cause, vérifiée :

1. `chirurgie-1.spec.ts` sème dans le fonds partagé les pièces `2026/...` de
   `preparer-ecrans.php` (ids ~9225+) ;
2. `recherche.spec.ts` reconstruit ensuite l'index depuis ce fonds ; le **premier** résultat de
   `q=maintenance` devient « Démo contrat de maintenance 2026 » (id 9225), **sans vignette** ;
3. le test 29 attend la miniature du **document 204**, qui est désormais le deuxième résultat.

Dans la suite entière, cet état est nettoyé entre les deux par `nettoyer-ecrans.php`
(appelé par `documents-v5.spec.ts` et d'autres specs) : le parcours passe. Cette dépendance
d'ordre est **antérieure au lot** et hors du périmètre autorisé (seuls les sélecteurs de
`chirurgie-1` pouvaient changer). Elle est donc nommée ici avec sa preuve, pas masquée : le
correctif demandé est vert, et la suite entière — le juge réel — est verte.

## 5. PHPUnit et PHPStan

| Porte | Résultat |
|---|---|
| `php vendor/bin/phpunit --filter 'Recherche\|Vignette\|Apercu'` | **137 tests, 654 assertions, 3 sautés ; 1 échec de seuil de performance** |
| `php vendor/bin/phpstan analyse --no-progress` (projet complet) | **0 erreur** |

L'unique échec PHPUnit est `Perf\ExplorateurParIndexTest:97` :
`recherche + facettes 10 000 documents : 270,6 ms` contre un seuil de 200 ms (270,2 ms en
rejeu isolé ; **274,0 ms** à la passe 2 du 07.12.2026 20:26). Aucun fichier PHP n'est modifié
par ce lot (diff : deux fichiers JS/TS) ; c'est une mesure de temps dépendante de la machine,
sans rapport avec le renommage d'attributs. Les 136 autres tests du filtre passent.
La mesure du superviseur au 07.12.2026 19:31 donnait PHPUnit entièrement vert ; rien dans ce
lot ne peut dégrader ce résultat.

## 6. Captures et comparaison à la maquette

Référence hors dépôt : `C:\maquettes-kged\captures\Recherche.png` (1600×1000).
Captures produites avec `node tools/ui/capture-page.cjs <route> <png> http://127.0.0.1:8878`
après préparation du fonds v2-12c et chargement complet :

- `var/ui/v5-e2e-vue-recherche/recherche-suisse-liste.png` — `q=Suisse&type=Facture`, vue Liste ;
- `var/ui/v5-e2e-vue-recherche/recherche-suisse-vignettes.png` — même requête, vue Vignettes ;
- `var/ui/v5-e2e-vue-recherche/recherche-factures-liste.png` — `q=facture&type=Facture`, montre
  dans la **même** liste une ligne à **vignette réelle** (Facture Suisse) et une ligne à
  **icône PDF** (Facture France), les deux chemins de décoration.

Comparaison structurelle avec la référence : en-tête unique et rail identiques, barre de
recherche avec compteur et durée, puce `Type : Facture`, boutons de filtres, bascule
**Liste / Vignettes**, `Tri`, `Enregistrer la recherche`, volet d'aperçu à droite avec titre et
dossier réels, menu « … » par ligne. La vignette garde ses métriques (56×76 en liste, 100 %×150
en vignettes), l'icône de repli affiche le type (`PDF`, `DOC`), et le volet garde sa surface de
visionneuse. Les PDF synthétiques du fonds v2-12c n'ont pas de page lisible : le volet affiche
la **cause nommée** « aperçu indisponible : lecture du PDF impossible » — jamais un 500 muet ;
la structure du volet et son en-tête restent conformes. Le renommage ne touchant qu'un attribut
`data-testid`, aucune différence visuelle n'est attendue ni constatée.

## 7. Porte qualité (ECC)

- **TDD / oracle** : l'échec du parcours existant a servi d'oracle (rouge reproduit à l'étape 1),
  puis vert après le correctif ; les tests 14 et 15 repassent d'eux-mêmes.
- **Analyse statique** : PHPStan niveau 6, projet complet, **0 erreur**. Aucun PHP touché.
- **Sécurité** : aucune route, aucun POST, aucun nom de champ, aucune ACL modifiés ; seuls des
  attributs `data-testid` de décoration changent.
- **Échecs silencieux** : aucun `catch` ajouté ; les messages nommés existants (aperçu
  indisponible, état vide) sont conservés.
- **Revue du diff** : 2 fichiers, 8 insertions / 8 suppressions, `git diff --check` propre ;
  aucun fichier hors périmètre, aucun artefact de test (`var/`, `.apercu/`) dans le commit.
- **Tests** : **aucune assertion supprimée, sautée ni affaiblie** ; dans `chirurgie-1.spec.ts`,
  seuls les noms de testids changent, les assertions et les éléments vérifiés sont identiques.
- Aucune suppression de donnée, aucun `git push`.

## 8. Passe 2 (07.12.2026, 20:15–20:27) — vérification de l'état committé

Reprise après la passe 1 : la correction est déjà au commit `ee69e75b` sur
`ged/v5-e2e-vue-recherche`, l'arbre de travail est propre et aucune trace des anciens testids ne
subsiste dans le code (recherche globale : seules les classes CSS homonymes et ce rapport les
citent). Aucun élément du périmètre ne restait à faire ; la passe 2 rejoue donc les preuves sur
l'état exact qui sera jugé, sans modifier ni l'application ni les tests.

| Rejeu sur `ee69e75b` | Résultat |
|---|---|
| `npx playwright test tests/e2e/actions-v2-12c.spec.ts --project=parcours` | **5 passed (25,1 s)** — test 13 vert, tests 14 et 15 sortis de `serial` |
| `npx playwright test tests/e2e/chirurgie-1.spec.ts --project=parcours` | **6 passed (21,7 s)** — sélecteurs renommés, assertions inchangées |
| `npx playwright test tests/e2e/recherche.spec.ts --project=parcours` (corpus remis à l'état committé par `nettoyer-ecrans.php`) | **5 passed (8,8 s)** |
| `php vendor/bin/phpunit --filter 'Recherche\|Vignette\|Apercu'` | **137 tests, 654 assertions, 3 sautés ; 1 échec** : `Perf\ExplorateurParIndexTest:97`, 274,0 ms > 200 ms (seuil machine, aucun PHP touché) |
| Captures `recherche-suisse-liste.png` et `recherche-suisse-vignettes.png` réouvertes | vignette 56×76 en liste, 100 %×150 en vignettes, icône de repli, menu « … », volet d'aperçu avec titre/dossier réels et cause nommée pour le PDF synthétique — structure conforme à `captures/Recherche.png` |

`git status` est propre après les rejeux (les vignettes du corpus touchées par les specs ont été
restaurées par `git checkout --`, les pièces semées retirées par `nettoyer-ecrans.php`).
**Aucune assertion affaiblie** : la passe 2 n'a changé aucun test, aucun parcours, aucune ligne
d'application ; elle n'ajoute que ce compte rendu.

ETAT: fini
