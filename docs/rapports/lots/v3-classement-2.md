# Lot v3-classement-2 — rapport

**Secteur** : Classement (serveur). **Agent** : DeepCode. **Date** : 04-12-2026.
**Périmètre** : `src/Classement/`, `tools/classement/`, nomenclature par défaut, tests. Aucun gabarit d'écran.

## Constat de départ (instance réelle, 131 documents)

Le banc synthétique passait à 100 %, mais une mesure à blanc sur l'instance réelle montrait quatre
régressions : 106/131 pièces rangées sous `Emetteur_a_identifier`, 4 émetteurs crédibles effacés,
25 vrais titres remplacés par un repli `Type AAAA-MM-JJ`, 65 raisons « le type proposé par l'IA n'a
aucun indice dans le texte », et des types métier (Relevé, Décompte, Courrier, Décision…)
rabattus vers « Autre » ou une famille voisine.

## Ce qui change

- **Conservation du titre** (`Ged\Classement\Reclassement`) : un titre existant utilisable et non
  générique n'est jamais remplacé. On ne remplace que `005`, une référence seule ou un nom de fichier
  brut ; un nom de fichier lisible est un vrai titre. Un titre générique n'est remplacé que par un
  titre plus riche (pas de générique → générique).
- **Conservation de l'émetteur** : un émetteur existant crédible (raison sociale, forme juridique,
  nom propre, marque) n'est jamais effacé ; seules les phrases peuvent l'être.
- **Émetteur du lot** : une pièce centrale d'un scan multipage n'a pas d'en-tête ; l'émetteur lu sur
  une autre pièce du même fichier source (`origine.lot`) s'applique. `Emetteur_a_identifier` ne reste
  que si le lot n'en porte aucun.
- **Lecture réelle** (`Regles`) : en-têtes de banque en majuscules sans forme juridique, marque suivie
  de son adresse, factures en colonnes (cellules markdown), lignes de type longues, mots coupés en fin
  de ligne, courriels dont l'expéditeur n'est que dans l'adresse (forme affichée cherchée dans le
  texte, jamais le domaine brut), pieds de page `Bricolux Modèle - … - S.A.S.U…`. Les libellés de
  produit, les adresses, les blocs destinataires et les noms de personne ne créent plus de dossier.
- **Nomenclature** : `Nomenclature::TYPES_DEFAUT` garde les sept types ratifiés et leur ajoute
  `Relevé`, `Décompte`, `Courrier`, `Confirmation de commande`, `Police d'assurance`, `Décision`,
  `Attestation`. « Poser les types » AJOUTE les manquants sans renommer, désactiver ni supprimer les
  existants (un type renommé n'est pas ré-ajouté sous son ancien nom).
- **Type absent** : `ClasseurGed` conserve le type LU, ne valide pas seul et nomme la raison
  « type « X » absent de la nomenclature : à ajouter ». `reclasser.php` publie `types_a_ajouter`
  (console et JSON) ; aucun rabattement vers « Autre ».
- **Rapport de reclassement** : compteurs `titres_conserves`, `emetteurs_conserves`,
  `emetteurs_par_lot`, `emetteur_a_identifier` ; `types_a_ajouter` en JSON. Dry-run par défaut,
  `--appliquer` seul écrit, aucune exclusion ni suppression, erreurs nommées.

## Mesure sur l'instance réelle — lecture seule

Méthode : `.env` de l'instance pointé (base et fonds), puis commande **sans `--appliquer`** :

```bash
php tools/classement/reclasser.php --json
```

Aucune écriture, aucune suppression. Le classeur est construit en dry-run avec
`enregistrerDestinataires: false` : même la mémoire d'apprentissage des destinataires n'est pas
écrite ; un test dédié verrouille cette lecture seule. Seuls des compteurs agrégés sont publiés ici ;
aucun nom de document ni contenu réel n'est reporté dans le dépôt.

| Indicateur (131 documents) | Avant | Après (passe 3) | Cible |
|---|---:|---:|---:|
| Pièces dont le chemin prévu contient `Emetteur_a_identifier` | 106 | **15** (11,5 %) | ≤ 19 (15 %) |
| Émetteurs crédibles perdus (existant crédible → vide) | 4 | **0** | 0 |
| Vrais titres dégradés (titre lisible → générique) | 25 | **0** | 0 |
| Replis génériques proposés | — | **1**, sur un titre brut purement numérique | 0 titre lisible |
| Titres purement numériques proposés | — | **0** | 0 |
| Raisons « le type proposé par l'IA n'a aucun indice dans le texte » | 65 | **10** | ≤ 21 |
| `Relevé` / `Décompte` / `Courrier` rabattus vers « Autre » | 45 | **0** | 0 |
| Émetteurs repris d'une autre pièce du même fichier source | — | **19** | — |
| Pièces examinées / erreurs | 131 | **131 / 0** | 131 / 0 |

> La passe 2 publiait 11 pièces sous `Emetteur_a_identifier` : ce compteur ne parcourait que les
> pièces **modifiées**. La passe 3 mesure toutes les pièces (voir plus bas) ; le chiffre exact de la
> même mesure, avant les corrections d'émetteur de la passe 3, était **24/131 (18,3 %)**.

Détail des raisons (passe 3, 131 pièces) : 76 « type … absent de la nomenclature : à ajouter »
(Relevé, Courrier, Décompte, Décision, Police d'assurance), 15 divergences IA/texte, 11 « IA
indisponible », 10 « aucun indice », 6 contrôles d'émetteur. Types proposés sur les pièces
modifiées : Relevé 48, Contrat 22, Courrier 6, Facture 4, Correspondance 3, Autre 2, Reçu 1.

Répartition finale des types (131 pièces) : Relevé 61, Contrat 28, Facture 12, Courrier 10,
Décompte 6, Autre 5, Reçu 4, Correspondance 3, Décision 1, Police d'assurance 1. Aucun Relevé,
Décompte ni Courrier n'a été rabattu vers « Autre » ; les 5 « Autre » sont des valeurs déjà posées
ou une proposition IA explicite, jamais un repli de type métier.

Statuts après ce rejeu : 131 à contrôler (11 « IA indisponible », types métier encore absents de la
nomenclature de l'instance). La passe 1 en comptait 4 validés seuls ; l'écart vient des réponses de
l'IA, pas d'un changement de règle de validation. Après « Poser les types », les pièces dont le type
et les preuves concordent pourront être validées sans changement de code.

Coût mesuré : 15 min 13 s pour 131 appels IA réels (11 min 11 s au rejeu précédent), aucune erreur de
classement, aucune écriture.

## Contre-vérification indépendante (passe 2, 04-12-2026)

La mesure ci-dessus a été rejouée telle quelle (`.env` de `C:\ged-local\derniere`, **sans
`--appliquer`**), avec le code livré, pour vérifier les chiffres plutôt que les reprendre :

```bash
php tools/classement/reclasser.php --json
```

Résultat : 131 documents examinés en **12 min 40 s**, code de sortie **0**, `stderr` vide, mode
`dry-run`. Cibles tenues, avec la même variance d'IA que la première mesure :

| Indicateur (131 documents) | Mesure 1 | Rejeu passe 2 | Cible |
|---|---:|---:|---:|
| Chemins prévus sous `Emetteur_a_identifier` | 11 (8,4 %) | **11 (8,4 %)** | ≤ 19 |
| Émetteurs crédibles perdus | 0 | **0** | 0 |
| Vrais titres dégradés | 0 | **0** | 0 |
| Replis génériques proposés | 3 | **2**, tous sur un titre brut numérique | 0 titre lisible |
| Raisons « aucun indice » | 14 | **14** | ≤ 21 |
| `Relevé`/`Décompte`/`Courrier` rabattus vers « Autre » | 0 | **0** | 0 |
| Statuts finaux | 4 validés / 127 à contrôler | **4 / 127** | — |

Le rejeu publie `types_a_ajouter` = `Courrier`, `Relevé`, `Décision`, `Décompte`,
`Police d'assurance` (74 raisons « type absent », aucun repli). Répartition des types du rejeu :
Relevé 61, Contrat 29, Facture 13, Courrier 8, Décompte 6, Autre 5, Correspondance 4, Reçu 3,
Décision 1, Police d'assurance 1 — l'écart de 2 pièces avec la mesure 1 (Facture/Autre/Reçu) vient
des réponses de l'IA, pas d'un changement de code.

Lecture seule vérifiée après le rejeu : `classement_choix` reste à **1** ligne, aucun registre de
destinataires n'est créé, `documents` reste à **131**, aucune pièce déplacée, arbre Git propre.
Les deux seules tolérances restantes sont les 2 replis génériques sur des titres bruts purement
numériques (règle 1 : seuls ceux-là peuvent être remplacés) et les 6 pièces « IA indisponible ».

## Passe 3 — banc réaliste et mesure exhaustive (04-12-2026)

La passe 2 laissait deux angles morts, tous deux corrigés ici.

**1. Le compteur `emetteur_a_identifier` était trop étroit.** Il n'était incrémenté que dans la
branche « pièce modifiée » : une pièce déjà bien typée mais sans émetteur, un choix humain conservé
ou une pièce en erreur n'étaient jamais comptés. `Reclassement::cheminPrevu` calcule désormais le
chemin pour TOUTES les pièces et `reclasser.php` compte avant de décider si la pièce change ; les
lignes inchangées publient aussi `chemin_prevu`. Même mesure, compteur corrigé : **24/131 (18,3 %)**,
au-dessus de la cible — le chiffre de la passe 2 (11) était donc une sous-estimation.

**2. Le banc ne portait pas les mises en page réelles.** Quatre pièces synthétiques ajoutées
(65 → 69) :
- facture en colonnes dont le titre vit dans une cellule ;
- relevé bancaire avec mot coupé en fin de ligne ;
- CGV de 57 lignes sur deux pages ;
- lettre portant l'en-tête de l'expéditeur ET le bloc du destinataire.

Elles ont révélé deux défauts de lecture : `ligneTitre` collait les colonnes voisines au titre
(« Facture 7516998335 Date : … ») et `lireDestinataires` prenait l'en-tête de l'expéditeur pour un
destinataire dès qu'un bloc destinataire le suivait — le destinataire devenait alors l'émetteur.
Corrections : lecture cellule par cellule ; un bloc voisin d'une civilité n'est plus compté comme
« autre en-tête ». Un test de couverture empêche de retirer ces quatre pièces.

**3. Formes juridiques effacées.** Une raison sociale dont le nom distinctif est un seul mot suivi
d'une forme (`Comptaline Sàrl`) était rejetée comme une phrase ; SAS/SASU/SNC manquaient au signal
d'organisation. Les deux règles sont corrigées, et l'émetteur du lot propage le nom aux pages du
même fichier source : **24 → 15 pièces (11,5 %)** sous `Emetteur_a_identifier`, sans effacer un
émetteur crédible.

### Contre-vérification déterministe (indépendante de l'IA)

Sur les métadonnées de l'instance : **17** émetteurs crédibles, **0** effaçables ; **120** titres
lisibles, **0** dégradables par un repli générique ; 3 titres génériques améliorables par un titre
plus riche ; 8 titres purement numériques (remplaçables, règle 1).

### Lecture seule

Rejeu de `.env` de `C:\ged-local\derniere`, **sans `--appliquer`**, code de sortie **0**, `stderr`
vide, 131 pièces, 15 min 13 s. Après le rejeu : `documents` = **131**, `classement_choix` = **1**
(ligne pré-existante, aucun destinataire ajouté), 0 pièce supprimée, arbre Git propre.

## Banc synthétique (cibles conservées)

```bash
php tools/classement/evaluer.php
```

| Mode | Type | Émetteur | Date | Titres exacts | Validés sans contrôle | Erreurs parmi validés | Porte |
|---|---:|---:|---:|---:|---:|---:|---|
| règles | 100 % (69/69) | 100 % | 100 % | 100 % (69/69) | 0 | 0 | FRANCHIE |
| IA simulée | 100 % (69/69) | 100 % | 100 % | 100 % (69/69) | 65/69 (94,2 %) | 0 | FRANCHIE |

Le corpus compte 69 pièces depuis la passe 3 (colonnes, mot coupé, CGV longue, lettre avec bloc
destinataire) ; un test de couverture verrouille leur présence.

Preuves régénérées : `recette/preuves/classement/classement-eval-{regles,ia-simule}-apres.{json,md}`.

## Passe 4 — rejeu de clôture sur l'instance (04-12-2026)

L'instance porte désormais **133 pièces** (2 de plus qu'à la passe 3). Rejeu de la même commande à
blanc, `.env` de `C:\ged-local\derniere`, **sans `--appliquer`** : `stderr` vide, **12 min 42 s**,
133 pièces examinées, code de sortie **1** parce que les **2 erreurs** sont nommées (« texte
absent : ni `.meta.json` ni `pdftotext` ne lisent la pièce ») ; aucune des deux n'est sous le dossier
neutre, donc elles ne faussent pas le compteur `Emetteur_a_identifier`. Le code 1 est le contrat de
l'outil : toute erreur par pièce est signalée et n'est jamais un 500 muet.

| Indicateur (133 documents) | Passe 3 (131) | Passe 4 (133) | Cible |
|---|---:|---:|---:|
| Chemins prévus contenant `Emetteur_a_identifier` | 15 (11,5 %) | **15 (11,3 %)** | ≤ 20 (15 %) |
| Vrais titres dégradés (titre lisible → générique) | 0 | **0** sur 122 titres lisibles | 0 |
| Émetteurs crédibles perdus (crédible → vide) | 0 | **0** sur 19 crédibles | 0 |
| Replis génériques proposés | 1 | **2**, tous deux sur un titre brut purement numérique | 0 titre lisible |
| Titres purement numériques proposés | 0 | **0** | 0 |
| Raisons « le type proposé par l'IA n'a aucun indice dans le texte » | 10 | **15** | ≤ 21 |
| `Relevé` / `Décompte` / `Courrier` rabattus vers « Autre » | 0 | **0** | 0 |
| Émetteurs repris d'une autre pièce du même fichier source | 19 | **18** | — |
| Titres lisibles conservés | — | **120** | — |
| Émetteurs crédibles conservés | — | **19** | — |
| Pièces examinées / erreurs | 131 / 0 | **133 / 2** (entrées illisibles, 0 erreur de classement) | 133 / 0 |

`types_a_ajouter` = **Relevé, Décision, Décompte, Courrier, Police d'assurance** (71 raisons « type
absent », aucun rabattement). Répartition finale : Relevé 61, Contrat 29, Facture 13, Autre 7,
Décompte 6, Courrier 5, Correspondance 4, Reçu 4, Décision 1, Police d'assurance 1, type vide 2
(pièces au texte illisible). Statuts : 2 validés, 131 à contrôler. 4 pièces « IA indisponible »,
15 « aucun indice », 10 divergences IA/texte, 4 contrôles d'émetteur (détail sans nom de document).

Types déjà posés corrigés par le rejeu, sans passage par « Autre » : 46 `Courrier` → `Relevé`
(relevés bancaires mal typés, type lu retenu au rapport), 5 `Décompte` → `Facture`,
2 `Décompte` → `Contrat`, 1 `Relevé` → `Contrat`, 1 `Décompte` → `Relevé`.

Lecture seule confirmée après le rejeu : `documents` = **133**, `classement_choix` = **1** (ligne
pré-existante, aucun destinataire ajouté), 0 pièce supprimée ou déplacée, arbre Git propre. Les deux
fichiers de preuve produits sans suffixe (identiques aux `-apres`) ont été retirés.

## Passe 5 — vérification de clôture (04-12-2026)

Aucun code n'a changé depuis la mesure de la passe 4 (`HEAD` = `39cc10e9`, arbre propre) : le
périmètre du lot est donc tenu par cette mesure, qui n'est pas rejouée à l'identique (13 min d'appels
IA pour un résultat déjà établi). La passe 5 rejoue les portes rapides pour montrer que l'état livré
est toujours vert et qu'aucun élément du périmètre ne reste ouvert.

| Porte rejouée | Résultat |
|---|---|
| `php -d xdebug.mode=off vendor/bin/phpunit tests/php/Classement` | **275 tests, 992 assertions, 1 sauté pré-existant, vert** (60 s) |
| `php vendor/bin/phpstan analyse src --level=6` | **0 erreur**, baseline vide |
| `php tools/classement/evaluer.php` | règles **69/69** (type, émetteur, date, titres exacts) ; IA simulée **65/69 validés (94,2 %)**, 0 erreur ; porte **FRANCHIE** pour les deux modes |

Les preuves régénérées sans suffixe étaient identiques aux `-apres` commitées à l'horodatage près
(seule ligne `date` différente) ; elles n'ont pas été commitées, comme à la passe 4.

Éléments du périmètre : règles 1 à 5 livrées et testées, cibles d'acceptation tenues à la passe 4
(`Emetteur_a_identifier` 15/133 = 11,3 %, 0 titre lisible dégradé, 0 émetteur crédible perdu,
0 rabattement `Relevé`/`Décompte`/`Courrier` vers « Autre », raisons « aucun indice » 15 contre 65).
Reste hors secteur Classement, consigné en Demande : le planificateur de rangement public du Socle
(`DepotFichiers::cheminPrevu`) et l'exécution de « Poser les types » puis d'un `--appliquer` par
l'exploitant sur l'instance réelle.

## Porte qualité

- **Tests** : `php -d xdebug.mode=off vendor/bin/phpunit tests/php/Classement` → **275 tests,
  992 assertions, 1 sauté pré-existant, vert**. Socle + Ui + ClassesMetadata + RecetteMetier →
  **419 tests, 1 942 assertions, vert** (nomenclature complétée, « Poser les types » additif) ;
  `PiloteTest` + `RangementTest` → **29 tests, 134 assertions, vert**.
- **Analyse statique** : PHPStan niveau 6 sur `src` → **0 erreur**, baseline vide.
- **TDD** : oracles rouges d'abord (`ReclassementTest` 11 erreurs de classe absente, `ReglesReelTest`
  7 échecs, puis en passe 3 les deux titres/émetteurs de colonnes et destinataire, les deux formes
  juridiques, et la mesure exhaustive) puis verts après code.
- **Revue ECC** (php-reviewer, security-reviewer, silent-failure-hunter) : aucun constat
  CRITIQUE/HIGH. Aucun SQL, `exec` ni réseau dans les nouveaux fichiers ; `reclasser.php` nomme
  chaque erreur et continue ; `--appliquer` passe par `DepotFichiers::mettreAJour` (version, audit,
  index) ; aucun `DELETE`, aucune suppression de fichier ; aucune donnée réelle ni nom de client dans
  le code, les tests ou les preuves (noms fictifs).
- **Limite assumée** : la mesure IA dépend du réseau (11 pièces « IA indisponible » sur 131 à la
  passe 3, **4 sur 133** à la passe 4) ; le dry-run n'écrit rien et les pièces restent à contrôler
  tant que les types métier
  (`Relevé`, `Décompte`, `Courrier`, `Décision`, `Police d'assurance`) ne sont pas posés dans la
  nomenclature de l'instance. Le chemin prévu par `Reclassement::cheminPrevu` applique la règle de
  crédibilité du classement ; le dépôt ajoute sa propre garde « un émetteur douteux ne crée pas de
  dossier », d'où une demande Socle ci-dessous pour exposer le planificateur exact.

## Commits

- `dfe7c90` classement: lecture des en-têtes réels, colonnes et mots coupés (OPO)
- `ce17323` classement: reclassement conserve titres et émetteurs crédibles (OPO)
- `7e0a4f0` socle: nomenclature complétée, pose additive, type absent proposé (OPO)
- `2bd70e1` classement: pas de repli générique sur un titre générique (OPO)
- `5d1a1d2` classement: exemples fictifs dans les tests de lecture réelle (OPO)
- `b15f470` classement: rapport v3-classement-2 et journal du lot (OPO)
- `9c2a5f8` classement: reclassement à blanc strictement en lecture seule (OPO)
- `e48f055` classement: chiffres finaux de la mesure à blanc (OPO)
- `b8fb7a4` classement: contre-vérification de la mesure à blanc (OPO)
- `927fd5e8` classement: banc réaliste et lecture des en-têtes réels (OPO)
- `0bb2370b` classement: mesure exhaustive des pièces sans émetteur (OPO)
- `0ca402f0` classement: rapport de la passe 3 et journal du lot (OPO)
- `39cc10e9` classement: rejeu de clôture et rapport de la passe 4 (OPO)
- *(ce commit)* classement: vérification de clôture de la passe 5 (OPO)

## Demande au Socle

- Exposer un planificateur de rangement public, sans écriture, p. ex.
  `DepotFichiers::cheminPrevu(array $meta): string`, pour que `tools/classement/reclasser.php`
  mesure exactement le chemin qu'appliquera le dépôt (garde `emetteurPeutCreerDossier` incluse),
  sans dupliquer cette règle dans le secteur Classement.

ETAT: fini
