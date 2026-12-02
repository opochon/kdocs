# Lot « classement fiable » — recette K-GED 0.7.0-rc2

Date : 02-12-2026 · Agent : DeepCode · Trigramme : OPO · Secteur : Classement
Contexte : pack réel de 100 fichiers → 228 documents, 4 documents classés automatiquement sur 120 contrôles.

## Méthode

Chaque point a d'abord reçu un oracle rouge (PHPUnit, corpus synthétique fictif), puis le code, puis le vert.
Base : `gedv2_test` uniquement. Aucun nom de client ni donnée réelle dans le dépôt. Aucun push.

## Points livrés

1. **Émetteur d'en-tête uniquement.** `Regles::lireEmetteur()` ne lit que la première page, zone haute
   (12 lignes non vides) ou pied de page (8 dernières). `Regles::emetteurRessemblePhrase()` refuse verbe,
   ponctuation de phrase, longueur, pronoms et fragments comme « consultation de SA ». Un émetteur vide
   reste préférable à un faux. Oracle : phrases du corps et 24 lignes de corps → `null`.
2. **Aucune validation sans émetteur + date + page.** `Pilote::ranger()` porte une garde indépendante du
   classeur : `a_controler` avec les manques nommés (« émetteur fiable absent ; date fiable absente ou
   invalide »). Oracle : un classeur défectueux qui valide sans métadonnées est refusé.
3. **Dossier neutre.** `DepotFichiers::cheminRangement()` écrit toujours `année/type/émetteur` ; un émetteur
   vide ou douteux donne `Emetteur_a_identifier`. Segment assaini et borné à 100 caractères, métadonnée
   émetteur bornée à 200. Oracle : dossier absent, phrase et nom de 266 caractères.
4. **Règles bornées par l'IA.** Le titre (10 premières lignes) tranche avant le corps ; hors en-tête seuls
   les indices non ambigus comptent. Une divergence règle/IA garde la règle visible mais avec
   `confiance = min(règle, IA)` et `a_controler`. CGV → `Contrat`, courrier d'avocat → `Courrier`,
   relevé bancaire → `Relevé` ; plus de bascule `Décompte`/`Décision`/`Reçu`/`Contrat` par un mot du corps.
   Corpus : `tests/php/Classement/ClassementFiableTest.php`.
5. **Date et montant.** `Regles::dateDocument(texte, type)` : fin de période pour un relevé/décompte
   (« du 01.01.2022 au 17.01.2025 » → `2025-01-17`), date d'émission qualifiée sinon, jamais la première
   date du texte. `Regles::montantTotalTtc()` lit le total TTC (pas le sous-total, pas la TVA) et le classeur
   l'utilise quand le moteur n'a pas de montant.
6. **Référentiel émetteurs.** `Emetteurs::assurer()` inscrit de façon idempotente le nom canonique et la
   variante lue. `Pilote` l'appelle après un rangement automatique validé, `ATraiter` après une validation
   humaine — jamais sous le verrou d'un autre registre (le test de déplacement des droits a révélé puis
   validé l'absence d'interblocage). `AG` et `SA` convergent sous une seule entrée avec variantes.
7. **Document continu.** `Pilote::regrouperDocumentsContinus()` conserve UN document pour un
   jugement/décision/contrat/relevé multi-pages quand toutes les sorties du moteur partagent le même
   émetteur et qu'aucun séparateur explicite n'apparaît ; le PDF source est conservé tel quel. Oracle :
   PDF synthétique de 30 pages à en-tête unique → 1 document (pages `1-30`).
8. **Bureautique.** `Pilote` détecte `.xlsx/.docx/.odt/.txt/...` avant tout appel moteur, copie le fichier
   et crée UN document. `Cmd4Decoupeur` refuse aussi ces extensions par un message nommé. Oracle : `.xlsx`
   avec un moteur piégé → 0 appel, 1 document, 0 erreur.
9. **Nomenclature.** `ClasseurGed` filtre les types sur la nomenclature ACTIVE ; un type absent est remplacé
   par le repli le plus proche et la raison nomme le type manquant. Aucun type inventé en silence.
   La nomenclature livrée ne contient que sept types : à proposer à l'administrateur du fonds —
   `Relevé` (relevé bancaire), `Décompte`, `Décision`, `Police d’assurance`, `Attestation`, `Avis d’impôt`,
   `Courrier`, et `Conditions générales` pour les CGV.

## Mesure finale

`tools/mesure-classement.php <dossier> [--ia] [--json]` rend :

- taux d'auto-classement ;
- documents validés sans émetteur (doit être 0) ;
- documents validés sans date (doit être 0) ;
- dossiers créés depuis une phrase (doit être 0) ;
- documents par fichier d'origine (sur-découpe) ;
- code retour 1 si une violation subsiste.

Modes : `--pieces` (classification réelle, texte par sidecar `.txt`/`.json` ou `pdftotext`) et `--meta`
(détection automatique d'un fonds déjà rangé, lecture seule des `.meta.json`). Oracle :
`tests/php/Classement/MesureClassementTest.php`.

## Preuves exécutées

- `php vendor/bin/phpunit tests/php/Classement` : 195 tests, 785 assertions, vert (1 test ignoré existant).
- `php vendor/bin/phpunit tests/php/Classement/ClassementFiableTest.php` : 17 tests, 47 assertions, vert.
- `php vendor/bin/phpunit tests/php/Ingestion/PiloteTest.php tests/php/Socle/RangementTest.php` : 44 tests, 176 assertions, vert.
- `php tools/banc/mesurer-classement.php classement-regression --ia-simule` : 17/20 validés seuls,
  0 validé faux, 0 type faux, 0 émetteur faux, porte franchie.
- `php tools/banc/mesurer-classement.php classement-bruite --ia-simule` : 54/65 validés seuls (83,1 %),
  0 validé faux, 0 type faux, 0 émetteur faux, porte franchie.
- `php vendor/bin/phpstan analyse --memory-limit=2G` : 0 erreur (niveau 6, baseline vide).

## Porte qualité ECC

- Analyse statique : PHPStan niveau 6, 0 erreur.
- `php-reviewer` : fonctions courtes, `declare(strict_types=1)`, aucun SQL concaténé avec une entrée ;
  le script de mesure est un outil de recette, sans écriture dans le fonds.
- `security-reviewer` : aucune donnée réelle, noms de dossiers assainis, bornage des métadonnées,
  chemins refusant `..` dans le dépôt existant.
- `silent-failure-hunter` : les échecs du référentiel émetteurs sont tracés (`error_log`), les refus de
  découpe sont nommés, le script de mesure sort en erreur sur violation ; aucun `catch` muet ajouté.
- TDD : oracles rouges constatés avant implémentation (voir journal du secteur).

## Restes connus (hors périmètre)

- `powershell -File tools\harness.ps1 -SansBanc` a été lancé plusieurs fois ; la couche 1-unitaire ne
  termine pas. Le blocage a été localisé au test **pré-existant**
  `Parite\FinalCommandesTest::testLAcquittementDesTachesEstReserveAuxAdministrateursEtLeStatutEstUnSse`
  (attente SSE), sans rapport avec le classement. Les couches ciblées ont été rejouées séparément :
  Classement, Ingestion (`PiloteTest`), Socle, Contrats, RecetteMetier, Recherche, Workflows, Sim,
  DepotFileserver, Archivage, ClassesMetadata, Edition, Jonctions, Apercu sont verts.
- Deux échecs d'environnement PDF/A (Ghostscript 10.03 : `output_intent_srgb`) sont antérieurs à ce lot et
  ne concernent pas le classement ; ils restent visibles dans la couche PDF/A du harness, ainsi que
  l'erreur PyMuPDF quand `CMD4_PYTHON` n'est pas configuré dans l'environnement de test.
- La cible métier 50–60 % sur le pack réel dépend de l'ajout des types manquants à la nomenclature de
  l'instance ; ce lot outille la mesure et empêche tout faux positif de validation.

ETAT: bloqué (harness -SansBanc non terminé : test SSE Parite pré-existant ; PDF/A et PyMuPDF hors périmètre)
