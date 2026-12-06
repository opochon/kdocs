# v5-classement-mesure

PROPRIETAIRE : src/Classement/, tests/php/Classement/, tests/oracles/classement/.
PARTAGE : ce rapport et journal de lot ; aucun écran modifié.
ACCEPTATION : au moins 50 % des 133 documents classés seuls avec type, émetteur et année vérifiés ; zéro erreur grossière et zéro validation sans date ou émetteur.
VERIFS : PHPUnit Classement, banc sur copie privée, PHPStan niveau 6, revue ECC.
RETOUR : réversion des seuls commits du lot ; aucune application de reclassement.

## R19

- Local : `ClasseurGed`, `Regles`, `Corrections`, `Evaluation`, `Reclassement`, `tools/mesure-classement.php`, `tools/classement/reclasser.php`.
- Git/ailleurs : les lots v5 et les jugements R2 sont présents à la base `4164300f`. Documentation fonctionnelle Paperless consultée localement (`docs/advanced_usage.md`, matching et apprentissage hors boîte de réception), aucune ligne de code copiée.
- Verdict : PARTIE. Réutiliser le classeur, les corrections et le rangement ; compléter la mesure avec une vérité partielle et des inconnus explicites. Ne jamais utiliser le mode d'application de `reclasser.php`.

## Journal en cours — 06.12.2026

- Consignes transverses, boîtes, secteur Classement, qualité et règles d'écrans lus. Boîtes hors racines autorisées en écriture : pas de modification.
- Fonds source : 133 métadonnées lisibles, 4 `valide`, 129 `a_controler`, 131 textes. Les fichiers cachés de même nom sont inaccessibles ; ils ne sont pas des documents supplémentaires.
- L'ancienne copie `C:/ged-local/mesure/fonds` ne contient que 131 documents : elle ne convient pas à cette recette.
- Les données réelles, les extraits et la vérité nominative restent exclusivement hors dépôt, dans `C:/ged-local/run/v5-classement-mesure`.
- Prochaine étape : copie figée, sonde avant correction, puis tests fictifs rouges pour les causes mesurées.

ETAT: en cours
