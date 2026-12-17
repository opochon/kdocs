#!/usr/bin/env bash
# Base de test par lot : gedv2_test_<lot>, créée à la volée (schéma par les migrations)
# et supprimée à la demande. Le schéma vient des migrations, pas d'un dump.
#
# Usage :
#   tools/lots/base-test.sh <lot>              crée gedv2_test_<lot> (ou la complète)
#   tools/lots/base-test.sh --supprimer <lot>  supprime gedv2_test_<lot>
#   tools/lots/base-test.sh <lot> --supprimer  idem (option à la fin acceptée)
#
# Le nom du lot est normalisé : minuscules, tirets -> soulignés (gedv2_test_dc_ro2).
# Sortie : la dernière ligne donne DB_NAME=gedv2_test_<lot> pour l'export.
set -euo pipefail

usage() {
    cat >&2 <<'EOF'
usage : tools/lots/base-test.sh <lot>
        tools/lots/base-test.sh --supprimer <lot>
EOF
    exit 2
}

action="creer"
lot=""
for argument in "$@"; do
    case "$argument" in
        --supprimer|supprimer) action="supprimer" ;;
        *) if [[ -n "$lot" ]]; then usage; fi; lot="$argument" ;;
    esac
done
[[ -n "$lot" ]] || usage

# Nom de base sûr : minuscules, chiffres, soulignés (les tirets du nom de lot deviennent _).
lot_normalise=$(printf '%s' "$lot" | tr '[:upper:]-' '[:lower:]_')
if [[ ! "$lot_normalise" =~ ^[a-z0-9][a-z0-9_]{0,40}$ ]]; then
    echo "refus : nom de lot invalide « $lot » (attendu : lettres, chiffres, _ ou -)" >&2
    exit 2
fi
base="gedv2_test_$lot_normalise"

racine="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$racine"

if [[ ! -f vendor/autoload.php ]]; then
    echo "refus : vendor/autoload.php absent dans $racine (lancer composer install ou lier vendor)" >&2
    exit 2
fi

if [[ "$action" == "supprimer" ]]; then
    APP_ENV=test php tools/lots/base-test.php supprimer "$base"
else
    APP_ENV=test php tools/lots/base-test.php creer "$base"
    echo "Pour utiliser cette base : DB_NAME=$base APP_ENV=test vendor/bin/phpunit ..."
fi
