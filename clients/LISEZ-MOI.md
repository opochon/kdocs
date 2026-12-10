# Clients K-Docs

Trois logiciels Windows, un seul socle, écrits en Rust. Ils ne remplacent pas le serveur : ils
ouvrent le fonds depuis le poste.

| Binaire | Ce qu'il fait | État |
|---|---|---|
| `kdocs-connecteur` | `kdocs://`, ouverture dans Office, version à chaque enregistrement, file d'envoi, purge après synchronisation | **opérationnel** (sauf auto-version 5 min, voir plus bas) |
| `kdocs-montage` | monte le fonds dans un **dossier** (`C:\K`), cache chiffré, épinglage hors ligne | squelette + règles testées |
| `kdocs-disque` | monte le fonds sur une **lettre** (`M:\`), même core, même cache | squelette + règles testées |

Le détail des décisions est dans `docs/connecteurs/` :
`decision-coffre-local.md` (document de travail, auto-version, purge) et `clients-et-versions.md`
(deux liens de téléchargement, rolling, cache révocable).

## Le connecteur, en pratique (10.12.2026)

```powershell
kdocs-connecteur.exe installer --serveur https://ged.exemple.ch --code CODE-UNIQUE --verification K7M4QX
kdocs-connecteur.exe desinstaller
kdocs-connecteur.exe kdocs://ouvrir/42
```

- Installation dans `%LOCALAPPDATA%\K-Docs\Connecteur`, protocole `kdocs://` sous
  `HKCU\Software\Classes\kdocs` (documentation Microsoft « Registering an Application to a URI
  Scheme »), jeton scellé par DPAPI (portée utilisateur). **Aucun droit administrateur.**
- Document de travail **en clair** dans `%LOCALAPPDATA%\K-Docs\Travail\<id>\` (décision du 09.12),
  ouvert par l'application associée ; chaque enregistrement part en version avec sa version de base.
- File d'envoi persistante : hors ligne, rien n'est perdu ; au retour, renvoi dans l'ordre, avec la
  version rendue par le serveur. Un conflit devient une version parallèle, jamais un écrasement ; un
  contenu identique est un « zéro delta » (aucune version). L'égalité se juge sur l'**empreinte de
  contenu** (`kdocs_core::contenu`) : pour un docx, un xlsx, un pptx, un odt… les métadonnées
  d'enregistrement que l'application réécrit (dates, durée d'édition, révision) ne comptent pas.
- Purge du document de travail seulement après fermeture d'Office **et** confirmation du serveur
  (`kdocs_core::purge`). Sans confirmation, le document reste sur le poste et le journal le nomme.
- Journal lisible : `%LOCALAPPDATA%\K-Docs\Connecteur\journal.log`.
- Publication : `.\publier.ps1` construit la version release, copie l'exécutable dans `dist/` et
  écrit `dist/clients.json` (version, système, taille, SHA-256). « Réglages › Appareils » propose
  alors le connecteur ; sans manifeste valide, l'écran propose l'agent C#.

Reste à faire : l'**auto-version toutes les 5 minutes** prise sur une copie (`SaveCopyAs`/COM, le
document reste « non enregistré » côté Office), et la **signature Authenticode** exigée par
`clients-et-versions.md` avant diffusion de parc.

## Socle partagé

- `kdocs-core` : empreinte SHA-256 des octets (la même que le serveur), **empreinte de contenu** des
  paquets OOXML/ODF (métadonnées d'enregistrement exclues) qui décide du « créer une version / zéro
  delta », rolling, purge, analyse stricte de `kdocs://`, coffre, révocation.
- `kdocs-mount-core` : point de montage (lettre ou dossier, racine de volume refusée), emplacement du
  cache (toujours chiffré).

Un binaire ne réimplémente pas une règle du socle : il la compose. C'est ce qui évite le job en
doublon entre le montage dossier et le disque.

## Commandes

```powershell
cd clients
cargo test --all
cargo fmt --all -- --check
.\verifier.ps1        # fmt + clippy + tests
```

Toolchain : `rust-toolchain.toml` impose `stable-x86_64-pc-windows-gnu`, parce que la toolchain MSVC
par défaut n'a pas de linker sur le poste de développement. Détail dans `AGENTS.md`.

## Ce qui n'est pas encore là

- L'AEAD du coffre (choix de bibliothèque au lot « montage ») : seule l'interface existe.
- Dokan (LGPL) et le service Windows qui détient la clé et exécute « révoquer le cache ».
- L'auto-version à 5 min du connecteur (`SaveCopyAs`/COM) : la règle et la nature `Auto` existent
  dans le socle, le geste Office n'est pas branché.
- La signature Authenticode des deux installateurs (le manifeste et le SHA-256 sont en place).
- Le montage en lettre ou en dossier, et son cache chiffré : hors périmètre du connecteur.
