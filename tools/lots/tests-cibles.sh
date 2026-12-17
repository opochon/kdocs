#!/usr/bin/env bash
# Jeu ciblé de tests PHPUnit + e2e selon les chemins modifiés (git diff <base>).
# Affiche ce qui est choisi et pourquoi, puis lance les commandes.
#
# Usage : tools/lots/tests-cibles.sh <base> [--plan]
set -euo pipefail
exec python3 "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/tests-cibles.py" "$@"
