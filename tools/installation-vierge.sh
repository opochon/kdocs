#!/usr/bin/env bash
# K-GED — vérification d'une INSTALLATION NEUVE sur les minimums annoncés.
#
# Rejoue, dans des conteneurs podman VIERGES (aucun volume, aucune base réutilisée) :
#   1. PHP 8.4 (image officielle + pdo_mysql) et MariaDB 10.11 ;
#   2. l'installation complète (`tools/installer.php`) avec compte admin ;
#   3. la connexion réelle par HTTP (cookie de session + jeton CSRF) ;
#   4. un dépôt réel (`POST /deposer`, multipart) et son enregistrement dans la file d'ingestion.
#
#   5. deux PDF jusqu’au rendu Chromium, à la recherche et au refus par dossier. Tout écart produit un
# message nommé. Les conteneurs, le réseau et les fichiers temporaires sont retirés à la sortie.
#
# Usage : tools/installation-vierge.sh
# Variable facultative : KGED_PHP_IMAGE (image PHP 8.4 avec l'extension pdo_mysql déjà installée).
set -uo pipefail

RACINE=$(cd "$(dirname "$0")/.." && pwd)
BASE=gedv2_test
ADMIN=admin@example.test
MOTDEPASSE=motdepasse-fictif

TAG=$$-$(date +%s)
DB=kged-vierge-db-$TAG
WEB=kged-vierge-web-$TAG
RESEAU=kged-vierge-net-$TAG
TMP=$(mktemp -d "${TMPDIR:-/tmp}/kged-vierge.XXXXXX") || exit 1
FONDS=$TMP/fonds
SECURITE=$TMP/securite
INSTANTANES=$TMP/instantanes
DEPOT=$TMP/depot
JOURNAL=$TMP/curl

IMAGE_PHP=${KGED_PHP_IMAGE:-localhost/kged-verif-php84-composer:latest}
IMAGE_DB=docker.io/library/mariadb:10.11

echec() {
    echo "INSTALLATION VIERGE : ÉCHEC — $*" >&2
    exit 1
}

nettoyer() {
    local code=$?
    if [ "$code" -ne 0 ]; then
        echo "--- journaux du serveur web ---" >&2
        podman logs "$WEB" 2>&1 | tail -40 >&2 || true
        echo "--- journaux de MariaDB ---" >&2
        podman logs "$DB" 2>&1 | tail -20 >&2 || true
    fi
    podman rm -f "$WEB" >/dev/null 2>&1 || true
    podman rm -f "$DB" >/dev/null 2>&1 || true
    podman network rm -f "$RESEAU" >/dev/null 2>&1 || true
    rm -rf "$TMP"
    exit "$code"
}
trap nettoyer EXIT INT TERM

command -v podman >/dev/null 2>&1 || echec "podman est requis (conteneurs PHP 8.4 et MariaDB 10.11)"
command -v curl >/dev/null 2>&1 || echec "curl est requis (connexion et dépôt réels par HTTP)"

echo "== 1/6 images"
# L'image php:8.4-cli officielle n'embarque pas pdo_mysql. On construit UNE fois une image dédiée,
# réutilisée ensuite : le contrôle reste rejouable et ne dépend pas de l'extension du poste.
if ! podman image exists "$IMAGE_PHP"; then
    echo "construction de $IMAGE_PHP (php:8.4-cli + pdo_mysql + composer, une seule fois)…"
    mkdir -p "$TMP/image"
    cat > "$TMP/image/Containerfile" <<'CONTAINERFILE'
FROM docker.io/library/php:8.4-cli
RUN apt-get update && apt-get install -y --no-install-recommends unzip git && rm -rf /var/lib/apt/lists/* \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql
COPY --from=docker.io/library/composer:2 /usr/bin/composer /usr/local/bin/composer
CONTAINERFILE
    podman build -t "$IMAGE_PHP" -f "$TMP/image/Containerfile" "$TMP/image" >/dev/null \
        || echec "construction de l'image PHP 8.4 + pdo_mysql impossible"
fi
podman image exists "$IMAGE_DB" || podman pull "$IMAGE_DB" >/dev/null 2>&1 \
    || echec "image MariaDB 10.11 indisponible"

mkdir -p "$FONDS" "$SECURITE" "$INSTANTANES" "$DEPOT" "$JOURNAL"
mkdir -p "$TMP/app"
cp -a "$RACINE"/{src,tools,agent,public,migrations,templates,produit.json,composer.json,composer.lock} "$TMP/app/" || echec "copie de l’application"
if [ -f "$RACINE/vendor/autoload.php" ]; then
    cp -a "$RACINE/vendor" "$TMP/app/" || echec "copie des dépendances"
fi
# Couche de test dérivée aussi pour une image PHP fournie par le poste.
mkdir -p "$TMP/moteurs"
cat > "$TMP/moteurs/Containerfile" <<'CONTAINERFILE'
ARG BASE_PHP
FROM ${BASE_PHP}
RUN apt-get update && apt-get install -y --no-install-recommends python3-venv poppler-utils tesseract-ocr tesseract-ocr-fra chromium-headless-shell && rm -rf /var/lib/apt/lists/*
RUN python3 -m venv /opt/pdf && /opt/pdf/bin/pip install pymupdf==1.26.7 playwright==1.55.0
ENV PATH="/opt/pdf/bin:$PATH"
CONTAINERFILE
podman build --build-arg BASE_PHP="$IMAGE_PHP" -t "localhost/kged-chaine-84" "$TMP/moteurs" >/dev/null \
    || echec "construction des moteurs PDF, OCR et Chromium"
IMAGE_PHP=localhost/kged-chaine-84

podman network create "$RESEAU" >/dev/null 2>&1 || echec "création du réseau podman impossible"

echo "== 2/6 MariaDB 10.11 et PHP 8.4"
podman run -d --name "$DB" --network "$RESEAU" \
    -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 \
    "$IMAGE_DB" >/dev/null 2>&1 || echec "démarrage de MariaDB impossible"

pret=0
for _ in $(seq 1 60); do
    # `-h127.0.0.1` force TCP : l'entrypoint MariaDB démarre d'abord un serveur TEMPORAIRE sur socket
    # (port 0) pendant l'initialisation. Un `SELECT 1` par socket répondrait trop tôt, puis le vrai
    # serveur redémarrerait et l'installateur verrait « Connection refused ».
    if podman exec "$DB" mariadb -h127.0.0.1 -P3306 -uroot -e 'SELECT 1' >/dev/null 2>&1; then pret=1; break; fi
    sleep 1
done
[ "$pret" -eq 1 ] || echec "MariaDB 10.11 n'a pas répondu en 60 s"

podman exec -i "$DB" mariadb -uroot >/dev/null 2>&1 <<SQL || echec "création du compte de base impossible"
CREATE USER 'ged'@'%' IDENTIFIED BY '$MOTDEPASSE';
GRANT ALL PRIVILEGES ON *.* TO 'ged'@'%' WITH GRANT OPTION;
FLUSH PRIVILEGES;
SQL

ENV=(
    -e DB_HOST="$DB" -e DB_PORT=3306 -e DB_NAME="$BASE"
    -e DB_USER=ged -e DB_PASS="$MOTDEPASSE"
    -e APP_ENV=prod -e APP_URL=http://127.0.0.1
    -e CMD4_PYTHON=/opt/pdf/bin/python3 -e TESSERACT_LANGUES=fra
    -e STORAGE_ROOT=/fonds -e SECURITE_DOSSIER=/securite
    -e INSTANTANES_ROOT=/instantanes -e DEPOT_SEPARE=/depot
)
VOLUMES=(
    -v "$TMP/app":/app
    -v "$FONDS":/fonds
    -v "$SECURITE":/securite
    -v "$INSTANTANES":/instantanes
    -v "$DEPOT":/depot
)

podman run --rm "$IMAGE_PHP" php -r 'echo "PHP ", PHP_VERSION, PHP_EOL; exit((int) (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80500));' || echec "PHP 8.4 requis"
podman exec "$DB" mariadb -uroot -N -e 'SELECT VERSION()' | grep '^10\.11\.' || echec "MariaDB 10.11 requise"

echo "== 3/6 dépendances (composer install sous PHP 8.4) puis installation complète"
podman run --rm --security-opt label=disable -v "$TMP/app":/app -w /app "$IMAGE_PHP" \
        composer install --no-dev --no-interaction --prefer-dist --no-progress > "$JOURNAL/composer.log" 2>&1 \
        || { cat "$JOURNAL/composer.log" >&2; echec "composer install a échoué sous PHP 8.4"; }

podman run --rm --security-opt label=disable --network "$RESEAU" "${VOLUMES[@]}" "${ENV[@]}" \
    -w /app "$IMAGE_PHP" php tools/installer.php "$BASE" \
    --admin="$ADMIN" --motdepasse="$MOTDEPASSE" > "$JOURNAL/installation.log" 2>&1 \
    || { cat "$JOURNAL/installation.log" >&2; echec "tools/installer.php a échoué"; }
grep -q 'Installation de « '"$BASE"' » : 39 tables' "$JOURNAL/installation.log" \
    || { cat "$JOURNAL/installation.log" >&2; echec "le bilan d'installation ne nomme pas les 39 tables"; }

echo "== 4/6 connexion et dépôt par HTTP"
podman run -d --name "$WEB" --security-opt label=disable --network "$RESEAU" "${VOLUMES[@]}" "${ENV[@]}" \
    -w /app -p 127.0.0.1::8080 "$IMAGE_PHP" \
    php -S 0.0.0.0:8080 -t public public/index.php >/dev/null 2>&1 \
    || echec "démarrage du serveur web impossible"
PORT=$(podman port "$WEB" 8080/tcp | sed 's/.*://')
[ -n "$PORT" ] || echec "port HTTP du conteneur introuvable"
URL=http://127.0.0.1:$PORT

sante=0
for _ in $(seq 1 30); do
    if curl -fsS "$URL/sante" -o "$JOURNAL/sante.json" 2>/dev/null; then sante=1; break; fi
    sleep 1
done
[ "$sante" -eq 1 ] || echec "/sante ne répond pas"

JAR=$JOURNAL/cookies.txt
curl -fsS -c "$JAR" "$URL/connexion" -o "$JOURNAL/connexion.html" || echec "GET /connexion a échoué"
CSRF=$(grep -o 'name="csrf" value="[^"]*"' "$JOURNAL/connexion.html" | head -1 | sed 's/.*value="//;s/"$//')
[ -n "$CSRF" ] || echec "jeton CSRF de connexion absent"

CODE=$(curl -sS -b "$JAR" -c "$JAR" -D "$JOURNAL/connexion.entetes" -o /dev/null \
    -w '%{http_code}' -X POST "$URL/connexion" \
    --data-urlencode "identifiant=$ADMIN" \
    --data-urlencode "mot_de_passe=$MOTDEPASSE" \
    --data-urlencode "csrf=$CSRF")
[ "$CODE" = "303" ] || echec "connexion refusée (HTTP $CODE)"
grep -qi '^Location: /a-traiter' "$JOURNAL/connexion.entetes" || echec "la connexion ne redirige pas vers /a-traiter"
grep -q 'gedv2_session' "$JAR" || echec "aucune session ouverte après connexion"

curl -fsS -b "$JAR" -c "$JAR" "$URL/deposer" -o "$JOURNAL/deposer.html" || echec "GET /deposer a échoué"
CSRF=$(grep -o 'name="csrf" value="[^"]*"' "$JOURNAL/deposer.html" | head -1 | sed 's/.*value="//;s/"$//')
[ -n "$CSRF" ] || echec "jeton CSRF du dépôt absent"
printf 'Pièce fictive de vérification d’installation neuve.\n' > "$JOURNAL/piece.txt"

CODE=$(curl -sS -b "$JAR" -c "$JAR" -D "$JOURNAL/depot.entetes" -o /dev/null \
    -w '%{http_code}' -X POST "$URL/deposer" \
    -F "csrf=$CSRF" -F "fichiers[]=@$JOURNAL/piece.txt;type=text/plain")
[ "$CODE" = "303" ] || echec "dépôt refusé (HTTP $CODE)"
grep -qi '^Location: /deposer?recu=1' "$JOURNAL/depot.entetes" || echec "le dépôt n'a pas été accepté (recu=1 absent)"

echo "== 5/6 contrôle en base"
TABLES=$(podman exec "$DB" mariadb -uroot -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$BASE'")
COMPTES=$(podman exec "$DB" mariadb -uroot -N -B -e "SELECT COUNT(*) FROM $BASE.comptes")
TRAVAUX=$(podman exec "$DB" mariadb -uroot -N -B -e "SELECT COUNT(*) FROM $BASE.ingestion_travaux")
[ "$TABLES" = "39" ] || echec "39 tables attendues, $TABLES trouvées"
[ "$COMPTES" -ge 1 ] || echec "aucun compte admin après installation"
[ "$TRAVAUX" -ge 1 ] || echec "aucun travail d'ingestion après le dépôt"

echo "== 6/6 chaîne documentaire en production"
podman exec "$WEB" python3 tools/chaine-vierge.py "$ADMIN" "$MOTDEPASSE" || echec "chaîne documentaire (voir maillon ci-dessus)"

echo "INSTALLATION VIERGE : OK — PHP 8.4, MariaDB 10.11, $TABLES tables, $COMPTES compte, $TRAVAUX travail, connexion et dépôt réels."
