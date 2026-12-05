# Lot v5-partage-courriel — partager un document par courriel

Date : 05.12.2026 · Agent : DeepCode (correcteur) · Trigramme : OPO
Périmètre : `src/EspacePartage/`, dialogue commun de partage, onglet « Par moi » de l'écran Partages.
Juge : agent désigné par l'orchestrateur (porte rejouée, jamais par l'auteur).

## Ce qui est livré

- **Dialogue « Partager » commun** (Fiche, liste Documents, Recherche) : destinataires par adresse
  électronique (plusieurs, séparées par une virgule), autocomplétion sur les comptes actifs, les adresses
  vérifiées des profils et les adresses déjà employées, droit (Lecture / Commentaire / Modification),
  expiration (défaut à 7 jours), message facultatif.
- **Interne** : un destinataire dont l'adresse correspond à un compte reçoit le partage « Avec moi » et un
  courriel de notification. La règle existante de `Collaboration` est conservée : le destinataire doit déjà
  pouvoir lire le dossier ; sinon le refus est nommé, destinataire par destinataire.
- **Externe** : un lien public à jeton est créé, puis envoyé dans le courriel. Le jeton n'est jamais conservé
  en clair (seule son empreinte SHA-256 est en base) et n'apparaît que dans le courriel reçu.
- **Courriel** : réutilise `Ged\Jonctions\Mailer` et son transport (« fichier » en test, SMTP en production),
  aucun second système d'envoi. Objet « <Nom> vous partage « <titre> » », texte **et** HTML, lien, droit,
  expiration, message de l'auteur. L'expéditeur technique reste `GED_MAIL_EXPEDITEUR` ; la route refuse un
  expéditeur vide.
- **Journal** : création du partage (`partage_interne_cree` / `partage_externe_cree` et
  `partage_courriel_cree`), envoi (`partage_courriel_envoye`), échec (`partage_courriel_echec` avec cause),
  ouverture du lien (`partage_externe_acces`), renvoi et révocation. Les entrées sont dans
  `var/securite/audit.ndjson`.
- **Statut et reprise** : un échec d'envoi ne perd pas le partage. La ligne garde `courriel_statut = echec`
  et sa cause, l'écran affiche « Courriel non parti » et le bouton « Renvoyer » repart. Un renvoi externe
  révoque l'ancien lien (date) et crée un lien neuf ; un renvoi interne rejoue la notification.
- **Onglet « Par moi »** : destinataire, droit, date, expiration, statut du courriel (envoyé / non parti avec
  cause) et actions Renvoyer / Révoquer dans le menu « … ». La révocation date `revoque_le` ; aucun `DELETE`.

## Écrans et composition (R1–R13)

| Écran | Route mesurée | Écarts après |
|---|---|---:|
| Documents (liste) | `/documents` | **0** |
| Recherche | `/recherche` | **0** |
| Fiche | `/documents/27` | **0** |
| Partages (Avec moi) | `/partages-avec-moi` | **0** |
| Partages (Par moi) | `/partages-avec-moi?onglet=par-moi` | **0** |

Mesure : `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans ... --captures var/ui`
(compte `testeur@gedv2.test` pour la mesure standard, `mesure-ecrans@gedv2.test` pour l'onglet « Par moi »
qui porte un partage réel de test). R1–R13 : 0 écart sur chacun.

Composition :
- le dialogue est un **modal Bootstrap** monté par `layout.twig`, un seul composant pour les trois écrans ;
- le bouton « Partager » de la Fiche ouvre ce dialogue (l'ancien panneau de la fiche reste dans le DOM pour
  compatibilité des `data-testid`, mais n'est plus le chemin principal) ;
- dans Documents, le menu de ligne et la barre de sélection passent par `window.ouvrirDialoguePartager` ;
- dans Recherche, l'action de chaque résultat est un bouton `dropdown-item` qui ouvre le même dialogue ;
- l'onglet « Par moi » est un vrai tableau `table.table` : une colonne Destinataire, une colonne Droit, une
  colonne Expire, une colonne Courriel, un seul menu « … » par ligne. Aucune saisie ni pile de boutons.

Captures comparées à la référence `~/maquettes-kged/captures/` :
- `var/ui/documents_27.png` vs `Fiche.png` : en-tête unique, fil d'Ariane, barre de commandes, volet à
  onglets — structure conforme ; seule la donnée de démonstration diffère.
- `var/ui/documents.png` vs `Main.png` : trois volets, barre de commandes, tableau et volet de détails.
- `var/ui/recherche.png` vs `Recherche.png` : barre de recherche large, puces, résultats, volet d'aperçu.
- `var/ui/partages_avec_moi.png` vs `Partages.png` : en-tête, onglets, barre de commandes, tableau et
  menus « … ».
- `var/ui/dialogue-partager.png` (capture du dialogue ouvert) : un seul primaire « Partager », champ +
  autocomplétion, droit et expiration sur la même rangée, message, pied `.actions`.
- `var/ui/partages_avec_moi_onglet_par_moi.png` : destinataire, droit, expiration et badge de courriel.

Aucune nouvelle couleur, aucun style en ligne, aucun testid/route/name retiré.

## Fichiers touchés

- `src/EspacePartage/PartageCourriel.php` (nouveau service) ;
- `src/Jonctions/{Transport,TransportFichier,TransportSmtp,MessagePhpMailer,Mailer}.php` (corps HTML
  facultatif et `envoyerPartage`, rétrocompatible) ;
- `src/Ui/Module.php` (routes et composition de l'onglet « Par moi »), `src/Ui/Ecrans.php` (messages PRG) ;
- `src/Securite/DroitsRoutes.php` (permissions des quatre routes) ;
- `templates/partiels/dialogue-partager.twig`, `public/assets/js/ui/partage.js`,
  `templates/layout.twig`, `templates/ecrans/{document,recherche,partages-avec-moi}.twig`,
  `public/assets/js/documents/documents.js` ;
- preuves : `tests/php/EspacePartage/PartageCourrielTest.php`,
  `tests/php/Ui/PartageCourrielEcranTest.php` ;
- documentation : `docs/secteurs/espace-partage.md`, `docs/secteurs/jonctions.md`, ce rapport.

## Demandes hors secteur (signalées, faites avec accord de la mission)

- **Jonctions** : le paramètre HTML facultatif de `Transport` est une extension rétrocompatible ; aucun test
  Jonctions n'a été modifié. Une demande écrite figure dans `docs/secteurs/jonctions.md`.
- **Interface / Sécurité** : le dialogue commun est monté par `layout.twig` et les quatre routes sont
  déclarées dans `DroitsRoutes`. Une modification transverse réelle serait à porter par l'agent de vue
  d'ensemble ; ici le bloc est localisé et additif.

## Tests lancés

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/EspacePartage` | **18 tests, 109 assertions — OK** |
| `php vendor/bin/phpunit tests/php/Ui` | **170 tests, 907 assertions — OK** (5 sautés connus) |
| `php vendor/bin/phpunit tests/php/Jonctions` | **51 tests, 425 assertions — OK** |
| `php vendor/bin/phpunit tests/php/Socle/CorbeilleTest.php` | **5 tests, 27 assertions — OK** |
| `php vendor/bin/phpstan analyse src/EspacePartage ...` | **0 erreur** sur les fichiers du lot |
| `php tools/ui/verifier-ecrans.mjs --ecrans /documents,/recherche,/documents/27,/partages-avec-moi` | **0 écart** |
| `php tools/ui/verifier-ecrans.mjs --ecrans '/partages-avec-moi?onglet=par-moi'` | **0 écart** |
| Parcours Playwright manuel : dialogue → envoi externe → `.eml` écrit → Par moi → Renvoyer → Révoquer | **vert** (2 `.eml` écrits, statut passé de « envoyé » à « non parti » puis « envoyé », ligne retirée après révocation) |
| `php vendor/bin/phpunit` (suite complète) | **1749 tests, 21814 assertions, 16 rouges** : 10 erreurs et 6 échecs **hors lot** — moteur PDF/PyMuPDF absent (`EditeurPdf`, `EditionPieces`, `Installateur`, `SchemaMigrations`, `EcransTest`, `DeplacementDroits`), un vecteur de parité de modèle, et deux oracles de PDO étranger. Aucun rouge dans EspacePartage, Ui, Jonctions ni Corbeille. |
| `php vendor/bin/phpstan analyse --memory-limit=1G` (src entier) | 1 erreur **préexistante** dans `src/Apercu/Outils.php:122` (`Left side of && is always true`), hors lot ; fichiers du lot à 0. |

Preuves de courriel (transport « fichier », aucune remise réelle) :
- partage externe : `.eml` avec `To: externe@exemple.test`, objet contenant « vous partage » et le titre,
  corps texte et HTML contenant `/partages/<jeton>`, expiration `01.01.2099`, message de l'auteur ;
- partage interne : `.eml` vers l'adresse du compte, lien `/documents/<id>`, et ligne visible dans
  `partagesAvecMoi` du destinataire ;
- échec simulé : transport qui lève « SMTP simulé indisponible » ; le partage reste, `courriel_statut`
  vaut `echec`, la cause est affichée, puis Renvoyer repasse à `envoye`.

## Porte qualité (ECC)

- **php-reviewer** : lecture du diff ; aucune requête SQL composée par concaténation de valeurs, aucune
  suppression, erreurs nommées (étape + cause), `declare(strict_types=1)`, types PHPDoc.
- **security-reviewer** : jeton externe jamais en clair (empreinte seule), aucune adresse journalisée en
  clair hors destinataire métier, `GED_MAIL_EXPEDITEUR` exigé pour le partage, permission
  `documents:partager-externe` vérifiée côté serveur, ACL de lecture vérifiée à la création quand le compte
  est connu, `revoque_le` daté, aucun `DELETE`.
- **silent-failure-hunter** : toute panne de courriel, d'autocomplétion ou de registre est tracée
  (`error_log` + journal d'audit) ; un partage partiel est nommé à l'écran, jamais un 500 muet.

## Reste / limites connues

- Un destinataire interne doit déjà lire le dossier (règle historique de `Collaboration`) ; sinon le partage
  est refusé avec cause. Aucun contournement d'ACL n'a été ajouté.
- Le renvoi externe crée un nouveau lien et révoque l'ancien : c'est le prix du « jeton jamais en clair ».
- L'autocomplétion charge jusqu'à 200 adresses ; au-delà, la saisie libre reste possible.
- La valeur de repli historique de `Mailer` pour `GED_MAIL_EXPEDITEUR` n'a pas été supprimée pour ne pas
  casser les autres envois ; le chemin de partage, lui, refuse explicitement un expéditeur vide.

## Commits

- `3d61a68` `espace-partage: partage d'un document par courriel (service, lien et statut d'envoi) (OPO)`
- `9459a37` `ui: dialogue Partager et onglet Par moi au modele SharePoint (R1..R13 a 0) (OPO)`
- Documentation : commit de ce rapport et des fiches secteur.

ETAT: fini
