# Connecteurs d'accès au fonds

Un seul cœur client (le coffre), un seul agent. Ce dossier décrit les accès et leurs décisions ; il
ne décrit pas le produit. La GED reste côté serveur et **le dossier fait foi** : chaque document est
un fichier lisible sans l'application, la base n'est qu'un index reconstructible
(`docs/ARCHIVAGE-FILESERVER.md`).

## Les accès

| Accès | Pour qui | Mécanisme | État |
|---|---|---|---|
| **Au bureau** | tout le monde | la lettre SMB du serveur de fichiers existant, que la GED indexe déjà | existe |
| **Navigateur** (primaire) | portail, courriel, web | `kdocs://` + politique `AutoLaunch`, puis coffre local chiffré | agent existant, coffre à faire |
| **Nomade** (secondaire) | poste hors bureau | même coffre monté en lettre ou en dossier, cache chiffré, reprise | à préparer |
| **Nomade, logiciel qui exige `K:\`** | cas rare | VPN + SMB | existe |

## Le cœur

**Un coffre, deux profils.** Le coffre est un système de fichiers Dokan (LGPL) qui déchiffre à la
lecture et chiffre à l'écriture ; il se monte en lettre (`M:\`) ou en dossier NTFS (`C:\K`).

- **Profil travail** (primaire) : seuls les documents en cours, purge après synchronisation.
- **Profil fonds** (secondaire) : l'arbre accessible, cache chiffré, reprise. Même code, montage
  plus large — pas de job en doublon.

Décisions : `decision-coffre-local.md` (chiffrement et montage) et `decision-acces-poste.md`
(accès, navigateur, politique).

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
2. **Rien en clair sur le disque**, hors ce qu'Office écrit hors du coffre — trou connu, à fermer par
   politique et à prouver par oracle.
3. **La purge attend la fermeture d'Office** et la confirmation de l'empreinte par le serveur.
4. **Aucune GPL** dans le produit (`docs/SECURITE.md`) ; LGPL admise par `tools/banc/licences.php`.
5. **Chemins courts** : `C:\K`, pas sous `C:\Users\…` (environ 30 caractères gagnés).

## Où c'est décidé

- `decision-coffre-local.md` — chiffrement, Dokan, vie du document de travail, effacement à distance.
- `decision-acces-poste.md` — accès, navigateur, `AutoLaunch`, ce qui a été écarté le 09.12 au matin.
- `politiques/` — valeur exacte de `AutoLaunchProtocolsFromOrigins` pour Edge et Chrome.
- `docs/secteurs/edition-poste.md` — l'agent, le protocole, les parcours F13 et F13b.
- `docs/PLAN-CLASSEMENT.md` — ligne HE-059.
