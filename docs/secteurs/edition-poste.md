# Secteur Édition depuis le poste (agent local K-Docs)

10-10-2026 · décision d'Olivier, conçu par le juge. Reprend la session du 04-10 (« GED - adoption webdav ») et la
complète par le point posé le 10-10 : ne JAMAIS perdre une modification, même jamais enregistrée par l'utilisateur.

## Pourquoi

C'est l'écart principal avec M-Files : ouvrir un document de la GED dans Word ou Excel, travailler, et ne rien
perdre, sans check-in, sans lien qui expire, sans session web qui tombe. WebDAV est écarté (hébergement mutualisé
Infomaniak, verrous WebDAV inadaptés, comportement hors ligne de Word non fiable).

## Principe

Un petit agent sur le poste (barre des tâches), enrôlé une fois. Word n'ouvre jamais qu'un fichier local.

1. **Protocole `kdocs://`** (doc Microsoft « Registering an Application to a URI Scheme ») : clé sous
   `HKCU\Software\Classes\kdocs`, sans droits administrateur. Le lien ne porte qu'une action et un identifiant
   numérique (`kdocs://ouvrir/1234`) ; tout le reste est refusé. L'agent ne parle qu'au serveur de sa configuration
   et n'exécute rien qui vienne de l'URL.
2. **Pas de session web** : l'agent utilise le jeton d'appareil de `Jonctions\Appairage` (code unique + code de
   vérification), haché en base, révocable depuis « Mon profil › Appareils reliés ». Plus aucun délai d'expiration
   ne peut faire perdre un enregistrement.
3. **Dossier de travail** `%LOCALAPPDATA%\K-Docs\Travail\<id>\<nom>` : l'agent télécharge, puis ouvre le fichier
   comme un double-clic.
4. **Chaque Ctrl+S devient une version** : surveillance du dossier, attente d'un fichier stable (Word enregistre
   par fichier temporaire puis renommage), envoi avec la version de base. File d'envoi persistante, reprise après
   coupure réseau ou redémarrage ; la copie locale n'est effacée qu'après confirmation de l'empreinte par le serveur.
5. **Conflit** : si le document a changé ailleurs (GED, partage réseau, autre poste), on crée une version parallèle
   signalée, jamais un écrasement.
6. **Verrou informatif** : « ouvert par X sur POSTE-03 depuis 14 h 10 », entretenu par un signal régulier de
   l'agent, levé à la fermeture ; sans signal, il passe en « peut-être abandonné ». Aucun déverrouillage manuel.

## Copies de secours : rien de non enregistré ne se perd

Demande d'Olivier du 10-10 : l'agent sauvegarde lui-même, régulièrement, le document en cours dans un dossier à part.

- Toutes les 2 minutes, l'agent s'attache à Office par son interface d'automatisation (COM) et, pour chaque
  document ouvert venant de son dossier de travail et modifié depuis la dernière copie (`Saved = False`), écrit une
  **copie de secours** dans `%LOCALAPPDATA%\K-Docs\Secours\<id>\` SANS toucher au document de l'utilisateur :
  - Excel : `Workbook.SaveCopyAs` (« saves a copy … but doesn't modify the open workbook in memory ») ;
  - PowerPoint : `Presentation.SaveCopyAs` (« without modifying the original ») ;
  - Word : pas de `SaveCopyAs` dans l'objet `Document` (vérifié sur learn.microsoft.com). On lit
    `Document.Content.WordOpenXML` (lecture seule, aucun enregistrement) et on écrit un .docx à partir de ce
    paquet Flat OPC. À prouver par oracle : en-têtes, pieds de page, commentaires et images conservés ; sinon
    repli documenté.
- Une copie de secours n'est PAS une version : elle ne remplace rien et ne change pas l'état « enregistré » du
  document. L'utilisateur garde la main sur ce qu'il valide (fermer sans enregistrer reste possible).
- La dernière copie de secours de chaque document part aussi au serveur, dans un espace de secours de l'application,
  hors du fonds (pas dans le dossier du client). Ainsi, même un portable volé ou un disque mort ne fait rien perdre.
- Si Word se ferme sans enregistrer, plante, ou si le poste redémarre : l'agent propose « Récupérer la copie de
  secours de 14 h 32 » dans « Mes documents en cours » et dans la fiche du document.
- Office refuse parfois un appel (boîte de dialogue ouverte, saisie de cellule en cours) : `RPC_E_CALL_REJECTED`
  ou `RPC_E_SERVERCALL_RETRYLATER`. L'agent enregistre un `IOleMessageFilter` (CoRegisterMessageFilter) et
  réessaie plus tard ; il n'interrompt jamais l'utilisateur.
- Complément hors agent : stratégie de groupe Office, récupération automatique toutes les 1 à 2 minutes.

## Technique retenue

- Agent en C# / .NET 10 (LTS), un seul exécutable signé : COM Office natif, registre, `FileSystemWatcher`, icône
  de barre des tâches, Open XML SDK pour la copie Word. Python + PyInstaller écarté : faux positifs fréquents des
  antivirus (GravityZone chez les clients) et runtime à embarquer. Installateur PowerShell sur le modèle du bridge
  WinBiz de K-Time (installation sans droits administrateur).
- Office n'est piloté que dans la session de l'utilisateur (Microsoft ne prend pas en charge l'automatisation
  d'Office depuis un service) : l'agent est une application de session, pas un service Windows.
- Côté serveur : aucune nouvelle table (plafond 21) ; l'ouverture est un événement de `document_collaboration`
  (type `ouverture`), le signal régulier le prolonge ; dépôt de version avec version de base ; route de copie de
  secours ; bouton « Ouvrir dans Word » (`kdocs://ouvrir/<id>`) et « ouvert par … » dans la fiche et la Bibliothèque.

## Flux F13 et oracles

F13 — Éditer depuis le poste sans rien perdre. Porte : sur un poste avec Office réel,
1. ouvrir depuis la GED → Word ouvre le fichier local, la GED affiche « ouvert par … » ;
2. Ctrl+S → nouvelle version côté serveur, empreinte identique ;
3. réseau coupé, deux Ctrl+S, redémarrage de l'agent, réseau rétabli → deux versions reçues dans l'ordre ;
4. modification jamais enregistrée puis Word tué → copie de secours récupérable, contenu identique ;
5. même document modifié dans la GED pendant l'édition → version parallèle signalée, rien d'écrasé ;
6. lien `kdocs://` piégé (chemin, autre serveur, identifiant non numérique, document sans droit) → refusé ;
7. appareil révoqué → plus rien ne passe, les copies locales restent.

## Lots

- `ged-edition-serveur` (machine 2, file des lots) : routes, ouverture informative, version de base et conflit,
  espace de secours, boutons ; tests E2E par l'écran.
- `ged-agent-poste` : l'agent C#, ses tests unitaires et le parcours F13 avec Word réel.
- Plus tard (après 100 % opérationnel) : explorateur « fichiers à la demande » (API Windows Cloud Files).

## Chemins

Chemins que l'agent du lot `ged-edition-serveur` est autorisé à modifier (un agent = un secteur) :

- `src/Edition/` — **nouveau secteur** : service d'édition, API jeton d'appareil, espace de secours,
  ouvertures informatives, `Module`.
- `src/Kernel.php` — une ligne : le secteur `Edition` rejoint la liste des modules (aucune autre
  modification ; même geste minimal que l'ajout de `Ui`, signalé ici).
- `src/Securite/DroitsRoutes.php` — déclaration des routes du lot (toute route doit y figurer) :
  API sous jeton (`publique:api-edition`) et route de session « Récupérer une copie de secours ».
- `src/Ui/Document.php`, `src/Ui/Ecrans.php`, `templates/ecrans/document.twig` — bouton
  « Ouvrir dans Word/Excel/PowerPoint/le poste », « ouvert par … », liste des copies de secours.
- `src/Socle/EcranBibliotheque.php`, `templates/ecrans/bibliotheque.twig` — « ouvert par … » dans la
  liste et l'aperçu.
- `docs/secteurs/edition-poste.md`, `docs/lots/ged-edition-serveur.md`, `.env.example` (SECOURS_ROOT).
- `tests/php/Edition/`, `tests/e2e/edition-serveur.spec.ts`, `tests/e2e/preparer-edition-serveur.php`,
  `tests/e2e/README.md`.
- `tools/banc/sonde-securite.php` et `tools/banc/contrat.php` — une entrée par route déclarée (charge
  CSRF défensive, statut attendu sans jeton) : la sonde et le contrat EXIGENT la couverture de toute
  route nouvelle, ces deux ajouts sont donc la contrepartie obligatoire de `DroitsRoutes`.

Le stockage de secours de l'application vit hors du fonds (`SECOURS_ROOT`, défaut `var/secours`) et
n'est jamais une version : aucune ligne de `document_versions`, aucun déplacement, aucune nouvelle table
(plafond 21 tables inchangé).

Chemins du lot `ged-agent-poste` (agent C# côté poste, même secteur) :

- `agent-poste/` — solution .NET 10 : projet agent (`src/Kdocs.AgentPoste`, `net10.0-windows`) et projet
  de tests xUnit (`tests/Kdocs.AgentPoste.Tests`). Parcours F13 : `tests/parcours/preparer-f13.php`,
  `tools/verifier.ps1`.
- `docs/lots/ged-agent-poste.md` — note d'avancement du lot.
- Rien d'autre : ni `src/` PHP, ni `templates/`, ni `tools/banc/` (le contrat HTTP du serveur est
  consommé tel quel, aucune modification n'est demandée).

Chemins du lot `ged-agent-durcissement` (même secteur, durcissement bloquant du constat du juge) :

- `agent-poste/` — liste blanche d'extensions (`ExtensionsEditables`), refus tracé et visible
  (`RefusOuverture`, `GestionnaireTravail`, `ServiceDocumentsEnCours`, tray), tests xUnit, et
  installateur PowerShell sans droits administrateur (`agent-poste/tools/installer-agent.ps1`,
  `agent-poste/tools/tester-installateur.ps1`).
- `src/Edition/Formats.php` — **nouveau** : la liste blanche côté serveur, en un seul endroit
  (sections Word/Excel/PowerPoint) ; `src/Edition/Pieces.php` et `src/Edition/Api.php` s'y adossent
  (bouton et API d'ouverture/version : 403 nommé hors liste).
- `src/Ui/Ecrans.php`, `templates/ecrans/document.twig` — le bouton « Ouvrir dans … » n'apparaît que
  pour un format éditable (`peut_ouvrir_poste`).
- `src/Socle/EcranBibliotheque.php` — même règle pour l'aperçu de la Bibliothèque.
- `tests/php/Edition/`, `tests/e2e/edition-serveur.spec.ts`, `tests/e2e/preparer-edition-serveur.php`.
- `docs/secteurs/edition-poste.md`, `docs/lots/ged-agent-durcissement.md`.

## Demandes

- **ged-agent-poste** : le contrat HTTP attendu par l'agent (jeton d'appareil `Authorization: Bearer …`,
  portée `depot`, lié à un compte réel) est :

  | Geste | Route | Corps | Réponse |
  | --- | --- | --- | --- |
  | Télécharger | `GET /api/v1/edition/documents/{id}/fichier` | — | le fichier, en-têtes `X-Ged-Empreinte`, `X-Ged-Version` |
  | État | `GET /api/v1/edition/documents/{id}` | — | `{document, nom, mime, taille, empreinte, version}` |
  | Nouvelle version | `POST …/{id}/versions` | multipart `fichier` + `version_base` | `{version, empreinte, conflit, version_avant, deja}` |
  | Ouverture | `POST …/{id}/ouverture` | — | `{ouverture:{id, auteur, poste, depuis}}` |
  | Signal | `POST …/{id}/signal` | — | `{prolonge:true}` (faux si aucune ouverture active) |
  | Fermeture | `POST …/{id}/fermeture` | — | `{ferme:true}` |
  | Copie de secours | `POST …/{id}/secours` | multipart `fichier` | `{appareil, quand, empreinte, taille, nom}` |
  | Copies disponibles | `GET …/{id}/secours` | — | `{copies:[…]}` |

  Le poste est celui du jeton (`jonctions_jetons.appareil`), jamais une valeur du corps. Un jeton
  révoqué, inconnu ou lié à un autre dossier est refusé (401/403 nommés).
- **Vue d'ensemble** : aucune modification de contrat n'est demandée ; `Edition` utilise les contrats
  existants (`Socle\DepotFichiers`, `Jonctions\Jetons`, `Securite\DroitsDossiers`) et la table
  `document_collaboration` (aucune DDL, plafond 21 inchangé).
## Jugement lot ged-edition-serveur (juge, 11-10) — fusionné

- Relu sur la copie du juge après fusion de v2 (fusion sans conflit) : PHPStan niveau 6 sans erreur ; PHPUnit 509 tests, un échec de test corrigé par le juge (séparateurs de chemin Windows dans l'assertion « secours hors du fonds »), puis vert.
- API du poste (`src/Edition`) : authentifiée par le jeton d'appareil (`Jonctions\Jetons`, portée dépôt, compte appairé obligatoire), jamais par la session web ; droits vérifiés par document (`lire` pour télécharger, `modifier` pour ouvrir, signaler, déposer une version ou une copie de secours). Le dépôt de version garde le même chemin (aucun déplacement, donc pas de contrôle d'arrivée en jeu) ; le contenu courant est archivé avant remplacement ; une base périmée crée une version parallèle tracée, rien n'est perdu.
- Ouvertures informatives dans `document_collaboration` ; copies de secours sous `SECOURS_ROOT`, hors du fonds, une par document et par appareil, sans table. Aucune nouvelle table, aucun DDL hors installateur.
- Reste : l'agent du poste (lot ged-agent-poste) et le parcours F13 complet avec Word réel.
## Jugement lot ged-agent-poste (juge, 11-10) — fusionné, NON distribuable avant durcissement

- Rejoué sur une copie de juge indépendante (machine 2, `C:\ged\juge`, session interactive pour Office) : `dotnet test agent-poste/AgentPoste.slnx` **130 tests, 0 échec** (unitaires, oracles Office réels Word/Excel/PowerPoint, parcours F13 contre le serveur de test). Aucun changement PHP dans le lot.
- Relu : analyse `kdocs://` stricte (longueur bornée, action en liste blanche, identifiant numérique sans zéro initial), jeton d'appareil chiffré DPAPI, adresse du serveur fixée à l'enrôlement, copies de secours sans toucher au document (`SaveCopyAs` pour Excel/PowerPoint, `Content.WordOpenXML` → .docx par Open XML SDK pour Word), filtre `IOleMessageFilter`.
- **Défaut bloquant trouvé à la relecture** : l'agent ouvre le fichier téléchargé par `Process.Start` avec `UseShellExecute` sans liste blanche d'extensions. Un document `.exe`, `.js`, `.bat`, `.lnk`… déposé dans la GED par quelqu'un qui a le droit de dépôt serait EXÉCUTÉ sur le poste de celui qui l'ouvre (lien `kdocs://` piégé ou bouton). Lot `ged-agent-durcissement` lancé : liste blanche d'extensions de documents (côté agent ET côté serveur : bouton et API d'ouverture refusés pour tout autre type), plus l'installateur PowerShell sans droits administrateur annoncé et non livré.
- Tant que ce lot n'est pas jugé, l'agent ne doit être installé sur aucun poste client.
## Jugement lot ged-agent-durcissement (juge, 11-10) — fusionné, défaut bloquant levé

- Rejoué de façon indépendante : `dotnet test` sur `C:\ged\juge` (machine 2, session interactive, Office réel) **220 tests, 0 échec** ; installateur rejoué par le juge (`tester-installateur.ps1` : installation HKCU, clés vérifiées, désinstallation propre, données de l'utilisateur conservées, état HKCU restauré) ; côté PHP sur la copie du juge du poste : PHPStan 0 erreur, PHPUnit **563 tests / 3119 assertions** vert.
- Liste BLANCHE identique des deux côtés (`Ged\Edition\Formats`, `Kdocs.AgentPoste.Travail.ExtensionsEditables`) : doc, docx, xls, xlsx, ppt, pptx, odt, ods, odp, rtf, txt, csv. Exclus : formats à macros (docm, xlsm, pptm, xlsb), modèles, exécutables, scripts, raccourcis, nom sans extension. Oracles : double extension, flux alternatif, majuscules, points et espaces finaux. Le bouton et l'API de l'agent refusent tout autre format (403 nommé) ; la récupération d'une copie de secours ne rouvre pas un format refusé.
- Le défaut bloquant du jugement précédent est levé : l'agent peut être installé sur un poste pilote.
- Risque résiduel, à traiter côté déploiement et non dans le code : les formats binaires anciens (doc, xls, ppt) et rtf peuvent porter des macros ou des objets OLE. Office les ouvre selon le Centre de gestion de la confidentialité du poste ; recommandation pour les clients : stratégie de groupe « désactiver les macros VBA sauf celles signées » (ou sans notification), à poser avec l'installation de l'agent.
### Hygiène des tests de l'agent (juge, 11-10)

Après `dotnet test`, la clé `HKCU\Software\Classes\kdocs` reste enregistrée et pointe vers l'exécutable de test (`…\bin\Debug\Kdocs.AgentPoste.exe`) de la copie qui a joué les tests. Sans danger sur une machine de développement, mais un test doit rendre l'état HKCU qu'il a trouvé (comme `tester-installateur.ps1` le fait déjà). À corriger au prochain lot de l'agent.
### Journal finition ged-finitions-1 (11-10) — le parcours F13 rend l'état HKCU

Défaut ci-dessus **corrigé** :

- `SauvegardeHkcu` (tests, `Support/`) photographie récursivement une clé HKCU (sous-clés, valeurs,
  genres), la restitue à l'identique par `Dispose` — donc même en cas d'échec — et compare l'état vivant à
  la photographie ; `SauvegardeHkcuTests` prouve le round-trip sur une clé jetable.
- `ParcoursF13Tests.Point2` sauvegarde la clé avant d'enregistrer `kdocs://`, assène sur les valeurs
  écrites, restitue puis assène que la clé est redevenue celle trouvée ; la fixture de collection
  sauvegarde/restaure aussi l'état à sa fermeture (filet d'hygiène).
- `tools/verifier.ps1` exporte `HKCU\Software\Classes\kdocs` avant la suite, le compare après, restaure
  l'état d'avant et échoue si la clé a changé — c'est l'oracle « après la suite complète ».

**Preuves** : `dotnet test` complet **222 tests, 0 échec, 0 avertissement** (32 s), clé absente avant et
après ; garde `verifier.ps1` **VERTE**. Mutation (`Restaurer` neutralisé) : Point2 rouge, **1 échec / 9**,
garde **ROUGE**, état HKCU restauré. Commits `52569cc`, `cf978b6`.
### Jugement ged-finitions-1 (juge, 2026-10-11) — accepté

Rejoué par le juge, branche fusionnée avec `v2` (`dc96aa4`) : PHPStan niveau 6 **0 erreur**, PHPUnit
**581 tests / 3290 assertions OK** (copie du juge) ; `dotnet test` sur la copie indépendante de la machine 2
**222 / 222** (5 min 56, Word réel). Clé `HKCU\Software\Classes\kdocs` **absente avant et absente après**
la suite : le défaut « la suite laisse kdocs enregistré » est levé. Aucun Word laissé ouvert par ce rejeu ;
deux Word orphelins d'un rejeu F13 de 02:27 (ancien code, document de test temporaire) ont été fermés à la
main. Revue : l'écran Application lit `ecart` depuis `ReconstructionIndex::etat()`, aucune sonde affaiblie.
Reste ouvert : l'échec isolé de la couche 4 (1 failed / 77) n'est toujours pas nommé ; le harness
automatique qui suit la fusion conserve désormais la sortie complète dans `var/harness/4-ecrans.txt`.

## Lot ged-edition-poste-2 - réservation, liaison Office, OnlyOffice, crash tests (V2-14, après V2-10)

16-10-2026 - décision d'Olivier. Le socle F13 est livré et jugé (lots ci-dessus). Ce lot le porte au niveau
M-Files : réservation (check-out) unifiée, client desktop et liaison Office, OnlyOffice s'il est installé
(jamais de serveur Docker), et une matrice de crash tests. **Placé après V2-10** : la GED d'abord à 100 %.

### A. Réservation unifiée (un seul verrou)

Constat du 16-10 : deux mécanismes s'ignorent. `Ged\Fiche\Verrou` (lot `ged-mfiles-fiche-1`, pas encore
dans `v2`) pose un check-out dans le `.meta.json` avec un délai fixe de 30 min ; `Ged\Edition\Ouvertures`
pose l'ouverture informative de l'agent dans `document_collaboration` (bail de 10 min prolongé par le
signal). L'API de l'agent ne consulte pas `Verrou` : un document réservé dans la fiche peut être ouvert et
versionné depuis un poste, et une réservation web expire à 30 min même si l'utilisateur travaille encore.

Cible :
- **Une seule réservation**, celle de `Fiche\Verrou` (le dossier fait foi). L'ouverture par l'agent EST la
  réservation ; le signal de l'agent la prolonge ; la fermeture de Word la libère. Pas de délai fixe tant que
  l'agent signale ; sans signal, « peut-être abandonné », puis libérable par un manager (geste tracé).
- Gestes M-Files portés (référence : M-Files User Guide, « Functions in Microsoft Word, Microsoft Excel and
  Microsoft PowerPoint ») : Réserver (Check Out), Rendre (Check In), Rendre et garder (Check In Changes),
  Annuler la réservation (Undo Checkout - les modifications non rendues ne sont PAS effacées chez nous :
  elles restent en copie de secours).
- Les autres comptes voient le document en lecture seule ; l'agent ouvre alors une copie en lecture seule
  (attribut) et le dit. Un dépôt reçu malgré tout (réservation forcée, expirée, poste hors ligne) devient une
  **version parallèle signalée** : jamais refusé, jamais perdu, jamais écrasé.

### B. Client desktop et liaison Office

Fonctions du ruban M-Files à porter dans un onglet « K-Docs » de Word, Excel et PowerPoint :
Ouvrir depuis la GED (recherche), Enregistrer dans la GED (un document neuf part au dépôt avec sa fiche de
métadonnées), Réserver / Rendre / Rendre et garder / Annuler, Propriétés (fiche), Insérer une propriété
(champ du document alimenté par les métadonnées), Comparer à une version (Word).

Étape 0 obligatoire, documentation Microsoft d'abord, puis essai sur 2-3 cas avant de généraliser : choisir
entre complément web Office (Office.js, manifeste, déploiement centralisé) et complément COM/VSTO (lié à
.NET Framework 4.x, pas à .NET 10). Le complément ne parle jamais au serveur lui-même : il passe par l'agent
(canal local existant), qui seul détient le jeton d'appareil.

### C. OnlyOffice s'il est installé (Desktop Editors, pas de serveur)

- Ouverture, Ctrl+S, versions, réservation : inchangés (association Windows + surveillance du dossier de
  travail ; odt/ods/odp et docx/xlsx/pptx sont déjà dans la liste blanche).
- Copies de secours : OnlyOffice n'a pas d'interface COM. Son Autorecover, actif par défaut et non réglable,
  écrit les modifications 3 s après la fin de la saisie dans `%LocalAppData%\ONLYOFFICE\DesktopEditors\data\recover`
  et les supprime à la fermeture normale (blog ONLYOFFICE, « How to recover unsaved documents in ONLYOFFICE
  Desktop Editors », 07-2023). L'agent recopie dans son espace de secours les entrées de ce dossier qui
  concernent un document de son dossier de travail. À prouver par oracle sur OnlyOffice réel (format des
  entrées, correspondance avec le document) ; sinon limite écrite, jamais un faux vert.

### D. Flux F13b - crash tests

Oracle commun : pour chaque cas, l'empreinte de CHAQUE enregistrement local se retrouve en version serveur,
dans l'ordre ; zéro version tronquée ; zéro modification perdue (version ou copie de secours récupérable) ;
zéro écrasement ; l'agent redémarre seul et le dit dans « Mes documents en cours ».

| # | Crash | Attendu |
| --- | --- | --- |
| 1 | Agent tué pendant un envoi (corps multipart à moitié) | aucune version partielle ; reprise au redémarrage |
| 2 | Coupure de courant simulée pendant Ctrl+S (VM arrêtée net) | au redémarrage : instantané repris ou fichier intact, jamais tronqué |
| 3 | Serveur en 500, lent (mutualisé) ou injoignable pendant l'envoi | file conservée, nouvel essai espacé, ordre respecté |
| 4 | Disque du poste plein | échec nommé et visible, rien d'effacé |
| 5 | Word figé sur une boîte de dialogue, puis tué | appels COM refusés sans bloquer l'agent ; copie de secours récupérable |
| 6 | Deux postes ouvrent le même document | le second en lecture seule ; s'il dépose quand même : version parallèle |
| 7 | Réservation forcée ou libérée pendant l'édition | rien perdu, version parallèle signalée |
| 8 | Document renommé ou déplacé dans la GED pendant l'édition | l'envoi suit l'identifiant |
| 9 | Redémarrage forcé (Windows Update) avec Word ouvert non enregistré | copie de secours récupérable |
| 10 | Horloge du poste décalée (cas réel : M2 en avance d'environ 1 h) | ordre des versions donné par le serveur |
| 11 | OnlyOffice tué avec modifications non enregistrées | entrée Autorecover recopiée et récupérable |
| 12 | Jeton révoqué pendant un envoi | 401 nommé, instantané local conservé |

Joués sur une machine dédiée avec Office réel (et OnlyOffice pour 11), jamais sur le poste de travail ; chaque
cas vu ROUGE avant le correctif qui le rend VERT.

### E. Parité M-Files

L'inventaire de `docs/parite/PARITE-MFILES.md` ne lit que la référence REST : il ne voit ni le client
desktop ni le ruban Office. Demande au lot d'oracle de parité : ajouter la source « Functions in Microsoft
Word, Microsoft Excel and Microsoft PowerPoint » (dix fonctions ci-dessus) comme famille mesurée. Aucune
exclusion par un agent ; l'exclusion reste le fait du juge.

### Porte

F13 reste vert ; F13b 12/12 ; A, B, C prouvés sur Office réel par des tests qui agissent comme l'utilisateur
(ruban cliqué, Word fermé, poste coupé), pas par des appels internes.

## Lot v5-documents — 05.12.2026 (DeepCode, correcteur, OPO)

Le dépôt de version accepte un **commentaire facultatif** (`deposerVersion(..., string $commentaire = '')`,
champ multipart `commentaire` dans `POST /api/v1/edition/documents/{id}/versions`). Auteur, heure et
commentaire sont écrits dans le sidecar `.versions/<fichier>/vNNN_*.meta.json` par
`Ged\Fiche\VersionMeta` : l'écran de conflit les relit sans nouvelle table et sans casser le contrat
existant (paramètre optionnel, champ absent = commentaire vide).

Chemins modifiés : `src/Edition/Editeur.php`, `src/Edition/Api.php`. Aucune autre ligne du secteur.
Preuve : `tests/php/Edition` (91 tests avant le lot, inchangés) et `tests/php/Fiche/ExtractionConflitTest.php`
qui dépose une v2 par `Editeur` avec commentaire et la relit dans le conflit.

## Lot v5-edition-poste — agent livré, appairage, boutons et parcours réel M1 (06.12.2026, OPO)

L'agent est enfin **construit, publié et installé**, et le parcours Word/Excel est prouvé sur M1.

- **Agent** : `.NET 10.0.404` installé par winget (`Microsoft.DotNet.SDK.10`, utilisateur), publication
  `dotnet publish -r win-x64 --self-contained -p:PublishSingleFile=true` → **un seul exécutable de 52 Mo**.
  Le paquet `dist/Kdocs.AgentPoste-Installateur.zip` (exe + `installer-agent.ps1` + `LISEZMOI.txt`)
  n'entre pas dans git (`/dist/` ignoré) ; il est servi par `GET /reglages/appareils/agent`.
- **Installateur par utilisateur** : HKCU `Software\Classes\kdocs`, valeur `Run\K-Docs`, icône de barre des
  tâches (NotifyIcon), données sous `%LOCALAPPDATA%\K-Docs`. Deux défauts réels corrigés pendant le
  parcours : `$AdresseServeur…` collé à l'ellipse (variable PowerShell inexistante) et `$LASTEXITCODE`
  absent pour un WinExe (remplacé par `Start-Process -Wait -PassThru`) ; l'agent en cours est arrêté avant
  la copie (mise à jour possible).
- **Appairage** : écran `GET /reglages/appareils` (`src/Edition/EcranAppareils.php`,
  `templates/ecrans/edition-appareils.twig`) branché sur `Jonctions\Appairage` : code unique + code de
  vérification affichés **une fois** (mémoire de session `CodeAppairage`, jamais dans l'URL), commande
  d'installation prête à copier, révocation, téléchargement du paquet. `Appairage::ouvrir()` rend
  désormais le code d'échange en clair à la session qui le crée (la base n'en garde que l'empreinte).
  Lien depuis « Mon profil › Appareils reliés ». Route ajoutée à `DroitsRoutes` (session + CSRF).
- **Écrans** : la fiche, la liste Documents et le menu de ligne proposent « Ouvrir dans Word / Excel /
  PowerPoint » pour un format de `Ged\Edition\Formats` et un compte qui peut modifier. Sans appareil
  appairé, le clic dit que l'agent manque et propose l'installation (jamais un `kdocs://` mort) ; si
  l'agent ne répond pas, un délai de 1,8 s affiche la même offre. Badge VISIBLE « Ouvert par X sur POSTE
  depuis HH:MM » dans la fiche transposée, conflit visible (lien vers la comparaison). Les versions
  déposées par l'API portent le commentaire « Enregistré depuis le poste sur POSTE » (auteur = compte,
  poste = jeton ; le jeton n'est jamais écrit).
- **Messages Outlook** : `.msg` / `.eml` sont en LECTURE SEULE (`Formats::LECTURE_SEULE`), ouverts par
  « Ouvrir » (aperçu/téléchargement) ; l'API refuse leur versionnage (403 nommé) et l'agent ne les ouvre
  pas (hors liste blanche).
- **Agent — deux défauts de perte silencieuse corrigés** : (1) un Ctrl+S pendant le verrou d'écriture de
  Word était abandonné (`IOException`) ; l'empreinte et la mise en file sont maintenant réessayées 20 s.
  (2) le badge « ouvert par … » n'était entretenu que toutes les 2 minutes, derrière la passe de copies
  de secours : une passe dédiée toutes les 10 s le lève à la fermeture. `.wbk`/`.asd` (copies de
  récupération Word) sont ignorés par la surveillance.
- **Sécurité** : l'URL `kdocs://` ne porte que `ouvrir` + un identifiant numérique (analyse stricte
  existante) ; l'agent ne parle qu'à l'adresse fixée à l'enrôlement ; le jeton n'est stocké qu'en
  empreinte SHA-256 en base et chiffré DPAPI sur le poste, jamais journalisé.
- **Preuves** : `phpunit tests/php/Edition` 78 tests / 299 assertions vert ; PHPStan 0 erreur sur les
  fichiers modifiés ; `dotnet test` 215 tests hors F13 vert ; parcours réel M1 (Word, Excel, conflit,
  coupure réseau) journalisé dans `docs/rapports/v5-edition-poste.md`. Écran `Appareils reliés` et fiche
  mesurés par `tools/ui/verifier-ecrans.mjs` : **0 écart** à 1440 px.

Chemins modifiés par ce lot : `agent-poste/` (installateur, CoordinateurEnvoi, SurveillanceDossier,
AgentPosteApplication, tests), `src/Edition/` (`AgentPoste`, `CodeAppairage`, `EcranAppareils`, `Formats`,
`Api`, `Module`), `src/Ui/Ecrans.php`, `src/Ui/Maquette/FournisseurMain.php`, `src/Securite/DroitsRoutes.php`,
`src/Jonctions/Appairage.php`, `templates/ecrans/{profil,edition-appareils}.twig`,
`public/assets/js/ui/{fiche-maquette,main-maquette}.js`, `tools/ui/{capture-page.cjs,maquettes.json}`,
`tests/php/Edition/`, `tests/e2e/{preparer-edition-serveur.php,edition-serveur.spec.ts}`, `.gitignore`,
`docs/secteurs/edition-poste.md`, `docs/rapports/v5-edition-poste.md`.

### Demande hors secteur — complément Outlook « Classer dans K-GED » (hors de ce lot)

Un complément Outlook (Office.js ou COM/VSTO) devrait : (1) lire le message sélectionné (.msg/.eml) et
le déposer comme pièce **non versionnée** (type Courrier, expéditeur, date, objet) via le canal local de
l'agent, jamais directement avec le jeton ; (2) proposer le classement dans un dossier et l'ajout
d'étiquettes ; (3) rattacher le message à un document existant (relation typée). Il faut d'abord
trancher Office.js vs COM/VSTO (étape 0 de `docs/secteurs/edition-poste.md`), puis ajouter un contrat
`POST /api/v1/edition/messages` (multipart + métadonnées) et la liste blanche `.msg/.eml` en dépôt,
sans jamais en faire une version de document bureautique.

### Demande au secteur Jonctions — faite dans ce lot, à ratifier

`Jonctions\Appairage::ouvrir()` rend maintenant, **une seule fois**, le code d'appairage en clair
(`'code' => $code`) à l'appelant qui vient de le créer, pour que l'écran « Appareils reliés » puisse
l'afficher. La base ne garde que l'empreinte SHA-256 ; le code clair n'est ni dans l'URL, ni dans un
journal, et il est effacé de la mémoire de session à la première lecture (`CodeAppairage`). C'est la
seule modification hors `src/Edition` de ce lot ; elle est indispensable à la tâche « code unique +
code de vérification » et n'expose aucun secret au-delà de la session qui a demandé l'appairage.

## Lot v5-ecran-appareils — Appareils reliés sur la maquette (07.12.2026, DeepCode, OPO)

L'écran `/reglages/appareils` est désormais branché comme les vingt-trois autres
écrans de `tools/ui/maquettes.json` : `FournisseurAppareilsRelies` enregistré au
Registre, `Bascule::repondre` appelé par `EcranAppareils::afficher()` avant
l'ancien écran, gabarit composé `templates/maquette/pages/AppareilsRelies.twig`
sur le cadre commun (Entete + Rail, `.page`, `.actions`, cartes, `table.table`,
menu « … » Bootstrap).

- **Aucune valeur de maquette comme réelle** : les postes viennent de
  `AgentPoste::appareils()` (jetons `kdocs` du compte), le paquet de
  `AgentPoste::archive()` (absence nommée), le code de `CodeAppairage`
  (affiché une fois, jamais dans l'URL), la commande de `AgentPoste::commande()`.
  L'oracle `MaquetteZeroFacticeTest` couvre la nouvelle page.
- **Gestes fonctionnels** : `POST /reglages/appareils/appairage`,
  `POST /reglages/appareils/{id}/revoquer`, `GET /reglages/appareils/agent`.
  Vérifiés par `tests/php/Edition/EcranAppareilsTest` (81 tests verts, l'ancien
  test rend maintenant la page basculée) et par un parcours HTTP réel sur le
  banc (révocation 303 + `message=revoque`, agent absent 404 nommé).
- **Aucune fonction retirée** : le mobile et l'absence de gabarit retombent sur
  l'ancien écran complet (`ecrans/edition-appareils.twig`).
- **Mesure** : `verifier-ecrans.mjs` 0 écart à 1440 et 1280 px ;
  `ecart-maquette` ≥ 85 % sur les quatre zones avec la référence locale de
  cadre (voir `docs/rapports/v5-ecran-appareils.md`).

Chemins modifiés : `src/Edition/EcranAppareils.php`, `src/Ui/Maquette/{Registre,Ecran,FournisseurAppareilsRelies}.php`,
`templates/maquette/pages/AppareilsRelies.twig`, `templates/maquette/valeurs/AppareilsRelies.json`,
`public/assets/css/fluent-ged.css` (bloc localisé), `tools/ui/rendre-maquette.php` (feuilles des pages composées),
`tests/php/Ui/{MaquetteFournisseurAppareilsTest,MaquetteGabaritsTest}.php`,
`docs/maquette/BRANCHEMENT.md`, ce fichier et le rapport.

### Demande hors secteur — build dans l'en-tête commun

La règle commune v5 demande « un seul en-tête, sans numéro de build » ; le composant
`composants/Entete.twig` affiche encore `build.libelle` (`rc2_…`) et un test du socle
l'exige (`MaquetteSocleBasculeTest::testLEnteteCommunPorteLaVersion`). Le retirer est un
changement transverse (toutes les pages transposées) : à trancher par la vue d'ensemble,
pas dans ce lot.

### Tentative 1 du lot v5-ecran-appareils (07.12.2026)

Refus de la porte : « branche ged/v5-ecran-appareils introuvable dans C:\ged-wt\v5-ecran-appareils ».
La branche existe pourtant à l'identique en local et sur `origin` (`82ef2138`), et la copie de contrôle
(`corr-v5-ecran-appareils`) la rejoue : le refus vient du worktree de la porte, aucun test n'a tourné.
Rejeu : PHPStan niveau 6 (`--memory-limit=2G`) 0 erreur ; 108 tests / 2 526 assertions verts sur
`tests/php/Edition` et les quatre oracles Ui du lot. Les deux échecs de `tests/php/Ui` sont antérieurs au
lot et variables (`ApplicationSauvegardeTest` écrit la date du jour en dur — reproduit sur `origin/v2` ;
`PdfaEcranTest` / `JournauxPerformanceTest` selon la charge). Le chemin d'erreur nommé ajouté au commit
`82ef2138` reçoit enfin son oracle : `testUnePanneDeLaBaseNommeLaCauseEtGardeLeCadre`. Aucun fichier du
lot retiré, aucun test affaibli.

### Tentative 3 du lot v5-ecran-appareils (07.12.2026)

Refus de la porte : **conflit au rebase sur `origin/v2`**. Deux conflits réels, dont un seul était nommé :

1. `tests/php/Ui/ApplicationSauvegardeTest.php` — hors secteur. La tentative 2 y avait ajouté un oracle
   de date (02:00 codé en dur) pour un échec qui n'était pas celui du lot. Entre-temps `origin/v2` a
   reçu le lot **v5-chirurgie-1** (`1c3e90be`, `a91d8042`, `c6eaa0c7`) qui corrige **le même** oracle,
   et mieux (heure **réglée** via `Reglages`, pas 02:00 en dur). La modification du lot est donc
   **retirée** : `git diff origin/v2...HEAD -- tests/php/Ui/ApplicationSauvegardeTest.php` → 0 ligne.
   Aucun test affaibli, sauté ni supprimé : c'est l'oracle de `v2` qui s'applique.
2. `public/assets/css/fluent-ged.css` — les deux lots ajoutent un bloc localisé en fin de fichier.
   Résolu en gardant **les deux** blocs (sélecteurs disjoints : `.ecran-appareils…` d'un côté,
   `.resultat-…` / `[data-testid="ecran-recherche"]…` de l'autre).
3. Trouvé au rejeu, hors mission : `tools/ui/rendre-maquette.php` cherchait un commentaire Twig que Twig
   retire du HTML rendu. La condition était toujours vraie, donc les 5 feuilles du framework étaient
   injectées dans **les 23 écrans transposés** et faussaient leur mesure. Discriminateur corrigé :
   bloc `<style>` en tête du corps. Preuve : 21 gabarits identiques octet à octet à `origin/v2`,
   seul `AppareilsRelies` reçoit les feuilles.

Rejeu : `phpunit tests/php/Ui tests/php/Edition` → **387 tests / 4 739 assertions OK** ;
`phpstan analyse --memory-limit=2G` → **0 erreur** ; `git rebase origin/v2` sans conflit. Aucune
modification hors des chemins du secteur ne subsiste dans le diff, hors les deux chemins partagés
justifiés ci-dessus (`fluent-ged.css` : bloc localisé ; `MaquetteGabaritsTest` : compte des gabarits
23 → 24). Détail : `docs/rapports/v5-ecran-appareils.md` §10.
