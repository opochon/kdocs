#!/usr/bin/env bash
# File de porte : une demande = un ticket JSON dans $KGED_FILE ; 2 places ; relue toutes les 3 s.
#
#   porte.sh exec <lot> <genre> [--prio N] [--bloque N] [--objectif FICHIER] -- commande args...
#       dépose le ticket, attend son tour, tient une place pendant la commande, rend le code
#       de la commande. Le temps d'attente est écrit dans le journal.
#   porte.sh liste        tickets en attente, dans l'ordre de service
#
# Priorité : 0 = trains et lots PRIORITAIRES (ligne « PRIORITAIRE » de l'objectif) ;
#            1 = lot dont l'objectif a une ligne « Bloque : a, b » (plus il bloque, plus tôt) ;
#            2 = ordre d'arrivée.
# Ordre de service : (priorité, -nombre bloqué, arrivée).
# Places : deux verrous flock ($KGED_FILE/places/place-1|2.lock) ; la place est rendue par le
# système même si le processus meurt, un ticket orphelin est écarté (pid mort).
set -uo pipefail
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/conducteur-lib.sh"

POLL="${KGED_PORTE_POLL:-3}"
PLACES="${KGED_PORTE_PLACES:-2}"
mkdir -p "$KGED_FILE/places"

# Tri des tickets en attente : « nom<TAB>prio<TAB>bloque<TAB>arrivee<TAB>pid » dans l'ordre de service.
ordre() {
    python3 - "$KGED_FILE" <<'PY'
import json, os, sys
d = sys.argv[1]
rows = []
for n in os.listdir(d):
    if not n.endswith(".ticket"):
        continue
    try:
        t = json.load(open(os.path.join(d, n)))
    except Exception:
        continue
    try:
        os.kill(int(t["pid"]), 0)
    except ProcessLookupError:
        os.replace(os.path.join(d, n), os.path.join(d, n[:-7] + ".orphelin"))  # jamais supprimé
        continue
    except Exception:
        pass
    rows.append((int(t["prio"]), -int(t["bloque"]), int(t["arrivee"]), n, t))
rows.sort(key=lambda r: r[:4])
for p, b, a, n, t in rows:
    print(f"{n}\t{p}\t{-b}\t{a}\t{t['pid']}\t{t['lot']}\t{t['genre']}")
PY
}

# Calcule priorité et nombre bloqué depuis l'objectif.
lire_objectif() {
    local f="$1"
    prio_obj=2; bloque_obj=0
    [[ -n "$f" && -f "$f" ]] || return 0
    if grep -Eiq '^[[:space:]]*(PRIORITAIRE|LOT PRIORITAIRE)\b' "$f"; then prio_obj=0; return 0; fi
    local ligne
    ligne="$(grep -Ei -m1 '^[[:space:]]*Bloque[[:space:]]*:' "$f" || true)"
    if [[ -n "$ligne" ]]; then
        bloque_obj="$(printf '%s' "${ligne#*:}" | tr ',;' '\n\n' | sed 's/^[[:space:]]*//;s/[[:space:]]*$//' | grep -c . || true)"
        (( bloque_obj > 0 )) && prio_obj=1
    fi
}

cmd_exec() {
    local lot="$1" genre="$2"; shift 2
    local prio="" bloque="" objectif=""
    while [[ $# -gt 0 && "$1" != "--" ]]; do
        case "$1" in
            --prio) prio="$2"; shift 2 ;;
            --bloque) bloque="$2"; shift 2 ;;
            --objectif) objectif="$2"; shift 2 ;;
            *) echo "option inconnue $1" >&2; exit 2 ;;
        esac
    done
    [[ "${1:-}" == "--" ]] || { echo "usage : porte.sh exec <lot> <genre> [options] -- commande" >&2; exit 2; }
    shift
    kg_lot_valide "$lot" || { echo "refus : lot invalide $lot" >&2; exit 2; }
    lire_objectif "$objectif"
    [[ -n "$prio" ]] || prio="$prio_obj"
    [[ -n "$bloque" ]] || bloque="$bloque_obj"
    [[ "$genre" == "train" && -z "${KGED_PRIO_FORCEE:-}" ]] && prio=0

    local arrivee nom ticket debut
    arrivee="$(date +%s%N)"
    nom="$(printf '%019d' "$arrivee")-$lot-$genre-$$.ticket"
    ticket="$KGED_FILE/$nom"
    debut=$SECONDS
    python3 - "$ticket" "$lot" "$genre" "$prio" "$bloque" "$arrivee" "$$" <<'PY'
import json, os, sys
t, lot, genre, prio, bloque, arrivee, pid = sys.argv[1:]
tmp = t + ".tmp"
json.dump({"lot": lot, "genre": genre, "prio": int(prio), "bloque": int(bloque),
           "arrivee": int(arrivee), "pid": int(pid)}, open(tmp, "w"))
os.replace(tmp, t)
PY
    local place_fd="" i
    while :; do
        local rang=-1 n=0 ligne libres=0 occupees=()
        while IFS=$'\t' read -r nm _; do
            [[ "$nm" == "$nom" ]] && rang=$n
            n=$((n+1))
        done < <(ordre)
        for ((i=1;i<=PLACES;i++)); do
            if ( flock -n 7 ) 7>>"$KGED_FILE/places/place-$i.lock" 2>/dev/null; then libres=$((libres+1)); fi
        done
        if (( rang >= 0 && rang < libres )); then
            for ((i=1;i<=PLACES;i++)); do
                exec 7>>"$KGED_FILE/places/place-$i.lock"
                if flock -n 7; then place_fd=$i; break; fi
                exec 7>&-
            done
            [[ -n "$place_fd" ]] && break
        fi
        sleep "$POLL"
    done
    local attente=$((SECONDS - debut))
    mv "$ticket" "$ticket.en-cours" 2>/dev/null || true
    kg_journal "$lot" "-" "porte:$genre" "-" "$attente" "place-$place_fd" "prio=$prio bloque=$bloque"
    local t0=$SECONDS code
    "$@"; code=$?
    kg_journal "$lot" "-" "porte:$genre:fin" "$((SECONDS - t0))" "$attente" "code=$code" ""
    mv "$ticket.en-cours" "$ticket.fait" 2>/dev/null || true
    exec 7>&-
    return $code
}

case "${1:-}" in
    exec) shift; [[ $# -ge 2 ]] || { echo "usage : porte.sh exec <lot> <genre> ... -- cmd" >&2; exit 2; }; cmd_exec "$@" ;;
    liste) ordre ;;
    *) echo "usage : porte.sh exec <lot> <genre> [--prio N] [--bloque N] [--objectif F] -- cmd | liste" >&2; exit 2 ;;
esac
