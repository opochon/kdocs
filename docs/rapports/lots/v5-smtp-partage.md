# Lot v5-smtp-partage

Rapport complet : `docs/rapports/v5-smtp-partage.md`.

Résumé : délai SMTP `GED_SMTP_DELAI` (défaut 30 s) posé sur PHPMailer et erreur journalisée sans
mot de passe ; file d'envoi `en_attente` drainée par `tools/tache.php courriels` (l'écran ne bloque
plus) ; lien externe construit uniquement depuis `APP_URL_PUBLIQUE`, refusé s'il est absent ou
localhost/.local/.localhost et annoncé dans le dialogue « Partager » avant l'envoi ; courriel sobre.
Tests : 337 tests / 3038 assertions sur Jonctions + EspacePartage + Ui, seuls les 3 échecs PDF/A
connus ; PHPStan 0 ; `/partages-avec-moi` à 0 écart.

ETAT: fini
