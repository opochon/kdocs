# Lot v5-brancher-admin2

PROPRIETAIRE : fournisseurs Instantanes, Archives, Application, Reglages, leurs tests et JS.
PARTAGE : Registre (bloc local), BRANCHEMENT (quatre lignes), maquettes.json (quatre entrées).
ACCEPTATION : contrats exacts, actions réelles sans perte de fonction, routes transposées, chaque zone ≥ 85 %.
VERIFS : PHPUnit fournisseurs/rendu, suites existantes, PHPStan, mesure visuelle et captures.
RETOUR : retirer uniquement les fichiers et blocs du lot.

## Journal de travail

- Lecture du contrat transverse, boîtes, règles UI, guide et fournisseurs Journaux/Corbeille avec leurs tests.
- R19 : PARTIE. Les services existent ; réutiliser leurs données. Les contrats et gabarits ne couvrent pas encore toutes leurs données/actions.
- Constat : les quatre routes ne consultent pas le Registre. Leur bascule ne peut donc pas résulter du seul enregistrement d'un fournisseur.
- Constat : Ecran::scripts ne charge aucun JS de ces quatre écrans. Les gabarits comportent des données figées sans clé et des boutons sans route.
- Extension ciblée demandée pendant la préparation des fournisseurs ; les fichiers générés restent intacts.

## Préparation livrée, sans bascule

- Archives : justificatifs actifs et filtres de `EcranArchives`, dates suisses ; garde de session puis droits de lecture des dossiers pour un compte non administrateur. Une erreur de droits remonte, aucune liste de repli silencieuse.
- Instantanes : frise et événements de `EcranInstantanes`, sélection initiale vide. Aucun changement système ni restauration dans le fournisseur.
- Application : cartes et tâches de `Application`, dont `Build::libelle()` réellement déployé. Les comportements `pick` deviennent des valeurs nulles, jamais du code injecté.
- Reglages : respecte le contrat vide ; `formulaires()` prépare les données du service existant pour le lecteur connecté et le CSRF. Cette méthode n'est PAS encore consommée par l'écran : le formulaire réel reste à brancher après correction du contrat/source.
- Test Node : exécute les vrais `renderVals()` pour extraire les clés de premier niveau et celles des lignes ; aucune liste de clés PHP dupliquée. Les tests couvrent filtres, données synthétiques, dates, échappement, absence de session et de compte pour les ACL.
- `tools/ui/maquettes.json` contient déjà les quatre routes exactes ; aucune modification nécessaire.

## Demandes hors secteur nécessaires à la bascule

Le périmètre explicite ne comprend ni les routes, ni `Ecran.php`, ni les sources/contrats générés. L'enregistrement seul dans Registre ne modifie AUCUNE de ces quatre routes. Ne pas déclarer les écrans branchés avant ces corrections.

| Fichier | Correction nécessaire |
|---|---|
| `src/Instantanes/Module.php` (`GET /instantanes`) | Ajouter la branche Registre/Ecran en préservant les trois onglets, configuration, copies, rapport, restaurations et messages d'erreur existants. |
| `src/Archivage/Module.php` (`GET /archives`) | Ajouter la branche après le filtrage par droits et garder la vérification reprise, rétention, paquets, gel et certificats. |
| `src/Ui/Ecrans.php` (`application`) | Ajouter la bascule avec conservation des sections/configuration et actions de maintenance réelles. |
| `src/Ui/Module.php` (`GET /reglages`, `GET /reglages/{section}`) | Ajouter la bascule avec sections et formulaires POST existants ; conserver les règles de validation et CSRF. |
| `src/Ui/Maquette/Ecran.php` (`scripts`) | Charger uniquement le JS propre à chacun des quatre écrans, actuellement tous dans le cas par défaut vide. |
| Source `Instantanes.dc.html`, puis génération ciblée | Exposer pastilles, résumé, nombre d'instantanés, période, détail et copies ; identifiants et routes des événements/copies pour restauration. Retirer les données statiques de poste/utilisateur et le faux état système ; porter tous les data-testid/actions. |
| Source `Archives.dc.html`, puis génération ciblée | Exposer compteurs, recherche, onglets et détail sélectionné (id, empreinte, rétention, gel). Les lignes actuelles n'exposent pas l'id pour ouvrir le document ou son certificat. |
| Source `Application.dc.html`, puis génération ciblée | Exposer la version du bloc Mise à jour et ses routes, les actions/méthodes des tâches, les vrais formulaires des sections. Le gabarit affiche encore `rc2_261204_1106` en dur hors des cartes. |
| Source `Reglages.dc.html`, puis génération ciblée | Exposer le profil/préférences/délégués du service ; formulaires avec noms de champs/sections/CSRF ; supprimer les fausses sessions et la double authentification supposée active. Aucun emplacement dynamique n'existe actuellement. |
| `Registre`, bloc admin2 | Enregistrer les quatre fournisseurs une fois les routes, contrats et gestes réellement branchés. |

## Mesure visuelle des gabarits existants

Commande : `node tools/ui/ecart-maquette.mjs --ecrans Instantanes,Archives,Application,Reglages --reference F:/DATA/DEVELOPPEMENT/_hors-depot/maquettes-kged/reference-1600 --captures var/ui/admin2`.

`npm ci --ignore-scripts --no-audit --no-fund` a installé les trois dépendances locales manquantes ; aucun manifeste modifié. Le navigateur de mesure se ferme dans le `finally` de l'outil. Sortie : code 1, Instantanes sous le seuil ; fichiers PNG/HTML/JSON dans `var/ui/admin2`, non commités.

| Écran | En-tête | Rail | Corps | Volet | ≥ 85 % partout |
|---|---:|---:|---:|---:|---|
| Instantanes | 88,2 % | 93,9 % | 82,8 % | 82,2 % | NON |
| Archives | 88,2 % | 94,0 % | 88,8 % | 89,4 % | oui |
| Application | 91,1 % | 94,4 % | 92,2 % | 91,9 % | oui |
| Reglages | 88,2 % | 92,8 % | 92,6 % | 97,3 % | oui |

Les quatre captures rendues et les quatre références 1600 ont été ouvertes et comparées. Structure générale conservée ; Instantanes : volet décalé à gauche, variations typographiques et retours à la ligne ; Application : cartes et tâches décalées verticalement ; Reglages : sections progressivement plus basses. Le build apparaît encore dans l'en-tête commun généré, sujet transverse hors périmètre. Aucun seuil abaissé.

Attention : ces mesures utilisent les données de vérification du gabarit, comme l'outil l'exige. Elles ne prouvent PAS un branchement HTTP ni un écran rendu sur données réelles. Les captures après bascule sur instance de test et le rejeu R1–R13 restent à faire.

## Porte qualité

- Oracle fournisseurs initial : 4 erreurs avant création des fournisseurs (dont le double d'exécuteur pas encore chargé). Après implémentation : `OK (4 tests, 64 assertions)`, puis ajout de gardes : `OK (6 tests, 70 assertions)`.
- Oracle HTTP : quatre routes à HTTP 200, quatre échecs sur absence de `id="ged-maquette-valeurs"`. Le test démontre l'absence de bascule sans modifier aucun attendu existant.
- Suite Ui avant ajout de la porte HTTP : `OK (208 tests, 1305 assertions)`. Rejeu final : `Tests: 214, Assertions: 1319, Failures: 4` ; seuls les quatre nouveaux cas HTTP échouent, 210 tests passent. Ces échecs sont conservés et nomment les routes non basculées.
- `php vendor/bin/phpunit tests/php/Archivage tests/php/Instantanes` : `Tests: 78, Assertions: 334, Skipped: 2`. Aucun échec, mais résultat incomplet à cause des deux skips existants ; ce n'est pas une porte entièrement verte.
- PHPStan : première passe 3 erreurs (mauvais namespace des droits), corrigées ; seconde passe `[OK] No errors`.
- Revue php-reviewer / security-reviewer / silent-failure-hunter : aucun catch ajouté, aucune mutation ni SQL ajouté, Twig échappe le titre synthétique testé, identité exigée pour les archives et les préférences. Aucun constat critique/élevé non corrigé dans les fournisseurs ; les fonctions manquantes des gabarits/routes sont explicitement listées ci-dessus.
- Aucun test existant affaibli, aucun fichier généré modifié, aucun push. Pas de commit de livraison avec la porte HTTP rouge.
- Fin de l'exécution : tous les processus lancés par le lot sont terminés (PHPUnit, PHPStan, Node et navigateur de mesure). Aucun serveur PHP lancé. Les anciens écrans restent en service, Registre n'est pas modifié : ces fournisseurs préparés ne sont pas présentés comme des écrans branchés.

## Reprise après refus de rebase — 05.12.2026

- Priorité traitée avant toute modification produit : `git rebase origin/v2`.
  Sortie exacte : `error: could not create temporary F:/DATA/DEVELOPPEMENT/GEDv2/.git/worktrees/v5-brancher-admin2/rebase-merge: Permission denied`.
  Git n'a pas commencé le rebase. Le répertoire Git commun est hors des racines autorisées en écriture de cette session ; aucune demande d'élévation n'est disponible. Aucun contournement, aucune modification des métadonnées Git.
- État initial observé : branche `ged/v5-brancher-admin2`, un commit local, 34 commits de retard sur `origin/v2` (40 à la vérification finale : la référence amont évolue pendant le travail des autres lots). Aucun conflit en cours dans l'index. La résolution préparée se rapporte à la version amont extraite dans `amont.md` ; une reprise doit vérifier les changements ultérieurs.
- Contre-épreuve de contenu sans écriture dans Git : extraction du parent `d793de09`, de `HEAD` et d'`origin/v2`, puis `git merge-file -p`. Résultat : code **3**, trois zones de conflit dans `docs/maquette/BRANCHEMENT.md`. Parmi les neuf fichiers du commit local, seul ce fichier a aussi changé en amont depuis le parent.
- Résolution préparée, **non appliquée au rebase** : `var/ui/admin2/rebase/resolution.patch` (artefact local, hors commit), à appliquer au fichier amont. Elle conserve exactement les quatre lignes Application, Archives, Instantanes et Reglages du lot ; toutes les autres lignes d'`origin/v2` sont conservées intégralement, y compris les branchements des autres lots. Le résultat complet est dans `var/ui/admin2/rebase/resolution.md` ; les trois versions et la fusion conflictuelle sont dans le même dossier.
- Vérification de l'amont : les modifications arrivées dans `Ecrans.php` et `Maquette/Ecran.php` concernent d'autres écrans ; elles n'ajoutent pas les quatre bascules ni leur chargement JS. Les demandes hors secteur ci-dessus restent nécessaires. Les fournisseurs ne sont donc pas enregistrés artificiellement dans un Registre que ces routes ne consultent pas.
- Rejeu : `php vendor/bin/phpunit tests/php/Ui/MaquetteFournisseursAdmin2Test.php tests/php/Ui/MaquetteRoutesAdmin2Test.php`. Après l'attente du verrou global de l'amorce, résultat exact : `Tests: 10, Assertions: 78, Failures: 4` (3,180 s d'exécution PHPUnit). Les six tests fournisseurs passent ; les quatre tests HTTP échouent à `MaquetteRoutesAdmin2Test.php:31` sur l'absence de `id="ged-maquette-valeurs"`, chacun nommant sa route. Aucun test modifié. Processus terminé de lui-même ; aucun processus d'un autre lot arrêté.
- Aucun test, seuil, gabarit généré ou fichier d'un autre lot modifié. Aucun serveur ni navigateur lancé dans cette reprise. Pas de commit possible tant que les métadonnées Git restent inaccessibles en écriture ; pas de push.

ETAT: bloqué: rebase interdit en écriture dans le répertoire Git commun ; résolution de contenu préparée mais non appliquée ; bascules/routes et sources hors périmètre toujours nécessaires

## Correction tentative 1 — 06.12.2026 (rebond de porte, OPO)

Refus de la porte : « conflit au rebase sur origin/v2 : à résoudre dans le lot ». Mesure de la forme
d'historique : au moment du refus, `origin/v2` (`4164300f`) était **ancêtre** de `HEAD` (`git log
HEAD..origin/v2` vide) — le rebase était donc un no-op, et le conflit ne pouvait venir que de la copie
publiée périmée. Depuis, `origin/v2` a avancé (`0ba0c514`, 5 commits d'autres lots, dont deux touchant
`FournisseurInstantanes` et `FournisseurReglages`) : le rebase a été rejoué sur ce nouveau tip et a
repassé **3/3 commits sans conflit** ; la branche est linéaire sur `origin/v2` (0 derrière / 3 devant).

Cause réelle des échecs attribués au lot : au rebasage, le lot `v5-brancher-reste` avait déjà branché les
quatre écrans et ajouté `_meta` (hors contrat) aux fournisseurs. La résolution du rebase a gardé la version
v2 de `FournisseurArchives` — la garde d'identité du lot y a été perdue — et l'oracle du lot comparait encore
les clés de premier niveau sans exclure `_meta`. Trois écarts corrigés :

- `FournisseurArchives` : sans identité, aucune archive n'est lue (`arch` vide, cause nommée dans
  `_meta.erreur`), et `ModuleArchivage::filtrerParDroits()` n'est donc jamais appelé avec un compte
  invérifiable (il rend alors la liste entière). Un lecteur non administrateur au compte invérifiable est
  refusé. Le filtrage de droits lui-même reste celui de v2 (`ModuleArchivage::filtrerParDroits`) : aucune
  duplication, la bascule ne contourne aucune ACL.
- `FournisseurInstantanes` : la sélection initiale est vide ; `_meta.evenement` et `sel` ne sont renseignés
  que si `?evt=` est demandé (`EcranInstantanes` choisit sinon le premier événement).
- `MaquetteFournisseursAdmin2Test` : le contrat `renderVals()` est comparé hors `_meta`
  (convention v2 : `docs/maquette/BRANCHEMENT.md` « `_meta` (hors contrat) », `MaquetteFournisseursResteTest`),
  et le cas « session absente » assène la vraie règle : archives vides, préférences refusées.

Portes rejouées : `MaquetteFournisseursAdmin2Test` + `MaquetteRoutesAdmin2Test` +
`MaquetteFournisseursResteTest` **20 tests / 544 assertions, 0 échec** (rejoué après le second rebase) ;
suite complète `vendor/bin/phpunit` **1931 tests / 25932 assertions, 3 échecs (les PDF/A connus),
4 ignorés** — aucun autre échec ; `tests/php/Archivage` + `tests/php/Instantanes` **78 tests / 334
assertions, 2 ignorés, 0 échec** ; `tests/php/Recette` **12 tests, 0 échec** ; PHPStan niveau 6 sur
`src` **0 erreur**. Les 3 échecs PDF/A (`tests/php/Ui/PdfaEcranTest.php`) sont antérieurs au lot et
identiques sur `origin/v2` (vérifié dans un worktree détaché) : la Fiche est basculée sur le gabarit
transposé, l'oracle assène encore sur le gabarit Twig ; ils sont connus et acceptés sur v2
(`docs/rapports/lots/v5-smtp-partage.md`), et leur correction appartient au lot propriétaire de
l'oracle PDF/A (demande consignée dans `docs/secteurs/interface.md`). Aucun test supprimé ni affaibli,
aucun push.

ETAT: fini
