# Accès depuis le poste — décision du 09.12.2026 (premier point)

> **Remplacé le 10.12.2026** par `clients-et-versions.md`, qui fait foi : trois clients Rust (`clients/`), connecteur compris, montage en dossier `C:\K` ou en lettre par Dokan (LGPL), cache chiffré par le produit. Les sections « Ce qui existe déjà (à ne pas réécrire) », « Le seul chantier : cfapi dans l'agent » et « Ce qui est écarté » ne s'appliquent plus. L'agent C# `agent-poste/` reste le connecteur publié tant que `kdocs-connecteur` n'ouvre pas Office.

Statut : **partiellement remplacée** le même jour par `decision-coffre-local.md`. Restent valables
ici : WebDAV écarté, lettre SMB au bureau, pas d'extension, politique `AutoLaunch`, faits vérifiés et
oracles. Ne valent plus : le module cfapi comme seul chantier, et BitLocker comme réponse au
chiffrement.

## Le principe qui commande tout

Le dossier fait foi (`docs/ARCHIVAGE-FILESERVER.md`) : la GED se pose sur le serveur de fichiers
existant, la base est un index reconstructible, et le modèle « coffre » de M-Files est refusé
(`docs/parite/PARITE-MFILES.md`, éléments `serveur-coffres-mfiles` exclus, décision du 14.10.2026).

Conséquence : il n'y a pas de réplique du fonds à synchroniser, donc pas de moteur de synchronisation
propriétaire à écrire. On donne au poste un accès au fonds par le chemin le plus proche de Windows.

## Le plan retenu

| Situation | Solution | Travail |
|---|---|---|
| Au bureau | lettre SMB existante + agent (`kdocs://`) | politique `AutoLaunch` poussée par le déploiement |
| Nomade, logiciel ordinaire | dossier cfapi `C:\K`, épinglage = hors ligne | **module cfapi dans l'agent : le vrai chantier** |
| Nomade, logiciel qui exige `K:\` | VPN + SMB | aucun (déjà en place) |
| Pilote WinFsp / Dokan | seulement si un client le réclame et refuse le VPN | **sorti du plan** |

## Faits vérifiés (sources)

1. **WebDAV** : le service WebClient est déprécié depuis novembre 2023 et « n'est pas démarré par
   défaut » ([fonctions dépréciées du client Windows](https://learn.microsoft.com/en-us/windows/whats-new/deprecated-features)).
   Limite de 50 000 000 octets par défaut (`0x800700DF`), plafond 4 294 967 295, correction en HKLM.
2. **Cloud Files API** : donne un dossier et un nœud dans l'Explorateur, pas une lettre ; NTFS
   seulement ; deux sync roots ne peuvent pas se chevaucher ; application de bureau ; le Desktop
   Bridge est présenté comme exigence d'implémentation
   ([build a cloud sync engine](https://learn.microsoft.com/en-us/windows/win32/cfapi/build-a-cloud-file-sync-engine),
   [CfRegisterSyncRoot](https://learn.microsoft.com/en-us/windows/win32/api/cfapi/nf-cfapi-cfregistersyncroot)).
   La FAQ Microsoft rappelle que cfapi **n'est pas un moteur de synchronisation complet** : versions,
   conflits, détection des créations et modifications locales (USN / `ReadDirectoryChangesW`) restent
   à notre charge ; pas de délai de rappel réglable ; les fichiers créés localement ne deviennent pas
   des placeholders d'eux-mêmes
   ([Cloud File API FAQ](https://learn.microsoft.com/en-us/answers/questions/2288103/cloud-file-api-faq)).
3. **Messagerie native (navigateur)** : 1 Mo de l'hôte vers Chrome, 64 Mio dans l'autre sens
   ([Chrome](https://developer.chrome.com/docs/extensions/develop/concepts/native-messaging)) ;
   Edge a sa propre clé `HKCU\Software\Microsoft\Edge\NativeMessagingHosts` et peut refuser les
   hôtes de niveau utilisateur (`NativeMessagingUserLevelHosts`) — argument contre l'extension.
4. **`AutoLaunchProtocolsFromOrigins`** : Edge ≥ 85, politique obligatoire, liste
   protocole + motifs d'origine, protocole en minuscules sans deux-points, motifs sans `/path` ni
   `@query` ([documentation de la politique](https://learn.microsoft.com/en-us/deployedge/microsoft-edge-policies/autolaunchprotocolsfromorigins)).
5. **WinFsp** : GPLv3, licence commerciale 3 000 USD (individu) ou 6 000 USD (équipe de 10
   développeurs au plus, chiffre d'affaires ≤ 10 M) par période de 3 ans
   ([licence commerciale](https://winfsp.dev/com)).
6. **Dokany** : DLL, pilote et fournisseur réseau sous LGPL ; l'outil de contrôle est MIT. Le banc du
   dépôt admet la LGPL : `tools/banc/licences.php` ne refuse que `GPL-2` et `GPL-3`
   (`LICENCES_REFUSEES = ['/^A?GPL-[23]/i']`).
7. **ProjFS** : la documentation ne le dit pas en lecture seule ; elle le destine aux sources rapides
   et note qu'il ne suit ni la progression du rappel ni l'état en ligne/hors ligne
   ([ProjFS](https://learn.microsoft.com/en-us/windows/win32/projfs/projected-file-system)). Écarté
   pour ces raisons, pas pour une prétendue lecture seule.

## Ce qui existe déjà (à ne pas réécrire)

`agent-poste/` : 69 fichiers C#, .NET 10, dernier commit le 06.12.2026 (`b104b1fa`). Contient le
protocole `kdocs://` en HKCU, la file d'envoi persistante, les copies de secours par COM, la
surveillance du dossier de travail, la liste blanche de formats et la règle « version parallèle,
jamais d'écrasement ». Seule l'extension navigateur manquerait, et elle n'est pas nécessaire.

## Le seul chantier : cfapi dans l'agent

- Même binaire et même agent : même jeton d'appareil (DPAPI), même journal, même installateur.
- Sync root **`C:\K`** — chemin court, environ 5 caractères de plus qu'une lettre ; ce n'est pas une
  racine de volume, donc cfapi l'accepte.
- Lecture (placeholders, hydratation), puis écriture sur fermeture (`NOTIFY_FILE_CLOSE_COMPLETION`),
  puis épinglage hors ligne, puis conflits et désinstallation propre.
- Emballage à trancher : paquet Desktop Bridge signé (doc Microsoft) ou exécutable + enregistrement
  HKCU avec l'écart documenté.

## Ce qui est écarté, et pourquoi

- **WebDAV** : déprécié, 50 Mo par défaut, 4 Go au mieux, correction administrateur.
- **Pilote WinFsp / Dokan** : ne sert que le poste nomade sans VPN ; coût de licence (WinFsp) ou
  de maintenance d'un pilote (Dokan), et c'est le poste le plus risqué.
- **Extension navigateur** : la politique `AutoLaunch` suffit ; l'enregistrement HKCU est refusé par
  la baseline Edge.
- **`subst` sur un sync root** : rapporté non supporté par Nextcloud VFS et SeaDrive, et un lecteur
  entier n'est pas un sync root acceptable.
- **Chiffrement par le produit** : un placeholder hydraté est un fichier NTFS ordinaire. Le
  chiffrement du poste est celui du disque (BitLocker), pas celui de la GED.

## Oracles

1. **Office sur la lettre existante** : ouvrir, enregistrer, verrou Word, deux postes.
2. **`kdocs://` sans confirmation** : politique poussée, origine de la GED autorisée, autre origine
   refusée.
3. **Gros fichier** : un PDF de 200 Mo depuis `C:\K` (le seuil WebDAV ne doit pas se reproduire).
4. **Conflit** : même pièce ouverte par le navigateur et par `C:\K` ; version parallèle, rien
   d'écrasé.
5. **Antivirus et indexeur Windows** : le parcours du dossier `C:\K` n'hydrate pas tout le fonds.
6. **Chemin de 250 caractères** dans `C:\K` : ouverture, enregistrement, aperçu.

## Points ouverts

- **cfapi sur une racine de volume** : rapporté en échec par des implémenteurs ; sans incidence, le
  choix est `C:\K`. À confirmer par oracle si quelqu'un propose une lettre un jour.
- **Emballage** : MSIX signé, ou exécutable + HKCU. À trancher au premier lot cfapi.
- **BitLocker** : prérequis d'installation pour le mode nomade (dossiers emportés chiffrés).

## Renvois

- `docs/secteurs/edition-poste.md` — agent, `kdocs://`, parcours F13 et F13b.
- `docs/ARCHIVAGE-FILESERVER.md` — « le dossier fait foi ».
- `docs/SECURITE.md` — aucune GPL, transport HTTPS, risques résiduels.
- `docs/parite/PARITE-MFILES.md` — écart M-Files (lettre + cache), assumé.
