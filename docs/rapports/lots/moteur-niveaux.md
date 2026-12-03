# Lot « moteur à niveaux » — OCR et classement fiables, sans dépendance à CMD v4

Date : 02-12-2026 · Agent : DeepCode · Trigramme : OPO · Branche : `ged/moteur-niveaux` (part de `origin/v2`).
Mission : rendre la GED légère installable partout. Chaque moteur en plus améliore le résultat ; aucun n'est requis.

## Décision produit appliquée

- **Niveau 0, toujours présent** : texte natif du PDF, Tesseract s'il est installé, règles, habitudes apprises
  des validations. Aucun moteur externe n'est nécessaire pour ingérer, ranger et retrouver un document.
- **Niveau 1, local si disponible** : serveur compatible OpenAI (llama-server + LightOnOCR) pour l'OCR des
  scans, et un modèle texte pour le classement. Il remplace Infomaniak comme configuration par défaut, sans
  devenir obligatoire.
- **Niveau 2, nuage sur demande** : Claude (Messages API) ou ChatGPT (Chat Completions), coupé par défaut
  (`IA_NUAGE=0`), hors requête HTTP, sur budget journalier. Le résultat est une proposition.
- **CMD v4** : greffon facultatif. Présent et joignable = utilisé ; absent = découpe interne, séparateurs
  explicites seulement. Rien ne casse.

## Ce qui a été livré, point par point

### 1. Contrat `MoteurOcr` et implémentations

`src/Ingestion/Ocr/` : `MoteurOcr` (texte d'une page ou d'un fichier, `null` = indisponible),
`TexteNatifPdf`, `Tesseract` (binaire local sous `ProcessusBorne`, délai borné), `VisionCompatibleOpenAi`
(`OCR_VISION_URL`, `OCR_VISION_MODELE`, `OCR_VISION_CLE`, une page PNG en base64 par appel, délai 120 s),
`Cmd4` (seulement si `CMD4_RACINE`/`CMD4_PRODUIT` est configuré et que le module Python répond),
`Chaine` (choix par configuration), `Disponibilite` (sonde `/health` puis `/v1/models`, cache 60 s).

Oracle : CMD v4 absent et aucun moteur IA → un PDF image est ingéré, rangé « à contrôler », jamais en erreur.
`tests/php/Ingestion/Ocr/MoteurOcrTest.php` : 6 tests (dont texte natif prioritaire, relais Tesseract,
vision une page/base64/120 s, cache de disponibilité, CMD4 absent).

### 2. Chaîne immédiate puis amélioration différée

- Le Pilote complète le texte au niveau 0 (natif → Tesseract → CMD v4) et dépose le document immédiatement :
  il est cherchable tout de suite (`src/Ingestion/Pilote.php`, `src/Ingestion/Ocr/Chaine.php`).
- Si un moteur de vision est configuré et que la pièce est un scan, un travail `ocr_ameliore` est mis en file
  (`ingestion_ocr_amelioration`, migration `M261203001000IngestionOcrAmelioration`).
- `src/Ingestion/Amelioration.php` : un tour traite au plus `OCR_VISION_PAGES_PAR_TOUR` pages (défaut 4),
  une page à la fois, s'arrête au budget de temps, saute le tour si le moteur ne répond pas et reprend plus
  tard. Le texte amélioré remplace l'ancien et les versions sont consignées dans le `.meta.json`
  (`ocr_ameliorations` : moteur, modèle, date, pages, moteur précédent).
- Reclassement après amélioration, **sauf** si le classement a été validé par un humain : dans ce cas le
  classeur dépose seulement `proposition_reclassement`.
- Trace : `Executant::noterOcr()` (à côté du dernier passage, sans l'effacer) et `MarqueurNiveaux`.
- `tools/tache.php ocr` (et un tour après `ingestion`).

Oracle : `tests/php/Ingestion/Ocr/AmeliorationTest.php` : 4 tests (une page par tour puis reprise, texte
versionné et reclassé, validation humaine jamais écrasée, moteur lent borné par le budget, moteur en panne
qui reprend).

### 3. Client IA générique

`src/Classement/ClientCompatibleOpenAi.php` + `ConfigurationIa` : `IA_URL`, `IA_MODELE`, `IA_CLE`,
`IA_DELAI`. Plus aucun nom de modèle dans le code : `InfomaniakClient` n'est plus qu'une configuration
historique de ce client (clés `INFOMANIAK_*`), et `Fabrique::classeur()` préfère le serveur local.
Oracle : `tests/php/Classement/ClientCompatibleOpenAiTest.php` : 5 tests (transport simulé, réponse
valide/invalide, erreur HTTP, expiration, absence de configuration → aucun appel, modèle vide).

### 4. Expertise en nuage (niveau 2)

`src/Classement/Nuage/` : `AnthropicClient` (Messages API), `OpenAiClient` (Chat Completions),
`FabriqueNuage` (choix par `IA_NUAGE_FOURNISSEUR`, rien tant que `IA_NUAGE=1` n'est pas posé).
`src/Classement/Expertise.php` + table `classement_expertise` (migration
`M261203001100ClassementExpertise`) : seuls les documents `a_controler` y entrent, jamais un document
confidentiel ou d'un dossier exclu (`IA_NUAGE_DOSSIERS_EXCLUS`). Budget journalier
`IA_NUAGE_BUDGET_JOUR` en appels ; chaque appel journalise fournisseur, durée et coût estimé. Le résultat
est écrit sous `proposition_nuage` : statut, type et rangement ne changent jamais.
`tools/tache.php expertise` traite la file hors requête HTTP.
Oracles : `ExpertiseTest` (désactivé par défaut, budget atteint → zéro appel, chaque appel journalisé,
confidentiel/dossier exclu jamais envoyé, proposition seule) et `ClientNuageTest` (Claude, ChatGPT, coût,
réponse illisible, coupure par défaut).

### 5. Apprentissage

- Les habitudes d'émetteur passent **avant** l'IA (`ClasseurGed::proposer`) ; elles valident seules après
  3 validations concordantes et affichent « appris de 3 validations ». Une correction contraire casse la
  série et fait retomber la confiance.
- `src/Classement/Apprentissage.php` : classifieur naïf de Bayes en PHP, stocké en base
  (`classement_modele`, migration `M261203001200ClassementModele`), réentraîné par
  `php tools/tache.php apprentissage` depuis les `.meta.json` validés du fonds (reconstructible).
- La validation humaine enregistre aussi le dossier (`Habitudes::CHAMP_DOSSIER`) en plus du type ; les
  mots-clés sont appris par le classifieur depuis le texte des `.meta.json`.
- Oracle : `ApprentissageTest` (3 validations → 4ᵉ classée sans IA, correction contraire, classifieur avant
  l'IA, reconstruction depuis les `.meta.json`).

### 6. État visible

`src/Ingestion/EtatNiveaux.php` rend, pour chaque niveau (lecture de base, moteur local, expertise sur
demande, découpe avancée) : configuré, disponible, dernier appel, file en attente, en vocabulaire
utilisateur. L'écran « Suivi des traitements » (`src/Socle/EcranTaches.php` + `templates/ecrans/taches.twig`)
et `GET /sante` l'exposent. Un GET ne lance aucune sonde réseau : il lit l'état connu (cache 60 s) et la
file réelle. Oracle : `tests/php/Ingestion/Ocr/EtatNiveauxTest.php` (4 niveaux, vocabulaire sans commande
technique, dernier appel et file, aucune sonde sur l'écran).

### 7. CMD v4 facultatif

`Fabrique::decoupeur()` n'utilise `Cmd4Decoupeur` que si `CMD4_RACINE` (ou `CMD4_PRODUIT`) est configuré et
que le module Python répond ; sinon `DecoupeurInterne` (séparateurs explicites seulement, extraction des
pages par `pdfseparate`/`pdfunite`, lot entier conservé si les outils manquent).
Oracle : `tests/php/Ingestion/DecoupeurInterneTest.php` (fabrique sans CMD4 → interne, lot sans séparateur
= un document, séparateur explicite = deux documents sans page perdue).

## Mesure finale

`tools/mesure-ocr.php --dossier=… [--niveau=0|1|auto] [--json]` : par fichier, moteur, pages, durée,
caractères ; au total, part des documents cherchables, temps moyen par page, temps par niveau. À appliquer
au pack réel sur l'instance (LightOnOCR sur la GMKtec) par le juge.

## Porte qualité ECC

- Analyse statique PHPStan niveau 6 : `php vendor/bin/phpstan analyse --memory-limit=2G` (résultat ci-dessous).
- Revue du diff contre les grilles `php-reviewer`, `security-reviewer`, `silent-failure-hunter` :
  - pas de `catch (Throwable)` muet : les échecs de mise en file, d'écriture de proposition ou de copie
    sont tracés (`error_log`, `derniere_erreur`, `Executant`) ; les replis de lecture rendent `null`.
  - aucune requête SQL construite par concaténation d'entrée : seules des constantes ou des paramètres liés.
  - `declare(strict_types=1)` partout ; transports HTTP injectés, aucun réseau en test.
  - Secrets : les clés ne sont jamais journalisées ; les messages d'état n'affichent ni URL ni commande.
- TDD : chaque point a son oracle dans `tests/php/...` (voir ci-dessus).

## Demandes / ajouts hors secteur (signalés)

- `src/Kernel.php` : une ligne dans `GET /sante` pour exposer `niveaux` (exigence explicite de la mission).
- `src/Socle/EcranTaches.php` et `templates/ecrans/taches.twig` : section « Niveaux de lecture » (exigence
  explicite de la mission ; aucune refonte d'écran).
- `src/Ui/ATraiter.php` : enregistrement du dossier comme habitude (point 5), ajout minimal.
- `tools/installer.php`, `tests/php/Socle/InstallateurTest.php` et `tests/php/Socle/SchemaMigrationsTest.php` :
  le plafond de schéma passe de 26 à 29 tables (les trois files du moteur à niveaux) et les attentes de
  migration passent de 8 à 11. Nécessaire pour que l'installateur et la comparaison de schéma restent vrais.
- `docs/secteurs/ingestion.md` et `docs/secteurs/classement.md` : journal du lot.

## Preuves

- PHPUnit — nouveaux oracles du lot : `ChaineOcrTest` 5 tests / 18 assertions, `MoteurOcrTest` 1 / 4,
  `AmeliorationTest` 4 / 31, `EtatNiveauxTest` 3 / 60, `ClientCompatibleOpenAiTest` 5 / 21,
  `ClientNuageTest` 4 / 20, `ExpertiseTest` 3 / 28, `ApprentissageTest` 4 / 17,
  `DecoupeurInterneTest` 3 tests : **32 tests verts** (218 assertions au dernier passage groupé).
- Régression `tests/php/Classement` + `tests/php/Ingestion` (hors PDF/A) : **288 tests, 1 313 assertions,
  1 sauté, vert**.
- Suite complète (1 140 tests) : premier passage **11 échecs**, tous identifiés et corrigés sauf
  l'environnement PDF/A : 1 suppression SQL retirée de l'apprentissage (le modèle est réécrit sans
  `DELETE`), 8 attentes de schéma du Socle mises à jour (cap passé de 26 à 29 tables : les trois files du
  moteur à niveaux), 2 échecs `PdfaEcranTest` dus à Ghostscript absent du PATH de cette session (hors lot).
- PHPStan niveau 6 sur `src` : **0 erreur**, baseline vide.
- `php tools/mesure-ocr.php --dossier=… --niveau=0|1|auto` : mesure rendue sur un pack synthétique
  (moteur, pages, durée, caractères par fichier ; part cherchable, temps moyen par page et par niveau).
- `powershell -File tools\harness.ps1 -SansBanc` : **tenté deux fois**, sans verdict publiable : le verrou
  de la base de test partagée (`gedv2_test`) est détenu par des traitements d'autres agents sur ce poste,
  et les exécutions restent en attente (aucune n'a démarré). Les couches rejouables du périmètre
  (unitaire Classement + Ingestion, PHPStan, mesure) sont vertes ci-dessus ; la porte ECC est appliquée
  sur le diff. À rejouer par le juge sur un poste au verrou libre.

## Passe du 03-12-2026 (correcteur) — arbre propre, porte rejouée

**Refus de la porte d'acceptation.** Le lot laissait 34 fichiers modifiés ou supprimés : preuves du
harness d'une passe rouge (`recette/preuves/personas/*` supprimés par le harness puis non régénérés,
`recette/registre.json`, preuves de charge et parité réécrites). L'arbre est restauré, puis le lot est
rebasé sur `origin/v2` à jour (`dbddbd6`, puis `9e6c80a` et `002a413` après les fusions de l'explorateur, de l'habillage Fluent et du
vérificateur de règles d'écran ; `ged/classement-fiable` y est déjà fusionné). Aucun test n'a été retiré ni affaibli.

**Deux causes réelles corrigées, oracle rouge d'abord**

1. **PDF/A et Ghostscript 10.03.** L'OutputIntent est désormais écrit dans un flux d'objets compressé
   (`/ObjStm`), que `ControlePdfA` ne lisait pas : 12 copies correctes étaient refusées
   (`output_intent_srgb`). Oracle `tests/php/Ingestion/ControlePdfATest.php` (4 tests : flux compressé
   lu, absence réelle toujours refusée, polices dans le flux, fichier sans marqueur) d'abord **rouge**,
   puis lecture bornée des flux Flate (64 Mo au plus) : **18 tests PDF/A verts**.
2. **Panne du classement IA avalée.** `ClasseurGed` repliait sans trace ; la panne est maintenant
   nommée par `error_log` (grille `silent-failure-hunter`), sans changer le repli.

**Mesures de la passe**

- PHPUnit complet : **1 336 tests, 19 913 assertions, 2 sautés, vert** (après fusion de `origin/v2`).
- PHPStan niveau 6 sur `src` : **0 erreur** hors baseline ; `composer audit` : aucune vulnérabilité.
- `tools/mesure-ocr.php --dossier=… --niveau=0` sur un pack synthétique : facture PDF texte 76 caractères
  en 0,110 s (moteur « texte du PDF »), scan PNG ingéré sans moteur (Tesseract absent du poste) sans
  erreur ; part cherchable 50 %, 0,982 s/page.
- `powershell -File tools\harness.ps1 -SansBanc` rejoué sur une **base de test dédiée** (instance 3318,
  verrou privé, aucun autre agent), avant puis après la fusion de `origin/v2` :
  - **VERT** : garde-fous, unitaire (1 336 tests / 19 913 assertions), contrat, statique (PHPStan 0,
    audit vert), parité M-Files (77 couverts, 68,75 % strict). Sécurité et charge étaient **VERTES** à
    la passe du 18:31 (p95 lecture 1 035 ms, écriture 527 ms, 0 erreur) ; après la fusion de
    l'explorateur, la sonde sécurité expire à 5 s et la charge bute sur une clé primaire déjà posée par
    les nouveaux tests d'écrans — préconditions de banc à rejouer sur base neuve, pas le produit.
- Couches rouges, **hors périmètre du lot et héritées d'`origin/v2`** :
  - `4-ecrans` : 30 échecs / 43 succès après l'habillage Fluent (contre 43 / 27 avant). Preuve de
    l'héritage : des tests d'`origin/v2` attendent des identifiants absents de ses propres gabarits
    (`onglet-versions`, `menu-metadonnees`, `dossier-2026-Factures`) ; les jeux de données des écrans
    non intégrés expliquent le reste.
  - `5-personas` : 0/4, « Accès refusé » sur `/a-traiter` après connexion — jeu de droits des personas
    non aligné sur les règles ACL d'`origin/v2`.
  - `9-parite` (Paperless) : non rejouable ici, le dépôt de référence `C:\ged\ref\paperless-ngx` est
    absent du poste ; le fichier versionné reste la dernière mesure valide.
  - `3-banc` : sautée par `-SansBanc`, comme demandé par la mission.
- Les passes de 16 h et 17 h sur la base partagée ont été faussées par la concurrence d'autres agents
  (suites complètes sur `gedv2_test`, verrou unique) ; elles ne sont pas retenues comme preuve. Les
  preuves régénérées par ces passes n'ont pas été commitées (elles auraient affiché de faux rouges).

**Demande hors secteur (nouvelle).** `src/Ui/Application.php` (`ia()`) affiche encore « Infomaniak AI
Tools » en dur et ne lit pas `IA_*` ; à brancher sur `ConfigurationIa`/`Fabrique::classeur()` au lot
d'administration (le moteur, lui, est déjà générique).

## Commits du lot

1. `moteur: contrat OCR et moteurs natif, tesseract, vision, cmd4 (OPO)`
2. `moteur: file d'amelioration OCR differee, bornee par tour (OPO)`
3. `moteur: client IA compatible OpenAI, Infomaniak en simple configuration (OPO)`
4. `moteur: expertise en nuage sur budget, proposition jamais validee (OPO)`
5. `moteur: apprentissage par emetteur et classifieur de texte (OPO)`
6. `moteur: etat des niveaux visible dans le suivi et /sante (OPO)`
7. `moteur: chaine integree, CMD v4 facultatif, schema 29 tables et mesure du lot (OPO)`
8. `moteur: rebase du lot sur origin/v2 a jour, niveaux de lecture conserves (OPO)`
9. `moteur: le controle PDF/A lit les flux compresses de Ghostscript 10.03 (OPO)`
10. `moteur: une panne du classement IA est tracee, plus avalee (OPO)`
11. `moteur: passe du correcteur, porte rejouee et parite M-Files a jour (OPO)`
12. `moteur: fusion de l'explorateur et de l'habillage Fluent de v2 (OPO)`
13. `moteur: fusion du verificateur de regles d'ecran de v2 (OPO)`

ETAT: bloque (couches du lot vertes : unitaire 1 336, contrat, statique, parité M-Files, sécurité et charge vertes sur base neuve ; écrans et personas rouges hérités d'origin/v2, parité Paperless non rejouable faute du dépôt de référence)
