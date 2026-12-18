#!/usr/bin/env bash
# Train automatique : les lots acceptés partent seuls dans main.
#
#   train.sh            monte un train avec les lots éligibles (au plus KGED_TRAIN_MAX, défaut 4)
#   train.sh --pousser  rejoue seulement la poussée GitHub en attente
#
# Éligible : état ACCEPTE (ou PREUVE_VERTE pour un lot ordinaire) ; pour une porte client,
# contre-expertise OUI liée au sha exact. Déroulé :
#   1. branche train/<MMJJ>-<n> depuis main du dépôt central, dans un dossier de travail propre ;
#   2. chaque lot fusionné (--no-ff) ; un conflit retire le lot (REFUSE + cause) ;
#   3. vendor COPIÉ (cp -a + composer dump-autoload -o), jamais lié ;
#   4. une suite PHPUnit complète, comparée à tests/echecs-connus.txt (aucun échec nouveau),
#      puis PHPStan ;
#   5. rouge : bissection du lot fautif, retiré et renvoyé (REFUSE + cause), les autres repartent ;
#   6. vert : main avance en fast-forward dans le dépôt central (push sans force) ; GitHub si un
#      identifiant de poussée existe, sinon « push en attente » (lu par le relais M1) ;
#   7. dossier de travail, branche et base de test du train retirés (rien ne traîne).
# Réglages : KGED_CENTRAL KGED_TRAINS KGED_VENDOR_REF (« none » = pas de vendor) KGED_ENV_FILE
#   KGED_CMD_SUITE KGED_CMD_STAN KGED_CMD_BASE_TRAIN KGED_PUSH_CRED KGED_TRAIN_MAX
set -uo pipefail
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/conducteur-lib.sh"
export KGED_ECRIVAIN="train"

CENTRAL="${KGED_CENTRAL:-/srv/ged.git}"
TRAINS="${KGED_TRAINS:-$KGED_LOTS/trains}"
VENDOR_REF="${KGED_VENDOR_REF:-/srv/ged-banc/vendor}"
ENV_FILE="${KGED_ENV_FILE:-/srv/lots/durcir/.env}"
PUSH_CRED="${KGED_PUSH_CRED:-/srv/lots/secrets/github-push}"
MAX="${KGED_TRAIN_MAX:-4}"
ETAT="$KGED_OUTILS/etat.sh"
GIT_ID=(-c user.name="conducteur K-GED" -c user.email="conducteur@k-ged.invalid")

# ------------------------------------------------------------------ poussée GitHub
pousser_github() { # pousser_github <sha> <train>
    local sha="$1" train="$2" url
    local fichier="$KGED_ETAT/push-en-attente.json"
    ecrire_push() { # <etat> <raison>
        python3 - "$fichier" "$1" "$sha" "$train" "$2" <<'PY'
import json, os, sys, datetime
f, etat, sha, train, raison = sys.argv[1:]
tmp = f + ".tmp"
json.dump({"etat": etat, "sha": sha, "train": train, "raison": raison,
           "maj": datetime.datetime.now().astimezone().isoformat(timespec="seconds")},
          open(tmp, "w"), ensure_ascii=False)
os.replace(tmp, f)
PY
    }
    mkdir -p "$KGED_ETAT"
    if [[ -s "$PUSH_CRED" ]]; then
        url="$(head -1 "$PUSH_CRED")"
        # Poussée simple (fast-forward), jamais forcée ; l'identifiant n'est jamais affiché.
        if git --git-dir="$CENTRAL" push -q "$url" "$sha:refs/heads/main" >/dev/null 2>&1; then
            ecrire_push pousse "GitHub à jour"
            kg_journal "train" "$sha" "push-github" "-" "-" "pousse" ""
            return 0
        fi
        ecrire_push push_en_attente "poussée GitHub refusée ou injoignable"
        kg_journal "train" "$sha" "push-github" "-" "-" "push_en_attente" "échec de poussée"
        return 1
    fi
    ecrire_push push_en_attente "aucun identifiant de poussée ($PUSH_CRED) : relais M1"
    kg_journal "train" "$sha" "push-github" "-" "-" "push_en_attente" "pas d'identifiant"
    return 1
}

if [[ "${1:-}" == "--pousser" ]]; then
    f="$KGED_ETAT/push-en-attente.json"
    [[ -s "$f" ]] || exit 0
    [[ "$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1]))["etat"])' "$f")" == push_en_attente ]] || exit 0
    sha="$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1]))["sha"])' "$f")"
    pousser_github "$sha" "relance"
    exit 0
fi

# ------------------------------------------------------------------ choix des lots
mapfile -t LIGNES < <(python3 "$KGED_OUTILS/train-outils.py" eligibles "$MAX")
if (( ${#LIGNES[@]} == 0 )); then echo "train : aucun lot éligible"; exit 0; fi
LOTS=(); COMMITS=(); DEPOTS=()
for l in "${LIGNES[@]}"; do
    IFS=$'\t' read -r a b c <<<"$l"; LOTS+=("$a"); COMMITS+=("$b"); DEPOTS+=("$c")
done

mkdir -p "$TRAINS"
jour="$(date +%m%d)"
cpt="$KGED_ETAT/train-$jour.compteur"
mkdir -p "$KGED_ETAT"
n=$( ( flock 8; v=$(cat "$cpt" 2>/dev/null || echo 0); v=$((v+1)); echo "$v" > "$cpt"; echo "$v" ) 8>>"$cpt.lock" )
NOM="$jour-$n"
BRANCHE="train/$NOM"
W="$TRAINS/$NOM"
LOG="$TRAINS/$NOM.log"
exec > >(tee -a "$LOG") 2>&1
echo "=== $BRANCHE $(kg_iso) lots : ${LOTS[*]} ==="
for i in "${!LOTS[@]}"; do "$ETAT" "${LOTS[$i]}" DANS_LE_TRAIN "train=$NOM" || { echo "état ${LOTS[$i]} : transition refusée"; exit 1; }; done

retirer() { # retirer <index> <cause> : le lot repart avec sa cause
    local i="$1" cause="$2"
    echo "RETRAIT ${LOTS[$i]} : $cause"
    "$ETAT" "${LOTS[$i]}" REFUSE "cause=$cause" "train=$NOM" || true
    kg_journal "${LOTS[$i]}" "${COMMITS[$i]}" "train:retrait" "-" "-" "REFUSE" "$cause"
    unset 'LOTS[i]' 'COMMITS[i]' 'DEPOTS[i]'
}
compacter() { LOTS=("${LOTS[@]}"); COMMITS=("${COMMITS[@]}"); DEPOTS=("${DEPOTS[@]}"); }

# ------------------------------------------------------------------ assemblage
assembler() { # assembler <nombre de lots à prendre> : (re)monte le train, retire les conflits
    local k="$1" i
    rm -rf "$W"
    git clone -q --branch main "$CENTRAL" "$W" || return 1
    git -C "$W" checkout -q -b "$BRANCHE" origin/main || return 1
    for ((i=0; i<k && i<${#LOTS[@]}; i++)); do
        if ! git -C "$W" fetch -q "${DEPOTS[$i]}" "${COMMITS[$i]}" 2>/dev/null; then
            git -C "$W" fetch -q "${DEPOTS[$i]}" HEAD 2>/dev/null || { ASSEMBLE_CAUSE[$i]="commit ${COMMITS[$i]} introuvable dans ${DEPOTS[$i]}"; ASSEMBLE_KO=$i; return 2; }
        fi
        if ! git -C "$W" "${GIT_ID[@]}" merge -q --no-ff -m "train $NOM: fusion du lot ${LOTS[$i]}" "${COMMITS[$i]}" >/dev/null 2>&1; then
            git -C "$W" merge --abort >/dev/null 2>&1 || true
            ASSEMBLE_CAUSE[$i]="conflit de fusion avec main ou avec un lot précédent du train"; ASSEMBLE_KO=$i; return 2
        fi
    done
    return 0
}

preparer_env() {
    [[ -f "$ENV_FILE" && ! -e "$W/.env" ]] && cp "$ENV_FILE" "$W/.env"
    if [[ "$VENDOR_REF" != none ]]; then
        kg_vendor_copier "$VENDOR_REF" "$W" || return 1
    fi
    if kg_vendor_refuser "$W" 2>/dev/null; then return 1; fi
    return 0
}

# jouer : suite complète + comparaison + PHPStan. Rend 0 vert, 1 rouge (cause dans CAUSE), 3 panne.
jouer() {
    local t0=$SECONDS junit="$W/../$NOM.junit.xml" nouveaux code
    rm -f "$junit"
    export KGED_JUNIT="$junit" DB_NAME="gedv2_test_train_${NOM//-/_}" APP_ENV=test
    local cmd_base="${KGED_CMD_BASE_TRAIN:-tools/lots/base-test.sh train-$NOM}"
    # Même règle que la preuve : tant que les tests exigent gedv2_test en dur, le train l'utilise sous verrou.
    if grep -rqF "assertSame('gedv2_test'" "$W/tests/php" 2>/dev/null; then
        export DB_NAME="gedv2_test"; cmd_base="${KGED_CMD_BASE_TRAIN:-true}"
        exec 8>"$KGED_LOTS/etat/gedv2_test.lock"; flock 8
    fi
    ( cd "$W" && bash -c "$cmd_base" ) >/dev/null 2>&1 || { CAUSE="base de test du train non créée"; return 3; }
    ( cd "$W" && bash -c "${KGED_CMD_SUITE:-vendor/bin/phpunit --log-junit \"\$KGED_JUNIT\"}" ) > "$TRAINS/$NOM.suite.log" 2>&1
    kg_journal "train" "$(git -C "$W" rev-parse HEAD)" "train:suite" "$((SECONDS - t0))" "-" "fin" ""
    nouveaux="$(python3 "$KGED_OUTILS/train-outils.py" comparer "$junit" "$W/tests/echecs-connus.txt")"; code=$?
    if (( code == 3 )); then CAUSE="la suite n'a pas rendu de résultat exploitable : $nouveaux"; return 3; fi
    if (( code == 1 )); then CAUSE="échecs nouveaux : $(printf '%s' "$nouveaux" | head -5 | paste -sd' ' -)"; return 1; fi
    t0=$SECONDS
    ( cd "$W" && bash -c "${KGED_CMD_STAN:-vendor/bin/phpstan analyse --no-progress --memory-limit=1G}" ) > "$TRAINS/$NOM.phpstan.log" 2>&1
    code=$?
    kg_journal "train" "$(git -C "$W" rev-parse HEAD)" "train:phpstan" "$((SECONDS - t0))" "-" "code=$code" ""
    (( code == 0 )) || { CAUSE="PHPStan niveau 6 en erreur ($(tail -3 "$TRAINS/$NOM.phpstan.log" | tr '\n' ' '))"; return 1; }
    return 0
}

nettoyer() {
    ( cd "$W" 2>/dev/null && bash -c "${KGED_CMD_BASE_TRAIN_SUPPR:-tools/lots/base-test.sh --supprimer train-$NOM}" ) >/dev/null 2>&1 || true
    rm -rf "$W"
}

declare -a ASSEMBLE_CAUSE=(); ASSEMBLE_KO=""; CAUSE=""
rendre_aux_acceptes() { local i; for i in "${!LOTS[@]}"; do "$ETAT" "${LOTS[$i]}" ACCEPTE || true; done; }

fusionne=0
for tentative in 1 2 3 4 5 6 7 8; do
    (( ${#LOTS[@]} > 0 )) || { echo "train $NOM : plus aucun lot, rien à fusionner"; nettoyer; exit 1; }
    compacter
    ASSEMBLE_KO=""
    assembler "${#LOTS[@]}"; rc=$?
    if (( rc == 2 )); then retirer "$ASSEMBLE_KO" "${ASSEMBLE_CAUSE[$ASSEMBLE_KO]}"; continue; fi
    if (( rc != 0 )); then echo "assemblage impossible"; rendre_aux_acceptes; kg_escalade train "$NOM : assemblage impossible (dépôt central ?)"; nettoyer; exit 1; fi
    preparer_env || { rendre_aux_acceptes; kg_escalade train "$NOM : vendor impossible à préparer"; nettoyer; exit 1; }
    jouer; rc=$?
    if (( rc == 3 )); then
        echo "PANNE du train : $CAUSE"; rendre_aux_acceptes
        kg_escalade train "$NOM : $CAUSE"; kg_journal train "-" "train" "-" "-" "PANNE" "$CAUSE"
        nettoyer; exit 1
    fi
    if (( rc == 0 )); then
        sha="$(git -C "$W" rev-parse HEAD)"
        # main avance en fast-forward ; un push non-ff est refusé par git, on remonte alors le train
        if git -C "$W" push -q "$CENTRAL" "$BRANCHE:refs/heads/main" 2>/tmp/train-push.$$; then
            fusionne=1
            for i in "${!LOTS[@]}"; do
                "$ETAT" "${LOTS[$i]}" FUSIONNE "train=$NOM" "fusion=$sha" || true
                kg_journal "${LOTS[$i]}" "${COMMITS[$i]}" "train:fusion" "-" "-" "FUSIONNE" "main=$sha"
            done
            echo "VERT $NOM -> main $sha"
            break
        fi
        echo "main a bougé pendant le train ($(head -c 200 /tmp/train-push.$$)) : on remonte le train"; rm -f /tmp/train-push.$$
        continue
    fi
    # rouge : bissection du lot fautif (préfixes de lots)
    cause_rouge="$CAUSE"
    echo "ROUGE : $cause_rouge"
    lo=1; hi=${#LOTS[@]}
    while (( lo < hi )); do
        mid=$(( (lo + hi) / 2 ))
        assembler "$mid"; arc=$?
        if (( arc == 0 )); then preparer_env && jouer; rc2=$?; else rc2=0; fi
        if (( rc2 == 1 )); then hi=$mid; else lo=$((mid + 1)); fi
    done
    if (( lo == 1 )); then
        # Le premier lot est désigné : main seul serait-il déjà rouge ? Alors aucun lot n'est fautif.
        assembler 0 && preparer_env && jouer; rc3=$?
        if (( rc3 == 1 )); then
            echo "main seul est rouge ($CAUSE) : aucun lot n'est renvoyé"
            rendre_aux_acceptes
            kg_escalade train "$NOM : main rouge sans lot ($CAUSE)"
            kg_journal train "-" "train" "-" "-" "MAIN_ROUGE" "$CAUSE"
            nettoyer; exit 1
        fi
    fi
    retirer $((lo - 1)) "$cause_rouge (lot fautif désigné par bissection du train $NOM)"
done
rm -f /tmp/train-push.$$

if (( fusionne == 1 )); then
    nettoyer
    pousser_github "$sha" "$NOM" || echo "push GitHub en attente"
    exit 0
fi
nettoyer
echo "train $NOM abandonné"
exit 1
