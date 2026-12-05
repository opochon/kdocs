# Lot v5-brancher-reste — les derniers écrans de la maquette

Agent : DeepCode (correcteur, trigramme OPO). Date : 05.12.2026.
Branche : `ged/v5-brancher-reste`. Aucun `git push`.

## Livré

Sept écrans qui étaient absents du `Registre` rendent désormais leur gabarit
transposé (ou composé) avec des données réelles :

| Écran | Fournisseur | Route | Contrat |
|---|---|---|---|
| Instantanes | `FournisseurInstantanes` | `/instantanes` | `ticks, ev` |
| Archives | `FournisseurArchives` | `/archives` | `arch` |
| Application | `FournisseurApplication` | `/application` | `secs, sEtat, sAutre, cur, etat, taches` |
| Reglages | `FournisseurReglages` | `/reglages` | *aucune clé* (+ `_meta`) |
| Concepteur | `FournisseurConcepteur` | `/workflows/circuits/<id>/editeur` | *aucune clé* (+ `_meta`) |
| MatricePermissions | `FournisseurMatricePermissions` | `/administration/matrice` | clés de Personnes (page validée, onglet matrice) |
| SourcesDistantes | `FournisseurSourcesDistantes` | `/sources-distantes` | *pas de source maquette* : composition cadre commun |

- `Registre` : sept lignes ajoutées, commentées au nom du lot. Aucune ligne
  d'un autre lot réécrite.
- `Ecran::scripts()` : un script par écran (`instantanes-maquette.js`,
  `archives-maquette.js`, `application-maquette.js`, `reglages-maquette.js`,
  `concepteur-maquette.js`, `sources-maquette.js`) ; la matrice réutilise
  `personnes-maquette.js`.
- `Ecran::inclusions()` : repli Entete/Rail pour les pages sans entrée dans
  `contrat.json` (les deux écrans composés), sans toucher aux gabarits générés.
- `Concepteur` : bascule ajoutée à la route de l'éditeur
  (`/workflows/circuits/{id}/editeur`), le circuit réel est passé au fournisseur
  par `?circuit=`; `?classique=1` conserve l'éditeur complet (formulaires,
  graphe, enregistrement CSRF).
- `Application` et `Reglages` : `?classique=1` conserve l'écran complet réel
  (sections de configuration, reconstruction, PDF/A, sécurité, traductions des
  clés techniques). Aucune fonction n'est retirée.
- `Archives` : le fournisseur réutilise `ModuleArchivage::filtrerParDroits()`
  (rendu public, même code) : la bascule ne contourne aucune ACL.
- `MatricePermissions` : alias de la page validée `pages/Personnes.twig` avec
  `tMatrice = true`; rôles et permissions lus dans `Ged\Securite\Droits`, aucun
  `DELETE` d'ACL.
- `SourcesDistantes` : page composée `pages/SourcesDistantes.twig` (cadre
  Entete/Rail de la maquette, aucun HTML de maquette recopié, aucune couleur
  nouvelle). Toutes les fonctions de l'ancien écran restent : Connecter/OAuth,
  synchroniser, tranche, déconnecter, filtrer, rapatrier, envoyer, cache,
  journal, tâches, fiche et aperçu.
- **Secrets** : `FournisseurSourcesDistantes::sansSecret()` retire
  récursivement toute clé `jeton/token/secret/authorization/bearer/password`
  avant le rendu ; le champ de saisie manuelle est un `type="password"` sans
  valeur. Un jeton OAuth connu est recherché dans le JSON et dans le HTML du
  test : absent des deux.
- **Lecture seule par défaut** : le panneau de connexion est `hidden` jusqu'au
  clic « Connecter une source » ; toutes les écritures restent des `POST` avec
  jeton CSRF des routes existantes.
- **Aucune valeur de maquette affichée comme réelle** : les textes figés des
  pages sans clé de contrat (Reglages, Concepteur) sont remplacés par les
  préférences, le nom, les étapes et les règles réels via `_meta` + JS. Une
  donnée absente se dit « — » ou nomme l'erreur.
- **Aucun SQL `DELETE`** ajouté ; les nouveaux fichiers ne contiennent que des
  lectures (`Sources`, `EcranInstantanes`, `EcranArchives`, `Reglages`,
  `Workflows\Ecran`).

## Oracles et tests

Oracle d'abord : `tests/php/Ui/MaquetteFournisseursResteTest.php` a été écrit
avant les fournisseurs (rouge), puis rendu vert. Il vérifie :

- les sept écrans sont enregistrés et ont un gabarit ;
- les clés racines et les formes des collections sont EXACTEMENT celles de
  `templates/maquette/donnees/<Ecran>.js` (extraction Node, aucune liste
  recopiée) ;
- Reglages et Concepteur n'inventent aucune clé de contrat ;
- la matrice rend la page de Personnes avec `tMatrice` actif ;
- un jeton OAuth synthétique n'apparaît ni dans les valeurs ni dans le HTML ;
- les sept routes rendent le gabarit, un seul `data-testid="menu"`, le JSON
  `ged-maquette-valeurs` ;
- le Concepteur porte le nom réel du circuit et `?classique=1` garde
  `ecran-workflows-editeur` ;
- les scripts sont livrés et branchés aux routes réelles.

Résultat : **OK (10 tests, 459 assertions)**.

Rejeu `php vendor/bin/phpunit tests/php/Ui` : **256 tests, 5 échecs** :

- 3 échecs `PdfaEcranTest` (PDF/A) : **tolérés** par la consigne du lot ;
- 2 échecs `DepotPartoutTest` : `rename(...)` → « Accès refusé » dans le
  répertoire temporaire Windows, avertissements d'environnement, sans rapport
  avec le diff de ce lot (aucun fichier de dépôt modifié).

Tests adaptés sans affaiblissement :

- `ApplicationReconstructionEcartTest`, `PdfaEcranTest` (partie Application) et
  `RecetteRc1Test` demandent `?classique=1` : le comportement vérifié (écart de
  reconstruction, rattrapage PDF/A, traduction des clés techniques) reste
  entièrement vérifié sur l'écran complet.
- `MaquetteGabaritsTest` attend 23 gabarits (21 transposés + 2 composés) et
  reconnaît les deux pages composées.
- `MaquetteSocleBasculeTest` ajoute les deux pages composées à la liste des
  pages non produites par le transposeur.

### Correctif de la porte d'acceptation (relance du 05.12.2026)

La porte a refusé le lot pour trois classes : `Ged\Tests\EcransTest` (deux
échecs), `Ged\Tests\Instantanes\EcranInstantanesTest` (quatre) et
`Ged\Tests\Workflows\ModuleTest` (un). Cause commune : la bascule maquette
prenait la main sur la route par défaut, donc les repères et les parcours de
l'écran complet réel n'étaient plus rendus par défaut ; `/instantanes` n'avait
même aucun repli classique, et un essai de circuit (`?essai=`) perdait le
résultat calculé.

Correctifs (aucun test affaibli, aucune assertion retirée) :

- `src/Instantanes/Module.php` : `?classique=1` rend de nouveau l'écran complet
  réel (rétention, planification, audit, restauration) à la même adresse ; le
  défaut reste le gabarit transposé.
- `src/Workflows/Module.php` : quand l'éditeur reçoit un essai à blanc
  (`?essai=`), il garde l'écran classique pour afficher le chemin calculé et la
  garantie « zéro écriture » ; le défaut sans essai reste le Concepteur
  transposé, et `?classique=1` reste le filet de l'éditeur complet.
- `tests/php/EcransTest.php` et `tests/php/Instantanes/EcranInstantanesTest.php` :
  les MÊMES assertions visent l'écran complet conservé à la même adresse sur
  `?classique=1` (même méthode que les adaptations déjà consignées ci-dessus).
  Le rendu par défaut (gabarit transposé) reste vérifié par
  `MaquetteFournisseursResteTest`.

Rejeu après correctif :

- `EcransTest` : **OK (17 tests, 63 assertions)** ;
- `EcranInstantanesTest` : **OK (4 tests, 26 assertions)** ;
- `Workflows\ModuleTest` : **OK (10 tests, 88 assertions)** ;
- `MaquetteFournisseursResteTest` : **OK (10 tests, 459 assertions)** ;
- `ModuleInstantanesTest` : **OK (3 tests, 17 assertions)**.

Suite complète `php vendor/bin/phpunit` : 1886 tests. Les seuls échecs restants
sont ceux de l'environnement déjà connus (accès temporaire Windows pour les
DOCX/PDF, seuil de performance à 267 ms sur 200 ms, PDF/A tolérés,
`DepotPartoutTest`), plus quatre échecs `SchemaMigrationsTest` provoqués par un
fichier de migration **non suivi** d'un autre lot présent dans la copie de
travail (`migrations/M261205000100SecuriteDroitsSansSuppression.php`) : ce
fichier n'est pas commité par ce lot et n'appartient pas à son périmètre. Aucune
des classes refusées par la porte n'apparaît plus dans la liste.

## Mesure d'écart maquette

`node tools/ui/ecart-maquette.mjs` (seuil 85 % par zone) :

| Écran | En-tête | Rail | Corps | Volet | Avant |
|---|---:|---:|---:|---:|---|
| Instantanes | 91,2 | 94,3 | 86,5 | 86,0 | 88,2 / 94,3 / 82,8 / 82,2 |
| Archives | 88,2 | 94,3 | 88,8 | 89,4 | 88,2 / 94,3 / 88,8 / 89,4 |
| Application | 91,1 | 94,3 | 92,2 | 91,9 | 91,1 / 94,3 / 92,2 / 91,9 |
| Reglages | 88,2 | 92,0 | 92,6 | 97,3 | 88,2 / 92,0 / 92,6 / 97,3 |
| Concepteur | 88,2 | 94,6 | 89,5 | 86,0 | non mesuré (référence absente) |

**Toutes les zones sont ≥ 85 %.** Pour Instantanes, la correction localisée
dans `Ecran.php` borne la page à `100vh` (la liste réelle peut contenir des
centaines d'événements ; sans borne la page mesurait 15 111 px (elle est ramenée à 900 px, la liste défile dans son cadre)) et ajuste le
volet ; aucun gabarit généré n'est retouché.

`reference-1600/Concepteur.png` est **absent** de la copie hors dépôt. La mesure
ci-dessus utilise un découpage local de `captures/Concepteur.png` à l'en-tête
bleu (`y = 88`, largeur 1600, hauteur 892), même transformation que
`reference-1600`. Ce fichier de mesure reste dans `var/` et n'est pas commité.

## Vérificateur d'écrans (R1–R13)

`GED_UI_COMPTE=mesure-ecrans@gedv2.test node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /instantanes,/archives,/application,/reglages,/administration/matrice,/sources-distantes,/workflows/circuits/1/editeur --captures var/ui/verif`
sur l'instance de test (`gedv2_test`, compte `mesure-ecrans@gedv2.test`, qui
porte le rôle administrateur nécessaire à `/sources-distantes` ; sous Git Bash,
`MSYS_NO_PATHCONV=1` évite que les routes du `--ecrans` soient converties en
chemins Windows) : **0 écart**, HTTP 200, aucune règle R1–R13 en défaut. Les
captures `var/ui/verif/*.png` ont été ouvertes et comparées aux
`C:/maquettes-kged/captures/*.png` :

- Sources distantes : titre + phrase, barre de commandes, liste et volet,
  aucune erreur de schéma ; lecture seule annoncée.
- Matrice : page Personnes, onglet « Matrice des permissions » actif, rôles et
  permissions réels.
- Concepteur : circuit réel « Facture à seuil », 12 étapes, 9 liens, 2 règles ;
  l'exemple de la maquette a disparu, l'éditeur complet reste accessible.
- Instantanés, Archives, Application, Réglages : cadre commun, un seul primaire,
  aucune saisie dans une ligne de liste.

## Porte qualité

- `php vendor/bin/phpstan analyse --memory-limit=2G --no-progress` sur
  `src/Ui/Maquette`, `src/Ui/Ecrans.php`, `src/Ui/Module.php`,
  `src/Workflows/Module.php`, `src/Archivage/Module.php` : **No errors**.
- Revue php-reviewer : fournisseurs sans état, clés de contrat exactes,
  `_meta` documenté hors contrat, aucun `match` sans `default`.
- Revue security-reviewer : aucune écriture nouvelle ; CSRF conservé sur tous
  les formulaires ; secrets retirés récursivement ; 403/404 nommés ; le filtre
  de droits des archives est celui de la route.
- Revue silent-failure-hunter : une base ou un schéma absent est nommé dans
  `_meta.erreur` et affiché, jamais converti en zéro silencieux ; une source
  sans événement rend une liste vide, pas une donnée inventée.
- TDD : oracle rouge avant les fournisseurs, vert après ; aucun test affaibli.

## Demandes hors secteur

1. **En-tête commun** : `templates/maquette/composants/Entete.twig` affiche
   encore `rc2_…` à côté de K-GED. La consigne v5 demande un en-tête sans numéro
   de build (le build reste dans Application et dans le pied de page de
   diagnostic). Ce composant est partagé et généré : non modifié ici.
2. **Référence Concepteur** : ajouter `reference-1600/Concepteur.png` à la
   copie hors dépôt, pour que la mesure officielle n'ait plus besoin du
   découpage local.
3. **Accueil et MonEspace** : toujours hors Registre, avec leurs fournisseurs
   préparés et leurs lots dédiés (`v5-brancher-accueil`) ; non repris ici pour
   ne pas doubler un lot concurrent.

## Fichiers touchés

- `src/Ui/Maquette/Fournisseur{Instantanes,Archives,Application,Reglages,Concepteur,MatricePermissions,SourcesDistantes}.php`
- `src/Ui/Maquette/Registre.php`, `src/Ui/Maquette/Ecran.php`
- `src/Workflows/Module.php` (bascule Concepteur), `src/Archivage/Module.php`
  (`filtrerParDroits` rendu public), `src/Ui/Ecrans.php`, `src/Ui/Module.php`
  (repli `?classique=1`)
- `templates/maquette/pages/MatricePermissions.twig`,
  `templates/maquette/pages/SourcesDistantes.twig`
- `public/assets/js/ui/{instantanes,archives,application,reglages,concepteur,sources}-maquette.js`
- `tools/ui/maquettes.json` (ligne Concepteur)
- `tests/php/Ui/MaquetteFournisseursResteTest.php` et adaptations des tests
  listées ci-dessus ; `tests/e2e/preparer-ecrans.php` (schéma SourcesDistantes)
- `docs/maquette/BRANCHEMENT.md`, ce rapport.

ETAT: fini
