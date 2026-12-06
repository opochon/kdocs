# v5-courrier-oauth

PROPRIETAIRE : src/Ingestion/, tests/php/Ingestion/, templates/ecrans/courrier*.twig.
PARTAGE : permissions des routes courrier, tools/ui/maquettes.json (ajouts localisés).
ACCEPTATION : OAuth Microsoft 365/Gmail, renouvellement chiffré, XOAUTH2 simulé, aucune mutation sans règle.
VERIFS : PHPUnit Courrier/Imap, PHPUnit Ui, PHPStan, vérificateur d'écrans et comparaison visuelle.
RETOUR : revert des commits du lot, conservation des fichiers de comptes.

## État de travail — 06.12.2026

R19 : PARTIE. Réutilisation de SourcesDistantes\OAuth (PKCE), JetonOAuth, Transport et du Coffre courrier.
Les types de comptes existent déjà mais BoiteImap appelle toujours LOGIN.
Flux retenu : redirection avec code d'autorisation et PKCE, permis par le contrat ; aucun polling bloquant.
Lecture des boîtes transverses effectuée ; aucune écriture hors dépôt autorisé.
Maquette lue : DepotSurveille, adresse e-mail comme source d'ingestion ; aucune maquette Courrier dédiée.

Oracle rouge : OAuthCourrier absent (4 erreurs) ; IMAP simule refuse LOGIN (2 échecs) ; permission du retour OAuth absente (1 échec).
Après implémentation : PHPUnit Courrier 29 tests / 155 assertions verts ; PHPStan niveau 6 : aucune erreur.
Les tests vérifient aussi le challenge d'erreur SASL, son acquittement et la non-divulgation des jetons.
À faire : écran, parcours, contrôle visuel, revue et réglages fournisseurs.
