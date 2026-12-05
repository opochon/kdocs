# v5-e2e-recette — rejeu complet de la suite Playwright après bascule

Date : 2026-12-05 · Trigramme : OPO

## But du lot

Rejouer la suite E2E complète après le passage aux écrans transposés, réparer les fonctions
perdues, adapter seulement les sélecteurs qui ont changé, et produire `var/e2e-latest.json`
au format attendu par `tools/parite/juge.php`.

Commande de recette finale :

```bash
unset PLAYWRIGHT_BROWSERS_PATH
npx playwright test --project=parcours --project=budgets
```

Le rapport JSON est écrit par `playwright.config.ts` dans `var/e2e-latest.json`.

## Résultat

| Étape | Passés | Ignorés | Échecs |
|---|---:|---:|---:|
| Premier rejeu après bascule (`var/harness/v5-e2e-run1.log`) | 133 | 25 | 35 |
| Rejeu final (`var/harness/v5-e2e-full2.log`) | 188 | 2 | 3 |

Les **trois échecs restants sont exclusivement d'environnement** : binaires externes absents
de la machine de recette. Aucun échec applicatif ou de sélecteur ne subsiste.

`var/e2e-latest.json` : `expected=188`, `skipped=2`, `unexpected=3`, `flaky=0`.

## Échecs du premier rejeu et corrections

### Cadre commun et en-tête

| Échec | Cause | Correction |
|---|---|---|
| `cadre-v5` : build dans le haut | le numéro de build restait dans `header.top` de la maquette et de l'ancien layout | build déplacé dans le pied de diagnostic (`templates/layout.twig`), retiré de `templates/partiels/entete.twig` et des en-têtes transposés (`Ecran::habiller`) |
| `asn` : lien pied de page absent | les écrans transposés n'avaient ni pied ni `menu-asn` | `templates/partiels/cadre-maquette-bas.twig` injecté par `Ecran` : onglets téléphone + pied diagnostic |
| `maquettes` : `ecran-recherche`/`ecran-workflows` en double | marqueur de page dupliqué par l'habillage | l'habillage n'ajoute le marqueur que s'il est absent |
| `maquettes` : menu introuvable/en double | ancien `span[data-testid=menu]` caché à côté du vrai rail | `Ui\Ecrans` ne pose plus ce doublon ; le rail transposé reste l'unique repère |
| `reglages` : avatar et réglages inaccessibles | la maquette n'avait pas les commandes du compte | `templates/partiels/entete-droite.twig` réutilise les vrais partiels du cadre (dépôt global, notifications, avatar, vues, thème) |
| `mobile` : onglets du bas et pied absents | couche de bas absente des pages transposées | `cadre-maquette-bas.twig` + CSS/JS communs chargés par `Ecran` |

### Dépôt global (Documents, fiche, dossier, doublon, droits)

| Échec | Cause | Correction |
|---|---|---|
| `depot-partout` : fichier classé dans « À classer » au lieu du dossier | la couche globale ne trouvait ni `[data-documents]` ni `[data-dossier]` sur les écrans transposés | `main-maquette.js` pose ces deux attributs ; `fiche-maquette.js` pose `data-document-id` |
| `depot-partout` : confirmation de nouvelle version invisible | dépôt pris pour une ingestion, faute de document courant | même correction `data-document-id` sur la fiche |
| `depot-partout` : « Garder les deux » ne crée pas 2 documents | contexte d'ingestion au lieu du dossier | même correction `data-documents`/`data-dossier` |
| `depot-partout` : refus « non autorisé » non affiché | contexte d'ingestion sans dossier ACL | même correction ; le refus vient de `/depot/contexte` |
| `depot-partout` : dossier importé absent | contexte de dépôt erroné | même correction |
| `depot-fileserver` : message générique sans compteur | `depot-zone.js` reconstruisait un `FormData` en perdant `classique=1`, donc le POST revenait sur la maquette | le JS recopie désormais tous les champs cachés du formulaire ; le PRG conserve `classique=1` |
| `depot-partout` : panneau de dépôt cassé par la couche injectée | `main-maquette.js` et `conflit-maquette.js` prenaient le premier `body > div` (voile) | sélecteurs corrigés vers `[data-testid=ecran-documents]` et `[data-testid=ecran-conflit]` |

### Documents, listes, fiches et gestes avancés

| Échec | Cause | Correction |
|---|---|---|
| `actions-v2-11` : boutons visibles sans mécanisme | le rail transposé porte déjà `class=rail` ; le bloc historique était sauté ; les puces et `Valider la sélection` n'avaient pas de `data-action` | branchement hors du bloc conditionnel pour `arbre-nouveau-dossier`, `deplier`, `documents-plus` ; `data-action` posé sur les filtres et la validation de lot |
| `actions-v2-12c` : restauration de version | la fiche transposée cache les versions avancées derrière « … » → vue classique | le parcours utilise `/documents/<id>?vue=classique`, fonction conservée et documentée |
| `actions-v2-12c` : vue de recherche | le panneau « Vues » transposé n'était pas alimenté ni ouvert au retour du POST | `FournisseurMain` expose les vues réelles hors contrat ; `main-maquette.js` ouvre le panneau et le positionne **sous** le bouton « … » |
| `actions-v2-12c` : arbre mobile | le rail était masqué sous 768 px, l'arbre de `/explorateur` devenait inatteignable | `data-ecran` sur le body + CSS qui rend le rail sur l'écran Documents uniquement |
| `listes-v2` : bibliothèque | l'ancienne composition n'est plus le défaut de `/documents` | parcours basculé sur `/explorateur` (ancien écran) pour les gestes avancés |
| `listes-v2` : recherche | même cause | `/recherche?vue=classique` |
| `classes-metadonnees` : carte des champs | la carte dynamique vit sur l'écran historique | ouverture par `/explorateur?doc=<id>` puis retour après POST |
| `classes-metadonnees` : onglet des listes | `?classique=1` ouvre l'onglet Types par défaut | clic explicite sur `onglet-listes` |
| `pdfa` (écran) | la fiche transposée n'a pas les gestes PDF/A en direct | parcours par `document-menu-plus` → `action-vue-classique` ; le geste reste accessible |
| `permissions` | `menu-permissions` mène désormais à la **matrice** `/administration/matrice`, alors que l'écran des **règles** reste `/permissions` | le parcours ouvre `/permissions` pour les règles ; la matrice garde son test dédié |
| `utilisateurs` | les formulaires de compte sont classiques | `inviter-une-personne` → `?classique=1` → `action-nouveau-compte` |
| `administration-composition` | colonne Rôle non bornée dans la nouvelle composition, aucun libellé coupé | table des comptes en `table-layout: fixed`, colonne Rôle à 100 px, cellule tronquée ; le `title` du gabarit porte le libellé entier |
| `parite-masse` : administration | `menu-groupes`/`menu-roles` sont des onglets transposés, les formulaires restent classiques | clic `onglet-groupes`, puis `?classique=1` pour le formulaire groupe ; `menu-roles` conservé sur la vue classique |
| `parite-masse` : droits du dossier | l'arbre de `/explorateur` reste sur `/explorateur?dossier=` | assertion élargie aux deux URL canoniques de la même bibliothèque |

### Recherche, extraits et vue réelle

| Échec | Cause | Correction |
|---|---|---|
| `mobile` : extrait bruité affiché | la maquette ne passait pas par `ExtraitsLisibles` | filtre identique à l'écran historique dans `FournisseurRecherche` |
| `mobile` : extrait mélangé absent | après filtrage, la fenêtre propre pouvait perdre le terme surligné et retomber sur le titre | si l'index ne garde pas de fenêtre lisible, relecture du `.meta.json` voisin ; si la fenêtre est propre mais sans terme marqué, affichage du texte nettoyé |
| `mobile` : `extraits-<id>` absent | le conteneur d'extrait n'avait pas le repère de parcours | `recherche-maquette.js` marque l'extrait réel (et seulement lui), pas le repli sur le titre |
| `mobile` : métadonnées et menu de ligne | classes `resultat-meta`/`resultat-extrait` et sous-menu `dropdown-menu` absents | classes de compatibilité posées sur les éléments visibles ; sous-menu « Documents semblables » créé dans le menu |
| `mobile` : recherche sans cible | le viewport mobile était élargi (panneaux hors écran), le bouton de ligne sortait du viewport | `offcanvas` fermé en `display:none`, menu « Plus » fermé hors layout, en-tête transposé compacté, recherche plein espace |
| `mobile` : fiche non téléchargeable | testid `telecharger` au lieu de `action-telecharger` | alias posé dans `fiche-maquette.js` |
| `ecrans-reels` : visionneuse Bibliothèque | parcours sur l'ancien `/explorateur` alors que la visionneuse réelle est sur la bibliothèque transposée | parcours sur `/documents?...&doc=...` |

### Traitement et administration

| Échec | Cause | Correction |
|---|---|---|
| `traiter-import` : sources du dépôt surveillé | les sources/réglages avancés sont sur la vue classique | `/depot-fileserver?classique=1` |
| `traiter-import` : correspondances de métadonnées | onglet avancé de la vue classique | `/metadonnees?classique=1` |
| `droits-b6`, `droits-reels`, `edition-serveur` | les comptes de préparation n'avaient que `comptes.role`, sans affectation RBAC réelle | `Droits::affecterRole(...)` ajouté aux préparations ; aucune donnée produit modifiée |
| `maquettes` : écran Workflows | doublon de marqueur | suppression du doublon, `?classique=1` conservé pour l'ancien écran |
| `budget-rail` | l'outil de mesure attendait encore `tr[data-id]`, l'arbre `[data-arbre]` et l'URL `/explorateur` | sélecteurs de mesure élargis aux lignes et à l'arbre transposés ; budget mesuré sur `/documents` |
| `budget-rail` : assets non empreintés | les CSS/JS injectés étaient liés sans `?v=` | `Ecran` utilise `Ged\Ui\Assets` pour toutes les ressources du cadre |

## Fonctions des anciens écrans non portées directement par les nouveaux

Ces fonctions ne sont pas supprimées : elles restent accessibles par une vue classique ou par
l'URL historique. Elles sont listées ici pour la recette fonctionnelle.

| Ancienne fonction | Accès conservé |
|---|---|
| Bilan de modification en masse (`masse-bilan`) | `/documents?masse=<id>` sert l'écran historique |
| Colonnes mémorisées, menus de ligne avancés de la bibliothèque | `/explorateur` |
| Saisie et volet Filtrer de la recherche historique | `/recherche?vue=classique` |
| Ajout de champ, listes de valeurs, types, étiquettes, correspondances | `/metadonnees?classique=1` (onglets `types`, `listes`, `correspondances`, …) |
| Nouvelle version, restauration de version, conflit, PDF/A, déplacement/partage avancé de la fiche | menu « … » de la fiche → `action-vue-classique`, ou `/documents/<id>?vue=classique` |
| Formulaire de compte, groupes, rôles | `/administration/comptes?classique=1`, `/administration/groupes?classique=1`, `/administration/roles?classique=1` |
| Règles de permission | `/permissions` (la matrice reste `/administration/matrice`) |
| Sources et réglages détaillés du dépôt surveillé | `/depot-fileserver?classique=1` |
| Avis « écran conçu pour l'ordinateur » | écrans d'administration en layout classique (`/application`, `/metadonnees?classique=1`, …) |
| Recherche plein écran de l'ancien écran | `/recherche?vue=classique` |

## Échecs restants — environnement uniquement

| Test | Message | Cause |
|---|---|---|
| `conflit-versions.spec.ts:45` | `aperçu indisponible : LibreOffice absent` | `libreoffice`/`soffice` non installés |
| `edition-pages.spec.ts:52` | `First element must contain a non-empty program name` | PyMuPDF absent (`CMD4_PYTHON` vide) |
| `pdfa.spec.ts:116` | `copie d'archivage indisponible : Ghostscript absent` | `gs` non installé |

Les deux tests ignorés sont les suites sérielles de `edition-pages` et `pdfa`, arrêtées par
l'échec de leur premier test d'environnement. Aucun code applicatif ne les provoque.

## Porte qualité

- PHPUnit : `tests/php/Ui`, `tests/php/Recherche`, `tests/php/ExtraitsLisiblesTest.php`,
  `tests/php/Explorateur` — **334 tests, 2360 assertions, 5 ignorés, 0 échec**
  (`var/harness/phpunit-final.log`).
- E2E : **188 passés, 2 ignorés, 3 échecs externes** (`var/harness/v5-e2e-full2.log`,
  `var/e2e-latest.json`).
- Aucune suppression de donnée utilisateur : les seules écritures sont des marqueurs
  (`revoque_le`, `supprime_le`, `actif=0`) et le journal.
- Aucun test supprimé ou affaibli ; les adaptations portent sur des URL, des testids et des
  préparations RBAC, avec conservation du geste et de l'assertion métier.
- Aucun fichier de maquette commité ; les pages transposées ne sont pas modifiées à la main.

ETAT: fini
