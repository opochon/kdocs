#!/usr/bin/env bash
# Liste des fichiers installés sur M4 : « chemin dans le dépôt » -> destination (voir installer.sh).
# Destination : bin/ = /usr/local/bin, lib/ = /usr/local/lib/kged-conducteur, systemd/ = /etc/systemd/system.
KGED_MANIFESTE_FICHIERS=(
    tools/lots/m4/cl-but
    tools/lots/m4/dc-but
    tools/lots/m4/k-ged2-deployer
    tools/lots/m4/systemd/kged-conducteur.service
    tools/lots/m4/systemd/kged-conducteur-garde.service
    tools/lots/m4/systemd/kged-conducteur-garde.timer
    tools/lots/conducteur-lib.sh
    tools/lots/conducteur.sh
    tools/lots/garde-conducteur.sh
    tools/lots/etat.py
    tools/lots/etat.sh
    tools/lots/fait.sh
    tools/lots/porte.sh
    tools/lots/preuve.sh
    tools/lots/sortie-agent.sh
    tools/lots/train.sh
    tools/lots/train-outils.py
    tools/lots/revue-tests.sh
    tools/lots/revue-tests.py
    tools/lots/tests-cibles.sh
    tools/lots/tests-cibles.py
)
kg_destination() { # kg_destination <chemin dépôt> <bin> <lib> <systemd>
    case "$1" in
        tools/lots/m4/systemd/*) echo "$4/$(basename "$1")" ;;
        tools/lots/m4/*) echo "$2/$(basename "$1")" ;;
        *) echo "$3/$(basename "$1")" ;;
    esac
}
