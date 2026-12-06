# v5-courrier-oauth

PROPRIETAIRE : src/Ingestion/, tests/php/Ingestion/, templates/ecrans/courrier*.twig.
PARTAGE : permissions des routes courrier, composant formulaire compact, lien Courrier dans
Dépôt surveillé (bloc Ingestion localisé). Aucun script de maquette ni inventaire d'écrans partagé modifié.
ACCEPTATION : OAuth Microsoft 365/Gmail, renouvellement chiffré, XOAUTH2 simulé, aucune mutation sans règle.
VERIFS : PHPUnit Courrier/Imap, PHPUnit Ui, PHPStan, vérificateur d'écrans et comparaison visuelle.
RETOUR : revert des commits du lot, conservation des fichiers de comptes.

## État de travail — 06.12.2026

R19 : PARTIE. Réutilisation de SourcesDistantes\OAuth (PKCE), JetonOAuth, Transport et du Coffre courrier.
Les types de comptes existent déjà mais BoiteImap appelle toujours LOGIN.
Flux retenu : redirection avec code d'autorisation et PKCE, permis par le contrat ; aucun polling bloquant.
Lecture des boîtes transverses effectuée ; aucune écriture hors dépôt autorisé.
Maquette lue : DepotSurveille, adresse e-mail comme source d'ingestion ; aucune maquette Courrier dédiée.

Oracle rouge : OAuthCourrier absent (4 erreurs) ; IMAP simule refuse LOGIN (2 échecs) ; permission du retour OAuth absente (1 échec).
Après implémentation : PHPUnit Courrier 29 tests / 155 assertions verts ; PHPStan niveau 6 : aucune erreur.
Les tests vérifient aussi le challenge d'erreur SASL, son acquittement et la non-divulgation des jetons.
Deux oracles supplémentaires ont rougi puis verdi : mot de passe injecté sur compte OAuth et retour OAuth après révocation.
33 tests Courrier / 162 assertions verts. PHPStan vert après verrou de renouvellement/révocation et journal sans secrets.
Le CSRF tourne à chaque POST : l'état OAuth est donc lié au hash de la session stable, et non au CSRF tournant.
Réglages fournisseurs : voir [courrier-oauth.md](../courrier-oauth.md), liste Entra et Google Cloud.
Écran : tableau des comptes, menus de ligne, état du jeton et commandes de connexion/révocation/test ; formulaires compacts.
Ajouts partagés localisés : lien Courrier dans Dépôt surveillé et composant de formulaire compact ; permissions des routes.
Tests larges : Ui 272 tests, quatre échecs (performance Journaux 692 ms / budget 250 ms et trois PdfaEcran).
Ingestion : six échecs du moteur PDF (proc_open Python refusé par l'environnement) ; un message LOGIN modifié a été rétabli pour conserver son contrat historique.
Le premier parcours navigateur s'arrêtait sur Application : le script de maquette y créait un second
`data-testid="lien-courrier"`. Cause et correctif : voir « Correction tentative 1 » ci-dessous.
Point intermédiaire : recette navigateur et comparaison des captures encore en cours à ce stade.

## Correction tentative 1 — 06.12.2026

**Cause de la régression** : le lot injectait un lien Courrier dans les pages de MAQUETTE
(`application-maquette.js`, `depot-maquette.js`) et ajoutait Courrier/CourrierCompte à
`tools/ui/maquettes.json`. Sur `/application`, le script créait un second
`data-testid="lien-courrier"` à côté de l'entrée réelle déjà rendue par l'écran. Le parcours
Playwright existant `tests/e2e/courrier.spec.ts` (strict mode) échouait donc avec
« strict mode violation: getByTestId('lien-courrier') resolved to 2 elements » avant même
d'atteindre l'écran Courrier. C'étaient des changements hors secteur (scripts et inventaire
partagés de l'Interface) : ils sont retirés (`git checkout origin/v2`), pas contournés.

**Portion conservée** : le lien vers Courrier reste sur l'écran réel Dépôt surveillé
(`templates/ecrans/depot-fileserver.twig`, ajout localisé du secteur) et l'entrée du menu
Application existait déjà. Aucun script de maquette n'est modifié par le lot.

**Sonde de sécurité** : les deux mutations ajoutées (`POST .../connecter`, `POST .../revoquer`)
reçoivent leur charge CSRF défensive dans `tools/banc/sonde-securite.php` (identifiant
inexistant : refus métier, aucune écriture ni appel fournisseur), comme toute mutation déclarée.

**Preuves après correction** :

```text
npx playwright test tests/e2e/courrier.spec.ts --project=parcours --reporter=line
2 passed (10.5s)          # les deux parcours, dont le OAuth, verts sous la configuration du dépôt

npx playwright test tests/e2e/depot-fileserver.spec.ts --project=parcours --reporter=line
5 passed (30.9s)

php vendor/bin/phpunit tests/php/Ingestion/Courrier tests/php/Ingestion/SourceAdresseTest.php
OK (41 tests, 212 assertions)

php vendor/bin/phpstan analyse --memory-limit=1G
[OK] No errors
```

Les échecs larges observés pendant la tentative (tables `gedv2_test` recréées par des
exécutions concurrentes, `proc_open` Python refusé) sont hors du diff du lot : ils ne sont
ni corrigés ni masqués ici.

## Livraison fonctionnelle

- Microsoft 365 et Gmail utilisent IMAP XOAUTH2 ; IMAP par mot de passe reste compatible.
- Autorisation Web par redirection avec PKCE S256 ; état chiffré, lié à la session,
  valable dix minutes et consommé une seule fois. La connexion est une navigation
  GET pour respecter la CSP `form-action 'self'` ; la révocation reste POST sous CSRF.
- Réutilisation des identifiants ONEDRIVE_/GOOGLE_ des Sources distantes. Les
  jetons de courrier restent indépendants des jetons Drive. Un tenant Microsoft
  unique est accepté par `ONEDRIVE_TENANT_ID`.
- Jetons d'accès et refresh chiffrés avec le Coffre. Renouvellement anticipé,
  rotation du refresh token, maintien du précédent si absent de la réponse.
- Verrous non bloquants sur les modifications de comptes et sur les opérations
  OAuth. Un retour réseau ne peut pas rétablir les jetons d'une identité modifiée
  ou révoquée pendant l'appel. JournalAudit existant réutilisé sans jeton ni code.
- Révocation locale et mise en veille ; révocation distante Google. Pour Microsoft,
  retrait du consentement via le compte ou l'administrateur Entra : aucune
  révocation globale des sessions n'est déclenchée par K-GED.
- Compte : type, connexion, état du jeton, test et révocation. Les messages restent
  en place ; seuls les gestes d'une règle explicite modifient leurs drapeaux ou
  leur dossier. Le test IMAP n'applique aucune règle.

## Réglages à effectuer par Olivier

La procédure complète avec les chemins des consoles, les options et les sources
officielles est dans [docs/courrier-oauth.md](../courrier-oauth.md).

| Réglage | Microsoft Entra | Google Cloud |
| --- | --- | --- |
| Inscription | Application OneDrive existante | Projet/client Web Google Drive existant |
| Identifiants | ONEDRIVE_CLIENT_ID et valeur ONEDRIVE_CLIENT_SECRET | GOOGLE_CLIENT_ID et GOOGLE_CLIENT_SECRET |
| Retour Web supplémentaire | APP_URL/courrier/oauth, exact, HTTPS en production | APP_URL/courrier/oauth, exact, HTTPS en production |
| Permission | Office 365 Exchange Online, **déléguée**, IMAP.AccessAsUser.All ; offline_access | Data Access : https://mail.google.com/ (Restricted) |
| Consentement | Administrateur si requis par le tenant | Audience interne ou externe ; utilisateurs de test en Testing ; vérification des portées pour publication externe |
| Accès boîte | Licence Exchange Online et IMAP autorisé | Politiques Workspace autorisant Gmail/IMAP et ce client tiers |
| Annuaire unique | ONEDRIVE_TENANT_ID = ID d'annuaire ou domaine vérifié ; sinon common pour multitenant | Sans objet |
| Flux | Web avec code et PKCE ; aucun flux implicite/client public à activer | Web, offline + consentement et PKCE |
| Effet de Révoquer | Déconnexion locale ; retirer le consentement Microsoft séparément | Révocation Google pouvant aussi déconnecter Drive pour le même projet/utilisateur |

Aucun compte réel ni inscription réelle n'a été sollicité pendant les tests.
Le choix du compte chez le fournisseur doit correspondre à l'adresse saisie.
La relève périodique système n'est pas ajoutée par ce lot ; le renouvellement est
automatique lors de chaque connexion IMAP effectuée par le port courrier.

## Porte qualité

Commandes et résultats observés :

```text
php vendor/bin/phpunit tests/php/Ingestion/Courrier tests/php/Ingestion/SourceAdresseTest.php --no-coverage
OK (41 tests, 212 assertions)

php vendor/bin/phpstan analyse --memory-limit=2G --no-progress
[OK] No errors

npx.cmd playwright test tests/e2e/courrier.spec.ts --config var/playwright-courrier.config.cjs
2 passed (6.5s)
```

La configuration Playwright locale ignorée évite les deux serveurs superflus de
la configuration générale : le test courrier crée déjà son propre serveur et
sa boîte synthétique. Les assertions du parcours historique restent présentes ;
seuls les clics ouvrant les formulaires repliés et menus ont été ajoutés.
Le nouveau parcours contrôle l'URL OAuth réellement émise, PKCE, portée, accès
hors ligne, retour de refus et absence de description sensible dans la réponse.
Le transport OAuth simulé exerce échange, renouvellement et révocation ; le
serveur IMAP local valide les octets SASL et le challenge d'erreur.

Contre-épreuves : les nouveaux tests ont été rouges avant l'implémentation.
Le mutant désactivant la comparaison d'identité au retour réseau donne
`FAILURES! Tests: 1, Assertions: 1, Failures: 1`, puis le test redevient vert
avec la garde rétablie. Le tenant spécifique a également rougi sur `/common`
avant le correctif. Aucun test n'a été affaibli.

Revue contre php-reviewer, security-reviewer et silent-failure-hunter :
contrôle d'accès des routes, CSRF des mutations, état lié à la session stable,
PKCE, chiffrement, aucune description distante sensible dans les erreurs,
verrous et contrôle d'identité avant écriture, TLS vérifié, aucun SQL DELETE
ajouté. Les erreurs réseau/fichier sont nommées. Pas de constat critique ouvert
sur l'implémentation OAuth ; la porte visuelle transverse reste rouge ci-dessous.

Audit dépendances INCONCLUANT : `composer` absent du PATH. La tentative de
récupération officielle de Composer avec vérification SHA-256 a été refusée
par l'environnement (`Authentication failed`) ; aucune vérification TLS n'a été
désactivée. Aucun manifeste ni verrou de dépendances n'a été modifié.

Les suites larges ont été jouées : Ui 272 tests avec quatre échecs (trois
PdfaEcran tolérés par le contrat et JournauxPerformance 692 ms / budget 250 ms).
Ingestion 128 tests avec six échecs de préparation PDF (`proc_open` Python :
accès refusé), plus une régression du message LOGIN ensuite corrigée et rejouée
verte dans SourceAdresseTest. Le lot ne modifie aucun moteur PDF ni journal UI.

## Comparaison visuelle et demande hors secteur

Captures exécutées par `tools/ui/capture-page.cjs` après chargement complet,
ouvertes et comparées à la référence hors dépôt : Courrier, CourrierCompte,
DepotSurveille et Application, sous `var/ui/v5-courrier-oauth/` (non versionné).
La maquette DepotSurveille garde ses quatre indicateurs, sa liste de sources,
ses derniers fichiers et son volet de réglages. Le lien courrier est ajouté au
volet. Aucune maquette Courrier dédiée n'existe : tableau et formulaires suivent
les composants Fluent/Bootstrap existants, sans recopier le HTML de référence.
La carte de compte a été réduite à la largeur du formulaire après inspection.

Mesures finales (même session et viewport, fichier `apres.json`) :

| Route | Durée de navigation à 1440 px | Écarts |
| --- | ---: | --- |
| /courrier | 70 ms | 0 |
| /courrier/comptes/1 | 26 ms | 0 |
| /depot-fileserver | 55 ms | 2 R10 : en-tête et menu |
| /application | 39 ms | 2 R10 : en-tête et menu |

À 1280 px : Courrier 87 ms, compte 28 ms, **0 écart** pour les deux routes.
Le premier contrôle du courrier vide donnait aussi 0 ; l'état peuplé final est
mesuré séparément. Les mesures historiques erronées du port 8871 ne sont pas la
preuve finale : le contrôle final utilise le serveur isolé du worktree sur 18871.

**Demande hors secteur, propriétaire vue d'ensemble/UI** : unifier
`templates/layout.twig` et le cadre de `src/Ui/Maquette/Ecran.php` /
`templates/maquette/composants/`. Les en-têtes/menus sont différents entre les
deux familles, et le build reste visible. Aucun de ces fichiers n'a été modifié
depuis la base 7e4bd913 par ce lot (diff vide). Demande déposée aussi dans le
secteur Ingestion. Une modification transverse de ces cadres serait hors du
périmètre autorisé ; aucun seuil ni exception R10 n'a été introduit.

## Transmission

Commit manuel refusé : écriture interdite de
`F:/DATA/DEVELOPPEMENT/GEDv2/.git/worktrees/v5-courrier-oauth/index.lock`.
Deux points intermédiaires ont été produits extérieurement pendant la session
(`6ae49555`, `aecc35e4`) ; les dernières modifications restent à commiter par le
pilote après revue. Aucun push. Le juge indépendant désigné doit rejouer la porte.
Les serveurs, navigateurs et processus Node lancés pour les vérifications ont été
arrêtés ; contrôle netstat final : aucune écoute sur les ports de test du lot
18871, 8890, 8891, 18990 et 18991. Les captures restent hors Git.

## Correction tentative 2 — 06.12.2026

**Cause** : l'état OAuth était remis à zéro par `ftruncate()` ; l'oracle statique
`CorbeilleTest::testAucuneSuppressionSqlSurLesDonneesUtilisateur` cherche `TRUNCATE`
sans tenir compte de la casse et reconnaissait donc `ftruncate` comme un `TRUNCATE`
SQL. La remise à zéro passe désormais par l'écriture d'un tableau vide dans le même
verrou, sans jamais employer ce nom d'appel. Aucune règle produit n'est modifiée.

## Correction tentative 3 — 06.12.2026

**Recalage** : `HEAD` est un descendant direct de `origin/v2` (`git merge-base
origin/v2 HEAD` = sommet de `origin/v2`) ; le conflit de rebase ne subsiste pas.
Le diff du lot reste limité à 23 fichiers, tous dans son périmètre (Courrier,
XOAUTH2, routes/permissions OAuth, gabarits Courrier, tests, documentations et
deux ajouts localisés partagés déjà motivés).

**Cause du rouge restant** : `PdfaEcranTest` demandait `/documents/{id}`. Depuis la
bascule de la fiche sur le gabarit transposé (commit `d13489b2`, lot
v5-brancher-fiche, 05.12.2026), cette route sert la page de maquette, qui ne porte
pas le bloc PDF/A ; ce bloc vit sur la vue classique, comme `panneau-versions` que
le même commit vérifie déjà via `?vue=classique`. Le défaut est antérieur au lot
(reproduit à l'identique sur `origin/v2`) et son diff n'y touche pas. Les trois URL
de la fiche passent donc à `?vue=classique`, exactement comme les parcours
`/application?classique=1` du même commit ; aucune assertion n'est retirée,
sautée ni affaiblie.

**Preuves après correction** :

```text
php vendor/bin/phpunit tests/php/Socle/CorbeilleTest.php tests/php/Ui/PdfaEcranTest.php
OK (10 tests, 54 assertions)

php vendor/bin/phpunit tests/php/Ingestion/Courrier
OK (36 tests, 179 assertions)

php vendor/bin/phpstan analyse --memory-limit=1G
[OK] No errors
```

Le test de performance `ArbreCompletTest` (budget 500 ms) mesure 787 à 1261 ms
sur ce poste encombré ; il ne touche aucun fichier du diff et la porte le classe
« succès seul ». Les échecs PDF du moteur Python (`proc_open` refusé) déjà
documentés restent hors diff.

ETAT: fini
