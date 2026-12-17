#!/usr/bin/env bash
# Compare dépôt et M4 avant chaque lot (docs/GOUVERNANCE.md §7). Un écart : code 1.
exec "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/m4/installer.sh" --verifier "$@"
