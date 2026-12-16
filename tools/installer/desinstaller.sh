#!/usr/bin/env bash
# K-GED — désinstallation du service et du code sur Ubuntu Server 24.04.
#
# Retire :
#   - les tâches planifiées K-GED du crontab de www-data (veille, instantanés, sauvegarde, ingestion) ;
#   - le site Apache kged et son pool PHP-FPM, puis arrête Apache et PHP-FPM ;
#   - le code déployé sous /opt/kged (versions, lien courant, Composer, environnement Python).
#
# NE TOUCHE JAMAIS :
#   - /srv/kged (fonds documentaire, sauvegardes, versions, instantanés, sécurité, travail…) ;
#   - la base MariaDB (aucune table, aucune ligne, aucune base supprimée) ;
#   - /etc/kged/instance.env ni /etc/ssl/kged (configuration conservée pour une réinstallation).
#
# Usage : sudo tools/installer/desinstaller.sh [--confirmer]

set -Eeuo pipefail
umask 022

LOG=/var/log/kged-desinstallation.log
OPT=/opt/kged
COURANT="$OPT/courant"
ETC=/etc/kged
ENVFILE="$ETC/instance.env"
DATA=/srv/kged
APACHE_CONF=/etc/apache2/sites-available/kged.conf
POOL_FPM=/etc/php/8.4/fpm/pool.d/kged.conf
PHP=/usr/bin/php8.4
WSUSER=www-data

CONFIRMER=0

usage() {
    cat <<'EOF'
K-GED — désinstallation du service et du code (Ubuntu Server 24.04)

Usage :
  sudo tools/installer/desinstaller.sh [--confirmer]

Retire le site Apache, le pool PHP-FPM, les tâches planifiées K-GED et le code /opt/kged.
NE TOUCHE JAMAIS à /srv/kged (fonds, sauvegardes, versions) ni à la base MariaDB.
Sans --confirmer, la commande demande une confirmation si un terminal est ouvert.
EOF
}

journal() {
    local ligne
    ligne="[$(date '+%Y-%m-%d %H:%M:%S')] $*"
    printf '%s\n' "$ligne" >> "$LOG"
    printf '%s\n' "$ligne"
}

echec() {
    journal "ÉCHEC : $*" >&2
    exit 1
}

est_systemd() {
    [ -d /run/systemd/system ] && command -v systemctl >/dev/null 2>&1
}

while [ $# -gt 0 ]; do
    case "$1" in
        --confirmer) CONFIRMER=1 ;;
        --help|-h) usage; exit 0 ;;
        *) echo "désinstallateur : option inconnue « $1 » (voir --help)" >&2; exit 1 ;;
    esac
    shift
done

if [ "$(id -u)" -ne 0 ]; then
    echo "désinstallateur : root requis (sudo tools/installer/desinstaller.sh)" >&2
    exit 1
fi
if [ ! -e "$LOG" ]; then
    touch "$LOG"
    chmod 600 "$LOG"
fi

if [ "$CONFIRMER" -ne 1 ]; then
    if [ -t 0 ]; then
        printf 'Retirer le service et le code K-GED (le fonds /srv/kged et la base MariaDB sont conservés) ? [oui/NON] '
        read -r reponse
        if [ "$reponse" != "oui" ] && [ "$reponse" != "OUI" ] && [ "$reponse" != "o" ]; then
            echo "Désinstallation annulée." >&2
            exit 1
        fi
    else
        echec "confirmation requise : relancez avec --confirmer"
    fi
fi

journal "────────────────────────────────────────────────────────────────────"
journal "Désinstallation K-GED — $(date '+%Y-%m-%d %H:%M:%S %Z')"

# ------------------------------------------------------------------ 1. tâches planifiées
base=""
if [ -f "$ENVFILE" ]; then
    base=$(grep -E '^DB_NAME=' "$ENVFILE" 2>/dev/null | tail -n 1 | cut -d= -f2- || true)
fi

if [ -x "$PHP" ] && [ -f "$COURANT/tools/sauvegarde.php" ]; then
    if runuser -u "$WSUSER" -- env GED_ENV="$ENVFILE" "$PHP" "$COURANT/tools/sauvegarde.php" --retirer >/dev/null 2>&1; then
        journal "Tâche de sauvegarde retirée du crontab de $WSUSER."
    fi
fi
if [ -x "$PHP" ] && [ -f "$COURANT/tools/tache.php" ]; then
    args=(veille --retirer)
    if [ -n "$base" ]; then
        args+=("--base=$base")
    fi
    if runuser -u "$WSUSER" -- env GED_ENV="$ENVFILE" "$PHP" "$COURANT/tools/tache.php" "${args[@]}" >/dev/null 2>&1; then
        journal "Tâche de veille retirée du crontab de $WSUSER."
    fi
fi

if command -v runuser >/dev/null 2>&1; then
    tmp=$(mktemp)
    tmp2=$(mktemp)
    runuser -u "$WSUSER" -- crontab -l >"$tmp" 2>/dev/null || true
    grep -v -e '# K-GED ingestion' -e '# GEDv2 veille' -e 'mise-a-jour.php' "$tmp" > "$tmp2" || true
    if ! cmp -s "$tmp" "$tmp2"; then
        if runuser -u "$WSUSER" -- crontab - < "$tmp2" >/dev/null 2>&1; then
            journal "Dernières lignes K-GED retirées du crontab de $WSUSER."
        else
            rm -f "$tmp" "$tmp2"
            echec "nettoyage du crontab de $WSUSER impossible"
        fi
    fi
    rm -f "$tmp" "$tmp2"
fi

# Lanceur privilégié, règle sudoers et tâche cron automatique de la mise à jour.
rm -f /usr/local/sbin/kged-maj
rm -f /etc/sudoers.d/kged-maj
rm -f /etc/cron.d/kged-maj
journal "Lanceur, règle sudoers et tâche cron de mise à jour retirés."

# ------------------------------------------------------------------ 2. service Apache et PHP-FPM
if [ -L /etc/apache2/sites-enabled/kged.conf ] || [ -f /etc/apache2/sites-enabled/kged.conf ]; then
    a2dissite -q kged >/dev/null 2>&1 || rm -f /etc/apache2/sites-enabled/kged.conf
    journal "Site Apache kged désactivé."
fi
if [ -f "$APACHE_CONF" ]; then
    rm -f "$APACHE_CONF"
    journal "Vhost Apache retiré : $APACHE_CONF."
fi
if [ -f "$POOL_FPM" ]; then
    rm -f "$POOL_FPM"
    journal "Pool PHP-FPM retiré : $POOL_FPM."
fi
if est_systemd; then
    systemctl disable apache2 >/dev/null 2>&1 || true
    systemctl stop apache2 >/dev/null 2>&1 || true
    systemctl disable php8.4-fpm >/dev/null 2>&1 || true
    systemctl stop php8.4-fpm >/dev/null 2>&1 || true
else
    if command -v apache2ctl >/dev/null 2>&1 && apache2ctl configtest >/dev/null 2>&1; then
        service apache2 reload >/dev/null 2>&1 || true
    fi
    service apache2 stop >/dev/null 2>&1 || true
    service php8.4-fpm stop >/dev/null 2>&1 || true
fi
journal "Services Apache et PHP-FPM arrêtés (la base MariaDB reste intacte)."

# ------------------------------------------------------------------ 3. code
if [ -e "$OPT" ]; then
    rm -rf -- "$OPT"
    journal "Code retiré : $OPT (versions, lien courant, Composer, environnement Python)."
else
    journal "Code déjà absent : $OPT."
fi

# ------------------------------------------------------------------ 4. ce qui est conservé
journal "CONSERVÉS INTACTS (jamais touchés par la désinstallation) :"
journal "  - $DATA (fonds documentaire, sauvegardes, versions, instantanés, sécurité)"
journal "  - la base MariaDB « ${base:-inconnue} » (aucune table, aucune ligne supprimée)"
journal "  - $ENVFILE et /etc/ssl/kged (configuration conservée pour une réinstallation)"
journal "Désinstallation terminée. Le fonds et la base restent exploitables et restaurables."
