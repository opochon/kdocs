#!/usr/bin/env bash
# Régénère tools/lots/m4/MANIFESTE.sha256 (à lancer depuis le dépôt, puis à commiter).
set -euo pipefail
racine="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
cd "$racine"
source tools/lots/m4/liste.sh
sha256sum "${KGED_MANIFESTE_FICHIERS[@]}" > tools/lots/m4/MANIFESTE.sha256
echo "MANIFESTE.sha256 : ${#KGED_MANIFESTE_FICHIERS[@]} fichiers"
