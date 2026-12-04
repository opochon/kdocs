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

| Indicateur (131 documents) | Avant | Après | Cible |
|---|---:|---:|---:|
| Pièces dont le chemin prévu contient `Emetteur_a_identifier` | 106 | **11** (8,4 %) | ≤ 19 (15 %) |
| Émetteurs crédibles perdus (existant crédible → vide) | 4 | **0** | 0 |
| Vrais titres dégradés (titre lisible → générique) | 25 | **0** | 0 |
| Replis génériques proposés | — | **3**, sur des titres bruts purement numériques | 0 titre lisible |
| Titres purement numériques proposés | — | **0** | 0 |
| Raisons « le type proposé par l'IA n'a aucun indice dans le texte » | 65 | **14** | ≤ 21 |
| `Relevé` / `Décompte` / `Courrier` rabattus vers « Autre » | 45 | **0** | 0 |

Détail des raisons après (131 pièces) : 61 « type Relevé absent de la nomenclature : à ajouter »,
8 « type Courrier absent… », 4 « type Décompte absent… », 1 « type Police d'assurance absent… »,
14 « aucun indice », 2 « IA indisponible » ; le reste est constitué de divergences IA/texte et de
contrôles d'émetteur, chacun nommé. Types proposés : `Relevé`, `Courrier`, `Décision`, `Décompte`,
`Police d'assurance`.

Répartition finale des types (131 pièces) : Relevé 61, Contrat 29, Facture 11, Courrier 8, Autre 6,
Décompte 6, Reçu 4, Correspondance 4, Décision 1, Police d'assurance 1. Aucun Relevé, Décompte ni
Courrier n'a été rabattu vers « Autre » ; les 6 « Autre » sont des valeurs déjà posées ou une
proposition IA explicite, jamais un repli de type métier.

Statuts après : 4 validés seuls, 127 à contrôler. Les 61 relevés restent à contrôler tant que le type
`Relevé` n'est pas posé dans la nomenclature de l'instance ; après « Poser les types », ils pourront
être validés par la règle IA + texte, sans changement de code.

Coût mesuré : 11 min 54 s pour 131 appels IA réels (délai 20 s, une reprise). Aucune erreur de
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

## Banc synthétique (cibles conservées)

```bash
php tools/classement/evaluer.php
```

| Mode | Type | Émetteur | Date | Titres exacts | Validés sans contrôle | Erreurs parmi validés | Porte |
|---|---:|---:|---:|---:|---:|---:|---|
| règles | 100 % (65/65) | 100 % | 100 % | 100 % (65/65) | 0 | 0 | FRANCHIE |
| IA simulée | 100 % (65/65) | 100 % | 100 % | 100 % (65/65) | 61/65 (93,8 %) | 0 | FRANCHIE |

Preuves régénérées : `recette/preuves/classement/classement-eval-{regles,ia-simule}-apres.{json,md}`.

## Porte qualité

- **Tests** : `php -d xdebug.mode=off vendor/bin/phpunit tests/php/Classement` → **267 tests,
  976 assertions, 1 sauté pré-existant, vert**. Socle + Ui + ClassesMetadata + RecetteMetier →
  **419 tests, 1 942 assertions, vert** (nomenclature complétée, « Poser les types » additif).
- **Analyse statique** : PHPStan niveau 6 sur `src` → **0 erreur**, baseline vide.
- **TDD** : oracles rouges d'abord (`ReclassementTest` 11 erreurs de classe absente, `ReglesReelTest`
  7 échecs, `ReglesV3Test`, `NomenclatureTest`) puis verts après code.
- **Revue ECC** (php-reviewer, security-reviewer, silent-failure-hunter) : aucun constat
  CRITIQUE/HIGH. Aucun SQL, `exec` ni réseau dans les nouveaux fichiers ; `reclasser.php` nomme
  chaque erreur et continue ; `--appliquer` passe par `DepotFichiers::mettreAJour` (version, audit,
  index) ; aucun `DELETE`, aucune suppression de fichier ; aucune donnée réelle ni nom de client dans
  le code, les tests ou les preuves (noms fictifs).
- **Limite assumée** : la mesure IA dépend du réseau (3 pièces « IA indisponible » sur 131 au
  premier passage, 6 au rejeu) ; le dry-run n'écrit rien, la validation des 61 relevés attend la pose
  du type `Relevé` par l'administrateur.

## Commits

- `dfe7c90` classement: lecture des en-têtes réels, colonnes et mots coupés (OPO)
- `ce17323` classement: reclassement conserve titres et émetteurs crédibles (OPO)
- `7e0a4f0` socle: nomenclature complétée, pose additive, type absent proposé (OPO)
- `2bd70e1` classement: pas de repli générique sur un titre générique (OPO)
- `5d1a1d2` classement: exemples fictifs dans les tests de lecture réelle (OPO)
- `b15f470` classement: rapport v3-classement-2 et journal du lot (OPO)
- `9c2a5f8` classement: reclassement à blanc strictement en lecture seule (OPO)
- `e48f055` classement: chiffres finaux de la mesure à blanc (OPO)
- *(ce commit)* classement: contre-vérification de la mesure à blanc (OPO)

ETAT: fini
