#!/usr/bin/env bash
# Preuve d'un lot, jouée par le lanceur à la sortie de l'agent (jamais par l'agent).
#
#   preuve.sh <lot> [--racine DIR] [--base main] [--journal FICHIER]
#
# Étapes, sur le HEAD du dossier du lot :
#   1. vendor refusé s'il est un lien symbolique (Composer chargerait le src d'un autre dossier) ;
#   2. arbre propre (la preuve porte sur le commit, pas sur des fichiers non commités) ;
#   3. revue-tests.sh <base> HEAD (aucun test retiré ni affaibli) ;
#   4. base isolée gedv2_test_<lot> (base-test.sh) ;
#   5. tests-cibles.sh <base> sur cette base ;
#   6. PHPStan niveau 6.
# Dernière ligne de sortie : « PREUVE_VERTE <sha> » ou « PREUVE_ROUGE <sha> : <cause> ».
# Code de sortie : 0 vert, 1 rouge. L'état JSON est écrit par sortie-agent.sh (un seul écrivain).
#
# Les commandes des étapes se règlent pour le banc d'essai :
#   KGED_CMD_REVUE KGED_CMD_BASE KGED_CMD_TESTS KGED_CMD_STAN (exécutées par bash -c dans le dossier du lot,
#   avec KGED_BASE, KGED_LOT, DB_NAME, APP_ENV=test dans l'environnement).
set -uo pipefail
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/conducteur-lib.sh"

lot="${1:-}"; shift || true
racine=""; base="main"; journal=""
while [[ $# -gt 0 ]]; do
    case "$1" in
        --racine) racine="$2"; shift 2 ;;
        --base) base="$2"; shift 2 ;;
        --journal) journal="$2"; shift 2 ;;
        *) echo "option inconnue $1" >&2; exit 2 ;;
    esac
done
SELF="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/preuve.sh"
kg_lot_valide "$lot" || { echo "usage : preuve.sh <lot> [--racine DIR] [--base main] [--journal F]" >&2; exit 2; }
racine="${racine:-$KGED_LOTS/$lot}"
journal="${journal:-$KGED_LOTS/preuve-$lot.log}"
[[ -d "$racine" ]] || { echo "dossier du lot absent : $racine" >&2; exit 2; }
cd "$racine" || exit 2

# Tout ce qui est affiché est aussi conservé dans le journal de preuve (ajout, jamais écrasé).
if [[ -z "${KGED_PREUVE_INTERNE:-}" ]]; then
    KGED_PREUVE_INTERNE=1 "$SELF" "$lot" --racine "$racine" --base "$base" --journal "$journal" 2>&1 | tee -a "$journal"
    exit "${PIPESTATUS[0]}"
fi
sha="$(git rev-parse HEAD)"
echo "=== preuve $lot $sha $(kg_iso) (base $base) ==="

export KGED_BASE="$base" KGED_LOT="$lot" APP_ENV=test
DB="gedv2_test_$(printf '%s' "$lot" | tr '[:upper:]-' '[:lower:]_')"
# Base isolée seulement si les tests du lot l'acceptent ; tant qu'ils exigent gedv2_test en dur
# (garde assertSame('gedv2_test', DB_NAME)), on l'utilise, en exclusion mutuelle entre preuves.
if grep -rqF "assertSame('gedv2_test'" "$racine/tests/php" 2>/dev/null; then
    DB="gedv2_test"
    exec 9>"$KGED_LOTS/etat/gedv2_test.lock"
    echo "base partagée gedv2_test : attente du verrou ($(kg_iso))"
    flock 9
    echo "verrou gedv2_test pris ($(kg_iso))"
    export KGED_CMD_BASE="${KGED_CMD_BASE:-true}"
fi
export DB_NAME="$DB"

rouge() {
    echo "PREUVE_ROUGE $sha : $1"
    kg_journal "$lot" "$sha" "preuve" "$((SECONDS - t_debut))" "-" "rouge" "$1"
    exit 1
}
t_debut=$SECONDS

# 1. vendor
if kg_vendor_refuser "$racine" 2>&1; then
    rouge "vendor en lien symbolique ou hors du dossier (cp -a vendor puis composer dump-autoload -o)"
fi
# 2. arbre propre (fichiers suivis)
if [[ -n "$(git status --porcelain --untracked-files=no)" ]]; then
    rouge "modifications non commitées dans des fichiers suivis : la preuve porte sur le commit"
fi

etape() { # etape <nom> <commande...>
    local nom="$1"; shift
    local t0=$SECONDS code
    echo "--- étape $nom : $*"
    bash -c "$*"; code=$?
    kg_journal "$lot" "$sha" "preuve:$nom" "$((SECONDS - t0))" "-" "code=$code" ""
    echo "--- étape $nom : code $code"
    return $code
}

# merge-base : si main a avancé depuis la création du lot, ses ajouts ne comptent pas comme retraits du lot.
CMD_REVUE="${KGED_CMD_REVUE:-$KGED_OUTILS/revue-tests.sh \"\$(git merge-base \"\$KGED_BASE\" HEAD)\" HEAD}"
CMD_BASE="${KGED_CMD_BASE:-tools/lots/base-test.sh \"\$KGED_LOT\"}"
CMD_TESTS="${KGED_CMD_TESTS:-$KGED_OUTILS/tests-cibles.sh \"\$KGED_BASE\"}"
CMD_STAN="${KGED_CMD_STAN:-vendor/bin/phpstan analyse --no-progress --memory-limit=1G}"

etape revue "$CMD_REVUE" || rouge "revue des tests : un test ou une assertion est retiré ou affaibli"
etape base "$CMD_BASE" || rouge "base isolée $DB non créée"
etape tests "$CMD_TESTS" || rouge "tests ciblés rouges"
etape phpstan "$CMD_STAN" || rouge "PHPStan niveau 6 en erreur"

kg_journal "$lot" "$sha" "preuve" "$((SECONDS - t_debut))" "-" "verte" ""
echo "PREUVE_VERTE $sha"
exit 0
