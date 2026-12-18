#!/usr/bin/env python3
"""LOT outil1 — jeu ciblé de tests par lot (audit du 17.12, §3).

À partir des chemins modifiés par `git diff <base>`, choisit et lance :
- les suites PHPUnit du ou des domaines touchés (ou les fichiers du domaine s'il n'a pas
  de suite dédiée dans phpunit.xml) ;
- les tests transverses quand templates/ ou public/assets/ changent (EcransTest,
  ExtraitsLisiblesTest) ;
- les specs e2e impactées : specs modifiées + maquettes/mobile/explorateur/cadre-v5 quand
  templates/ ou public/assets/ changent + specs citant un data-testid modifié ;
- le groupe `lent` ciblé pour migrations/, Installation, Securite, MiseAJour, Casse,
  Sauvegarde (schéma / installateur) ;
- le contrôle des classes CSS orphelines (pas de hausse par rapport à la base) ;
- la quarantaine datée (suite gouvernance) si elle existe dans phpunit.xml.

Il affiche ce qu'il a choisi et pourquoi, puis exécute chaque commande.
Usage : tools/lots/tests-cibles.sh <base> [--plan]
"""
from __future__ import annotations

import os
import re
import subprocess
import sys
import tempfile
import xml.etree.ElementTree as ET
from pathlib import Path

DOMAINES_LENTS = {"Installation", "Securite", "MiseAJour", "Casse", "Sauvegarde"}
SPECS_UI_FIXES = [
    "tests/e2e/maquettes.spec.ts",
    "tests/e2e/mobile.spec.ts",
    "tests/e2e/explorateur.spec.ts",
    "tests/e2e/cadre-v5.spec.ts",
]


def lancer_git(args: list[str], racine: Path, verifier: bool = True) -> str:
    resultat = subprocess.run(
        ["git", *args], cwd=racine, stdout=subprocess.PIPE, stderr=subprocess.PIPE
    )
    if verifier and resultat.returncode != 0:
        raise RuntimeError(resultat.stderr.decode("utf-8", "replace").strip() or "git a échoué")
    return resultat.stdout.decode("utf-8", "replace")


def lire_suites(racine: Path) -> tuple[dict[str, str], set[str]]:
    """Rend (domaine -> nom de testsuite, noms de testsuites présentes)."""
    arbre = ET.parse(racine / "phpunit.xml")
    par_domaine: dict[str, str] = {}
    noms: set[str] = set()
    for suite in arbre.getroot().findall(".//testsuite"):
        nom = suite.attrib.get("name", "")
        noms.add(nom)
        for dossier in suite.findall("directory"):
            chemin = (dossier.text or "").strip().rstrip("/")
            if chemin.startswith("tests/php/") and chemin != "tests/php":
                par_domaine[Path(chemin).name] = nom
    return par_domaine, noms


def ajouter_raison(dico: dict[str, list[str]], cle: str, raison: str) -> None:
    dico.setdefault(cle, [])
    if raison not in dico[cle]:
        dico[cle].append(raison)


def compter_orphelines(racine: Path, script: Path) -> int:
    resultat = subprocess.run(
        ["python3", str(script), str(racine)],
        cwd=racine,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
    )
    sortie = resultat.stderr.decode("utf-8", "replace")
    m = re.search(r"TOTAL\s+(\d+)\s+classes", sortie)
    return int(m.group(1)) if m else -1


def compter_orphelines_base(racine: Path, script: Path, base: str) -> int | None:
    chemins_base = []
    for chemin in ("templates", "public/assets", "src/Ui", "tools/ui/classes-sans-style.txt"):
        verif = subprocess.run(
            ["git", "cat-file", "-e", f"{base}:{chemin}"], cwd=racine,
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        )
        if verif.returncode == 0:
            chemins_base.append(chemin)
    if not chemins_base:
        return None
    with tempfile.TemporaryDirectory(prefix="kged-orphelines-") as tmp:
        archive = subprocess.run(
            ["git", "archive", base, "--", *chemins_base], cwd=racine,
            stdout=subprocess.PIPE, stderr=subprocess.PIPE,
        )
        if archive.returncode != 0:
            return None
        extraction = subprocess.run(
            ["tar", "-x", "-C", tmp], input=archive.stdout,
            stdout=subprocess.PIPE, stderr=subprocess.PIPE,
        )
        if extraction.returncode != 0:
            return None
        return compter_orphelines(Path(tmp), script)


def quarantaine_de_main(racine: Path) -> Path:
    """La quarantaine fait foi telle qu'elle est dans main (KGED_BASE), jamais dans la copie du lot :
    un lot ne peut pas mettre ses propres échecs en quarantaine."""
    base = os.environ.get("KGED_BASE") or "main"
    contenu = subprocess.run(["git", "show", f"{base}:tests/echecs-connus.txt"], cwd=racine,
                             stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
    cible = Path(tempfile.mktemp(prefix="kged-quarantaine-", suffix=".txt"))
    cible.write_bytes(contenu.stdout if contenu.returncode == 0 else b"")
    return cible


def port_libre() -> int:
    import socket
    with socket.socket() as so:
        so.bind(("127.0.0.1", 0))
        return so.getsockname()[1]


def echecs_nouveaux(junit: str, fichier: Path):
    """Échecs du junit absents de la quarantaine non expirée ; None si le junit est absent ou vide."""
    import importlib.util
    from datetime import date
    spec = importlib.util.spec_from_file_location("train_outils", Path(__file__).with_name("train-outils.py"))
    outils = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(outils)
    try:
        echecs = outils.echecs_du_junit(junit)
    except Exception:  # noqa: BLE001
        return None
    if echecs is None:
        return None
    return sorted(echecs - outils.connus(str(fichier), date.today().isoformat()))


def main() -> int:
    # Sortie ligne par ligne : le plan doit précéder la sortie des commandes lancées,
    # y compris quand stdout est redirigé vers un journal de preuve.
    sys.stdout.reconfigure(line_buffering=True)
    sys.stderr.reconfigure(line_buffering=True)
    mode_plan = "--plan" in sys.argv
    arguments = [a for a in sys.argv[1:] if a != "--plan"]
    if not arguments:
        print(
            "usage : tools/lots/tests-cibles.sh <base> [--plan]\n"
            "  <base> : référence git de comparaison (git diff <base>)",
            file=sys.stderr,
        )
        return 2
    base = arguments[0]
    racine = Path(lancer_git(["rev-parse", "--show-toplevel"], Path.cwd()).strip())
    try:
        base_sha = lancer_git(["rev-parse", "--verify", base + "^{commit}"], racine).strip()
    except RuntimeError as e:
        print(f"Référence introuvable : {base} ({e})", file=sys.stderr)
        return 2

    # Si la branche de base a avancé depuis la création du lot (main bouge), on part de la
    # divergence pour ne voir que les changements du lot — comme `git diff <base>...HEAD`,
    # en y ajoutant les modifications non validées de la copie de travail.
    divergence = lancer_git(
        ["merge-base", base_sha, "HEAD"], racine, verifier=False
    ).strip()
    base_diff = divergence or base_sha
    libelle_base = (
        f"{base} (divergence {base_diff[:8]})" if base_diff != base_sha else f"{base} ({base_sha[:8]})"
    )
    chemins = [
        p.strip()
        for p in lancer_git(["diff", "--name-only", base_diff, "--"], racine).splitlines()
        if p.strip()
    ]
    par_domaine, suites = lire_suites(racine)

    domaines: dict[str, list[str]] = {}
    contrats: list[str] = []
    transverse: list[str] = []
    e2e_specs: dict[str, list[str]] = {}
    templates_public: list[str] = []
    templates_modifies: list[str] = []
    e2e_aides: list[str] = []
    schema: list[str] = []
    lent_domaines: set[str] = set()
    installateur: list[str] = []
    hors_table: list[str] = []

    for chemin in chemins:
        morceaux = chemin.split("/")
        if chemin.startswith("src/") and len(morceaux) >= 2:
            domaine = morceaux[1]
            if domaine == "Contrats":
                contrats.append(f"{chemin} (contrat)")
            elif domaine == "Ui":
                ajouter_raison(domaines, "Ui", f"{chemin} (interface)")
            else:
                ajouter_raison(domaines, domaine, f"{chemin} (code du domaine)")
            if domaine in DOMAINES_LENTS:
                lent_domaines.add(domaine)
            continue
        if chemin.startswith("tests/php/"):
            reste = chemin[len("tests/php/"):]
            if "/" in reste:
                domaine = reste.split("/", 1)[0]
                ajouter_raison(domaines, domaine, f"{chemin} (test du domaine)")
                if domaine in DOMAINES_LENTS:
                    lent_domaines.add(domaine)
            else:
                transverse.append(f"{chemin} (test transverse modifié)")
            continue
        if chemin.startswith("tests/contrats/"):
            contrats.append(f"{chemin} (contrat modifié)")
            continue
        if chemin.startswith("tests/e2e/"):
            if chemin.endswith((".spec.ts", ".spec.js")):
                ajouter_raison(e2e_specs, chemin, "spec e2e modifiée")
            else:
                e2e_aides.append(chemin)
            continue
        if chemin.startswith("templates/"):
            templates_public.append(f"{chemin} (gabarit touché)")
            templates_modifies.append(chemin)
            ajouter_raison(domaines, "Ui", f"{chemin} (gabarit rendu par Ui)")
            continue
        if chemin.startswith("public/assets/"):
            templates_public.append(f"{chemin} (ressource front touchée)")
            ajouter_raison(domaines, "Ui", f"{chemin} (JS/CSS de l'interface)")
            continue
        if chemin.startswith("migrations/"):
            schema.append(f"{chemin} (migration)")
            continue
        if chemin.startswith("tools/installer/"):
            ajouter_raison(domaines, "Installation", f"{chemin} (installateur)")
            installateur.append(chemin)
            lent_domaines.add("Installation")
            continue
        if chemin.startswith("tests/preuves/") or chemin.startswith("tests/echecs-connus.txt"):
            continue
        if chemin.startswith("tools/lots/"):
            continue
        hors_table.append(chemin)

    # Le flag UI de l'audit §3 vaut pour templates/ et public/assets/ (pas seulement src/Ui).
    ui_touche = bool(templates_public)
    if ui_touche:
        apercu = ", ".join(templates_public[:3])
        if len(templates_public) > 3:
            apercu += f" (+{len(templates_public) - 3})"
        transverse.append(
            f"templates/ ou public/assets/ touchés : {apercu} (EcransTest, ExtraitsLisiblesTest)"
        )

    commandes: list[dict[str, object]] = []
    lignes_phpunit: list[tuple[str, str]] = []

    for domaine in sorted(domaines):
        raisons = " ; ".join(domaines[domaine])
        if domaine in par_domaine:
            commande = f"vendor/bin/phpunit --testsuite {par_domaine[domaine]}"
        elif (racine / "tests/php" / domaine).is_dir():
            commande = f"vendor/bin/phpunit tests/php/{domaine}"
        else:
            lignes_phpunit.append((f"(aucun test PHPUnit pour {domaine})", raisons))
            continue
        commandes.append(
            {
                "genre": "phpunit",
                "commande": commande.split(),
                "affichage": commande,
                "pourquoi": raisons,
            }
        )
        lignes_phpunit.append((commande, raisons))

    if contrats:
        commande = "vendor/bin/phpunit --testsuite contrats"
        raisons = " ; ".join(sorted(set(contrats)))
        commandes.append(
            {"genre": "phpunit", "commande": commande.split(), "affichage": commande, "pourquoi": raisons}
        )
        lignes_phpunit.append((commande, raisons))

    if transverse:
        commande = "vendor/bin/phpunit --testsuite transverse"
        raisons = " ; ".join(sorted(set(transverse)))
        commandes.append(
            {"genre": "phpunit", "commande": commande.split(), "affichage": commande, "pourquoi": raisons}
        )
        lignes_phpunit.append((commande, raisons))

    if "gouvernance" in suites:
        commande = "vendor/bin/phpunit --testsuite gouvernance"
        raisons = "quarantaine datée tests/echecs-connus.txt vérifiée à chaque lot"
        commandes.append(
            {"genre": "phpunit", "commande": commande.split(), "affichage": commande, "pourquoi": raisons}
        )
        lignes_phpunit.append((commande, raisons))

    # Groupe `lent` ciblé : audit §3 pour migrations/, Installation, Securite, MiseAJour, Casse, Sauvegarde.
    fichiers_lents: list[str] = []
    raisons_lentes: list[str] = []
    for domaine in sorted(lent_domaines):
        dossier = racine / "tests/php" / domaine
        if dossier.is_dir():
            for fichier in sorted(dossier.rglob("*.php")):
                texte = fichier.read_text(encoding="utf-8", errors="ignore")
                if "Group('lent')" in texte or '@group lent' in texte:
                    relatif = str(fichier.relative_to(racine))
                    if relatif not in fichiers_lents:
                        fichiers_lents.append(relatif)
                        raisons_lentes.append(f"{domaine} (groupe lent ciblé)")
    if schema or installateur:
        for relatif in (
            "tests/php/Socle/SchemaMigrationsTest.php",
            "tests/php/Socle/InstallateurTest.php",
        ):
            if (racine / relatif).is_file() and relatif not in fichiers_lents:
                texte = (racine / relatif).read_text(encoding="utf-8", errors="ignore")
                if "Group('lent')" in texte or '@group lent' in texte:
                    fichiers_lents.append(relatif)
                    raisons_lentes.append("migrations/installateur : schéma et installateur (lent ciblé)")
    if fichiers_lents:
        commande = ["vendor/bin/phpunit", "--group", "lent", *fichiers_lents]
        affichage = " ".join(commande)
        raisons = " ; ".join(sorted(set(raisons_lentes)))
        commandes.append(
            {"genre": "phpunit", "commande": commande, "affichage": affichage, "pourquoi": raisons}
        )
        lignes_phpunit.append((affichage, raisons))

    # E2E : specs modifiées + specs UI fixes quand templates/public changent.
    if ui_touche:
        for spec in SPECS_UI_FIXES:
            if (racine / spec).is_file():
                ajouter_raison(
                    e2e_specs, spec, "templates/ ou public/assets/ touchés (audit §3 : maquettes, mobile, explorateur, cadre-v5)"
                )

    # Specs citant un data-testid touché dans un gabarit modifié.
    if templates_modifies:
        diff_gabarits = lancer_git(
            ["diff", "-U0", base_diff, "--", *templates_modifies], racine
        )
        testids: set[str] = set()
        for ligne in diff_gabarits.splitlines():
            if ligne.startswith(("+++", "---", "@@")):
                continue
            if ligne.startswith(("+", "-")):
                for m in re.finditer(r'data-testid\s*=\s*["\']([A-Za-z0-9_-]+)', ligne):
                    testids.add(m.group(1))
        if testids:
            specs = sorted((racine / "tests/e2e").glob("*.spec.ts"))
            for spec in specs:
                texte = spec.read_text(encoding="utf-8", errors="ignore")
                trouves = sorted(t for t in testids if t in texte)
                if trouves:
                    relatif = str(spec.relative_to(racine))
                    ajouter_raison(
                        e2e_specs,
                        relatif,
                        f"gabarit modifié : data-testid {', '.join(trouves[:3])} présent dans la spec",
                    )

    # Helper e2e modifié : specs qui le citent.
    if e2e_aides:
        specs = sorted((racine / "tests/e2e").glob("*.spec.ts"))
        for spec in specs:
            texte = spec.read_text(encoding="utf-8", errors="ignore")
            for aide in e2e_aides:
                if Path(aide).name in texte:
                    ajouter_raison(
                        e2e_specs,
                        str(spec.relative_to(racine)),
                        f"helper e2e modifié : {aide}",
                    )

    lignes_e2e: list[tuple[str, str]] = []
    if e2e_specs:
        specs = sorted(e2e_specs)
        affichage = "npx playwright test " + " ".join(specs)
        raisons = " ; ".join(
            f"{spec} ({', '.join(e2e_specs[spec])})" for spec in specs
        )
        commandes.append(
            {
                "genre": "e2e",
                "commande": ["npx", "playwright", "test", *specs],
                "affichage": affichage,
                "pourquoi": raisons,
            }
        )
        lignes_e2e.append((affichage, raisons))

    # Contrôle CSS orphelines (seulement si templates/public changent).
    controle_orphelines = None
    if ui_touche:
        script_orphelines = racine / "tools/ui/classes-orphelines.py"
        if script_orphelines.is_file():
            controle_orphelines = script_orphelines

    # Affichage du choix
    db = os.environ.get("DB_NAME", "") or "gedv2_test"
    print(f"Base git : {libelle_base}")
    print(f"Base de test PHPUnit : {db} (défaut gedv2_test, phpunit.xml ne force plus DB_NAME)")
    print(f"Chemins modifiés : {len(chemins)}")
    for chemin in chemins:
        print(f"  - {chemin}")
    print("Choix PHPUnit :")
    if not lignes_phpunit:
        print("  (aucun)")
    for commande, pourquoi in lignes_phpunit:
        print(f"  - {commande}")
        print(f"      pourquoi : {pourquoi}")
    print("Choix e2e :")
    if not lignes_e2e:
        print("  (aucune spec impactée)")
    for commande, pourquoi in lignes_e2e:
        print(f"  - GED_PORT_TESTS=8948 {commande}")
        print(f"      pourquoi : {pourquoi}")
    print("Contrôles :")
    if controle_orphelines:
        print("  - tools/ui/classes-orphelines.py (pas de hausse par rapport à la base)")
        print("      pourquoi : templates/ ou public/assets/ touchés")
    else:
        print("  (aucun contrôle hors PHPUnit/e2e)")
    if schema:
        print(f"  - migrations touchées : {', '.join(schema)}")
    if installateur:
        print(f"  - installateur touché : {', '.join(installateur)}")
    if hors_table:
        print("  - hors table de l'audit §3 (aucun test sélectionné) : " + ", ".join(hors_table))

    if mode_plan:
        return 0

    echecs = 0
    for commande in commandes:
        genre = commande["genre"]
        args = list(commande["commande"])
        env = os.environ.copy()
        if genre == "phpunit":
            db_courante = env.get("DB_NAME", "")
            if db_courante == "":
                db_courante = "gedv2_test"
            if db_courante != "gedv2_test" and not db_courante.startswith("gedv2_test_"):
                print(f"ATTENTION : DB_NAME={db_courante} refusé pour les tests, repli sur gedv2_test")
                db_courante = "gedv2_test"
            env["DB_NAME"] = db_courante
            env["APP_ENV"] = "test"
            junit = tempfile.mktemp(prefix="kged-phpunit-", suffix=".xml")
            args = args + ["--log-junit", junit]
            print(f"\n$ DB_NAME={db_courante} APP_ENV=test {commande['affichage']}")
        else:
            if env.get("GED_PORT_TESTS") in (None, "", "8871", "8948"):
                env["GED_PORT_TESTS"] = str(port_libre())
            if env.get("GED_PORT_BUDGETS") in (None, "", "8872", "8949"):
                env["GED_PORT_BUDGETS"] = str(port_libre())
            junit_e2e = tempfile.mktemp(prefix="kged-e2e-", suffix=".xml")
            env["PLAYWRIGHT_JUNIT_OUTPUT_NAME"] = junit_e2e
            args = args + ["--reporter=line,junit"]
            junit = junit_e2e
            print(
                f"\n$ GED_PORT_TESTS={env['GED_PORT_TESTS']} "
                f"GED_PORT_BUDGETS={env['GED_PORT_BUDGETS']} {commande['affichage']}"
            )
        resultat = subprocess.run(args, cwd=racine, env=env)
        if resultat.returncode != 0:
            nouveaux = echecs_nouveaux(junit, quarantaine_de_main(racine))
            if nouveaux is not None and not nouveaux:
                print(f"ÉCHECS EN QUARANTAINE SEULEMENT (non bloquant, même règle que le train) : {commande['affichage']}")
            else:
                echecs += 1
                print(f"ÉCHEC (code {resultat.returncode}) : {commande['affichage']}")
                for nom in (nouveaux or []):
                    print(f"  échec nouveau : {nom}")

    if controle_orphelines:
        actuel = compter_orphelines(racine, controle_orphelines)
        base_n = compter_orphelines_base(racine, controle_orphelines, base_diff)
        print(
            f"\n$ python3 tools/ui/classes-orphelines.py . -> {actuel} classe(s) sans définition "
            f"(base : {base_n if base_n is not None else 'inconnue'})"
        )
        if base_n is None or actuel > base_n:
            echecs += 1
            print("ÉCHEC : les classes CSS sans définition augmentent par rapport à la base")

    print(f"\nRésultat tests-cibles : {len(commandes)} commande(s), {echecs} échec(s)")
    return 1 if echecs else 0


if __name__ == "__main__":
    raise SystemExit(main())
