#!/usr/bin/env bash
# État JSON d'un lot (atomique, un écrivain à la fois). Voir etat.py.
exec python3 "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/etat.py" "$@"
