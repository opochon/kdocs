#!/usr/bin/env python3
"""État JSON d'un lot : /srv/lots/etat/<lot>.json, écrit atomiquement, un seul écrivain à la fois.

  etat.py <lot> <ETAT> [cle=valeur ...]   change l'état (transition contrôlée) et des champs
  etat.py --lire <lot> [champ]            affiche le JSON ou un champ (a.b pour un sous-champ)
  etat.py --lister                        « lot<TAB>etat<TAB>commit » par lot

Écriture : fichier temporaire dans le même dossier, fsync, os.replace ; un verrou flock par lot
sérialise les écrivains. Les valeurs cle=valeur : entier, true/false/null reconnus, sinon texte ;
« a.b=x » écrit dans le sous-objet a.
"""
import fcntl
import json
import os
import re
import sys
import time
from datetime import datetime

ETAT_DIR = os.environ.get("KGED_ETAT") or os.path.join(os.environ.get("KGED_LOTS", "/srv/lots"), "etat")

TRANSITIONS = {
    None: {"CREE", "EN_COURS"},
    "CREE": {"EN_COURS", "BLOQUE"},
    "EN_COURS": {"PREUVE_VERTE", "PREUVE_ROUGE", "INACHEVE", "BLOQUE"},
    "INACHEVE": {"EN_COURS", "BLOQUE"},
    "PREUVE_ROUGE": {"EN_COURS", "BLOQUE"},
    "PREUVE_VERTE": {"CONTRE_EXPERTISE", "ACCEPTE", "DANS_LE_TRAIN", "EN_COURS", "BLOQUE"},
    "CONTRE_EXPERTISE": {"ACCEPTE", "REFUSE", "EN_COURS"},
    "ACCEPTE": {"DANS_LE_TRAIN", "EN_COURS", "BLOQUE"},
    "DANS_LE_TRAIN": {"FUSIONNE", "REFUSE", "ACCEPTE", "PREUVE_VERTE"},
    "REFUSE": {"EN_COURS", "CREE", "BLOQUE"},
    "BLOQUE": {"EN_COURS", "CREE"},
    "FUSIONNE": set(),
}
AVEC_CAUSE = {"PREUVE_ROUGE", "REFUSE", "BLOQUE", "INACHEVE"}


def maintenant() -> str:
    return datetime.now().astimezone().isoformat(timespec="seconds")


def chemin(lot: str) -> str:
    if not re.fullmatch(r"[a-z0-9][a-z0-9_.-]{0,60}", lot):
        sys.exit(f"refus : nom de lot invalide « {lot} »")
    return os.path.join(ETAT_DIR, lot + ".json")


def lire(lot: str):
    try:
        with open(chemin(lot), encoding="utf-8") as f:
            return json.load(f)
    except FileNotFoundError:
        return None


def valeur(texte: str):
    if re.fullmatch(r"-?\d+", texte):
        return int(texte)
    return {"true": True, "false": False, "null": None}.get(texte, texte)


def poser(doc: dict, cle: str, val) -> None:
    morceaux = cle.split(".")
    cur = doc
    for m in morceaux[:-1]:
        if not isinstance(cur.get(m), dict):
            cur[m] = {}
        cur = cur[m]
    cur[morceaux[-1]] = val


def ecrire(lot: str, nouvel_etat: str, champs: list) -> int:
    os.makedirs(ETAT_DIR, exist_ok=True)
    cible = chemin(lot)
    with open(cible + ".lock", "a") as verrou:
        fcntl.flock(verrou, fcntl.LOCK_EX)
        doc = lire(lot)
        ancien = doc.get("etat") if doc else None
        if nouvel_etat not in TRANSITIONS:
            sys.exit(f"refus : état inconnu « {nouvel_etat} »")
        if nouvel_etat != ancien and nouvel_etat not in TRANSITIONS.get(ancien, set()):
            sys.exit(f"refus : transition {ancien} -> {nouvel_etat} interdite pour {lot}")
        if doc is None:
            doc = {"lot": lot, "base": "main", "commit": None, "etat": None, "preuve": None,
                   "porte_client": False, "contre_expertise": None, "contre_expertise_sha": None,
                   "train": None, "relances_commit": 0, "cause": None, "depot": None}
        explicites = set()
        for c in champs:
            if "=" not in c:
                sys.exit(f"refus : champ mal formé « {c} » (attendu cle=valeur)")
            k, v = c.split("=", 1)
            explicites.add(k)
            poser(doc, k, valeur(v))
        if "commit" in explicites and doc.get("commit") != (lire(lot) or {}).get("commit") \
                and "relances_commit" not in explicites:
            doc["relances_commit"] = 0  # un nouveau commit remet le compteur à zéro
        if nouvel_etat not in AVEC_CAUSE and "cause" not in explicites:
            doc["cause"] = None
        if nouvel_etat != ancien:
            doc["etat_depuis"] = maintenant()
        doc["etat"] = nouvel_etat
        doc["maj"] = maintenant()
        doc["ecrivain"] = os.environ.get("KGED_ECRIVAIN", os.path.basename(sys.argv[0]))
        tmp = f"{cible}.tmp.{os.getpid()}"
        with open(tmp, "w", encoding="utf-8") as f:
            json.dump(doc, f, ensure_ascii=False, indent=1, sort_keys=True)
            f.write("\n")
            f.flush()
            os.fsync(f.fileno())
        os.replace(tmp, cible)
    return 0


def main() -> int:
    a = sys.argv[1:]
    if not a:
        sys.exit(__doc__)
    if a[0] == "--lire":
        doc = lire(a[1]) if len(a) > 1 else None
        if doc is None:
            return 1
        if len(a) > 2:
            cur = doc
            for m in a[2].split("."):
                cur = cur.get(m) if isinstance(cur, dict) else None
            print("" if cur is None else (json.dumps(cur, ensure_ascii=False) if isinstance(cur, (dict, list)) else cur))
        else:
            print(json.dumps(doc, ensure_ascii=False, indent=1, sort_keys=True))
        return 0
    if a[0] == "--lister":
        if os.path.isdir(ETAT_DIR):
            for nom in sorted(os.listdir(ETAT_DIR)):
                if nom.endswith(".json"):
                    with open(os.path.join(ETAT_DIR, nom), encoding="utf-8") as f:
                        d = json.load(f)
                    print(f"{d['lot']}\t{d['etat']}\t{d.get('commit') or '-'}")
        return 0
    if len(a) < 2:
        sys.exit(__doc__)
    return ecrire(a[0], a[1], a[2:])


if __name__ == "__main__":
    sys.exit(main())
