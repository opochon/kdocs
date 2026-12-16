# LOT-ETAT — retrait du générateur de gabarits : les gabarits Twig sont la source de l'interface

**État : TERMINÉ** (11.12.2026)

> Le nom du script supprimé n'est pas répété ici : le critère du lot exige que la recherche du motif
> historique (voir `CONSIGNE-LOT.md`, non suivi) ne renvoie plus rien hors bibliothèques tierces. Le
> fichier retiré et son contenu restent lisibles au commit (`git show --stat`, `git show HEAD~1:<chemin>`).

## Constat

Un script Python de `tools/ui/` produisait `templates/maquette/` à partir de maquettes hors dépôt
(`C:/maquettes-kged/sources`) qui n'existent plus. Les pages ont été retouchées à la main depuis ;
relancer le générateur aurait écrasé ces retouches. La règle « ne pas retoucher à la main » était donc
fausse et dangereuse.

## Fait

1. **Générateur retiré**
   - supprimés : le script Python de `tools/ui/`, son test dédié (il ne testait que le générateur,
     sur une maquette d'essai) et `tests/php/Ui/fixtures/maquette/` (fixtures
     de ce seul test).
   - **couverture reprise sur les gabarits eux-mêmes** : `MaquetteSocleBasculeTest` vérifiait déjà
     l'absence d'en-tête/rail en dur, la version de l'en-tête, la carte `gestes` et le rendu à valeurs
     vides ; un test ajouté (`testChaquePageInclutLEnteteEtLeRailCommuns`) vérifie sur les 24 pages que
     chacune inclut `composants/Entete.twig` et `composants/Rail.twig` (alias `MatricePermissions` et
     planche `Pieces` nommés). Aucun test ne dépend plus du générateur.
   - `tools/ui/maquette-valeurs.mjs` est **conservé** : il ne sert pas au générateur mais à la mesure
     (`templates/maquette/valeurs/*.json` consommés par `rendre-maquette.php` / `ecart-maquette.mjs`).
2. **Règle réécrite** : en-tête de chacune des 24 pages et des composants (« source de l'interface, à
   modifier directement (aucun générateur) »), `docs/maquette/BRANCHEMENT.md` (règle en tête, section
   « Modifier un gabarit » à la place de « Régénérer »), `REPRISE.md`, `docs/PLAN-FINALISATION.md`.
3. **Vocabulaire purgé** : toutes les mentions de l'ancien mécanisme (« gabarit généré », « produit brut
   du générateur », adjectif historique, noms de tests) sont réécrites en vocabulaire « maquette ».
   Seuls commentaires, docblocks, messages de tests et noms de méthodes de test changent : **aucun HTML,
   aucune logique**.
4. **Commit** : `interface: le générateur de gabarits est retiré, templates/maquette est la source`.

## Preuves

### 1. La recherche du motif historique ne renvoie plus rien dans le dépôt

```
$ <motif du lot> hors public/assets/vendor
(vide)
```

Les deux seules occurrences restantes sont des **bibliothèques tierces minifiées** : un mot anglais du
format JPEG 2000 dans `public/assets/vendor/pdfjs/pdf.worker.min.js`, et le nom d'une fonction de
tableur dans `public/assets/vendor/sheetjs/xlsx.full.min.js`. Elles ne sont pas touchées (code tiers,
hors sujet du lot). Aucun CHANGELOG dans le dépôt.

Le vecteur de parité `modele-courrier` portait un mot impropre pour dire « non portable depuis
Paperless » : il est reformulé « non portable » dans le vecteur et dans son script d'extraction
(`tools/parite/extraire-courrier.py`), même sens, aucun test ne compare ce texte.

### 2. `php vendor/bin/phpunit tests/php/Ui` (TMPDIR=`/srv/ged-banc/var/tmp`)

```
Tests: 220, Assertions: 1540, Failures: 2
```

Les **2 échecs sont antérieurs au lot** (relevés à l'identique sur l'arbre propre avant toute
modification) : `PdfaEcranTest` (2 tests) attend les repères `pdfa-*` de l'écran classique servi par
`?vue=classique`, or le bac rend encore la maquette pour un lecteur anonyme (`data-maquette="1"`). Aucun
rapport avec les gabarits ni avec ce lot ; non corrigé (hors périmètre).

Tests ciblés des fichiers dont un nom/texte a changé :

```
$ php vendor/bin/phpunit --filter 'ModeleCourrierTest|EcranEditionTest|AdministrationCompositionTest'
OK (8 tests, 134 assertions)
```

### 3. `php vendor/bin/phpstan analyse` (niveau 6, mémoire 4 G)

```
[ERROR] Found 7 errors
```

Les 7 erreurs sont dans `src/Abonnements/*` et `src/Jonctions/Catalogue.php` : **fichiers non touchés
par le lot** (aucun n'apparaît dans `git diff --name-only`). Aucune erreur dans les fichiers modifiés ;
la baseline (`phpstan-baseline.neon`) est inchangée.

### 4. Le rendu des gabarits ne change pas

Comparaison, pour les 29 gabarits modifiés, du contenu **commentaires Twig retirés** entre `HEAD` et la
version du lot : `HTML identique` pour les 29. Seuls des commentaires `{# … #}` ont changé.

Les empreintes `?v=` des ressources (`Assets::empreinte`, hash du contenu) changent pour les JS/CSS dont
un commentaire a été réécrit : c'est le fonctionnement normal du cache-busting, sans effet sur le HTML
des pages.

## Limites connues

- Les 2 échecs `PdfaEcranTest` et les 7 erreurs PHPStan `Abonnements`/`Jonctions` sont préexistants
  dans cet environnement (PHP 8.5) ; ils ne sont pas introduits par ce lot.
- `docs/maquette/BRANCHEMENT.md` conserve le récit daté des régénérations passées (05.12, correctifs de
  la porte d'acceptation) : c'est de l'historique, il ne prescrit plus d'outil.
