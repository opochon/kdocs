# Règles RC de K-GED : ce qui doit être vrai, prouvé par des tests qui tournent à chaque porte

Principe : on ne juge plus la sécurité ni la conservation des fichiers par une lecture au hasard.
Chaque règle ci-dessous est un test automatique, exécuté par porte-rapide sur CHAQUE lot.
Un lot qui casse une règle est refusé. Un nouveau défaut trouvé = une nouvelle règle ajoutée ici + son test.

Emplacement des tests : `tests/php/Regles/` (PHPUnit, base gedv2_test) et `tests/e2e/regles-rc.spec.ts`
(navigateur, comptes réels). Chaque test porte l'identifiant de sa règle dans son nom (ex. `testD2_...`).

## D — Ne jamais perdre un fichier
- **D1 Dépôt** : après dépôt, le fichier est sur le disque, avec son `.meta.json` et son empreinte SHA-256 ; l'index pointe dessus.
- **D2 Déplacement** : fichier, `.meta.json` et `.versions` arrivent ensemble ; si une étape échoue, tout revient à la place d'origine et l'erreur est nommée.
- **D3 Homonymes** : déposer, déplacer ou restaurer vers un nom déjà pris ne remplace jamais l'existant.
- **D4 Corbeille** : mettre à la corbeille puis restaurer rend le même contenu (même empreinte) ; deux homonymes en corbeille restent distincts ; la purge est désactivée par défaut et refusée sous conservation légale ou scellé ; une purge marque la ligne (jamais de DELETE).
- **D5 Versions** : remplacer un contenu garde l'ancien en version récupérable ; si le remplacement échoue en cours, le contenu et l'index reviennent à l'état précédent.
- **D6 Dossier supprimé** : supprimer un dossier envoie ses documents en corbeille, aucun fichier n'est effacé.
- **D7 Le dossier fait foi** : vider l'index puis le reconstruire depuis le disque retrouve tous les documents et leurs métadonnées.
- **D8 Sauvegarde** : une sauvegarde complète restaurée sur une installation neuve rend les mêmes documents (empreintes identiques) et les mêmes droits.
- **D9 Réimport** : sur le web, dans le dépôt surveillé et par API, une même empreinte donne un refus nommé ou un rattachement explicite. Un homonyme de contenu différent garde l’original intact (nom distinct ou version).
- **D10 Coupure en cours d’écriture** : entre copie et indexation (dépôt, déplacement, version, corbeille), une exception journalisée laisse l’état initial ou final complet. La reconstruction retrouve les documents et met les temporaires orphelins à l’abri avec une trace.
- **D11 Disque plein et fichiers limites** : un quota atteint pendant un dépôt ou une sauvegarde entraîne un refus journalisé, sans document ni archive partiels. Le dépôt conserve le contenu et le titre, même pour un fichier vide, un nom de 255 caractères ou un nom contenant des caractères interdits.
- **D12 Sauvegarde vérifiée** : seule une archive relue et vérifiée par empreintes est déclarée réussie. Une coupure est journalisée à la reprise et laisse la dernière bonne sauvegarde intacte. La configuration restaurée reste hors du code et du dossier public, en mode 0600.

## R — Personne ne voit ce qu'il n'a pas le droit de voir
- **R1 Étanchéité** : un compte sans droit sur un document ne le voit nulle part : liste, arbre, fiche, aperçu, miniature, téléchargement, recherche (titre ET extrait), « Partagés avec moi », accueil, journaux.
- **R2 Effet immédiat** : retirer un droit, rétrograder ou désactiver un compte prend effet à la requête suivante, sans reconnexion.
- **R3 Héritage** : un dossier dont l'héritage est arrêté n'est plus influencé par les droits ajoutés ensuite au parent ; rétablir l'héritage ne supprime pas une règle modifiée à la main.
- **R4 Refus explicite** : un refus explicite l'emporte sur toute autorisation héritée ou de groupe.
- **R5 Partages** : un partage ne donne accès qu'au document partagé, s'arrête à la révocation et à l'expiration.
- **R6 Chemins** : `..`, chemins absolus, encodages (`%2e%2e`), liens symboliques et noms Windows réservés sont refusés à chaque point d'entrée (aperçu, téléchargement, dépôt, déplacement).
- **R7 Active Directory** : un dossier illisible pour le compte de service s'affiche « accès réservé » sans erreur ; un groupe imbriqué donne bien ses droits ; AD désactivé = droits GED seuls ; l'AD injoignable n'empêche pas un utilisateur connu de travailler (repli argon2id, groupes conservés) ; un en-tête `REMOTE_USER` forgé n'authentifie personne (seul `mod_auth_gssapi` + `GED_SSO_MODULE` fait foi).
- **R8 Traçabilité** : chaque refus d'accès et chaque changement de droit est journalisé ; le journal n'est pas modifiable par l'application.
- **R9 Session** : toute action qui modifie exige le jeton CSRF ; une session expirée ou volée (autre jeton) est refusée.
- **R10 Concurrence** : deux modifications simultanées du même document (métadonnées, déplacement, nouvelle version) entraînent un refus ou une fusion explicite et journalisée. Aucun écrasement silencieux, le `.meta.json` reste conforme à l’index.
- **R11 Double envoi et session** : un même jeton ne permet qu’une exécution du formulaire. Si la session expire en cours de requête, retour à la connexion sans écriture métier. Un jeton CSRF d’une autre session est refusé. Chaque refus est journalisé.
- **R12 API dans le désordre** : version d’un document en corbeille, déplacement vers un dossier supprimé, métadonnées sur un document inexistant ou JSON tronqué donnent un refus 4xx nommé et journalisé. Le fonds et l’index restent inchangés.
- **R13 Tâches de fond** : un verrou interdit deux passages simultanés de la même tâche (indexation, dépôt surveillé, sauvegarde). Après une coupure, le passage suivant journalise l’interruption et reprend sans doublon ni perte.

## Lecture par le juge
Le juge à froid ne cherche plus au hasard : il vérifie que chaque règle a son test, que le test teste vraiment
la règle (pas un faux vert), et qu'il passe sur l'installation neuve. Il peut proposer une règle manquante.
