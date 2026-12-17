#!/usr/bin/env bash
# Installation sur M4 par comparaison au manifeste (docs/GOUVERNANCE.md §7).
#
#   installer.sh --verifier              compare dépôt, manifeste et machine ; code 1 au moindre écart
#   installer.sh --installer [--activer] copie ce qui diffère (l'ancien fichier est gardé en
#                                        <fichier>.avant-<horodate>, jamais supprimé), puis revérifie
# Dossiers (réglables pour les essais) : --bin /usr/local/bin  --lib /usr/local/lib/kged-conducteur
#                                        --systemd /etc/systemd/system
# --activer : daemon-reload + enable --now du service et du timer de garde (seulement sur le vrai /etc/systemd/system).
#
# Trois sources doivent concorder : le fichier du dépôt, la ligne du manifeste, le fichier installé.
# Un dépôt qui ne correspond pas au manifeste est refusé : régénérer avec tools/lots/m4/manifeste.sh
# et commiter (le dépôt d'abord, jamais l'inverse). Seul le pilote installe.
set -uo pipefail
racine="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
cd "$racine"
source tools/lots/m4/liste.sh

mode=""; activer=0
BIN=/usr/local/bin; LIB=/usr/local/lib/kged-conducteur; SYS=/etc/systemd/system
while [[ $# -gt 0 ]]; do
    case "$1" in
        --verifier) mode=verifier ;;
        --installer) mode=installer ;;
        --activer) activer=1 ;;
        --bin) BIN="$2"; shift ;;
        --lib) LIB="$2"; shift ;;
        --systemd) SYS="$2"; shift ;;
        *) echo "option inconnue $1" >&2; exit 2 ;;
    esac
    shift
done
[[ -n "$mode" ]] || { sed -n 2,12p "$0" >&2; exit 2; }

MANIFESTE=tools/lots/m4/MANIFESTE.sha256
[[ -f "$MANIFESTE" ]] || { echo "ÉCART : $MANIFESTE absent" >&2; exit 1; }

ecarts=0
declare -A attendu
while read -r sha chemin; do attendu["$chemin"]="$sha"; done < "$MANIFESTE"

verifier() {
    ecarts=0
    local f dest sha_depot sha_inst
    for f in "${KGED_MANIFESTE_FICHIERS[@]}"; do
        dest="$(kg_destination "$f" "$BIN" "$LIB" "$SYS")"
        if [[ -z "${attendu[$f]:-}" ]]; then echo "ÉCART manifeste : $f n'y figure pas"; ecarts=$((ecarts+1)); continue; fi
        sha_depot="$(sha256sum "$f" 2>/dev/null | cut -d' ' -f1)"
        if [[ "$sha_depot" != "${attendu[$f]}" ]]; then
            echo "ÉCART dépôt : $f ne correspond pas au manifeste (lancer tools/lots/m4/manifeste.sh et commiter)"; ecarts=$((ecarts+1)); continue
        fi
        if [[ ! -f "$dest" ]]; then echo "ABSENT $dest"; ecarts=$((ecarts+1)); continue; fi
        sha_inst="$(sha256sum "$dest" | cut -d' ' -f1)"
        if [[ "$sha_inst" != "${attendu[$f]}" ]]; then echo "ÉCART machine : $dest diffère du manifeste"; ecarts=$((ecarts+1)); else echo "OK $dest"; fi
    done
}

verifier
if [[ "$mode" == "verifier" ]]; then
    (( ecarts == 0 )) && echo "INSTALLATION CONFORME (${#KGED_MANIFESTE_FICHIERS[@]} fichiers)" || echo "$ecarts écart(s)"
    exit $(( ecarts > 0 ))
fi

# --installer : on refuse d'installer si le dépôt lui-même s'écarte du manifeste.
for f in "${KGED_MANIFESTE_FICHIERS[@]}"; do
    [[ "$(sha256sum "$f" | cut -d' ' -f1)" == "${attendu[$f]:-}" ]] || { echo "REFUS : le dépôt ne correspond pas au manifeste ($f)" >&2; exit 1; }
done
mkdir -p "$BIN" "$LIB" "$SYS"
horo="$(date +%Y%m%d-%H%M%S)"
for f in "${KGED_MANIFESTE_FICHIERS[@]}"; do
    dest="$(kg_destination "$f" "$BIN" "$LIB" "$SYS")"
    if [[ -f "$dest" && "$(sha256sum "$dest" | cut -d' ' -f1)" == "${attendu[$f]}" ]]; then continue; fi
    [[ -f "$dest" ]] && cp -p "$dest" "$dest.avant-$horo"
    mode_fichier=0755; [[ "$dest" == *.service || "$dest" == *.timer ]] && mode_fichier=0644
    install -m "$mode_fichier" "$f" "$dest.nouveau.$$" && mv -f "$dest.nouveau.$$" "$dest"   # remplacement atomique
    echo "INSTALLÉ $dest"
done
if (( activer == 1 )) && [[ "$SYS" == /etc/systemd/system ]]; then
    systemctl daemon-reload
    systemctl enable --now kged-conducteur.service kged-conducteur-garde.timer
fi
verifier
(( ecarts == 0 )) && { echo "INSTALLATION CONFORME"; exit 0; }
echo "$ecarts écart(s) après installation"; exit 1
