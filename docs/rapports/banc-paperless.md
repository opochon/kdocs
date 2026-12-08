# Banc n° 0 — classement sur le corpus réel

Mesure du 08.12.2026, branche `chantier/classement`. Le corpus et sa vérité restent **hors dépôt** ;
ce rapport ne publie que des agrégats, aucun nom de document ni de client.

## Ce qui est mesuré

Le classeur de l'ingestion (`Ged\Classement\ClasseurGed`) reçoit le texte de chaque pièce et propose
type, émetteur et date. La vérité a été établie pièce par pièce (131 pièces visibles ; 9 PDF sans
texte natif passent par Tesseract). Trois mesures :

1. **suggestions** : exactitude du type, de l'émetteur et de la date, sans aucune validation seule ;
2. **validés seuls** : pièces que le classeur range sans contrôle humain, avec type, émetteur et date
   justes, et **zéro erreur grossière** ;
3. **garde** : aucune pièce validée sans date ni émetteur.

## Résultats

| Mode | Pièces | Type | Émetteur | Date | Validés seuls sans erreur | Erreurs grossières | Validés sans date/émetteur |
|---|---:|---:|---:|---:|---:|---:|---:|
| texte stocké, sans preuve | 131 | 94,7 % | 75,4 % | 90,5 % | 0 | 0 | 0 |
| texte stocké + preuve structurée | 131 | 94,7 % | 75,4 % | 90,5 % | **69 (52,7 %)** | **0** | **0** |
| `pdftotext` natif + preuve | 122 | 96,7 % | 78,8 % | 92,1 % | **70 (57,4 %)** | **0** | **0** |
| Tesseract seul + preuve | 131 | **97,0 %** | 75,4 % | 91,4 % | **70 (53,4 %)** | **0** | **0** |

Les seuils du chantier sont franchis en mode **preuve structurée** : catégorie ≥ 85 %, ≥ 50 % classés
seuls sans erreur grossière, 0 validé sans date ni émetteur. La preuve structurée est activée par
`CLASSEMENT_PREUVE_STRUCTUREE=1` ; à `0` (défaut), le comportement V2-03 est inchangé : le classeur
suggère, ne valide rien seul hors habitude/IA.

## Niveau 1

La GMKtec (`192.168.1.249:9091` texte, `:9092` vision) n'a pas répondu le 08.12.2026 (timeout HTTP).
La mesure avec LightOnOCR + Qwen n'est donc **pas** publiée ; elle sera rejouée dès que les ports
répondent. Le client OpenAI-compatible est couvert par les tests existants
(`VisionCompatibleOpenAiTest`, `ClientCompatibleOpenAiTest`).

## Ce qui a été amélioré

- `src/Classement/EnteteDocument.php`, extrait de `Regles.php` (gelé) : type lu dans les lignes de
  titre (jamais une phrase du corps), émetteur d'organisation ou de courriel (destinataire, politesse,
  fragment OCR écartés), date qualifiée (courriel ISO, date d'arrêté, fin de période, date facture).
- Preuve structurée : relevé, facture, reçu, décompte, décision, seulement si le type, l'émetteur et
  la date sont concordants **et** qu'un marqueur structurel du type est présent.
- Une correction humaine reste une règle : `Corrections` et `Correspondances` (matching littéral,
  regex, flou) gardent la priorité sur l'en-tête et sur la preuve.
- `tools/banc/mesurer-corpus.php` rejoue la mesure sur tout corpus externe, avec sa vérité, sans
  écrire dans le dépôt.

## Reproduire

```bash
CLASSEMENT_PREUVE_STRUCTUREE=1 php tools/banc/mesurer-corpus.php \
  --corpus=C:/ged-corpus/fonds \
  --verite=C:/ged-corpus/verite.json \
  --mode=tesseract \
  --sortie=C:/ged-corpus/banc-final-tesseract.json
```

La commande sort `0` seulement si la catégorie ≥ 85 %, le taux de validés seuls sans erreur ≥ 50 %,
zéro erreur grossière et zéro validé sans date ni émetteur.
