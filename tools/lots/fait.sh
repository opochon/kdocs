#!/usr/bin/env bash
# fait.sh <lot> <fichier-etat.md> : code 0 si « FAIT <lot> » figure dans le fichier, où que ce soit
# dans la ligne (début, milieu, après une date).
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/conducteur-lib.sh"
[[ $# -eq 2 ]] || { echo "usage : fait.sh <lot> <fichier-etat.md>" >&2; exit 2; }
kg_fait_reconnu "$1" "$2"
