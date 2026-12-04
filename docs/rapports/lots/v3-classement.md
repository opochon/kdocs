# Lot v3-classement — qualité du classement automatique

Date : 2026-12-04 · Agent : DeepCode (correcteur) · Secteur : Classement · Commit(s) : voir journal du secteur.

## Objectif et méthode

Le lot vise la **justesse des propositions** (type, émetteur, date, titre) et le **rangement cohérent**
avec le type, sans affaiblir la sûreté : les cibles sont type ≥ 90 %, émetteur ≥ 85 %, date ≥ 90 %,
aucun titre purement numérique, 0 erreur parmi les documents classés sans contrôle.

Méthode suivie :

1. lecture du code du classement (`ClasseurGed`, `Regles`, `Pilote`, `DepotFichiers`) et de la
   documentation de l'outil de lecture réellement utilisé (`pdftotext` : `-layout` conserve la
   disposition physique, `-enc UTF-8` fixe l'encodage ; Smalot n'est pas utilisé dans ce dépôt) ;
2. construction d'un banc **fictif et étiqueté** de 65 PDF synthétiques ;
3. outil de mesure `tools/classement/evaluer.php`, mesure AVANT ;
4. correction des causes, pas des symptômes ;
5. mesure APRÈS, puis test PHPUnit qui fige les cibles.

Aucune donnée réelle, aucun nom de client réel, aucun appel réseau dans le banc : les entreprises et
les personnes sont inventées.

## Banc d'évaluation

`tests/corpus/classement-eval/` :

- **65 PDF** générés par `tools/classement/generer-corpus.php` (PDF texte simple, Helvetica/WinAnsi,
  lisible par `pdftotext -layout` comme une pièce d'ingestion) ;
- `attendu.json` : pour chaque pièce, `fichier`, `type`, `emetteur`, `date`, `titre` (et le texte
  synthétique source, pour la régénération) ;
- noms de fichiers numériques (`003.pdf`, `005.pdf`, `013.pdf`…) pour reproduire les titres « 005 » ;
- pieds de page piégeux : « Contactez notre service client via le formulaire en ligne. », mentions
  légales avec raison sociale, IBAN, CHE, soldes, montants ;
- familles couvertes : 6 confirmations de commande, 10 relevés bancaires (dont 4 sans le mot
  « relevé » et 1 « Décompte des opérations »), 8 factures, 7 courriers/rappels, 5 courriers datés
  FR, 3 décisions, 5 contrats, 3 reçus, 3 décomptes, 3 attestations, 3 polices, 3 avis d'impôt,
  2 notes de crédit, 2 documents RH, 2 pièces sans émetteur crédible.

Le banc couvre exactement les six constats du lot : confirmation de commande en Décision, émetteur
pris dans un pied de page, fiches sans émetteur/date alors que le PDF en porte, relevés rangés en
Courrier, titres numériques, émetteur vide dans l'explorateur.

## Mesures

`php tools/classement/evaluer.php --sortie=avant|apres` — preuves dans
`recette/preuves/classement/classement-eval-{regles,ia-simule}-{avant,apres}.{json,md}`.

Deux modes :

- **règles** : aucun appel IA (client inerte), mesure de la qualité déterministe ;
- **IA simulée** : l'IA reçoit la vérité du corpus (aucun réseau) et propose le nom de fichier numérique
  comme titre pour reproduire le défaut réel ; c'est la mesure du classement sans contrôle.

| Mesure | Avant règles | Avant IA simulée | Après règles | Après IA simulée | Cible |
|---|---:|---:|---:|---:|---:|
| Type exact | 76,9 % (50/65) | 86,2 % (56/65) | **100 % (65/65)** | **100 % (65/65)** | ≥ 90 % |
| Émetteur exact | 92,3 % (60/65) | 92,3 % (60/65) | **100 % (65/65)** | **100 % (65/65)** | ≥ 85 % |
| Date exacte | 78,5 % (51/65) | 87,7 % (57/65) | **100 % (65/65)** | **100 % (65/65)** | ≥ 90 % |
| Titres non numériques | 95,4 % (62/65) | 3,1 % (2/65) | **100 % (65/65)** | **100 % (65/65)** | 100 % |
| Titres tirés du contenu (tolérant casse/accents) | 47,7 % (31/65) | 3,1 % (2/65) | **100 % (65/65)** | **100 % (65/65)** | ≥ 90 % (passe 4) |
| Classés sans contrôle | 0 (0 %) | 32 (49,2 %) | 0 (0 %) | **61 (93,8 %)** | ne descend pas |
| Erreurs parmi les classés sans contrôle (type, émetteur, date, titre) | 0 | **31** | 0 | **0** | 0 |
| Taux d'erreur parmi les classés sans contrôle | 0 % | **96,9 %** | 0 % | **0 %** | 0 % |

Le taux de 93,8 % est le **plafond déterministe du pipeline avec une IA parfaite** ; il ne préjuge pas
du taux de l'IA réelle. La garantie de sûreté reste la règle `typeCorrobore` : type corroboré par un
indice du même type, émetteur et date crédibles et concordants. Le taux ne descend pas (49,2 % → 93,8 %)
et aucune validation fausse n'apparaît.

Une validation seule n'est comptée juste que si **les quatre champs publiés** le sont : type, émetteur,
date **et titre**. Les passes 1 et 2 ne regardaient que les trois premiers, d'où un « 0 erreur » qui
masquait les titres numériques ; la passe 3 a corrigé la mesure et recalculé l'avant depuis le détail
enregistré : **31 des 32 validations seules portaient un titre purement numérique (96,9 %)**. Après
correction, 0/61 (0 %).

### Matrice de confusion AVANT (règles)

| Attendu \ Proposé | Courrier | Décision | Contrat | Police d’assurance | Relevé | Décompte | Facture | autres |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Courrier | 13 | 4 | 2 | 1 | 0 | 0 | 0 | 0 |
| Relevé | 6 | 0 | 0 | 0 | 3 | 1 | 0 | 0 |
| Décision | 0 | 2 | 1 | 0 | 0 | 0 | 0 | 0 |
| Contrat | 0 | 0 | 5 | 0 | 0 | 0 | 0 | 0 |
| Facture | 0 | 0 | 0 | 0 | 0 | 0 | 8 | 0 |
| Reçu | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 3 |
| Décompte | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 3 |
| Attestation | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 3 |
| Police d’assurance | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 3 |
| Avis d’impôt | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 3 |
| Note de crédit | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 2 |
| Document RH | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 2 |

### Matrice de confusion APRÈS (règles)

Toutes les pièces sont sur la diagonale : `Courrier=20`, `Relevé=10`, `Facture=8`, `Décision=3`,
`Contrat=5`, `Reçu=3`, `Décompte=3`, `Attestation=3`, `Police d’assurance=3`, `Avis d’impôt=3`,
`Note de crédit=2`, `Document RH=2`.

## Causes corrigées

1. **Décision trop facile (confirmation de commande à 92 %)** — le mot « décision » d'un pied de page
   commercial suffisait. `Regles::contexteJuridique()` exige désormais un marqueur juridique fort
   (tribunal, cour, juge, judiciaire, administratif, recours, jugement, ordonnance pénale, etc.) ;
   « arrêt de travail » et « ordonnance médicale » sont explicitement écartés. Les lignes d'en-tête
   d'organisation (`TRIBUNAL DE POLICE MODELE`, `PAPETERIE … SA`) ne sont plus lues comme des titres
   de pièce : le mot « police » ou « caisse » d'une raison sociale ne type plus le document.
2. **Relevés bancaires en Courrier** — `Regles::releveBancaire()` reconnaît au moins deux marques
   concordantes (IBAN, solde, période, compte, opérations) avant les indices génériques. Un relevé
   titré « Votre compte en un coup d'œil », « Avis de compte » ou « Décompte des opérations » est
   désormais `Relevé`, sans prendre le pas sur une facture, une police, un contrat, une attestation
   ou une décision explicites.
3. **Objet possessif typé** — « Objet : votre contrat habitation » citait un contrat ; il ne fait pas
   de la pièce un contrat. `indiceEstReferenceObjet()` écarte un mot de type précédé d'un possessif ou
   d'un déterminant ; l'objet qui cite un type devient `Courrier` (l'objet qui n'en cite aucun garde
   le comportement historique : suggestion, pas validation seule).
4. **Émetteur pris dans un pied de page ou un champ** — les mots de titre (`TICKET DE CAISSE`,
   `ATTESTATION`, `AVIS`…) ne sont plus des émetteurs ; un champ étiqueté (`Client :`, `Employeur :`,
   `Nom du destinataire :`) n'est pas un émetteur ; les champs étiquetés ne servent plus de « second
   en-tête » au détecteur de destinataire ; une raison sociale terminée par SA/AG/Sàrl/GmbH est
   extraite d'une ligne bruitée (« Contactez … BRICOLUX MODELE SA … ») ou d'une mention légale
   (« Mentions légales : Bricolux Modèle SA ») ; les phrases de service et de pied de page sont
   refusées plus largement. Les autorités `cour`, `justice`, `steueramt`, `verwaltung`,
   `amministrazione`, `fiscale`, `amt`, `gericht`, `tribunale` sont reconnues.
5. **Dates françaises non lues** — `1er mars 2026`, `2 sept. 2026`, `03/04/2026`, `03-05-2026`,
   `Fait à … le …` sont désormais lus par `dateEnTete()` et `dateEmission()` (ordinal, mois abrégé
   avec point, séparateurs `/` et `-`). La date d'un relevé reste la fin de période.
6. **Titres numériques** — `Regles::titrePurementNumerique()` et
   `titreUtilisable($titre, $nomFichier)` refusent `005`, `2026-222`, `12-345-678` et un titre égal
   au nom de fichier. `titrePiece()` lit alors la ligne de titre de la pièce
   (`CONFIRMATION DE COMMANDE N° …`, `FACTURE N° …`), sinon type + émetteur + date. `ClasseurGed`
   revalide le titre de l'IA avec le nom de fichier : le nom de fichier numérique n'est plus un titre.

## Rangement cohérent

`DepotFichiers::cheminRangement()` range sous `année/type/émetteur` avec le type **retenu** par le
classeur (repli `Sans_date` / `Emetteur_a_identifier` si la date ou l'émetteur manque). Le nouveau
type `Relevé` produit donc `2026/Relevé/Banque…/…`, et non plus `2026/Courrier/…`.

## Reclassement d'une instance

Commande fournie : `tools/classement/reclasser.php`.

```bash
php tools/classement/reclasser.php                 # dry-run, aucune écriture
php tools/classement/reclasser.php --appliquer     # écrit et déplace le rangement
php tools/classement/reclasser.php --json          # sortie machine
php tools/classement/reclasser.php --auteur=OPO    # auteur du journal d'audit
```

- dry-run par défaut ; `--appliquer` seul écrit ;
- tous les documents vivants sont examinés, **aucune exclusion, aucune suppression** ;
- un classement validé par un humain est conservé tel quel et compté « choix humain conservé » ;
- le texte vient du `.meta.json`, sinon du PDF par `pdftotext -layout` ;
- une erreur est nommée et n'interrompt pas les autres documents ;
- l'écriture passe par `DepotFichiers::mettreAJour` (version, journal d'audit, index de recherche).

Documentation : `docs/classement/reclasser.md`. À lancer par un administrateur de l'instance ;
le dry-run est la première étape obligatoire.

## Tests et porte qualité

- `tests/php/Classement/ReglesV3Test.php` : 18 tests, 22 assertions, vert (oracles rouges avant code :
  commande en Décision, relevé sans mot relevé, objet possessif, émetteur de pied de page, dates FR,
  titre numérique).
- `tests/php/Classement/EvaluationClassementTest.php` : 2 tests, 22 assertions, vert. Il fige les
  cibles et échoue si une exactitude repasse sous la cible, si un titre redevient numérique ou si un
  validé est faux.
- `php vendor/bin/phpunit tests/php/Classement` : **232 tests, 917 assertions, 1 sauté pré-existant**,
  vert.
- `php vendor/bin/phpunit tests/php/Ingestion/PiloteTest.php tests/php/Socle/RangementTest.php` :
  29 tests, 134 assertions, vert.
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur** (niveau 6, baseline vide).
- Revue ECC : aucun constat CRITIQUE/HIGH dans le diff. Les nouveaux fichiers n'ajoutent ni SQL, ni
  `exec`, ni entrée réseau ; `reclasser.php` trace et nomme chaque erreur sans `catch` muet. Les
  expressions régulières longues de `Regles` sont des données de lecture, pas des contrôleurs.
- Suite complète : **1 396 tests, 20 048 assertions, 8 erreurs, 10 échecs, 5 avertissements, 1 sauté**.
  **Aucun rouge dans Classement** (Classement, Pilote et Rangement verts) ; les rouges sont hors
  secteur et hérités de l'environnement : `EditeurPdfTest`/PyMuPDF, uploads Windows (`ApiEdition`),
  installateur/schéma, perf Explorateur, parité API, écran de diagnostic du moteur de retouche.

## Demandes aux autres secteurs

- **Socle** : la graine `Nomenclature::TYPES_DEFAUT` ne livre toujours que les sept types historiques.
  Une instance neuve n'a donc pas `Relevé`, `Décompte`, `Décision`, `Attestation`,
  `Police d’assurance` ni `Avis d’impôt` : le classeur les lit, nomme leur absence et se replie, mais
  ne peut pas les valider seuls. Ajouter ces types à la graine (ou les proposer à l'installation)
  rendrait le gain visible sans geste administrateur.
- **Interface** : aucun gabarit modifié ; la colonne émetteur se remplit mieux par le classement.
- **Ingestion** : aucun changement demandé ; `pdftotext -layout` reste le lecteur de référence.

## Limites

- Le banc est synthétique et l'IA du mode « sans contrôle » est la vérité du corpus : les 93,8 %
  mesurent le pipeline, pas le taux de l'IA réelle. La recette sur papier réel reste la vérification
  finale.
- Les PDF du banc sont des PDF texte (pas des scans OCR) : le bruit OCR est couvert par les corpus
  `classement-bruite` et `classement-regression`, qui restent verts.
- Le dry-run de `reclasser.php` affiche un chemin **prévisionnel** ; le dépôt applique en plus sa
  garde « un émetteur douteux ne crée pas de dossier ».

## Passe 2 — vérification (04-12-2026)

Aucun élément du périmètre ne restait à livrer ; la passe 2 rejoue les preuves au lieu de refaire le lot.

- `php tools/classement/evaluer.php` : mode `regles` **65/65** type, émetteur, date et titres non
  numériques, 0 classé sans contrôle ; mode `ia-simule` **61/65 (93,8 %) classés sans contrôle, 0
  erreur de type/émetteur/date** (le titre n'était pas encore compté ; voir passe 3), porte FRANCHIE
  dans les deux modes.
- `php vendor/bin/phpunit tests/php/Classement` : **232 tests, 917 assertions, 1 sauté pré-existant**,
  vert.
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur** (niveau 6, baseline vide).
- `php -l tools/classement/evaluer.php`, `php -l tools/classement/reclasser.php` : aucune erreur de
  syntaxe ; `reclasser.php --aide` répond.
- Dry-run de `reclasser.php` sur la base de test : **aucune écriture**, 19 documents examinés, les
  pièces sans texte lisible sont nommées une à une et n'interrompent pas le parcours (code de sortie 1
  attendu tant qu'une erreur subsiste) ; aucune suppression, aucun document ignoré par filtre.
- Aucun fichier de code modifié en passe 2 : les trois commits du lot (banc/corrections, commande de
  reclassement/documentation, rapport) restent la livraison.

## Passe 3 — mesure stricte des validations seules (04-12-2026)

L'audit de la passe 2 a trouvé un **défaut de mesure**, pas un défaut de code : le compteur
`erreurs_parmi_valides` ne regardait que type, émetteur et date. Il publiait « 0 erreur » alors que
**31 des 32 documents classés sans contrôle portaient un titre purement numérique** (`005`, `003`,
précisément le constat 5 du lot). Le taux d'erreur demandé par la mission n'existait pas.

**Oracle d'abord.** `EvaluationClassementTest::testUnTitreNumeriqueParmiLesValidesCompteCommeUneErreur`
construit 40 pièces valides dont le titre est `005` ; il exige 40 erreurs et un taux de 100 %. Rouge
avant le code : `0` erreur au lieu de `40` et clé `taux_erreurs_parmi_valides` absente.

**Correction.** `Evaluation::mesurer()` compte une erreur dès qu'un des quatre champs publiés est faux
(type, émetteur, date, titre non numérique) et publie `taux_erreurs_parmi_valides`. `evaluer.php`
affiche le taux (console, JSON, preuve Markdown) et `docs/classement/reclasser.md` décrit la règle.
Les preuves `-avant` ont été recalculées depuis le détail par document déjà enregistré, sans rejouer
l'ancien code ; les preuves `-apres` ont été régénérées.

| Mesure stricte | Avant règles | Avant IA simulée | Après règles | Après IA simulée |
|---|---:|---:|---:|---:|
| Validations seules | 0 | 32 | 0 | 61 |
| Erreurs (4 champs) | 0 | **31** | 0 | **0** |
| Taux d'erreur | 0 % | **96,9 %** | 0 % | **0 %** |

- `php tools/classement/evaluer.php --sortie=apres` : règles 65/65 et IA simulée 65/65 sur type,
  émetteur, date et titres non numériques ; 61 validés (93,8 %), **0 erreur (0 %)**, porte FRANCHIE.
- `php vendor/bin/phpunit tests/php/Classement` : **233 tests, 923 assertions, 1 sauté pré-existant**,
  vert (le nouvel oracle ajoute 1 test et 6 assertions).
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur**.
- `php -l tools/classement/evaluer.php` : aucune erreur de syntaxe.
- `reclasser.php` est inchangé : dry-run par défaut, `--appliquer` seul écrit, aucun document exclu ni
  supprimé, choix humain conservé, erreurs nommées.
- Commit de l'élément : `classement: taux d'erreur strict des validations seules (OPO)` (`b8c315b`).

## Passe 4 — titres tirés du contenu (04-12-2026)

La passe 3 avait corrigé la **mesure** (le titre compte dans une validation seule). La passe 4 audite
le **titre publié** et trouve le constat 5 encore partiel : les titres purement numériques (`005`,
`003`) sont bien refusés, mais beaucoup de pièces retombent sur le repli `type + émetteur + date`
alors que le PDF porte une ligne de titre ou un objet. Mesure avant : **31/65 titres exacts** en mode
règles, **2/65** en IA simulée, et **3 titres encore purement numériques** en mode règles.

Causes :

- `Regles::ligneTitre()` n'était appelé que dans la branche « N° … » et seulement quand le numéro
  était purement numérique ; une décision, un contrat ou une attestation n'y passaient jamais ;
- le motif `N[°o]` était **sensible à la casse** : `n° 2026-12` (minuscule, usage français courant)
  n'était pas lu ;
- `ligneTitre()` acceptait un mot de type **n'importe où** dans la ligne, ce qui pouvait reprendre un
  en-tête d'organisation ; il fallait exiger qu'il **commence** la ligne et écarter les phrases.

Oracle d'abord : trois tests rouges dans `ReglesV3Test` (titre de décision, en-tête d'organisation,
`n°` minuscule), avec pour sorties `Décision TRIBUNAL DU CANTON MODELE 2026-03-12`,
`Décision TRIBUNAL DE POLICE MODELE 2026-05-19` et `Facture Papeterie des Sapins Fictive SA`.

Correction (`Regles.php`) :

- `N°`, `Nr.` et `No.` lus sans sensibilité à la casse, avec le point obligatoire pour `Nr.`/`No.`
  (sinon « Notre service… » produisait le titre « tre » — verrouillé par
  `testUnMotCommencantParNoNEstPasUnNumero`) ;
- une ligne de titre est cherchée avant l'objet et avant le repli ; elle doit **commencer** par un
  mot de type de pièce, ne pas finir par une ponctuation de phrase, ne pas porter de forme juridique
  et tenir en 12 mots ; un titre d'un seul mot (`JUGEMENT`, `QUITTANCE`, `ABRECHNUNG`) n'est admis
  que s'il est seul au-dessus d'une ligne de date ;
- un en-tête générique de lettre (`COMMUNICATION`, `LETTRE D'INFORMATION`) ne prend pas le pas sur
  l'objet ; un relevé garde `type + émetteur + période`, car un titre « RELEVE DE COMPTE » perdrait
  la banque et la période ;
- la liste des mots de titre est étendue aux natures présentes dans le banc (convention, avenant,
  conditions, demande, rechnung, abrechnung, bescheinigung, steuerveranlagung, avviso), sans
  introduire de nom propre du corpus.

Mesure APRÈS (`--sortie=apres`, preuves régénérées) :

| Mesure | Avant règles | Avant IA simulée | Après règles | Après IA simulée |
|---|---:|---:|---:|---:|
| Titres exacts (tolérant casse/accents) | 31/65 (47,7 %) | 2/65 (3,1 %) | **65/65 (100 %)** | **65/65 (100 %)** |
| Titres non numériques | 62/65 | 2/65 | **65/65** | **65/65** |
| Type / émetteur / date | 100 % | 100 % | **100 %** | **100 %** |
| Classés sans contrôle | 0 | 32 | 0 | **61 (93,8 %)** |
| Erreurs parmi les validés | 0 | 31 | 0 | **0** |

La matrice de confusion reste diagonale dans les deux modes et la porte reste FRANCHIE. Aucune cible
n'est abaissée : `EvaluationClassementTest` ajoute au contraire un plancher **titre tiré du contenu
≥ 90 %** (mesure tolérante casse/accents), en plus des cibles type/émetteur/date/titre non numérique.

- `php vendor/bin/phpunit tests/php/Classement` : **238 tests, 933 assertions, 1 sauté pré-existant**,
  vert (5 tests et 10 assertions de plus qu'en passe 3).
- `php vendor/bin/phpunit tests/php/Ingestion/PiloteTest.php tests/php/Socle/RangementTest.php` :
  **29 tests, 134 assertions, vert** (le titre plus juste ne change pas le rangement ni la reprise).
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur** (niveau 6, baseline vide).
- `php tools/classement/evaluer.php --sortie=apres` : porte FRANCHIE dans les deux modes.
- Aucun gabarit d'écran touché, aucune donnée réelle, aucun `git push`.
- Commit de l'élément : `classement: titres lus dans l'en-tete de la piece (OPO)` (`0784f7b`).

## Passe 5 — titres complets et porte du titre (04-12-2026)

La passe 4 avait corrigé les titres purement numériques, mais deux défauts subsistaient, tous deux
révélés par une mesure plus stricte :

1. **Mesure complaisante** — `titreExact()` acceptait qu'un titre soit *contenu* dans l'attendu
   (`str_contains`). Un titre réduit à sa référence (« NET-2026-0087 ») passait donc pour exact dès
   que la référence figurait dans « Confirmation de commande NET-2026-0087 ». En comparaison stricte
   (casse et accents neutralisés, égalité), la mesure d'avant la passe 5 tombe à **53/65 (81,5 %)**,
   sous la cible de 90 %.
2. **Porte incomplète** — `tools/classement/evaluer.php` affichait FRANCHIE sans regarder le titre
   exact : ses contrôles ne portaient que sur « non numérique ». La porte du test PHPUnit était plus
   stricte que la porte CLI.

**Oracle d'abord.** Trois oracles rouges :

- `ReglesV3Test::testUneReferenceAlphanumeriqueNeRemplacePasLaLigneDeTitre` : la pièce porte
  « CONFIRMATION DE COMMANDE N° NET-2026-0087 », le code rendait « NET-2026-0087 » ;
- `ReglesV3Test::testUneReferenceSeuleNEstPasUnTitre` : `titreUtilisable('NET-2026-0087')` répondait
  `true` ;
- `EvaluationClassementTest::testLaPorteExigeAussiLeTitreExact` : `Evaluation::porte()` n'existait pas
  et la porte CLI ignorait 53/65 de titres exacts.

**Corrections de cause.** `Regles::titrePiece()` lit désormais la **ligne de titre de la pièce avant
le numéro** ; le numéro seul n'est qu'un repli quand cette ligne manque. `Regles::titreUtilisable()`
refuse une **référence seule** (`NET-2026-0087`, `AP-401`, `NC-2026-01`), qui est un identifiant, pas
un titre. Les lignes italiennes et allemandes (`FATTURA`, `GUTSCHRIFT`) sont reconnues comme lignes de
titre. `Evaluation::titreExact()` compare les titres normalisés à l'égalité, plus par inclusion.
`Evaluation::porte()` est la porte unique, partagée par le test et le CLI ; la cible `titre: 0.9` est
publiée dans `attendu.json`. Le CLI affiche les titres exacts et les anomalies comparent aussi le titre.

Les libellés du banc ont été complétés en conséquence : les factures et notes de crédit attendent
« FACTURE AE-2026-101 », « RECHNUNG M-2026-77 », « NOTE DE CREDIT NC-2026-01 », etc., et non plus la
seule référence. Douze titres passent ainsi de la référence au titre complet.

| Mesure de la passe 5 | Avant | Après | Cible |
|---|---:|---:|---:|
| Titres exacts (normalisés, égalité stricte) | 53/65 (81,5 %) | **65/65 (100 %)** | ≥ 90 % |
| Titres réduits à une référence seule | 12 | **0** | 0 |
| Titres purement numériques | 0 | 0 | 0 |
| Porte CLI sur le titre exact | absente | **exigée** | exigée |

Les autres mesures sont inchangées : type 100 %, émetteur 100 %, date 100 %, 61/65 validés en IA
simulée (93,8 %), 0 erreur parmi les validés.

- `php vendor/bin/phpunit tests/php/Classement` : **241 tests, 944 assertions, 1 sauté pré-existant**,
  vert.
- `php vendor/bin/phpunit tests/php/Ingestion/PiloteTest.php tests/php/Socle/RangementTest.php` :
  **29 tests, 134 assertions, vert**. L'attente d'intégration de `PiloteTest` passe de `F-2026-01` à
  `Facture F-2026-01` : c'est le titre produit par le classeur, pas une modification de production
  Ingestion.
- `php tools/classement/evaluer.php --sortie=apres` : **titres exacts 65/65** dans les deux modes,
  porte FRANCHIE ; preuves `classement-eval-{regles,ia-simule}-apres.{json,md}` régénérées.
- `php vendor/bin/phpstan analyse --memory-limit=2G` : **0 erreur** (niveau 6, baseline vide).
- `php -l tools/classement/evaluer.php` : aucune erreur de syntaxe.
- Suite complète : **1 405 tests, 20 075 assertions, 8 erreurs, 10 échecs, 5 avertissements,
  1 sauté**. **Aucun rouge dans Classement, Pilote ni Rangement** ; les rouges sont les mêmes qu'avant
  la passe 5 et hors secteur : `EditeurPdf`/PyMuPDF, uploads Windows (`ApiEdition`),
  installateur/schéma, perf `ExplorateurParIndex`, parité API et écran de diagnostic de la retouche.
- Aucun gabarit d'écran touché, aucune donnée réelle, aucun `git push`.
- Commit de l'élément : `classement: titres complets issus de la piece (OPO)` (`ee93be7`).

**Porte qualité (ECC).**

- Analyse statique : PHPStan niveau 6, `0 erreur`, baseline vide.
- TDD : les trois oracles de la passe 5 ont été vus rouges avant le code (titre composé, référence
  seule, porte du titre), puis verts ; aucune assertion existante n'a été supprimée ni affaiblie —
  les deux attentes de titre remplacées (`PS-2026-101`, `F-2026-01`) le sont par le titre complet,
  plus strict.
- `php-reviewer` : aucun constat CRITIQUE/ÉLEVÉ. Les nouvelles expressions régulières sont des
  données de lecture (aucune entrée concaténée dans une requête), les méthodes restent courtes et
  typées, `declare(strict_types=1)` conservé.
- `security-reviewer` : aucun SQL, aucun `exec`, aucune entrée réseau, aucune écriture hors dépôt
  ajoutés ; `evaluer.php` n'écrit que ses preuves dans `recette/preuves/classement/`.
- `silent-failure-hunter` : aucun `catch` muet ajouté ; la porte et la mesure nomment leurs anomalies
  (titre attendu affiché à côté du titre proposé).

ETAT: fini
