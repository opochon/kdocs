#!/usr/bin/env python3
"""Écrit la CORRESPONDANCE SharePoint ↔ GEDv2 (lot parite-sharepoint-1).

Une ligne par élément de `docs/parite/inventaire-sharepoint.json`. Chaque décision est HUMAINE et
motivée : la règle mécanique ne dit que ce qui est documenté chez Microsoft, jamais ce que GEDv2
couvre. Aucune exclusion n'est posée sans raison écrite ; un élément sans équivalent mesuré reste
`absent` et est proposé au juge.

Statuts : `couvert` (équivalent + preuve exécutable), `couvert-autrement` (même besoin, autre
mécanisme, preuve exécutable), `absent` (aucun équivalent mesuré), `exclu` (raison écrite).

Usage : python tools/parite/correspondance-sharepoint.py
"""

from __future__ import annotations

import json
from pathlib import Path

RACINE = Path(__file__).resolve().parents[2]
INVENTAIRE = RACINE / "docs" / "parite" / "inventaire-sharepoint.json"
SORTIE = RACINE / "docs" / "parite" / "correspondance-sharepoint.json"

# Décisions, par identifiant d'inventaire. `preuve` est un CHEMIN DE FICHIER réel (oracle PHPUnit ou
# parcours Playwright) ; `equivalent` est une CLASSE ou un SERVICE réel. Le juge vérifie les deux.
DECISIONS: dict[str, dict[str, object]] = {
    # --- Dépôt, fichiers, dossiers : le cœur de la GED est couvert -----------------------------
    "sp:sp-add-ins-upload-a-file-by-using-the-rest-api-and-jquery": {
        "statut": "couvert",
        "equivalent": "Ged\\Socle\\DepotFichiers",
        "preuve": "tests/e2e/depot-partout.spec.ts",
        "couche": 2,
    },
    "sp:sp-add-ins-working-with-folders-and-files-with-rest": {
        "statut": "couvert",
        "equivalent": "Ged\\Explorateur\\Dossiers",
        "preuve": "tests/php/Explorateur/MutationsTest.php",
        "couche": 1,
    },
    "sp:sp-add-ins-working-with-lists-and-list-items-with-rest": {
        "statut": "couvert",
        "equivalent": "Ged\\Socle\\Listes",
        "preuve": "tests/php/Socle/ListesTest.php",
        "couche": 1,
    },
    "sp:solution-guidance-supporting-and-in-file-and-folder-with-the-resourcepath-api": {
        "statut": "couvert-autrement",
        "equivalent": "Ged\\Socle\\Fichiers",
        "preuve": "tests/php/Socle/AssainirSegmentTest.php",
        "couche": 1,
        "note": "Les noms de fichiers et de dossiers sont normalisés à l'ingestion ; aucun caractère réservé n'atteint le fonds.",
    },
    # --- Recherche -------------------------------------------------------------------------------
    "sp:general-development-sharepoint-search-rest-api-overview": {
        "statut": "couvert",
        "equivalent": "Ged\\Recherche\\Service",
        "preuve": "tests/php/Recherche/ServiceTest.php",
        "couche": 1,
    },
    "sp:general-development-using-the-sharepoint-search-query-apis": {
        "statut": "couvert-autrement",
        "equivalent": "Ged\\Recherche\\Service",
        "preuve": "tests/php/Recherche/ServiceTest.php",
        "couche": 1,
        "note": "Le moteur expose une requête unique (termes, filtres, ACL) ; pas d'API Query distincte côté HTTP.",
    },
    "sp:sp-add-ins-use-odata-query-operations-in-sharepoint-rest-requests": {
        "statut": "couvert-autrement",
        "equivalent": "Ged\\Recherche\\Requete",
        "preuve": "tests/php/Recherche/ServiceTest.php",
        "couche": 1,
        "note": "Filtres (type, émetteur, date, montant) et tris sont posés côté serveur, sans syntaxe OData publique.",
    },
    "sp:general-development-retrieving-query-suggestions-using-the-search-rest-service": {
        "statut": "absent",
        "raison": "Pas de suggestions de requête dans GEDv2 (aucune API mesurée).",
    },
    # --- Synchronisation et veille ---------------------------------------------------------------
    "sp:sp-add-ins-synchronize-sharepoint-items-using-the-rest-service": {
        "statut": "couvert",
        "equivalent": "Ged\\DepotFileserver\\Veille",
        "preuve": "tests/php/DepotFileserver/VeilleTest.php",
        "couche": 1,
    },
    # --- Rétention et étiquettes -----------------------------------------------------------------
    "sp:apis-csom-methods-for-applying-retention-labels": {
        "statut": "couvert-autrement",
        "equivalent": "Ged\\Archivage\\Retention",
        "preuve": "tests/php/Archivage/RetentionTest.php",
        "couche": 1,
        "note": "Rétention calculée dans le fonds (échéances, gel, destruction) ; pas d'étiquettes Microsoft 365.",
    },
    "sp:apis-sp-migration-api-and-sensitivity-labels": {
        "statut": "absent",
        "raison": "Aucune classification de sensibilité (Syntex/ Purview) dans GEDv2.",
    },
    # --- Classification automatique (Syntex) -----------------------------------------------------
    "sp:apis-syntex-rest-createclassificationrequest": {
        "statut": "absent",
        "raison": "GEDv2 classe par règles et IA locale, sans service de classification Microsoft.",
    },
    "sp:apis-syntex-rest-createfolderclassificationrequest": {
        "statut": "absent",
        "raison": "Idem : pas de service de classification de dossiers.",
    },
    # --- Webhooks --------------------------------------------------------------------------------
    "sp:apis-webhooks-lists-create-subscription": {
        "statut": "absent",
        "raison": "Aucun abonnement webhook exposé par GEDv2.",
    },
    "sp:apis-webhooks-lists-delete-subscription": {
        "statut": "absent",
        "raison": "Aucun abonnement webhook exposé par GEDv2.",
    },
    "sp:apis-webhooks-lists-get-subscription": {
        "statut": "absent",
        "raison": "Aucun abonnement webhook exposé par GEDv2.",
    },
    "sp:apis-webhooks-lists-update-subscription": {
        "statut": "absent",
        "raison": "Aucun abonnement webhook exposé par GEDv2.",
    },
    "sp:apis-webhooks-lists-overview-sharepoint-list-webhooks": {
        "statut": "absent",
        "raison": "Les changements sont détectés par veille disque (USN/relevé), pas par webhooks.",
    },
    # --- Famille MIGRATION : hors périmètre assumé ------------------------------------------------
    "sp:apis-migration-api-shared": {
        "statut": "exclu",
        "raison": "migration-externe : GEDv2 n'exécute pas la Migration API SharePoint.",
    },
    "sp:apis-migration-entra-id-access": {
        "statut": "exclu",
        "raison": "migration-externe : accès Entra ID aux conteneurs Azure de migration.",
    },
    "sp:apis-migration-manifest": {
        "statut": "exclu",
        "raison": "migration-externe : manifestes de migration SharePoint.",
    },
    "sp:apis-onenote-migration-service": {
        "statut": "exclu",
        "raison": "migration-externe : migration OneNote.",
    },
    "sp:apis-amr-api-reference": {
        "statut": "exclu",
        "raison": "lecture-meta-asynchrone-microsoft : GEDv2 lit l'index local, pas l'API AMR.",
    },
    "sp:apis-export-amr-api": {
        "statut": "exclu",
        "raison": "lecture-meta-asynchrone-microsoft : idem.",
    },
    "sp:apis-csom-mediaservicemetadata-field-value-is-no-longer-available": {
        "statut": "exclu",
        "raison": "fonction Microsoft retirée (discontinued) : aucun équivalent à comparer.",
    },
    "sp:features-hub-site-rest-synchubsitetheme-method": {
        "statut": "exclu",
        "raison": "hub-sites-sharepoint : notion de hub site absente de GEDv2.",
    },
    "sp:general-development-accessing-the-soap-api": {
        "statut": "exclu",
        "raison": "soap-microsoft : GEDv2 n'expose pas SOAP.",
    },
    "sp:general-development-how-to-restrict-udf-code-access-security-permissions": {
        "statut": "exclu",
        "raison": "code-sandbox-sharepoint : aucune exécution de code utilisateur.",
    },
    "sp:general-development-how-to-back-up-and-restore-a-search-service-application-in-sharepoint-using": {
        "statut": "exclu",
        "raison": "sauvegarde-infra-microsoft : relève de l'exploitant, pas de la GED.",
    },
    "sp:spfx-extensions-get-started-building-simple-cmdset-with-dialog-api": {
        "statut": "exclu",
        "raison": "extension-spfx : surface SharePoint Framework, pas une capacité de GED.",
    },
}


def main() -> None:
    inventaire = json.loads(INVENTAIRE.read_text(encoding="utf-8"))
    elements = {}
    for noeud in inventaire["elements"]:
        identifiant = noeud["id"]
        if identifiant not in DECISIONS:
            raise SystemExit(f"décision manquante pour : {identifiant}")
        elements[identifiant] = {
            "titre": noeud["titre"],
            "reference": noeud["reference"],
            "familles": noeud["familles"],
            **DECISIONS[identifiant],
        }
    inconnus = sorted(set(DECISIONS) - set(elements))
    if inconnus:
        raise SystemExit("décision pour un élément absent de l'inventaire : " + ", ".join(inconnus))

    SORTIE.write_text(json.dumps({
        "source": inventaire["source"],
        "regle": inventaire["regle"],
        "statuts": ["couvert", "couvert-autrement", "absent", "exclu"],
        "elements": elements,
    }, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
    print(f"correspondance : {len(elements)} élément(s) -> {SORTIE.relative_to(RACINE)}")


if __name__ == "__main__":
    main()
