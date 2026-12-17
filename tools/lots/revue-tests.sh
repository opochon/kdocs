#!/usr/bin/env bash
# Revue mécanique de tests/ : refuse (code 1) si une assertion, un test ou un contrôle [OUI]
# est retiré ou affaibli.
#
# Usage :
#   tools/lots/revue-tests.sh <base>          branche/tag : divergence avec HEAD -> copie de travail
#                                             commit brut : revue du commit <base> (parent -> <base>)
#   tools/lots/revue-tests.sh <base> <tete>   revue explicite <base> -> <tete>
set -euo pipefail
exec python3 "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/revue-tests.py" "$@"
