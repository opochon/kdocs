# Clients K-Docs

Trois logiciels Windows, un seul socle, écrits en Rust. Ils ne remplacent pas le serveur : ils
ouvrent le fonds depuis le poste.

| Binaire | Ce qu'il fait | État |
|---|---|---|
| `kdocs-connecteur` | `kdocs://`, ouverture dans Office, version à chaque enregistrement, auto-version 5 min, purge après synchronisation | squelette + règles testées |
| `kdocs-montage` | monte le fonds dans un **dossier** (`C:\K`), cache chiffré, épinglage hors ligne | squelette + règles testées |
| `kdocs-disque` | monte le fonds sur une **lettre** (`M:\`), même core, même cache | squelette + règles testées |

Le détail des décisions est dans `docs/connecteurs/` :
`decision-coffre-local.md` (document de travail, auto-version, purge) et `clients-et-versions.md`
(deux liens de téléchargement, rolling, cache révocable).

## Socle partagé

- `kdocs-core` : empreinte SHA-256 (la même que le serveur), décision « créer une version / zéro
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
- Le téléchargement signé des deux installateurs (`/clients` côté serveur, manifeste + SHA-256).
- La purge réelle du document de travail et l'auto-version à 5 min : règles écrites et testées ici,
  à brancher sur l'agent et le serveur.
