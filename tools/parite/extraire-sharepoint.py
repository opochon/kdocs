#!/usr/bin/env python3
"""Extracteur mécanique de l'inventaire SharePoint (lot parite-sharepoint-1).

SOURCE UNIQUE, PUBLIQUE
-----------------------
Microsoft publie la table des matières de sa documentation développeur SharePoint sous forme d'un
JSON public : https://learn.microsoft.com/en-us/sharepoint/dev/toc.json. Ce fichier ne contient que
des TITRES et des CHEMINS de documentation — aucune ligne de code, aucune copie de texte.

DEUX MODES
----------
- `--capturer` : lit la table des matières publique (geste ponctuel, horodaté) et écrit la CAPTURE
  versionnée `docs/parite/sharepoint-toc.capture.json` : les seuls nœuds retenus par la RÈGLE
  ci-dessous, triés de façon déterministe.
- mode par défaut : lit la CAPTURE et écrit l'INVENTAIRE
  `docs/parite/inventaire-sharepoint.json`. Aucune requête réseau : le harnais rejoue hors ligne et
  un second passage produit exactement le même fichier.

RÈGLE DE SÉLECTION (mécanique, aucune main humaine)
---------------------------------------------------
Un nœud entre dans l'inventaire si :
  1. c'est une page d'API REST : son chemin contient `rest` ou `api`, ou son titre finit par
     `method` (les pages « method » de la référence REST SharePoint) ; ET
  2. il appartient à une des FAMILLES documentaires comparées à GEDv2 : fichiers, dossiers,
     listes et éléments, versions, métadonnées et colonnes, partage, autorisations, recherche,
     workflows, rétention, synchronisation, corbeille, extraction/check-out, types de contenu, vues.

Ce que la règle écarte est écarté pour tout le monde : elle ne dépend ni du code GEDv2 ni d'un
jugement sur ce qui serait « facile » à couvrir.

Sorties :
  docs/parite/sharepoint-toc.capture.json    (mode --capturer)
  docs/parite/inventaire-sharepoint.json     (mode par défaut)
"""

from __future__ import annotations

import argparse
import json
import re
import urllib.request
from pathlib import Path

RACINE = Path(__file__).resolve().parents[2]
TOC = "https://learn.microsoft.com/en-us/sharepoint/dev/toc.json"
CAPTURE = RACINE / "docs" / "parite" / "sharepoint-toc.capture.json"
INVENTAIRE = RACINE / "docs" / "parite" / "inventaire-sharepoint.json"
BASE = "https://learn.microsoft.com/en-us/sharepoint/dev/"

FAMILLES = {
    "fichiers": r"file",
    "dossiers": r"folder",
    "listes": r"\blist",
    "elements": r"item",
    "versions": r"version",
    "metadonnees": r"metadata|column|field",
    "partage": r"\bshar(e|ing)\b|sharinglink|\blink\b",
    "autorisations": r"permission|role|securit|access",
    "recherche": r"search|query",
    "workflows": r"workflow",
    "retention": r"retention|label|record",
    "synchronisation": r"sync",
    "corbeille": r"recycle|deleted",
    "edition": r"check(in|out)|checkout|coauthor|lock",
    "types-contenu": r"content-?type",
    "vues": r"\bview",
}


def parcourir(items, chemin=""):
    for noeud in items:
        titre = (noeud.get("toc_title") or "").strip()
        href = (noeud.get("href") or "").strip()
        yield titre, href, chemin
        enfants = noeud.get("children") or []
        if enfants:
            yield from parcourir(enfants, chemin + "/" + titre)


def est_api(titre: str, href: str) -> bool:
    cible = href.lower()
    return ("rest" in cible or "api" in cible or re.search(r"method$", titre.lower()) is not None)


def familles(titre: str, href: str, chemin: str) -> list[str]:
    # Familles jugées sur le TITRE et le CHEMIN de la page, jamais sur la chaîne des rubriques :
    # « SharePoint » y figure partout et ferait croire à du partage dans chaque article.
    texte = (titre + " " + href).lower()
    return [nom for nom, motif in FAMILLES.items() if re.search(motif, texte)]


def capturer() -> None:
    with urllib.request.urlopen(TOC, timeout=60) as flux:
        toc = json.loads(flux.read().decode("utf-8"))

    retenus = []
    for titre, href, chemin in parcourir(toc.get("items", [])):
        if not titre or not href or not est_api(titre, href):
            continue
        fam = familles(titre, href, chemin)
        if not fam:
            continue
        retenus.append({
            "titre": titre,
            "chemin": href,
            "rubrique": chemin.strip("/"),
            "familles": fam,
        })

    retenus.sort(key=lambda n: (n["chemin"], n["titre"]))
    CAPTURE.parent.mkdir(parents=True, exist_ok=True)
    CAPTURE.write_text(json.dumps({
        "source": TOC,
        "regle": "API REST (rest|api|method) ET famille documentaire",
        "familles": sorted(FAMILLES),
        "elements": retenus,
    }, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
    print(f"capture : {len(retenus)} élément(s) -> {CAPTURE.relative_to(RACINE)}")


def inventorier() -> None:
    if not CAPTURE.is_file():
        raise SystemExit("capture absente : lancez d'abord --capturer")
    capture = json.loads(CAPTURE.read_text(encoding="utf-8"))
    elements = []
    for noeud in capture["elements"]:
        href = noeud["chemin"]
        identifiant = "sp:" + re.sub(r"[^a-z0-9]+", "-", href.lower()).strip("-")
        reference = href if href.startswith("http") else BASE + href.lstrip("./")
        elements.append({
            "id": identifiant,
            "titre": noeud["titre"],
            "reference": reference,
            "familles": noeud["familles"],
            "rubrique": noeud["rubrique"],
        })
    elements.sort(key=lambda n: n["id"])
    INVENTAIRE.write_text(json.dumps({
        "source": capture["source"],
        "regle": capture["regle"],
        "elements": elements,
    }, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
    print(f"inventaire : {len(elements)} élément(s) -> {INVENTAIRE.relative_to(RACINE)}")


def main() -> None:
    parseur = argparse.ArgumentParser(description="Inventaire SharePoint depuis la table des matières publique")
    parseur.add_argument("--capturer", action="store_true", help="relit la TOC publique et écrit la capture")
    arguments = parseur.parse_args()
    if arguments.capturer:
        capturer()
    inventorier()


if __name__ == "__main__":
    main()
