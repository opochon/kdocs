#!/usr/bin/env bash
# Banc comparatif K-GED / Paperless-ngx — installation Paperless-ngx en conteneur.
#
#   tools/banc/paperless.sh start|stop|status|logs|reset|exec <commande...>
#
# Tout est hors du dépôt : $PAPERLESS_BANC_HOME (défaut ~/banc-paperless).
# Le script ne pose que des conteneurs et des dossiers ; aucune donnée du corpus
# n'est copiée dans le dépôt. Image épinglée : paperlessngx/paperless-ngx:3.5.1.
# Port 8010 uniquement (jamais 8000/8080/8091 : services du poste).
set -euo pipefail

BASE="${PAPERLESS_BANC_HOME:-$HOME/banc-paperless}"
VERSION="${PAPERLESS_VERSION:-3.5.1}"
IMAGE="docker.io/paperlessngx/paperless-ngx:${VERSION}"
VALKEY_IMAGE="docker.io/valkey/valkey:9.2.1-alpine"
POD="banc-paperless"
APP="banc-paperless-app"
BROKER="banc-paperless-valkey"
PORT="${PAPERLESS_PORT:-8010}"
SECRETS="$BASE/secrets.env"

mkdir -p "$BASE"/{data,media,consume,export,redis,results,work}
chmod 700 "$BASE"

log() { printf '[banc-paperless] %s\n' "$*"; }
die() { printf '[banc-paperless] ERREUR : %s\n' "$*" >&2; exit 1; }

# Secrets stables entre deux démarrages : le mot de passe admin et la clé Django
# ne doivent pas changer au gré des redémarrages.
if [[ ! -f "$SECRETS" ]]; then
    umask 077
    {
        printf 'PAPERLESS_ADMIN_PASSWORD=%s\n' "$(openssl rand -hex 24)"
        printf 'PAPERLESS_SECRET_KEY=%s\n' "$(openssl rand -hex 48)"
    } > "$SECRETS"
fi
# shellcheck disable=SC1090
source "$SECRETS"

admin_password() {
    # Le secret n'est jamais affiché : seul le script de mesure le lit.
    printf '%s' "${PAPERLESS_ADMIN_PASSWORD:?secret admin absent}"
}

wait_http() {
    local essais=90
    for ((i = 1; i <= essais; i++)); do
        if curl -fsS --max-time 2 "http://127.0.0.1:${PORT}/api/" >/dev/null 2>&1; then
            return 0
        fi
        sleep 1
    done
    return 1
}

demarrer_broker() {
    if podman container exists "$BROKER" 2>/dev/null; then
        podman start "$BROKER" >/dev/null
    else
        podman run -d --pod "$POD" --name "$BROKER" \
            -v "$BASE/redis:/data:Z" \
            "$VALKEY_IMAGE" valkey-server --appendonly yes >/dev/null
    fi
}

demarrer_app() {
    if podman container exists "$APP" 2>/dev/null; then
        podman start "$APP" >/dev/null
    else
        podman run -d --pod "$POD" --name "$APP" \
            -e "PAPERLESS_REDIS=redis://127.0.0.1:6379" \
            -e "PAPERLESS_DBENGINE=sqlite" \
            -e "PAPERLESS_URL=http://127.0.0.1:${PORT}" \
            -e "PAPERLESS_SECRET_KEY=${PAPERLESS_SECRET_KEY}" \
            -e "PAPERLESS_ADMIN_USER=banc" \
            -e "PAPERLESS_ADMIN_PASSWORD=${PAPERLESS_ADMIN_PASSWORD}" \
            -e "PAPERLESS_ADMIN_MAIL=banc@example.invalid" \
            -e "PAPERLESS_TIME_ZONE=Europe/Zurich" \
            -e "PAPERLESS_OCR_LANGUAGE=fra+eng" \
            -e "PAPERLESS_OCR_MODE=skip" \
            -e "PAPERLESS_DATE_PARSER_LANGUAGES=fr" \
            -e "PAPERLESS_ARCHIVE_FILE_GENERATION=never" \
            -e "PAPERLESS_TASK_WORKERS=2" \
            -e "PAPERLESS_THREADS_PER_WORKER=2" \
            -e "PAPERLESS_CLASSIFIER_MATCH_THRESHOLD=0.3" \
            -e "PAPERLESS_TRAIN_TASK_CRON=disable" \
            -e "PAPERLESS_ENABLE_UPDATE_CHECK=false" \
            -e "PAPERLESS_WEBSERVER_WORKERS=1" \
            -e "USERMAP_UID=1000" \
            -e "USERMAP_GID=1000" \
            -v "$BASE/data:/usr/src/paperless/data:Z" \
            -v "$BASE/media:/usr/src/paperless/media:Z" \
            -v "$BASE/consume:/usr/src/paperless/consume:Z" \
            -v "$BASE/export:/usr/src/paperless/export:Z" \
            "$IMAGE" >/dev/null
    fi
}

cmd_start() {
    podman pod exists "$POD" 2>/dev/null || podman pod create --name "$POD" \
        -p "127.0.0.1:${PORT}:8000" >/dev/null
    for image in "$IMAGE" "$VALKEY_IMAGE"; do
        podman image exists "$image" 2>/dev/null || podman pull "$image" >/dev/null
    done
    demarrer_broker
    demarrer_app
    wait_http || die "Paperless ne répond pas sur http://127.0.0.1:${PORT}/api/ (voir '$0 logs')"
    log "Paperless-ngx ${VERSION} prêt sur http://127.0.0.1:${PORT} (données : $BASE)"
}

cmd_stop() {
    for c in "$APP" "$BROKER"; do
        if podman container exists "$c" 2>/dev/null; then
            podman stop "$c" >/dev/null 2>&1 || true
        fi
    done
    log "conteneurs arrêtés"
}

cmd_status() {
    printf 'base : %s\n' "$BASE"
    printf 'image : %s\n' "$IMAGE"
    podman pod exists "$POD" 2>/dev/null && podman pod ps --filter "name=$POD" --format 'pod : {{.Name}} {{.Status}}' || echo 'pod : absent'
    for c in "$APP" "$BROKER"; do
        if podman container exists "$c" 2>/dev/null; then
            podman ps -a --filter "name=$c" --format 'conteneur : {{.Names}} {{.Status}}'
        else
            printf 'conteneur : %s absent\n' "$c"
        fi
    done
    if curl -fsS --max-time 2 "http://127.0.0.1:${PORT}/api/" >/dev/null 2>&1; then
        echo "api : http://127.0.0.1:${PORT}/api/ répond"
    else
        echo "api : ne répond pas"
    fi
}

cmd_logs() {
    podman logs --tail "${2:-120}" "$APP"
}

# Remise à zéro du banc (jamais le corpus ni la référence) : utile pour rejouer
# le protocole sans relire d'anciens documents. Les secrets restent en place.
cmd_reset() {
    cmd_stop
    for c in "$APP" "$BROKER"; do
        podman container exists "$c" 2>/dev/null && podman rm -f "$c" >/dev/null || true
    done
    podman pod exists "$POD" 2>/dev/null && podman pod rm -f "$POD" >/dev/null || true
    find "$BASE/data" -mindepth 1 -maxdepth 1 -exec rm -rf -- {} +
    find "$BASE/media" -mindepth 1 -maxdepth 1 -exec rm -rf -- {} +
    find "$BASE/consume" -mindepth 1 -maxdepth 1 -exec rm -rf -- {} +
    find "$BASE/redis" -mindepth 1 -maxdepth 1 -exec rm -rf -- {} +
    log "banc remis à zéro (corpus et reference.json conservés)"
}

case "${1:-}" in
    start) cmd_start ;;
    stop) cmd_stop ;;
    status) cmd_status ;;
    logs) cmd_logs "$@" ;;
    reset) cmd_reset ;;
    exec)
        shift
        [[ $# -gt 0 ]] || die "exec attend une commande"
        podman exec "$APP" "$@"
        ;;
    secret)
        admin_password
        ;;
    *)
        cat >&2 <<EOF
Usage : $0 {start|stop|status|logs|reset|exec <commande...>|secret}
  start   démarre le pod (port $PORT) et attend l'API
  stop    arrête les conteneurs sans effacer les données
  status  état du pod, des conteneurs et de l'API
  logs    dernières lignes du conteneur Paperless
  reset   efface les données du banc (corpus et référence conservés)
  exec    exécute une commande dans le conteneur Paperless (ex. document_create_classifier)
  secret  affiche le mot de passe admin local (pour outils de mesure)
EOF
        exit 64
        ;;
esac
