#!/usr/bin/env python3
"""Aides du train (aucun effet de bord hors lecture) :

  train-outils.py eligibles [max]               lots à embarquer : « lot<TAB>commit<TAB>depot »
  train-outils.py comparer <junit.xml> <echecs-connus.txt> [AAAA-MM-JJ]
                                                 affiche les échecs NOUVEAUX (absents de la quarantaine
                                                 non expirée) ; code 1 s'il y en a, 3 si le junit est vide/illisible
"""
import json
import os
import re
import sys
import xml.etree.ElementTree as ET
from datetime import date

ETAT_DIR = os.environ.get("KGED_ETAT") or os.path.join(os.environ.get("KGED_LOTS", "/srv/lots"), "etat")


def eligibles(maximum: int) -> int:
    lots = []
    for nom in sorted(os.listdir(ETAT_DIR)) if os.path.isdir(ETAT_DIR) else []:
        if not nom.endswith(".json"):
            continue
        try:
            d = json.load(open(os.path.join(ETAT_DIR, nom), encoding="utf-8"))
        except Exception:
            continue
        etat, commit = d.get("etat"), d.get("commit")
        if not commit or not d.get("depot"):
            continue
        ok = etat == "ACCEPTE" or (etat == "PREUVE_VERTE" and not d.get("porte_client"))
        if ok and d.get("porte_client"):
            # porte client : contre-expertise OUI, liée au sha exact
            ok = d.get("contre_expertise") == "OUI" and d.get("contre_expertise_sha") == commit
        if ok:
            lots.append((d.get("etat_depuis") or "", d["lot"], commit, d["depot"]))
    lots.sort()
    for _, lot, commit, depot in lots[:maximum]:
        print(f"{lot}\t{commit}\t{depot}")
    return 0


def echecs_du_junit(chemin: str):
    arbre = ET.parse(chemin)
    cas = list(arbre.getroot().iter("testcase"))
    if not cas:
        return None
    echecs = set()
    for c in cas:
        if c.find("failure") is not None or c.find("error") is not None:
            classe = c.attrib.get("class") or c.attrib.get("classname", "").replace(".", "\\")
            nom = re.split(r" with data set", c.attrib.get("name", ""))[0]
            echecs.add(f"{classe}::{nom}")
    return echecs


def connus(chemin: str, aujourdhui: str) -> set:
    res = set()
    if not os.path.isfile(chemin):
        return res
    for ligne in open(chemin, encoding="utf-8"):
        ligne = ligne.strip()
        if not ligne or ligne.startswith("#"):
            continue
        champs = [x.strip() for x in ligne.split("|")]
        expire = next((x[7:] for x in champs[1:] if x.startswith("expire=")), "")
        if expire and expire < aujourdhui:
            continue  # quarantaine expirée : l'échec redevient nouveau
        res.add(champs[0])
    return res


def comparer(junit: str, fichier: str, jour: str) -> int:
    try:
        echecs = echecs_du_junit(junit)
    except Exception as e:  # noqa: BLE001
        print(f"junit illisible : {e}")
        return 3
    if echecs is None:
        print("junit sans aucun test : la suite n'a pas tourné")
        return 3
    nouveaux = sorted(echecs - connus(fichier, jour))
    for n in nouveaux:
        print(n)
    return 1 if nouveaux else 0


if __name__ == "__main__":
    a = sys.argv[1:]
    if a[:1] == ["eligibles"]:
        sys.exit(eligibles(int(a[1]) if len(a) > 1 else 4))
    if a[:1] == ["comparer"] and len(a) >= 3:
        sys.exit(comparer(a[1], a[2], a[3] if len(a) > 3 else date.today().isoformat()))
    sys.exit(__doc__)
