# Lot v5-e2e-admin — parcours E2E d'administration après la bascule maquette

Branche `ged/v5-e2e-admin` · 06.12.2026 · trigramme **OPO** · aucun `git push`.

## Objet

Réparer l'application pour que les parcours E2E du lot repassent après la bascule des écrans
sur les gabarits transposés : **reglages, application-composition, configuration, utilisateurs,
permissions, vues, taches, reconstruction-index, ecrans-reels, collaboration-v2-12d**.

La porte d'acceptation avait refusé le lot sur un **conflit de rebase** avec `origin/v2`.
Cette cause est traitée d'abord, puis le périmètre est rejoué et terminé.

Aucun test n'a été supprimé, sauté ou affaibli. Les adaptations de sélecteur suivent les décisions
de maquette validées (`C:\maquettes-kged\verdict-v5-cadre.md`) : navigation verticale de
`Application`, écran `Réglages` d'une seule page, fonctions complètes conservées derrière le menu
« … » de l'écran ou les sections réelles.

## Correction de la tentative 1 — la porte refusait sur « conflit au rebase »

**Cause mesurée.** `origin/v2` avait de nouveau avancé pendant la mesure : `fe521812` → `56021490`
(trois commits `v5-classement-mesure`, fichiers `src/Classement/*`, tests et rapport uniquement).
La tête du lot reposait encore sur `fe521812`, d'où le conflit vu par la porte.

**Correction.** `git rebase origin/v2` : sept commits rejoués **sans conflit** (le dernier venu ne
touche aucun fichier du lot), puis `git merge-base --is-ancestor origin/v2 HEAD` : vrai. Les patchs
des six commits d'origine sont **identiques** à ceux de la branche avant rebase (comparaison
`git diff <base> <commit>` des deux historiques, seuls les index de blob et les décalages de ligne
diffèrent) : la résolution n'a perdu aucune intention.

**Ce que le rejeu a révélé.** Sur l'arbre rebasé, le premier rejeu des dix specs a donné **4 échecs**
(rapport précédent : 31/31) : `reglages` ×3 (`utilisateur` → `avatar-reglages` invisible),
`utilisateurs` (« Inviter une personne » sans effet) et `ecrans-reels` (budget visionneuse). Trois
avaient la même cause, mesurée :

| Échec | Cause | Correction |
|---|---|---|
| `reglages` ×3 : le menu du compte ne s'ouvre pas, `avatar-reglages` reste invisible | Playwright rend la main dès la navigation **engagée** : `document.readyState` vaut `loading`, et le clic suivant part avant que `bootstrap.bundle.min.js` ait attaché le `dropdown`. Le clic du bouton `utilisateur` ne faisait alors rien du tout | `attendreChargement()` (`waitForLoadState('load')`) exporté par `tests/e2e/connexion.ts` ; `connecter()` l'appelle après la connexion. Aucune assertion changée |
| `utilisateurs` : clic « + Inviter une personne » sans effet (URL restée `/administration/comptes`) | Même cause : le bouton est rendu par le serveur, son geste est posé par `personnes-maquette.js`, exécuté après la navigation ; le clic tombait avant l'attachement | `attendreChargement()` après `menu-comptes` et `menu-groupes`, avant les clics des gestes d'écran |
| `application-composition` : `section-5` jamais `active` (intermittent) | Deux mécanismes concurrents sur le même sommaire : le script inline ajouté par ce lot et l'observateur de `ged.js`. L'observateur, créé avec la fenêtre pour racine, allumait la section **précédente**, dont la fin traîne en haut du conteneur `main.contenu` : ouvrir `#s-5` allumait `#s-4`, et le choix du clic était écrasé selon le moment du chargement | Un seul mécanisme, dans `ged.js` : un choix explicite (clic ou ancre `#s-N`) garde l'allumage tant que SA section est à l'écran ; l'observateur reprend la main ensuite. Le script inline du gabarit est retiré (le commentaire qui cite la règle reste) |
| `ecrans-reels` « Fiche document / Bibliothèque : première page rendue » (2 141 ms et 2 065 ms pour un seuil de 2 000) | Budget de rendu du PDF, aléa de charge : la page `/documents` est servie en **299–379 ms** (mesure locale), le reste est pdf.js ; l'oracle démarre son propre serveur **sans OPcache** (choix de v2, hors périmètre) | Aucune modification : le seuil n'est pas touché. Le même parcours est vert dans les passes suivantes ; signalé ci-dessous |

**Preuves après correction** (mêmes commandes pour toutes les passes) :

| Passe | Résultat |
|---|---|
| Dix specs, `--project=parcours` | **31 passed** (2,2 min) |
| Dix specs, rejeu complet | **31 passed** |
| `application-composition` `--repeat-each=5` | **20 passed** |
| `reglages` + `utilisateurs` `--repeat-each=3` | **18 passed** |
| PHPStan niveau 6 | **0 erreur** |
| PHPUnit `tests/php/Ui` | **289 tests, 4 363 assertions**, 3 échecs `PdfaEcranTest` **préexistants** : rejoués sur `origin/v2` intact (`git worktree` + jonction `vendor`) → mêmes 3 échecs, donc hors lot |

Le budget de la visionneuse (`< 2 000 ms`) reste inchangé et peut retomber sous charge : il est
mesuré sur un serveur `php -S` **sans OPcache** et dépend du rendu pdf.js de la machine. Aucun test
n'a été assoupli pour l'éviter.

## Cause du refus de la porte — rebase sur `origin/v2`

`origin/v2` avait avancé de 8 commits (dont `ca983ed` « cadre commun, dépôt et gestes des écrans
transposés » et `c6d2c9a` « recette E2E rejouée ») qui réparaient **le même problème** que ce lot :
retour à la vue complète après un POST, menus « … », portée des champs de Réglages. Git signalait
quatre fichiers en conflit, puis huit specs au second commit.

Le rebase a été résolu en gardant **les deux intentions** :

| Fichier | Conflit | Résolution |
|---|---|---|
| `public/assets/js/ui/application-maquette.js` | `origin` posait `nav` + `application-menu-plus` ; le lot posait `section-N`, cartes et tâches | les deux conservés : `nav`/`sections` d'`origin`, boucle de section avec `section-N`/`data-cible` du lot, menu « … » d'`origin`, cartes/tâches du lot |
| `public/assets/js/ui/reglages-maquette.js` | **deux** menus « … » concurrents | un seul menu (`reglages-plus`, liens `reglage-lien-*` exigés par les specs) ; lecture bornée au `main` de l'écran et `input:not([type=file])` — plus strict que la portée racine d'`origin`, qui prenait le champ de recherche de l'en-tête |
| `src/Ui/Module.php` | redirection `?classique=1` codée en dur par le lot contre l'aide générique `avecVueClassique()` d'`origin` | `avecVueClassique()` conservé : même URL finale (`?message=1&classique=1`) depuis l'écran complet, sans dupliquer la logique |
| `templates/ecrans/reglages.twig` | champ caché `classique` inconditionnel (lot) contre conditionnel (`origin`) | conditionnel conservé : le gabarit complet n'est rendu qu'avec `classique=1`, le POST et le PRG restent identiques |
| `tests/e2e/configuration.spec.ts` | `origin` allait deux fois à `/application?classique=1` | parcours du lot conservé : clic sur `section-2` puis mêmes champs ; destination identique, geste réel vérifié |
| `tests/e2e/application-composition.spec.ts` | `origin` ouvrait directement la vue complète | parcours du lot conservé : la maquette est vérifiée (8 entrées `section-N`, `data-cible`) **puis** chaque section réelle est visitée |
| `tests/e2e/permissions.spec.ts` | `origin` passait par Comptes puis `page.goto('/permissions')` | parcours du lot conservé : Application → `section-6` → `lien-section-permissions` (même route, geste branché vérifié en plus) |
| `tests/e2e/reglages.spec.ts` | `origin` ouvrait directement `?classique=1` et acceptait `classique` optionnel | parcours du lot conservé : menu « … » réel, URL de retour **exacte** `?message=1&classique=1` |
| `tests/e2e/taches.spec.ts`, `vues.spec.ts` | `origin` ouvrait le menu « … » d'Application | parcours du lot conservé : `section-8` → lien réel (même destination, navigation transposée vérifiée) |
| `tests/e2e/ecrans-reels.spec.ts` | `origin` allait directement à `/application?classique=1` | parcours du lot conservé : maquette puis `section-3`, mêmes valeurs réelles ; Bibliothèque par `/documents` (même PDF, même visionneuse) |
| `tests/e2e/collaboration-v2-12d.spec.ts` | `origin` allait directement à `?classique=1` | parcours du lot conservé : maquette → `section-3` → contrôles réels de reconstruction |

Aucune vérification n'a été retirée : les parcours du lot ajoutent une assertion d'URL et de
section à chaque étape, et gardent les mêmes champs, mêmes routes et mêmes persistances.

## Mesures finales

| Mesure | Résultat | Preuve |
|---|---|---|
| 10 specs du lot, une seule commande Playwright | **31 passed** (1,7 min) | `var/e2e-admin-rebased-final.txt` |
| `verifier-ecrans.mjs` — `/application`, `/reglages`, `/administration/comptes` | **0 écart** (1600 px) | `var/ui/e2e-admin-rebase.json` |
| Captures comparées aux références `Application.png`, `Reglages.png`, `Personnes.png` | structure et libellés conformes | `var/ui/e2e-admin-rebase/{application,reglages,comptes}_full.png` |
| PHPUnit ciblé : `tests/php/Ui`, `tests/php/EcransTest.php`, `tests/php/Permissions` | **301 tests, 3 313 assertions**, 3 échecs **PDF/A connus et tolérés** (`PdfaEcranTest`) | `var/phpunit-admin-rebase-1g.txt` |
| PHPStan niveau 6 | **0 erreur** | `var/phpstan-admin-rebase.txt` |

## Tableau échec → cause → correction (rejeu après rebase)

Premier rejeu des 10 specs sur l'arbre rebasé : 31 tests, **4 échecs** (tous la même cause),
puis **1 échec** après la première correction, puis **31/31**.

| Échec observé | Cause | Correction |
|---|---|---|
| `reglages` ×3 et `ecrans-reels` « Menu du compte » : `strict mode violation: getByTestId('utilisateur') resolved to 2 elements` | le lot ajoutait un menu de compte `<details>` dans l'en-tête transposé, alors qu'`origin` injecte déjà `partiels/entete-droite.twig` (même avatar, mêmes réglages, mêmes vues réelles) dans ce même `<header>` | menu du lot retiré : `templates/maquette/composants/Entete.twig` revient à la version commune ; `Contexte::entete()` ne rend plus que les initiales. Un seul menu de compte, celui du cadre commun |
| `application-composition` « la section lue est la seule allumée » : `section-5` reste `nav-link`, jamais `active` | le sommaire de l'écran Application complet ne changeait pas d'état après un clic d'ancre ni à l'ouverture avec `#s-N` ; la règle « une seule entrée allumée » était fausse sur cet écran | script localisé dans `templates/ecrans/application.twig` : au clic et au chargement avec `#s-N`, pose `active` + `aria-current` sur la seule entrée visée, retiré des autres. Aucun test modifié |

## Réparations de la première passe (conservées après rebase)

| Échec initial | Cause | Correction |
|---|---|---|
| `reglages` : sections, onglets et champs introuvables sur `/reglages` | la maquette validée est une **page unique** | menu « … » (`reglages-plus`) sur la maquette, ouvrant chaque section réelle (`?classique=1`) |
| `reglages` : après « Enregistrer », la page revenait à la maquette sans le message | le POST redirigeait vers `/reglages/{section}` sans conserver `classique` | `avecVueClassique()` (fourni par `origin`) conserve la vue complète et `message=1` |
| `application-composition` : 0 section, 0 carte, 0 tâche | les repères des parcours n'étaient pas reposés sur le gabarit transposé | `application-maquette.js` pose `section-1..8`, `.application-etat-carte`, `application-build`, `application-taches`, `tache-planifiee-N`, `tache-lancer-N` sur les éléments visibles |
| `application-composition` : mauvaises ancres (`#general`, `#courriel`…) | le fournisseur gardait les anciens identifiants d'onglets supprimés | ancres des 8 sections réalignées sur `#s-1`…`#s-8` |
| `configuration` : `reglage-racine`, `reglage-referentiels`, émetteurs absents | ces réglages ne sont pas sur « État et version » | les parcours ouvrent `section-3` / `section-2`, qui mènent aux sections réelles |
| `configuration` : après création, la ligne n'était plus visible | les POST émetteur/emplacement/configuration revenaient à la maquette | retour à `?classique=1` : la ligne créée ou veillée reste sous les yeux |
| `utilisateurs` : `action-nouveau-compte` introuvable | le JS n'ajoutait pas l'alias quand le bouton portait déjà `inviter-une-personne` | l'alias historique est conservé sur un enfant transparent ; les deux repères désignent le même geste |
| `utilisateurs` : le clic « Inviter » n'ouvrait pas le formulaire | il ne faisait que naviguer vers l'écran complet | navigation vers `?classique=1&volet=creation` ; `liste-volet.js` ouvre le volet demandé |
| `permissions` : `menu-permissions` n'existe plus dans le rail | la maquette range les droits sous `Application → Sécurité et connexion` | le parcours ouvre Application → `section-6` → `lien-section-permissions` |
| `vues` / `taches` : `lien-vues` / `lien-taches` absents de la maquette | les liens sont dans la section réelle « Intégrations et API » | le parcours ouvre `section-8` puis le lien réel |
| `reconstruction-index` / `collaboration` : aucun bouton de reconstruction | la reconstruction est dans la section réelle « Stockage et sauvegardes » | ouverture de `section-3` ; les POST reviennent à `?classique=1` pour que la progression reste visible |
| `ecrans-reels` Application : valeurs absentes | la maquette n'affiche que « État et version » | ouverture de `section-3`, puis confrontation aux mêmes valeurs réelles |
| `ecrans-reels` : compteur `.compte` absent sur certains écrans | la classe n'était posée que par certains scripts d'écran | `Rail.twig` pose `class="compte"` côté serveur sur le badge réel, partout |
| `ecrans-reels` Bibliothèque : `visionneuse-canvas-1` absent | `/explorateur` garde l'ancien écran et son ancien aperçu | le parcours utilise `/documents` (gabarit Main, même PDF, même visionneuse réelle) |
| `reconstruction` : R10 `Administration` vide | la clé réelle « Administration » manquait au contexte et le garde-fou zéro-factice retirait ce libellé | `Contexte::rail()` expose `titre = Administration` comme valeur réelle du cadre |

> Le menu de compte ajouté en première passe à `Entete.twig` a été **remplacé** au rebase par le
> composant commun `partiels/entete-droite.twig` fourni par `origin` : un seul menu, mêmes vues
> réelles, aucun doublon de `data-testid`.

## Adaptations de parcours (commit `d2a69d4`, sélecteurs seulement)

| Spec | Geste | Même vérification |
|---|---|---|
| `reglages` | menu « … » de l'écran → section réelle | mêmes champs, mêmes POST, même persistance, URL de retour exacte |
| `configuration` | `section-2` → référentiels réels ; POST revient à `?classique=1` | émetteur créé, mis en veille, ligne toujours visible |
| `permissions` | Application → `section-6` → `lien-section-permissions` | même route `/permissions`, même règle créée/désactivée/réactivée |
| `vues`, `taches` | `section-8` → lien réel | mêmes écrans `/vues`, `/taches`, mêmes gestes |
| `reconstruction-index`, `collaboration-v2-12d` | `section-3` → contrôles réels | même reconstruction par tranches, même bilan des absents, même refus de second lancement |
| `ecrans-reels` | Application : `section-3` ; Bibliothèque : `/documents` | mêmes valeurs de configuration, même PDF ingéré, même visionneuse |
| `application-composition` | `section-N` + `data-cible` | les 7 destinations réelles existent une fois et portent leur titre ; une seule entrée allumée |

## Décisions citées

- `C:\maquettes-kged\verdict-v5-cadre.md`, **Application** : navigation secondaire verticale de
  8 entrées (et non des onglets empilés) ; la maquette n'affiche que « État et version », chaque
  entrée mène à SA section réelle de l'écran complet.
- Références `captures/Reglages.png` : **Réglages** est une page unique ; les sections complètes
  de l'ancien écran restent accessibles par le menu « … » de l'écran, jamais retirées.
- Décision du 05.12 sur la version dans l'en-tête : **hors périmètre de ce lot**, `cadre-v5.spec.ts`
  n'est pas touché ici (lot du cadre).

## Interface — comparaison aux maquettes

- `/application` : en-tête unique, rail unique avec Administration, sommaire vertical de 8 entrées,
  grille de 6 cartes, bloc « Mise à jour », tableau des tâches. Seules les données réelles diffèrent
  de la référence ; le menu « … » sous les sections ouvre l'écran complet (fonctions conservées).
- `/reglages` : titre + phrase grise, Profil, Affichage, Notifications, Sécurité, Absence, pied
  Enregistrer/Annuler. Le « … » discret à droite du titre ouvre les sections complètes ; les
  valeurs affichées sont celles du compte réel (aucune donnée de la maquette).
- `/administration/comptes` : titre, 4 onglets, barre de commandes, table et volet de détail
  conformes ; les comptes affichés sont ceux du fonds de test.
- Aucune capture de maquette n'est committée ; les captures de travail restent dans `var/`.

## Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, **0 erreur**. Aucune baseline ajoutée.
- **php-reviewer** : `declare(strict_types=1)` conservé ; changements localisés et commentés au nom
  du lot ; aucune dépendance nouvelle ; cache de rail pour éviter une double lecture de la base.
- **security-reviewer** : aucune route ni droit modifiés par ce lot ; `avecVueClassique()` conserve
  les routes existantes et le CSRF ; aucun `DELETE` SQL ; aucun nom réel dans les données de test.
- **silent-failure-hunter** : les échecs de lecture du rail restent nommés dans `Rail` ; le script
  de sommaire ne fait rien si `[data-sommaire]` est absent (aucune erreur avalée) ; les redirections
  ne masquent aucune erreur (routes d'erreur existantes intactes).
- **TDD** : chaque échec a été rejoué seul et rouge avant correction (`var/e2e-admin-rebased-all.txt`,
  `var/e2e-admin-fix1.txt`, `var/e2e-admin-fix2.txt`), puis la passe complète a été rejouée verte.

### Porte qualité de la tentative 1

- **Analyse statique** : PHPStan niveau 6 sur tout le projet, **0 erreur**, aucune baseline.
- **php-reviewer** : quatre changements localisés — attente de chargement dans l'aide E2E, deux
  appels dans un parcours, règle d'allumage du sommaire dans `ged.js`, script inline retiré du
  gabarit. Aucun reformatage, aucune dépendance, aucun fichier voisin touché.
- **security-reviewer** : aucune route, aucun droit, aucun CSRF modifié ; le retrait du script inline
  supprime un `<script>` (surface CSP réduite) ; les scripts restants n'agissent que sur des classes
  d'affichage, jamais sur une URL d'écriture.
- **silent-failure-hunter** : l'attente de chargement échoue franchement (timeout Playwright) au lieu
  de laisser le geste partir dans le vide ; l'observateur de sommaire ne fait rien quand aucune
  section n'est visible (`vues.length === 0`) et ne masque aucune erreur d'écran.
- **TDD** : chaque échec a été rejoué seul avant correction (spec seule, `--repeat-each`), puis la
  série complète a été rejouée trois fois verte.

## Notes d'exécution et écarts hors lot

- La mesure de nuit (`C:\ged-local\run\parite-0512\e2e.txt`) n'est pas présente sur ce poste :
  les 10 specs ont été rejouées, comme prévu par la consigne.
- PHPUnit lancé avec le `memory_limit` par défaut (128 Mo) s'arrête sur
  `src/Instantanes/Fusion.php` (lecture d'un `audit.ndjson` volumineux laissé par des rejeux E2E) ;
  ce n'est pas causé par le lot. Rejeu à `memory_limit=1G` : 301 tests, seuls les 3 PDF/A tolérés
  échouent.
- `cadre-v5.spec.ts` (« sans build dans le haut ») et les doublons de testids de `maquettes.spec.ts`
  restent hors périmètre ; `personas/administrateur` garde ses gestes de l'ancien écran Application.
- Un autre lot a basculé l'arbre de travail partagé sur `ged/v5-instantanes-fusion` pendant la
  rédaction du rapport ; le rapport a été écrit et committé dans un worktree isolé sur
  `ged/v5-e2e-admin`. Aucun `git push`.

ETAT: fini
