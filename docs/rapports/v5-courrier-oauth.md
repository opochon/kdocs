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
Deux oracles supplémentaires ont rougi puis verdi : mot de passe injecté sur compte OAuth et retour OAuth après révocation.
33 tests Courrier / 162 assertions verts. PHPStan vert après verrou de renouvellement/révocation et journal sans secrets.
Le CSRF tourne à chaque POST : l'état OAuth est donc lié au hash de la session stable, et non au CSRF tournant.
Réglages fournisseurs : voir [courrier-oauth.md](../courrier-oauth.md), liste Entra et Google Cloud.
Écran : tableau des comptes, menus de ligne, état du jeton et commandes de connexion/révocation/test ; formulaires compacts.
Ajouts partagés localisés : liens Courrier dans Application et Dépôt surveillé, composant de formulaire compact, permissions.
Tests larges : Ui 272 tests, quatre échecs (performance Journaux 692 ms / budget 250 ms et trois PdfaEcran).
Ingestion : six échecs du moteur PDF (proc_open Python refusé par l'environnement) ; un message LOGIN modifié a été rétabli pour conserver son contrat historique.
Le premier parcours navigateur bloque sur Application avant d'atteindre Courrier (navigation >20 s), à rejouer isolément.
À faire : fin de recette navigateur, captures et revue finale. Commit tenté : index.lock du dépôt principal interdit en écriture par le sandbox.
