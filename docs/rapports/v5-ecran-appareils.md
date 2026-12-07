# Rapport de lot — v5-ecran-appareils

**Secteur** : édition sur poste (Réglages › Appareils reliés) · **Branche** : `ged/v5-ecran-appareils`
**Auteur** : DeepCode (correcteur), trigramme **OPO** · **Date** : 07.12.2026
**Porte** : juge désigné par le secteur (à rejouer)

## 1. Mission et périmètre

L'écran **Appareils reliés** (`/reglages/appareils`, agent local K-Docs) était le seul écran de
`tools/ui/maquettes.json` absent du `Registre` de la maquette. Le lot le branche comme les vingt-trois
autres : fournisseur de données, enregistrement au Registre, point de bascule unique (`Bascule::repondre`),
gabarit composé sur le cadre commun (Entete + Rail), convention des gestes, aucune valeur de maquette
affichée comme réelle, appairage / révocation / installation fonctionnels.

Aucun écran hors lot n'est touché. Les `data-testid`, routes, noms de champs et actions POST existants
sont conservés ; l'ancien écran complet reste le repli (mobile ou gabarit absent).

## 2. Ce qui est livré

### 2.1 Fournisseur et Registre

- `src/Ui/Maquette/FournisseurAppareilsRelies.php` (nouveau) : lit les données **réelles** du secteur
  Édition, sans table ni contrat nouveaux.
  - `AgentPoste::appareils()` : postes `kdocs` du compte, dates `Europe/Zurich` (`JJ.MM.AAAA HH:MM`),
    état actif/révoqué ;
  - `AgentPoste::archive()` : paquet réellement publié, ou `null` (l'écran nomme l'absence) ;
  - `CodeAppairage::consommer()` : code unique + code de vérification de la session, **affiché une
    seule fois**, jamais dans l'URL ; la commande d'installation vient de `AgentPoste::commande()` ;
  - `Ecrans::jetonCsrf()` et carte `gestes` (`appareils.installer-lagent`,
    `appareils.creer-un-code-dappairage`, `appareils.revoquer`) ;
  - `_inc` = Entete + Rail commun avec **Réglages** actif (l'écran vit sous Réglages).
  Une erreur de lecture est une **cause nommée** (`appareils indisponibles : …`), jamais un écran muet.
- `src/Ui/Maquette/Registre.php` : entrée `'AppareilsRelies' => new FournisseurAppareilsRelies($racine)`.
- `src/Ui/Maquette/Ecran.php` : identifiant d'écran historique `AppareilsRelies → appareils` pour le
  corps (`data-ecran`) et le pied de diagnostic.
- `src/Edition/EcranAppareils.php` : `Bascule::repondre($reponse, $requete, 'AppareilsRelies', $this->config)`
  en tête de `afficher()`, **avant** toute lecture et avant l'ancien gabarit. Sans gabarit ou sur mobile,
  la méthode continue exactement comme avant.

### 2.2 Gabarit composé

- `templates/maquette/pages/AppareilsRelies.twig` (nouveau) : page composée avec les composants du
  framework, aucun HTML de maquette recopié, aucun style en ligne, aucune couleur nouvelle.
  - `h1` « Appareils reliés » + phrase courte grise ;
  - `.actions` sous le titre, **un seul primaire** « Installer l'agent », état du paquet réel ;
  - carte « Relier un poste » (code unique, vérification, expiration, adresse, commande ; formulaire
    `POST /reglages/appareils/appairage` avec CSRF) ;
  - carte « Appareils de votre compte » : `table.table`, une ligne par appareil, action de ligne dans
    un menu « … » Bootstrap (`data-bs-toggle="dropdown"`) qui poste la révocation avec CSRF ;
  - carte « Ce que fait l'agent » (courte, à la hauteur de son contenu) ;
  - `data-testid` conservés : `ecran-appareils`, `appareils-installer-agent`,
    `appareils-archive-etat` / `appareils-archive-absente`, `appareils-appairage`,
    `appareils-creer-appairage`, `appairage-code`, `appairage-verification`, `appairage-expire`,
    `appairage-commande`, `appareils-liste`, `appareil-ligne-<id>`, `appareil-actif-<id>`,
    `appareil-revoque-<id>`, `appareil-menu-<id>`, `appareil-revoquer-<id>`, `appareils-aide`,
    `appareils-vide`, `appareils-message`, `appareils-erreur`, `appareils-erreur-cause`.
- `public/assets/css/fluent-ged.css` : **bloc localisé** en fin de fichier (lot v5-ecran-appareils)
  pour les métriques du cadre (corps en hauteur restante, `flex: 999 1 560px`, largeur du menu de
  ligne, commande en bloc) ; aucune règle existante réécrite.
- `tools/ui/rendre-maquette.php` : une page **composée** (sans bloc `<style>` du transposeur) ne
  portait pas sa feuille au rendu de mesure ; le script charge désormais les mêmes feuilles que la
  route. Discriminateur : le `<style>` que le transposeur écrit **en tête** du corps. Les pages
  transposées sont donc rendues **à l'identique** — preuve : 21 gabarits comparés octet à octet
  entre `origin/v2` et le lot, tous identiques ; seul `AppareilsRelies` reçoit les 5 feuilles (§10).
- `templates/maquette/valeurs/AppareilsRelies.json` : **fixture de mesure** produite à partir des
  valeurs réelles du fournisseur (aucune valeur inventée, aucune route ne la lit) ; elle rend
  `ecart-maquette` rejouable. Champ `_fixture` explicite en tête.

### 2.3 Tests

- `tests/php/Ui/MaquetteFournisseurAppareilsTest.php` (nouveau, 6 tests / 58 assertions) :
  Registre + gabarit + bascule armée ; la route rend le cadre maquette (`data-maquette="1"`, rail
  commun, Administration) et les repères historiques ; valeurs réelles (poste appairé, paquet absent
  nommé, commande vide sans code) ; aucune donnée d'exemple ; gestes POST réels (appairage,
  révocation, agent) ; code d'appairage affiché une fois avec sa commande.
- `tests/php/Ui/MaquetteGabaritsTest.php` : le compte des gabarits passe de 23 à 24 (21 transposés +
  MatricePermissions + SourcesDistantes + **AppareilsRelies**) et la nouvelle page est vérifiée comme
  page composée portant le cadre commun. Aucune assertion de comportement n'est retirée.
- Les tests existants ne sont pas affaiblis : `EcranAppareilsTest` (81 tests Edition) passe désormais
  **à travers la page basculée** et retrouve les mêmes repères ; `MaquetteSocleBasculeTest` et
  `MaquetteZeroFacticeTest` couvrent la nouvelle page sans exception.

## 3. Écarts avant / après

| Point | Avant | Après |
|---|---|---|
| Registre | `AppareilsRelies` absent (24e écran de `maquettes.json` non branché) | fournisseur enregistré, `Bascule::arme()` vrai |
| Cadre | `layout.twig` historique (largeur de rail et en-tête propres) | Entete + Rail **communs** de la maquette, identiques aux 23 autres écrans (R9/R10/R11) |
| Composition | composition déjà propre (0 écart R1–R13) mais hors cadre maquette | `h1` + phrase grise, `.actions` avec un primaire, cartes compactes, `table.table`, action de ligne en menu « … » |
| Données | écran historique alimenté par `EcranAppareils` | mêmes services réels via le fournisseur ; code d'appairage toujours affiché une fois, jamais dans l'URL |
| Repli | — | mobile ou gabarit absent : ancien écran complet, aucune fonction retirée |

## 4. Mesures

| Mesure | Résultat |
|---|---|
| `verifier-ecrans.mjs --ecrans /reglages/appareils` à 1440 px | **0 écart** (R1–R13) |
| idem à 1280 px | **0 écart** (R1–R13) |
| `ecart-maquette.mjs --ecrans AppareilsRelies` | **entête 88,0 % · rail 89,5 % · corps 91,8 % · volet 95,7 %** (seuil 85 %) |
| Contrôle transposé `Partages` (non-régression de l'outil) | 88,0 / 92,4 / 88,8 / 87,9 % (≥ 85 %) — mesuré en tentative 1 **avant** le correctif du §10 : depuis, `Partages` est rendu exactement comme sur `origin/v2` (0 feuille injectée, 21 gabarits identiques octet à octet) |

**Réserve de référence, explicite** : sur M4, `~/maquettes-kged` ne contient ni
`captures/AppareilsRelies.png` ni `sources/AppareilsRelies.dc.html` (le lot v5-edition-poste a déclaré
l'écran dans `maquettes.json` sans déposer la capture sur cette machine). La mesure ci-dessus utilise
une **référence locale** découpée de la capture validée `captures/Reglages.png` à `y = 88` (cadre
Réglages, 1600 × 892), puisque l'écran Appareils vit sous Réglages et reprend son cadre. Les quatre
zones restent ≥ 85 %. Dès qu'une capture `AppareilsRelies.png` est disponible, rejouer :

```bash
node tools/ui/ecart-maquette.mjs --ecrans AppareilsRelies --captures var/ui --reference <dossier>
```

La composition a aussi été **vue** : `var/ui/appareils-apres-1600.png` (sans appareil) et
`var/ui/appareils-avec-poste-1600.png` (poste synthétique) comparées à
`~/maquettes-kged/captures/Reglages.png` : même en-tête, même rail avec Administration, `h1` + phrase
grise, barre d'actions à un seul primaire, cartes compactes, aucun chevauchement.

## 5. Fonctions vérifiées sur le banc HTTP réel

Compte synthétique `testeur@gedv2.test`, base `gedv2_test`, serveur `php -S 127.0.0.1:8871` :

| Geste | Preuve |
|---|---|
| Révocation | `POST /reglages/appareils/30/revoquer` → **303** `?message=revoque` ; la ligne passe à `appareil-revoque-30`, plus de menu de révocation |
| Appairage | `POST /reglages/appareils/appairage` → **303** avec une cause **nommée** (profil du compte de test non vérifié) ; le parcours de succès (profil vérifié, code affiché une fois) est couvert par `EcranAppareilsTest::testLeCodeUniqueEtLeCodeDeVerificationSontAffichesUneFoisHorsDeLURL` |
| Installation | `GET /reglages/appareils/agent` → **404 nommé** (« l'agent K-Docs n'est pas publié sur ce serveur… ») quand `dist/` est absent ; le lien est servi par le bouton primaire |
| CSRF | les deux POST portent `name="csrf"` et passent la garde centrale (303, jamais 403 avec un jeton de session courant) |

## 6. Portes exécutées

| Porte | Résultat |
|---|---|
| `phpunit tests/php/Ui` (tentative 3, après rebase sur `origin/v2`) | **306 tests / 4 530 assertions OK** — plus aucun échec : `ApplicationSauvegardeTest` est l'oracle de `v2`, que le lot ne touche plus (voir §10) |
| `phpunit tests/php/Ui tests/php/Edition` (tentative 3) | **387 tests / 4 739 assertions OK** |
| `phpunit tests/php/Edition` | **81 tests / 321 assertions OK** |
| `phpunit tests/php/Ui/MaquetteFournisseurAppareilsTest.php` | **6 tests / 58 assertions OK** |
| `phpunit --filter 'testChaqueEcranBranche…|testAucuneValeurFigee…' tests/php/Ui/MaquetteZeroFacticeTest.php` | **2 tests / 1 871 assertions OK** (AppareilsRelies inclus) |
| `phpunit tests/php/Ui/MaquetteGabaritsTest.php` | **OK** |
| `phpstan analyse` (fichiers du lot + tests) | **0 erreur** |
| `verifier-ecrans.mjs` 1440 / 1280 | **0 écart** |
| `ecart-maquette.mjs` | **≥ 85 %** sur les 4 zones (référence locale documentée) |
| `git status` après portes | propre (var/ ignoré) |

Échec toléré/antérieur : le flake data-dépendant de
`MaquetteZeroFacticeTest::testLesOngletsDesEcransBranchesNeMontrentPasLeCompteDeLaMaquette` apparaît
quand la base contient exactement 6 partages « avec moi » (le compte coïncide avec celui de la
maquette) ; il se reproduit tel quel sur `origin/v2` et n'est **pas** causé par ce lot (aucun test
affaibli, aucun nettoyage de base fait pour le masquer).

## 7. Porte qualité (ECC)

- **Analyse statique** : `phpstan analyse --no-progress --memory-limit=2G` (niveau 6, **projet complet**,
  tentative 3) → **0 erreur**. (En tentative 1, le projet signalait encore une erreur préexistante hors
  lot, `src/Apercu/Outils.php:175` ; elle n'existe plus sur `origin/v2`. Aucune entrée de baseline ajoutée.)
- **Revue du diff (php-reviewer)** : `declare(strict_types=1)` partout ; fonctions courtes et nommées ;
  aucune concaténation SQL (aucune requête ajoutée) ; aucun style en ligne dans la page ; classes du
  framework uniquement ; aucun contrôleur de 400 caractères.
- **Revue sécurité (security-reviewer)** : aucun jeton d'appareil lu ni affiché (la base ne garde que
  l'empreinte) ; le code d'appairage reste en mémoire de session, affiché une fois, jamais dans l'URL ;
  les deux POST portent le CSRF ; aucun secret dans la fixture de mesure ; aucune route ni permission
  élargie ; aucun `DELETE` dans `src/` (la révocation marque `revoque_le`).
- **Revue échec silencieux (silent-failure-hunter)** : le seul `catch (Throwable)` du fournisseur
  **trace** (`error_log`) et rend une cause nommée (`appareils indisponibles : …`) ; un paquet absent
  est nommé (`appareils-archive-absente`) ; un appareil d'un autre compte est une erreur nommée (303
  `?erreur=…`), jamais un succès muet ; aucun `@` ni `catch` vide ajouté.
- **TDD** : oracle rouge d'abord (`MaquetteFournisseurAppareilsTest` : 2 échecs + 3 erreurs avant le
  code), puis vert (6 tests / 58 assertions) ; les tests existants n'ont pas été affaiblis (seul le
  compte de gabarits et la liste des pages composées de `MaquetteGabaritsTest` sont actualisés pour la
  nouvelle page).
- **Tentative 3** : le correctif d'`rendre-maquette.php` est vérifié par une mesure reproductible, pas
  par une absence d'erreur — 21 gabarits rendus par `origin/v2` et par le lot, comparés **octet à
  octet** (`cmp`) : identiques, seul `AppareilsRelies` diffère et reçoit 5 feuilles (`rel="stylesheet"`).
  Aucun `catch`, aucun `@`, aucune sortie muette ajoutés ; le script échoue toujours explicitement
  (`exit 2`) sur un écran inconnu ou une fixture absente.

## 8. Journal d'état

- Lecture du contrat (`AGENTS.md`, `BRANCHEMENT.md`, `REGLES-ECRANS.md`), de `Ecran`, `Bascule`,
  `Registre`, `Contexte`, `EcranAppareils` et des services `AgentPoste` / `CodeAppairage` / `Jetons`.
- Oracle rouge écrit d'abord (`MaquetteFournisseurAppareilsTest`, 2 échecs + 3 erreurs), puis
  fournisseur, page, Registre, bascule, CSS et outil de mesure ; oracle vert.
- **Incident de poste** : pendant la mise au point, une collision de propriété dans le test
  (`$racine` du trait `SupportEdition` réutilisé pour la racine du dépôt) faisait supprimer récursivement
  le répertoire de travail par le `tearDown` du trait. Le test utilise désormais `$racineProjet` ; le
  dépôt a été restauré depuis `~/depots/kdocs.git` (HEAD `8f27e8ea`, aucun commit du lot perdu) et les
  dépendances réinstallées. Aucun fichier du dépôt n'a été poussé.
- Page rendue et comparée visuellement à la maquette de cadre (captures 1600 px) ; mesures R1–R13 et
  `ecart-maquette` notées ci-dessus.

## 8. Limites et demandes hors secteur

- **Build dans l'en-tête** : la règle v5 demande « un seul en-tête, sans numéro de build » ; le
  composant commun `composants/Entete.twig` affiche encore `build.libelle` (`rc2_…`) et
  `MaquetteSocleBasculeTest::testLEnteteCommunPorteLaVersion` l'exige. Changer ce composant touche
  toutes les pages transposées : à trancher par la vue d'ensemble (aucune modification faite ici).
- **Capture de référence AppareilsRelies** : absente de `~/maquettes-kged` sur M4 ; la mesure repose
  sur la référence locale du cadre Réglages, documentée. Rejouer dès que la capture validée est
  disponible.
- **Paquet de l'agent** : `dist/` est hors dépôt ; l'absence est un 404 **nommé**, pas un lien mort.
  Le téléchargement réel dépend de la publication de l'agent par l'atelier.

Aucun test affaibli, aucun `data-testid` renommé, aucune route supprimée, aucun `git push`.

## 9. Tentative 1 (07.12.2026) — refus de la porte et rejeu

**Refus, verbatim de la porte** : `branche ged/v5-ecran-appareils introuvable dans
C:\ged-wt\v5-ecran-appareils`. Le refus précède la couche 0 du harness : **aucun test du lot n'a été
exécuté**, il n'y a donc pas de test rouge à corriger.

**Constat sur le dépôt** — la branche existe, locale et sur `origin`, au même commit :

```
git rev-parse HEAD origin/ged/v5-ecran-appareils        -> 82ef2138 (identique)
git ls-remote origin refs/heads/ged/v5-ecran-appareils  -> 82ef2138892c…d8d7e73b66
git log --oneline origin/v2..HEAD                       -> 3 commits (le lot seul)
```

Le répertoire cité par la porte, `C:\ged-wt\v5-ecran-appareils`, n'existe pas sur le poste (`ls
C:\ged-wt` : `corr-v5-ecran-appareils`, `v4-coherence`, `v5-admin`, …). Le refus vient du worktree de la
porte, pas du dépôt : aucun fichier du lot ne touche un script de porte, un workflow ou une référence de
branche. **Aucune portion de code du lot n'est en cause** ; rien n'est retiré du diff (14 fichiers,
1 062 ajouts), et `git diff origin/v2...HEAD --stat` reste celui du rapport §2.

**Rejeu sur la copie de correction** (`corr-v5-ecran-appareils`, recalculée sur `origin/v2`) :

| Porte | Résultat |
|---|---|
| `phpstan analyse --memory-limit=2G` (niveau 6, la commande de `docs/qualite/README.md`) | **0 erreur** — le défaut 128 Mo de `php.ini` fait tomber les workers PHPStan sur ce poste, d'où la limite explicite (déjà la commande de la porte qualité) |
| `phpunit tests/php/Edition tests/php/Ui/MaquetteFournisseurAppareilsTest.php tests/php/Ui/MaquetteGabaritsTest.php tests/php/Ui/MaquetteZeroFacticeTest.php tests/php/Ui/MaquetteSocleBasculeTest.php` | **108 tests / 2 526 assertions OK** |
| `phpunit tests/php/Ui` (rejoué deux fois) | 305 tests, **2 échecs variables, tous antérieurs au lot** (voir ci-dessous) |

Les deux échecs de `tests/php/Ui` ne sont **pas** ceux du lot et ne sont **pas stables** :

- `ApplicationSauvegardeTest::testLEcranRendLaSectionSauvegardesAvecSesGestes` : l'oracle écrit en dur
  la date `07.12.2026` ; après 02 h 00 le rendu annonce la prochaine exécution au `08.12.2026`. Rejoué
  seul sur `origin/v2` (sans un seul fichier du lot) : **même échec** ;
- second échec **variable d'un rejeu à l'autre** : `PdfaEcranTest` la première fois (vert isolément sur
  la branche — 5 tests OK — et sur `origin/v2`), `JournauxPerformanceTest` (budget de temps) la seconde.
  C'est l'horloge et la charge du poste, pas le code : aucun de ces fichiers n'est touché par le lot.

**Oracle ajouté (couverture d'un code du lot)** : le commit `82ef2138` (« une panne du rail est nommée
au lieu d'un 500 ») livrait un chemin d'erreur sans test, contraire à la règle « une ligne sans test
vaut 0 ». `MaquetteFournisseurAppareilsTest::testUnePanneDeLaBaseNommeLaCauseEtGardeLeCadre` le couvre :
une base refusée par `Ged\Socle\BasesAutorisees` (panne déterministe, aucune base réelle ouverte) donne
`appareils indisponibles : …` dans `appareils-erreur-cause`, un cadre de repli (en-tête + rail
`Administration`), les gestes toujours offerts et **aucune exception**. Aucune assertion existante n'est
modifiée ; le fichier passe de 6 à 7 tests.

*Depuis, `origin/v2` a corrigé cet oracle (lot v5-chirurgie-1) : voir §10 ; le lot ne le modifie plus.*

## 10. Tentative 3 (07.12.2026) — conflit de rebase supprimé, outil de mesure borné

**Refus de la porte, verbatim** : « conflit au rebase sur `origin/v2` : à résoudre dans le lot ». Le
journal joint montre en plus `Ged\Tests\Ui\ApplicationSauvegardeTest` rouge sur l'assertion figée
`07.12.2026` (`ApplicationSauvegardeTest.php:120`).

**Diagnostic, preuves (dans l'ordre demandé)**

1. **`origin/v2` a avancé pendant la correction** : `c6eaa0c7` — lot v5-chirurgie-1, commits
   `1c3e90be` / `a91d8042` / `c6eaa0c7` — traite **le même oracle** : `ApplicationSauvegardeTest` ne
   fige plus la date et recalcule l'instant attendu à l'heure **réglée** (`Reglages`), puis exige son
   affichage `JJ.MM.AAAA HH:MM`.
2. **La tentative 2 avait modifié ce fichier hors secteur** (22 lignes ajoutées) : redondant avec
   `v2`, plus faible (02:00 codé en dur) et c'est **exactement** ce chevauchement qui faisait conflit
   au rebase et laissait l'assertion figée en ligne 120 dans l'arbre non résolu.
3. **Second conflit, muet dans le refus** : `public/assets/css/fluent-ged.css` — le lot et
   v5-chirurgie-1 ajoutent chacun un bloc localisé en fin de fichier.
4. **Hors mission, trouvé au rejeu** : `tools/ui/rendre-maquette.php` testait la présence du
   commentaire Twig `Transpose de maquettes-kged/sources/`, que **Twig retire** du HTML rendu. La
   condition était donc toujours vraie : les 5 feuilles du framework étaient injectées dans les
   **23** écrans transposés, changeant leur environnement de mesure (régression silencieuse d'un
   outil partagé par tous les lots d'écran).

**Correction (portion strictement nécessaire)**

- Branche rebasée sur `origin/v2` = `c6eaa0c7` ; `fluent-ged.css` résolu en gardant **les deux blocs
  localisés** (sélecteurs disjoints — `.ecran-appareils…` contre `.resultat-…` / `[data-testid="ecran-recherche"]…`
  —, celui de `v2` en premier).
- `tests/php/Ui/ApplicationSauvegardeTest.php` : **toute modification du lot retirée**
  (`git diff origin/v2...HEAD -- tests/php/Ui/ApplicationSauvegardeTest.php` → **0 ligne**). L'oracle
  appartient à v5-chirurgie-1 et vit dans `v2` ; le dupliquer depuis un autre secteur était l'erreur.
  Aucun test n'est affaibli, sauté ni supprimé : c'est l'oracle de `v2`, plus fort que la copie du lot.
- `tools/ui/rendre-maquette.php` : le discriminateur devient le bloc `<style>` que le transposeur
  écrit **en tête** du corps (`str_starts_with(ltrim($corps), '<style>')`). Une page transposée — ou
  un alias qui l'inclut (`MatricePermissions`) — commence ainsi ; une page composée commence par son
  balisage. Les composants partagés `Entete`/`Rail` peuvent contenir un `<style>` plus loin : seul le
  début fait foi.

**Preuves du correctif d'outil** : les 21 gabarits transposés (ceux qui ont un `valeurs/*.json`)
rendus par `origin/v2` et par le lot sont **identiques octet à octet** (`cmp`, 21/21) ; seul
`AppareilsRelies` diffère, et c'est voulu : il reçoit les 5 feuilles (`rel="stylesheet"` = 5), les
transposés 0.

**Conséquence sur les mesures** : le rendu d'`AppareilsRelies` est **inchangé** par ce correctif
(mêmes 5 feuilles avant et après), donc la mesure §4 — entête 88,0 / rail 89,5 / corps 91,8 /
volet 95,7 %, seuil 85 % — reste valable. En revanche le « contrôle `Partages` » de la tentative 1
avait été mesuré **avec** les feuilles injectées à tort : il n'est plus comparable, et ce sont les
rendus de `v2`, désormais reproduits à l'identique, qui font foi. Les références `maquettes-kged`
restent absentes de cette machine : la mesure n'est pas rejouable ici (réserve déjà documentée §4/§8).

**Rejeu (tentative 3)**

| Porte | Résultat |
|---|---|
| `phpunit --filter 'ApplicationSauvegardeTest\|ModuleTest\|ArbreCompletTest'` (test cité + dépendances d'ordre) | **41 tests / 326 assertions OK** |
| `phpunit tests/php/Ui/MaquetteFournisseurAppareilsTest.php tests/php/Ui/MaquetteGabaritsTest.php` | **12 tests / 130 assertions OK** |
| `phpunit tests/php/Ui` | **306 tests / 4 530 assertions OK** |
| `phpunit tests/php/Edition` | **81 tests / 321 assertions OK** |
| `phpunit tests/php/Ui tests/php/Edition` | **387 tests / 4 739 assertions OK** |
| `phpstan analyse --no-progress --memory-limit=2G` (projet complet) | **0 erreur** |
| Rebase `git rebase origin/v2` | **sans conflit** (arbre du lot : 14 fichiers, aucun test hors secteur) |
| `tools/harness.ps1` couche 0 | non rejouable ici : `node_modules/@playwright/test` absent (même réserve d'environnement qu'en tentative 1) |

Aucun fichier du lot retiré (hors la modification de test hors secteur), aucune fonction ni test
supprimé, aucun `git push`.

ETAT: fini
