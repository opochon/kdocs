# Classement — banc v3 — mode `ia-simule` — 2026-12-04 07:42

Corpus **fictif** : `C:\gedv2/tests/corpus/classement-eval` (65 PDF synthétiques).

| Mesure | Cible | Obtenu |
|---|---|---|
| Type exact | ≥ 90 % | **86.2 %** (56/65) |
| Émetteur exact | ≥ 85 % | **92.3 %** (60/65) |
| Date exacte | ≥ 90 % | **87.7 %** (57/65) |
| Titres non numériques | 100 % | **3.1 %** (2/65) |
| Titres exacts (tolérant) | — | 2/65
| Classés sans contrôle | — | 32 (49.2 %) |
| Erreurs parmi les classés sans contrôle (type, émetteur, date, titre) | 0 | **31** |
| Taux d'erreur parmi les classés sans contrôle | 0 % | **96.9 %** |

> Compteur recalculé depuis le détail enregistré avec la définition stricte : un titre purement numérique
> (« 005 », « 003 ») est une erreur, même quand type, émetteur et date sont justes.

## Matrice de confusion des types

| Attendu \ Proposé | Attestation | Avis d’impôt | Contrat | Courrier | Document RH | Décision | Décompte | Facture | Note de crédit | Police d’assurance | Relevé | Reçu |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Courrier | 0 | 0 | 2 | 13 | 0 | 4 | 0 | 0 | 0 | 1 | 0 | 0 |
| Relevé | 0 | 0 | 0 | 0 | 0 | 0 | 1 | 0 | 0 | 0 | 9 | 0 |
| Facture | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 8 | 0 | 0 | 0 | 0 |
| Décision | 0 | 0 | 1 | 0 | 0 | 2 | 0 | 0 | 0 | 0 | 0 | 0 |
| Contrat | 0 | 0 | 5 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 |
| Reçu | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 3 |
| Décompte | 0 | 0 | 0 | 0 | 0 | 0 | 3 | 0 | 0 | 0 | 0 | 0 |
| Attestation | 3 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 |
| Police d’assurance | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 3 | 0 | 0 |
| Avis d’impôt | 0 | 3 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 |
| Note de crédit | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 2 | 0 | 0 | 0 |
| Document RH | 0 | 0 | 0 | 0 | 2 | 0 | 0 | 0 | 0 | 0 | 0 | 0 |

