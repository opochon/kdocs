# Pièces de démonstration v5

Cinq PDF synthétiques : facture QR, courrier signé, contrat, relevé et scan incliné.
Le QR contient un identifiant de démonstration et aucun compte bancaire. La signature est dessinée,
les sociétés sont fictives. Les pièces portent une mention de démonstration sur chaque page.

Reproduction : `python generer.py` (dépendance ReportLab). Les dates et identifiants PDF sont stables.
Le scan applique une rotation de trois degrés. Il sert à vérifier la prévisualisation, pas un moteur OCR.

Les vignettes doivent être produites par le service existant `Ged\Apercu\Miniature` puis servies
par `/documents/{id}/miniature`. Aucun rectangle ou image de maquette ne remplace les fichiers.
