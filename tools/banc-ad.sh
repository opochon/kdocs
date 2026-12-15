#!/usr/bin/env bash
# K-GED — banc Active Directory de TEST (R7).
#
# Conteneur podman JETABLE : domaine fictif GEDTEST.LAN, contrôleur Samba AD, 3 utilisateurs
# (alice, bob, carol désactivée), 2 groupes (GG-GED-Comptabilite, GG-GED-Direction, imbriqué),
# un compte de service (svc-ged). Aucun annuaire réel, aucun nom de client, aucune donnée persistée
# après `stop`.
#
# Usage :
#   tools/banc-ad.sh start     # construit l'image au besoin, démarre, attend LDAPS, expose SPN + KDC
#   tools/banc-ad.sh stop      # arrête ET supprime le conteneur et ses fichiers temporaires
#   tools/banc-ad.sh status    # conteneur en marche ?
#   tools/banc-ad.sh env       # exporte les variables pour les tests (à `eval`)
#
# Variables : BANC_AD_NOM (défaut kged-banc-ad), BANC_AD_PORT_LDAPS (1636), BANC_AD_PORT_LDAP (1389),
#             BANC_AD_PORT_KRB (1088 -> 88), BANC_AD_PORT_KPASSWD (1464 -> 464),
#             BANC_AD_IMAGE (localhost/kged-banc-ad:latest).
set -uo pipefail

RACINE=$(cd "$(dirname "$0")/.." && pwd)
NOM=${BANC_AD_NOM:-kged-banc-ad}
PORT_LDAPS=${BANC_AD_PORT_LDAPS:-1636}
PORT_LDAP=${BANC_AD_PORT_LDAP:-1389}
PORT_KRB=${BANC_AD_PORT_KRB:-1088}
PORT_KPASSWD=${BANC_AD_PORT_KPASSWD:-1464}
IMAGE=${BANC_AD_IMAGE:-localhost/kged-banc-ad:latest}
URL="ldaps://127.0.0.1:${PORT_LDAPS}"
BASE_DN='DC=GEDTEST,DC=LAN'
DOMAINE='GEDTEST.LAN'
ADMIN='Administrator@GEDTEST.LAN'
ADMIN_MDP='Banc-Admin-2026!'
SERVICE='svc-ged@GEDTEST.LAN'
SERVICE_MDP='Svc-Ged-2026!'
SPN='HTTP/ged.gedtest.lan'
KRB5_CONF="${TMPDIR:-/tmp}/kged-${NOM}-krb5.conf"
KEYTAB="${TMPDIR:-/tmp}/kged-${NOM}.keytab"

echec() { echo "BANC AD : ÉCHEC — $*" >&2; exit 1; }

construire() {
    local tmp
    tmp=$(mktemp -d "${TMPDIR:-/tmp}/kged-banc-ad.XXXXXX")
    cat > "$tmp/Containerfile" <<'CONTAINERFILE'
FROM docker.io/library/ubuntu:24.04
ENV DEBIAN_FRONTEND=noninteractive
ENV LDB_MODULES_PATH=/usr/lib/x86_64-linux-gnu/samba/ldb
RUN apt-get update && apt-get install -y --no-install-recommends \
        samba samba-ad-dc samba-ad-provision samba-dsdb-modules samba-vfs-modules winbind \
        smbclient ldap-utils ca-certificates tzdata \
    && rm -rf /var/lib/apt/lists/*
COPY entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh
EXPOSE 53 88 135 137 138 139 389 445 464 636 3268 3269
ENTRYPOINT ["/entrypoint.sh"]
CONTAINERFILE
    cat > "$tmp/entrypoint.sh" <<'ENTRYPOINT'
#!/bin/bash
set -e
if [ ! -f /var/lib/samba/private/sam.ldb ]; then
  rm -f /etc/samba/smb.conf
  samba-tool domain provision --use-rfc2307 --realm=GEDTEST.LAN --domain=GEDTEST \
    --adminpass='Banc-Admin-2026!' --server-role=dc --dns-backend=SAMBA_INTERNAL \
    --option="dns forwarder=1.1.1.1"
  samba-tool user create alice 'Alice-2026!'
  samba-tool user create bob 'Bob-2026!'
  samba-tool user create carol 'Carol-2026!'
  samba-tool user disable carol
  samba-tool user create svc-ged 'Svc-Ged-2026!'
  samba-tool group add GG-GED-Comptabilite
  samba-tool group add GG-GED-Direction
  samba-tool group addmembers GG-GED-Comptabilite alice
  samba-tool group addmembers GG-GED-Direction bob
  # Groupe imbriqué : alice est dans Comptabilité, elle-même membre de Direction.
  samba-tool group addmembers GG-GED-Direction GG-GED-Comptabilite
fi
exec samba -i --debug-stdout
ENTRYPOINT
    echo "construction de l'image Samba AD de test (une seule fois)…"
    podman build -t "$IMAGE" -f "$tmp/Containerfile" "$tmp" >/dev/null 2>&1 \
        || { rm -rf "$tmp"; echec "construction de l'image Samba AD impossible"; }
    rm -rf "$tmp"
}

attendre() {
    local pret=0
    for _ in $(seq 1 90); do
        if php -r '
            ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_NEVER);
            $c = @ldap_connect($argv[1]);
            if ($c === false) { exit(1); }
            ldap_set_option($c, LDAP_OPT_PROTOCOL_VERSION, 3);
            exit(@ldap_bind($c, $argv[2], $argv[3]) ? 0 : 1);
        ' "$URL" "$ADMIN" "$ADMIN_MDP" 2>/dev/null; then
            pret=1
            break
        fi
        sleep 1
    done
    [ "$pret" -eq 1 ] || echec "LDAPS n'a pas répondu en 90 s (voir : podman logs $NOM)"
}

case "${1:-start}" in
    start)
        command -v podman >/dev/null 2>&1 || echec "podman est requis"
        command -v php >/dev/null 2>&1 || echec "php (avec ext-ldap) est requis pour attendre le contrôleur"
        podman image exists "$IMAGE" || construire
        podman rm -f "$NOM" >/dev/null 2>&1 || true
        podman run -d --name "$NOM" --hostname dc1 \
            --privileged --security-opt label=disable --userns=host \
            -p "127.0.0.1:${PORT_LDAPS}:636" -p "127.0.0.1:${PORT_LDAP}:389" \
            -p "127.0.0.1:${PORT_KRB}:88" -p "127.0.0.1:${PORT_KPASSWD}:464" \
            "$IMAGE" >/dev/null 2>&1 || echec "démarrage du conteneur impossible"
        echo "Samba AD démarre (domaine $DOMAINE)…"
        attendre
        # SPN du service de la GED de test et keytab exporté, pour un vrai ticket Kerberos.
        podman exec "$NOM" samba-tool spn add "$SPN" svc-ged >/dev/null 2>&1 || true
        podman exec "$NOM" samba-tool domain exportkeytab /etc/kged.keytab \
            --principal="$SPN@$DOMAINE" >/dev/null 2>&1 || true
        podman cp "$NOM:/etc/kged.keytab" "$KEYTAB" >/dev/null 2>&1 || true
        if [ -f "$KEYTAB" ]; then chmod 600 "$KEYTAB"; fi
        cat > "$KRB5_CONF" <<EOF
[libdefaults]
    default_realm = $DOMAINE
    dns_lookup_kdc = false
    dns_lookup_realm = false
    rdns = false
    dns_canonicalize_hostname = false
    forwardable = true
[realms]
    $DOMAINE = {
        kdc = 127.0.0.1:$PORT_KRB
    }
[domain_realm]
    .gedtest.lan = $DOMAINE
    gedtest.lan = $DOMAINE
EOF
        chmod 600 "$KRB5_CONF"
        echo "BANC AD : PRÊT — $URL"
        echo "  admin      : $ADMIN / $ADMIN_MDP"
        echo "  alice      : alice@GEDTEST.LAN / Alice-2026!  (Comptabilité, Direction par imbrication)"
        echo "  bob        : bob@GEDTEST.LAN / Bob-2026!      (Direction)"
        echo "  carol      : DÉSACTIVÉE                      (refus attendu)"
        echo "  service    : $SERVICE / $SERVICE_MDP"
        echo "  base DN    : $BASE_DN"
        echo "  SSO Kerberos: SPN $SPN, KDC 127.0.0.1:$PORT_KRB, krb5.conf $KRB5_CONF, keytab $KEYTAB"
        echo "Pour les tests : eval \"\$(tools/banc-ad.sh env)\""
        ;;
    stop)
        podman rm -f "$NOM" >/dev/null 2>&1 || true
        rm -f "$KRB5_CONF" "$KEYTAB" "${TMPDIR:-/tmp}/kged-${NOM}.ccache"
        echo "BANC AD : arrêté et supprimé (aucune donnée conservée)."
        ;;
    status)
        if podman container exists "$NOM" >/dev/null 2>&1; then
            podman ps --filter "name=^/${NOM}$" --format '{{.Names}} {{.Status}}'
        else
            echo "BANC AD : arrêté."
        fi
        ;;
    env)
        cat <<ENV
export BANC_AD_URL='$URL'
export BANC_AD_BASE_DN='$BASE_DN'
export BANC_AD_ADMIN='$ADMIN'
export BANC_AD_ADMIN_MDP='$ADMIN_MDP'
export BANC_AD_SERVICE='$SERVICE'
export BANC_AD_SERVICE_MDP='$SERVICE_MDP'
export BANC_AD_ALICE='alice@GEDTEST.LAN'
export BANC_AD_ALICE_MDP='Alice-2026!'
export BANC_AD_BOB='bob@GEDTEST.LAN'
export BANC_AD_BOB_MDP='Bob-2026!'
export BANC_AD_CAROL='carol@GEDTEST.LAN'
export BANC_AD_CAROL_MDP='Carol-2026!'
export BANC_AD_SPN='$SPN'
export BANC_AD_KRB5_CONFIG='$KRB5_CONF'
export BANC_AD_KEYTAB='$KEYTAB'
export BANC_AD_KRB_PORT='$PORT_KRB'
ENV
        ;;
    *)
        echo "usage : tools/banc-ad.sh start|stop|status|env" >&2
        exit 2
        ;;
esac
