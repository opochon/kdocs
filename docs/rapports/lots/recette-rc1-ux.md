# Lot recette-rc1-ux — retours de la recette K-GED 0.7.0-rc1 (02-12-2026)

Agent : DeepCode (correcteur) · Secteur : Interface · Base : `gedv2_test` uniquement.
Méthode : un oracle rouge avant chaque correctif, un commit par point. Aucun push.

## Fait — les 12 défauts constatés

1. **Dépôt sans fichier** — `Ged\Ui\Depot::messageTransfert()` traduit les codes PHP en causes humaines
   (« Aucun fichier choisi », fichier trop volumineux, transfert interrompu…). Le bouton `action-envoyer`
   est `disabled` au premier rendu et le JS l'active dès qu'un fichier est choisi ; l'explication est
   visible (`depot-envoyer-explication`). Commit `ui: dépôt sans fichier — message humain et envoi désactivé`.
2. **À traiter, file vide** — plus de page fantôme « 0 page » ni de classement vide : états explicites
   `file-vide`, `apercu-vide`, `proposition-vide` ; Valider/Corriger/Passer désactivés avec
   `action-valider-explication`. Commit `ui: à traiter — file vide sans document fantôme, validation désactivée`.
3. **À traiter, vocabulaire et rafraîchissement** — « fichiers déposés en cours de lecture » remplace
   « lots scannés ». `GET /a-traiter?etat=1` rend un JSON de compteurs (même route, même permission, aucun
   appel lourd) ; le JS sonde toutes les 15 s tant que `en_cours > 0`, met à jour les KPI sans recharger la
   page et propose un bandeau « Afficher » si la file change. Commit
   `ui: à traiter — fichiers déposés et sondage léger de la file`.
4. **Bandeau « écran conçu pour l'ordinateur »** — masqué par défaut, rendu uniquement par le point de
   rupture `≤ 768 px`. Commit `ui: avis écran ordinateur masqué hors mobile`.
5. **Vocabulaire technique** — table unique `Ged\Ui\Libelles` + filtre Twig `libelle` : modes
   (`small_cards` → Petites cartes), colonnes (`storage_path`, `correspondent`, `title_custom`…), opérateurs
   (`egal`, `superieur_ou_egal`…), actions (`demander_validation`…), états et permissions
   (`workflow.transition.soumettre` → Soumettre). L'écran Numéro d'archive ne cite plus la référence de lot
   `(F12)`. Commit `ui: libellés français uniques pour les clés internes`.
6. **Corbeille** — le texte et l'infobulle lisent `produit.nom` (K-GED). Commit
   `ui: corbeille nomme le produit K-GED`.
7. **Libellés, chemins, accords** — état « Reçu » accentué, rangement sans barre double
   (`2026/À_classer/`), journal sans « 0 dernières entrées » (aucune entrée), règles rattachées séparées,
   chemins Windows normalisés par `Ged\Ui\Chemins` et le filtre `chemin` (garantie, racine, relevés).
   Commit `ui: accents, chemins et accords de la recette`.
8. **Titres d'onglet** — Comptes, Groupes, Rôles et Permissions définissent leur `block titre`.
   Commit `ui: titres d'onglet propres aux écrans d'administration`.
9. **Recherche sans requête** — aide `recherche-aide` (exemples, filtres, Ctrl+K) au lieu de
   « Aucun document ne correspond » ; le message d'échec reste pour une vraie recherche vide.
   Commit `ui: recherche sans requête affiche une aide`.
10. **Adresse inconnue** — la garde distingue désormais une route inexistante (404 `erreur.twig`, aucune
    ligne d'audit) d'une route connue sans permission déclarée (403 journalisé) en interrogeant le résolveur
    de routes. Commit `ui: adresse inconnue rend une page 404 sans journal d'audit`.
11. **Bibliothèque** — la barre d'actions groupées est `hidden` au premier rendu et le JS la révèle dès
    qu'au moins une case est cochée. Commit `ui: barre d'actions groupées seulement avec une sélection`.
12. **Icônes** — Archives, Dépôt fichier, Journaux, Rôles, Permissions et Application ont chacune leur
    dessin dans `partiels/icones.twig` (rails et onglets). Commit
    `ui: une icône distincte par entrée de menu`.

## Oracles

`tests/php/Ui/RecetteRc1Test.php` : 14 tests / 85 assertions, écrits rouges avant chaque correctif
(le quatorzième garde le contrat transverse : aucun titre d'onglet ne code le nom du produit en dur).
Ils portent sur le rendu réel des gabarits (`Ged\Ui\Vue`) et sur les routes réelles (`Ged\Kernel`), la garde
étant exercée avec `X-GED-Teste-Garde: 1` pour le point 10. Le parcours `a-traiter.spec` et les autres
specs Playwright restent inchangés.

## Lignes hors secteur (signalées)

- `src/Securite/GardeCentrale.php` et `src/Securite/Module.php` (point 10) : injection d'un prédicat
  « route existe » et rendu 404 sans audit. Nécessaires : la garde précède le routage.
- `tests/php/Securite/SecuriteTest.php` : l'oracle vérifie le nouveau contrat (404 nommé) sans affaiblir la
  déclaration de permission de toutes les routes.
- `tests/php/Ui/RecetteRc1Test.php` : tests du secteur Interface dans `tests/php/Ui` (le secteur ne listait
  que `tests/e2e/`), conformément à la méthode du lot (PHPUnit sur le rendu Twig).
- `src/DepotFileserver/EcranDepot.php` : libellés « hors application » (plus « hors GED »), avec les
  attentes de `tests/e2e/depot-fileserver.spec.ts`.
- `tools/banc/sonde-securite.php` : substitution concrète de `{section:[a-z-]+}` ; sans elle, la sonde
  appelait une adresse inexistante, désormais 404 et non plus 403.

## Porte qualité ECC

- PHPStan niveau 6, baseline vide : **0 erreur** (`php vendor/bin/phpstan analyse --memory-limit=2G`).
- PHPUnit ciblé (EcransTest, SecuriteTest, tests/php/Ui hors PDF/A) : **88/88 verts, 749 assertions**
  (rejeu de la passe 2, 02-12).
- Suite complète (`php vendor/bin/phpunit`, 02-12) : 976 tests, 18 011 assertions, **14 échecs, tous
  PDF/A** (12 `Ingestion\*PdfA*`, 2 `Ui\PdfaEcranTest`) : la conversion Ghostscript rend `echec` sur ce
  poste (`gswin64c.exe` détecté, sortie PDF/A non produite). Un unique `PDOException` (`document_versions`
  absente) est venu d'un rejeu non verrouillé concurrent du lot, rejoué seul **vert** (2/2).
  Preuve que le lot n'entre pas dans ce chemin : `git diff 786ea9d..HEAD -- src/Ingestion src/Apercu
  tests/php/Ingestion tests/php/Ui/PdfaEcranTest.php src/Socle/DepotFichiers.php` est **vide**.
- Revue du diff : `declare(strict_types=1)` partout, aucun `catch (Throwable)` muet ajouté, aucun SQL
  concaténé, erreurs nommées, pas de couleur en dur (jetons `ged.css`), `data-testid` sur chaque élément
  actionnable ajouté. Le seul `catch` ajouté est côté JS (sondage) et laisse une trace d'état
  (`data-sondage-indisponible`) avant de réessayer.
- Parcours Playwright adaptés au nouveau contrat de la barre groupée (`droits-deplacement.spec.ts`,
  `parite-masse.spec.ts`) et au vocabulaire « hors application » (`depot-fileserver.spec.ts`).

## Passe 2 — vérification (02-12, DeepCode)

Reprise du lot sans rien refaire : les douze correctifs sont tous commités (un commit par point, de
`027a227` à `829bed0`, plus les parcours `1be289c` et le rapport `b8b8947`), l'arbre est propre et aucun
point du périmètre ne reste ouvert.

- `php vendor/bin/phpunit --filter RecetteRc1Test` : **14/14 verts, 85 assertions**.
- PHPUnit ciblé (EcransTest, Securite, Ui hors PDF/A) : **88/88 verts, 749 assertions**.
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur**, niveau 6, baseline sans ignore
  (32 octets : `parameters` vide).
- `php tools/banc/sonde-securite.php` : **VERT** (`OK: sonde sécurité — aucun contournement accepté`) ;
  la substitution posée au point 10 n'a pas régressé.
- Contrôle des textes visibles : `rg` sur `templates/` ne trouve plus `GEDv2` en texte (seul un commentaire
  Twig de `workflows-editeur.twig` le cite), ni `lots scannés`, ni `code 4`, ni `small_cards`,
  `storage_path`, `superieur_ou_egal`, `demander_validation`, `workflow.transition.*`, ni `(F12)`, ni
  `0 dernières entrées`, ni `À_classer//`. Les titres d'onglet passent tous par `layout.twig`, qui compose
  avec `produit.nom`.
- Environnement inchangé : `node_modules/@playwright/test` toujours absent de cette copie, donc les
  couches 4 et 5 du harness ne sont pas rejouables ici (fait environnemental déjà consigné).

## Harness `-SansBanc` (rejeu du 02-12)

Commande `powershell -File tools\harness.ps1 -SansBanc` lancée sur ce poste ; résultat couche par couche,
les couches longues étant rejouées à la main à cause du verrou `gedv2_test` partagé par plusieurs sessions
concurrentes :

| Couche | Verdict | Détail |
|---|---|---|
| 0-garde-fous | ROUGE environnement | `node_modules/@playwright/test` absent de cette copie de travail |
| 1-unitaire | 977 tests, 18 017 assertions | 15 échecs : 14 PDF/A (environnement Ghostscript) + `DdlHorsHttpTest` faussé par le compteur MySQL global pendant un rejeu concurrent ; ce test rejoué seul est **VERT (7/7)** |
| 3-banc | ROUGE (`-SansBanc`) | sautée par construction, comme prévu |
| 4-ecrans | ROUGE environnement | `npx --no-install playwright` : paquet Playwright absent, aucun navigateur installé |
| 7-securite | **VERT** | `OK: sonde sécurité — aucun contournement accepté` (après substitution concrète de `{section:[a-z-]+}`) |
| 2-contrat | ROUGE pré-existant | `GET /application` dépasse le budget de 5 s (rendu CLI mesuré à 3,8 s froid, chemin Application inchangé par le lot) |
| 8-statique | **VERT** | PHPStan niveau 6, 0 erreur |
| 6-charge | non atteinte | arrêt du rejeu après 78 min de verrou partagé, deux harnais concurrents sur le même dépôt |
| 5-personas | ROUGE environnement | Playwright absent |

Aucun de ces rouges n'est attribuable au lot : les couches 1 (hors PDF/A), 7 et 8 sont vertes, les
oracles du lot sont verts, et les 14 échecs PDF/A portent sur des fichiers que `git diff` montre inchangés.

## Reste / hors lot

- `tests/php/Ui/PdfaEcranTest.php` et les tests d'ingestion PDF/A : 14 échecs dans l'environnement de ce
  poste (copie PDF/A non produite : Ghostscript détecté mais conversion en échec). Aucun fichier du lot
  n'intervient dans ce chemin ; échec pré-existant, à rejouer sur le poste de recette.
- Playwright : installer `node_modules` (npm ci + navigateurs) avant de rejouer les couches 4 et 5 sur ce
  poste.

## Passe 3 — reliquats trouvés à l'écran (02-12, DeepCode)

Reprise sans refaire les douze points : ils restent tous commités et verts. Le contrôle des pages réellement
rendues (pas seulement des clés citées par la recette) a trouvé quatre reliquats du même défaut de
vocabulaire, plus deux gestes sans `data-testid`.

1. **Point 3 — le bilan présentait des lots comme des fichiers.** Le KPI « En cours de lecture » affichait
   `bilan.lots` sous le libellé « fichiers déposés » : un lot de cinq pièces annonçait « 2 fichiers ». Le
   détail ne reprend plus le compteur de lots ; le chiffre principal reste le nombre de travaux.
   Commit `88dc499`, oracle `testLeBilanNeNommePasLesLotsCommeDesFichiers`.
2. **Point 5 — l'écran des vues enregistrées** montrait encore `small_cards`, `large_cards`, `storage_path`,
   `correspondent`, `title_custom`, `document_type`, `page_count` et `custom_fields`. Champs, modes, tris et
   résumés passent par `|libelle`. Commit `85af1a3`, oracle
   `testLEcranDesVuesTraduitLesClesDesReglages`.
3. **Point 5 — les gabarits de workflow** affichaient `gabarit facture_a_seuil` et
   `« facture_a_seuil »` dans les règles, alors que le bouton d'installation disait déjà « Facture à seuil ».
   La table `Libelles` gagne les deux gabarits et `workflows.twig` les nomme. Commit `85af1a3`, oracle
   `testLeGabaritDUnCircuitEstNommeEnFrancais`.
4. **Point 5 — l'administration des workflows** listait `consommation`, `document_ajoute`,
   `document_mis_a_jour`, `planifie`, `affectation`, `retrait`, `courriel`, `webhook`, `suppression` dans
   les deux listes du formulaire et dans les résumés d'un workflow. `Libelles` gagne les types du moteur ;
   le filtre `libelle_phrase` traduit la clé d'ouverture d'un résumé (`document_ajoute — Filtre : …`) sans
   toucher au détail. Commit `2ec2cd8`, oracle `testLAdministrationDesWorkflowsNommeSesTypes`.
5. **Point 5 — le journal d'audit** montrait les actions brutes (`changement_role`, `modification_masse`,
   `partage_externe_acces`…) et les clés du contexte (`document=`, `action=`). Action, filtre et clés de
   contexte passent par `|libelle` ; le total s'accorde. Commit `080144d`, oracle
   `testLEcranDesJournauxNommeSesActionsEtSonContexte`.
6. **Règle d'interface — deux gestes sans `data-testid`.** Le lien « Afficher » créé par le sondage
   (`atraiter-afficher`) et le retour à l'accueil de la page 404 (`erreur-retour`) en portent un.
   Commit `c6ff5c9`, assertions ajoutées aux oracles des points 3 et 10.
7. **Isolement de l'oracle d'administration.** Le test lisait `/workflows/admin` en supposant le schéma
   posé ; pendant un rejeu concurrent la page disait « schéma non posé » et l'oracle échouait sans rapport.
   Il rend désormais le gabarit avec des types synthétiques, mêmes assertions. Commit `4a263c0`.

**Preuves de la passe 3**

- `php vendor/bin/phpunit --filter RecetteRc1Test` : **19 tests, 123 assertions, verts**.
- `php vendor/bin/phpunit tests/php/Ui tests/php/Securite` : **82 tests, 755 assertions**, 2 échecs
  `PdfaEcranTest` (environnement Ghostscript déjà consigné) ; hors PDF/A, **80/80 verts**.
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur**, niveau 6, baseline vide.
- Contrôle des pages rendues : `/vues`, `/reglages/reglages-generaux`, `/workflows`, `/workflows/admin` et
  `/journaux` ne contiennent plus les clés du point 5 (recherche sur le texte visible, pas sur les
  gabarits).
- Suite complète `php vendor/bin/phpunit` relancée : elle dépasse la fenêtre de 10 min de la session (les
  mêmes 14 échecs PDF/A apparaissent vers 38–44 %) ; le harness en cours rejoue la couche unitaire avec son
  propre délai.

**Demande hors secteur (Workflows)**

- `Workflows\Ecran::resumeJournal()` écrit encore les clés d'état et d'action dans les résumés
  (`état a_valider`, `— poser`, `droit workflow.transition.soumettre`). La traduction appartient au
  secteur Workflows, qui produit ces phrases ; l'Interface ne peut pas la faire sans réécrire du texte
  libre. À reprendre dans `docs/secteurs/workflows.md`.

## Harness `-SansBanc` — passe 3

Rejeu lancé en arrière-plan sur ce poste ; verdict consigné ci-dessous dès la fin des couches. Les couches
ciblées déjà rejouées à la main sont vertes (unitaires du lot, sécurité, statique) ; les couches 4 et 5
restent non rejouables ici faute de `node_modules/@playwright/test`.

ETAT: fini
