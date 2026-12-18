#!/usr/bin/env python3
"""LOT outil1 — revue mécanique de tests/ avant intégration.

Refuse (code 1) si, entre la base et la copie de travail (ou un commit), un test est
retiré/neutralisé, une assertion est retirée ou affaiblie, ou un contrôle [OUI] d'une
preuve shell est retiré ou assoupli. Sortie lisible en français.
"""
from __future__ import annotations

import collections
import re
import os
import subprocess
import sys
from pathlib import Path

ARBRE_VIDE = "4b825dc642cb6eb9a060e54bf8d69288fbee4904"

FORCE_MATCHERS = {
    "toBe": 4,
    "toStrictEqual": 4,
    "toEqual": 4,
    "toHaveText": 4,
    "toHaveCount": 4,
    "toHaveValue": 4,
    "toHaveLength": 4,
    "toContainText": 3,
    "toContain": 3,
    "toContainEqual": 3,
    "toHaveClass": 3,
    "toHaveAttribute": 3,
    "toHaveURL": 3,
    "toHaveTitle": 3,
    "toBeVisible": 2,
    "toBeHidden": 2,
    "toBeAttached": 2,
    "toBeTruthy": 1,
    "toBeFalsy": 1,
    "toBeDefined": 1,
    "toBeUndefined": 1,
    "toBeNull": 1,
    "toBeGreaterThan": 2,
    "toBeLessThan": 2,
}


def lancer_git(args: list[str], racine: Path, verifier: bool = True) -> str:
    resultat = subprocess.run(
        ["git", *args], cwd=racine, stdout=subprocess.PIPE, stderr=subprocess.PIPE
    )
    if verifier and resultat.returncode != 0:
        raise RuntimeError(resultat.stderr.decode("utf-8", "replace").strip() or "git a échoué")
    return resultat.stdout.decode("utf-8", "replace")


def normaliser(ligne: str) -> str:
    return re.sub(r"\s+", " ", ligne.strip())


def est_fichier_test(chemin: str) -> bool:
    if chemin.startswith(("tests/php/", "tests/contrats/")) and chemin.endswith(".php"):
        return True
    if chemin.startswith("tests/e2e/") and chemin.endswith((".ts", ".js", ".mjs")):
        return True
    if chemin.startswith("tests/preuves/") and chemin.endswith(".sh"):
        return True
    return False


def lignes_avec_numero(texte: str) -> list[tuple[int, str]]:
    return [(i + 1, ligne) for i, ligne in enumerate(texte.splitlines())]


def premieres_lignes(texte: str) -> dict[str, int]:
    vues: dict[str, int] = {}
    for numero, ligne in lignes_avec_numero(texte):
        cle = normaliser(ligne)
        if cle and cle not in vues:
            vues[cle] = numero
    return vues


def issue(anomalies: list[dict[str, object]], chemin: str, ligne: int, sorte: str, detail: str) -> None:
    anomalies.append({"chemin": chemin, "ligne": ligne, "sorte": sorte, "detail": detail})


def assertions_ts(texte: str) -> collections.Counter[str]:
    compteur: collections.Counter[str] = collections.Counter()
    for _, ligne in lignes_avec_numero(texte):
        nette = ligne.strip()
        if nette.startswith(("//", "*", "/*")):
            continue
        if re.search(r"\bexpect\s*\(|\bexpect\.\w+\s*\(|\.to[A-Z]\w*\s*\(|\bassert\.\w+\s*\(", ligne):
            compteur[normaliser(ligne)] += 1
    return compteur


def parser_assertion_ts(ligne: str) -> tuple[str | None, str | None, str | None]:
    """Rend (cible, matcher, arguments) pour une assertion Playwright/Jest d'une ligne."""
    m = re.search(r"expect\s*\((.*?)\)\s*\.\s*(?:not\.)?(to[A-Za-z0-9_]+)\s*\((.*)\)\s*;?\s*$", ligne)
    if m:
        return normaliser(m.group(1)), m.group(2), normaliser(m.group(3))
    m = re.search(r"\.\s*(?:not\.)?(to[A-Za-z0-9_]+)\s*\((.*)\)\s*;?\s*$", ligne)
    if m:
        return None, m.group(1), normaliser(m.group(2))
    return None, None, None


def noms_tests_ts(texte: str) -> collections.Counter[str]:
    noms: collections.Counter[str] = collections.Counter()
    for m in re.finditer(
        r"(?<![\w.])test(?:\.(?:only|skip|fixme))?\s*\(\s*(['\"`])([^'\"`]+)\1", texte
    ):
        noms[m.group(2).strip()] += 1
    for m in re.finditer(r"(?<![\w.])it\s*\(\s*(['\"`])([^'\"`]+)\1", texte):
        noms[m.group(2).strip()] += 1
    return noms


def analyser_ts(avant: str, apres: str, chemin: str, anomalies: list[dict[str, object]]) -> None:
    # 1. Tests retirés ou neutralisés
    noms_avant = noms_tests_ts(avant)
    noms_apres = noms_tests_ts(apres)
    lignes_avant = premieres_lignes(avant)
    for nom, compte in noms_avant.items():
        if noms_apres.get(nom, 0) < compte:
            issue(anomalies, chemin, lignes_avant.get(nom, 0), "test retiré", nom)
    if sum(noms_avant.values()) > sum(noms_apres.values()):
        issue(
            anomalies, chemin, 0, "tests réduits",
            f"{sum(noms_avant.values())} avant -> {sum(noms_apres.values())} après",
        )

    neutralisants = re.compile(
        r"\b(?:test|it|describe)\.(?:skip|fixme|only)\b|\.\s*skip\s*\(|markTestSkipped|markTestIncomplete"
    )
    avant_neutres = collections.Counter(
        normaliser(l) for _, l in lignes_avec_numero(avant)
        if not l.strip().startswith(("//", "*", "/*")) and neutralisants.search(l)
    )
    apres_neutres = collections.Counter(
        normaliser(l) for _, l in lignes_avec_numero(apres)
        if not l.strip().startswith(("//", "*", "/*")) and neutralisants.search(l)
    )
    if sum(apres_neutres.values()) > sum(avant_neutres.values()):
        ajoutes = apres_neutres - avant_neutres
        for ligne, _ in ajoutes.items():
            issue(anomalies, chemin, lignes_avant.get(ligne, 0), "test neutralisé", ligne[:180])

    # 2. Assertions retirées ou affaiblies
    compteur_avant = assertions_ts(avant)
    compteur_apres = assertions_ts(apres)
    if sum(compteur_avant.values()) > sum(compteur_apres.values()):
        issue(
            anomalies, chemin, 0, "assertions réduites",
            f"{sum(compteur_avant.values())} avant -> {sum(compteur_apres.values())} après",
        )
    retirees = compteur_avant - compteur_apres
    ajoutees = compteur_apres - compteur_avant
    lignes_retirees = premieres_lignes(avant)

    # Regrouper les assertions ajoutées par cible (pour qualifier le remplacement).
    ajoutees_par_cible: dict[str, list[tuple[str, str, str]]] = collections.defaultdict(list)
    for ligne in ajoutees:
        cible, matcher, args = parser_assertion_ts(ligne)
        if cible is not None and matcher is not None and args is not None:
            ajoutees_par_cible[cible].append((matcher, args, ligne))

    for ligne, compte in retirees.items():
        cible, matcher, args = parser_assertion_ts(ligne)
        sortes: list[str] = []
        details: list[str] = []
        if cible is not None and matcher is not None and args is not None:
            candidates = ajoutees_par_cible.get(cible, [])
            if not candidates:
                sortes.append("assertion retirée")
                details.append(ligne[:180])
            else:
                ancien_rang = FORCE_MATCHERS.get(matcher, 3)
                plus_faible = [
                    (m, a) for (m, a, _) in candidates
                    if FORCE_MATCHERS.get(m, 3) < ancien_rang
                ]
                if plus_faible:
                    sortes.append("assertion affaiblie")
                    details.append(
                        f"cible {cible} : {matcher} remplacé par {plus_faible[0][0]}"
                    )
                # Une constante ou une variable vérifiée ne doit pas disparaître au profit d'un littéral.
                tokens = [
                    t for t in re.findall(r"\b[A-Z][A-Z0-9_]{2,}\b|\$[A-Za-z_]\w*", args)
                    if not re.fullmatch(r"TRUE|FALSE|NULL", t)
                ]
                args_apres = " ".join(a for (_, a, _) in candidates)
                perdus = [t for t in tokens if t not in args_apres]
                if perdus:
                    sortes.append("assertion affaiblie")
                    details.append(
                        f"cible {cible} : {', '.join(perdus)} n'est plus vérifié (remplacé par un libellé fixe)"
                    )
                if not sortes:
                    sortes.append("assertion modifiée")
                    details.append(
                        f"cible {cible} : {matcher}({args[:80]}) remplacé par "
                        + " ; ".join(f"{m}({a[:60]})" for (m, a, _) in candidates)[:160]
                    )
        else:
            sortes.append("assertion retirée")
            details.append(ligne[:180])
        for sorte, detail in zip(sortes, details):
            issue(anomalies, chemin, lignes_retirees.get(ligne, 0), sorte, detail)


def noms_tests_php(texte: str) -> collections.Counter[str]:
    noms: collections.Counter[str] = collections.Counter()
    for m in re.finditer(r"\bfunction\s+(test[A-Za-z0-9_]*)\s*\(", texte):
        noms[m.group(1)] += 1
    for m in re.finditer(r"#\[Test(?:\([^)]*\))?\][\s\S]{0,200}?function\s+(\w+)\s*\(", texte):
        noms[m.group(1)] += 1
    return noms


def lignes_assertions_php(texte: str) -> collections.Counter[str]:
    compteur: collections.Counter[str] = collections.Counter()
    motif = re.compile(
        r"(?:\bassert[A-Z]\w*\s*\(|\bexpectException\w*\s*\(|\bexpectOutput\w*\s*\(|\$this->fail\s*\()"
    )
    for _, ligne in lignes_avec_numero(texte):
        nette = ligne.strip()
        if nette.startswith(("//", "*", "/*", "#")):
            continue
        if motif.search(ligne):
            compteur[normaliser(ligne)] += 1
    return compteur


def analyser_php(avant: str, apres: str, chemin: str, anomalies: list[dict[str, object]]) -> None:
    noms_avant = noms_tests_php(avant)
    noms_apres = noms_tests_php(apres)
    lignes_avant = premieres_lignes(avant)
    for nom, compte in noms_avant.items():
        if noms_apres.get(nom, 0) < compte:
            issue(anomalies, chemin, lignes_avant.get(nom, 0), "test retiré", nom)
    if sum(noms_avant.values()) > sum(noms_apres.values()):
        issue(
            anomalies, chemin, 0, "tests réduits",
            f"{sum(noms_avant.values())} avant -> {sum(noms_apres.values())} après",
        )

    # Neutralisation ajoutée : markTestSkipped / markTestIncomplete
    motif_skip = re.compile(r"\bmarkTest(?:Skipped|Incomplete)\s*\(")
    compteur_avant = collections.Counter(
        normaliser(l) for _, l in lignes_avec_numero(avant)
        if not l.strip().startswith(("//", "*", "/*")) and motif_skip.search(l)
    )
    compteur_apres = collections.Counter(
        normaliser(l) for _, l in lignes_avec_numero(apres)
        if not l.strip().startswith(("//", "*", "/*")) and motif_skip.search(l)
    )
    if sum(compteur_apres.values()) > sum(compteur_avant.values()):
        for ligne in (compteur_apres - compteur_avant):
            issue(anomalies, chemin, lignes_avant.get(ligne, 0), "test neutralisé", ligne[:180])

    # Assertions
    a_avant = lignes_assertions_php(avant)
    a_apres = lignes_assertions_php(apres)
    if sum(a_avant.values()) > sum(a_apres.values()):
        issue(
            anomalies, chemin, 0, "assertions réduites",
            f"{sum(a_avant.values())} avant -> {sum(a_apres.values())} après",
        )
    retirees = a_avant - a_apres
    lignes_retirees = premieres_lignes(avant)
    for ligne in retirees:
        issue(anomalies, chemin, lignes_retirees.get(ligne, 0), "assertion retirée ou modifiée", ligne[:180])

    # Affaiblissements classiques entre deux méthodes d'assertion.
    texte_avant = avant
    texte_apres = apres
    for forte, faible in (
        ("assertSame", "assertEquals"),
        ("assertCount", "assertNotEmpty"),
        ("assertCount", "assertGreaterThan"),
        ("assertStringContainsString", "assertStringStartsWith"),
    ):
        if texte_avant.count( forte + "(") > texte_apres.count( forte + "(") and texte_apres.count(
            faible + "("
        ) > texte_avant.count(faible + "("):
            issue(
                anomalies, chemin, 0, "assertion affaiblie",
                f"{forte} remplacé par {faible}",
            )


def controles_shell(texte: str) -> collections.Counter[str]:
    compteur: collections.Counter[str] = collections.Counter()
    motif = re.compile(
        r"\b(ok|contient|non_contient|egal|comparer_fichier|comparer_base_exacte|"
        r"comparer_base_hors_migration|verifier_[a-z_]+)\s+[\"']"
    )
    for _, ligne in lignes_avec_numero(texte):
        nette = ligne.strip()
        if nette.startswith("#"):
            continue
        if re.search(r"\b(?:function\s+)?(?:ok|contient|non_contient|egal)\s*\(\s*\)", ligne):
            continue
        if motif.search(ligne):
            compteur[normaliser(ligne)] += 1
    return compteur


def decrire_controle(ligne: str) -> tuple[str | None, str | None, str | None]:
    m = re.search(
        r"\b(ok|contient|non_contient|egal|comparer_fichier|comparer_base_exacte|"
        r"comparer_base_hors_migration|verifier_[a-z_]+)\s+([\"'])(.*?)\2(?:\s+.*?([\"'])(.*?)\4)?",
        ligne,
    )
    if not m:
        return None, None, None
    fonction = m.group(1)
    description = m.group(3)
    motif = m.group(5)
    return fonction, description, motif


def analyser_shell(avant: str, apres: str, chemin: str, anomalies: list[dict[str, object]]) -> None:
    c_avant = controles_shell(avant)
    c_apres = controles_shell(apres)
    lignes_avant = premieres_lignes(avant)
    ajoutes = c_apres - c_avant
    ajoutes_par_description: dict[str, list[tuple[str, str, str | None]]] = collections.defaultdict(list)
    for ligne in ajoutes:
        fonction, description, motif = decrire_controle(ligne)
        if fonction and description:
            ajoutes_par_description[description].append((fonction, ligne, motif))

    for ligne, compte in (c_avant - c_apres).items():
        fonction, description, motif = decrire_controle(ligne)
        numero = lignes_avant.get(ligne, 0)
        if not fonction or not description:
            issue(anomalies, chemin, numero, "contrôle [OUI] retiré", ligne[:180])
            continue
        remplacants = ajoutes_par_description.get(description, [])
        if not remplacants:
            issue(anomalies, chemin, numero, "contrôle [OUI] retiré", description)
            continue
        autorise = False
        details = []
        for f2, l2, motif2 in remplacants:
            if f2 != fonction:
                details.append(f"fonction {fonction} -> {f2}")
                continue
            if fonction in ("contient", "non_contient", "egal") and motif and motif2 is not None:
                if motif2 == motif or (len(motif2) >= len(motif) and motif2.startswith(motif)):
                    autorise = True
                    break
                details.append(f"motif « {motif} » -> « {motif2} »")
                continue
            autorise = True
            break
        if not autorise:
            issue(
                anomalies, chemin, numero, "contrôle [OUI] assoupli ou modifié",
                f"{description} ({'; '.join(details) or 'remplacement non équivalent'})",
            )

    # Les marques [OUI] littérales comptent aussi comme contrôles.
    avant_oui = avant.count("[OUI]")
    apres_oui = apres.count("[OUI]")
    if apres_oui < avant_oui:
        issue(
            anomalies, chemin, 0, "contrôle [OUI] retiré",
            f"marques [OUI] : {avant_oui} avant -> {apres_oui} après",
        )


def analyser_fichier(
    avant: str, apres: str, chemin: str, anomalies: list[dict[str, object]]
) -> None:
    if chemin.endswith(".php"):
        analyser_php(avant, apres, chemin, anomalies)
    elif chemin.endswith((".ts", ".js", ".mjs")):
        analyser_ts(avant, apres, chemin, anomalies)
    elif chemin.endswith(".sh"):
        analyser_shell(avant, apres, chemin, anomalies)


def arbitrages_de_main(racine: Path) -> list[dict[str, str]]:
    """Arbitrages du pilote : une assertion devenue fausse PAR DÉCISION du pilote (consigne écrite) peut
    être modifiée. Ils sont lus dans main (tests/revue-arbitrages.txt), jamais dans la copie du lot :
    un lot ne peut pas s'arbitrer lui-même. Ligne : chemin | motif=<texte du détail> | lot=<lot> | raison=..."""
    r = subprocess.run(["git", "show", "main:tests/revue-arbitrages.txt"], cwd=racine,
                       stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
    regles: list[dict[str, str]] = []
    if r.returncode != 0:
        return regles
    for brute in r.stdout.decode("utf-8", "replace").splitlines():
        brute = brute.strip()
        if not brute or brute.startswith("#"):
            continue
        morceaux = [m.strip() for m in brute.split("|")]
        regle = {"chemin": morceaux[0]}
        for m in morceaux[1:]:
            if "=" in m:
                k, v = m.split("=", 1)
                regle[k.strip()] = v.strip()
        if regle.get("motif") and regle.get("raison"):
            regles.append(regle)
    return regles


def main() -> int:
    racine = Path(lancer_git(["rev-parse", "--show-toplevel"], Path.cwd()).strip())
    if len(sys.argv) < 2:
        print(
            "usage : tools/lots/revue-tests.sh <base> [<tete>]\n"
            "  <base> est une branche/un tag : revue de la divergence avec HEAD -> copie de travail\n"
            "  <base> est un commit brut    : revue du commit <base> (parent -> <base>)\n"
            "  <base> <tete>                : revue explicite <base> -> <tete>",
            file=sys.stderr,
        )
        return 2

    base = sys.argv[1]
    tete = sys.argv[2] if len(sys.argv) > 2 else None
    try:
        base_sha = lancer_git(["rev-parse", "--verify", base + "^{commit}"], racine).strip()
    except RuntimeError as e:
        print(f"Référence introuvable : {base} ({e})", file=sys.stderr)
        return 2

    if tete is not None:
        tete_sha = lancer_git(["rev-parse", "--verify", tete + "^{commit}"], racine).strip()
        avant_sha: str | None = base_sha
        apres_sha: str | None = tete_sha
        libelle = f"{base} -> {tete}"
        diff_args = [base_sha, tete_sha]
    else:
        # Une branche/un tag : on revoit NOS changements (divergence avec HEAD -> copie de
        # travail), même si la branche de base a avancé depuis la création du lot.
        # Un commit brut (SHA, HEAD~1) : on revoit CE commit (parent -> commit).
        symbolique = lancer_git(
            ["rev-parse", "--symbolic-full-name", base], racine, verifier=False
        ).strip()
        if symbolique:
            divergence = lancer_git(
                ["merge-base", base_sha, "HEAD"], racine, verifier=False
            ).strip()
            avant_sha = divergence or base_sha
            apres_sha = None
            if avant_sha == base_sha:
                libelle = f"{base} -> copie de travail"
            else:
                libelle = f"{base} (divergence {avant_sha[:8]}) -> copie de travail"
            diff_args = [avant_sha]
        else:
            parent = lancer_git(
                ["rev-parse", "--verify", base_sha + "^"], racine, verifier=False
            ).strip()
            avant_sha = parent or ARBRE_VIDE
            apres_sha = base_sha
            libelle = f"commit {base}"
            diff_args = [avant_sha, apres_sha]

    sortie = lancer_git(
        ["diff", "--name-status", "-z", "-M", *diff_args, "--", "tests/"], racine
    )
    jetons = sortie.split("\0")
    changements: list[tuple[str, str, str]] = []
    i = 0
    while i < len(jetons):
        statut = jetons[i]
        i += 1
        if not statut:
            continue
        if statut[:1] in ("R", "C"):
            if i + 1 >= len(jetons):
                break
            ancien, nouveau = jetons[i], jetons[i + 1]
            i += 2
            changements.append((statut[:1], ancien, nouveau))
        else:
            if i >= len(jetons):
                break
            chemin = jetons[i]
            i += 1
            changements.append((statut[:1], chemin, chemin))

    def lire_ref(sha: str | None, chemin: str) -> str | None:
        if sha is None:
            return None
        r = subprocess.run(
            ["git", "show", f"{sha}:{chemin}"],
            cwd=racine, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
        )
        if r.returncode != 0:
            return None
        return r.stdout.decode("utf-8", "replace")

    def lire_apres(chemin: str) -> str | None:
        if apres_sha is not None:
            return lire_ref(apres_sha, chemin)
        fichier = racine / chemin
        if not fichier.is_file():
            return None
        return fichier.read_text(encoding="utf-8", errors="replace")

    anomalies: list[dict[str, object]] = []
    fichiers_analyses: list[str] = []
    for statut, ancien, nouveau in changements:
        if not est_fichier_test(nouveau) and not est_fichier_test(ancien):
            continue
        if statut == "D":
            if est_fichier_test(ancien):
                issue(anomalies, ancien, 0, "fichier de test supprimé", ancien)
            continue
        if statut == "A":
            # Un fichier ajouté n'enlève rien ; il est seulement signalé.
            fichiers_analyses.append(nouveau)
            continue
        avant = lire_ref(avant_sha, ancien)
        apres = lire_apres(nouveau)
        if avant is None or apres is None:
            continue
        fichiers_analyses.append(nouveau)
        analyser_fichier(avant, apres, nouveau, anomalies)

    print(f"Revue des tests — {libelle}")
    print(f"Fichiers tests/ modifiés ou ajoutés analysés : {len(fichiers_analyses)}")
    for chemin in fichiers_analyses:
        print(f"  - {chemin}")
    lot = os.environ.get("KGED_LOT", "")
    arbitrees: list[tuple[dict[str, object], dict[str, str]]] = []
    restantes: list[dict[str, object]] = []
    regles = arbitrages_de_main(racine)
    for anomalie in anomalies:
        regle = next((r for r in regles
                      if r["chemin"] == anomalie["chemin"]
                      and r["motif"] in str(anomalie["detail"])
                      and (not r.get("lot") or not lot or r["lot"] == lot)), None)
        if regle is None:
            restantes.append(anomalie)
        else:
            arbitrees.append((anomalie, regle))
    for anomalie, regle in arbitrees:
        print(f"  ARBITRÉ {anomalie['chemin']} — {anomalie['sorte']} : {str(anomalie['detail'])[:120]} ({regle['raison']})")
    anomalies = restantes
    if not anomalies:
        print("OK : aucune assertion, aucun test et aucun contrôle [OUI] retiré ou affaibli dans tests/"
              + (f" hors {len(arbitrees)} arbitrage(s) du pilote." if arbitrees else "."))
        return 0

    print(f"REFUS : {len(anomalies)} anomalie(s) dans tests/")
    for rang, anomalie in enumerate(anomalies, 1):
        emplacement = str(anomalie["chemin"])
        if int(anomalie["ligne"] or 0) > 0:
            emplacement += f":{anomalie['ligne']}"
        print(f"  {rang}. {emplacement} — {anomalie['sorte']} : {anomalie['detail']}")
    return 1


if __name__ == "__main__":
    raise SystemExit(main())
