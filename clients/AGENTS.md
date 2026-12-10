# Clients K-Docs (Rust) — consignes

Trois binaires, un seul socle. Ce dossier est indépendant du reste du dépôt PHP : il ne touche ni
`src/`, ni `templates/`, ni `tools/banc/`.

## Les trois logiciels

| Binaire | Rôle | Décision |
|---|---|---|
| `kdocs-connecteur` | lien avec l'app en ligne : `kdocs://`, ouverture Office, versions, purge | `docs/connecteurs/decision-coffre-local.md` |
| `kdocs-montage` | montage en **dossier** (`C:\K`), cache chiffré, épinglage | `docs/connecteurs/clients-et-versions.md` |
| `kdocs-disque` | montage en **lettre** (`M:\`), même core, même cache | `docs/connecteurs/clients-et-versions.md` |

Le socle `kdocs-core` porte les règles qui doivent être vraies partout (empreinte, zéro delta,
rolling, purge, lien, révocation). `kdocs-mount-core` porte les règles de montage (point, cache).
Un binaire ne réimplémente jamais une règle du socle : il la compose.

## Règles

1. **Petite zone.** Un lot touche un binaire ou un module du socle, jamais les deux sans raison.
2. **Tests d'abord sur les règles métier** : zéro delta, rolling, purge, analyse du lien, point de
   montage, révocation. Une règle sans test n'existe pas.
3. `cargo test` doit sortir **0** ; `cargo fmt --all -- --check` et `cargo clippy --all-targets --
   -D warnings` aussi (`.\verifier.ps1`).
4. **Pas d'`unwrap()` hors tests**, pas de `panic!` sur une entrée utilisateur. Une erreur se nomme.
5. **Chiffrement** : l'AEAD vient d'une bibliothèque auditée (à choisir au lot « montage »), jamais
   d'une implémentation maison. Ce qui est maison, c'est le **format du conteneur**, pas la
   primitive.
6. **Aucune GPL** : mêmes refus que le dépôt (`docs/SECURITE.md`), LGPL admise.
7. **Aucune donnée réelle, aucun nom de client** dans le code, les tests ou les exemples.
8. Commits en français : `client: ce qui change`.
9. Toolchain : `rust-toolchain.toml` impose la toolchain **GNU** (le linker MSVC manque sur le poste
   de développement). Ne pas la retirer sans installer les Build Tools.

## Structure

```
clients/
  crates/kdocs-core/        socle : empreinte, version, delta, rolling, purge, lien, coffre, révocation
  crates/kdocs-mount-core/  montage : point (lettre/dossier), cache
  crates/kdocs-connecteur/  binaire 1
  crates/kdocs-montage/     binaire 2
  crates/kdocs-disque/      binaire 3
```

## Avant d'écrire

Lire `LISEZ-MOI.md`, puis `docs/connecteurs/` (décisions) : le chiffrement, la purge et le rolling
ont des règles déjà arrêtées, ne pas les réinventer.
