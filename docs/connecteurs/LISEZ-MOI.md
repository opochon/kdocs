# Connecteurs d'accès au fonds

Un seul code client (l'agent du poste), trois façons d'atteindre le fonds. Ce dossier décrit les
accès et leurs décisions ; il ne décrit pas le produit. La GED reste côté serveur et **le dossier
fait foi** : chaque document est un fichier lisible sans l'application, la base n'est qu'un index
reconstructible (`docs/ARCHIVAGE-FILESERVER.md`).

## Les trois accès

| Accès | Pour qui | Mécanisme | Code |
|---|---|---|---|
| **Au bureau** | tout le monde | la lettre SMB du serveur de fichiers existant, que la GED indexe déjà | aucun (SMB existant) |
| **Navigateur** | portail, courriel, web | `kdocs://` + politique `AutoLaunchProtocolsFromOrigins` | `agent-poste/` + `politiques/` |
| **Nomade** | poste hors bureau, logiciel ordinaire | dossier Cloud Files (`C:\K`) : placeholders, épinglage hors ligne | module cfapi de `agent-poste/` (le seul chantier) |

Il n'y a **pas trois connecteurs à écrire** : l'agent existe depuis le 06.12 (69 fichiers C#,
.NET 10) et porte déjà `kdocs://`, la file d'envoi persistante, les copies de secours COM, la
surveillance du dossier de travail et la règle « version parallèle, jamais d'écrasement ». Le
nomade ajoute un rôle au même agent, pas un second produit.

## Ce qui n'est pas ici, et pourquoi

- **WebDAV** : service déprécié par Microsoft en novembre 2023 et non démarré par défaut ; 50 Mo
  par défaut (erreur `0x800700DF`), 4 Go au mieux, correction en HKLM. Écarté définitivement.
- **Lecteur à pilote (WinFsp, Dokan, CBFS)** : hors plan. Au bureau la lettre existe déjà (SMB),
  à distance le VPN porte le même partage. Un pilote ne servirait qu'au poste nomade sans VPN dont
  un logiciel n'accepte qu'un chemin `K:\` — cas rare, et le plus risqué du projet.
- **Extension navigateur** : inutile. La politique `AutoLaunchProtocolsFromOrigins` supprime la
  confirmation sans extension, et la baseline de sécurité d'Edge recommande de refuser les hôtes de
  messagerie native enregistrés dans HKCU.
- **`subst K:` sur un sync root** : rapporté non supporté (Nextcloud VFS, SeaDrive), et un lecteur
  entier n'est pas un sync root acceptable. On ne parie pas dessus.
- **Chiffrement par la GED** : un placeholder hydraté est un fichier NTFS ordinaire. Le chiffrement
  du poste est celui du disque (BitLocker), pas celui du produit.

## Règles

1. **Un seul écrivain par document.** Navigateur et nomade ne doivent jamais éditer la même pièce en
   même temps : le verrou informatif et la version de base arbitrent, la règle « version parallèle,
   jamais d'écrasement » s'applique aux deux chemins.
2. **Aucune synchronisation propriétaire du fonds.** Le nomade ne réplique pas le partage : il projette
   l'index (placeholders) et rapatrie à la demande.
3. **Aucune GPL** dans le produit (`docs/SECURITE.md`) ; LGPL admise par `tools/banc/licences.php`.
4. **Chemins courts.** Sync root en `C:\K`, pas sous `C:\Users\…` : environ 30 caractères gagnés sur
   la limite de 260.

## Où c'est décidé

- `decision-acces-poste.md` — la décision du 09.12.2026, les faits vérifiés, les oracles.
- `docs/secteurs/edition-poste.md` — l'agent, le protocole `kdocs://`, le parcours F13.
- `docs/PLAN-CLASSEMENT.md` — ligne HE-059, corrigée le 09.12.2026.
