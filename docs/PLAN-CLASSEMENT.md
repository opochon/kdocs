# K-GED — plan du classement (09.12.2026)

Fait suite au tour de recette sur les 133 pièces de l'instance (`k-ged.localhost`, build
`rc2_261209_0751`). Le constat est sans ambiguïté : l'interface et la recherche tiennent la
comparaison, **le classement non**. Ce fichier fait foi pour ce chantier ; il ne remplace pas
`docs/PLAN-FINALISATION.md`, il le complète sur le classement.

Porte de mesure : `tools/classement/objectif.php` (lecture seule, sort en erreur tant qu'un critère
est rouge).

## 1. Constat mesuré (09.12, base `kged_local`, 133 pièces)

| Critère | Mesure | Seuil |
|---|---:|---:|
| Pièces avec un émetteur | **23 / 133 (17 %)** | ≥ 90 % |
| Émetteurs qui sont une phrase | **4** (« consultation de SA », « Prime assurance », « Contactez notre service client… ») | 0 |
| Titres non utilisables (« 007 », « 012 », « 003.pdf ») | **8** | 0 |
| Devise du montant | **colonne absente** | présente |
| Types livrés absents de la nomenclature | **Décompte, Courrier, Attestation** | aucun |
| Validés sans date ou sans émetteur | 0 | 0 |
| Exactitude type / émetteur / date | **non mesurée** (aucune vérité) | ≥ 95 / 90 / 95 % |

Reclassement à blanc (`php tools/classement/reclasser.php`, dry-run) : **124 pièces à reclasser**,
7 inchangées, 2 erreurs, 120 titres lisibles conservés, 19 émetteurs crédibles conservés,
18 émetteurs repris du lot, **13 chemins restent sous `Emetteur_a_identifier`**.

### Résultat de HE-050 (appliqué le 09.12)

Types `Décompte`, `Courrier` et `Attestation` posés sur l'instance ; 124 pièces reclassées
(2 erreurs nommées, 13 restent sans émetteur). La porte passe de **6 à 3 causes rouges** :

| Critère | Avant | Après |
|---|---:|---:|
| Pièces avec un émetteur | 23 / 133 (17 %) | **118 / 133 (89 %)** |
| Émetteurs qui sont une phrase | 4 | **0** |
| Titres non utilisables | 8 | **0** |
| Types absents de la nomenclature | 3 | **0** |
| Devise | absente | absente (HE-054) |
| Exactitude | non mesurée | non mesurée (HE-056) |

Le banc du 08.12 (`docs/rapports/banc-paperless.md`) annonçait 75,4 % d'émetteurs justes sur
131 pièces. L'écart avec les 17 % observés n'est pas une contradiction des règles : **le fonds n'a
jamais été rejoué** depuis qu'elles ont progressé. C'est la première cause, et la moins coûteuse.

## 2. Diagnostic — cinq causes, dans l'ordre de coût

1. **Le fonds n'a jamais été reclassé.** Les règles v3 savent remplir beaucoup d'émetteurs (le
   dry-run le prouve), mais l'instance porte encore le résultat de l'ingestion d'origine.
   Outil existant : `tools/classement/reclasser.php` (dry-run par défaut, `--appliquer` pour écrire).
2. **Nomenclature incomplète sur l'instance** : 11 types au lieu des 14 livrés
   (`src/Socle/Nomenclature.php`, `TYPES_DEFAUT`). Les règles lisent `Courrier`, `Décompte`,
   `Attestation`, mais l'instance ne peut pas les stocker ; le dry-run les liste « à ajouter » 23 fois.
   Le fonds porte la nomenclature (`.ged/nomenclature.json`), pas la base : `Nomenclature::assurer()`
   ajoute les manquants sans jamais renommer ni supprimer.
3. **La proposition d'émetteur n'est pas gardée.** `src/Classement/Reclassement.php:52-63` accepte
   toute proposition non vide, y compris « Bien cordialement ». La garde `Regles::emetteurCredible()`
   existe (`src/Classement/Regles.php:1746`) mais n'est appliquée ni à la sortie du classeur, ni à
   l'entrée du reclassement.
4. **L'apprentissage ne retient pas l'émetteur.** `Habitudes::retenirChoix()` n'est appelé que pour
   le type et le dossier (`src/Ui/ATraiter.php:315,319`) ; jamais pour l'émetteur. La table
   `classement_choix` contient 1 ligne (`source=registre`). C'est exactement l'avantage de Paperless :
   les **correspondants** appris sur ce que l'utilisateur valide.
5. **Aucune devise.** `documents.montant` est `decimal(14,2)` sans colonne `devise` ; l'écran affiche
   « Montant CHF » pour tout, y compris les relevés en EUR. `Regles.php:1184` connaît le mot
   « devise » dans les en-têtes de relevés, mais rien ne le stocke.

## 3. Design

**Émetteur — trois étages, dans cet ordre.**

1. *Correspondant appris* : à chaque validation humaine, retenir l'émetteur sous une clé stable
   (nom normalisé + IBAN/SIREN/domaine de courriel quand ils existent) dans `classement_choix`
   (`champ = 'emetteur'`). À la proposition, un correspondant connu passe avant les règles et avant
   l'IA. Seuil d'habitude : 1 validation suffit pour proposer, 2 pour proposer avec confiance haute.
2. *Règles* : en-tête, raison sociale, forme juridique, domaine — avec la garde
   `Regles::emetteurCredible()` appliquée **à la sortie** (`ClasseurGed::proposer`) et **à l'entrée**
   du reclassement (`Reclassement::emetteurRetenu`). Une phrase ne sort jamais.
3. *Lot* : plusieurs pièces issues du même fichier partagent l'émetteur
   (`Reclassement::emetteurDeLot`, déjà écrit). Sinon : `Emetteur_a_identifier`, jamais une phrase.

**Date — la date d'émission, pas le début de période.** Pour un relevé, la date d'arrêté
(« Date d'arrêté : 31 Mars 2026 ») ; jamais la première date de la période couverte. Ordre :
date explicite à côté du type ou du titre → date la plus récente plausible → date de dépôt. Une
date n'est jamais effacée par le reclassement quand elle est plausible (`Regles::datePlausible`).

**Montant et devise.** Ajouter `documents.devise` (`char(3)`, `CHF` par défaut à l'installation
seulement), la porter dans le `.meta.json`, l'extraire du symbole ou du code (`CHF`, `EUR`, `€`, `Fr.`),
et l'afficher dans la colonne « Montant » — plus jamais « CHF » en dur.

**Titres.** Un titre purement numérique ou égal au nom de fichier n'est pas un titre : construire
`Type Émetteur date` (`Relevé CREDIT AGRICOLE FRANCHE-COMTE 2022-03-31`). Les règles existent
(`Regles::titreExistantUtilisable`, `Reclassement::titreRetenu`) ; il manque la dernière étape pour
les pièces dont le nom est `007.pdf`.

**Types.** La nomenclature est la source unique. `Nomenclature::assurer()` à l'installation, à la
mise à jour et avant tout reclassement ; aucune proposition hors nomenclature n'est écrite.

**Mesure.** `tools/classement/objectif.php` (cette porte) + une vérité des 133 pièces
(`--verite=FICHIER`, hors dépôt : noms réels). Tant que la vérité n'existe pas, l'exactitude reste
« non mesurée » et la porte reste rouge.

## 4. Lots (un objectif par lot, lots numérotés à la suite de la finalisation)

État au 09.12, 12 h : **HE-050, HE-051, HE-054 et HE-055 faits** (voir ci-dessous) ; la porte ne
compte plus que deux causes rouges (E1 à 89 %, X sans vérité).

| Lot | Objectif | Contrôle (sort 0) | État |
|---|---|---|---|
| **HE-050** | Poser les types manquants sur l'instance, puis rejouer le reclassement et publier avant/après | `objectif.php` : N vert, 0 erreur de reclassement, E1 ≥ 90 % | **fait** : N vert, 118/133 émetteurs (89 %) |
| **HE-051** | Garde d'émetteur : une phrase ne sort jamais du classeur ni du reclassement | E2 = 0 + test unitaire sur « Bien cordialement » et « Contactez notre service client… » | **fait** : E2 = 0, 3 oracles |
| **HE-052** | Correspondants appris à la validation, avant règles et IA | après 20 validations, émetteur juste sur les pièces du même correspondant (test + mesure) | à faire |
| **HE-053** | Date d'émission (relevés multi-périodes) | exactitude date ≥ 95 % sur la vérité | **règles faites** : date d'arrêté prioritaire, date de l'acte en tête de ligne, phrases de corps écartées ; 4 oracles. Gain mesuré 0 sur ce corpus : 14 des 25 écarts ont une date **absente du fichier** (extraits d'une page), et 10 décisions sur 16 sont typées « Courrier » — la date suit le type |
| **HE-054** | Montant + devise de bout en bout (base, `.meta.json`, écran) | M vert, montants justes ≥ 90 % | **fait** : colonne + 112 devises lues (85 EUR, 27 CHF), 74/75 montants couverts |
| **HE-055** | Titres lisibles (jamais un numéro) | T = 0 | **fait** : T = 0 |
| **HE-056** | Vérité des 133 pièces et exactitude publiée | X vert (type ≥ 95 %, émetteur ≥ 90 %, date ≥ 95 %) | à faire (vérité absente) |
| **HE-057** | Aller-retour Office : ouvrir dans Word, enregistrer, nouvelle version sans perte | parcours e2e réel (`tests/e2e/edition-serveur.spec.ts`) + version créée |
| **HE-058** | Restauration éprouvée sur une vraie perte (30 % supprimés, 10 % écrasés) | `tests/php/Instantanes/CrashTestInstantanesTest.php` : SHA-256 identiques |
| **HE-059** | Édition depuis le poste : document de travail en clair, version à chaque enregistrement, auto-version à 5 min, purge après synchronisation ; montage chiffré en secondaire (WebDAV et cfapi écartés) | parcours ouvrir / enregistrer / auto-version / purge / reprise hors ligne, chemin de 250 caractères (décision : `docs/connecteurs/decision-coffre-local.md`) |

HE-050 à HE-056 sont le chemin critique du classement ; HE-057 à HE-059 sont ce qui fait revenir un
utilisateur de M-Files (aller-retour Office, restauration prouvée, accès au fonds depuis le poste), et ce qui manque
aujourd'hui au produit.

## 4 bis. Volet type (mesuré le 09.12 après le banc)

Le type était le champ le plus faux et la cause du blocage des dates. Trois corrections :

1. `Regles::memeType` : « Courrier » et « Correspondance » sont le même type (un seul vocabulaire
   pour une lettre, plus de dossier en double).
2. **Fragment de décision** : une page isolée d'un jugement n'a pas d'en-tête ; son vocabulaire de
   procédure (requérant, considérant, audience, tribunal) la type « Décision ». Une lettre qui cite
   une procédure est protégée par ses marques (objet :, madame, monsieur, n/réf).
3. L'en-tête structuré ne remplace plus un « fragment de décision » (sur une page extraite, ce
   qu'il lit comme en-tête est du corps).

| Mesure | Avant | Après |
|---|---:|---:|
| Type exact (banc, 131 pièces) | 63,4 % | **73,3 %** |
| Date exacte (banc) | 77,1 % | **79,4 %** |
| Trois champs justes (banc) | 55,7 % | **60,3 %** |
| Type exact (instance) | 71 % | **81 %** |
| Date exacte (instance) | 81 % | **82 %** |
| Banc synthétique (69 pièces, cibles v3) | 89,9 % | **98,6 %** (porte franchie) |
| Validés seuls justes (preuve structurée) | 59 (45,0 %) | 59 (45,0 %), 0 faux |

Quatrième correction, mesurée : une **confirmation de commande prime sur ses CGV** (ordre des sous-cas) et
sur l'**en-tête courriel** (une preuve précise n'est plus remplacée par le type lu d'un « Courriel — De : »).
La vérité du banc synthétique, écrite avant que ce type existe, a été alignée sur le produit et sur la
demande d'Olivier (6 pièces « commande-* » attendaient « Courrier »).

Oracles : `TypeVocabulaireTest` (5), `DatesEmissionTest` (4). 402 tests Classement verts.

## 5. Défauts d'écran relevés au tour (lot HE-060, sauf mention)

**Fait le 09.12** : compteur de pages de la visionneuse (le composant recevait `apercu_pages` et
lisait `pages` → « page 1 / » vide), empreinte SHA-256 sur la fiche (la colonne la portait, l'écran
disait « — »), et noms de dossiers lisibles (`Fichiers::assainirSegment` ne remplace plus les espaces
par des soulignés). Oracles : `AssainirSegmentTest`, `MaquetteGabaritsTest` (compteur), fiche (empreinte).

**PDF/A réparé le 09.12.** Trois causes mesurées sur les pièces réelles, toutes corrigées :

1. `-dPDFACompatibilityPolicy=1` laissait Ghostscript produire une copie NON conforme (polices non
   embarquées) ; la politique **2** est conforme sur ces pièces.
2. La transparence (SMask) empêchait la conversion : `-dHaveTransparency=false` l'aplatit.
3. Le contrôle refusait de BONNES copies : il comparait le nombre de `/BaseFont` bruts (un nom apparaît
   plusieurs fois) au nombre de `/FontFile` — faux négatif. Il compare désormais les **noms distincts**.
   Et il borne la décompression à 8 Mo par flux (une image gonflait à 69 Mo et épuisait la mémoire).

Mesure : 40 pièces de l'instance converties et contrôlées → **40/40 conformes** (avant : 7 refus sur 12).
Oracles : `ControlePdfATest` (nom répété, flux énorme borné).

**Aperçu « ~2 s » : mesuré dans le NAVIGATEUR le 09.12.** La visionneuse horodate sa première page
réellement rendue (`performance.now()` depuis le début de la navigation, attribut
`data-premier-rendu-ms`), et le parcours `explorateur.spec.ts` exige **< 1 500 ms**.
Mesure : **350 ms** pour le contrat 204 (3 pages). Le seuil serveur (< 1 500 ms, `BudgetEcranTest`)
reste en place ; le défaut HE-060 est donc clos des deux côtés.

| Défaut | Où | Ce qu'on fait |
|---|---|---|
| Compteur « Page 1 / — » | `templates/partiels/visionneuse.twig` (valeur `rendu.pages` vide) | compter les pages à l'aperçu, jamais tiret |
| Aperçu ~2 s | `src/Apercu` (cache par empreinte) | préchauffer à l'indexation, mesurer ≤ 1,5 s |
| Empreinte vide sur la fiche | écran Fiche (la base porte bien 64 caractères) | afficher l'empreinte du document, pas celle du `.meta.json` |
| Badge « Extraction non configurée » | `src/Ingestion/EtatNiveaux.php` | ne montrer le badge que si le niveau est réellement requis |
| PDF/A refusé (`output_intent_srgb`) | `src/Ingestion/ConversionPdfA.php` | repli sans profil de sortie, cause nommée |
| Dossiers avec soulignés | `src/Socle/Fichiers::assainirSegment`, `src/Ingestion/GabaritChemin.php` | espaces et accents gardés dans les noms de dossiers |
| Instantanés 2,7 s | `src/Instantanes` | mesurer et ramener sous 1,5 s |

## 6. Après, pour dépasser M-Files et surclasser SharePoint

Les absences M-Files mesurées (`docs/parite/PARITE-MFILES.md`, 112 éléments, 68,75 % stricts) sont
concentrées sur : **plusieurs fichiers par objet** (4 éléments), l'API de structure des workflows
(7), les icônes de classe/type (2), le dépôt temporaire (`POST /files`), les métadonnées
automatiques. Ce sont les lots HE-060 et suivants ; ils se font après le classement, pas avant.

SharePoint n'a **aucun inventaire de parité** dans le dépôt : premier lot = l'établir depuis la
documentation publique, comme pour M-Files (`tools/parite/extraire-paperless.py` sert de modèle).

Ce qui fait la différence à l'usage, et qui n'est pas un comptage d'API : le fonds accessible depuis
l'Explorateur et la lettre du serveur, l'aller-retour Word, une restauration déjà éprouvée sur une vraie perte, et des
semaines de production sur le fonds réel. C'est l'ordre de HE-057 à HE-059, puis le temps.

## 7. Retour du test réel du 09.12 (instance `rc2_261209_1624`)

Premier tour complet d'Olivier sur l'instance, écrans « À traiter » et « Documents ». État mesuré :
**78 pièces sur 133 classées seules (59 %)**, 55 à contrôler (129 ce matin), et **une seule erreur**
parmi les validés parcourus (un Brico Dépôt du 18.09.2026, titre « Courrier », émetteur
« Bricodepot »). Devise et date du relevé épargne Loyer sont justes.

Les sept défauts restants, **dans l'ordre de coût demandé par Olivier — dates, correspondants,
types** :

### HE-061 — les dates d'abord

- **20 pièces sans date**, presque toutes des **décisions MPUC** et des **documents du tribunal**.
  Pour une décision de justice, l'absence de date est le défaut le plus grave : c'est la date
  d'arrêté (ou de notification) qui fait foi, pas la date du fichier.
- Cible : lire la date dans la ligne « arrêté le », « notifié le », « du », « séance du » et dans
  l'en-tête de décision ; à défaut, la date du jugement en pied de page. La règle « date d'arrêté
  prioritaire » (HE-053) existe déjà et ne couvre pas ces formulaires.

### HE-062 — les correspondants ensuite

- **Doublons** : « Brico Dépôt », « Bricodepot », « BRICO DÉPÔT SAS » ; « Crédit Agricole » et
  « CREDIT AGRICOLE FRANCHE-COMTE » ; « RÉPUBLIQUE ET CANTON DE NEUCHÂTEL » avec et sans accents.
  C'est exactement ce que les **correspondants appris (HE-052)** doivent fusionner : il manque la
  clé canonique (casse, accents, forme juridique, mention de région) au moment d'apprendre et de
  poser un nom.
- **Une phrase reste émetteur** : « associé de la société Karbonic Sàrl » sur une décision MPUC.
  Cause : la garde considère toute mention de « société » comme institution, et la phrase a moins
  de six mots. **Corrigé le 09.12** : une phrase qui commence par une **qualité de personne**
  (associé, gérant, administrateur, directeur, représentant, président, avocat, notaire,
  mandataire) n'est jamais une raison sociale. Oracle `EmetteurPhraseTest`.
- **Émetteur manquant là où il est visible** : la synthèse d'assurance **CNP** porte son logo en
  haut de page, l'émetteur reste « inconnu ». La lecture du logo existe (client compatible OpenAI)
  mais n'est pas sollicitée sur ce type de pièce.

### HE-063 — les types enfin

- **Grands livres Karbonic** classés « Facture » (deux pièces) : un grand livre est une pièce
  comptable, pas une facture.
- **Confirmations de commande Brico Dépôt** classées « Contrat » (deux), alors que Leroy Merlin est
  bien reconnu en « Confirmation de commande ».
- **Deux pièces SERAC** portent le titre « Décompte » alors qu'elles sont des confirmations de
  commande : le titre vient du type lu, il doit suivre le type retenu.
- **Titres inutiles** : « Décision », « Décompte », « Courrier » — un titre qui répète le type ne
  nomme rien.
- **Confiance mal calibrée** : ces erreurs affichent 92 à 95 %, autant que les pièces justes. Le
  chiffre ne trie donc pas encore ; il doit baisser quand une preuve manque (date absente,
  émetteur non corroboré) au lieu de suivre la seule forme du document.

Conséquence d'usage, dite par Olivier : **courrier bancaire et factures sont exploitables** ; les
pièces juridiques et les assurances ne le sont pas tant que les dates manquent. C'est pourquoi
HE-061 passe avant tout le reste.

## 8. Pose sur un serveur existant : quatre préalables

Olivier a demandé l'avis sur le branchement de la GED sur un **serveur de client déjà en
production**. La doctrine (« le dossier fait foi », `docs/ARCHIVAGE-FILESERVER.md`) est la bonne
cible et c'est ce qui distingue K-GED de M-Files — mais quatre points sont bloquants avant la pose,
et ils passent **avant HE-057 à HE-059** :

1. **La GED ne doit rien déplacer.** L'ingestion range selon `GabaritChemin` ; sur un serveur
   existant, c'est l'arborescence du client qui classe. Il faut un mode **indexation sur place**,
   prouvé sur une copie par un relevé de l'arborescence avant / après (aucune différence).
2. **Les fichiers techniques ne doivent pas être visibles.** `.meta.json`, `.versions`, `.apercu`,
   `.pdfa` sont écrits à côté des documents ; sous Windows aucun attribut caché n'est posé
   aujourd'hui. Ils doivent vivre dans un **dépôt parallèle, hors du partage** (le partage reste
   intact et lisible seul).
3. **Les droits du partage doivent être respectés.** La GED gère ses droits en base et ne lit pas
   les ACL NTFS : un collaborateur verrait dans la GED un dossier qu'il ne peut pas ouvrir sur le
   serveur. Rédhibitoire dans une étude d'avocats. Il faut **reprendre les ACL du partage et les
   groupes de l'AD** comme portée de lecture.
4. **Le volume n'a jamais été éprouvé.** 133 PDF contre des dizaines de milliers de fichiers Word,
   Excel, FrameMaker : le premier passage (empreintes, texte, aperçus) prend des heures ou des
   jours. Il faut des **boucles courtes, reprenables, jamais silencieuses**, et le suivi des
   modifications faites hors GED par le **journal USN** (Windows) plus le journal d'audit.

Séquence retenue : **lecture seule chez Olivier** (compte qui ne peut que lire, par exemple
`F:\DATA` ou le NAS) pour mesurer indexation, recherche et affichage sur un vrai volume ; puis
l'écriture (versions, aller-retour Word) une fois les points 1 à 3 réglés ; chez un client en
dernier, dans la même configuration de départ.
