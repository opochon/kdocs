# Banc K-GED rejoué — 09.12.2026

Mesure refaite avec le fichier de vérité du banc Paperless (`reference.json`, 131 pièces) récupéré
de la GMKtec, et le corpus correspondant. Le texte vient du fonds quand la pièce y est (même empreinte
SHA-256), sinon de `pdftotext` : c'est le mode « texte stocké », celui de la production. Le corpus et
la vérité restent **hors dépôt** (données réelles) ; ce rapport ne publie que des agrégats.

Commande : `php tools/banc/evaluer-kged.php --reference=… --corpus=… --json=…`

## Résultat du classeur seul (règles + apprentissage, sans IA)

| Mesure | Valeur |
|---|---:|
| Pièces | 131 |
| Type exact | **63,4 %** |
| Émetteur exact | **78,6 %** |
| Date exacte | **77,1 %** |
| Titre utilisable | **98,5 %** |
| Trois champs (hors titre) justes | 55,7 % |
| Validés seuls (sans preuve structurée) | 0 |
| Validés seuls avec `CLASSEMENT_PREUVE_STRUCTUREE=1` | **59 (45,0 %), 59 justes, 0 faux** |

Le seuil A (≥ 50 % classés seuls sans erreur grossière) n'est donc **pas atteint** : 45,0 %, mais
sans aucune erreur parmi les validés.

## Résultat sur l'instance `kged_local` (porte du classement, après reclassement)

`php tools/classement/objectif.php --verite=…` : **type 71 %, émetteur 73 %, date 81 %** sur 131 pièces.

## Ce que la mesure apprend

1. **Le type est le champ le plus faux**, pas l'émetteur. La matrice de confusion montre trois
   familles : `Autre` (14 pièces de vérité) que le classeur ne propose jamais — il préfère deviner ;
   `Décision` proposée « Courrier » 9 fois sur 16 ; `Correspondance` toujours proposée « Courrier ».
   La nomenclature porte deux synonymes (`Correspondance`/`Courrier`) et le classeur a choisi le second.
2. **Les pièces sans émetteur ne sont pas toutes un défaut** : sur les 15 pièces sans émetteur de
   l'instance, la vérité en déclare **10 sans émetteur** (analyses internes, conventions entre
   particuliers, pièces sans texte). Le taux de couverture (89 %) sous-estime donc le résultat réel.
3. **La date** se trompe surtout sur les pièces à plusieurs dates (relevés, décisions) : c'est HE-053.

## Suites mesurables

- Aligner le vocabulaire des types sur celui de la vérité (synonymes, `Autre` assumé) : gain attendu
  le plus fort sur le type.
- HE-053 : date d'émission (date d'arrêté d'un relevé, date de décision).
- Rejouer ce banc à chaque lot (`objectif.php --verite` sur l'instance + ce banc sur le corpus).
