# Lot v5-apercu-office — Word / Excel / PowerPoint dans le navigateur

Rapport détaillé : [`../v5-apercu-office.md`](../v5-apercu-office.md).

Résumé : détection configurable de LibreOffice (`LIBREOFFICE_CHEMIN`), conversion sans interface bornée
et sérialisée, cache d'aperçu clé par l'empreinte du contenu (nouvelle version = nouvelle clé), file de
conversion à l'arrivée et à chaque version, rattrapage « Lancer » dans Application, conversion réelle
prouvée sur `docx`, `xlsx` (3 feuilles) et `pptx` (3 diapositives). Absence de LibreOffice = message
nommé, jamais une erreur.

ETAT: fini
