"""Fige fonds et sauvegarde SQL hors dépôt, sans écriture dans la source.

python tests/oracles/classement/copier-fonds.py <fonds> <sauvegarde.sql> <copie-neuve>
Les fichiers cachés de doublon (.nom.pdf) et les caches sont exclus.
"""

import hashlib
import json
import pathlib
import shutil
import sys


def empreinte(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def main():
    if len(sys.argv) != 4:
        raise ValueError("fonds, sauvegarde.sql et dossier privé neuf requis")
    source = pathlib.Path(sys.argv[1]).resolve(strict=True)
    base = pathlib.Path(sys.argv[2]).resolve(strict=True)
    cible = pathlib.Path(sys.argv[3]).resolve()
    depot = pathlib.Path(__file__).resolve().parents[3]
    if cible.exists() or cible.is_relative_to(source) or cible.is_relative_to(depot):
        raise ValueError("la cible doit être neuve, hors fonds source et hors dépôt")
    cible.mkdir(parents=True)
    manifest = []
    documents = []
    for fichier in sorted(source.rglob("*")):
        relatif = fichier.relative_to(source)
        if not fichier.is_file() or fichier.name.startswith("."):
            continue
        if any(p.startswith(".") and p != ".ged" for p in relatif.parts[:-1]):
            continue
        if fichier.is_symlink() or not fichier.resolve().is_relative_to(source):
            raise ValueError("lien sortant du fonds refusé")
        destination = cible / "fonds" / relatif
        destination.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(fichier, destination)
        digest = empreinte(destination)
        if digest != empreinte(fichier):
            raise ValueError("source modifiée pendant la copie")
        manifest.append({"chemin": relatif.as_posix(), "sha256": digest})
        if fichier.name.endswith(".meta.json"):
            # Identifiants indépendants des noms des personnes et des documents.
            documents.append({"id": f"D{len(documents) + 1:03}", "chemin": relatif.as_posix()})
    shutil.copy2(base, cible / "base-source.sql")
    for nom, contenu in {
        "copie.json": {"source": str(source), "base_sauvegarde": base.name,
                       "base_sha256": empreinte(cible / "base-source.sql"), "fichiers": manifest},
        "documents.json": documents,
        "verite.json": {},
    }.items():
        (cible / nom).write_text(json.dumps(contenu, ensure_ascii=False, indent=2), encoding="utf8")
    print(f"{len(documents)} documents copiés ; vérité de référence à renseigner hors dépôt")


if __name__ == "__main__":
    main()
