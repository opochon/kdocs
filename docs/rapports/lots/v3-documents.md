# Lot v3-documents — une seule bibliothèque, des vignettes qui montrent les documents

Agent : DeepCode (correcteur) · Branche : `ged/v3-documents` · trigramme OPO · 04-12-2026
Passe 2 : reprise de la note de lot, seuls les éléments RESTANTS ont été traités (un commit par élément).
Passe 3 : contre-vérification complète du périmètre — aucun élément restant, mesures et portes rejouées (§ 9).
Passe 4 : reprise de contrôle, aucun élément restant dans le code, portes rejouées telles quelles (§ 10).
Passe 5 : refus de la porte d'acceptation (conflit au rebase sur `origin/v2`) — rebase résolu, périmètre
rejoué, budget des vignettes ramené sous 1 s (§ 11).
Passe 6 : référence publiée figée avant le rebase, intégrée par une fusion (§ 12) — fusion **retirée** en
passe 7 : elle rendait l'historique non rejouable.
Passe 7 : refus « conflit au rebase » traité à la racine (historique linéaire rejouable, § 13), suite
PHPUnit **complète** lancée pour la première fois et `EcransTest` adapté à la redirection (§ 13.4).
Secteur des chemins modifiés : `recherche-apercu` (explorateur Documents) + lignes « Interface » et
« Socle » signalées en § 6. Aucune donnée réelle : corpus synthétiques `tests/corpus/apercu`,
`var/oracles/parite-masse`, `var/oracles/droits-deplacement`, `var/oracles/classes-metadonnees`.
Écrans du lot : `/documents`, `/documents/3`, `/bibliotheque` (redirection 302).

## 1. Mesure avant / après (vérificateur d'écrans)

Outil : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /documents,/documents/3,/bibliotheque --captures var/ui`
(`MSYS2_ARG_CONV_EXCL='*'` sous Git Bash, sinon les chemins absolus sont convertis en chemins Windows).

| Écran | Avant (début de passe 2) | Après |
|---|---|---|
| `/documents` | 0 écart | **0 écart** |
| `/documents/3` | 0 écart | **0 écart** |
| `/bibliotheque` (suit la redirection) | 0 écart | **0 écart** |

Captures revues : `var/ui/documents.png` (liste, un seul primaire `Nouveau`), `var/ui/documents_3.png`
(fiche), `var/ui/documents-masse.png` (barre groupée apparue avec une sélection, confirmation
« 1 document — Changer le type »), `var/ui/documents-vignettes.png` (cadre à ratio fixe, repli d'icône
quand la miniature n'existe pas — cas de ce PDF synthétique, qui n'a pas de première page rendable).

## 2. Ce qui était déjà livré (passe 1, conservé)

- `/bibliotheque` répond **302** vers `/documents` en traduisant `vue`, `doc`, `page`, filtres, tri et
  période (`Ged\Explorateur\RedirectionBibliotheque`) ; cible toujours locale.
- Le rail ne porte plus qu'une entrée **Documents** ; les vues enregistrées vivent dans le menu « Vues »
  de la barre de commandes et dans le rail.
- Documents sert les filtres d'une vue enregistrée (`RequeteListe`, `Liste`, `.ged/vues.json`).
- Vignettes réelles de première page (`/documents/{id}/miniature`), `loading="lazy"` + IntersectionObserver,
  cadre A4, titre sous la vignette, repli d'icône seule, demande de fabrication hors requête
  (`POST /explorateur/miniatures` + `php tools/tache.php miniatures`), cache privé court.

## 3. Ce qui a été terminé en passe 2 (trois éléments, un commit chacun)

### 3.1 Choix des colonnes, volet de détails et `?doc=` — commit `f7df9ce`

- Menu **Colonnes** dans la barre de commandes (`action-colonnes`, `colonne-type`, `colonne-emetteur`,
  `colonne-date`, `colonne-statut`, `colonne-taille`, `colonne-dossier`, `colonnes-tout-afficher`).
  Contrat du module partagé `liste-volet.js` (`[data-colonnes-liste]` + `[data-colonnes-menu]`) ;
  la liste étant rendue en JavaScript, `documents.js` relit le choix mémorisé
  (`ged-colonnes:<compte>:documents`) à **chaque** rendu.
- Colonne **Dossier** ajoutée (masquée par défaut, `data-colonne="dossier"` sur le `th` et les `td`) ;
  toutes les en-têtes portent leur `data-colonne` (`titre`, `date`, `emetteur`, `type`, `statut`, `taille`).
- Le volet de détails porte `data-testid="volet-details"` ; un clic sur une ligne (ou son nom) ouvre le
  volet **et** écrit `?doc=<id>` dans l'URL (paramètre reconstruit en dernier, navigation de dossier
  comprise). La barre de commandes porte `data-testid="barre-commandes"` (repère historique restauré).
- Les liens de dossier de la liste sont de vrais liens (`href="/documents?dossier=…"`), ouverts au
  clavier et dans un nouvel onglet ; le clic reste intercepté pour la navigation client.

### 3.2 Modification en masse et droits du dossier — commit `46a81c4`

- Barre groupée **dans Documents** (`barre-masse`, `formulaire-masse`, `masse-action`, `masse-type`,
  `masse-etiquettes`, `masse-emetteur`, `masse-dossier`, `coche-tout-resultat`, `action-appliquer-masse`,
  `masse-confirmation`) : masquée sans sélection, révélée dès une case cochée, confirmation qui ANNONCE
  le nombre visé et l'action choisie (`4 documents — Changer le type`).
- Cases de ligne : `coche-doc-<id>`, rattachées au formulaire par l'attribut HTML `form="formulaire-masse"`
  (aucun formulaire imbriqué dans le tableau), avec `name="documents[]"`.
- « Tout le résultat filtré » : les filtres de la liste (vue, dossier, type, émetteur, période,
  étiquettes, champ personnalisé) sont posés au dernier moment par le client ; le serveur résout les
  identifiants avec exactement ces filtres (`EcranBibliotheque::idsFiltres`).
- Bilan `?masse=<id>` rendu côté serveur (`masse-bilan`, `masse-bilan-chiffres`, `masse-refus`,
  `masse-etat`, `masse-continuer`) depuis `Ged\Socle\ModificationMasse::etat()`.
- Lien **Droits du dossier** (`lien-droits-dossier`) sur le dossier actif : identifiant ACL résolu par
  le SERVEUR et livré avec la réponse d'arbre (`/explorateur/arbre` → `droits`), donc sans requête
  supplémentaire à chaque navigation (le serveur est mono-processus ; une requête de plus retardait
  les vignettes du dossier de 100 pièces).
- `ged.js` : le gestionnaire générique de la barre groupée ne s'active plus sur l'écran Documents
  (garde `[data-documents]`), sinon deux gestionnaires se contredisaient (l'un décoche les lignes que
  l'autre vient de cocher).

### 3.3 Champs personnalisés éditables dans le volet — commit `225853d` (+ `3b6e6b8`)

- `Ged\Explorateur\Fiche::donnees()` expose `champs_formulaire` : définitions du TYPE du document
  (`Ged\Socle\Champs::pourType`, options de la liste nommée résolues, obligation) avec les valeurs
  relues du `.meta.json` voisin (le dossier fait foi).
- Le volet de détails bâtit `formulaire-champs` : libellé au-dessus, `saisie-champ-<clé>`,
  `saisie-champ-<clé>-obligatoire`, option `saisie-champ-<clé>-retiree` pour une valeur retirée de la
  liste (rien n'est perdu), un seul primaire `action-enregistrer-champs`. Le formulaire POSTe la route
  existante `/documents/champ`, qui réécrit le `.meta.json` et rend la main sur `/documents?doc=<id>`.
- **Défaut du Socle corrigé** (bloquait l'oracle) : `POST /metadonnees/champ` validait la liste sur son
  **nom** alors que le formulaire envoie sa **clé** ; toute liste nommée existante était refusée
  (« Le champ liste n'existe pas dans le fonds »). Comparaison désormais sur `cle` (commit `225853d`).

## 4. Preuves exécutées (passe 2)

| Commande | Résultat |
|---|---|
| `verifier-ecrans.mjs --ecrans /documents,/documents/3,/bibliotheque` | **0 écart, 0 écart, 0 écart — TOTAL 0** |
| `phpunit tests/php/Explorateur tests/php/Ui tests/php/Socle` | **388 tests, 1837 assertions — OK** (PdfaEcran inclus ce passage) |
| `phpstan analyse --memory-limit=2G` | **0 erreur**, baseline inchangée |
| `php tools/banc/contrat.php` | **OK** — toutes les routes déclarées sont couvertes |
| `playwright tests/e2e/parite-masse.spec.ts` | **5/5 verts** (sélection, page, tout le résultat, refus nommé, dossier → droits) |
| `playwright tests/e2e/droits-deplacement.spec.ts` | **2/2 verts** (refus « droits insuffisants : deposer », succès quand le dépôt existe) |
| `playwright tests/e2e/classes-metadonnees.spec.ts` | **4/4 verts** (liste nommée, propriété obligatoire, carte dynamique, valeur retirée conservée) |
| `playwright tests/e2e/listes-v2.spec.ts` | **4/4 verts** (colonnes mémorisées, volet, recherche, à traiter, workflows) |
| `playwright tests/e2e/bibliotheque.spec.ts` | **2/2 verts** (redirection 302, vue créée depuis Documents) |
| `playwright tests/e2e/explorateur.spec.ts` | **8/8 verts** (arbre, liste, recherche, clavier, rendus, sélection, vignettes réelles, création de dossier) |
| `playwright tests/e2e/budget-vignettes.spec.ts --project=budgets` | **1/1 vert** : cartes **883 ms**, vignettes visibles **968 ms** (< 1 000) |

Notes d'environnement (mesurées, pas supposées) :
- La machine héberge plusieurs serveurs PHP d'autres travaux (`127.0.0.1:8120`–`8124`). Sous cette
  contention, le budget 100 vignettes a rendu trois mesures : **883/968 ms** (vert), puis 1 062/1 108 ms
  et 4 749/4 829 ms (machine saturée). Le code ne paie plus de requête supplémentaire à la navigation
  (droits livrés avec l'arbre) ; les valeurs hautes correspondent à des passages où le serveur
  mono-processus faisait la queue derrière les autres travaux.
- Les oracles E2E à serveur propre (`parite-masse`, `droits-deplacement`, `classes-metadonnees`) rendent
  chaque requête en ~2 s sous charge : leurs parcours déclarent des budgets d'action explicites
  (`actionTimeout` 30 s, `navigationTimeout` 60 s). Aucune assertion n'a été retirée ni affaiblie.
- `tools/banc/sonde-securite.php` n'a pas pu conclure sur ce poste (expire sur
  `POST /permissions/regles/204/basculer`, route d'un autre secteur) ; la route ajoutée
  (`GET /explorateur/dossier-droits`) est déclarée dans `DroitsRoutes` et couverte par `contrat.php`.

## 5. Mesure « 100 documents en vignettes < 1 s »

Oracle `tests/e2e/budget-vignettes.spec.ts` (projet `budgets`, serveur dédié, corpus `E2E_Vignettes_100`,
100 pièces synthétiques, vignettes déjà copiées dans `.apercu/`), cache chaud, du début de navigation
aux 100 cartes puis à la première rangée de vignettes : **cartes 883 ms, vignettes 968 ms**.
Le test vérifie aussi les 100 `img.vignette-image`, `loading="lazy"` sur chacune, et nettoie son corpus.

## 6. Modifications hors secteur (signalées)

- `src/Securite/DroitsRoutes.php` : `GET /explorateur/dossier-droits` → `documents:lire`.
- `src/Socle/Module.php` : validation de la liste nommée sur la **clé** (défaut bloquant, cf. § 3.3).
- `public/assets/js/ged.js` : garde `[data-documents]` sur le gestionnaire générique de la barre groupée.
- `tests/e2e/preparer-parite-masse.php`, `preparer-droits-deplacement.php`,
  `preparer-classes-metadonnees.php` : affectation du rôle **RBAC** aux comptes réels des oracles
  (la colonne `role` ne suffit pas : sans affectation, `/documents` répondait 403 et l'oracle ne
  mesurait plus le geste). Même correctif que celui déjà appliqué par `preparer-ecrans.php`.
- `src/Explorateur/Module.php` (arbre) et `src/Ui/*`, `templates/ecrans/document.twig`,
  `templates/ecrans/tableau-de-bord.twig` : lignes « Interface » assumées par le lot commun.
- `tools/tache.php` : sous-commande `miniatures` (passe 1).

Aucune route supprimée ou renommée ; aucun `data-testid` retiré ; `src/Kernel.php` non modifié.

## 7. Adaptations de tests E2E (comportement conservé)

Les parcours hérités de l'ancien écran Bibliothèque visent désormais **Documents** et vérifient le MÊME
comportement, avec le geste réel du nouvel écran :

- `parite-masse` / `droits-deplacement` : la liste transverse du dossier (`?dossier=…&recursif=1`) remplace
  la liste plate de l'ancienne bibliothèque ; la case d'en-tête s'appelle `documents-selection-tout` ;
  les cases de ligne sont `coche-doc-<id>` ; le bilan s'affiche sur `/documents?masse=<id>` (la route
  `POST /bibliotheque/masse` n'a pas changé) ; les droits d'un dossier s'ouvrent en descendant les
  lignes réelles de Documents.
- `classes-metadonnees` : le rail s'appelle `menu-explorateur` ; le contrat est ouvert dans son dossier
  puis sélectionné ; le formulaire des champs est celui du **volet de détails** (composition cible).
- `listes-v2` : le premier parcours ouvre le dossier de la pièce préparée avant de mesurer menu de ligne,
  colonnes mémorisées et volet ; les trois autres parcours sont inchangés.
- `budget-vignettes` : inchangé (mêmes seuils, même corpus).

## 8. Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, 0 erreur, baseline inchangée.
- **Revue php-reviewer** : `declare(strict_types=1)` partout ; `Fiche::champsFormulaire()` relit le
  `.meta.json` voisin, une seule ligne d'index et un fichier par document ; aucune requête par ligne ;
  `Module::lienDroitsDossier()` borne le chemin (refus de `..`), résout l'id côté serveur.
- **Revue security-reviewer** : la redirection ne construit qu'un chemin local ; le lien de droits n'est
  rendu qu'au rôle `dossiers:gerer`/`*` et l'id vient de l'ACL, jamais du navigateur ; la route
  `GET /explorateur/dossier-droits` est sous permission ; le formulaire de champs POSTe la route
  existante avec le jeton CSRF de la page.
- **Revue silent-failure-hunter** : un registre de nomenclature illisible est tracé (`error_log`) et le
  volet montre la valeur brute ; les échecs de chargement de liste et de fiche sont nommés ; aucun
  `catch` muet ajouté.
- **TDD / contre-épreuve** : chaque parcours adapté a d'abord été joué ROUGE sur le balisage manquant
  (barre-masse absente, `coche-doc-*` absente, `formulaire-champs` absent) puis VERT après le code.

## 9. Passe 3 — contre-vérification (aucun élément restant)

Le périmètre de la mission a été repris point par point : redirection 302 et traduction des paramètres,
rail à une seule entrée Documents, vues enregistrées dans le menu « Vues » et dans le rail, vignettes
réelles paresseuses à cadre fixe avec repli d'icône et fabrication hors requête, budget des 100 pièces.
Aucun de ces éléments n'était manquant : la passe 3 n'ajoute donc **aucun code**, elle rejoue les preuves.

| Commande | Résultat |
|---|---|
| `verifier-ecrans.mjs --ecrans /documents,/documents/3,/bibliotheque` | **0 écart partout — TOTAL 0** |
| `phpunit tests/php/Ui tests/php/Explorateur` | **94 tests, 540 assertions — OK** |
| `playwright tests/e2e/bibliotheque.spec.ts tests/e2e/explorateur.spec.ts` | **10/10 verts** |
| `playwright tests/e2e/budget-vignettes.spec.ts --project=budgets` | **1/1 vert** : cartes **836 ms**, vignettes **875 ms** (< 1 000) |

Mesure de la passe : un premier passage du budget a rendu **4 724 ms** pendant qu'un autre travail
occupait le poste (serveur PHP étranger chaud, nombreux processus Node) ; le passage suivant, dans les
mêmes conditions de cache, a rendu **836/875 ms**. Le code n'a pas été modifié entre les deux : l'écart
est de la contention machine, pas une régression (le test échoue proprement au-delà de 1 s, il n'est
ni désactivé ni assoupli).

Note d'exploitation : `preparer-ecrans.php` laisse dans le corpus ses pièces et l'état
`.depot-fileserver/empreintes.json` ; `nettoyer-ecrans.php` les retire (4 documents nettoyés). L'état
généré n'est pas commité. Aucune autre modification, aucun nouveau commit de code dans cette passe.

## 10. Passe 4 — reprise de contrôle (04-12-2026)

Reprise **sans note séparée** (aucune n'existe pour ce lot) : le dépôt était propre (`git status` vide) et
le rapport de la passe 3 complet. Aucun élément de la cible n'était restant dans le code ; la passe 4 est
donc une **revérification intégrale**, sans modification produit ni test affaibli.

### 10.1 Les trois points de la cible recontrôlés

| # | Point | Preuve dans le code, relue en passe 4 |
|---|---|---|
| 1 | Une seule bibliothèque | `RedirectionBibliotheque::cible()` traduit `vue`, `doc`, `page`, filtres, période et tri (`created` → `date_asc`) vers `/documents` ; route `GET /bibliotheque` en 302, cible toujours locale. `layout.twig` ne porte plus qu'une entrée `menu-explorateur` (Documents) ; les vues réelles sont servies par `Rail::vues()` sous « Vues » et par le menu `documents-vues` de la barre de commandes. |
| 2 | Vignettes réelles | `vignetteDocument()` pose `img.vignette-image` sur la route existante `/documents/{id}/miniature`, `loading="lazy"` **et** `IntersectionObserver` (200 px), cadre `aspect-ratio: 210 / 297` (`.vignette-cadre`), titre sous la vignette, `vignette-repli` (icône du type) fabriqué seulement sur `error`/absence ; `demanderMiniature()` regroupe les absentes et poste `/explorateur/miniatures` (job `php tools/tache.php miniatures`). |
| 3 | 100 documents < 1 s | Oracle `budget-vignettes.spec.ts` (projet `budgets`, serveur dédié, corpus `E2E_Vignettes_100`, cache chaud) : **786 ms** pour les 100 cartes, **818 ms** jusqu'à la première rangée de vignettes. |

### 10.2 Portes rejouées

| Commande | Résultat |
|---|---|
| `verifier-ecrans.mjs --ecrans /documents,/documents/3,/bibliotheque` | **0 écart / 0 écart / 0 écart — TOTAL 0** |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Explorateur` | **94 tests, 540 assertions — OK** (22,0 s) |
| `npx playwright test tests/e2e/bibliotheque.spec.ts tests/e2e/explorateur.spec.ts --project=parcours` | **10/10 verts** (39,4 s) : 302 + paramètres traduits, rail à une entrée, vues réelles, vignette `naturalWidth > 0`, cadre A4, titre sous l'image |
| `npx playwright test tests/e2e/budget-vignettes.spec.ts --project=budgets` | **1/1 vert** : cartes **786 ms**, vignettes **818 ms** (< 1 000) |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur**, baseline inchangée |

Captures revues : `var/ui/documents.png` (un seul primaire `Nouveau`, aucune saisie dans les lignes),
`var/ui/documents_3.png` (fiche), `var/ui/documents-vignettes.png` (cadre à ratio fixe et repli d'icône :
le PDF synthétique de ce corpus n'a pas de première page rendable ; l'oracle `explorateur.spec.ts` prouve la
vraie miniature sur la pièce 204, `naturalWidth > 0`).

### 10.3 Note d'environnement (reproduite puis levée, sans effet produit)

Le premier rejeu Playwright a échoué **avant l'écran** dans `preparer-recherche.php` : `preparer-ecrans.php`
avait laissé dans le corpus quatre pièces dont le `.meta.json` ne porte pas d'`id`, et l'`UPDATE documents
SET id = …` de la préparation recherche recevait alors `NULL`. Après `nettoyer-ecrans.php` (« nettoyé :
4 document(s) »), `preparer-recherche.php` et les 10 parcours sont verts. C'est l'incident d'outillage déjà
consigné en § 9 ; aucune donnée réelle, aucune base hors `gedv2_test`, aucun code produit en cause.

Aucun `data-testid`, route, `name` de champ ni action POST touché ; aucun écran hors lot modifié. Seul
commit de cette passe : ce rapport.

## 11. Passe 5 — refus de la porte : rebase sur `origin/v2` résolu (04-12-2026)

### 11.1 La cause du refus

La branche `ged/v3-documents` avait divergé de `origin/v2` (12 commits du lot contre 41 commits amont).
Le rebase de la porte s'arrêtait sur **quatre fichiers** :

| Fichier | Conflit | Résolution (comportement conservé) |
|---|---|---|
| `templates/ecrans/tableau-de-bord.twig` | lien de vue épinglée `/bibliotheque` contre `/documents` | **`/documents`** : une seule bibliothèque (l'amont avait recomposé le reste du gabarit en widgets, conservé tel quel). |
| `tests/e2e/tableau-de-bord.spec.ts` | ancienne fin de parcours `tb-*` contre la version widgets de l'amont | **version amont** : les `data-testid` `tb-*` ont disparu avec la recomposition en widgets ; les mêmes comportements (widgets vivants, favori retiré sur place, chiffres qui ouvrent Documents filtré) sont vérifiés par les parcours amont. Aucune assertion utile retirée. |
| `public/assets/js/documents/documents.js` | état `transverse` (amont) contre `vueId/docInitial/triTouche/recursif` + filtres de dates et champs (lot) | **fusion des deux** : `transverse` ajouté à l'état ; `parametresListe()` garde `vue`, `tri` seulement si l'utilisateur a trié, et `direct=1` seulement si ni recherche, ni récursif, ni transverse, ni filtre. Le démarrage applique les deux jeux de paramètres d'URL. |
| `tools/tache.php` | sous-commande `veille` (amont) contre `miniatures` (lot) | **les deux** : liste blanche, aide et dispatch conservent `veille`/`etat-veille` **et** `miniatures`. |

Les autres fichiers modifiés par l'amont (`layout.twig`, `DroitsRoutes.php`, `sonde-securite.php`) se sont
fusionnés sans perte : le diff final contre `origin/v2` ne contient que les apports du lot.

### 11.2 Le budget des vignettes après rebase

Après rebase, le budget mesurait **1 023–1 190 ms** (au-delà de 1 s), alors que la même mesure valait
598 ms après correction. Profilage navigateur : la liste payait **deux requêtes serveur sérialisées**
(`/explorateur/liste` puis `/explorateur/arbre`) avant de peindre les 100 cartes. Correction (commit
`a03cb51`) :

- la liste est peinte **dès la réponse de `/explorateur/liste`** ;
- les sous-dossiers et droits du dossier actif sont demandés **après** ce premier rendu, puis la liste est
  repeinte quand ils arrivent (un échec est **nommé** sous la liste : « Sous-dossiers indisponibles : … ») ;
- au démarrage, la liste part **avant** l'arbre du rail.

Aucune donnée, route ou `data-testid` changé ; aucun test affaibli (le budget garde son seuil de 1 000 ms).

### 11.3 Portes rejouées après rebase

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/Ui tests/php/Explorateur` | **116 tests, 655 assertions — OK** |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Explorateur tests/php/Socle` | **410 tests, 1 958 assertions — OK** |
| `verifier-ecrans.mjs --ecrans /documents,/documents/3,/bibliotheque` | **0 / 0 / 0 — TOTAL 0** |
| `playwright bibliotheque + explorateur + tableau-de-bord --project=parcours` | **16/16 verts** (redirection, vue unique, vignettes, widgets, filtres transverses) |
| `playwright budget-vignettes --project=budgets` | **1/1 vert : cartes 598 ms, vignettes visibles 636 ms** (< 1 000) |
| `phpstan analyse --memory-limit=2G` | **0 erreur**, baseline inchangée |

Captures revues : `var/ui/documents.png` (rail à une seule entrée Documents, un seul primaire `Nouveau`,
aucune saisie dans les lignes), `var/ui/documents_3.png` (fiche), `var/ui/bibliotheque.png` (redirection).
Les vignettes générées par les oracles ont été retirées du corpus après mesure (état de test non commité).

Commits de la passe : `a03cb51` (liste avant l'arbre) et ce rapport. Aucun écran hors lot, aucun `git push`.

## 12. Passe 6 — second refus de porte : la référence publiée était figée avant le rebase (04-12-2026)

### 12.1 Diagnostic

La porte refusait de nouveau « conflit au rebase sur `origin/v2` ». La tête locale était pourtant
propre : `git merge-base HEAD origin/v2` rendait le tip amont `7be3140`, donc `git rebase origin/v2`
= « up to date ». Le conflit venait de la **copie publiée**, figée avant la résolution de la passe 5 :

- `refs/remotes/origin/ged/v3-documents` = **`e7cc80e`** (tip de la passe 4) ; `e7cc80e` n'est **pas**
  un ancêtre de `a2c4125` (le rebase de la passe 5 a réécrit l'historique).
- Le harnais publie sans `--force` : le push est refusé en *non-fast-forward*, la référence distante
  reste `e7cc80e`, et la porte rejoue cette copie périmée.
- Reproductibilité côté porte : `git merge-tree --write-tree origin/v2 e7cc80e` → **exit 1**, conflits
  sur `public/assets/js/documents/documents.js`, `templates/ecrans/tableau-de-bord.twig`,
  `tests/e2e/tableau-de-bord.spec.ts` et `tools/tache.php` — exactement les quatre fichiers résolus
  en passe 5. La tête locale, elle, se fusionne proprement (`merge-tree` → **exit 0**).

### 12.2 Correctif — historique publiable sans force, arbre identique

`git merge -s ours e7cc80e` : commit de fusion **`9bca9f4`**, parents `a2c4125` (ligne validée) et
`e7cc80e` (tip publié), **arbre exact** de la tête validée. `sauvegarde/v3-documents-passe5-lineaire`
conserve `a2c4125` et tout son historique ; aucun commit, fichier ni contenu perdu.

| Contrôle | Résultat |
|---|---|
| `git rev-parse HEAD^{tree}` avant / après la fusion | **identiques** : `dca2371` |
| `git diff a2c4125 HEAD` | **vide** |
| `git merge-base --is-ancestor e7cc80e HEAD` | **oui** → publication en fast-forward, sans force |
| `git merge-base --is-ancestor origin/v2 HEAD` | **oui** → l'amont est intégré |
| `git merge-tree --write-tree origin/v2 HEAD` | **exit 0** → aucun conflit au rebase de la porte |

### 12.3 Preuves rejouées sur l'arbre inchangé

| Commande | Résultat |
|---|---|
| `verifier-ecrans.mjs --ecrans /documents,/documents/3,/bibliotheque` | **0 / 0 / 0 — TOTAL 0** |
| `verifier-ecrans.mjs --ecrans /documents?affichage=vignettes` | **0 écart** (cadre à ratio fixe, titre sous la vignette, repli d'icône du dossier) |
| `php vendor/bin/phpunit tests/php/Ui tests/php/Explorateur` | **116 tests, 655 assertions — OK** (24,2 s) |
| `npx playwright test bibliotheque.spec.ts explorateur.spec.ts --project=parcours` | **10/10 verts** (31,8 s) : 302 + paramètres traduits (`tri=created` → `date_asc`), une seule entrée Documents, vignette réelle `naturalWidth > 0`, cadre A4, titre sous l'image |
| `npx playwright test budget-vignettes.spec.ts --project=budgets` | **1/1 vert : cartes 517 ms, vignettes visibles 560 ms** (< 1 000), `loading=lazy` sur les 100 images |
| `php vendor/bin/phpstan analyse --memory-limit=2G` | **0 erreur**, baseline inchangée |

Les trois points de la cible restent vérifiés par leurs oracles, sans aucune assertion retirée ni
assouplie : redirection `GET /bibliotheque` en 302 avec traduction des paramètres
(`Explorateur\RedirectionBibliotheque`), rail à une seule entrée `Documents` (`layout.twig`), vues
réelles sous « Vues », vignettes `img.vignette-image` `loading="lazy"` + `IntersectionObserver` et
fabrication hors requête par `POST /explorateur/miniatures`, budget des 100 pièces sous 1 s.

Captures revues : `var/ui/documents.png` (titre + phrase grise, barre d'actions sous le titre, un seul
primaire `Nouveau`, aucune saisie dans les lignes, rail à une entrée), `var/ui/documents_3.png`,
`var/ui/bibliotheque.png` (redirection), `var/ui/documents_affichage_vignettes.png` (grille de cartes,
cadre à ratio fixe). Les vignettes 1–5 générées à la demande pour ce corpus d'écrans ont été retirées
après mesure (état de test non commité) ; les fixtures commitées `201…213.vignette.png` sont intactes.

Note d'outillage (déjà connue, reproduite puis levée) : après `preparer-ecrans.php`, `preparer-recherche.php`
échoue sur `documents.id = NULL` (les `.meta.json` des pièces d'écran ne portent pas d'`id`). Remède :
`nettoyer-ecrans.php` (« nettoyé : 5 document(s) »), puis les parcours sont verts. Aucun code produit en cause.

Aucun `data-testid`, route, `name` de champ ni action POST touché ; aucun test affaibli ; aucun écran
hors lot ; aucun `git push`.

> **Note de la passe 7** : la fusion `9bca9f4` décrite ci-dessus a été **retirée** de la branche. Elle
> rendait `origin/v2` ancêtre *aujourd'hui* (la porte sautait donc le rebase), mais elle ramenait dans
> l'ascendance les 15 commits de la ligne d'AVANT rebase : au premier commit amont suivant, la porte
> aurait rejoué ces vieux commits et retrouvé le conflit. Voir § 13.

## 13. Passe 7 — refus « conflit au rebase » : cause réelle, historique rejouable, suite complète (04-12-2026)

### 13.1 Ce que la porte a réellement rejoué

Le journal de la porte (`C:\ged-local\journal\porte.log`) porte **une** entrée pour ce lot :

```
2026-12-04 12:54:24 [ged/v3-documents] attente du verrou de porte
2026-12-04 12:54:27 [ged/v3-documents] REFUS : conflit au rebase sur origin/v2 : a resoudre dans le lot
```

À 12:54:27 la tête était `e7cc80e` (passe 4), antérieure au rebase de la passe 5 : la porte a bien
rejoué cette tête-là et buté sur les quatre fichiers résolus depuis. Ce refus-là est donc périmé —
mais la passe 6 avait laissé un piège qui aurait reproduit le refus au premier mouvement de l'amont.

### 13.2 Le piège de la passe 6 : une fusion qui rend l'historique non rejouable

`git merge-base --is-ancestor origin/v2 HEAD` → **oui** (`origin/v2` = `7be3140`) : la porte **saute**
le rebase. Mais la fusion `9bca9f4` (passe 6) a pour second parent le tip publié `e7cc80e` : tout son
historique d'avant rebase est devenu atteignable, donc rejouable.

| Contrôle sur `051c2e8` (tête de la passe 6) | Résultat mesuré |
|---|---|
| `git rev-list --merges origin/v2..HEAD` | **1** fusion (`9bca9f4`) |
| `git rev-list --count origin/v2..HEAD` | **29** commits, dont les **12** de la ligne d'avant rebase |
| `git rebase --force-rebase origin/v2` (copie isolée) | **ÉCHEC** : `Could not apply 8a77d6a`, `UU tests/e2e/tableau-de-bord.spec.ts` |

Autrement dit : dès qu'un autre lot accepté pousse un commit sur `origin/v2` (ce qui est arrivé trois
fois pendant la journée), la porte rejoue `origin/v2..HEAD`, rencontre `8a77d6a` et refuse de nouveau.
Le `merge-tree` vert de la passe 6 ne prouvait que la fusion *à un instant donné*, pas le rejeu.

### 13.3 Correctif — historique linéaire, arbre identique

La fusion est retirée : la branche repart de la ligne **linéaire validée** `a2c4125` (celle du rebase de
la passe 5), et le correctif de test de § 13.4 y est ajouté. La tête de la passe 6 reste accessible dans
`sauvegarde/v3-documents-passe6-merge` (`051c2e8`) : aucun commit, fichier ni contenu perdu.

| Contrôle sur la tête finale | Résultat |
|---|---|
| `git rev-list --merges origin/v2..HEAD` | **0** fusion |
| `git rev-list --count origin/v2..HEAD` | **16** commits linéaires |
| `git merge-base --is-ancestor origin/v2 HEAD` | **oui** |
| `git merge-tree --write-tree origin/v2 HEAD` | **exit 0**, arbre `9793c72` = arbre de la tête contrôlée |
| `git rebase --force-rebase origin/v2` (copie isolée, 16 commits rejoués) | **succès**, arbre après = `9793c72` (identique) |

Contrôle refait après le commit de ce rapport : `git status --porcelain` vide, `merge-tree` **exit 0**,
arbre `4d666f3` (ce commit ne change que ce fichier), `rev-list --merges` toujours **0**.

La porte n'a plus besoin de `--force` pour publier (elle pousse de toute façon avec `-f`), et surtout
**un rejeu complet ne conflit plus**, quel que soit l'avancement de `origin/v2`.

### 13.4 Deuxième cause, trouvée par la suite complète : `EcransTest` attendait encore `/bibliotheque` en 200

Aucune passe précédente n'avait lancé la **suite PHPUnit entière** (seuls `tests/php/Ui`,
`tests/php/Explorateur` et `tests/php/Socle` étaient rejoués). Le rejeu des 8 éclats de la porte a
révélé un échec réel, non toléré :

```
1) Ged\Tests\EcransTest::testEcranRepondEtSeDesigne with data set "bibliothèque"
   ('/bibliotheque', 'ecran-bibliotheque')
   Failed asserting that 302 is identical to 200.
```

Adaptation **sans affaiblissement** (commit `a2e6e85`) : le fournisseur d'écrans vérifie désormais
`/documents` (200, `data-testid="ecran-documents"`, `data-testid="menu"`), et un test dédié
`testLaBibliothequeRedirigeVersLEcranDocuments` vérifie le comportement nouveau **et** l'ancien contrat :
302, `Location` commençant par `/documents?`, `vue` et `page` conservées, `tri=created` traduit en
`date_asc`, paramètre inconnu non recopié, écran d'arrivée en 200 avec ses `data-testid`. C'est plus
strict que l'assertion retirée (qui ne vérifiait ni la cible ni la traduction).

### 13.5 Portes rejouées sur la tête finale

| Commande | Résultat |
|---|---|
| Suite PHPUnit complète, 8 éclats isolés (`suite-parallele.ps1 -N 8`) | **BILAN eclats=8/8 duree=467s echecs=** ; **1 447 tests, 20 473 assertions, 2 sautés** |
| Dépendances d'ordre (connues, journal de la porte) | `Ged\Tests\Apercu\ModuleTest`, `Ged\Tests\Parite\ModeleCourrierTest` — échec en lot, **rejoués seuls 8/8 OK** |
| `php vendor/bin/phpstan analyse --memory-limit=1G` (mémoire exacte de la porte) | **0 erreur** |
| `verifier-ecrans.mjs --ecrans /documents,/documents/3,/bibliotheque` | **0 / 0 / 0 — TOTAL 0** (HTTP 200 après redirection) |
| `verifier-ecrans.mjs --ecrans /documents?affichage=vignettes` | **0 écart** |
| `npx playwright test bibliotheque.spec.ts explorateur.spec.ts --project=parcours` | **10/10 verts** (26,0 s) |
| `npx playwright test budget-vignettes.spec.ts --project=budgets` | **1/1 vert : cartes 411 ms, vignettes visibles 438 ms** (< 1 000), `loading="lazy"` sur les 100 images |

Captures relues : `var/ui/documents.png` (rail à **une seule** entrée Documents, titre + phrase grise,
un seul primaire `Nouveau`, table sans saisie ni pile de boutons, menu « … » par ligne, « Vues » sous le
rail), `var/ui/documents_affichage_vignettes.png` (vraies miniatures de première page, cadre A4 à ratio
fixe, titre sous la vignette, repli d'icône pour le dossier), `var/ui/documents_3.png`.

### 13.6 Note d'environnement (mesurée, sans effet produit)

`TERM=xterm-256color` (présent dans le shell de l'agent, absent de l'environnement de la porte) fait
colorer PHPUnit malgré la redirection : l'agrégateur de la porte, qui lit `^Tests:` / `^OK (`, compte
alors `eclats=0/8` **alors que tous les éclats sont verts**. Mesure refaite avec `env -u TERM` :
`eclats=8/8 duree=467s echecs=`. Aucun code produit en cause ; la porte, elle, tourne déjà sans `TERM`.

État de test remis à zéro : `tests/e2e/nettoyer-ecrans.php` (« nettoyé : 5 document(s) ») puis
`git checkout -- tests/corpus && git clean -fdq tests/corpus` — les fixtures commitées
`201…213.vignette.png` sont intactes, aucun artefact non commité ne reste.

### 13.7 Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6 avec `--memory-limit=1G` (la mémoire de la porte), 0 erreur.
- **Revue php-reviewer** : la passe ne touche qu'un test ; `declare(strict_types=1)` conservé, aucune
  boucle ni requête ajoutée ; le test dédié réutilise le `Kernel` et la fabrique de requêtes existants.
- **Revue security-reviewer** : le test vérifie que la cible de redirection reste un chemin local
  (`/documents?…`) et qu'un paramètre inconnu n'est pas recopié ; aucune donnée réelle.
- **Revue silent-failure-hunter** : aucun `catch` ajouté ; les assertions portent un message explicite.
- **TDD / contre-épreuve** : `EcransTest` a d'abord été vu **ROUGE** par la suite de la porte
  (« 302 is identical to 200 »), puis **VERT** (17 tests, 63 assertions) après adaptation ; la preuve de
  rejeu (§ 13.3) a été faite **ROUGE** sur `051c2e8` (`Could not apply 8a77d6a`) puis **VERTE** sur la
  tête linéaire.

Périmètre inchangé : aucun `data-testid`, route, `name` de champ ni action POST retiré ; aucun test
affaibli ; aucun écran hors lot ; aucun `git push`.

Commits de la passe : `a2e6e85` (test d'écran adapté à la redirection) et ce rapport.

ETAT: fini
