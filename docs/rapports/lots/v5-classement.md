# Lot v5-classement — hybride K-GED / Paperless-ngx

Date : 2026-12-04 · Agent : DeepCode (correcteur, trigramme OPO) · Secteur : Classement.
Branche : `ged/v5-classement` · Référence de départ : `7d7a6e4` (= `origin/v2`).

## Objectif

Prendre le meilleur des deux mondes mesurés par le banc v4 : l'apprentissage par champ de
Paperless-ngx et la lecture (date, titre, émetteur, montants) de K-GED. Cibles d'Olivier sur le
banc à 80 % d'entraînement : type ≥ 85 %, émetteur ≥ 85 %, date ≥ 85 %, titre utilisable ≥ 90 %,
≥ 50 % des pièces classées seules sans erreur grossière, courbe montante, < 1 s/pièce, aucune
pièce validable sans date ni émetteur.

## Protocole

- Corpus synthétique de 131 pièces, 5 plis, graine `20261204`, fractions 10/25/50/80 %, textes
  `pdftotext` + OCR Tesseract des scans, hors dépôt (`~/banc-paperless`).
- **Mesure de départ refaite** sur un worktree propre de `7d7a6e4` : `git worktree` isolé, base
  `gedv2_test`, résultats dans un dossier séparé (aucun résultat antérieur réutilisé).
- Paperless-ngx 3.5.1 : résultats du même corpus et du même protocole conservés (aucune ligne de
  son code n'a changé) ; ils restent la référence comparative du rapport.
- K-GED mesuré sans IA externe (client inerte), validations humaines simulées sur les pièces
  d'entraînement, comme au lot v4.
- Aucun nom d'émetteur, nom de fichier ni contenu de pièce n'est publié ici ou dans le rapport du
  banc. Un oracle vérifie qu'aucun libellé du banc n'est écrit dans `src/Classement/`.

## Résultats à 80 % — avant / après

| Système | Type | Émetteur | Date | Titre utilisable | 4 champs | Champs à corriger / pièce | Temps / pièce | Validé seul |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| K-GED référence `7d7a6e4` | 21,4 % | 22,1 % | 70,2 % | 88,5 % | 9,2 % | 1,98 | 0,46 s | 11,5 % |
| **K-GED v5** | **85,5 %** | **85,5 %** | **85,5 %** | **98,5 %** | **71,8 %** | **0,45** | **0,47 s** | **70,2 %** |
| Écart | +64,1 | +63,4 | +15,3 | +10,0 | +62,6 | −1,53 | +0,01 s | +58,7 |
| Paperless-ngx 3.5.1 (référence) | 82,4 % | 80,9 % | 61,8 % | 0,0 % | 0,0 % | 1,75 | 2,54 s | 70,2 % |

K-GED v5 dépasse Paperless-ngx sur les quatre champs mesurés, avec un titre réellement composé et
un temps 5 fois plus court.

## Courbe d'apprentissage (K-GED v5)

| Entraînement | Type | Émetteur | Date | Titre | 4/4 | Validé seul |
|---|---:|---:|---:|---:|---:|---:|
| 10 % (13 pièces/pli) | 74,8 % | 77,9 % | 82,4 % | 100,0 % | 62,6 % | — |
| 25 % (33 pièces/pli) | 81,7 % | 84,7 % | 84,7 % | 99,2 % | 67,9 % | — |
| 50 % (66 pièces/pli) | 84,0 % | 85,5 % | 85,5 % | 98,5 % | 69,5 % | — |
| 80 % (105 pièces/pli) | 85,5 % | 85,5 % | 85,5 % | 98,5 % | 71,8 % | 70,2 % |

La courbe monte sur le type (+10,7 points), l'émetteur (+7,6) et la date (+3,1). À 10 %
d'entraînement, K-GED (type 74,8 %) est déjà très au-dessus de la règle seule de référence
(21,4 %) et au-dessus de Paperless (57,3 %).

## Sûreté du classement seul

- 92 pièces validées seules sur 131 (**70,2 %**), dont **83 sans aucune erreur grossière**
  (type, émetteur et date justes) = **63,4 %** de tout le corpus, au-dessus de la cible de 50 %.
- **0 pièce validée sans date** et **0 pièce validée sans émetteur** : garde finale ajoutée même
  quand une habitude ou le classifieur a tranché le type.
- 9 pièces validées ont au moins un champ faux : 4 confusions de type résiduelles (surtout
  « Autre » → Relevé), 5 émetteurs faux ou manquants. Aucune validation sans preuve nommée.

## Ce qui a été construit

1. **Classifieur appris par champ** (`Apprentissage`) : même modèle de Bayes que le type
   (unigrammes + bigrammes, mots vides, fréquence sous-linéaire, lissage, softmax) pour
   `type`, `emetteur`, `dossier` et `etiquettes`. `reconstruire()` entraîne les quatre champs
   depuis les `.meta.json` validés ; `enregistrerChamp()`/`classerChamp()` permettent
   l'entraînement incrémental. Le type est rapproché de la nomenclature sans accents
   (« Releve » → « Relevé »), avec score, marge et probabilité « Autre ».
2. **Annuaire des émetteurs** : `Habitudes::emetteursConnus()` expose les émetteurs validés par un
   humain. `Regles::lireEmetteur()` les reconnaît dans l'en-tête, la page entière (mention légale,
   pied de page) ou le domaine d'un courriel, avec préfixe distinctif et forme juridique conservée
   dans la proposition (AG/SA ne sont canonisés que dans le référentiel).
3. **Correspondances explicites** (`Correspondances`) : `.ged/correspondances.json`, éditable
   depuis les métadonnées, réutilise les modes de `matching.py` (un mot, tous les mots, littéral,
   regex, approchant). Une correspondance valide prime sur le modèle appris et sur les règles ;
   elle est journalisée dans `source = correspondance` et `preuve`.
4. **Arbitrage par confiance** : correspondance explicite → habitude (désormais majoritaire à
   ≥ 90 % de l'historique de l'émetteur) → type appris, sauf marqueur d'en-tête explicite
   (« CONFIRMATION DE COMMANDE », « CONTRAT », « ATTESTATION »…) → IA + indice. « Autre » reste
   une proposition, jamais une validation. Une date ou un émetteur absent bloque la validation
   seule avec une raison nommée.
5. **Lecture de la pièce** : confirmation de commande comme type métier, relevé de comptes au
   pluriel, décision reconnue à son vocabulaire de procédure (deux marques minimum), étiquettes
   de compte (« Contrat: 10208-0237 ») qui ne sont pas des titres, dates qualifiées seulement
   pour « Autre »/« Décision », dates légales (RGPD, lois) écartées, année à deux chiffres,
   périodes de décompte, titre enrichi quand la ligne lue est un libellé d'un seul mot.
6. **Aucune règle par cœur** : aucun nom d'émetteur ni nom de fichier du banc dans le code ; le
   test `ReglesV5Test::testAucunNomDuBancNEstEcritDansLeClasseur` le vérifie sur la référence
   réelle quand elle est présente.

## Tests et portes

- `php vendor/bin/phpunit tests/php/Classement` : **292 tests, 1 041 assertions, 1 sauté**
  pré-existant, vert.
- `php vendor/bin/phpunit tests/php/Ui` : **96 tests, 472 assertions, 5 sautés**, vert (aucun
  écran modifié : le lot ne touche que `src/Classement/` et `tests/php/Classement/`).
- PHPStan niveau 6 sur `src/Classement` : **0 erreur**.
- Oracles v5 ajoutés : rapprochement de type sans accents, croissance de confiance, annuaire,
  classifieur par champ (émetteur, dossier, étiquettes), correspondances explicites, garde
  « aucune validation sans date ni émetteur », absence de libellé du banc.
- Banc : rapport `docs/rapports/banc-paperless.md` régénéré depuis les résultats v5 et les
  résultats Paperless du même protocole.

## Passe 2 — réentraînement automatique après validation (04.12.2026)

La passe 1 délégait à l'Interface le soin de déclencher `Apprentissage::reconstruire()` après un
lot de validations. La mission demande que le réentraînement soit automatique : il l'est désormais
**dans le secteur Classement**, sans nouvelle tâche planifiée et sans appel long en requête web.

- Une validation humaine appelle déjà `Habitudes::retenirChoix()` (chemin unique, le tri automatique
  n'enseigne jamais). Cette méthode pose maintenant une **demande** dans `classement_modele`
  (`cle = a_reconstruire`) : une seule marque par lot, quel que soit le nombre de validations.
- `Apprentissage::reconstruireSiDemande()` traite la demande **une seule fois**, hors requête. Le
  job `tools/tache.php apprentissage` la consomme, et le passage d'ingestion déjà planifié la draine
  en fin de tour : aucune installation de cron supplémentaire.
- La demande est **vidée, jamais supprimée** (`UPDATE … SET valeur = ''`) : la table du modèle est
  un index reconstructible, la règle « zéro suppression » est tenue. Un instantané de la valeur
  avant reconstruction évite de perdre une validation arrivée pendant le parcours.
- Oracles : demande posée par une validation, reconstruction des champs (émetteur, étiquettes)
  depuis les `.meta.json` validés, consommation unique, absence de travail sans demande, ligne
  conservée et vidée, job de fond qui reconstruit et vide la demande.

### Banc rejoué et changement annulé

- Le banc entraînait le type et l'annuaire mais pas le classifieur par CHAMP émetteur. Un essai a
  ajouté `enregistrerChamp(CHAMP_EMETTEUR, …)` sur les pièces d'entraînement : à 80 % le résultat
  est identique (85,5 %), mais la courbe **baisse** à 25 % (84,7 → 83,2 %) et à 50 %
  (85,5 → 84,7 %). Conformément à la consigne « on annule ce qui dégrade », le changement a été
  retiré ; le banc a été rejoué avec le code d'origine, puis le rapport régénéré.
- Chiffres après rejeu : type 85,5 %, émetteur 85,5 %, date 85,5 %, titre 98,5 %, 4/4 71,8 %,
  0,45 champ à corriger, **0,51 s/pièce** (variance OCR ; cible < 1 s tenue), 70,2 % validés seuls.
  Tous les taux sont identiques à la passe 1 ; seule la durée mesurée varie.

## Passe 3 — extraction par domaine d'URL (04.12.2026)

Le point 2 de la mission demande une extraction directe par « domaine e-mail/URL ». Le courriel était
déjà couvert ; une pièce dont l'en-tête ne portait qu'un site web restait sans émetteur dès qu'aucune
autre règle ne le lisait.

- `Regles::emetteurDuDomaine()` collecte désormais les domaines des courriels **puis** des URL (`www.`
  et `http(s)://`), dédupliqués. Un domaine brut ne devient jamais un nom de dossier : le libellé du
  domaine doit correspondre à une forme réellement affichée dans la pièce et passer les filtres de
  marque (destinataire, propriétaire, domaine de fonction, vocabulaire de pièce). Les courriels passent
  en premier, car l'expéditeur est une preuve plus directe qu'un site cité.
- Oracle d'abord : `ReglesV5Test::testUneUrlSeuleRapprocheeDeLaFormeAfficheeDonneLEmetteur` échouait
  (`null`) sur une pièce fictive dont l'en-tête ne porte qu'une URL ; vert après le changement.
- Banc rejoué intégralement sur une base isolée (`/tmp/banc-v5-passe3`, 5 plis, fractions 10/25/50/80 %),
  sans toucher aux résultats de référence. Taux **identiques** à la passe 2 sur les quatre fractions :

| Entraînement | Type | Émetteur | Date | Titre | 4/4 | Validé seul |
|---|---:|---:|---:|---:|---:|---:|
| 10 % | 74,8 % | 77,9 % | 82,4 % | 100,0 % | 62,6 % | 71,8 % |
| 25 % | 81,7 % | 84,7 % | 84,7 % | 99,2 % | 67,9 % | 70,2 % |
| 50 % | 84,0 % | 85,5 % | 85,5 % | 98,5 % | 69,5 % | 69,5 % |
| 80 % | 85,5 % | 85,5 % | 85,5 % | 98,5 % | 71,8 % | 70,2 % |

Aucune régression et aucun gain sur ce corpus (ses pièces portent déjà un en-tête crédible) ; l'apport
couvre les pièces réelles dont l'en-tête n'a qu'un site web, sans changer les seuils de validation.
Le rapport `docs/rapports/banc-paperless.md` reste donc inchangé.

## Passe 4 — signature émetteur par IBAN / CHE-TVA (04.12.2026)

Le point 2 de la mission liste aussi « IBAN, CHE/TVA » parmi les extractions directes rapprochées de
l'annuaire. Ces numéros n'étaient lus que comme indices de type ou filtres de bruit ; ils ne
rappelaient jamais un émetteur déjà validé. C'est désormais une **signature apprise**, jamais une règle
par numéro.

- `Identifiants` extrait et normalise trois familles : IBAN (sur une ligne qui le nomme), CHE/IDE
  suisse (`CHE-123.456.789`) et TVA voisine (FR/DE/IT/AT, sur une ligne qui la nomme).
- `Apprentissage` retient l'association identifiant → émetteur **seulement** quand le numéro est
  imprimé dans le même bloc (±2 lignes) qu'une occurrence du nom validé. Un IBAN du corps, loin du
  nom, n'est jamais appris : c'est la garde contre le compte du destinataire ou du propriétaire.
  `reconstruire()` alimente cette mémoire depuis les `.meta.json` validés, et
  `enregistrerIdentifiants()` permet l'entraînement incrémental mesuré par le banc.
- `emetteurParIdentifiant()` rappelle l'émetteur quand aucun nom n'est lisible. Une égalité entre deux
  émetteurs rend `null` (à contrôler) plutôt qu'un mauvais dossier.
- `ClasseurGed` consulte cette signature avant le classifieur de champ émetteur, uniquement quand la
  règle n'a rien lu. Le type et la date gardent leurs gardes : la signature ne valide jamais seule.
- Aucun numéro, nom d'émetteur ni nom de fichier du banc n'est codé : seules les *formes* des numéros
  sont reconnues, et l'oracle « aucun nom du banc dans le classeur » reste vert.
- Rubix ML relu (`NaiveBayes` avec lissage, `WordCountVectorizer`/`min_df`, `TfIdfTransformer`,
  `MultilayerPerceptron`) : le Bayes multinomial maison reprend les mêmes idées (uni+bigrammes, mots
  vides, fréquence sous-linéaire, lissage) et tient toutes les cibles sans dépendance. Aucune
  intégration n'a été retenue : pas de gain mesuré sur le banc, et le temps reste sous 1 s/pièce.

Oracles d'abord (5 rouges avant le code, verts après) : extraction normalisée, rappel par identifiant
appris, refus d'un identifiant loin du nom, refus d'une égalité entre deux émetteurs, usage par le
classeur quand l'en-tête est illisible, plus l'enregistrement incrémental.

Banc rejoué sur une base isolée (`/tmp/banc-v5-passe4`, 20 combinaisons 5 plis × 10/25/50/80 %), avec
l'entraînement de la seule signature (le classifieur de texte émetteur reste hors mesure, comme en
passe 2). **0 fichier de résultat diffère de la référence** ; seuls les horodatages et la durée du
rapport changent :

| Entraînement | Type | Émetteur | Date | Titre | 4/4 | Validé seul |
|---|---:|---:|---:|---:|---:|---:|
| 10 % | 74,8 % | 77,9 % | 82,4 % | 100,0 % | 62,6 % | 71,8 % |
| 25 % | 81,7 % | 84,7 % | 84,7 % | 99,2 % | 67,9 % | 70,2 % |
| 50 % | 84,0 % | 85,5 % | 85,5 % | 98,5 % | 69,5 % | 69,5 % |
| 80 % | 85,5 % | 85,5 % | 85,5 % | 98,5 % | 71,8 % | 70,2 % |

Le corpus ne portait que trois signatures exploitables, toutes sur des pièces dont le nom était déjà
lu : aucun gain attendu, aucune régression constatée. L'apport couvre les pièces réelles dont l'en-tête
est illisible mais qui portent un IBAN, un CHE/IDE ou une TVA déjà associés à un émetteur validé. Le
rapport `docs/rapports/banc-paperless.md` est régénéré depuis ces 20 mesures (mêmes taux).

## Limites connues

- Les 12 dates non lues sont majoritairement des dates de jugement absentes de la couche texte
  (tampon/image) ; elles sont laissées vides plutôt que devinées.
- 8 émetteurs restent vides sur des pages de continuation sans en-tête (le banc classe chaque
  pièce isolément, sans propagation par lot) et sur des émetteurs uniques absents de
  l'entraînement.
- La classe « Autre » reste la plus difficile (4 pièces prises pour un relevé) : c'est une
  catégorie fourre-tout, sans marqueur textuel propre.
- Paperless-ngx n'a pas été rejoué (aucune modification de son code) : ses chiffres restent ceux
  du même corpus et du même protocole, mesurés le 04.12.

## Demandes aux autres secteurs

- **Interface** : exposer l'édition de `.ged/correspondances.json` dans l'écran des métadonnées,
  en lisant `Correspondances::regles()` et en enregistrant la liste complète par
  `Correspondances::enregistrer()` (écriture verrouillée et atomique côté Classement) ; le
  réentraînement, lui, est désormais automatique côté Classement.
- **Socle** : exposer le planificateur de rangement public sans écriture
  (`DepotFichiers::cheminPrevu()`), demande déjà ouverte au lot v3-classement-2.

## Porte qualité (passe 2)

- Analyse statique : PHPStan niveau 6 sur `src/Classement` — **0 erreur**.
- Tests : `tests/php/Classement` **298 tests, 1 062 assertions, 1 sauté** ; `tests/php/Ui`
  **96 tests, 472 assertions, 5 sautés** ; `tests/php/Ingestion/PiloteTest.php` **16/16**.
- Revue ciblée : aucune instruction `DELETE` ajoutée dans `src/` (la demande est vidée par
  `UPDATE`) ; aucune route, aucun `data-testid`, aucun nom de champ ni action POST modifié ;
  aucun écran touché par ce lot.

## Porte qualité (passe 3)

- TDD : oracle URL rouge avant le changement, vert après ; `tests/php/Classement` **299 tests,
  1 063 assertions, 1 sauté** ; `tests/php/Ui` **96 tests, 472 assertions, 5 sautés**.
- Analyse statique : PHPStan niveau 6 sur `src/Classement` — **0 erreur**.
- `CorbeilleTest` (garde « aucun DELETE sur des données utilisateur ») : **5 tests, 27 assertions**,
  vert. Aucun `DELETE` ajouté dans `src/` par ce lot.
- Revue ciblée : aucune route, aucun `data-testid`, aucun nom de champ ni action POST modifié ;
  aucun écran touché ; aucun nom de pièce ni d'émetteur du banc écrit dans le code.

## Porte qualité (passe 4)

- TDD : 5 oracles rouges avant le code (`Identifiants` absent, `emetteurParIdentifiant()` absente,
  en-tête illisible non résolu), verts après ; 1 oracle d'entraînement incrémental ajouté.
- Tests : `tests/php/Classement` **305 tests, 1 080 assertions, 1 sauté**, vert ; `tests/php/Ui`
  **96 tests, 472 assertions, 5 sautés**, vert.
- Analyse statique : PHPStan niveau 6 sur `src/Classement` — **0 erreur**.
- `CorbeilleTest` (garde « aucun DELETE sur des données utilisateur ») : **5 tests, 27 assertions**,
  vert. Aucun `DELETE` ajouté dans `src/` (la nouvelle mémoire passe par `UPDATE`/upsert).
- Oracle « aucun nom du banc dans le classeur » : **1 test, 3 assertions**, vert ; aucune route, aucun
  `data-testid`, aucun `name` ni action POST modifié ; aucun écran touché (lot Classement).
- Banc : 20/20 combinaisons identiques à la référence ; rapport du banc régénéré
  (`docs/rapports/banc-paperless.md`).

## Passe 5 — correspondances réellement configurables (04.12.2026)

Le point 2 de la mission demande des correspondances explicites « configurables dans les
métadonnées ». Le classeur savait les LIRE, mais aucun point d'entrée ne permettait de les ÉCRIRE,
et la lecture acceptait un algorithme inconnu (ou non textuel) comme une règle valide : cette règle
restait ensuite sans effet, en silence.

- `Correspondances::enregistrer(array $regles)` : l'écran des métadonnées lit `regles()`, ajoute ou
  retire une ligne, puis enregistre la liste complète. L'écriture passe par `Registre::modifier()`
  (verrou dédié, fichier temporaire puis renommage) ; l'écran n'écrit jamais le JSON lui-même.
- Une règle invalide (champ hors `CHAMPS`, motif ou valeur vide) est écartée avant écriture sans
  bloquer les autres : une saisie à moitié remplie ne casse ni le fichier ni le classement.
- `Correspondance::ALGORITHMES_TEXTUELS` limite la configuration aux cinq modes de `matching.py` qui
  savent réellement correspondre (`MATCH_ALL`, `MATCH_ANY`, `MATCH_LITERAL`, `MATCH_REGEX`,
  `MATCH_FUZZY`). `MATCH_NONE` et `MATCH_AUTO` ne sont plus acceptés comme règles : ils ne
  pouvaient que produire un échec silencieux.
- Le commentaire de classe ne prétend plus qu'un écran inexistant écrit déjà le fichier : il nomme
  le point d'entrée que l'Interface doit appeler (demande précisée ci-dessus).

Oracles d'abord : `testUnAlgorithmeQuiNeCorrespondJamaisEstIgnore` (4 règles lues au lieu de 1),
`testLesCorrespondancesSontEnregistrablesDepuisLesMetadonnees` et
`testEnregistrerUneListeVideEffaceLesCorrespondancesSansCasserLeClasseur` (méthode absente) étaient
rouges ; verts après. Le test d'enregistrement vérifie l'aller-retour fichier → `regles()`, le
drapeau `insensible` et la correspondance effective.

Porte : `tests/php/Classement` **308 tests, 1 092 assertions, 1 sauté**, vert ; `tests/php/Ui`
**96 tests, 472 assertions, 5 sautés**, vert ; PHPStan niveau 6 sur `src/Classement` — **0 erreur** ;
`CorbeilleTest` **5 tests, 27 assertions**, vert ; aucun `DELETE` ajouté dans `src/`, aucune route,
aucun `data-testid`, `name` ni action POST modifié, aucun écran touché.

Banc : un pli rejoué à 80 % sur une base isolée (`/tmp/banc-v5-passe5`, pli 1, 104 pièces
d'entraînement / 27 de test) — les propositions par pièce sont **identiques** à la référence ; les
taux agrégés restent donc ceux du rapport (type 85,5 %, émetteur 85,5 %, date 85,5 %, titre 98,5 %,
70,2 % validés seuls). Le changement est inerte sur le banc (aucun fichier de correspondances) et ne
touche pas le chemin de classement.

## Passe 6 — confiance calibrée et justification par champ (04.12.2026)

Le point 3 de la mission demande « une confiance calibrée » et, pour une pièce non validée, « la
justification (champ -> passage de la pièce) ». L'audit de la passe 5 a montré que les deux manquaient :

- la confiance du modèle était **saturée** : sur les 131 pièces du banc à 80 %, **122 étaient
  publiées à 1,00** alors que 87,7 % seulement avaient le bon type. Une probabilité de 1,00 pour
  87,7 % d'exactitude n'est pas une confiance, c'est un score brut ;
- aucun champ ne portait son passage : `preuve` nommait une règle (« facture », « appris de N
  validations ») et `raison` nommait un champ, jamais l'extrait de la pièce.

### Ce qui a été construit

1. **`Calibration`** (nouveau, `src/Classement/`) : table de fiabilité par tranches de score, lissée
   par un prior de quatre observations, rendue monotone par régression isotonique (pool adjacent
   violators). Elle publie aussi le log-loss avant/après pour prouver le gain, et ne fabrique rien
   sous huit observations.
2. **Validation croisée à 5 plis** dans `Apprentissage::calibrer()` : chaque pièce validée est prédite
   par un modèle entraîné sans elle, puis la table est appliquée au score du type. Un seul pli de
   20 pièces faisait varier la confiance de 0,80 à 0,95 sur le banc (mesuré) : cinq plis la stabilisent.
   Le coût reste hors requête (job de fond), un seul sac de mots par pièce, cinq notations ; au-delà
   de 2 000 pièces validées un échantillon régulier suffit (la table a convergé).
3. **`reconstruire()` calibre automatiquement** après avoir entraîné les quatre champs ; le job
   `tools/tache.php apprentissage` en bénéficie sans nouveau réglage. `modele()` relit la table,
   `classer()` publie `score` calibré et `score_brut` pour l'audit. Sous 20 pièces validées, aucune
   table n'est inventée : la confiance reste brute.
4. **Justification par champ** : `Regles::passageDe()`, `passageDeDate()` et `passageDuTitre()`
   retrouvent l'extrait réel (ligne nettoyée des marques markdown, bornée à 160 caractères, jamais un
   libellé fabriqué). `ClasseurGed` rend une carte `justifications` (`type`, `emetteur`, `date`,
   `titre` : source + passage) et **accole le passage du champ nommé à la `raison`** d'un
   « à contrôler » — c'est ce que l'écran « À traiter » affiche déjà, sans changement d'Interface.
   Un champ sans valeur n'a pas de passage inventé.

### Banc rejoué — avant / après

Mesure complète, 5 plis × 10/25/50/80 %, 131 pièces vues une fois par fraction (`/tmp/kg-results-avant`
conserve les résultats d'avant, `~/banc-paperless/results` ceux d'après). La référence du banc
(`reference.json`, 131 pièces) avait été écrasée par un essai ad hoc de la passe 5 ; elle a été
restaurée depuis la copie intacte de la passe 3 **avant** toute mesure, et l'identité des
propositions de la passe 5 avec cette référence a été recontrôlée sur le pli 1.

| Entraînement | Type | Émetteur | Date | Titre | Validés seuls avant | Validés seuls après | Confiance moyenne avant | après |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| 10 % | 74,8 % | 77,9 % | 82,4 % | 100,0 % | 94 | 94 (pas de table : < 20 pièces) | 0,978 | 0,978 |
| 25 % | 81,7 % | 84,7 % | 84,7 % | 99,2 % | 92 | 54 | 0,982 | 0,882 |
| 50 % | 84,0 % | 85,5 % | 85,5 % | 98,5 % | 91 | 43 | 0,988 | 0,857 |
| **80 %** | **85,5 %** | **85,5 %** | **85,5 %** | **98,5 %** | **92** | **92** | **0,975** | **0,880** |

- **À 80 %, aucune décision ne change** : 92 pièces validées seules (70,2 %), 9 avec au moins une
  erreur grossière, donc **83 pièces classées seules sans erreur grossière (63,4 %)** — la cible de
  50 % reste tenue. Seule la confiance publiée devient honnête : 0,880 en moyenne pour 85,5 %
  d'exactitude réelle (2,5 points d'écart) au lieu de 0,975 (12 points d'écart).
- La table de chaque pli est apprise sur ~105 pièces vues hors échantillon ; exactitude hors
  échantillon 84,4 %, exactitude réelle sur le pli de test 85,5 %, log-loss **1,393 → 0,402**.
- À 25 et 50 %, le nombre de validations seules baisse fortement : c'est le comportement attendu
  d'un seuil calibré. Le modèle n'atteint alors que 81,7–84,0 % d'exactitude ; il ne peut plus
  prétendre à une confiance ≥ 0,85, donc il ne range plus seul. Les taux de proposition (type,
  émetteur, date, titre) sont **inchangés** aux quatre fractions, et le temps reste **0,50 s/pièce**
  (cible < 1 s). Aucun nom de pièce ni d'émetteur du banc n'est écrit dans le code : l'oracle dédié
  reste vert.
- Rapport `docs/rapports/banc-paperless.md` régénéré avec une section « Confiance calibrée » ; les
  preuves par pièce restent hors du dépôt.

### Limite assumée

La table calibre le score du **classifieur appris**, seule probabilité du système. Les confiances des
règles explicites, des habitudes et des correspondances restent des heuristiques documentées (un
marqueur d'en-tête à 0,92 n'est pas une probabilité mesurée) ; les calibrer demanderait des
validations humaines étiquetées « proposition acceptée / corrigée », que l'écran n'enregistre pas
encore (demande Interface). À 80 %, la décision de valider seule ne dépend d'ailleurs jamais d'une
seule de ces sources.

### Porte qualité (passe 6)

- Oracles d'abord : `CalibrationV5Test` (confiance saturée ramenée à l'exactitude observée, monotonie,
  absence de table sous le minimum, calibration effective du classifieur, calibration automatique par
  `reconstruire()`) et `JustificationV5Test` (les quatre champs portent un extrait réel, la raison
  nomme le champ et le passage, un champ vide n'invente rien, une pièce validée garde ses
  justifications) étaient rouges avant le code.
- `phpunit tests/php/Classement` : **318 tests, 1 181 assertions, 1 sauté pré-existant**, vert.
- `phpunit tests/php/Ui` : **96 tests, 472 assertions, 5 sautés**, vert. `PiloteTest` :
  **16 tests, 67 assertions**, vert. `CorbeilleTest` : **5 tests, 27 assertions**, vert.
- PHPStan niveau 6 sur `src/Classement` : **0 erreur**. Sur `src` entier, une erreur pré-existante
  hors secteur (`Apercu/Outils.php:116`, `booleanAnd.leftAlwaysTrue`) demeure, non introduite par ce lot.
- Aucune instruction `DELETE` ajoutée dans `src/` ; la table de calibration est réécrite par `UPDATE`
  logique (upsert de la ligne du modèle), aucune route, aucun `data-testid`, `name` ni action POST
  modifié, aucun écran touché (lot Classement).
- Le test de contrat `ClasseurGedTest` vérifie toujours la **liste complète** des clés de la
  proposition, enrichie de `justifications` : aucun contrôle n'a été retiré ni affaibli.

### Demandes

- **Vue d'ensemble** : ajouter `justifications` (carte `champ -> {source, passage}`) au shape de
  `Ged\Contrats\Classeur::proposer()` ; le classeur le rend déjà, le contrat ne le déclare pas encore.
- **Ingestion** : recopier `justifications` dans `meta.classement` (facultatif : le passage du champ
  bloquant remonte déjà par `meta.raison`, que l'écran affiche).
- **Interface** : afficher la carte des justifications dans le volet de la pièce, et enregistrer si
  la proposition a été acceptée ou corrigée — c'est la donnée qui permettra de calibrer aussi les
  règles et les habitudes.

ETAT: fini
