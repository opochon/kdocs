# Banc comparatif K-GED / Paperless-ngx — mêmes pièces, même protocole

> Mesure du **classement automatique et de l'apprentissage**, pas une démonstration produit. Les résultats détaillés (noms de fichiers, propositions par pièce) restent hors du dépôt, dans `~/banc-paperless/results/` ; ce rapport ne publie que des agrégats et des catégories de types.

Date du rapport : 2026-12-04 16:10.

## Protocole

| Point | Valeur |
|---|---|
| Corpus | 131 pièces synthétiques, 10 types de référence |
| Référence | `~/banc-paperless/reference.json`, hors dépôt |
| Validation croisée | 5 plis, graine fixe 20261204 |
| Fractions d'entraînement | 10 %, 25 %, 50 %, 80 % |
| Paperless-ngx | image officielle `paperlessngx/paperless-ngx:3.5.1`, SQLite, matching `Auto`, seuil 0,3, OCR commun Tesseract `fra+eng`, `PAPERLESS_OCR_MODE=skip` |
| K-GED | classeur réel `ClasseurGed`, sans IA (client inerte) ; validations humaines simulées → habitudes + modèle de Bayes |
| Découpage | identique pour les deux systèmes : chaque pièce est dans le test d'un seul pli, les fractions sont tirées dans les 80 % d'entraînement |
| Titre utilisable | non vide, ni nom de fichier, ni libellé générique d'un seul mot ; contient au moins deux mots significatifs ou un nombre d'au moins trois chiffres |
| Temps par pièce | Paperless : durée de la tâche de consommation + temps OCR mesuré pour les scans ; K-GED : lecture du texte (pdftotext ou OCR Tesseract des scans) + classement |

## Vérification de l'oracle

Chaque fraction et chaque système ont vu **131 pièces uniques**, sans doublon ni pièce manquante.

## Résultats principaux — 80 % d'entraînement

| Système | Type | Émetteur | Date | Titre utilisable | 3 champs hors titre | 4 champs (sans retouche) | Champs à corriger / pièce | Temps / pièce | Validé seul / appliqué auto |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| K-GED | 13,7 % | 18,3 % | 70,2 % | 83,2 % | 6,1 % | 6,1 % | 2,15 | 0,46 s | 6,9 % |
| Paperless-ngx | 82,4 % | 80,9 % | 61,8 % | 0,0 % | 53,4 % | 0,0 % | 1,75 | 2,54 s | 70,2 % |

> « 4 champs (sans retouche) » est la définition de la mission : type, émetteur, date et titre utilisable. Paperless-ngx ne compose pas de titre (il garde le nom du fichier), d'où un 4/4 mécaniquement nul ; la colonne « 3 champs hors titre » isole la qualité du classement métier.

## Courbe d'apprentissage

| Entraînement | Type K-GED | Émetteur K-GED | Date K-GED | Titre K-GED | 4/4 K-GED | Type Paperless | Émetteur Paperless | Date Paperless | Titre Paperless | 4/4 Paperless |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| 10 % (13 pièces/pli) | 13,0 % | 17,6 % | 70,2 % | 83,2 % | 5,3 % | 57,3 % | 61,1 % | 61,8 % | 0,0 % | 0,0 % |
| 25 % (33 pièces/pli) | 13,7 % | 18,3 % | 69,5 % | 83,2 % | 6,1 % | 72,5 % | 68,7 % | 61,8 % | 0,0 % | 0,0 % |
| 50 % (66 pièces/pli) | 14,5 % | 18,3 % | 70,2 % | 83,2 % | 6,1 % | 80,9 % | 77,1 % | 61,8 % | 0,0 % | 0,0 % |
| 80 % (105 pièces/pli) | 13,7 % | 18,3 % | 70,2 % | 83,2 % | 6,1 % | 82,4 % | 80,9 % | 61,8 % | 0,0 % | 0,0 % |

## Écarts K-GED − Paperless à 80 %

| Mesure | K-GED | Paperless | Écart |
|---|---:|---:|---:|
| Type | 13,7 % | 82,4 % | -68,7 pt |
| Émetteur | 18,3 % | 80,9 % | -62,6 pt |
| Date | 70,2 % | 61,8 % | +8,4 pt |
| Titre utilisable | 83,2 % | 0,0 % | +83,2 pt |
| 3 champs hors titre | 6,1 % | 53,4 % | -47,3 pt |
| 4 champs (sans retouche) | 6,1 % | 0,0 % | +6,1 pt |
| Champs à corriger / pièce | 2,15 | 1,75 | 0,40 |
| Temps / pièce | 0,46 s | 2,54 s | -2,08 s |

## Matrice de confusion des types — K-GED, 80 %

| Référence \ proposé | Attestation | Contrat | Correspondance | Decision | Decompte | Facture | Releve | Courrier | Police d’assurance | Total | Taux |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Attestation | 0 | 1 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 1 | 0,0 % |
| Autre | 1 | 5 | 1 | 0 | 0 | 0 | 2 | 5 | 0 | 14 | 0,0 % |
| Confirmation de commande | 0 | 3 | 0 | 0 | 0 | 2 | 0 | 9 | 0 | 14 | 0,0 % |
| Contrat | 0 | 2 | 0 | 0 | 0 | 1 | 0 | 0 | 0 | 3 | 66,7 % |
| Correspondance | 0 | 0 | 2 | 0 | 0 | 0 | 0 | 2 | 0 | 4 | 50,0 % |
| Decision | 0 | 9 | 0 | 1 | 1 | 0 | 0 | 4 | 1 | 16 | 6,3 % |
| Decompte | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 4 | 0 | 4 | 0,0 % |
| Facture | 0 | 1 | 0 | 0 | 0 | 10 | 0 | 0 | 0 | 11 | 90,9 % |
| Recu | 0 | 0 | 0 | 0 | 0 | 2 | 0 | 0 | 0 | 2 | 0,0 % |
| Releve | 0 | 3 | 0 | 0 | 1 | 0 | 3 | 55 | 0 | 62 | 4,8 % |

## Matrice de confusion des types — Paperless-ngx, 80 %

| Référence \ proposé | Autre | Confirmation de commande | Correspondance | Decision | Decompte | Facture | Recu | Releve | vide | Total | Taux |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Attestation | 0 | 1 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 1 | 0,0 % |
| Autre | 8 | 0 | 0 | 0 | 0 | 0 | 0 | 2 | 4 | 14 | 57,1 % |
| Confirmation de commande | 0 | 11 | 0 | 0 | 0 | 2 | 0 | 0 | 1 | 14 | 78,6 % |
| Contrat | 0 | 0 | 0 | 1 | 0 | 0 | 0 | 0 | 2 | 3 | 0,0 % |
| Correspondance | 0 | 1 | 2 | 0 | 0 | 0 | 0 | 0 | 1 | 4 | 50,0 % |
| Decision | 0 | 0 | 0 | 16 | 0 | 0 | 0 | 0 | 0 | 16 | 100,0 % |
| Decompte | 0 | 0 | 0 | 0 | 3 | 0 | 0 | 1 | 0 | 4 | 75,0 % |
| Facture | 0 | 1 | 0 | 0 | 0 | 8 | 0 | 0 | 2 | 11 | 72,7 % |
| Recu | 0 | 0 | 0 | 0 | 0 | 0 | 2 | 0 | 0 | 2 | 100,0 % |
| Releve | 1 | 0 | 0 | 0 | 2 | 0 | 0 | 58 | 1 | 62 | 93,5 % |

## Dix familles d'erreurs les plus fréquentes de K-GED

Les familles sont des catégories de défaut (type, émetteur, date, titre), jamais un nom d'émetteur ni un contenu de pièce.

| Famille | Occurrences | Part des pièces de test |
|---|---:|---:|
| émetteur non lu (vide) | 83 | 63,4 % |
| type confondu : Releve → Courrier | 55 | 42,0 % |
| titre générique (un seul mot) | 22 | 16,8 % |
| date fausse | 18 | 13,7 % |
| émetteur faux (autre nom) | 18 | 13,7 % |
| date proposée alors qu’aucune n’était attendue | 13 | 9,9 % |
| type confondu : Decision → Contrat | 9 | 6,9 % |
| type confondu : Confirmation de commande → Courrier | 9 | 6,9 % |
| date non lue (vide) | 8 | 6,1 % |
| émetteur proposé alors qu’aucun n’était attendu | 6 | 4,6 % |

## Lecture

- **Type** : Paperless-ngx 82,4 % contre K-GED 13,7 %.
- **Émetteur** : Paperless-ngx 80,9 % contre K-GED 18,3 %.
- **Date** : Paperless-ngx 61,8 % contre K-GED 70,2 %.
- **Titre** : K-GED compose un titre utilisable dans 83,2 % des cas ; Paperless-ngx conserve le nom du fichier (0,0 %).
- **Sans retouche sur les 4 champs** : K-GED 6,1 %, Paperless-ngx 0,0 % ; hors titre, K-GED 6,1 %, Paperless-ngx 53,4 %.
- **Coût de contrôle** : 2,15 champ à corriger par pièce pour K-GED, 1,75 pour Paperless-ngx.
- **Passage en automatique** : K-GED valide seul 6,9 % des pièces ; Paperless-ngx attribue automatiquement type et émetteur sur 70,2 %.
- **Apprentissage (type)** : K-GED 13,0 % → 13,7 % (+0,7 pt, quasi plat) ; Paperless-ngx 57,3 % → 82,4 % (+25,1 pt, progressif).
- **Temps** : 0,46 s/pièce pour K-GED, 2,54 s/pièce pour Paperless-ngx (OCR compris pour les scans).
- **Origine des propositions K-GED** : apprentissage 16, regle 115.
- **Habitudes K-GED** : aucune proposition retenue ne vient d’une habitude ; le classeur s’appuie sur l’émetteur lu par la règle, qui ne coïncide pas toujours avec l’émetteur validé.

### Ce que la courbe dit de l'apprentissage

La courbe compare les mêmes pièces de test avec 10 %, 25 %, 50 % et 80 % de pièces d'entraînement. Une courbe plate signifie que les validations simulées n'ont pas changé la proposition sur ces pièces ; une courbe montante signifie que l'apprentissage a un effet mesurable. Les deux systèmes sont jugés sur les mêmes découpages, avec la même graine.

## Limites

- Corpus synthétique de 131 pièces : les taux situent les systèmes sur ce fonds, ils ne sont pas une loi générale.
- Paperless-ngx est installé sans archive PDF/A (`PAPERLESS_ARCHIVE_FILE_GENERATION=never`) pour ne pas mélanger le temps d'archivage au temps de classement ; la consommation réelle est mesurée et le temps OCR des scans est ajouté (voir ci-dessous).
- K-GED est mesuré sans IA (client inerte) : le banc isole les règles, les habitudes et le modèle de Bayes. Le classement K-GED n'a pas été modifié pour ce lot.
- Les 9 pièces sans texte ont été océrisées une fois par Tesseract (même moteur que la chaîne K-GED) et fournies aux deux systèmes avec la même couche texte. Paperless-ngx est réglé en `PAPERLESS_OCR_MODE=skip` pour ne pas relancer OCRmyPDF, qui se bloque de façon reproductible sur une pièce de ce corpus ; le temps OCR mesuré est ajouté aux deux systèmes. Le temps Paperless mesure donc la consommation et le classement à texte égal.
- Aucun nom d'émetteur, nom de fichier ou contenu de pièce n'est publié dans ce rapport.

## Reproduire

```bash
tools/banc/paperless.sh start
php tools/banc/jouer-banc-paperless.php --base="$HOME/banc-paperless"
php tools/banc/comparer.php --base="$HOME/banc-paperless"
# ou en une commande :
php tools/banc/comparer.php --jouer --force
```

Les résultats détaillés et les textes extraits restent sous `~/banc-paperless/` (hors dépôt).

