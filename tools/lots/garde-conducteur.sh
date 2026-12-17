#!/usr/bin/env bash
# Garde du conducteur : signale s'il s'arrête. Lancé par un timer systemd (toutes les 5 min).
# Le conducteur bat un cœur à chaque tour ; si le cœur est plus vieux que KGED_GARDE_AGE_MAX
# (défaut 300 s) ou si le service n'est pas actif, une ligne est ajoutée à ESCALADE.md, une seule
# fois par panne (marqueur), et le code de sortie est 1 (l'unité échoue : visible dans systemctl).
# Quand le conducteur repart, une ligne « repris » ferme la panne.
set -uo pipefail
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/conducteur-lib.sh"
COEUR="$KGED_ETAT/conducteur.coeur"
MARQUE="$KGED_ETAT/conducteur.panne"
AGE_MAX="${KGED_GARDE_AGE_MAX:-300}"
UNITE="${KGED_GARDE_UNITE:-kged-conducteur.service}"
mkdir -p "$KGED_ETAT"

raison=""
if [[ ! -f "$COEUR" ]]; then
    raison="aucun battement de cœur ($COEUR absent)"
else
    age=$(( $(date +%s) - $(cat "$COEUR" 2>/dev/null || echo 0) ))
    (( age > AGE_MAX )) && raison="cœur arrêté depuis ${age} s (limite ${AGE_MAX} s)"
fi
if [[ -z "$raison" && "${KGED_GARDE_SANS_SYSTEMD:-}" != 1 ]] && command -v systemctl >/dev/null 2>&1; then
    systemctl is-active --quiet "$UNITE" || raison="le service $UNITE n'est pas actif"
fi

if [[ -n "$raison" ]]; then
    if [[ ! -f "$MARQUE" ]]; then
        kg_escalade conducteur "ARRÊT du conducteur : $raison"
        kg_journal conducteur - garde - - ARRET "$raison"
        date +%s > "$MARQUE"
    fi
    echo "ARRET : $raison"
    exit 1
fi
if [[ -f "$MARQUE" ]]; then
    kg_escalade conducteur "conducteur repris (panne fermée)"
    kg_journal conducteur - garde - - REPRIS ""
    mv "$MARQUE" "$MARQUE.$(date +%s).ferme"
fi
echo "OK"
