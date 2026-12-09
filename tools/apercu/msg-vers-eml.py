#!/usr/bin/env python3
"""Convertit un message Outlook .msg en .eml pour l'aperçu K-GED.

Usage : python3 msg-vers-eml.py <source.msg> <destination.eml>

Le paquet `extract-msg` est facultatif : absent, le script sort en erreur nommée (code 3).
Aucune donnée n'est envoyée sur le réseau ; le fichier .msg n'est jamais modifié.
"""

from __future__ import annotations

import mimetypes
import sys
from email.message import EmailMessage
from email.utils import formatdate, make_msgid
from pathlib import Path

try:
    import extract_msg
except ImportError:  # paquet facultatif
    print("extract-msg absent : installez-le avec « python3 -m pip install --user extract-msg »", file=sys.stderr)
    sys.exit(3)


def texte(valeur: object) -> str:
    if valeur is None:
        return ""
    if isinstance(valeur, bytes):
        return valeur.decode("utf-8", errors="replace")
    return str(valeur)


def corps_html(message: object) -> str:
    valeur = getattr(message, "htmlBody", None)
    if valeur is None:
        return ""
    if isinstance(valeur, bytes):
        for encodage in ("utf-8", "cp1252", "latin-1"):
            try:
                return valeur.decode(encodage)
            except UnicodeDecodeError:
                continue
        return valeur.decode("utf-8", errors="replace")
    return str(valeur)


def ajouter_pieces(message: object, courriel: EmailMessage) -> None:
    for piece in getattr(message, "attachments", []) or []:
        try:
            donnees = piece.data
        except Exception:  # pièce illisible : on continue, le corps reste affichable
            continue
        if donnees is None:
            continue
        if isinstance(donnees, str):
            donnees = donnees.encode("utf-8", errors="replace")
        if not isinstance(donnees, (bytes, bytearray)):
            continue
        nom = ""
        for attribut in ("longFilename", "shortFilename", "name"):
            valeur = getattr(piece, attribut, None)
            if isinstance(valeur, str) and valeur.strip():
                nom = valeur.strip()
                break
        if not nom:
            nom = "piece-jointe"
        type_mime = ""
        for attribut in ("mimetype", "mimeType"):
            valeur = getattr(piece, attribut, None)
            if isinstance(valeur, str) and "/" in valeur:
                type_mime = valeur
                break
        if not type_mime:
            type_mime = mimetypes.guess_type(nom)[0] or "application/octet-stream"
        principal, _, secondaire = type_mime.partition("/")
        if not principal or not secondaire:
            principal, secondaire = "application", "octet-stream"
        courriel.add_attachment(bytes(donnees), maintype=principal, subtype=secondaire, filename=nom)


def principal() -> int:
    if len(sys.argv) != 3:
        print("usage : msg-vers-eml.py <source.msg> <destination.eml>", file=sys.stderr)
        return 64
    source = Path(sys.argv[1])
    destination = Path(sys.argv[2])
    if not source.is_file():
        print(f"source introuvable : {source}", file=sys.stderr)
        return 2
    try:
        message = extract_msg.openMsg(str(source))
    except Exception as erreur:  # fichier .msg illisible ou corrompu
        print(f"lecture du message impossible : {erreur}", file=sys.stderr)
        return 2
    try:
        courriel = EmailMessage()
        courriel["Subject"] = texte(getattr(message, "subject", ""))
        expediteur = texte(getattr(message, "sender", ""))
        if expediteur:
            courriel["From"] = expediteur
        destinataires = texte(getattr(message, "to", ""))
        if destinataires:
            courriel["To"] = destinataires
        copies = texte(getattr(message, "cc", ""))
        if copies:
            courriel["Cc"] = copies
        date = getattr(message, "date", None)
        courriel["Date"] = texte(date) if date else formatdate(localtime=True)
        identifiant = texte(getattr(message, "messageId", ""))
        courriel["Message-ID"] = identifiant or make_msgid(domain="k-ged.local")
        corps = texte(getattr(message, "body", ""))
        html = corps_html(message)
        courriel.set_content(corps if corps.strip() else " ")
        if html.strip():
            courriel.add_alternative(html, subtype="html")
        ajouter_pieces(message, courriel)
        temporaire = destination.with_name(destination.name + ".tmp")
        temporaire.write_bytes(courriel.as_bytes())
        temporaire.replace(destination)
    finally:
        try:
            message.close()
        except Exception:
            pass
    return 0


if __name__ == "__main__":
    sys.exit(principal())
