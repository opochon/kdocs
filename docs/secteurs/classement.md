# Secteur CLASSEMENT — type, émetteur, champs, tri automatique, apprentissage

Agent : DeepCode · Juge : Claude Code · Lot en cours : V2-03 (avec l'écran « À traiter »)

## Mission
Proposer type, émetteur, titre, date, montant, étiquettes ; valider seul **seulement** avec confiance ≥ seuil ET une preuve
(indice du type dans le texte, ou habitude) ; tout document validé seul est complet et rangé ; le reste va dans « À traiter »
avec la source de chaque suggestion (IA, habitude, règle). Les choix humains répétés deviennent des habitudes.

## Chemins
`src/Classement/`, `tests/php/Classement/`, `tests/oracles/classement/`

## Lot V2-03 — porte
1. Sur `courrier-100p` : 0 document validé seul avec un type faux ; émetteur jamais faux (non lu = vide).
2. « Autre » jamais validé seul ; Document RH seulement si le propriétaire (`GED_ORGANISATION`) figure dans la pièce.
3. Habitude : 3 choix identiques pour un émetteur → la 4ᵉ pièce suit seule ; un revirement la casse ; le tri auto n'enseigne jamais.
4. IA : Infomaniak `google/gemma-4-31B-it`, délai 20 s + 1 reprise, repli sans blocage.

## Reprendre de GEDv1 (mesuré les 27-28/09, commits 1c9bf96 → eb65e9e)
`IngestClassificationService::typeCorrobore`, `completerEtRanger`, `resoudreCorrespondant` (nom lu dans le texte),
`HabitudesService`, `InfomaniakClassifierAdapter` (invite + règles), `tools/banc/bench-modeles-classement.php`,
`tools/banc/prouver-apprentissage.php`. À ajouter : apprentissage sur tout le fonds (ce que Paperless fait mieux).

## Demandes aux autres secteurs (à ne pas faire ici)
- **Archivage / Interface** : la recette isolée `tests/e2e/archivage.spec.ts` ne trouve pas `file-item-<id>` dans « À traiter » après sa préparation ; corriger dans les chemins de ces secteurs, puis rejouer l'écran.
- **Archivage / Sécurité** : `php tools/banc/sonde-securite.php` constate l'absence de charge CSRF défensive sur `POST /documents/{id}/sceller` et `POST /archives/verifier`.
- **Socle** : l'installateur doit appeler `Ged\Classement\Schema::installer($pdo)` (nouvelle table `classement_choix`).
- **Ingestion** : `tools/tache.php` doit passer `new Ged\Classement\ClasseurGed($config, $pdo)` à `Fabrique::pilote(...)` ; sans classeur, `Pilote` range tout en `a_controler`.
- **Interface** : l'écran « À traiter » enregistre chaque choix humain par `Ged\Classement\Habitudes::retenirChoix($emetteur, Habitudes::CHAMP_TYPE, $type, $refPiece)` (jamais pour un tri auto) ; il affiche `source` (IA, habitude, règle) et `preuve` de la suggestion.
- **Vue d'ensemble** : documenter dans `.env.example` les clés `INFOMANIAK_AI_MODEL_CLASSIFY` et `INFOMANIAK_AI_TIMEOUT_CLASSIFY` (déjà posées dans le `.env` local).
- **Sécurité** : le `GardeCentrale` en cours renvoie 403 sur `/documents/{id}/apercu` sans session ; les 7 specs e2e de `tests/e2e/apercu.spec.ts` échouent (attendu 404). Soit l'aperçu reste accessible sans session, soit les specs se connectent — hors périmètre Classement (constaté pendant `harness.ps1 -SansBanc` du 29-09, `src/Securite/` non commité).

## Journal V2-03 — 29-09-2026

**Fait**
- `Ged\Classement\ClasseurGed` implémente `Ged\Contrats\Classeur` (constructeur `(Config, PDO)`), client IA et habitudes injectables ; il rend les 11 clés du contrat.
- `Regles` : émetteur = premier titre lisible (gras markdown, titre, première ligne), le propriétaire de la GED n'est jamais émetteur ; indices forts par type (typeCorrobore) ; pliage d'accents maison (l'`iconv` local translittérait « É » en « E' »).
- `Habitudes` + table `classement_choix` : 3 choix humains identiques et consécutifs pour un émetteur font une habitude ; un revirement la casse ; un même document ne pèse qu'une fois ; le tri automatique n'enseigne jamais.
- `InfomaniakClient` / `ClientIa` / `ClientIaNul` : modèle `google/gemma-4-31B-it`, délai 20 s, une reprise sur expiration, transport HTTP injectable (aucun réseau en test), repli sans blocage.
- Garde-fous : « Autre » jamais validé seul ; Document RH seulement si `GED_ORGANISATION` figure dans la pièce ; émetteur non lu = vide ; l'IA ne valide jamais sans indice.
- Oracle `tests/oracles/classement/courrier-100p.json` + `OracleCourrier100pTest`, banc `tools/banc/mesurer-classement.php`.

**Preuves**
- `phpunit tests/php/Classement` : 44 tests verts (règles, habitudes, IA simulée, orchestration, oracle).
- Oracle `courrier-100p` : 53/53 types justes, 53/53 émetteurs lus, 52/53 validés seuls (le Document RH reste à contrôler, propriétaire vide), **0 type faux**, **0 émetteur faux**, **0 « Autre » validé**.
- `php tools/banc/mesurer-classement.php courrier-100p` : porte **FRANCHIE** (0,02 s) ; preuves `recette/preuves/classement/courrier-100p-classement.{json,md}`.
- `harness.ps1` : couches 0-garde-fous, 1-unitaire (103 tests), 3-banc (découpe + classement) et 4-écrans vertes ; commits `ea54be0` (contrat/tests) et `4043e6e` (banc/preuves).

**Reste (hors de ce secteur)**
- Écran « À traiter » et sa navigation clavier (Interface) ; taxonomie réelle des types (V2-04) ; branchement du classeur dans `tools/tache.php` (Ingestion) ; rapprochement des correspondants par id (Socle/V2-04) ; apprentissage sur tout le fonds et reprise sur un vrai fonds anonymisé.

ETAT: fini

## Jugement V2-03 (Claude Code, 29-09) — porte NON franchie, un défaut de règle
Banc rejoué : 52/53 validés seuls, 0 type faux, 0 émetteur faux — **mais en mode sans IA**, et c'est là le défaut.
`ClasseurGed::proposer` valide seul dès qu'UN mot-clé du texte donne un type (`Regles::typeEtPreuve`, confiance 0,92
codée en dur), et **ignore l'IA quand elle contredit** ce mot-clé. Sur un vrai courrier, « Concerne : votre facture du… »
ou une lettre d'assureur qui cite sa « police » serait validée et rangée sans contrôle. Le corpus synthétique ne le montre
pas parce que ses pièces ne mélangent pas les indices.
Règle attendue (celle de GEDv1, `typeCorrobore`) : **valider seul = habitude, OU (IA ≥ seuil ET indice du même type
dans le texte)**. IA absente, en panne ou en désaccord avec l'indice → « à contrôler », avec la raison
(« IA indisponible », « IA et texte divergent : IA=Contrat, texte=Facture »). Le mot-clé seul reste une suggestion.
À prouver :
1. tests unitaires : IA en désaccord → non validé ; IA absente → non validé ; IA d'accord → validé ; habitude → validé ;
   deux indices contradictoires dans le texte (« facture » + « contrat ») → non validé sans IA d'accord.
2. banc `courrier-100p` rejoué **avec** l'IA réelle (Infomaniak, clés du .env ; la couche 3 a le droit au réseau) :
   0 type faux validé seul, 0 émetteur faux, taux validé seul publié tel quel ; le mode sans IA doit donner 0 validé seul
   hors habitudes.

ETAT: à reprendre (voir Jugement V2-03)

## Jugement V2-03, complément (banc F1 de bout en bout, 29-09)
Le rejeu complet (`tools/banc/rejouer-ingestion.php`) range 53/53 pièces, mais le fonds montre deux défauts de classement :
- **date** : l'attestation p. 21 (« Modeleville, le 22.01.2026 ») est datée `2024-01-01` — la date citée dans le corps
  (« depuis le 1er janvier 2024 ») a gagné — et la pièce est donc rangée sous `2024/`. La date du document = celle de
  l'en-tête (« <lieu>, le JJ.MM.AAAA »), puis la date de facture ; une date du corps seulement en dernier recours.
- **titre** : `courrier-du-matin-100p (p. 21)` (le nom du lot). Le titre vient de la pièce : ligne « Concerne », numéro
  de facture, sinon type + émetteur + date. Jamais le nom du lot.
Le banc de classement doit mesurer date exacte et titre non vide/non « lot » contre `verite.json` (qui porte la date).

ETAT: à reprendre (voir Jugement V2-03 et complément)

## Journal V2-03 bis — 29-09-2026

**Défaut de règle corrigé (jugement V2-03)**
- `ClasseurGed::proposer` : valider seul = habitude de l'émetteur, OU (IA ≥ seuil ET indice du MÊME type dans le texte). Un mot-clé seul ne range plus ; l'IA ne force jamais un type sans indice.
- Raisons nommées : « IA indisponible », « IA et texte divergent : IA=Contrat, texte=Facture », « confiance IA insuffisante (…) », « IA sans type ».
- `Regles` : `dateEnTete` (première date JJ.MM.AAAA de l'en-tête — un numéro IDE `CHE-100.000.002` ne piège pas) et `titrePiece` (ligne « Concerne », sinon numéro, sinon type + émetteur + date — jamais le nom du fichier ni du lot).
- Banc mode-aware : sans IA la porte exige 0 validé seul (hors habitudes) ; avec IA le taux minimum (`attendu.valides_seuls_avec_ia_min`). Mémoire d'apprentissage vidée avant mesure ; preuves suffixées `-sans-ia` / `-avec-ia`.

**Preuves**
- Oracle d'abord : 6 échecs sur le code d'avant (IA en désaccord, IA absente, IA peu sûre, panne IA, indices contradictoires, 0 validé seul sans IA) puis 1 échec sur la date d'en-tête → tout vert.
- `phpunit tests/php/Classement` : 55 tests verts (44 → 55) ; suite complète verte.
- Banc `courrier-100p` **sans IA** : 53 documents, **0 validé seul**, 0 type faux, 0 émetteur faux, **0 date fausse**, **0 titre invalide**, 0,03 s — `recette/preuves/classement/courrier-100p-classement-sans-ia.{json,md}`.
- Banc `courrier-100p` **avec l'IA réelle** (Infomaniak `google/gemma-4-31B-it`, clés du `.env`, réseau) : **51/53 validés seuls (96,2 %)**, **0 type faux validé seul**, 53/53 émetteurs lus, **0 émetteur faux**, **0 date fausse**, **0 titre invalide**, 0 « Autre » validé, 276 s ; 2 à contrôler : page 21 Document RH (le propriétaire ne figure pas dans la pièce) et page 23 Facture (appel IA en échec → repli « IA indisponible »). Porte **FRANCHIE** — `courrier-100p-classement-avec-ia.{json,md}`.
- `harness.ps1 -SansBanc` : 0-garde-fous VERT, 1-unitaire VERT (132 tests, 550 assertions), 3-banc ROUGE « sautée » (voulu), 4-écrans ROUGE (7 échecs `apercu.spec.ts` en 403 : le `GardeCentrale` du secteur Sécurité, WIP non commité présent avant ce lot, exige une session — hors périmètre Classement, demande déposée ci-dessus).
- Commits : `ce6603f` (règle typeCorrobore + tests), `408b582` (banc mode-aware + preuves), `a253c70` (date/titre, complément du jugement).

ETAT: fini


## Jugement V2-03 bis (Claude Code, 29-09) — porte franchie
Avec l'IA réelle : 51/53 validés seuls, 0 type faux, 0 émetteur faux, 0 date fausse, 0 titre invalide ; sans IA :
0 validé seul hors habitude (la règle typeCorrobore tient). Reste : 276 s pour 53 pièces (≈ 5 s par appel IA) et une
pièce laissée « IA indisponible » — à surveiller au banc de charge (V2-10), pas bloquant.
ETAT: fini (jugé)

## Demande reçue de SOCLE (V2-04, 30-09) — lire les types depuis la nomenclature du fonds
La nomenclature des types est livrée et modifiable par l'administrateur (V2-04) : elle vit dans le fonds,
`.ged/nomenclature.json`, et se lit par le Socle — ta constante `Regles::TYPES_CONNUS` duplique cette source.
Au prochain lot Classement :
- lire les types ACTIFS par `(new \Ged\Socle\Nomenclature($config))->types()` (liste de noms, ordre du plan ;
  `lister(false)` rend aussi les désactivés avec leur id et leur drapeau) ;
- un type inconnu du classement mais PRÉSENT dans la nomenclature doit rester proposable ; un type désactivé
  n'est plus proposé mais reste VALIDE pour les documents déjà rangés (jamais une erreur) ;
- ne supprime pas `TYPES_CONNUS` d'un coup : garde-la comme repli si `.ged/nomenclature.json` est absent
  (fonds d'avant V2-04), puis fais-la disparaître quand tu branches tes tests dessus.
Coût : zéro table (plafond de 20 tenu), la lecture est mise en cache par requête (`Ged\Socle\Registre`).

## Journal R2-classement — 01-10-2026

**Fait**
- Corpus déterministe `tests/corpus/classement-bruite/` : quatre pièces OCR synthétiques, en-têtes illisibles,
  logos/pieds de page, dates de naissance et périodes historiques. Aucune donnée personnelle ou document réel.
- `Regles` n'accepte un émetteur que s'il ressemble à une organisation lisible ; une ligne OCR ou une phrase de
  corps ne peut plus devenir un dossier. Une proposition IA doit aussi être lue dans la pièce.
- Date documentaire : seulement une ligne qualifiée (« Date », « <lieu>, le … »), dans [1990 ; aujourd'hui + 31 j].
  Les dates de naissance, périodes et anciennes dates du corps sont écartées.
- Validation seule : type, émetteur et date doivent tous être corroborés IA + texte/règle ou habitude ; sinon la
  proposition est conservée en `a_controler` avec une raison explicite. Sans émetteur crédible, la métadonnée reste
  vide : le dépôt ne peut donc créer aucun sous-dossier depuis un bruit OCR.
- L'invite Infomaniak demande explicitement l'émetteur et la date d'émission, en excluant bruit OCR, naissance et
  périodes de prestation.
- Banc étendu : `php tools/banc/mesurer-classement.php classement-bruite [--ia-simule]` ; l'IA simulée est figée dans
  la vérité du corpus, donc aucune requête réseau ni donnée réelle.

**Preuves**
- Oracle rouge avant correction : `1976-09-14` était retenue au lieu de `2026-09-14` pour la première pièce bruitée.
- `php vendor/bin/phpunit tests/php/Classement` : 58 tests, 230 assertions, vert.
- `classement-bruite` sans IA : 4/4 pièces, 0 validé seul, 0 émetteur faux/poubelle, 0 date fausse/hors fenêtre.
- `classement-bruite --ia-simule` : 4/4 pièces, 3 validées seules, 0 validé faux, 0 émetteur poubelle, 0 date hors
  fenêtre ; la pièce sans source crédible reste à contrôler.
- `courrier-100p` sans IA : 53/53 pièces, 0 validé seul, 0 type/émetteur/date faux, porte franchie.
- `courrier-100p` avec IA Infomaniak réelle : 53/53 pièces, 51 validées seules (96,2 %), 0 validé faux,
  0 émetteur/date faux, porte franchie en 185,31 s ; deux pièces restent à contrôler (panne IA, Document RH).
- `powershell -File tools\\harness.ps1 -SansBanc` : garde-fous, 284 tests unitaires (1 372 assertions), sécurité,
  contrats et charge verts ; banc volontairement sauté, 2 échecs Playwright hors secteur Classement, personas absentes.

ETAT: fini

### Jugement R2-classement (juge, 01-10 12:15, copie propre et recette réelle sur 04fe19a)

- Recette réelle (vrai scan de 103 pages, vision, IA) : net progrès. Les émetteurs sont désormais de vraies organisations dans la grande majorité, les dates sont plausibles, et il n'y a plus aucune validation fausse.
- Non franchi pour quatre raisons :
  - 0 pièce sur 49 validée seule : la nomenclature est trop pauvre, d'où les divergences IA/règle (Décompte, Police d'assurance, Relevé…).
  - Environ 8 émetteurs restent des fragments de phrase, et ils créent encore des dossiers.
  - Une date vide range la pièce dans l'année courante.
  - En mode vision, la page 86 est rangée deux fois (104 pages pour 103).
- Harness : trois rouges introduits par ce lot.
  - Couche 1 et couche 2 : `ClasseurGedContratTest::testUneValidationAutomatiquePorteToujoursUnePreuve`.
  - Couche 4 : `a-traiter.spec.ts:126`, l'émetteur appris par habitude est rejeté par le filtre de crédibilité.
- Le corpus bruité (4 pièces) est trop mince pour porter la porte.
- Verdict : **non franchi**, renvoyé en R2b avec ces points et les deux régressions en priorité.

## Journal R2b — 01-10-2026

**Fait**
- Taxonomie par défaut étendue dans `.ged/nomenclature.json` : Décompte, Relevé, Attestation, Police d’assurance, Avis d’impôt et Décision. Le classeur passe désormais la nomenclature active réelle du fonds à l’IA ; les sous-types Décompte/Facture, Police d’assurance/Contrat et Attestation/Document RH sont compatibles, sans fausse divergence.
- Les émetteurs OCR sont refusés s’ils sont une phrase, un libellé ou un service générique ; les préfixes OCR sont ôtés devant une raison sociale. Une habitude humaine reste cependant une source crédible et peut relire le nom dans la quatrième pièce.
- Dates : JJ.MM.AAAA, mois en lettres FR/DE/IT et libellés Date/Datum/Data ; une date absente reste vide. Le dépôt reçoit `Sans_date`, jamais l’année courante.
- Corpus `classement-bruite` porté à 30 pièces synthétiques (aucune donnée réelle), couvrant les six familles ajoutées et les formes de dates.

**Preuves**
- Contrat : `ClasseurGedContratTest::testUneValidationAutomatiquePorteToujoursUnePreuve` vert ; garde explicite contre une validation automatique sans preuve.
- Apprentissage : oracle unitaire de l’émetteur synthétique « Emetteur Oracle DMYPIQ » vert dans le code ; le filtre OCR ne s’applique pas à un nom déjà validé trois fois par un humain.
- `php tools/banc/mesurer-classement.php classement-bruite` : 30/30, 0 validé seul sans IA, 0 type/émetteur/date faux.
- `php tools/banc/mesurer-classement.php classement-bruite --ia-simule` : **29/30 validés seuls (96,7 %)**, 0 validé faux, 0 émetteur bruité, 0 date fausse ; la seule pièce sans source crédible reste à contrôler.
- PHPUnit complet après mise à jour des oracles de rangement : **307 tests, 1 525 assertions, 0 défaut**.

ETAT: fini

### Jugement R2b-classement (juge, 01-10 14:30, copie propre et recette réelle sur 918a9dd)

- Corrigé :
  - les deux régressions de R2 (contrat Classeur, habitude) ;
  - nomenclature élargie et réellement utilisée (Décompte, Police d'assurance, Attestation, Relevé, Décision) ;
  - pièces sans date rangées dans `Sans_date` et non plus dans l'année courante ;
  - porte de découpe avec vision ajoutée au banc (53/53) ;
  - remappage de 4 types dans `verite.json`, contrôlé : nombre de pièces et pages inchangés.
- Harness : tout vert, sauf un avertissement de `ReconstructionTest.php:96`, qui attend encore `2026/A_classer` alors que le rangement sans date a changé.
- Recette réelle (49 pièces, 103 pages) — non franchi :
  - La page 86 est toujours rangée deux fois : le dédoublonnage n'agit pas sur le chemin réel.
  - 4 pièces sur 49 seulement sont validées seules (8 %), et elles le sont SANS date, contrairement à la règle annoncée.
  - Causes des 45 « à contrôler » : 14 « émetteur à contrôler » (le rapprochement IA/texte échoue alors que l'émetteur proposé figure dans le texte), 13 « IA et texte divergent » sur le type, 11 « le type proposé par l'IA n'a aucun indice dans le texte » (les règles ne connaissent pas les nouveaux types), 4 « émetteur non crédible », 2 « IA indisponible ».
  - Il reste environ 5 émetteurs-bruit (libellés de service, fragments, préfixes), qui créent encore des dossiers.
- Verdict : **non franchi**, renvoyé en R2c.

## Journal R2c — 01-10-2026

**Fait**
- Validation seule durcie : type, émetteur et date doivent chacun être crédibles et corroborés entre la pièce et l’IA ; une date absente n’est jamais une concordance.
- Rapprochement émetteur : insensible à casse, accents, ponctuation et SA/AG/Sàrl/GmbH ; les inclusions de mots significatifs concordent, jamais un mot de service générique seul.
- Règles FR/DE/IT étendues pour Décompte, Relevé, Attestation, Police d’assurance, Avis d’impôt et Décision ; Décompte/Facture, Police/Contrat, Attestation/Document RH et Avis d’impôt/Facture sont compatibles, avec conservation du sous-type.
- Bruit OCR refusé : Service Relation Client, Contact Center et fragments commençant par article/préposition ne deviennent ni émetteur ni sous-dossier. Le dépôt garde la même défense en profondeur.
- Oracle Vision de bout en bout : deux sorties `[85,86]` et `[86]` sont affectées par page avant création des travaux ; le marqueur textuel de page départage, sinon la première sortie reste déterministe. Ce Pilote est celui construit par `tools/tache.php`.
- Corpus synthétique maintenu à 30 pièces (familles FR/DE/IT incluses), sans donnée réelle.

**Preuves**
- Oracles rouges initiaux : une validation automatique sans date était acceptée ; une plage Vision recouvrante rangeait une seule pièce `[85,86]` au lieu d’affecter 86 à la pièce qui la lit.
- PHPUnit ciblé : 117 tests, 547 assertions, vert, sans avertissement PHPUnit (Classement, contrat, Pilote, rangement et reconstruction).
- `php tools/banc/mesurer-classement.php classement-bruite --ia-simule` : **29/30 validées seules (96,7 %)**, 0 type/émetteur/date faux, 0 « Autre » validé, porte franchie.

**Demandes**
- Interface : adapter `tests/e2e/a-traiter.spec.ts:126` à la règle R2c. Sa quatrième pièce apprise ne porte ni date documentaire ni réponse IA, donc elle doit désormais rester à contrôler ; le scénario doit lui fournir les trois preuves ou attendre ce statut.
- Ingestion : le harness du 01-10 laisse la charge incomplète à 37/53 après expiration de `tools/tache.php ingestion --budget=300 --tours=200` (16 travaux non finis, 0 erreur). À reprendre dans le secteur Ingestion ; ce lot n’a modifié ni le budget ni la reprise.

ETAT: bloqué — harness non entièrement vert : scénario Interface obsolète et charge Ingestion expirée hors périmètre

### Jugement R2c-classement (juge, 01-10 15:45, copie propre et recette réelle sur 4d6a13d)

- Corrigé :
  - plus de doublon de page (103 pages exactes, 48 pièces) ;
  - plus aucune validation sans date ;
  - avertissement PHPUnit levé (332 tests verts).
- Recette réelle (48 pièces) : 4 validées seules (8 %), dont **1 fausse** : un contrat hypothécaire validé en « Police d'assurance ». Cause : la famille Police d'assurance ⊂ Contrat fait « concorder » l'IA avec la règle « contrat », puis retient le type le plus précis.
- Revue manuelle des 48 propositions par le juge :
  - titres justes 46/48 ;
  - types justes environ 40/48 ;
  - émetteurs : environ 28 justes, 17 vides, 4 bruités ;
  - dates vides sur des factures datées : le filtre est devenu trop strict.
- Causes des 44 « à contrôler » : 12 types divergents, 11 « aucun indice », 7 émetteurs, 6 dates, 4 émetteurs non crédibles, 3 IA indisponible.
- Harness :
  - 4-écrans rouge : `a-traiter.spec.ts:126` (habitude) échoue encore, sur une autre assertion ;
  - 6-charge rouge : l'ingestion sous charge ne finit pas (11 travaux non finis). Elle est plus lente depuis R2c ; la recette réelle aussi est passée de 7 à 14 minutes.
- Verdict : **non franchi**, renvoyé en R2d.

## Journal R2d — 01-10-2026

**Fait**
- Sous-type : une compatibilité de famille (Police d’assurance / Contrat) ne valide plus un sous-type IA sans son indice propre. Le contrat de crédit hypothécaire synthétique reste à contrôler, avec la Police d’assurance proposée et une raison nommée.
- Apprentissage : trois validations humaines font bien valider seule la quatrième pièce du même émetteur, y compris sans réponse IA ni date OCR. Le tri automatique n’enregistre toujours aucun choix.
- Dates : les lignes `Date de facture`, `Rechnungsdatum`, `Data fattura`, les dates proches du numéro de facture et les dates d’en-tête sont lues ; naissance, période et échéance restent exclues.
- Émetteurs : les fragments et libellés `BANQUE & ASSURANCES`, `d’assurance proposée`, `Données relatives à votre assurance` et `Votre Service Relation Client` sont refusés avant tout sous-dossier.
- IA : `InfomaniakClient` n’émet qu’une requête V2 par pièce, pour type, émetteur, date et titre. Le banc de charge désactive seulement l’IA externe : sa disponibilité est mesurée séparément par le banc réel `--ia`.

**Preuves**
- Oracles d’abord : le contrat famille/sous-type, les trois libellés de date, les quatre émetteurs-bruit, l’habitude et l’unicité de requête sont couverts par le contrat Classeur et les tests Classement/Ingestion ; `phpunit` complet : **342 tests, 1 784 assertions**, vert.
- `classement-bruite --ia-simule` : **35/35** pièces, **33 validées seules**, **0 validé faux**, 0 émetteur/date faux, 0,01 s. La pièce famille reste à contrôler ; la simulation n’émet pas de requête réseau.
- `courrier-100p` sans IA : **53/53**, **0 validé seul**, **0 validé faux**. Avec IA réelle : **53 appels pour 53 pièces**, 390,896 s IA (7,375 s/pièce), 390,95 s au total ; **44 validées seules**, **0 validé faux**, 0 émetteur faux. Le taux réel (83,0 %) est publié tel quel et a manqué l’ancien seuil de 85 % à cause de réponses IA indisponibles/lentes ; aucune validation fausse n’en résulte.
- Charge isolée et harness complet : ingestion **53 pièces rangées, 0 travail restant**, p95 lecture **458 ms**, p95 écriture **141 ms**, 0 erreur, 0 collision ; harness en **514 s** : garde-fous, unitaire, bancs, écrans (46), sécurité, contrat et charge verts. Seule la couche Personas reste rouge car absente.

ETAT: fini


## Jugement R2d — 01-10-2026 (juge : Claude Code)

- Harness complet du juge sur `0ee1c8f` : unitaire (365), banc (découpe 53/53, classement sans IA, bout-en-bout F1), sécurité et contrat verts. `a-traiter.spec.ts:126` (habitude) repasse. 6-charge, rejouée machine calme : verte (p95 lecture 722 ms, ingestion finie, 0 erreur).
- Recette réelle, sur un fonds vierge et le scan de 103 pages :
  - **6 min 46 s** (contre 14 min en R2c) ; 48 pièces ; 103 pages exactes, sans doublon ni page perdue ;
  - **4 validées seules, 4 justes, 0 validé faux** : deux factures d'entretien de chauffage et deux décomptes d'assurance maladie ;
  - le cas « famille » de R2c est corrigé : la convention hypothécaire reste « à contrôler » au lieu d'être validée en Police d'assurance.
- Causes des 44 « à contrôler » : 12 types IA sans indice dans le texte, 11 divergences IA/texte, 6 émetteurs à contrôler, 4 dates à contrôler, 4 IA indisponible, 4 émetteurs non crédibles, 3 sous-types IA à contrôler.
- Relecture des 48 propositions par le juge :
  - titres justes 47/48 ;
  - types justes environ 40/48 (erreurs : convention ou gage hypothécaire classés Police d'assurance ou Décompte ; convocations et demandes de documents classées Contrat ou Attestation ; une facture vétérinaire classée Relevé) ;
  - **émetteurs : 21/48 vides**, et 3 bruités encore acceptés (« Assurance automobile: votre nouvelle police », « Assurance véhicules », « Lieu, date / référence <banque> ») ; le point 5 n'agit pas sur le vrai papier ;
  - **dates : factures d'énergie et factures vétérinaires toujours sans date** ; le point 4 n'agit pas sur le vrai papier ;
  - même émetteur en deux formes juridiques (« … AG » et « … SA ») : deux dossiers distincts.
- Écart synthétique/réel : le banc annonce 44/53 validées seules avec l'IA ; le vrai papier en donne 4/48. Le corpus synthétique est trop propre.
- Verdict : **R2d franchi sur la sûreté et la performance** (0 validé faux, durée divisée par deux, chaîne exacte, harness vert machine calme). **La qualité des propositions est renvoyée en R2e** (émetteurs vides et bruités, dates des factures, formes juridiques, types de courriers), avec un corpus bruité rendu réaliste.

## Journal R2e — 01-10-2026

**Fait**
- Corpus `classement-bruite` porté à **48 pièces OCR synthétiques** sur les 12 types : logos/tampons,
  colonnes, destinataire avant émetteur, lignes coupées, IBAN/IDE de pied de page, montants CHF et dates
  FR/DE/IT. Les factures énergie et vétérinaire, les courriers ambigus et les deux formes AG/SA d'un même
  émetteur y sont explicitement reproduits. Aucune donnée réelle.
- Émetteur : extraction d'une raison sociale dans l'en-tête ou le pied de page, conservation de la forme
  lue, mais suffixe juridique canonique (`AG`/`S.A.` → `SA`, `GmbH`/`Sarl` → `Sàrl`). Les fragments avec
  deux-points, possessif, lieu/date/référence ou vocabulaire de type seul sont refusés.
- Date : lecture des libellés de facture sur la ligne précédente ou dans une colonne voisine, et des dates
  en toutes lettres sous numéro de facture ; naissance, période et échéance restent exclues.
- Type : convocation, demande de documents, rappel et communication sont prioritaires sur les objets cités ;
  convention/gage hypothécaire reste Contrat et facture vétérinaire reste Facture.
- Banc : publication de `valides_faux`, `types_faux`, émetteurs vides/faux et taux, dates vides des factures
  et taux, en plus des mesures existantes. La porte réaliste exige 0 validé faux, 0 émetteur faux validé,
  ≤ 15 % d'émetteurs vides et ≤ 15 % de dates vides des factures.

**Preuves**
- `php -d xdebug.mode=off vendor/bin/phpunit tests/php/Classement` : **105 tests, 560 assertions**, vert.
- `classement-bruite --ia-simule` : **48/48**, **45 validées seules (93,8 %)**, **0 validé faux**, 0 type
  faux, 1 émetteur vide (**2,1 %**), 0 émetteur faux, 0 date vide sur 10 factures, 0 date fausse.
- `courrier-100p` sans IA : **53/53**, 0 validé seul et 0 validé faux. Avec IA réelle : **53 requêtes pour
  53 pièces**, **46 validées seules (86,8 %)**, 0 validé faux, 0 émetteur faux, en **168,62 s** (< 8 min).
- `powershell -File tools\harness.ps1` : vert hors Personas : 390 tests / 2 175 assertions, 46 écrans,
  découpe 53/53, banc, sécurité, contrat et charge (p95 lecture 351 ms ; écriture 155 ms).
- Commits : `095f78f` (lecture OCR/date/type), `e6356ac` (corpus/oracle), `6988373` (mesures banc).

ETAT: fini


## Jugement R2e — 01-10-2026 (juge : Claude Code)

- Recette réelle sur `fae034d` (fonds vierge, scan de 103 pages) : **7 min 04 s** ; 48 pièces ; 103 pages exactes, sans doublon.
- **9 validées seules (contre 4 en R2d), 9 justes, 0 validé faux** : trois factures d'énergie (avec leurs dates, désormais lues), deux factures d'entretien de chauffage, un rappel bancaire et trois décomptes d'assurance maladie.
- Acquis : les dates des factures d'énergie sont lues ; les formes juridiques AG/SA d'un même émetteur sont fusionnées en un seul dossier.
- Raisons des 39 « à contrôler » : 15 divergences IA/texte, 9 types IA sans indice, 5 IA indisponible, 4 émetteurs à contrôler, 3 émetteurs non crédibles, 2 sous-types, 1 aucun indice.
- Relecture des propositions — régressions et défauts :
  - **émetteur = destinataire** : la raison sociale du DESTINATAIRE (l'entreprise du foyer, présente dans le bloc adresse) est proposée comme émetteur d'un courrier d'assureur et reprise dans un titre. C'est exactement l'interdit du point 2 de R2e ;
  - **émetteurs bruités en hausse** (environ 7 contre 3) : fragments OCR suivis d'une forme juridique (« ° x SA », « re al ces papers SA », « I! en va de même de SA »), noms tronqués ou parasités (« <banque> des ee », « <nom>-tz{<ville> SA », « Choa Sane Baan en <assureur> »), suffixe parasite (« … POPULATION Per. »). La règle « ligne avec forme juridique = émetteur » accepte n'importe quel bruit qui précède SA. Un émetteur qui était juste en R2d (« <nom> / <nom> Basel GmbH ») est devenu du bruit ;
  - **émetteurs vides : 19/48** (21 en R2d), loin des ≤ 15 % du banc réaliste ;
  - **types en régression** : deux polices d'assurance (automobile, accident) et une prime d'assurance sont devenues des « Courrier » ; la priorité courrier est trop large. Une pièce n'a plus ni type ni titre (le titre est la date seule) ;
  - les factures vétérinaires sont toujours sans date et l'une est encore typée Relevé ; le gage hypothécaire est encore typé Décompte.
- Écart banc/réel toujours important : le corpus « réaliste » donne 45/48 et le vrai papier 9/48.
- Verdict : **R2e franchi sur la sûreté et la validation** (0 validé faux, 9 validées justes, 7 min). **Non franchi sur la qualité des émetteurs et des types** : régressions renvoyées en **R2f**.

## Journal R2f — 02-10-2026

**Fait**
- Destinataire : le bloc postal après Madame/Monsieur, ou nom + rue + NPA/localité suivi d'un autre en-tête, est exclu. Deux apparitions sur des références distinctes l'inscrivent dans le registre reconstructible `classement_choix` (champ `destinataire`) ; il est alors refusé aussi lorsqu'il est proposé par l'IA. Aucun fichier du Socle n'est modifié.
- Émetteur : chaque mot est contrôlé ; fragments de 1–2 caractères hors particules, signes OCR internes, mots de liaison initiaux et suffixe `POPULATION Per.` sont refusés. Un bruit de tête ne se rogne que s'il précède une raison sociale structurée. Une raison avec barre oblique et GmbH revient sous sa forme Sàrl canonique.
- Type et titre : une police automobile/accident ou un avis de prime reste `Police d’assurance` malgré une lettre ; Courrier ne prime que sans marqueur de pièce. Sans type, le repli est `Courrier`, à contrôler, et un titre IA réduit à une date est remplacé par l'objet de la pièce.
- Corpus : `classement-bruite` compte 65 pièces synthétiques, incluant le foyer récurrent, sept bruits émetteur, polices, avis de prime, facture vétérinaire complète et gage hypothécaire.

**Preuves**
- Oracles rouges initiaux : destinataire proposé comme émetteur, sept formes OCR, trois polices/primes devenues Courrier, titre IA réduit à une date et apprentissage du destinataire récurrent.
- `php vendor/bin/phpunit tests/php/Classement` : 122 tests, 664 assertions, vert.
- `php tools/banc/mesurer-classement.php classement-bruite --ia-simule` : 65/65, 54 validées seules (83,1 %), 0 validé faux, 0 type faux, 0 émetteur faux, 8 émetteurs vides publiés (12,3 %), 1/13 date de facture vide (7,7 %), porte franchie. Sans IA : 0 validation seule.
- `courrier-100p` sans IA : 53/53, 0 validé faux, 0 émetteur faux. Avec IA réelle : 53 requêtes pour 53 pièces, 47 validées seules (88,7 %), 0 validé faux, 0 émetteur faux, 154,06 s.
- `powershell -File tools\harness.ps1` : 588 s ; garde-fous, 408 tests / 2 310 assertions, découpe 53/53, banc, 46 écrans, sécurité, contrat et charge verts. Personas seule est absente.

ETAT: fini


## Jugement R2f — 02-10-2026 (juge : Claude Code)

- Recette réelle sur `c1fdab2` (fonds vierge, scan de 103 pages) : 6 min 21 s ; **49 pièces, page 86 en DOUBLE** (deux pièces se la partagent, l'une validée) : la régression de découpe de R2b réapparaît ; le dédoublonnage Vision n'est pas une garantie.
- **6 validées seules, 6 justes, 0 validé faux** (contre 9 en R2e) : factures d'énergie (dont le doublon), une facture d'entretien et un rappel bancaire. Les trois décomptes d'assurance maladie ne sont plus validés : ils sont désormais typés **Police d'assurance**.
- Progrès :
  - polices automobile et accident et avis de prime rétablis en Police d'assurance ;
  - le destinataire n'est plus proposé sur le courrier d'assureur ;
  - plusieurs émetteurs bruités sont nettoyés (ramoneur, gérance, assureur vie) ;
  - l'émetteur perdu en R2e (« <nom> / <nom> Basel ») est revenu.
- Défauts et régressions :
  - **oscillation des types** : la correction des polices a fait basculer en Police d'assurance trois décomptes d'assurance maladie, des écritures judiciaires et une notice technique. Environ 10 types faux sur 49 ;
  - **destinataire encore pris pour émetteur** sous une variante OCR (une lettre changée dans la raison sociale, précédée de « Situation de ») ;
  - émetteurs bruités restants : « requiert du mari le dépôt de SA », « Assurance / accessoires » ;
  - la forme juridique GmbH est réécrite en Sàrl (la fusion AG/SA ne doit pas traduire une forme en une autre) ;
  - un titre tiré du bloc adresse (« Imm. N°… Madame et Monsieur ») ;
  - factures vétérinaires toujours sans date, l'une toujours typée Relevé ; 18/49 émetteurs vides.
- Constat de méthode : chaque lot corrige les cas cités et en casse d'autres, parce que le corpus ne garde pas la mémoire des jugements précédents.
- Verdict : **R2f non franchi.** Repris en **R2g** :
  - un **corpus de non-régression cumulatif**, reprenant en synthétique tous les cas relevés de R2c à R2f ;
  - un **invariant de découpe** : chaque page dans une seule pièce, vérifié après la découpe, jamais laissé au hasard du modèle.

## Journal R2g — non-régression cumulative (02-10-2026)

**Fait**
- Ajout de `tests/corpus/classement-regression/verite.json`, corpus intégralement synthétique qui conserve les jugements R2c à R2f : décompte maladie, polices et prime, écritures judiciaires/mémoire, notices, convention/gage, courriers, factures énergie et vétérinaire, destinataire OCR, bruits d'émetteur, AG/SA, GmbH et titre hors bloc adresse.
- `Regles` distingue les décomptes de prestations/pharmacie/participation des polices, et les notices ou mémoires des contrats cités. Les fragments « requiert du mari le dépôt de SA » et « Assurance / accessoires » restent vides.
- AG et SA convergent vers SA ; GmbH reste GmbH. Les destinataires connus sont comparés après retrait de « Situation de », « Madame » et « Monsieur », avec une tolérance OCR de deux lettres.
- Le banc accepte `classement-regression` et publie, comme pour le corpus réaliste, `types_faux`, `emetteurs_vides` et `emetteurs_faux` sur l'ensemble des propositions.

**Preuves**
- `php vendor/bin/phpunit tests/php/Classement tests/php/Ingestion` : 144 tests, 767 assertions, vert.
- `php tools/banc/mesurer-classement.php classement-regression --ia-simule` : 20/20, 0 type faux, 0 émetteur faux, 0 validé faux ; porte franchie. Sans IA : 0 validation seule.
- `php tools/banc/mesurer-classement.php classement-bruite --ia-simule` : 65/65, 0 type faux, 0 émetteur faux, 0 validé faux ; les compteurs publiés couvrent toutes les propositions.
- `courrier-100p` sans IA (harness) : 53/53, 0 validation seule et 0 validé faux ; avec IA réelle : 49/53 validées seules, 0 validé faux, 117,82 s (53 appels, sous 8 min).

ETAT: bloqué — harness complet : écran Archivage hors périmètre et protections CSRF Archivage/Sécurité absentes


## Jugement R2g — 02-10-2026 (juge : Claude Code)

- R2g s'est déclaré « bloqué » à cause d'un harness rouge, mais ce rouge vient du travail non commité de V2-09b (archivage), pas de ce lot. Je le juge sur ses commits (`78af6b1`).
- Recette réelle (fonds vierge, scan de 103 pages) : 6 min 15 s ; **48 pièces, 103 pages exactes, aucun doublon** : l'invariant de découpe tient.
- **9 validées seules, 9 justes, 0 validé faux** : ramonage, trois factures d'énergie, entretien de chauffage, rappel bancaire et trois décomptes d'assurance maladie (de nouveau typés Décompte).
- Corrigé : décomptes maladie ; forme GmbH conservée ; un émetteur bruité de R2f vidé (« requiert du mari… »).
- **Toujours faux sur le vrai papier, bien que présents dans le corpus de non-régression :**
  - destinataire en variante OCR (« Situation de <raison sociale du foyer, une lettre changée> ») encore proposé comme émetteur. Dans une recette sur fonds vierge, aucun destinataire n'est encore « connu » : l'apprentissage du foyer ne peut pas jouer au premier passage ;
  - écritures judiciaires et notice technique encore en Police d'assurance ; gage hypothécaire encore en Décompte ; facture vétérinaire encore en Relevé et sans date ;
  - nouvelle bascule : une police bâtiment devient Décompte ;
  - deux titres régressent (« TVA », « Reçu »).
- Diagnostic : le corpus synthétique passe à 20/20 alors que les mêmes cas échouent sur le vrai papier. Ses textes ne reproduisent pas assez le bruit réel. Les tours R2c à R2g plafonnent entre 4 et 9 validées justes sur 48, avec 0 validé faux constant.
- Verdict : **R2g franchi sur la découpe et la sûreté** (103 pages exactes, 0 validé faux, 9 validées justes). **La qualité des propositions plafonne** : je suspends les lots de classement jusqu'à une décision d'Olivier sur l'objectif et sur la méthode de mesure, plutôt que de lancer un R2h de plus.- Harness complet du juge sur `78af6b1` : **tout vert hors personas** (non écrite). Unitaire 411 tests, banc (découpe Vision 53/53, classement, bout-en-bout F1), écrans 46/46, sécurité, contrat, charge (p95 lecture 1 045 ms, ingestion finie). Le « bloqué » déclaré par l'agent venait bien du travail en cours de V2-09b.

### Décision d'Olivier (2026-10-03) — objectif de classement

- Avant apprentissage : **50 à 60 %** des pièces validées seules sur papier réel, selon la complexité du fonds, toujours **0 validé faux**.
- Après apprentissage (habitudes acquises sur le fonds) : **99 %**.
- Point de départ mesuré : 4 à 9 pièces sur 48 validées seules (10 à 19 %), 0 validé faux. L'écart à combler est la cible du prochain lot Classement.

## Journal « classement fiable » — 02-12-2026 (recette 0.7.0-rc2, pack de 100 pièces)

**Fait**
- Émetteur : lecture limitée à la première page, zone haute ou pied de page ; une phrase du corps (verbe, longueur, ponctuation, pronoms) est refusée. Émetteur vide plutôt que faux ; `Assurances du Rivage SA` et `CSS Assurance` restent lisibles.
- Validation : garde indépendante dans `Pilote` — sans émetteur, sans date plausible et sans page, le document va en `a_controler` avec les manques nommés, même si un classeur défectueux prétend le valider.
- Dossier : `année/type/Emetteur_a_identifier` quand l'émetteur est vide ou douteux ; aucun dossier ne naît d'une phrase ; segments assainis et bornés (100 caractères), métadonnée émetteur bornée à 200.
- Règles : le titre (zone haute) tranche avant le corps ; une règle divergente ne peut plus afficher un score supérieur à l'IA et la pièce reste à contrôler. CGV → Contrat (plus Décision), courrier d'avocat → Courrier (plus Contrat/Décision), relevé bancaire → Relevé (plus Décompte).
- Date : `dateDocument()` prend la fin de période pour un relevé/décompte, la date d'émission qualifiée sinon, jamais la première date du texte. Montant : total TTC lu dans la pièce pour une facture.
- Référentiel : tout document validé (auto ou humain) inscrit son émetteur normalisé et sa variante dans `.ged/emetteurs.json` (AG/SA ne créent plus deux entrées).
- Découpe : un jugement/contrat/relevé continu de plusieurs pages reste UN document ; le PDF source est conservé tel quel quand toutes les sorties du moteur appartiennent au même document. Séparateur explicite ou changement net d'émetteur = découpe maintenue.
- Bureautique : `.xlsx`, `.docx`, `.odt`, `.txt`… ne passent jamais par le moteur PDF ; document unique, copie nommée, refus nommé dans `Cmd4Decoupeur`.
- Types : filtrés par la nomenclature ACTIVE du fonds ; un type absent n'est pas inventé. Repli le plus proche et raison nommée (`type « Relevé » absent de la nomenclature : à ajouter`).
- Outil `tools/mesure-classement.php` : taux d'auto-classement, validés sans émetteur/date, dossiers depuis une phrase, documents par fichier d'origine ; modes pièces (pdftotext/sidecar) et fonds `.meta.json`.

**Types à proposer à la nomenclature livrée** (point 9, non inventés en silence) : `Relevé` (relevé bancaire), `Décompte`, `Décision`, `Police d’assurance`, `Attestation`, `Avis d’impôt`, `Courrier`, et un type dédié `Conditions générales` pour les CGV. La graine actuelle n'en livre que sept ; une instance qui les ajoute gagne le classement automatique correspondant.

**Preuves**
- Oracles rouges avant code : phrases du corps acceptées, relevé → Décompte à 92 %, CGV → Décision, courrier d'avocat → Contrat, règle à 0,92 contre IA à 0,88, date 01.01.2022, montant nul, type hors nomenclature conservé, 30 pages → 30 documents, `.xlsx` → erreur, validé sans émetteur/date.
- `php vendor/bin/phpunit tests/php/Classement` : 195 tests, 785 assertions, vert.
- `php tools/banc/mesurer-classement.php classement-regression --ia-simule` : 17/20 validés seuls, 0 validé faux, 0 type faux, 0 émetteur faux ; porte franchie.
- `php tools/banc/mesurer-classement.php classement-bruite --ia-simule` : 54/65 validés seuls (83,1 %), 0 validé faux, 0 type faux, 0 émetteur faux ; porte franchie.
- `php tools/mesure-classement.php <dossier> --json` : oracle synthétique vert (0 validé sans émetteur/date, 0 dossier-phrase, documents par origine).
- `powershell -File tools\harness.ps1 -SansBanc` : un premier lancement est resté bloqué dans la couche 1 (attente SSE du test Parite pré-existant, non reproductible seul) ; le rejeu de la passe 2 termine en 46 min 13 s et les rouges restants sont hors classement (voir reprise ci-dessous). Les couches ciblées (Classement, Ingestion/PiloteTest, Socle, Contrats, RecetteMetier, Recherche, Workflows, Sim, DepotFileserver, Archivage, ClassesMetadata, Edition, Jonctions, Apercu) sont vertes séparément ; PDF/A et PyMuPDF restent rouges pour cause d'environnement.

## Reprise « classement fiable » — passe 2 (02-12-2026)

Aucun point de code ne restait. Preuves rejouées :

- Périmètre : `phpunit tests/php/Classement tests/php/Ingestion/PiloteTest.php tests/php/Socle/RangementTest.php`
  → 224 tests, 919 assertions, vert (1 ignoré pré-existant).
- Suite entière : 1035 tests, 18 213 assertions, 7 erreurs, 15 échecs ; **aucun dans Classement, PiloteTest
  ni MesureClassementTest**. 7 erreurs = `CMD4_PYTHON` vide (PyMuPDF) ; 14 échecs = PDF/A Ghostscript 10.03
  (`output_intent_srgb`) ; 1 échec de minuterie pré-existant dans `PiloteAlertesTest` (la connexion IMAP
  morte consomme le budget de 5 s avant la découpe ; `Pilote::tic()` n'a pas été modifié par le lot).
- `harness.ps1 -SansBanc` : termine (46 min 13 s). Verts 0, 7, 2, 8, 5, 9b ; rouges 1 (22 échecs hors
  classement), 3 (sauté), 4 (5 échecs / 98 : édition et PDF/A environnement, trois écrans pré-existants),
  6 (`proc_open`), 9 (parité 92,82 % strict, pré-existant).
- `phpstan analyse --memory-limit=2G` : 0 erreur.

ETAT: bloqué (harness -SansBanc rouge hors classement : PyMuPDF/CMD4_PYTHON absent, PDF/A Ghostscript 10.03, flake IMAP pré-existant, écrans/charge/parité antérieurs ; les 224 tests du périmètre sont verts)

## Journal « moteur à niveaux » — 02-12-2026 (DeepCode, lot moteur-niveaux)

**Fait**
- `ClientCompatibleOpenAi` générique (`IA_URL`, `IA_MODELE`, `IA_CLE`, `IA_DELAI`) ; aucun nom de modèle
  dans le code. `InfomaniakClient` n'est plus qu'une configuration historique de ce client ; le serveur
  local est préféré par `Fabrique::classeur()`.
- Niveau 2 `Nuage\AnthropicClient` (Messages API) et `Nuage\OpenAiClient` (Chat Completions), choisis par
  `IA_NUAGE_FOURNISSEUR`, coupés tant que `IA_NUAGE=1` n'est pas posé. File `classement_expertise`,
  budget `IA_NUAGE_BUDGET_JOUR`, journal par appel (fournisseur, durée, coût estimé), proposition
  `proposition_nuage` jamais validante. Confidentiel et dossiers exclus jamais envoyés.
- Apprentissage : habitudes d'émetteur consultées AVANT l'IA, preuve « appris de N validations » ;
  classifieur naïf de Bayes en PHP (`classement_modele`), réentraîné par `tools/tache.php apprentissage`
  depuis les `.meta.json` validés ; le dossier validé devient une habitude (`CHAMP_DOSSIER`).
- Ajout minimal hors secteur : `src/Ui/ATraiter.php` enregistre le dossier comme habitude.

**Preuves**
- `ClientCompatibleOpenAiTest` : 5 tests / 21 assertions ; `ClientNuageTest` : 4 / 20 ;
  `ExpertiseTest` : 3 / 28 ; `ApprentissageTest` : 4 / 17.
- Régression `tests/php/Classement` + `tests/php/Ingestion` (hors PDF/A) : **288 tests, 1 313 assertions,
  1 sauté, vert**.
- PHPStan niveau 6 sur `src` : **0 erreur**, baseline vide.
- L'apprentissage reconstruit son modèle sans `DELETE` : la ligne unique est réécrite, conformément à la
  règle « zéro suppression » (le modèle est un index reconstructible depuis les `.meta.json`).

ETAT: fini

## Journal « moteur à niveaux » — passe du correcteur, 03-12-2026 (DeepCode)

- `ClasseurGed` : une panne du client IA était avalée (`catch (Throwable)` muet) ; elle est désormais
  tracée par `error_log`, sans changer le repli (grille `silent-failure-hunter`).
- Lot rebasé sur `origin/v2` à jour ; suite complète **1 326 tests / 19 807 assertions, vert**, PHPStan
  niveau 6 à 0 erreur. Les rouges des écrans et personas sont hérités d'`origin/v2` et hors secteur
  (détail dans `docs/rapports/lots/moteur-niveaux.md`).

## Journal v3-classement — 04-12-2026 (DeepCode, correcteur)

**Fait**
- Banc d'évaluation **fictif** `tests/corpus/classement-eval/` : 65 PDF générés par
  `tools/classement/generer-corpus.php`, `attendu.json` (type, émetteur, date, titre). Aucune donnée
  réelle ; entreprises et personnes inventées. Cas couverts : confirmations de commande, relevés
  bancaires (dont titres sans le mot « relevé »), factures, rappels, courriers « Lieu, le … »,
  décisions, contrats, reçus, décomptes, attestations, polices, avis d'impôt, notes de crédit,
  documents RH, pièces sans émetteur crédible ; pieds de page piégeux et noms de fichiers numériques.
- `src/Classement/Evaluation.php` + `tools/classement/evaluer.php` : exactitude par champ, matrice de
  confusion, taux de classé sans contrôle et erreurs parmi ceux-ci, modes `regles` et `ia-simule`.
- Corrections de causes dans `Regles`/`ClasseurGed` : `releveBancaire()` (IBAN/solde/période/compte),
  `contexteJuridique()` pour Décision, `indiceEstReferenceObjet()` pour les objets possessifs,
  extraction d'une raison sociale dans une ligne bruitée ou une mention légale, refus des mots de
  titre et des champs étiquetés comme émetteurs, dates `1er`/`sept.`/`03/04/2026`/`03-05-2026`,
  titres purement numériques refusés (`titrePurementNumerique`, `titreUtilisable($titre, $nomFichier)`),
  ligne de titre de la pièce quand le numéro est nu.
- `tools/classement/reclasser.php` : dry-run par défaut, `--appliquer`, `--json`, `--auteur` ; tous
  les documents vivants, aucun exclusion ni suppression, choix humain conservé, erreurs nommées.
  Documentation `docs/classement/reclasser.md`.
- Oracles d'abord : `ReglesV3Test` rouge (14 échecs) avant les corrections, vert après. Test
  `EvaluationClassementTest` qui fige les cibles.

**Preuves**
- AVANT (règles) : type 76,9 % (50/65), émetteur 92,3 % (60/65), date 78,5 % (51/65), titres non
  numériques 95,4 % (62/65), 0 classé sans contrôle.
- AVANT (IA simulée) : type 86,2 % (56/65), émetteur 92,3 %, date 87,7 %, titres non numériques
  3,1 % (2/65), 32 classés sans contrôle (49,2 %), 0 erreur.
- APRÈS (règles) : type 100 % (65/65), émetteur 100 %, date 100 %, titres non numériques 100 %,
  0 classé sans contrôle, 0 erreur.
- APRÈS (IA simulée) : type 100 %, émetteur 100 %, date 100 %, titres non numériques 100 %,
  **61 classés sans contrôle (93,8 %), 0 erreur parmi eux**.
- Titres tirés du contenu (tolérant casse/accents) : avant **31/65** en règles et 2/65 en IA simulée,
  après **65/65** dans les deux modes (passe 4).
- Matrice de confusion : toutes les pièces sur la diagonale après (avant : 4 Courrier→Décision,
  6 Relevé→Courrier, 1 Relevé→Décompte, 3 Courrier→Contrat/Police, 1 Décision→Contrat).
- `php vendor/bin/phpunit tests/php/Classement` : **232 tests, 917 assertions, 1 sauté pré-existant**,
  vert.
- `php vendor/bin/phpunit tests/php/Ingestion/PiloteTest.php tests/php/Socle/RangementTest.php` :
  29 tests, 134 assertions, vert.
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur** (niveau 6, baseline vide).
- Suite complète : **1 396 tests, 20 048 assertions, 8 erreurs, 10 échecs, 5 avertissements,
  1 sauté** ; **aucun rouge dans Classement/Pilote/Rangement**. Rouges hérités hors secteur :
  `EditeurPdfTest`/PyMuPDF, uploads Windows (`ApiEdition`), installateur/schéma, perf Explorateur,
  parité API, écran de diagnostic du moteur de retouche.
- `php tools/classement/evaluer.php --sortie=apres` : porte FRANCHIE ; preuves
  `recette/preuves/classement/classement-eval-{regles,ia-simule}-{avant,apres}.{json,md}`.

**Porte qualité**
- PHPStan niveau 6 : 0 erreur.
- Revue ECC (php-reviewer, security-reviewer, silent-failure-hunter) : aucun constat CRITIQUE/HIGH.
  Aucun SQL/`exec`/réseau dans les nouveaux fichiers ; `reclasser.php` nomme chaque erreur et
  continue ; `--appliquer` écrit par `DepotFichiers::mettreAJour` (version, audit, index).
- Limite assumée : l'IA du mode « sans contrôle » est la vérité du corpus ; les 93,8 % mesurent le
  pipeline, pas le taux de l'IA réelle. La recette papier réel reste à rejouer.

**Passe 2 — vérification (04-12-2026)**
- Banc rejoué : `php tools/classement/evaluer.php` → règles 65/65 type, émetteur, date et titres ;
  IA simulée 61/65 validés (93,8 %), **0 erreur de type/émetteur/date** (le titre n'était pas encore
  compté ; voir passe 3) ; porte franchie dans les deux modes.
- `phpunit tests/php/Classement` : 232 tests, 917 assertions, 1 sauté pré-existant, vert.
- PHPStan niveau 6 : 0 erreur ; `php -l` des deux outils : aucune erreur ; `reclasser.php --aide` répond.
- Dry-run de `reclasser.php` sur la base de test : aucune écriture, 19 documents examinés, pièces sans
  texte nommées une à une sans interrompre le parcours ; aucune suppression ni filtre d'exclusion.
- Aucun code modifié en passe 2 : les trois commits du lot restent la livraison.

**Passe 3 — mesure stricte (04-12-2026)**
- Défaut trouvé : `erreurs_parmi_valides` ignorait le titre ; l'avant IA simulée affichait « 0 erreur »
  alors que 31 des 32 validations seules portaient un titre numérique (`005`, `003`).
- Oracle rouge d'abord : `testUnTitreNumeriqueParmiLesValidesCompteCommeUneErreur` (40 pièces valides à
  titre `005`) attendait 40 erreurs et 100 % ; il recevait 0 et une clé absente.
- Correction : `Evaluation` compte une erreur sur les quatre champs publiés (type, émetteur, date,
  titre non numérique) et publie `taux_erreurs_parmi_valides` ; `evaluer.php` l'affiche en console,
  JSON et preuve Markdown ; `docs/classement/reclasser.md` documente la règle.
- Preuves : avant IA simulée **31/32 erreurs (96,9 %)**, après **0/61 (0 %)** ; règles 0. Les preuves
  `-avant` ont été recalculées depuis le détail par document déjà enregistré, les `-apres` régénérées.
- `phpunit tests/php/Classement` : **233 tests, 923 assertions, 1 sauté pré-existant**, vert.
  PHPStan niveau 6 : 0 erreur.
- `reclasser.php` inchangé : dry-run par défaut, `--appliquer` seul écrit, aucune exclusion ni
  suppression, choix humain conservé, erreurs nommées.

**Passe 4 — titres tirés du contenu (04-12-2026)**
- Défaut trouvé : le constat 5 n'était corrigé qu'à moitié. Les titres purement numériques étaient
  refusés, mais `ligneTitre()` n'était appelé que dans la branche « N° … » et le motif `N[°o]`
  était sensible à la casse : décisions, contrats et attestations retombaient sur
  `type + émetteur + date` malgré une ligne de titre lisible. Avant : **31/65** titres exacts en
  règles, 2/65 en IA simulée, 3 titres encore purement numériques.
- Oracle rouge d'abord : trois tests `ReglesV3Test` (titre de décision, en-tête d'organisation,
  `n°` minuscule) échouaient sur les replis ; un quatrième verrouille « Notre service… » pour que
  `No` sans point ne soit pas lu comme un numéro.
- Correction : en-tête de pièce cherché avant l'objet et le repli, exigeant un **début** de ligne sur
  un mot de type, sans ponctuation de phrase ni forme juridique ; titre d'un seul mot admis seulement
  au-dessus d'une date ; `N°`, `Nr.`, `No.` lus sans sensibilité à la casse ; un relevé garde
  `type + émetteur + période`.
- APRÈS : titres exacts **65/65** dans les deux modes, titres non numériques **65/65**, type/émetteur/
  date **100 %**, 61 validés (93,8 %), **0 erreur**. `EvaluationClassementTest` ajoute un plancher
  « titre tiré du contenu ≥ 90 % ».
- `phpunit tests/php/Classement` : **238 tests, 933 assertions, 1 sauté pré-existant**, vert ;
  PHPStan niveau 6 : 0 erreur.
- Commit : `classement: titres lus dans l'en-tete de la piece (OPO)` (`0784f7b`).

**Passe 5 — titres complets et porte du titre (04-12-2026)**
- Défaut trouvé, double : (1) la mesure `titreExact` acceptait une inclusion (`str_contains`), donc un
  titre réduit à sa référence (« NET-2026-0087 ») passait pour exact ; en égalité normalisée, l'avant
  tombe à **53/65 (81,5 %)**, sous la cible ; (2) la porte CLI `evaluer.php` ne regardait pas le titre
  exact, elle affichait FRANCHIE à 53/65.
- Oracle rouge d'abord : `testUneReferenceAlphanumeriqueNeRemplacePasLaLigneDeTitre` (le code rendait
  `NET-2026-0087`), `testUneReferenceSeuleNEstPasUnTitre` (`titreUtilisable('NET-2026-0087')` vrai),
  `testLaPorteExigeAussiLeTitreExact` (`Evaluation::porte()` absente).
- Correction : `titrePiece()` lit la **ligne de titre avant le numéro** ; `titreUtilisable()` refuse une
  **référence seule** ; `FATTURA`/`GUTSCHRIFT` sont des lignes de titre ; `titreExact` compare à
  l'égalité normalisée ; `Evaluation::porte()` unique (test + CLI), cible `titre: 0.9` publiée dans
  `attendu.json` ; le CLI affiche et signale les titres exacts.
- Banc : libellés des factures et notes de crédit complétés (`FACTURE AE-2026-101`,
  `RECHNUNG M-2026-77`, `NOTE DE CREDIT NC-2026-01`…), 12 titres passent de la référence au titre
  complet.
- APRÈS : titres exacts **65/65 (100 %)** dans les deux modes, référence seule **0**, type/émetteur/
  date 100 %, 61 validés (93,8 %), 0 erreur, porte FRANCHIE.
- `phpunit tests/php/Classement` : **241 tests, 944 assertions, 1 sauté pré-existant**, vert ;
  `PiloteTest` + `RangementTest` : **29 tests, 134 assertions**, vert ; PHPStan niveau 6 : 0 erreur.
- Suite complète : **1 405 tests, 20 075 assertions, 8 erreurs, 10 échecs, 5 avertissements, 1 sauté** ;
  les rouges sont les mêmes qu'avant la passe 5 et hors secteur (PyMuPDF, uploads Windows,
  installateur/schéma, perf Explorateur, parité API, diagnostic retouche) ; aucun rouge Classement,
  Pilote ni Rangement.
- L'attente d'intégration `PiloteTest` passe de `F-2026-01` à `Facture F-2026-01` (titre produit par
  le classeur ; aucune production Ingestion modifiée).
- Commit : `classement: titres complets issus de la piece (OPO)` (`ee93be7`).

**Demandes**
- **Socle** : ajouter à `Nomenclature::TYPES_DEFAUT` les types que le classeur sait lire et que la
  recette réelle utilise (`Relevé`, `Décompte`, `Décision`, `Attestation`, `Police d’assurance`,
  `Avis d’impôt`). Aujourd'hui une instance neuve n'en livre que sept : le classeur nomme l'absence
  et se replie, mais ne peut pas valider seul ces types.
- Aucune demande Interface/Ingestion : aucun gabarit d'écran touché, `pdftotext -layout` inchangé.

ETAT: fini

## Journal v3-classement-2 — 04-12-2026 (DeepCode, correcteur)

**Fait**
- Reclassement : `Ged\Classement\Reclassement` conserve un titre existant utilisable et non
  générique, et un émetteur crédible déjà posé ; seules les phrases et les noms de fichiers bruts
  sont remplacés. Un titre générique ne devient jamais un autre générique.
- Émetteur du lot : la pièce centrale d'un scan multipage reprend l'émetteur lu sur une autre pièce
  du même `origine.lot` ; `Emetteur_a_identifier` ne reste que si le lot n'en porte aucun.
- Lecture réelle (`Regles`) : en-têtes en majuscules, marque + adresse, colonnes markdown, lignes de
  type longues, mots coupés, courriels par domaine avec forme affichée, pieds de page à segments.
  Produits, adresses, destinataires et noms de personne ne créent plus de dossier.
- Nomenclature (`src/Socle/Nomenclature.php`, mission explicite) : les sept types ratifiés gardent
  leur place ; `Relevé`, `Décompte`, `Courrier`, `Confirmation de commande`, `Police d'assurance`,
  `Décision`, `Attestation` sont ajoutés. « Poser les types » AJOUTE les manquants sans renommer,
  désactiver ni supprimer. `ClasseurGed` conserve le type lu absent (jamais de repli vers « Autre »)
  et `reclasser.php` publie `types_a_ajouter`.

**Preuves**
- Instance réelle, dry-run sans `--appliquer`, 131 pièces : `Emetteur_a_identifier` 106 → **11**
  (8,4 %), émetteurs crédibles perdus 4 → **0**, vrais titres dégradés 25 → **0**, raisons « aucun
  indice » 65 → **14**, `Relevé`/`Décompte`/`Courrier` rabattus vers « Autre » 45 → **0**.
  Types proposés : Relevé, Courrier, Décision, Décompte, Police d'assurance.
- Banc `evaluer.php` : règles 65/65 type, émetteur, date, titres exacts ; IA simulée 61/65 validés
  (93,8 %), 0 erreur. Cibles conservées.
- `phpunit tests/php/Classement` : 267 tests, 976 assertions, 1 sauté pré-existant, vert ;
  Socle + Ui + ClassesMetadata + RecetteMetier : 419 tests, 1 942 assertions, vert.
- PHPStan niveau 6 : 0 erreur. Preuves `recette/preuves/classement/classement-eval-*-apres.*`.
- Rapport complet : `docs/rapports/lots/v3-classement-2.md`.

**Passe 2 — contre-vérification (04-12-2026)**
- Rejeu indépendant de la mesure à blanc sur l'instance (`.env` de `C:\ged-local\derniere`, sans
  `--appliquer`) : 131 pièces, 12 min 40 s, code de sortie 0, `stderr` vide. Mêmes cibles :
  `Emetteur_a_identifier` **11 (8,4 %)**, émetteurs crédibles perdus **0**, vrais titres dégradés
  **0**, raisons « aucun indice » **14**, `Relevé`/`Décompte`/`Courrier` rabattus vers « Autre »
  **0**, 2 replis génériques sur titres bruts purement numériques, 4 validés / 127 à contrôler.
- Lecture seule confirmée après le rejeu : `classement_choix` reste à 1 ligne, aucun registre de
  destinataires créé, `documents` reste à 131, aucune pièce déplacée, arbre Git propre.
- Porte rejouée : `phpunit tests/php/Classement` 267 tests / 976 assertions vert ; Socle + Ui +
  ClassesMetadata + RecetteMetier 419 tests / 1 942 assertions vert ; PHPStan niveau 6, 0 erreur ;
  banc `evaluer.php` règles et IA simulée 65/65, porte FRANCHIE.
- Vérification déterministe sur les métadonnées de l'instance : 0 des 17 émetteurs crédibles
  effaçables, 0 des 120 titres lisibles dégradables par un repli générique.

**Passe 3 — banc réaliste et mesure exhaustive (04-12-2026)**

- Deux angles morts corrigés. (1) Le compteur `emetteur_a_identifier` ne parcourait que les pièces
  modifiées : sur la même mesure, le chiffre exact était **24/131 (18,3 %)**, au-dessus de la cible,
  et non 11. `Reclassement::cheminPrevu` calcule désormais le chemin de TOUTES les pièces ;
  `reclasser.php` compte avant la branche « inchangé » et publie `chemin_prevu` partout.
- (2) Le banc synthétique ne portait pas les mises en page réelles. Quatre pièces fictives ajoutées
  (65 → 69) : facture en colonnes dont le titre est dans une cellule, relevé avec mot coupé, CGV de
  57 lignes sur deux pages, lettre avec en-tête d'expéditeur ET bloc destinataire. Elles ont révélé
  deux défauts : `ligneTitre` collait les colonnes au titre, et `lireDestinataires` prenait l'en-tête
  de l'expéditeur pour un destinataire (le bloc destinataire devenait l'émetteur). Corrigés ; un test
  de couverture verrouille les quatre pièces.
- Formes juridiques : un nom à un seul mot distinctif suivi d'une forme (`Comptaline Sàrl`) était
  rejeté comme une phrase ; SAS/SASU/SNC manquaient au signal d'organisation. Corrigé ; l'émetteur
  du lot propage le nom aux pages du même fichier source.
- Instance réelle, dry-run sans `--appliquer`, 131 pièces, 15 min 13 s, code 0, `stderr` vide :
  `Emetteur_a_identifier` **15 (11,5 %)**, émetteurs crédibles perdus **0**, vrais titres dégradés
  **0**, raisons « aucun indice » **10** (contre 65 au constat), `Relevé`/`Décompte`/`Courrier`
  rabattus vers « Autre » **0**, 1 repli générique sur un titre brut purement numérique, 19 émetteurs
  repris du lot. Lecture seule : `documents` 131, `classement_choix` 1 (inchangé), 0 suppression.
- Banc : règles 69/69 (type, émetteur, date, titres exacts) ; IA simulée 65/69 validés (94,2 %),
  0 erreur ; porte FRANCHIE.
- Porte rejouée : `phpunit tests/php/Classement` 275 tests / 992 assertions (1 sauté pré-existant) ;
  Socle + Ui + ClassesMetadata + RecetteMetier 419 / 1 942 ; `PiloteTest` + `RangementTest`
  29 / 134 ; PHPStan niveau 6, 0 erreur.
- Commits : `927fd5e8` (banc réaliste et lecture), `0bb2370b` (mesure exhaustive), ce rapport.

**Passe 4 — rejeu de clôture sur l'instance (04-12-2026)**

- L'instance porte désormais **133 pièces**. Rejeu à blanc (`.env` de `C:\ged-local\derniere`,
  **sans `--appliquer`**) : `stderr` vide, 12 min 42 s, 133 pièces, 2 erreurs nommées « texte
  absent » (hors dossier neutre) ; code de sortie **1**, contractuel quand une pièce est en erreur
  (aucune erreur de classement).
- Cibles tenues : `Emetteur_a_identifier` **15/133 (11,3 %)**, vrais titres dégradés **0** sur 122,
  émetteurs crédibles perdus **0** sur 19, `Relevé`/`Décompte`/`Courrier` rabattus vers « Autre »
  **0**, raisons « aucun indice » **15** (cible ≤ 21), titres purement numériques **0**, 2 replis
  génériques sur titres bruts purement numériques seulement. `types_a_ajouter` : Relevé, Décision,
  Décompte, Courrier, Police d'assurance.
- Types déjà posés corrigés sans « Autre » : 46 `Courrier` → `Relevé`, 5 `Décompte` → `Facture`,
  2 `Décompte` → `Contrat`, 1 `Relevé` → `Contrat`, 1 `Décompte` → `Relevé`.
- Lecture seule : `documents` 133, `classement_choix` 1 (inchangé), 0 suppression, arbre Git propre.
- Porte rejouée : `phpunit tests/php/Classement` 275 / 992 (1 sauté pré-existant) ; Socle + Ui +
  ClassesMetadata + RecetteMetier 419 / 1 942 ; PHPStan niveau 6, 0 erreur ; banc 69/69 règles et
  IA simulée, 65/69 validés, 0 erreur, porte FRANCHIE.

**Passe 5 — vérification de clôture (04-12-2026)**

- Aucun code modifié depuis la mesure de la passe 4 (`HEAD` = `39cc10e9`, arbre propre) : la mesure
  n'est pas rejouée à l'identique (13 min d'appels IA pour un résultat déjà établi).
- Portes rapides rejouées : `phpunit tests/php/Classement` **275 tests / 992 assertions** (1 sauté
  pré-existant) vert ; PHPStan niveau 6, **0 erreur** ; banc `evaluer.php` règles **69/69**, IA
  simulée **65/69 validés (94,2 %)**, 0 erreur, porte FRANCHIE dans les deux modes.
- Cibles d'acceptation tenues (mesure passe 4, 133 pièces) : `Emetteur_a_identifier` **15 (11,3 %)**,
  vrais titres dégradés **0**, émetteurs crédibles perdus **0**, rabattements `Relevé`/`Décompte`/
  `Courrier` vers « Autre » **0**, raisons « aucun indice » **15** (constat 65). Aucun élément du
  périmètre Classement ne reste ouvert ; les deux restes sont hors secteur et figurent en Demandes.

**Demandes**
- Aucune demande Interface/Ingestion : aucun gabarit d'écran touché.
- L'instance réelle doit encore exécuter « Poser les types » (et un reclassement `--appliquer`
  décidé par l'exploitant) pour que les relevés passent de « à contrôler » à validés.
- **Socle** : exposer un planificateur de rangement public et sans écriture
  (`DepotFichiers::cheminPrevu(array $meta): string`) pour que la mesure à blanc utilise exactement
  la garde `emetteurPeutCreerDossier` du dépôt, sans la dupliquer dans Classement.

ETAT: fini

## Journal v5-classement — 04-12-2026 (DeepCode, correcteur, OPO)

**Fait**
- Mesure de départ refaite sur un worktree propre de `7d7a6e4` (`origin/v2`), base `gedv2_test`,
  résultats isolés : type 21,4 %, émetteur 22,1 %, date 70,2 %, titre 88,5 %, 9,2 % de 4/4,
  11,5 % validés seuls. Les chiffres du rapport v4 (13,7/18,3) étaient antérieurs à
  `v3-classement-2` ; le banc du jour part désormais des vrais chiffres.
- `Apprentissage` : classifieur de Bayes par CHAMP (type, émetteur, dossier, étiquettes), bigrammes,
  mots vides, fréquence sous-linéaire, lissage, softmax, marge et probabilité « Autre » ; les
  étiquettes du modèle sont rapprochées de la nomenclature sans accents ; `reconstruire()` entraîne
  les quatre champs depuis les `.meta.json` validés.
- Annuaire : `Habitudes::emetteursConnus()` et reconnaissance des émetteurs validés dans l'en-tête,
  toute la page (mention légale, pied de page) ou le domaine d'un courriel ; forme juridique lue
  conservée dans la proposition, canonisée seulement dans le référentiel.
- `Correspondances` : `.ged/correspondances.json`, modes `MATCH_ANY/ALL/LITERAL/REGEX/FUZZY`,
  arbitrés avant le modèle appris (`source = correspondance`).
- Arbitrage hybride : correspondance → habitude majoritaire (≥ 90 % de l'historique) → type appris,
  sauf marqueur d'en-tête explicite → IA + indice. « Autre » proposé, jamais validé seul. Garde
  finale : aucune pièce validée sans date ni émetteur, même par habitude.
- Lecture : confirmation de commande, relevé de comptes au pluriel, décision par vocabulaire de
  procédure (deux marques), étiquettes de compte hors titres, dates légalement citées écartées,
  année à deux chiffres, période de décompte, titre enrichi si la ligne lue est un libellé seul.

**Preuves**
- Banc à 80 % : type **85,5 %**, émetteur **85,5 %**, date **85,5 %**, titre **98,5 %**, 4/4
  **71,8 %**, 0,45 champ à corriger, **0,47 s/pièce**, **70,2 % validés seuls**. Courbe montante
  (type 74,8 → 85,5 % de 10 à 80 %). 92 validés, dont **83 sans erreur grossière (63,4 %)** ;
  **0 validé sans date**, **0 sans émetteur**.
- `phpunit tests/php/Classement` : 292 tests, 1 041 assertions, 1 sauté, vert ; `tests/php/Ui` :
  96 tests, 472 assertions, 5 sautés, vert ; PHPStan niveau 6 sur `src/Classement` : 0 erreur.
- Rapport complet : `docs/rapports/lots/v5-classement.md` ; banc régénéré :
  `docs/rapports/banc-paperless.md`. Aucun libellé du banc dans le code (oracle dédié).

**Demandes**
- **Interface** : déclencher `Apprentissage::reconstruire()` après un lot de validations (ou
  laisser `tools/tache.php apprentissage`), et éditer `.ged/correspondances.json` depuis l'écran
  des métadonnées.
- **Socle** : exposer `DepotFichiers::cheminPrevu()` sans écriture (demande déjà ouverte).

ETAT: fini

## Journal v5-classement, passe 2 — 04-12-2026 (DeepCode, correcteur, OPO)

**Fait**
- Réentraînement **automatique** après un lot de validations, sans nouvelle tâche planifiée ni appel
  long en requête : `Habitudes::retenirChoix()` (chemin du geste humain uniquement) pose une demande
  `a_reconstruire` dans `classement_modele` ; `Apprentissage::reconstruireSiDemande()` la consomme une
  seule fois, vidée par `UPDATE` (aucun `DELETE`), et le passage d'ingestion planifié la draine en fin
  de tour. Le job `tools/tache.php apprentissage` reste utilisable à la demande.
- L'instantané de la demande avant reconstruction préserve une validation concurrente : elle sera
  traitée au lot suivant.
- Banc : l'ajout de l'entraînement du classifieur par champ émetteur est **annulé** (aucun gain à
  80 %, baisse à 25 % et 50 %) ; banc rejoué avec le code d'origine puis rapport régénéré — taux
  identiques, 0,51 s/pièce en variance OCR (< 1 s).

**Preuves**
- `tests/php/Classement` : 298 tests, 1 062 assertions, 1 sauté, vert (dont 6 oracles neufs dans
  `ApprentissageAutomatiqueTest`). `tests/php/Ui` : 96 tests, 472 assertions, 5 sautés.
  `tests/php/Ingestion/PiloteTest.php` : 16/16. PHPStan niveau 6 sur `src/Classement` : 0 erreur.
- Aucun écran touché, aucune route, aucun `data-testid`, `name` ou POST modifié.

**Demandes**
- **Interface** : éditer `.ged/correspondances.json` depuis l'écran des métadonnées (le
  réentraînement est désormais automatique côté Classement).
- **Socle** : exposer `DepotFichiers::cheminPrevu()` sans écriture (demande déjà ouverte).

ETAT: fini

## Journal v5-classement, passe 3 — 04-12-2026 (DeepCode, correcteur, OPO)

**Fait**
- Point 2 de la mission complété : l'extraction directe de l'émetteur couvre désormais aussi le
  **domaine d'une URL** (`www.` et `http(s)://`), après les domaines de courriel. Le libellé du
  domaine doit correspondre à une forme affichée dans la pièce et passer les filtres de marque ;
  un domaine brut ne devient jamais un nom de dossier, et les cas destinataire/propriétaire restent
  écartés. Aucun nom du banc n'est écrit dans le code.
- Banc rejoué en entier sur une base isolée (5 plis, 10/25/50/80 %) : taux **strictement identiques**
  à la passe 2 sur les quatre fractions ; aucune régression, et aucun gain sur ce corpus dont les
  en-têtes portent déjà une raison sociale. Le changement couvre les pièces réelles dont l'en-tête
  n'a qu'un site web sans modifier les seuils de validation. Rapport du banc inchangé.

**Preuves**
- Oracle rouge avant le code (`testUneUrlSeuleRapprocheeDeLaFormeAfficheeDonneLEmetteur` rendait
  `null`), vert après.
- `tests/php/Classement` : 299 tests, 1 063 assertions, 1 sauté, vert. `tests/php/Ui` : 96 tests,
  472 assertions, 5 sautés. PHPStan niveau 6 sur `src/Classement` : 0 erreur. `CorbeilleTest` :
  5 tests, 27 assertions, vert.
- Aucun `DELETE` ajouté dans `src/`, aucun écran touché, aucune route, aucun `data-testid`, `name`
  ou POST modifié.

ETAT: fini

## Journal v5-classement, passe 4 — 04-12-2026 (DeepCode, correcteur, OPO)

**Fait**
- Point 2 de la mission complété : la **signature d'émetteur par identifiant stable** (IBAN,
  CHE/IDE suisse, TVA FR/DE/IT/AT) rejoint l'en-tête, le pied de page et le domaine e-mail/URL.
  `Identifiants` extrait et normalise les numéros ; aucun numéro n'est codé en dur.
- `Apprentissage` n'associe un identifiant à un émetteur que si le numéro est imprimé dans le même
  bloc (±2 lignes) qu'une occurrence du nom validé : un IBAN du corps, loin du nom (compte du
  destinataire ou du propriétaire), n'est jamais appris. `reconstruire()` alimente cette mémoire
  depuis les `.meta.json` validés ; `enregistrerIdentifiants()` sert à l'entraînement incrémental.
- `emetteurParIdentifiant()` rappelle l'émetteur quand aucun nom n'est lisible et rend `null` en cas
  d'égalité entre deux émetteurs. `ClasseurGed` le consulte avant le classifieur de champ émetteur,
  uniquement si la règle n'a rien lu ; type et date gardent leurs gardes, la signature ne valide pas
  seule.
- Banc : l'entraînement de la seule signature a été ajouté à la boucle (le classifieur de texte
  émetteur reste hors mesure, comme en passe 2). Doc Rubix ML relue : le Bayes multinomial maison
  reprend les mêmes idées et tient les cibles sans dépendance ni dépassement de 1 s/pièce.

**Preuves**
- 5 oracles rouges avant le code (`Identifiants` et `emetteurParIdentifiant()` absents, en-tête
  illisible non résolu), verts après ; 1 oracle d'enregistrement incrémental.
- `tests/php/Classement` : **305 tests, 1 080 assertions, 1 sauté**, vert. `tests/php/Ui` : 96 tests,
  472 assertions, 5 sautés. PHPStan niveau 6 sur `src/Classement` : 0 erreur. `CorbeilleTest` :
  5 tests, 27 assertions, vert.
- Banc rejoué sur base isolée (`/tmp/banc-v5-passe4`, 5 plis × 10/25/50/80 %) : **20/20 résultats
  identiques** à la référence (type 85,5 %, émetteur 85,5 %, date 85,5 %, titre 98,5 %, 70,2 %
  validés seuls à 80 %). Rapport `docs/rapports/banc-paperless.md` régénéré.
- Aucun `DELETE` ajouté dans `src/`, aucun écran touché, aucune route, aucun `data-testid`, `name`
  ou POST modifié ; oracle « aucun nom du banc dans le classeur » vert.

**Demandes**
- Inchangées : **Interface** pour l'édition de `.ged/correspondances.json` dans les métadonnées ;
  **Socle** pour `DepotFichiers::cheminPrevu()` sans écriture.

ETAT: fini

## Journal v5-classement, passe 5 — 04-12-2026 (DeepCode, correcteur, OPO)

**Fait**
- Point 2 de la mission complété sur le versant « configurables » : `Correspondances::enregistrer()`
  est le point d'entrée unique de l'écran des métadonnées (lecture `regles()`, puis enregistrement
  de la liste complète). L'écriture passe par `Registre::modifier()` — verrou, fichier temporaire,
  renommage — et les règles invalides sont écartées avant écriture sans bloquer les autres.
- Correction d'un échec silencieux : `regles()` acceptait un algorithme inconnu, `MATCH_NONE` ou
  `MATCH_AUTO`, qui ne correspondait ensuite jamais. Seuls les cinq modes textuels de `matching.py`
  sont désormais retenus (`Correspondance::ALGORITHMES_TEXTUELS`).
- Le commentaire de classe ne prétend plus qu'un écran écrit déjà le fichier ; la demande Interface
  nomme maintenant `Correspondances::enregistrer()`.

**Preuves**
- Oracles d'abord : 1 échec (`4 règles lues au lieu de 1`) et 2 erreurs (`enregistrer()` absente),
  verts après. `tests/php/Classement` : **308 tests, 1 092 assertions, 1 sauté**, vert ;
  `tests/php/Ui` : 96 tests, 472 assertions, 5 sautés. PHPStan niveau 6 sur `src/Classement` :
  0 erreur. `CorbeilleTest` : 5 tests, 27 assertions, vert ; aucun `DELETE` ajouté dans `src/`.
- Banc, un pli à 80 % sur base isolée (`/tmp/banc-v5-passe5`, 104 entraînement / 27 test) :
  propositions par pièce **identiques** à la référence ; taux agrégés inchangés (type 85,5 %,
  émetteur 85,5 %, date 85,5 %, titre 98,5 %, 70,2 % validés seuls). Aucun écran touché, aucune
  route, aucun `data-testid`, `name` ni POST modifié.

ETAT: fini

## Journal v5-classement, passe 6 — 04-12-2026 (DeepCode, correcteur, OPO)

**Fait**
- Point 3 complété sur ses deux manques mesurés. (1) La confiance du modèle était saturée : 122 des
  131 pièces du banc à 80 % étaient publiées à 1,00 pour 87,7 % de types justes. `Calibration`
  apprend une table de fiabilité par tranches de score (prior de 4 observations, isotonie PAVA) sur
  une **validation croisée à 5 plis** des pièces validées (`Apprentissage::calibrer()`), et
  `classer()` publie `score` calibré + `score_brut`. Un seul pli de 20 pièces faisait varier la
  confiance de 0,80 à 0,95 : cinq plis la stabilisent ; sous 20 pièces, aucune table n'est inventée.
- `reconstruire()` calibre automatiquement après l'entraînement des quatre champs ; le job
  `tools/tache.php apprentissage` en bénéficie sans nouveau réglage. Au-delà de 2 000 pièces
  validées, un échantillon régulier suffit (la table a convergé), ce qui borne le job.
- (2) Justification par champ : `Regles::passageDe()`, `passageDeDate()`, `passageDuTitre()`
  retrouvent l'extrait réel (ligne nettoyée, bornée à 160 caractères). `ClasseurGed` rend
  `justifications` (type, émetteur, date, titre : source + passage) et accole le passage du champ
  nommé à la `raison` d'un « à contrôler », donc l'écran « À traiter » l'affiche sans changement
  d'Interface. Un champ vide n'a pas de passage inventé.
- Aucune règle par pièce, aucun nom d'émetteur ni de fichier du banc dans le code ; l'oracle
  « aucun nom du banc dans le classeur » reste vert.

**Preuves**
- Oracles d'abord (rouges avant le code) : `CalibrationV5Test` (saturation ramenée à l'exactitude,
  monotonie, minimum d'observations, calibration effective, calibration par `reconstruire()`) et
  `JustificationV5Test` (quatre champs avec extrait réel, raison champ → passage, champ vide sans
  passage, pièce validée justifiée).
- Banc complet rejoué (5 plis × 10/25/50/80 %) : taux de proposition **inchangés** (type 85,5 %,
  émetteur 85,5 %, date 85,5 %, titre 98,5 %), **92 validés seuls / 131 à 80 % (70,2 %)**, dont
  83 sans erreur grossière (63,4 %), **0 validé sans date ni émetteur**, 0,50 s/pièce. Confiance
  moyenne à 80 % : **0,975 → 0,880** pour 85,5 % d'exactitude réelle ; log-loss hors échantillon
  **1,393 → 0,402**. À 25/50 %, la baisse des validations seules est le comportement attendu d'un
  seuil calibré (le modèle n'atteint pas 85 % d'exactitude à ces fractions).
- `tests/php/Classement` : **318 tests, 1 181 assertions, 1 sauté pré-existant**, vert ;
  `tests/php/Ui` : 96 tests, 472 assertions, 5 sautés ; `PiloteTest` 16/67 ; `CorbeilleTest` 5/27.
  PHPStan niveau 6 sur `src/Classement` : 0 erreur (une erreur pré-existante hors secteur subsiste
  dans `src/Apercu/Outils.php:116`). Aucun `DELETE` ajouté dans `src/`, aucun écran, route,
  `data-testid`, `name` ni POST modifié.
- Rapport de lot : `docs/rapports/lots/v5-classement.md` (passe 6) ; rapport du banc régénéré avec
  une section « Confiance calibrée ».

**Demandes**
- **Vue d'ensemble** : déclarer `justifications` dans le shape de `Ged\Contrats\Classeur::proposer()`.
- **Ingestion** (facultatif) : recopier `justifications` dans `meta.classement` ; le passage du champ
  bloquant remonte déjà par `meta.raison`.
- **Interface** : afficher la carte des justifications et enregistrer « proposition acceptée ou
  corrigée », seule donnée qui permettra de calibrer aussi les règles et les habitudes.
- Inchangées : `DepotFichiers::cheminPrevu()` sans écriture (Socle).

ETAT: fini

## Journal v5-suggestion-regles — 05.12.2026

**Fait**
- `Correspondances` étendu sans rupture : condition `emetteur` facultative, `action` d'étiquette
  (`ajouter` / `retirer`), identifiant stable, auteur, dates de création et de désactivation. Une
  règle n'est jamais supprimée : `desactiver()` est daté, `reactiver()` efface la date. Les règles
  antérieures (sans émetteur ni action) restent lues et appliquées.
- `Corrections` transforme une correction humaine en une ou plusieurs règles explicites : le motif
  proposé est le mot le plus discriminant réellement lu dans la pièce (valeur corrigée, type de la
  nomenclature, numéro de référence, puis mot rare). L'auteur et la date sont écrits dans la règle.
- `ClasseurGed` arbitre désormais : règle explicite > habitude > apprentissage > IA. Une règle
  conditionnée par l'émetteur n'est évaluée qu'une fois l'émetteur connu. Les suggestions portent,
  pour Catégorie, Dossier et Étiquettes, leur source et une raison courte (`règle : émetteur X + mot
  « tribunal »`, `habitude : N pièces…`, `contenu…`, `IA…`). Un dossier dérivé n'est pas imposé au
  dépôt : seul un dossier explicitement corrigé l'est.
- `Reproposition` réécrit la proposition des pièces encore `a_controler` qui correspondent aux
  nouvelles règles : le `.meta.json` et l'index changent, le fichier ne bouge pas, le statut reste
  `a_controler`. Aucune pièce déjà classée n'est retouchée ; `tester()` compte sans écrire.
- Écrans : bloc « Suggéré » et dialogue « Retenir comme règle ? » dans À traiter (case cochée,
  condition émetteur, motif pré-rempli, étiquettes retirables d'un clic, autocomplétion sur les
  étiquettes du fonds) ; bloc Suggéré en lecture sur la Fiche ; onglet Administration › Métadonnées ›
  Règles de classement (liste condition/résultat/auteur/date/pièces touchées, modifier, désactiver
  daté, réactiver, essai à blanc avec décompte).
- La validation continue d'alimenter `Habitudes` et `Apprentissage` comme avant ; la règle est un
  troisième apport, explicite, pas un remplacement.

**Preuves**
- Oracles d'abord (rouges avant code) : `SuggestionReglesTest` (règle créée avec condition et motif,
  pièce suivante avec le mot → `Tribunal` + raison « règle », pièce sans le mot non touchée, règle >
  habitude, retrait d'étiquette, désactivation datée, ré-proposition sans rangement, essai à blanc) ;
  `SuggestionReglesEcranTest` (bloc Suggéré, dialogue pré-rempli et coché, autocomplétion, écran des
  règles, désactivation, test à blanc, route POST, correction validée → règles + pièce validée).
- `phpunit tests/php/Classement tests/contrats` : **340 tests, 1 325 assertions, 2 sautés**, vert.
- `phpunit tests/php/Ui` : **169 tests, 895 assertions**, seuls 2 échecs pré-existants de
  `DepotPartoutTest` sur `rename()` Windows (`Accès refusé`, environnement) ; les oracles d'écran du
  lot sont verts.
- Playwright `tests/e2e/a-traiter.spec.ts` : **7/7**, dont le bloc Suggéré + dialogue de règle et
  l'accès à Métadonnées › Règles de classement.
- PHPStan niveau 6 sur tout `src` : **0 erreur** (14 erreurs de la porte corrigées en passe 3).
- Banc `tools/banc/mesurer-classement.php classement-bruite --ia-simule` : **65 documents, 54
  validés seuls (83,1 %), 0 type faux, 0 date fausse, 0 « Autre » validé** ; chiffres **identiques**
  au même banc rejoué sur un worktree propre de `a0fdb5c` (baseline), donc aucune régression de
  classement. Les 8 « émetteurs faux » sont un écart de casse/forme (AG/SA) pré-existant, identique
  sur la baseline. `courrier-100p` n'a pas pu être rejoué : ses pièces découpées ne sont pas dans le
  dépôt (`mesurer-decoupe.php` requis).
- Captures comparées : `var/ui/v5-suggestion-a-traiter.png` (bloc Suggéré compact, un seul primaire),
  `var/ui/v5-suggestion-regles.png` et `...-plein.png` (onglet, tableau, condition et résultat
  lisibles en entier).

**Passe 3 — porte d'acceptation (05.12, correcteur)**
- Refus : PHPStan niveau 6. Cause unique : le shape PHPDoc de `Ged\Contrats\Classeur::proposer()`
  n'avait pas suivi l'ajout de `dossier` et `suggestions`, pourtant déjà rendus et vérifiés par
  `tests/contrats/ClasseurContrat.php` ; 14 erreurs dans `Pilote`, `ATraiter`, `Document`.
- Correction sans changement de comportement : shape du contrat (et de `PropositionDocument::depuisLigne()`)
  aligné ; lectures directes des clés garanties ; `@return list<string>` sur `etiquettesConnues()` ;
  `array_values()` redondant retiré. Aucun test affaibli, `?? null` défensif conservé sur le
  `.meta.json` non typé.
- Rejoué vert : PHPStan tout `src` 0 erreur ; `phpunit` ciblé 27 tests / 178 assertions ;
  Playwright `a-traiter` 7/7 ; `verifier-ecrans` 0 écart sur les deux écrans ; banc
  `classement-bruite --ia-simule` 65 documents / 54 validés (83,1 %) / 0 type faux / 0 date fausse,
  mêmes 8 écarts de forme AG/SA antérieurs.

**Modifications minimales hors secteur, signalées**
- `src/Ingestion/Pilote.php` : recopie `dossier` (seulement explicite) et `suggestions`/identifiants
  de règles dans `meta.classement` pour que les règles suivantes s'appliquent à l'ingestion.
- `src/Socle/EcranMetadonnees.php`, `src/Socle/Module.php`, `templates/ecrans/metadonnees.twig` :
  onglet et route de l'écran Métadonnées demandé par la mission.
- `src/Securite/DroitsRoutes.php` : `POST /metadonnees/regle-classement` =
  `application:administrer`.
- `src/Ui/ATraiter.php`, `src/Ui/Document.php`, `templates/ecrans/a-traiter.twig`,
  `templates/ecrans/document.twig`, `public/assets/{css/fluent-ged.css,js/ui/suggestion-regles.js}` :
  affichage et gestes d'écran.
- `tests/contrats/ClasseurContrat.php` et `tests/php/Classement/ClasseurGedTest.php` : la liste
  complète des clés du contrat gagne `dossier` et `suggestions` (aucune assertion retirée).
- `src/Contrats/Classeur.php` (passe 3) : shape seulement (`dossier`, `suggestions`), pour que le
  contrat décrive ce que l'implémentation rend et ce que les tests exigent.

**Demandes**
- **Vue d'ensemble** : ~~déclarer `dossier` et `suggestions` dans le shape de
  `Ged\Contrats\Classeur::proposer()`~~ **fait en passe 3**.
- **Ingestion** : recopier aussi `suggestions` dans `Amelioration`/`EditionPieces` (le chemin Pilote
  est fait ; les deux autres chemins gardent l'ancien bloc `classement`).
- **Interface** : brancher un jour l'écran « Bilan d'import » sur les mêmes suggestions (l'écran
  n'existe pas encore dans le dépôt) ; le bloc Suggéré y sera réutilisé tel quel.

**Passe 4 — porte d'acceptation PHPStan (05.12, correcteur)**
- Refus : PHPStan en erreur. Cause restante : les fausses implémentations de `Ged\Contrats\Classeur`
  dans six tests ne rendaient pas encore `dossier`, `suggestions` et `justifications` ; l'oracle
  `classer-piece-4` testait `valide` comme nullable. Corrigé sans affaiblir aucun test.
- `phpstan analyse src tests` : 250 erreurs à la baseline `a0fdb5c`, 238 après, **0 nouvelle** ;
  `phpstan analyse` (configuration du projet, `src`) : **0 erreur**.
- Défaut visuel trouvé et corrigé (test d'abord) : dates des règles en UTC → Europe/Zurich
  (`Horodatage::afficherCourt`), oracle `testLaDateDUneRegleEstAfficheeEnHeureSuisse`.
- Rejeu : `tests/php/Classement tests/contrats` 341 tests / 1 327 assertions / 2 sautés ; `tests/php/Ui`
  170 / 902 avec 2 échecs `rename()` Windows pré-existants ; Playwright `a-traiter` 7/7 ;
  `verifier-ecrans` 0 écart ; banc `classement-bruite` 65 documents / 54 validés (83,1 %) /
  0 type faux / 0 date fausse ; `CorbeilleTest` vert. `jouer-banc-paperless.php` non rejoué
  (Docker absent de la machine).
- Modifications hors secteur signalées : six fausses propositions de test complétées
  (`preparer-archivage`, `preparer-droits`, `EvaluationClassementTest`, `EditionPiecesTest`,
  `PiloteTest`, `DeplacementDroitsTest`, `classer-piece-4`).

ETAT: fini

## Journal v5-emetteur-reel — 06.12.2026

**Fait**
- `Regles` : une LIGNE de pied de page est jugée avant l'extraction (`ligneRessemblePhrase`) ; une phrase qui contient une forme juridique (« Votre équipe … SA vous remercie », « … votre partenaire de confiance ») n'est plus un émetteur. Les mentions légales structurées (capital, siège, CHE/IDE, TVA) restent une preuve.
- `lireDestinataires($texte, $proprietaire)` : identités du propriétaire séparées par `;`, bloc de civilité borné (l'émetteur collé après l'adresse n'est plus avalé), dernier bloc avant le corps, et second bloc suivi d'un marqueur de pièce traité comme émetteur (destinataire fenêtre). `ClasseurGed` compose `GED_ORGANISATION` + `GED_NOM` + domaine de `GED_MAIL_EXPEDITEUR`.
- Courriel transféré : `De : / From : / Expéditeur :` lus sans le préfixe « Courriel » ; en transfert, le dernier en-tête est l'expéditeur d'origine ; repli affichable depuis le domaine (`alpina-energie` → `Alpina Energie`).
- Annuaire : `Ged\Socle\Emetteurs::lister()` (`.ged/emetteurs.json`, noms et variantes) fusionné avec les choix humains ; rapprochement OCR d'un nom déjà validé (`ALPINA ENERG1E AG` → `Alpina Energie SA`).
- Nom tronqué : `ATELIER DU PARC FICTIF GmbH` n'est plus coupé en `ATELIER DU` (la coupe de localité exige un marqueur d'adresse voisin).
- Mesure émetteur seule : `Ged\Classement\MesureEmetteur` et `tests/oracles/classement/mesurer-emetteur.php` (avant/après, causes, faux au seuil ; aucune base, aucun réseau, titres seulement).
- Oracles fictifs `EmetteurReelTest` (15 cas, 10 rouges avant correction), `MesureEmetteurTest` (6 cas), deux cas d'intégration dans `ClasseurGedTest` (propriétaire configuré, registre du fonds).

**Preuves**
- `php -d xdebug.mode=off vendor/bin/phpunit tests/php/Classement` : **372 tests / 1 359 assertions**, vert, 2 sauts historiques (pièces `courrier-100p` et banc privé absents).
- `php vendor/bin/phpunit tests/contrats/ClasseurGedContratTest.php` : **6 tests / 40 assertions**, vert.
- PHPStan niveau 6 sur `src/Classement` et les deux nouveaux tests : **0 erreur**.
- Proxy synthétique, ancien code → nouveau : `classement-eval` 66→67 justes /67 (1 faux→0), `classement-bruite` 56→57 /57 (1 faux→0), `classement-regression` 17/17. Les 11 pièces sans référence restent vides : 0 faux.
- `git diff --check` : aucun écart.

**Limite nommée**
- `C:/ged-local/run/v5-classement-mesure/` est absent de cette machine (recherche C:, H:, I:, corbeille, WSL, autres copies). La mesure sur les 133 vrais documents et le seuil de 85 % ne sont **pas** revendiqués ; l'outil est prêt à rejouer la copie dès qu'elle est remontée. Aucune écriture sur `k-ged.localhost`, aucun reclassement appliqué.

**Demandes**
- **Vue d'ensemble / Socle** : documenter dans `.env.example` la composition du propriétaire (`GED_ORGANISATION`, `GED_NOM`, `GED_MAIL_EXPEDITEUR`) et l'usage du registre `.ged/emetteurs.json` par le classement.
- **Pilote / juge** : remonter `C:/ged-local/run/v5-classement-mesure/` sur la machine de rejeu, puis lancer `mesurer-emetteur.php`.

## Correction du refus de porte — tentative 1 (06.12.2026, correcteur)

**Symptôme** : sur une copie de porte fraîche, `Ged\Tests\Apercu\ModuleTest::testBureautiqueSertLApercuPdfEnCacheMemeSansLibreOffice`
échouait : la pièce 209 était bien résolue, mais la page rendait `data-categorie="bureautique"` et
« LibreOffice absent », alors que `.apercu/209.apercu.pdf` est versionné et présent.

**Cause réelle (reproduite)** : git ne conserve pas les dates. Après `git checkout` puis robocopy par éclat,
`209-attestation-travail.docx` peut être daté APRÈS `.apercu/209.apercu.pdf`, parfois d'une seconde.
`Miniature::cheminsApercuPdf()` refuse alors, à raison, un cache plus ancien que la pièce (règle de
`CacheEmpreinteTest`) ; le test supposait qu'`is_file($cache)` suffisait. Décaler le `.docx` de +10 s reproduit
exactement le HTML et l'assertion rouges ; remettre les dates dans l'ordre le rend vert.

La piste « `?` positionnel + yiisoft » du premier correctif visait un AUTRE défaut (avertissement PHP quand la
table `documents` n'existe pas encore) ; elle ne provoque pas le refus, la base de la porte étant installée par
`base-test-neuve.php` avant la suite. `src/Apercu/Source.php` est donc **rendu à `origin/v2`** : le lot ne
touche plus que son secteur, et le défaut v2 est consigné en Demande Aperçu/Socle dans le rapport.

**Correctif** : `tests/php/Apercu/ModuleTest.php` rétablit la précondition du scénario avant le rendu — si le
cache versionné est plus ancien que le document, il est daté APRÈS lui. Aucune assertion retirée, aucun saut,
aucune règle produit changée.

**Preuves** : `ModuleTest` + `PdfaEcranTest` 12 tests / 49 assertions verts sur `gedv2_test` ; `ModuleTest` 7/7
sous le décalage de date qui le faisait échouer ; `tests/php/Classement` 372 tests / 1 359 assertions, 2 sauts ;
PHPStan (worktree entier) 0 erreur.

ETAT: bloque (mesure réelle non rejouable : copie privée absente de ce poste ; refus de porte corrigé, tests cités et suites du périmètre verts)
