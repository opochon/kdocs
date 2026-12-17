#!/usr/bin/env bash
# À la sortie de l'agent : le lanceur appelle ce script (l'agent ne juge jamais son propre lot).
#
#   sortie-agent.sh <lot> <objectif> <etat.md> [--racine DIR] [--base main]
#
# 1. « FAIT <lot> » reconnu où qu'il soit dans une ligne de l'état ; sans lui : INACHEVE.
# 2. FAIT sans le journal annoncé par la ligne « JOURNAL-PREUVE: » de l'objectif : INACHEVE.
# 3. Preuve (preuve.sh) passée par la file de porte : PREUVE_VERTE <sha> ou PREUVE_ROUGE <sha>.
#    Un commit déjà jugé vert ne se rejoue pas.
# 4. Vert : lot ordinaire -> ACCEPTE ; porte client (ligne « Porte client : oui » de l'objectif)
#    -> CONTRE_EXPERTISE, en attente du verdict OUI lié au sha.
# 5. Rouge ou inachevé : relances_commit + 1 ; au-delà de 2 relances sur le même commit -> BLOQUE
#    et une ligne dans ESCALADE.md.
# Codes : 0 vert (accepté) ; 10 à relancer (cause sur la dernière ligne) ; 11 BLOQUE.
set -uo pipefail
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/conducteur-lib.sh"
export KGED_ECRIVAIN="lanceur"

lot="${1:-}"; obj="${2:-}"; etatmd="${3:-}"; shift 3 || true
racine=""; base="main"
while [[ $# -gt 0 ]]; do
    case "$1" in --racine) racine="$2"; shift 2 ;; --base) base="$2"; shift 2 ;; *) exit 2 ;; esac
done
kg_lot_valide "$lot" || { echo "usage : sortie-agent.sh <lot> <objectif> <etat.md> [--racine D] [--base B]" >&2; exit 2; }
racine="${racine:-$KGED_LOTS/$lot}"
ETAT="$KGED_OUTILS/etat.sh"
# L'objectif est gardé (le conducteur y lit PRIORITAIRE / Bloque / Porte client).
if [[ -f "$obj" ]]; then mkdir -p "$KGED_LOTS/objectifs"; cp -f "$obj" "$KGED_LOTS/objectifs/$lot.txt" 2>/dev/null || true; fi

# Agent sorti sans FAIT mais avec du travail en cours dans des fichiers suivis : on le commite sous
# « wip non vérifié » (rien n'est perdu), jamais avec git add -A.
if ! kg_fait_reconnu "$lot" "$etatmd" && [[ -n "$(git -C "$racine" status --porcelain --untracked-files=no 2>/dev/null)" ]]; then
    git -C "$racine" add -u && git -C "$racine" -c user.name="conducteur K-GED" -c user.email="conducteur@k-ged.invalid" \
        commit -q -m "wip non vérifié: travail en cours à la sortie de l'agent" || true
fi

sha="$(git -C "$racine" rev-parse HEAD 2>/dev/null || echo -)"
relances="$("$ETAT" --lire "$lot" relances_commit 2>/dev/null || echo 0)"; relances="${relances:-0}"
[[ "$("$ETAT" --lire "$lot" commit 2>/dev/null)" == "$sha" ]] || relances=0

doit_relancer() { # doit_relancer <etat> <cause>
    local etat="$1" cause="$2"
    relances=$((relances + 1))
    if (( relances > 2 )); then
        "$ETAT" "$lot" BLOQUE "commit=$sha" "relances_commit=$relances" "cause=$cause" || true
        kg_escalade "$lot" "BLOQUE sur $sha après 2 relances : $cause"
        kg_journal "$lot" "$sha" "sortie" "-" "-" "BLOQUE" "$cause"
        echo "BLOQUE $lot $sha : $cause"
        exit 11
    fi
    "$ETAT" "$lot" "$etat" "commit=$sha" "relances_commit=$relances" "cause=$cause" || true
    kg_journal "$lot" "$sha" "sortie" "-" "-" "$etat" "$cause"
    echo "$etat $sha : $cause"
    exit 10
}

# Déjà jugé vert sur ce commit ?
if [[ "$("$ETAT" --lire "$lot" commit 2>/dev/null)" == "$sha" ]]; then
    e="$("$ETAT" --lire "$lot" etat 2>/dev/null)"
    case "$e" in PREUVE_VERTE|ACCEPTE|CONTRE_EXPERTISE|DANS_LE_TRAIN|FUSIONNE)
        echo "commit $sha déjà jugé vert ($e) : pas de rejeu"; exit 0 ;; esac
fi

# Les états enchaînent EN_COURS -> verdict : on s'assure d'être EN_COURS.
courant="$("$ETAT" --lire "$lot" etat 2>/dev/null || true)"
if [[ "$courant" != "EN_COURS" ]]; then
    "$ETAT" "$lot" EN_COURS "commit=$sha" "depot=$racine" || true
fi

if ! kg_fait_reconnu "$lot" "$etatmd"; then
    doit_relancer INACHEVE "l'agent est sorti sans ligne « FAIT $lot »"
fi
jp="$(grep -oP '^JOURNAL-PREUVE:\s*\K\S+' "$obj" 2>/dev/null | head -1 || true)"
if [[ -n "$jp" && ! -s "$jp" ]]; then
    doit_relancer INACHEVE "FAIT sans journal de preuve $jp"
fi

porte_client=false
grep -Eiq '^[[:space:]]*Porte client[[:space:]]*:[[:space:]]*(oui|vrai|true)' "$obj" 2>/dev/null && porte_client=true

t0=$SECONDS
sortie="$(mktemp)"
"$KGED_OUTILS/porte.sh" exec "$lot" preuve --objectif "$obj" -- \
    "$KGED_OUTILS/preuve.sh" "$lot" --racine "$racine" --base "$base" > "$sortie" 2>&1
code=$?
derniere="$(grep -E '^PREUVE_(VERTE|ROUGE) ' "$sortie" | tail -1)"
rm -f "$sortie"
if [[ $code -eq 0 && "$derniere" == PREUVE_VERTE* ]]; then
    "$ETAT" "$lot" PREUVE_VERTE "commit=$sha" "depot=$racine" "porte_client=$porte_client" \
        "preuve.resultat=vert" "preuve.base_test=gedv2_test_$(printf '%s' "$lot" | tr '[:upper:]-' '[:lower:]_')" \
        "preuve.journal=$KGED_LOTS/preuve-$lot.log" "relances_commit=0" || exit 12
    kg_journal "$lot" "$sha" "sortie" "$((SECONDS - t0))" "-" "PREUVE_VERTE" ""
    if [[ "$porte_client" == true ]]; then
        "$ETAT" "$lot" CONTRE_EXPERTISE || true
        echo "PREUVE_VERTE $sha : porte client, contre-expertise attendue"
    else
        "$ETAT" "$lot" ACCEPTE || true
        echo "PREUVE_VERTE $sha : accepté"
    fi
    exit 0
fi
cause="${derniere#*: }"; [[ -n "$derniere" ]] || cause="preuve sans verdict (code $code)"
"$ETAT" "$lot" PREUVE_ROUGE "commit=$sha" "depot=$racine" "preuve.resultat=rouge" "preuve.journal=$KGED_LOTS/preuve-$lot.log" || true
doit_relancer PREUVE_ROUGE "$cause"
