#!/usr/bin/env bash
# Bibliothèque commune du conducteur K-GED (à sourcer, pas à lancer).
# Tous les chemins se règlent par l'environnement : le banc d'essai travaille dans un dossier
# temporaire, jamais dans /srv/lots.
#   KGED_LOTS     racine des lots            (défaut /srv/lots)
#   KGED_ETAT     états JSON, journal        (défaut $KGED_LOTS/etat)
#   KGED_FILE     tickets de la file de porte (défaut $KGED_LOTS/file)
#   KGED_OUTILS   dossier des scripts        (défaut : celui de ce fichier)

KGED_LOTS="${KGED_LOTS:-/srv/lots}"
KGED_ETAT="${KGED_ETAT:-$KGED_LOTS/etat}"
KGED_FILE="${KGED_FILE:-$KGED_LOTS/file}"
KGED_OUTILS="${KGED_OUTILS:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)}"
KGED_JOURNAL="${KGED_JOURNAL:-$KGED_ETAT/journal.tsv}"
KGED_ESCALADE="${KGED_ESCALADE:-$KGED_ETAT/ESCALADE.md}"
export KGED_LOTS KGED_ETAT KGED_FILE KGED_OUTILS KGED_JOURNAL KGED_ESCALADE

kg_iso() { date -Iseconds; }

# Nom de lot sûr (sert de nom de fichier et de base de données).
kg_lot_valide() { [[ "$1" =~ ^[a-z0-9][a-z0-9_.-]{0,60}$ ]]; }

# kg_journal <lot> <sha> <etape> <duree_s> <attente_s> <resultat> [detail]
# Une ligne par étape dans journal.tsv, sous verrou (plusieurs processus y écrivent).
kg_journal() {
    mkdir -p "$(dirname "$KGED_JOURNAL")"
    local detail="${7:-}"
    detail="${detail//$'\t'/ }"; detail="${detail//$'\n'/ }"
    (
        flock 8
        if [[ ! -s "$KGED_JOURNAL" ]]; then
            printf 'date\tlot\tsha\tetape\tduree_s\tattente_s\tresultat\tdetail\n' >> "$KGED_JOURNAL"
        fi
        printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$(kg_iso)" "$1" "${2:-"-"}" "$3" "${4:--}" "${5:--}" "$6" "$detail" >> "$KGED_JOURNAL"
    ) 8>>"$KGED_JOURNAL.lock"
}

# kg_escalade <lot> <cause> : ajoute une ligne à ESCALADE.md (jamais réécrite, jamais vidée).
kg_escalade() {
    mkdir -p "$(dirname "$KGED_ESCALADE")"
    local cause="${2//$'\n'/ }"
    (
        flock 8
        if [[ ! -s "$KGED_ESCALADE" ]]; then
            printf '# Escalade conducteur\n\nUne ligne par blocage : date, lot, cause. Le pilote les traite dans l'"'"'heure.\n\n' >> "$KGED_ESCALADE"
        fi
        printf -- '- %s — **%s** — %s\n' "$(kg_iso)" "$1" "$cause" >> "$KGED_ESCALADE"
    ) 8>>"$KGED_ESCALADE.lock"
}

# kg_fait_reconnu <lot> <fichier-etat.md> : le « FAIT <lot> » de l'agent est reconnu où qu'il soit
# dans la ligne (début, milieu, après une date ou un « — »). Le nom du lot ne doit pas être le
# préfixe d'un autre mot (FAIT cl-contre n'est pas FAIT cl-contre3).
# Le lot peut être donné avec ou sans préfixe cl-/dc- (la ligne de l'agent porte l'id court).
kg_fait_reconnu() {
    local lot="$1" fichier="$2" court
    [[ -f "$fichier" ]] || return 1
    court="${lot#cl-}"; court="${court#dc-}"
    local motif
    motif="(^|[^[:alnum:]_])FAIT[[:space:]]+((cl-|dc-)?${court})([^[:alnum:]_-]|$)"
    # Les lignes du lanceur (relance, verdicts, bascule) citent « FAIT <lot> » dans leur message :
    # elles ne sont jamais le FAIT de l'agent (sinon la relance suivante se croit terminée).
    grep -Ev -- '(relance [0-9]+/[0-9]+|INACHEV|BLOQU|PREUVE [^[:space:]]+ à|sans ligne « FAIT|bascule DeepCode)' "$fichier" \
        | grep -Eq -- "$motif"
}

# kg_vendor_refuser <racine> : code 0 (= refus) si vendor est un lien symbolique ou si son autoload
# charge le src d'un autre dossier. Composer résout alors __DIR__ vers le dossier d'origine : la
# suite jouerait le code d'un autre lot. Il faut cp -a vendor puis composer dump-autoload -o.
kg_vendor_refuser() {
    local racine="$1" v="$1/vendor" reel
    if [[ -L "$v" ]]; then
        echo "REFUS : vendor est un lien symbolique ($v -> $(readlink "$v")) ; Composer chargerait le src du dossier d'origine. Faire : rm vendor && cp -a <source>/vendor vendor && composer dump-autoload -o" >&2
        return 0
    fi
    if [[ -d "$v" ]]; then
        reel="$(cd "$v" && pwd -P)"
        if [[ "$reel" != "$(cd "$racine" && pwd -P)/vendor" ]]; then
            echo "REFUS : vendor résout vers $reel, hors de $racine" >&2
            return 0
        fi
        # Un sous-dossier de vendor/composer en lien symbolique trahit la même chose.
        if [[ -L "$v/composer" || -L "$v/autoload.php" ]]; then
            echo "REFUS : vendor/composer ou vendor/autoload.php est un lien symbolique" >&2
            return 0
        fi
    fi
    return 1
}

# kg_vendor_copier <source> <destination-racine> : copie réelle puis autoload recalculé.
# (cp -a, jamais cp -al : composer réécrit les fichiers d'autoload en place, des liens durs
# modifieraient aussi la source.)
kg_vendor_copier() {
    local src="$1" dst="$2"
    [[ -d "$src" && ! -L "$src" ]] || { echo "vendor source invalide : $src" >&2; return 1; }
    rm -rf "$dst/vendor"
    cp -a "$src" "$dst/vendor"
    if [[ -f "$dst/composer.json" ]] && command -v composer >/dev/null 2>&1; then
        # Sous systemd (garde, train) HOME n'est pas posé : Composer refuse alors de tourner.
        (cd "$dst" && HOME="${HOME:-/root}" COMPOSER_HOME="${COMPOSER_HOME:-${HOME:-/root}/.config/composer}" \
            COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o -q --no-interaction) || return 1
    fi
}
