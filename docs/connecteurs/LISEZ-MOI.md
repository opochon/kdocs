# Connecteurs d'accès au fonds

Un seul agent client, deux modes. Ce dossier décrit les accès et leurs décisions ; il ne décrit pas
le produit. La GED reste côté serveur et **le dossier fait foi** : chaque document est un fichier
lisible sans l'application, la base n'est qu'un index reconstructible
(`docs/ARCHIVAGE-FILESERVER.md`).

## Les accès

| Accès | Client | Mécanisme | État |
|---|---|---|---|
| **Au bureau** | aucun (SMB) | la lettre du serveur de fichiers existant, que la GED indexe déjà | existe |
| **Navigateur** (primaire) | **Connecteur** | `kdocs://` + politique `AutoLaunch`, document de travail en clair, versions et purge | agent existant, purge à faire |
| **Nomade** (secondaire) | **Montage** | Dokan en lettre ou en dossier, cache chiffré, épinglage | à préparer |
| **Nomade, logiciel qui exige `K:\`** | aucun (VPN + SMB) | cas rare | existe |

**Trois logiciels, deux socles** : le connecteur ne partage rien avec le montage ; les deux montages
(dossier, lettre) partagent le même code. Détail et téléchargement : `clients-et-versions.md`.
Le code Rust vit dans `clients/`.

## Le cœur

**Un agent, deux modes.** Le primaire ne dépend d'aucun pilote : le document ouvert est téléchargé en
clair dans `Travail`, chaque enregistrement crée une version, un auto-enregistrement passe toutes les
5 minutes, et le document est purgé après synchronisation. Le secondaire (montage) est le seul à
utiliser un système de fichiers Dokan, avec cache chiffré — même agent, pas un second produit.

Décisions : `decision-coffre-local.md` (document de travail, auto-version, montage chiffré) et
`decision-acces-poste.md` (accès, navigateur, politique).

## Ce qui n'est pas ici, et pourquoi

- **WebDAV** : service déprécié par Microsoft en novembre 2023, non démarré par défaut ; 50 Mo par
  défaut (`0x800700DF`), 4 Go au mieux, correction en HKLM. Écarté définitivement.
- **WinFsp** : GPLv3 ou licence commerciale (3 000 / 6 000 USD par 3 ans). Écarté au profit de
  Dokany, LGPL.
- **cfapi** : un placeholder hydraté est un fichier NTFS en clair ; incompatible avec un chiffrement
  qui nous appartient. Écarté, pas reporté.
- **Extension navigateur** : inutile. La politique `AutoLaunchProtocolsFromOrigins` supprime la
  confirmation sans extension, et la baseline de sécurité d'Edge recommande de refuser les hôtes de
  messagerie native enregistrés en HKCU.
- **BitLocker** : ce n'est pas notre chiffrement ; il reste un confort de poste, jamais la garantie.

## Règles

1. **Un seul écrivain par document.** Navigateur et montage ne doivent jamais éditer la même pièce en
   même temps : le verrou informatif et la version de base arbitrent, la règle « version parallèle,
   jamais d'écrasement » s'applique aux deux chemins.
2. **Le document ouvert est en clair par choix** ; il est purgé après synchronisation. Ce qui reste
   chiffré, c'est le cache du montage secondaire.
3. **La purge attend la fermeture d'Office** et la confirmation du **contenu** par le serveur (pas
   la simple ressemblance des octets : un réenregistrement réécrit les métadonnées du paquet). La
   fermeture se constate par **plusieurs lectures exclusives réussies et espacées** (trois à deux
   secondes), jamais sur une seule : Word relâche et reprend son verrou pendant un enregistrement.
   Un fichier qu'aucune application n'a tenu n'est jamais purgé (correctif du 10.12.2026) : la
   session attend le démarrage de l'application trois minutes par défaut, puis conserve le document
   de travail et l'écrit au journal.
4. **Aucune GPL** dans le produit (`docs/SECURITE.md`) ; LGPL admise par `tools/banc/licences.php`.
5. **Chemins courts** pour le montage secondaire : `C:\K`, pas sous `C:\Users\…` (environ 30
   caractères gagnés) ; le document de travail, lui, vit dans `%LOCALAPPDATA%\K-Docs\Travail`.

## Où c'est décidé

- `decision-coffre-local.md` — chiffrement, Dokan, vie du document de travail, effacement à distance.
- `clients-et-versions.md` — les deux clients, leur téléchargement, versions et cache chiffré.
- `decision-acces-poste.md` — accès, navigateur, `AutoLaunch`, ce qui a été écarté le 09.12 au matin.
- `politiques/` — valeur exacte de `AutoLaunchProtocolsFromOrigins` pour Edge et Chrome.
- `docs/secteurs/edition-poste.md` — l'agent, le protocole, les parcours F13 et F13b.
- `docs/PLAN-CLASSEMENT.md` — ligne HE-059.
