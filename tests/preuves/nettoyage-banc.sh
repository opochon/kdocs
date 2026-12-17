#!/usr/bin/env bash
# Nettoyage automatique des ressources de banc d'une preuve sur conteneurs.
#
# À SOURCER au début d'une preuve (tests/preuves/*.sh) :
#   LOT=ro2 source "$(dirname "${BASH_SOURCE[0]}")/nettoyage-banc.sh"
#
# installe un trap EXIT/INT/TERM qui supprime les conteneurs, réseaux et volumes
# nommés « kged-<lot>-* » (ou « ${KGED_BANC_PREFIX}* » si fourni). Rien d'autre n'est
# touché : le préfixe est ancré et validé, jamais « kged- » seul.
#
# GARDER_BANC=1 conserve le banc pour inspection (message explicite) ; par défaut tout est
# retiré en fin de preuve, succès comme échec.
#
# Variables :
#   LOT              identifiant du lot (ou KGED_LOT), sinon déduit de preuve-<lot>.sh
#   KGED_BANC_PREFIX préfixe complet des ressources (défaut kged-<lot>-)
#   GARDER_BANC=1    ne supprime rien

if [[ "${__nettoyage_banc_charge:-0}" == "1" ]]; then
    return 0 2>/dev/null || exit 0
fi
__nettoyage_banc_charge=1

lot="${LOT:-${KGED_LOT:-}}"
if [[ -z "$lot" ]]; then
    nom_preuve="$(basename "${BASH_SOURCE[1]:-$0}" .sh)"
    lot="${nom_preuve#preuve-}"
fi
lot="$(printf '%s' "$lot" | tr '[:upper:]' '[:lower:]')"
if [[ ! "$lot" =~ ^[a-z0-9][a-z0-9_-]{0,40}$ ]]; then
    echo "[nettoyage-banc] lot absent ou invalide (« $lot ») : trap non installé" >&2
    return 1 2>/dev/null || exit 1
fi

prefixe="${KGED_BANC_PREFIX:-kged-${lot}-}"
# Le préfixe doit commencer par kged- et se terminer par un séparateur, pour ne jamais
# emporter les ressources d'un autre lot (kged-ro- ne couvre pas kged-ro2-).
if [[ ! "$prefixe" =~ ^kged-[a-z0-9][a-z0-9_.-]*-$ ]]; then
    echo "[nettoyage-banc] préfixe refusé « $prefixe » (attendu kged-<lot>-)" >&2
    return 1 2>/dev/null || exit 1
fi

# Capturé au chargement : « GARDER_BANC=1 source nettoyage-banc.sh » ne porte que le temps
# du source, alors que le trap s'exécute plus tard.
garder_banc="${GARDER_BANC:-0}"

nettoyer_banc() {
    local code=$?
    trap - EXIT INT TERM
    if [[ "$garder_banc" == "1" ]]; then
        echo "[nettoyage-banc] GARDER_BANC=1 : banc conservé (préfixe $prefixe)" >&2
        return "$code"
    fi
    if ! command -v podman >/dev/null 2>&1; then
        return "$code"
    fi

    local motif="${prefixe//./\\.}"
    local nom
    while IFS= read -r nom; do
        [[ -n "$nom" ]] || continue
        podman rm -f "$nom" >/dev/null 2>&1 || true
    done < <(podman ps -a --format '{{.Names}}' 2>/dev/null | grep -E "^${motif}" || true)

    while IFS= read -r nom; do
        [[ -n "$nom" ]] || continue
        podman network rm "$nom" >/dev/null 2>&1 || true
    done < <(podman network ls --format '{{.Name}}' 2>/dev/null | grep -E "^${motif}" || true)

    while IFS= read -r nom; do
        [[ -n "$nom" ]] || continue
        podman volume rm --force "$nom" >/dev/null 2>&1 || true
    done < <(podman volume ls --format '{{.Name}}' 2>/dev/null | grep -E "^${motif}" || true)

    echo "[nettoyage-banc] conteneurs, réseaux et volumes ${prefixe}* supprimés" >&2
    return "$code"
}

trap 'nettoyer_banc' EXIT
trap 'nettoyer_banc; exit 130' INT
trap 'nettoyer_banc; exit 143' TERM
