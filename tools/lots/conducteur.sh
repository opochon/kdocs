#!/usr/bin/env bash
# Boucle du conducteur (service systemd kged-conducteur). Redémarrée seule par systemd (Restart=always).
#
#   conducteur.sh            boucle sans fin
#   conducteur.sh --une-fois un seul tour (essais, cron)
#
# À chaque tour :
#   - bat le cœur ($KGED_ETAT/conducteur.coeur) lu par le garde ;
#   - relance la poussée GitHub en attente ;
#   - monte un train (via la file de porte, priorité 0) quand des lots sont éligibles et que
#     (il y en a KGED_TRAIN_MAX, ou le plus ancien attend depuis KGED_TRAIN_DELAI s, défaut 300,
#     ou un lot PRIORITAIRE attend).
# Un tour qui plante n'arrête pas la boucle : l'erreur est journalisée.
set -uo pipefail
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/conducteur-lib.sh"
export KGED_ECRIVAIN="conducteur"
PAS="${KGED_CONDUCTEUR_PAS:-30}"
DELAI="${KGED_TRAIN_DELAI:-300}"
MAX="${KGED_TRAIN_MAX:-4}"
COEUR="$KGED_ETAT/conducteur.coeur"
mkdir -p "$KGED_ETAT"

un_tour() {
    date +%s > "$COEUR.tmp" && mv "$COEUR.tmp" "$COEUR"
    "$KGED_OUTILS/train.sh" --pousser || true
    local lignes n plus_ancien maintenant age lot prioritaire=0
    lignes="$(python3 "$KGED_OUTILS/train-outils.py" eligibles "$MAX")"
    [[ -n "$lignes" ]] || return 0
    n="$(printf '%s\n' "$lignes" | wc -l)"
    maintenant=$(date +%s)
    plus_ancien="$(python3 - "$KGED_ETAT" <<'PY'
import json, os, sys, datetime
d = sys.argv[1]; m = None
for n in os.listdir(d):
    if n.endswith(".json"):
        try: j = json.load(open(os.path.join(d, n)))
        except Exception: continue
        if j.get("etat") in ("ACCEPTE", "PREUVE_VERTE") and j.get("etat_depuis"):
            t = datetime.datetime.fromisoformat(j["etat_depuis"]).timestamp()
            m = t if m is None else min(m, t)
print(int(m) if m else 0)
PY
)"
    age=$(( maintenant - plus_ancien ))
    while IFS=$'\t' read -r lot _; do
        [[ -n "$lot" && -f "$KGED_LOTS/objectifs/$lot.txt" ]] && grep -Eiq '^[[:space:]]*PRIORITAIRE\b' "$KGED_LOTS/objectifs/$lot.txt" && prioritaire=1
    done <<<"$lignes"
    if (( n >= MAX || age >= DELAI || prioritaire == 1 )); then
        "$KGED_OUTILS/porte.sh" exec train train --prio 0 -- "$KGED_OUTILS/train.sh" \
            || kg_journal train - "conducteur" - - "train_code_$?" ""
    fi
}

if [[ "${1:-}" == "--une-fois" ]]; then un_tour; exit 0; fi
trap 'exit 0' TERM INT
while :; do
    un_tour || kg_journal conducteur - tour - - erreur "le tour a échoué, la boucle continue"
    sleep "$PAS"
done
