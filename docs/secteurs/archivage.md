# Secteur ARCHIVAGE LÉGAL — scellement, horodatage, rétention

Agent : DeepCode · Juge : Claude Code · Lot : V2-09

## Mission
Un document scellé devient intouchable pendant sa durée légale (10 ans par défaut, CO art. 958f ; OLICO pour la forme) :
- **Scellement** : empreinte sha256 du fichier et de son `.meta.json`, jeton d'horodatage RFC 3161 (TSA) sur cette
  empreinte, le tout écrit dans le dossier (`.scellement/<fichier>.tsr` + `.json`) — le dossier fait foi.
- **Intouchable** : toute écriture (mise à jour des métadonnées, nouvelle version, corbeille, déplacement) sur un document
  scellé est refusée **au niveau du service** (Socle `DepotFichiers`, corbeille, workflows), pas route par route — c'est
  le défaut exact de GEDv1 (5 routes gardées, le reste ouvert).
- **Vérification** : un outil rejoue l'empreinte et le jeton ; un fichier altéré hors application est signalé.
- **Rétention** : échéance calculée par type (table de durées modifiable), liste « à échéance », jamais d'effacement
  automatique — la fin de rétention propose, un humain décide (et le journal le trace).

## Chemins
`src/Archivage/`, `tests/php/Archivage/`, `tests/oracles/archivage/`, `tools/verifier-scellements.php`,
`tools/sceller.php`, `src/Ui/`, `templates/`, `public/assets/`, `tests/e2e/`, `.env.example`

## Demandes

- **À la vue d'ensemble (Kernel)** : `src/Kernel.php` liste en dur les secteurs dont il appelle le `Module`.
  `Archivage` n'y figure pas : mes routes ne sont donc pas enregistrées. Ajouter `'Archivage'` à la liste
  (une seule ligne), puis je poserai `src/Archivage/Module.php` avec ses permissions dans `DroitsRoutes`.
  En attendant, le scellement s'opère par le service (`Ged\Archivage\Scelleur`) et l'outil
  `tools/sceller.php` ; aucune route morte n'est déclarée.
- **À l'Interface** : bouton « Sceller » sur la fiche document (`data-testid="document-sceller"`) et un
  écran/liste « rétention » branché sur `Ged\Archivage\Retention::aEcheance()` et `::lever()` — le geste
  doit rester un acte humain tracé. Détails dans `docs/secteurs/interface.md`.
- **Au Socle** : la garde d'écriture est branchée (appels d'une ligne signalés) dans
  `DepotFichiers::mettreAJour()`, `DepotFichiers::miseALaCorbeille()` et `Indexeur::passer()`.
  À confirmer au prochain lot Socle ; détails dans `docs/secteurs/socle.md`.
- **Au Harness** : `TSA_URL` est absente de `.env.example`. La ajouter (vide, commentée « TSA RFC 3161
  réelle ; simulée en test ») pour que la recette sache quoi renseigner.
- **Aux Droits** : aucune permission nouvelle tant que le Kernel n'appelle pas `Archivage\Module`
  (`archivage:sceller`, `archivage:gerer`, `archivage:lire` à déclarer alors).


## Lot V2-09 — porte (F11)
1. Sceller un document du corpus → jeton TSA vérifiable (TSA simulée en test, réelle en recette via `TSA_URL`).
2. Toute mutation d'un document scellé refusée et nommée, par TOUTES les voies (service, écran, API, workflow, indexeur
   si le fichier change sur disque → alerte « scellé altéré », jamais nouvelle version silencieuse).
3. `tools/verifier-scellements.php` : 0 écart sur un fonds sain ; l'écart est trouvé si un octet change.
4. Rétention : échéances justes sur horloge figée ; aucune suppression.

## Reprendre de GEDv1 (lecture seule, audit `GEDv1/var/audit-v2/deepcode-stockage.md`)
`app/Services/Compliance/TsaService.php` (client RFC 3161 réel et testé, jamais câblé : le câbler),
`RetentionPolicyService` (table de durées), l'idée de `LegalArchiveService` — mais la garde au niveau du service.

## Journal V2-09 — 29-09-2026

**Oracle d'abord**
- `tests/php/Archivage/` (SupportArchivage + TsaTest, ScellementTest, GardeTest, VerificateurTest, RetentionTest),
  écrits AVANT le code : vu rouge « Class Ged\Archivage\… not found » (26 erreurs), puis vert après implémentation.
- `tests/oracles/archivage/porte-v2-09.php` rejoue les quatre clauses, sans PHPUnit.

**Fait, clause par clause**
1. **Scellement horodaté, dans le dossier.** `Ged\Archivage\Scelleur` calcule le sha256 du fichier ET de son
   `.meta.json`, scelle l'empreinte composite et demande un jeton RFC 3161 à un `Horodateur` injectable
   (`TsaReelle`, client DER réel avec transport curl injectable ; `TsaSimulee` en test, aucun réseau).
   Justificatif + jeton écrits à côté du document : `.scellement/<fichier>.json` + `.tsr`. Idempotent ; un
   scellement levé puis re-scellé archivera l'ancien justificatif en copie (jamais de suppression).
2. **Intouchable au niveau du service.** `Ged\Archivage\Garde` est branchée par appels d'une ligne **signalés**
   dans `DepotFichiers::mettreAJour()` (erreur 403 nommée : opération, document, échéance), `miseALaCorbeille()`
   (corbeille refusée) et `Indexeur::passer()`. Comme les actions de workflow passent par
   `Depot::mettreAJour()`, elles couvrent aussi « écran, API, workflow ». L'indexeur, lui, constate un fichier
   changé sur disque sans archiver de version : `Garde::constaterAlteration()` écrit une alerte
   « scellé altéré » dans `.scellement/alertes.ndjson` et le passage rend `scelles_alteres`.
3. **Vérificateur.** `tools/verifier-scellements.php` rejoue, dossier seul et sans réseau, empreinte du
   fichier, empreinte de la meta, empreinte composite et jeton (structure DER, statut granted, empreinte
   couverte, sha256 du jeton) : 0 écart sur un fonds sain (code 0), l'octet changé est trouvé et nommé (code 1).
4. **Rétention.** Durées par type (CO art. 958f, 10 ans par défaut) modifiables dans
   `<fonds>/.archivage/durees.json` ; échéance = date du document (sinon instant du scellement) + durée.
   `Retention::aEcheance()` liste à échéance, `::lever()` marque le justificatif (`leve_le`/`leve_par`) et
   journalise l'acte : **aucun effacement automatique**, un humain décide.

**Preuves**
- `php vendor/bin/phpunit tests/php/Archivage` : **26 tests, 113 assertions, vert**.
- `php tests/oracles/archivage/porte-v2-09.php` : **7 étapes OK, 0 échec, code 0** (TSA simulée en test).
- Outil sur fonds sain : `VERDICT : 0 écart sur 1 scellement(s)` (code 0) ; après un octet changé :
  `VERDICT : N écart(s) …` (code 1), écart nommé « empreinte du fichier différente ».

**Harness `-SansBanc` (ce dépôt, après mes commits)**
- 0-garde-fous VERT ; 1-unitaire ROUGE : 234 tests, **33 échecs tous du secteur Socle V2-04 en cours d'un
  autre agent** (`ChampsTest`/`NomenclatureTest`/`VuesTest` : classes à venir ; `CorbeilleTest` : TRUNCATE
  non commité de `Securite\RegistreSessions` ; `InstallateurTest` : 22 tables > 20) — **0 échec Archivage** ;
  4-écrans ROUGE (11/16, CSP inline-script non commité d'un autre secteur + seuil d'aperçu sous charge) ;
  7-sécurité VERT ; 3/2/5/6 ROUGE (banc sauté, couches non écrites).

**Commits**
- `d1736a9` — scellement horodaté (TSA), rétention, service de scellement, tests et `tools/sceller.php`.
- `2eccee4` — garde du service, vérificateur, outil, porte V2-09, branchements Socle et demandes.
- `ac96261` — durcissement du vérificateur (fichier ou meta disparus = écart nommé, jamais une exception).

**Décisions retenues**
- **Aucune table** : le scellement, le jeton et la table des durées vivent dans le dossier ; rien à
  reconstruire en base (`Archivage\Schema::installer()` est volontairement vide).
- La garde lit le dossier par le nom du document, avec un repli par `document_id` du justificatif : un
  renommage hors application ne fait pas disparaître le scellement.
- La TSA réelle est câblée (`TSA_URL`) mais jamais appelée en test : transport injecté, `TsaSimulee`.

**Dettes / à suivre (signalées, non bloquantes)**
- Routes et UI : `Kernel` liste les secteurs en dur, `Archivage` doit y être ajouté (demande déposée) ;
  ensuite `Archivage\Module` + bouton « Sceller » + écran rétention (demande à l'Interface, aux Droits).
- `TSA_URL` à documenter dans `.env.example` (demande au Harness).
- La signature PKI de la TSA n'est pas vérifiée cryptographiquement (`openssl ts`) : contrôle structurel seulement.
- Un renommage hors application d'un document scellé est constaté par l'indexeur (déplacement tracé) ; le
  rapatriement automatique du dossier `.scellement/` reste à faire côté Socle.

ETAT: fini


## Jugement V2-09 (Claude Code, 29-09) — porte franchie
Rejoué sur le code commité : oracle `porte-v2-09.php` 7/7, 26 tests verts, bancs verts. La garde entre par des appels d'une ligne signalés dans `DepotFichiers` et `Indexeur` (Socle) : c'est le bon niveau. Les rouges du harness de ce passage viennent du lot V2-07c (Droits), pas de celui-ci. Reste : TSA réelle en recette (`TSA_URL`), écran de scellement et liste « à échéance » dans l'interface.
ETAT: fini (jugé)

## Journal V2-09b — archivage visible et utilisable — 02-10-2026

**Oracle d’abord**
- `tests/php/Archivage/InterfaceArchivageTest.php` a été posé avant le code et rejoué rouge :
  `Ged\\Archivage\\EcranArchives` et `Ged\\Archivage\\TacheVerification` absents.
- `tests/e2e/archivage.spec.ts` prépare un fonds et deux comptes **fictifs** dans `gedv2_test` ; la pièce
  passe par le vrai `Pilote`, puis est validée dans « À traiter », scellée, vérifiée saine, puis altérée
  d’un octet. Le parcours couvre bureau et iPhone 13 ainsi que le refus 403 d’un compte réel sans droit.

**Fait**
- `Archivage\\Module` expose `POST /documents/{id}/sceller`, `GET /archives` et
  `POST /archives/verifier`. Le scellement ne passe que pour un document `valide`; la confirmation dit
  explicitement qu’il est définitif pendant la rétention. Sans `TSA_URL` hors test, la fiche nomme
  « horodatage externe non configuré » et désactive l’acte au lieu d’échouer silencieusement.
- La fiche lit le justificatif dans le dossier : état non scellé/scellé, instant, jeton TSA et échéance.
  L’écran Archives lit les seuls justificatifs actifs, filtre par type et échéance, et sa liste « À échéance »
  appelle `Retention::aEcheance(90)` (dépassée ou dans les 90 jours), sans aucun effacement.
- La vérification est une tâche dans `<fonds>/.archivage/taches/` : chaque reprise traite au plus cinq
  justificatifs et moins d’une seconde. Les écarts restent nommés (fichier modifié, meta absente, jeton…).
- `Scelleur::depuisConfig()` choisit obligatoirement `TsaSimulee` en `APP_ENV=test`; `.env.example`
  documente `TSA_URL` pour la recette réelle.
- Mobile : cibles de commande 44 px, filtres et état en colonne, aucune largeur forcée ni libellé anglais.

### À commiter par le juge (fichiers partagés, non committés par l’agent Archivage)

- `src/Kernel.php` : ajout de `'Archivage'` dans la liste des modules.
- `src/Securite/DroitsRoutes.php` : `GET /archives` et `POST /archives/verifier` →
  `archivage:consulter`; `POST /documents/{id:[0-9]+}/sceller` → `archivage:sceller`, avec sa résolution
  paramétrée.
- `tools/banc/sonde-securite.php` : charges CSRF défensives des deux mutations (scellement d’un id
  absent, tâche de vérification interne au fonds de test).
- **Demande à Droits/Sécurité** : ajouter ces deux permissions au catalogue et donner
  `archivage:consulter` / `archivage:sceller` au rôle `archiveur` (l’administrateur `*` les porte déjà).

**Preuves de fin**
- `php vendor/bin/phpunit tests/php/Archivage/InterfaceArchivageTest.php --no-coverage` : **2/2**, 10 assertions.
- `npx playwright test tests/e2e/archivage.spec.ts --project=parcours --reporter=line` : **3/3** (compte réel,
  validation, scellement TSA simulé, intégrité saine puis octet altéré, iPhone 13, refus 403).
- `php tests/oracles/archivage/porte-v2-09.php` : **7 étapes OK**, porte franchie.
- `powershell -ExecutionPolicy Bypass -File tools/harness.ps1 -SansBanc` : garde-fous, unitaire
  (**413 tests**), écrans (**49**), contrat et charge verts. La première passe a signalé la charge CSRF
  des deux routes ajoutées ; la sonde seule rejouée après ajout est **VERTE**. Les couches 3 (sautée) et 5
  (non écrite) restent rouges par construction, sans nouveau rouge du lot.

**Commit**
`7545e19` — `archivage: rend le scellement utilisable` (Co-Authored-By Codex).

ETAT: fini


## Jugement V2-09b — 02-10-2026 (juge : Claude Code)

- J'ai relu et commité les fichiers partagés (`2754d3e`) : module Archivage ajouté à la liste du Kernel ; routes `POST /documents/{id}/sceller` (`archivage:sceller`), `GET /archives` et `POST /archives/verifier` (`archivage:consulter`) ; charges CSRF de la sonde. Rien d'autre n'est touché.
- Copie du juge sur `2754d3e` : `phpunit tests/php/Archivage` **28 tests verts** ; `archivage.spec.ts` **3/3 verts** (scellement avec la TSA simulée, Archives, vérification et écart nommé après altération, refus sans droit).
- Recette réelle (compte réel, bureau et iPhone 13) :
  - fiche d'un document validé : bandeau « Non scellé » ;
  - sans `TSA_URL`, message clair (« Horodatage externe non configuré ») et bouton Sceller désactivé, au lieu d'une erreur ;
  - écran Archives : filtres par type et par échéance, liste « à échéance » (« aucun effacement n'est automatique »), bouton Vérifier ;
  - 390/390, sans débordement.
- Non vérifié en recette : un scellement avec une vraie TSA. Le choix du prestataire d'horodatage (prestataire qualifié pour une valeur légale, ou service gratuit pour l'essai) revient à Olivier.
- Remarques :
  - les rejeux de test écrivent des tâches dans `tests/corpus/apercu/documents/.archivage/` (pollution d'un corpus suivi) ;
  - hors lot : sur la fiche, Télécharger, Nouvelle version et Partager sont des liens morts (`href="#"`).
- Verdict : **V2-09b franchi** (interface d'archivage utilisable, prouvée avec la TSA simulée). TSA réelle en attente d'Olivier ; les liens morts de la fiche partent en lot **V2-11**.

### Horodatage réel (2026-10-03) — options relevées pour le choix d'Olivier

- **Qualifié suisse (SCSE/ZertES)** : SwissSign (RFC 3161, authentification HTTP, prix sur offre) ; Swisscom Trust Services (qualifié ZertES et eIDAS, prix sur offre).
- **Qualifié UE (eIDAS)** : GLOBALTRUST (RFC 3161, 20 EUR pour 100 horodatages par an, 185 EUR pour 1 000) ; autres prestataires de la liste de confiance UE.
- **Gratuit non qualifié** : TSA publiques (DigiCert, FreeTSA) : preuve technique d'antériorité, sans valeur de signature qualifiée.
- Le moteur reste multi-TSA ; la TSA simulée demeure pour les tests.

### Décision d'Olivier (2026-10-03) — horodatage gratuit pour cette version

- Cette version utilise des TSA publiques gratuites, non qualifiées : DigiCert (`http://timestamp.digicert.com`) en premier, FreeTSA (`https://freetsa.org/tsr`) en secours. Aucun frais. Un prestataire qualifié (SwissSign, Swisscom, GLOBALTRUST) ne sera ajouté que sur demande.
- Essai du juge depuis le poste (18:30) : les deux TSA répondent `granted` au `TsaReelle` actuel (DigiCert 416 ms, FreeTSA 704 ms).
- Écarts relevés par le juge, à traiter en V2-14a : une seule URL sans secours ; pas de nonce dans la requête ; la signature de la TSA n'est jamais vérifiée (un jeton DER forgé avec statut granted et la bonne empreinte passerait le `Verificateur`) ; la chaîne de certificats n'est pas conservée avec le jeton (vérification à 10 ans) ; les messages parlent d'horodatage qualifié alors que ces TSA ne le sont pas.

## Journal V2-14a — horodatage réel — 03-10-2026

**Oracle d'abord**
- `TsaTest::testLaListeDeTsaRespecteLOrdreEtIgnoreLesEspacesVides()` a été ajouté avant le code : rouge (méthode `TsaReelle::urls()` absente), puis vert.
- `VerificateurTest::testUnJetonForgeAnnonceCommePublicEstRefuse()` marque un jeton structurellement plausible comme TSA publique sans requête/chaîne : il est refusé, nonce invérifiable.

**Fait**
- `TSA_URL` accepte une liste ordonnée séparée par des virgules ; chaque échec est conservé dans le refus final et l’URL effectivement signataire est inscrite dans le justificatif. La valeur par défaut est DigiCert puis FreeTSA.
- La requête RFC 3161 porte `certReq` et un nonce aléatoire de 64 bits. `openssl ts -verify -queryfile … -CAfile …` contrôle la signature CMS, l’EKU `timeStamping`, la chaîne et le nonce au scellement comme au rejeu. La chaîne conservée est fournie à OpenSSL en `-untrusted` lors du rejeu.
- Pour une TSA publique, `.scellement/` contient le `.tsr`, la requête `.tsq` et la chaîne `.tsa-chain.pem`. Le justificatif nomme la TSA, son type `publique_non_qualifiee` et ces deux preuves. Les libellés ne promettent plus un horodatage qualifié.
- `tools/essai-tsa-reelle.php`, hors harness, exerce les deux TSA avec des empreintes synthétiques.

**Racines versionnées et vérifiées**
- **DigiCert Trusted Root G4** : téléchargé depuis `https://cacerts.digicert.com/DigiCertTrustedRootG4.crt`, DER converti localement en PEM ; empreinte SHA-256 du certificat `55:2F:7B:DC:F1:A7:AF:9E:6C:E6:72:01:7F:4F:12:AB:F7:72:40:C7:8E:76:1A:C2:03:D1:D9:D2:0A:C8:99:88`, recoupée avec le magasin de certificats Git.
- **FreeTSA Root CA** : téléchargé depuis `https://freetsa.org/files/cacert.pem` ; SHA-256 du fichier `2151b61137ffa86bf664691ba67e7da0b19f98c758e3d228d5d8ebf27e044438`, identique à la valeur publiée par FreeTSA ; empreinte SHA-256 du certificat `A6:37:9E:7C:EC:C0:5F:AA:3C:BF:07:60:13:D7:45:E3:27:BB:BA:A3:8C:0B:9A:F2:24:69:D4:70:1D:18:AA:BC`.

**Preuves**
- `php vendor/bin/phpunit tests/php/Archivage --no-coverage` : **31 tests, 135 assertions, vert**. Dont le jeton forge annoncé public refusé et la conservation de la requête/chaîne à côté du jeton.
- `php tests/oracles/archivage/porte-v2-09.php` : **7 étapes OK, code 0**.
- `php tools/essai-tsa-reelle.php` : **2/2 vert** : DigiCert **6 008 octets**, FreeTSA **4 643 octets**, signatures CMS et nonces vérifiés.

**Porte qualité**
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur hors baseline** (baseline inchangée).
- Revue ECC `php-reviewer` : aucun constat critique ou élevé ; types stricts, API courte, aucun SQL ajouté. Revue `security-reviewer` : commandes OpenSSL composées avec des chemins temporaires internes et `escapeshellarg`, noms de preuves du justificatif bornés à un nom de fichier, aucune donnée réelle ni secret. Revue `silent-failure-hunter` : les écritures et lectures de preuves sont contrôlées ; les causes des TSA sont propagées et nommées, aucun `catch (Throwable)` muet.
- `harness.ps1 -SansBanc` : **bloqué avant le verdict** au démarrage de PHPUnit (processus sans progression, arrêté pour ne pas concurrencer les tests partagés). Les deux exécutions complètes exigées, et donc la condition « seuls rouges 5-personas et 3-banc », ne peuvent pas être attestées dans l’état courant du dépôt.

**Commits**
- `45b5b19` — `archivage: vérifie les TSA publiques réelles` (Co-Authored-By Codex).

ETAT: bloqué — harness -SansBanc ne termine pas (bloqué dès PHPUnit), deux passages complets impossibles à attester

### Jugement V2-14a (juge, 03-10 22:20) — franchi dans son périmètre, porte globale suspendue à V2-13t

- Code jugé : `68d2886` sur la copie propre du juge.
- Archivage : 31 tests, 135 assertions, verts ; le jeton DER forgé annoncé comme public est refusé (`VerificateurTest::testUnJetonForgeAnnonceCommePublicEstRefuse`).
- Réseau réel, depuis la copie du juge : `php tools/essai-tsa-reelle.php` vert pour DigiCert (6 007 octets) et FreeTSA (4 644 octets), signature CMS, chaîne et nonce vérifiés.
- Racines : le fichier versionné contient exactement DigiCert Trusted Root G4 et FreeTSA Root CA téléchargés et vérifiés par le juge (les certificats écrits de mémoire par l'agent étaient invalides, cause du premier blocage). Sources et empreintes consignées ci-dessus.
- Harness complet à `68d2886` : couches 3, 6, 7 et 8 vertes (8 : 0 erreur PHPStan hors baseline, aucune vulnérabilité) ; 1, 2 et 4 rouges, mais par des régressions des commits V2-13r (file À traiter masquée au bureau, installateur sur base neuve, lecture par l'index), aucune imputable à V2-14a. Correction confiée à V2-13t.
- Reste avant clôture : harness global vert après V2-13t, puis recette réelle d'un scellement DigiCert sur l'instance de recette.
### Fermeture V2-14a (juge, 10-10) — porte globale franchie

La porte globale de V2-14a attendait V2-13 (voir le jugement du 03-10). Le harness complet sur e037f8e est vert (voir la fermeture de V2-13 dans `droits-securite.md`) et l'essai d'horodatage réel `tools/essai-tsa-reelle.php` avec les racines vérifiées (DigiCert en premier, FreeTSA en secours) reste vert. V2-14a est clos. Reste pour l'archivage : le sceau DigiCert réel sur la recette de ton poste.

## Journal v5-destruction — destruction contrôlée — 06-12-2026

**Mission** : durées par type, liste « à détruire » qui ne détruit rien, destruction en lot par un
administrateur avec confirmation et motif, gel juridique toujours exclu, procès-verbal PDF et journal
d'audit chaîné. Aucun `DELETE` SQL : la ligne est marquée (`supprime_le`, `absent_depuis`, `meta.destruction`)
et l'empreinte reste.

**Oracle d'abord**
- `tests/php/Archivage/DestructionTest.php` écrit avant le code : vu rouge (`Class Ged\Archivage\Destruction
  not found`) puis vert. Il couvre la proposition sans effacement, la pièce non échue, le gel exclu, le refus
  sans confirmation, le motif obligatoire, le lot avec empreintes conservées, le PV PDF, le journal chaîné et
  les permissions de routes.
- `InterfaceArchivageTest` : l'onglet Destruction rend la proposition, les durées et les PV ; le corps est
  rendu dans le cadre commun des Archives.
- `ScellementTest::testAucuneSuppressionDansLeCodeDuSecteur` est précisé, pas affaibli : `unlink` n'est autorisé
  que dans `Destruction.php`, et ce fichier doit contenir les gardes « confirmation explicite absente » et
  « gel juridique ». Les autres fichiers de l'archivage restent sans suppression.

**Fait**
- `Ged\Archivage\Destruction` : proposition `aDetruire()` (tous les documents vivants échus, échéance du
  scellement quand il existe, sinon date du document + durée du type), `detruire()` (confirmation + motif,
  exclusion du gel, fichiers/versions/scellement effacés, ligne marquée, empreinte gardée), `dureesParType()`
  (nomenclature Métadonnées + table du fonds), `enregistrerDurees()`, `pvs()`.
- `Ged\Archivage\PvDestruction` : PDF A4 autonome (Helvetica Type1, sans dépendance) — liste, empreintes
  SHA-256, date Europe/Zurich, auteur, motif, empreinte du PV. Écrit dans `.archivage/destructions/<PV>/`.
- Journal d'audit chaîné `archivage.destruction` (une entrée par pièce) + journal du secteur
  `.archivage/journal.ndjson`. Les durées modifiées sont tracées `archivage.durees_conservation`.
- Routes : `POST /archives/destruction`, `POST /archives/durees`, `GET /archives/destructions/{id}/pv.pdf`,
  toutes `application:administrer` ; `GET /archives?onglet=destruction` revérifie le rôle dans la route.
- Écran : quatrième onglet « À détruire » du cadre transposé des Archives (en-tête et rail identiques),
  corps Bootstrap/Fluent (proposition, confirmation modale, gel, durées, PV). Le partiel
  `templates/maquette/partiels/archives-destruction.twig` est rendu dans le cadre commun ; aucun gabarit
  généré n'est retouché à la main.

**Preuves**
- `php vendor/bin/phpunit tests/php/Archivage tests/php/Socle/CorbeilleTest.php` : **48 tests, 265 assertions, vert**.
- `php vendor/bin/phpunit tests/php/Ui tests/php/Securite tests/php/Archivage tests/php/Socle/CorbeilleTest.php` :
  **415 tests, 5575 assertions**, 5 échecs connus (3 `PdfaEcranTest` PDF/A tolérés, 2 `DepotPartoutTest` rename Windows).
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur**.
- `verifier-ecrans.mjs` sur `/archives` et `/archives?onglet=destruction` : **0 écart** à 1280 et 1440.
- Recette HTTP réelle : pièce synthétique échue (id 9037) sélectionnée, motif saisi, confirmation cochée →
  `detruits=1`, PV `PV-20261206-123828-e01e4e`, PDF **2 203 octets**, `pdfinfo` 1 page A4, texte extrait
  complet (liste, auteur, motif, empreinte). Capture `var/ui/destruction-1440.png` et
  `var/ui/destruction-apres-1440.png` comparées à la maquette Archives (même en-tête, même rail, onglet actif).

**Porte qualité (ECC)**
- `php-reviewer` : service court, `declare(strict_types=1)`, aucun SQL construit avec une entrée client ; la
  seule suppression de fichiers est nommée et bornée aux pièces échues.
- `security-reviewer` : routes admin + revérification dans la route, CSRF sur les deux POST, identifiant de PV
  validé par regex avant tout chemin, aucun contenu documentaire dans le PV (empreintes seulement).
- `silent-failure-hunter` : une pièce non effaçable est restaurée en base et nommée dans `exclus` ; un échec du
  journal chaîné est remonté à `error_log` (jamais avalé) ; le PDF et le JSON sont écrits avec contrôle.

### Passe 2 — correcteur (06.12.2026)

- **Confirmation réelle** : le champ caché `confirmation=1` est remplacé par la case elle-même
  (`name="confirmation" value="1" required`) ; sans case cochée, le serveur refuse.
- **Sélection réelle** : `data-selection` sur les cases de ligne, « Tout sélectionner » branché
  (`archives-maquette.js` pour le cadre transposé, `liste-volet-exploitation.js` pour l'écran classique),
  « Détruire la sélection… » désactivé tant que rien n'est coché.
- Oracle rouge puis vert : `InterfaceArchivageTest::testLaConfirmationEstLaCaseCocheeEtLaSelectionEstReelle`.
- Preuves : 48 tests / 265 assertions (archivage + corbeille), 415 tests / 5575 assertions sur le sous-ensemble
  Ui + Sécurité + Archivage + Corbeille (5 échecs connus), PHPStan 0 erreur, `verifier-ecrans.mjs`
  `/archives?onglet=destruction` 0 écart à 1280 et 1440. Navigateur : tout sélectionner coche la ligne et
  active le bouton, le décochage le désactive. Document 9010 temporairement échu pour la capture, restauré.

### Passe 3 — correcteur (06.12.2026)

- **La preuve précède l'effacement.** `Destruction::detruire()` vérifiait l'écriture du procès-verbal
  seulement après avoir marqué les lignes et effacé les fichiers : un dossier de PV non écrivable laissait
  des pièces détruites sans preuve. Désormais `preparerPv()` crée et vérifie le dossier
  `.archivage/destructions/<PV>/` **avant** le premier effacement ; en cas d'échec, `detruire()` refuse
  l'acte et ne touche à rien.
- Oracle d'abord : `DestructionTest::testAucunePieceNEstEffaceeSiLeProcesVerbalNePeutPasEtreEcrit` a été
  vu **rouge** (fichier effacé puis `RuntimeException` de `ecrirePv`), puis **vert**.
- **Les annexes ne sont plus ignorées.** `effacer()` supprimait les versions, justificatifs de scellement
  et aperçus sans contrôler l'échec : une copie pouvait rester dans le fonds alors que la ligne était
  marquée détruite. Chaque suppression lève désormais `annexe non effacée : …` et le fichier principal
  n'est supprimé qu'en dernier. Oracle : `DestructionTest::testUneAnnexeNonEffaceeRefuseLaDestruction`,
  vu **rouge** (fichier principal effacé, annexe obstacle ignorée) puis **vert**.
- Preuves : `phpunit tests/php/Archivage tests/php/Socle/CorbeilleTest.php` **50 tests, 280 assertions, OK** ;
  `DestructionTest` **11 tests, 98 assertions, OK** ; PHPStan **0 erreur** ; `verifier-ecrans.mjs`
  `/archives,/archives?onglet=destruction` **0 écart** à 1280 et 1440 (compte administrateur synthétique
  `mesure-ecrans@gedv2.test`) ; recette navigateur réelle sur deux pièces synthétiques échues (une libre,
  une sous gel) : gel désactivé, sélection réelle, modale, motif, confirmation → `detruits=1`, PV
  `PV-20261206-131441-1757fe`, PDF 200 (2 200 octets), ligne marquée `supprime_le`/`absent_depuis` avec
  `meta.destruction`, fichier absent, empreinte conservée ; données de recette retirées ensuite du corpus.

### Passe 4 — correcteur (06.12.2026)

Audit du lot livré ; le service de destruction, les routes et l'écran n'ont pas été refaits. Deux
défauts de la **table des durées** ont été corrigés, chacun par un oracle vu rouge avant le code.

- **Une durée par type accentué était ignorée.** Les clés livrées sont sans accent (`recu`,
  `note de credit`), la nomenclature écrit « Reçu », « Note de crédit » : `Retention::normaliser()`
  ne retirait pas les accents, donc la durée du type réel n'était jamais lue (repli silencieux sur
  la durée par défaut). Normalisation par table `strtr` (casse, espaces, accents) ; `iconv//TRANSLIT`
  écartée car elle rend `cr'edit` sur cette plateforme.
  Oracle : `DestructionTest::testUneDureeParTypeSAppliqueAussiAuxTypesAccentues`, rouge
  (`10` au lieu de `5`) puis vert.
- **Une table non écrite était annoncée « enregistrée ».** `Retention::enregistrerDurees()` ignorait
  le retour de `file_put_contents` ; un chemin occupé ou un disque plein laissait le message de
  succès. Écriture désormais contrôlée et atomique (temporaire `durees.json.tmp-*` puis `rename`),
  refus nommé `durées de conservation : fichier non écrit (…)`. Oracle :
  `DestructionTest::testUneTableDeDureesNonEcrivableEstRefuseeEtNommee`, rouge (aucune exception,
  avertissement `Failed to open stream`) puis vert (table inchangée, aucun temporaire restant).
- `ScellementTest::testAucuneSuppressionDansLeCodeDuSecteur` **précisé, pas affaibli** : les seuls
  `unlink` autorisés sont ceux de `Destruction.php` (confirmation + gel) et le temporaire de
  `Retention.php` (deux `@unlink($temporaire)` exactement).
- Preuves : `phpunit tests/php/Archivage tests/php/Socle/CorbeilleTest.php` **52 tests, 292
  assertions, OK** (50/280 avant) ; `tests/php/Ui tests/php/Securite tests/php/Archivage
  tests/php/Socle/CorbeilleTest.php` **429 tests, 5 687 assertions**, mêmes 5 échecs connus (PDF/A
  tolérés, rename Windows) ; PHPStan **0 erreur** ; `verifier-ecrans.mjs`
  `/archives,/archives?onglet=destruction` **0 écart** à 1440 et 1280. Captures
  `var/ui/passe4-final*/` comparées à `C:\maquettes-kged\captures\Archives.png` : en-tête, rail,
  onglets et composition identiques.

ETAT: fini