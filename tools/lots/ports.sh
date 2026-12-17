#!/usr/bin/env bash
# Registre de ports des lots K-GED : attribue à un lot un port libre et NON PARTAGÉ.
#
# Usage :
#   tools/lots/ports.sh <lot> [nombre]   attribue (ou rend) le(s) port(s) du lot
#   tools/lots/ports.sh --liberer <lot>  libère les ports du lot
#   tools/lots/ports.sh --liste          affiche le registre
#
# Le registre vit hors du dépôt (partagé par toutes les copies de travail et sessions) :
#   ${KGED_PORTS_DIR:-/tmp/kged-lots-ports}/registre.tsv
# Chaque ligne est « lot<TAB>port<TAB>date ». Un verrou flock sérialise les attributions.
# Un port n'est rendu que s'il est absent du registre des autres lots ET libre sur le poste
# (liaison 127.0.0.1) ; le même lot reçoit toujours le même port.
set -euo pipefail

dir="${KGED_PORTS_DIR:-/tmp/kged-lots-ports}"
registre="$dir/registre.tsv"
verrou="$dir/registre.lock"
min="${KGED_PORTS_MIN:-20000}"
max="${KGED_PORTS_MAX:-29999}"

usage() {
    cat >&2 <<'EOF'
usage : tools/lots/ports.sh <lot> [nombre]
        tools/lots/ports.sh --liberer <lot>
        tools/lots/ports.sh --liste
EOF
    exit 2
}

mkdir -p "$dir"
touch "$registre"

valider_lot() {
    local lot="$1"
    lot="$(printf '%s' "$lot" | tr '[:upper:]' '[:lower:]')"
    if [[ ! "$lot" =~ ^[a-z0-9][a-z0-9_-]{0,40}$ ]]; then
        echo "refus : nom de lot invalide « $1 »" >&2
        exit 2
    fi
    printf '%s' "$lot"
}

port_occupe() {
    python3 -c '
import socket, sys
p = int(sys.argv[1])
s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
try:
    s.bind(("127.0.0.1", p))
except OSError:
    sys.exit(0)
finally:
    s.close()
sys.exit(1)
' "$1" 2>/dev/null
}

exec 9>"$verrou"
flock 9

case "${1:-}" in
    --liste)
        cat "$registre"
        exit 0
        ;;
    --liberer)
        lot="$(valider_lot "${2:-}")"
        liberes="$(awk -F'\t' -v l="$lot" '$1 == l { print $2 }' "$registre")"
        tmp="$registre.$$"
        awk -F'\t' -v l="$lot" '$1 != l' "$registre" > "$tmp"
        mv "$tmp" "$registre"
        if [[ -n "$liberes" ]]; then
            echo "Ports libérés pour $lot : $(printf '%s' "$liberes" | paste -sd, -)" >&2
        else
            echo "Aucun port enregistré pour $lot." >&2
        fi
        exit 0
        ;;
esac

[[ -n "${1:-}" ]] || usage
lot="$(valider_lot "$1")"
nombre="${2:-1}"
if [[ ! "$nombre" =~ ^[1-9][0-9]?$ ]] || (( nombre > 20 )); then
    echo "refus : nombre de ports invalide « $nombre » (1 à 20)" >&2
    exit 2
fi
if (( min < 1024 || max > 65535 || min > max )); then
    echo "refus : plage de ports invalide ($min-$max)" >&2
    exit 2
fi

# Ports déjà attribués à ce lot : rendus tels quels (non partagés, stables).
mapfile -t deja < <(awk -F'\t' -v l="$lot" '$1 == l { print $2 }' "$registre" | sort -n)
choisis=()
for p in "${deja[@]}"; do
    if (( ${#choisis[@]} < nombre )); then
        choisis+=("$p")
    fi
done

if (( ${#choisis[@]} < nombre )); then
    # Ports pris par les AUTRES lots du registre.
    pris="$(awk -F'\t' -v l="$lot" '$1 != l { print $2 }' "$registre" | sort -u | tr '\n' ' ')"
    for (( p = min; p <= max && ${#choisis[@]} < nombre; p++ )); do
        case " $pris " in *" $p "*) continue ;; esac
        if port_occupe "$p"; then
            continue
        fi
        choisis+=("$p")
        printf '%s\t%s\t%s\n' "$lot" "$p" "$(date -Iseconds)" >> "$registre"
    done
fi

if (( ${#choisis[@]} < nombre )); then
    echo "refus : aucun port libre dans la plage $min-$max pour $lot" >&2
    exit 1
fi

printf '%s\n' "${choisis[@]}"
