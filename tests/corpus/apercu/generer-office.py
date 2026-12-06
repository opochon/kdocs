#!/usr/bin/env python3
"""Génère les classeurs et présentations fictifs du corpus d'aperçu (aucune donnée réelle).

    python tests/corpus/apercu/generer-office.py

Dépendances de MAINTENANCE seulement (openpyxl, python-pptx) : les binaires produits sont
versionnés, le harness et les tests PHP n'en ont pas besoin. `generer.php` garde la main pour
les PDF, images et documents OOXML minimaux ; ce script ajoute les deux pièces qui exigent un
conteneur OOXML complet qu'un zip écrit à la main ne fournit pas de façon fiable :

- 215-budget-annuel.xlsx : classeur à TROIS feuilles visibles ;
- 214-presentation-projet.pptx : présentation à TROIS diapositives.
"""

from __future__ import annotations

import json
from pathlib import Path

import openpyxl
import pptx

RACINE = Path(__file__).resolve().parent
DOCUMENTS = RACINE / "documents"


def ecrire_meta(fichier: str, identifiant: int, titre: str, pages: int) -> None:
    meta = {
        "id": identifiant,
        "fichier": fichier,
        "titre": titre,
        "type": "Autre",
        "categorie": "bureautique",
        "pages": pages,
    }
    (DOCUMENTS / (fichier + ".meta.json")).write_text(
        json.dumps(meta, ensure_ascii=False, indent=4) + "\n", encoding="utf-8"
    )


def classeur() -> None:
    classeur = openpyxl.Workbook()
    feuilles = [
        ("Charges", ["Poste fictif", "Montant"], [["Loyer fictif", 1200], ["Énergie fictive", 340]]),
        ("Recettes", ["Client fictif", "Montant"], [["Atelier Modèle SA", 4200], ["Studio Fictif", 1800]]),
        ("Synthèse", ["Indicateur", "Valeur"], [["Solde fictif", 4460]]),
    ]
    premiere = classeur.active
    for index, (nom, entetes, lignes) in enumerate(feuilles):
        feuille = premiere if index == 0 else classeur.create_sheet()
        feuille.title = nom
        feuille.append(entetes)
        for ligne in lignes:
            feuille.append(ligne)
    classeur.save(DOCUMENTS / "215-budget-annuel.xlsx")
    ecrire_meta("215-budget-annuel.xlsx", 215, "Budget annuel (fictif)", 3)


def presentation() -> None:
    pres = pptx.Presentation()
    textes = [
        ("Projet fictif — lancement", "Diapositive 1 : objectif du projet fictif"),
        ("Projet fictif — étapes", "Diapositive 2 : étapes fictives"),
        ("Projet fictif — bilan", "Diapositive 3 : bilan fictif"),
    ]
    for titre, corps in textes:
        diapositive = pres.slides.add_slide(pres.slide_layouts[1])
        diapositive.shapes.title.text = titre
        diapositive.placeholders[1].text = corps
    pres.save(DOCUMENTS / "214-presentation-projet.pptx")
    ecrire_meta("214-presentation-projet.pptx", 214, "Présentation du projet (fictive)", 3)


if __name__ == "__main__":
    DOCUMENTS.mkdir(parents=True, exist_ok=True)
    classeur()
    presentation()
    print("Corpus Office fictif régénéré : 214-presentation-projet.pptx, 215-budget-annuel.xlsx")
