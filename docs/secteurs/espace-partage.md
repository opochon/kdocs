# Secteur ESPACE PERSONNEL & PARTAGE — favoris, récemment consultés, liens de partage

Agent : DeepCode (lot `ged-mfiles-espace-1`) · Juge : l'agent désigné par l'orchestrateur (porte rejouée, jamais par l'auteur).

## Mission

Porter les fonctions M-Files aujourd'hui `absent` du registre de parité (`docs/parite/PARITE-MFILES.md`) qui
relèvent de l'**espace personnel** et du **partage** :

- **favoris** (`favorites`) : lister mes favoris, savoir si un document est en favori, l'ajouter, le retirer ;
- **récemment consultés** (`recentlyaccessedbyme`) : lister les documents récemment consultés, enregistrer une
  consultation ;
- **liens de partage de fichier** (`sharedlinks`) : lister les liens, en créer un, télécharger par le lien,
  révoquer un lien.

Sont hors de ce lot (autre agent) : aperçu / vignette / titre / historique / commentaires / check-out.

## Principes tenus

- **Le dossier fait foi.** Un favori et une consultation sont des données d'**index** : ils vivent dans le
  registre portable du fonds (`.ged/favoris.json`, `.ged/recents.json`, via `Ged\Socle\Registre`), jamais une
  copie du document. Le document reste le fichier + son `.meta.json` à côté.
- **Un lien de partage n'expose jamais un document hors des droits de qui le crée** : le service vérifie le
  droit de lecture à la création (`Collaboration::partagerExterne`), le lien n'ouvre QUE le document partagé, et
  un lien expiré ou révoqué se refuse **en se nommant** (403 nommé, jamais un 500 muet).
- **Zéro secret en clair** : seul le condensat SHA-256 du jeton est conservé (base et journal d'audit) ; le jeton
  n'apparaît qu'à la création, dans un flash de session (jamais dans une URL d'écran).
- **Zéro suppression** : un favori retiré porte une date de retrait (la ligne reste traçable) ; un lien révoqué
  porte `revoque_le` ; aucun `DELETE` SQL.

## Chemins (seuls modifiables par ce secteur)

- `src/EspacePartage/` : `EspacePerso.php` (favoris + récents, registre portable, filtrage ACL),
  `Partages.php` (lecture des liens externes, révocation par clé publique, composition de `Collaboration`),
  `PartageCourriel.php` (partage par adresse : interne/externe, courriel par `Mailer`, statut d'envoi,
  renvoi, révocation, registre `.ged/partages-courriels.json`).
- `docs/secteurs/espace-partage.md`, `docs/lots/ged-mfiles-espace-1.md`,
  `docs/rapports/lots/ged-mfiles-espace-1.md` (renvoi vers le rapport, chemin demandé par la mission).
- Preuves : `tests/php/EspacePartage/` (unitaires + vecteurs), `tests/php/EspacePartage/PartageCourrielTest.php`,
  `tests/php/Ui/PartageCourrielEcranTest.php`, `tests/parite/vecteurs/mfiles-espace-*.json`,
  `tests/e2e/espace-perso.spec.ts`, `tests/e2e/preparer-espace-perso.php`.
- Composants du dialogue commun : `templates/partiels/dialogue-partager.twig`,
  `public/assets/js/ui/partage.js`.
- Registre de parité : `tools/parite/corriger-correspondance-mfiles.php`,
  `docs/parite/correspondance.json`, `docs/parite/PARITE-MFILES.md`, `recette/parite-mfiles.json`.

## Modifications minimales signalées (hors chemins du secteur)

- Lot v5-partage-courriel : `src/Ui/Module.php` (routes `POST /partages-courriels`,
  `GET /partages-courriels/adresses`, `POST /partages-courriels/{id}/renvoyer`,
  `POST /partages-courriels/{id}/revoquer`, composition de l'onglet « Par moi »),
  `src/Securite/DroitsRoutes.php` (permissions des quatre routes), `src/Ui/Ecrans.php` (messages du PRG),
  `templates/layout.twig` (montage du dialogue commun), `templates/ecrans/document.twig`,
  `templates/ecrans/recherche.twig`, `public/assets/js/documents/documents.js` (ouverture du dialogue).
  Aucun `DELETE` SQL : la révocation date la ligne, le renvoi externe révoque l'ancien lien et en crée un neuf.

- `src/Ui/Module.php` : routes `GET /favoris`, `POST /documents/{id}/favori`,
  `POST /documents/{id}/favori/retirer`, `POST /favoris/{id}/retirer`, `GET /liens-partages`,
  `POST /liens-partages/{id}/revoquer`, `POST /liens-partages/cle/{jeton}/revoquer`. Aucune route n'est
  déclarable ailleurs : `Kernel` (non modifiable) n'appelle que les modules de secteur déjà enregistrés.
- `src/Securite/DroitsRoutes.php` : déclaration des permissions des routes ci-dessus (une route absente y
  est interdite : le favori est un geste de LECTEUR, la révocation d'un lien garde `documents:partager-externe`).
- `src/Ui/Ecrans.php` : la fiche document expose `est_favori`/`document_reel` et enregistre la consultation
  (récents) ; aucune autre donnée d'écran ne change.
- `src/Ui/Rail.php` : une entrée principale « Mon espace » (`/favoris`) pour la découvrabilité.
- `templates/ecrans/document.twig` : bouton « Favori » (bascule) et lien vers les liens partagés ;
  `templates/ecrans/espace-perso.twig`, `templates/ecrans/liens-partages.twig`,
  `templates/partiels/icones.twig` (icône `favori`).
- `tools/parite/corriger-correspondance-mfiles.php` : une exclusion RATIFIÉE par le juge est désormais
  conservée telle quelle (elle n'est plus dégradée en `absent` par le générateur).

## Demandes au Socle / à Interface

- _(aucune pour l'instant)_ : `Registre` (configuration portable), `Base::pdo`, `DroitsDossiers` et
  `Collaboration` sont consommés sans modifier leurs contrats. Un besoin de contrat partagé sera écrit ici.
- À Jonctions (fait dans ce lot, signalé) : `Transport`/`MessagePhpMailer` acceptent un corps HTML
  facultatif (`?string $html = null`) et `Mailer::envoyerPartage()` compose le courriel de partage.
  Aucun second système d'envoi. Détail dans `docs/secteurs/jonctions.md`.
- À Interface (fait dans ce lot, signalé) : le dialogue commun vit dans `templates/partiels/dialogue-partager.twig`
  et `public/assets/js/ui/partage.js`, monté par `layout.twig`. Les quatre routes du partage par courriel
  sont déclarées dans `src/Securite/DroitsRoutes.php`.

## Journal

- 14.10.2026 — ouverture du lot `ged-mfiles-espace-1` (DeepCode) : favoris, récemment consultés et liens de
  partage, parité M-Files (famille espace perso & partage). Chemins posés ci-dessus.
- 14.10.2026 — livré : services `Ged\EspacePartage\EspacePerso` (favoris/récents, registre portable,
  filtrage ACL) et `Ged\EspacePartage\Partages` (liens externes, révocation par clé/identifiant sous droits),
  écrans `/favoris` et `/liens-partages`, favori sur la fiche, parcours e2e vert. Parité M-Files **66/112,
  58,93 %, 0 non-prouvé** (hors exclusions 69,47 %).
- 05.12.2026 — **lot v5-partage-courriel** (DeepCode, OPO) : partage par adresse électronique. Un
  destinataire qui est un compte reçoit le partage « Avec moi » et un courriel de notification ; une adresse
  externe reçoit un lien public à jeton. Le courriel part par le `Mailer` de Jonctions (transport
  « fichier » en test, SMTP en production), avec sujet « <Nom> vous partage « <titre> » », texte et HTML,
  lien, droit, expiration et message. Le statut (envoyé / échec + cause) et les métadonnées du partage
  vivent dans `.ged/partages-courriels.json` ; un échec ne perd pas le partage et « Renvoyer » repart.
  Le jeton n'est jamais conservé en clair ; un renvoi externe révoque l'ancien lien et en crée un neuf.
  L'onglet « Par moi » montre destinataire, droit, expiration, statut du courriel et les actions
  Renvoyer / Révoquer. Preuves : `tests/php/EspacePartage/PartageCourrielTest.php` (5 tests, 48 assertions)
  et `tests/php/Ui/PartageCourrielEcranTest.php` (3 tests, 34 assertions), tous verts ; écrans
  `/documents`, `/recherche`, `/documents/27`, `/partages-avec-moi` à **0 écart** (R1–R13). Rapport :
  `docs/rapports/v5-partage-courriel.md`. L'écran `Partages` reste **0 écart** ; la comparaison à
  `maquettes-kged/captures/Partages.png` porte sur la structure (en-tête unique, onglets, barre de
  commandes, tableau et menu « … »).
- 05.12.2026 — **lot v5-smtp-partage** (DeepCode, OPO) : l'écran ne bloque plus sur SMTP. Le partage
  écrit une entrée `en_attente` et rend la main ; un job court (`php tools/tache.php courriels`, aussi
  appelé par la passe planifiée) crée le lien à jeton au moment de l'envoi (aucun secret en clair dans
  le registre), envoie et met le statut à jour. Le lien externe exige `APP_URL_PUBLIQUE` (adresse
  publique) : absent, localhost, 127.*, .local ou .localhost, l'écran « Partager » l'annonce AVANT
  l'envoi et le service refuse. Le courriel est sobre (« <auteur> vous partage « <titre> » », lien de
  partage, « Aucun mot de passe ne vous sera demandé »). Preuves : `tests/php/EspacePartage` +
  `tests/php/Jonctions` + `tests/php/Ui` **337 tests / 3038 assertions**, seuls les 3 échecs PDF/A
  connus ; `SmtpPartageTest` couvre le délai 30 s, l'assainissement sans mot de passe et la validation
  d'URL ; `Partages` **0 écart** (R1–R13), captures `var/ui/v5-smtp-partage/`. Rapport :
  `docs/rapports/v5-smtp-partage.md`.

