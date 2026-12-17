#!/usr/bin/env bash
# K-GED — test réel de l'installateur Ubuntu 24.04 dans un conteneur Podman.
#
# Rejoue dans un conteneur ubuntu:24.04 neuf (systemd non requis : l'installateur démarre les
# services via les scripts d'init) :
#   1. installation complète ;
#   2. seconde exécution (idempotence : aucun doublon, fichiers stables, données conservées) ;
#   3. mise à jour simulée avec un code cassé (/sante en échec) → retour arrière du lien vérifié ;
#   4. désinstallation → /opt/kged retiré, /srv/kged et la base MariaDB intacts.
#
# Le conteneur et les fichiers temporaires sont retirés à la sortie, sauf KGED_TEST_GARDER=1.
# Usage : tools/installer/tester-ubuntu.sh

set -Eeuo pipefail

RACINE=$(cd "$(dirname "$0")/../.." && pwd -P)
IMAGE=docker.io/library/ubuntu:24.04
TAG="$$-$(date +%s)"
CONTENEUR="kged-install-test-$TAG"
TMP=$(mktemp -d "${TMPDIR:-/tmp}/kged-install-test.XXXXXX")

DOMAINE=kged.localhost
BASE=kged_prod
ADMIN=admin@kged.localhost
MOTDEPASSE=MotDePasse-Test-2026
VERSION=$(sed -n 's/^[[:space:]]*"version"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$RACINE/produit.json" | head -n 1)
VERSION=${VERSION:-test}

echec_test() {
    echo "TEST INSTALLATEUR UBUNTU : ÉCHEC — $*" >&2
    exit 1
}

nettoyer() {
    local code=$?
    if [ "${KGED_TEST_GARDER:-0}" != "1" ]; then
        podman rm -f "$CONTENEUR" >/dev/null 2>&1 || true
        rm -rf "$TMP"
    else
        echo "Conteneur conservé : $CONTENEUR ; fichiers : $TMP" >&2
    fi
    exit "$code"
}
trap nettoyer EXIT INT TERM

command -v podman >/dev/null 2>&1 || echec_test "podman est requis"
command -v tar >/dev/null 2>&1 || echec_test "tar est requis"

exec_c() {
    podman exec "$CONTENEUR" "$@"
}

lancer_etape() {
    # $1 = description, $2 = fichier de sortie, reste = commande dans le conteneur
    local description="$1" sortie="$2"
    shift 2
    echo "→ $description"
    local code=0
    podman exec "$CONTENEUR" "$@" >"$sortie" 2>&1 || code=$?
    if [ "$code" -ne 0 ]; then
        echo "--- sortie de l'étape (code $code) ---" >&2
        cat "$sortie" >&2
        echo "--- journal d'installation dans le conteneur ---" >&2
        podman exec "$CONTENEUR" tail -80 /var/log/kged-install.log 2>/dev/null >&2 || true
        echec_test "$description"
    fi
    tail -n 12 "$sortie"
}

exec_installateur() {
    # $1 = description, $2 = fichier de sortie, $3 = source, $4 = version
    local description="$1" sortie="$2" source="$3" version="$4"
    shift 4
    lancer_etape "$description" "$sortie" \
        bash "$source/tools/installer/installer-ubuntu.sh" \
        --source="$source" --version="$version" --domaine="$DOMAINE" --base="$BASE" \
        --admin="$ADMIN" --motdepasse="$MOTDEPASSE" "$@"
}

valeur_sql() {
    exec_c mariadb --protocol=socket -uroot -N -B -e "$1"
}

sante_ok() {
    exec_c bash -lc "curl -fsS --max-time 10 --resolve $DOMAINE:443:127.0.0.1 --cacert /etc/ssl/kged/autorite-locale.crt https://$DOMAINE/sante -o /tmp/sante-controle.json" 2>/dev/null || return 1
    exec_c php8.4 -r '$j=json_decode(file_get_contents($argv[1]),true); exit(is_array($j) && ($j["app"]??"")==="gedv2" && !empty($j["niveaux"]) ? 0 : 1);' /tmp/sante-controle.json
}

echo "== Préparation du conteneur Podman $IMAGE"
podman image exists "$IMAGE" || podman pull "$IMAGE" >/dev/null 2>&1 || echec_test "image $IMAGE indisponible"
podman run -d --init --name "$CONTENEUR" --hostname kged-test --security-opt label=disable \
    "$IMAGE" sleep infinity >/dev/null 2>&1 || echec_test "démarrage du conteneur impossible"

exec_c mkdir -p /source
tar -C "$RACINE" \
    --exclude=.git --exclude=node_modules --exclude=vendor --exclude=var --exclude=storage \
    --exclude=.env --exclude=tests --exclude=recette --exclude=docs --exclude=clients \
    --exclude=agent-poste --exclude=test-results --exclude=playwright-report \
    -cf - . | podman exec -i "$CONTENEUR" tar -xf - -C /source \
    || echec_test "copie des sources dans le conteneur"

echo "== 1/6 Installation complète (version $VERSION)"
exec_installateur "installation complète" "$TMP/installation-1.log" /source "$VERSION"

[ "$(exec_c readlink /opt/kged/courant)" = "/opt/kged/$VERSION" ] \
    || echec_test "le lien /opt/kged/courant ne pointe pas vers /opt/kged/$VERSION"
[ "$(exec_c stat -c '%a' /etc/kged/instance.env)" = "600" ] \
    || echec_test "/etc/kged/instance.env n'est pas en mode 600"
[ "$(exec_c stat -c '%U' /etc/kged/instance.env)" = "www-data" ] \
    || echec_test "/etc/kged/instance.env n'appartient pas à www-data"
exec_c grep -q '^STORAGE_ROOT=/srv/kged/fonds$' /etc/kged/instance.env \
    || echec_test "STORAGE_ROOT n'est pas /srv/kged/fonds"
exec_c grep -q '^SAUVEGARDE_DESTINATION=/srv/kged/sauvegardes$' /etc/kged/instance.env \
    || echec_test "SAUVEGARDE_DESTINATION n'est pas /srv/kged/sauvegardes"
exec_c test -d /srv/kged/fonds && exec_c test -d /srv/kged/sauvegardes \
    || echec_test "dossiers /srv/kged/fonds ou /srv/kged/sauvegardes absents"
exec_c test ! -e /opt/kged/"$VERSION"/public/.env \
    || echec_test "un .env est présent dans public/"
exec_c test -S /run/php/php8.4-fpm-kged.sock || echec_test "socket PHP-FPM kged absente"
exec_c test -f /etc/apache2/sites-available/kged.conf || echec_test "vhost Apache absent"
if grep -q "$MOTDEPASSE" "$TMP/installation-1.log"; then
    echec_test "le mot de passe administrateur apparaît dans la sortie/journal"
fi
grep -q 'RÉCAPITULATIF' "$TMP/installation-1.log" \
    || echec_test "le récapitulatif final est absent"

sante_ok || echec_test "/sante ne répond pas 200 avec un état valide après installation"
redirection=$(exec_c bash -lc "curl -sS --max-time 10 --resolve $DOMAINE:80:127.0.0.1 -o /dev/null -w '%{http_code} %{redirect_url}' http://$DOMAINE/sante")
printf '%s' "$redirection" | grep -Eq '^30[128] https://'"${DOMAINE//./\\.}"'/' \
    || echec_test "redirection http → https incorrecte ($redirection)"

tables=$(valeur_sql "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$BASE'")
[ "$tables" = "41" ] || echec_test "41 tables attendues, $tables trouvées"
admins=$(valeur_sql "SELECT COUNT(*) FROM $BASE.comptes WHERE identifiant='$ADMIN' AND role='admin'")
[ "$admins" = "1" ] || echec_test "compte administrateur initial absent (trouvé : $admins)"
corbeille=$(valeur_sql "SELECT COUNT(*) FROM $BASE.documents WHERE supprime_le IS NOT NULL")
[ "$corbeille" -ge 1 ] || echec_test "aucune pièce de test à la corbeille après le contrôle final"
exec_c bash -lc 'find /srv/kged/fonds/.corbeille -type f | grep -q .' \
    || echec_test "la pièce de test n'est pas physiquement sous .corbeille/"
exec_c bash -lc 'ls /srv/kged/sauvegardes/kged-'"$BASE"'-*.tar.gz >/dev/null 2>&1' \
    || echec_test "aucune archive de sauvegarde produite"
exec_c test -x /usr/bin/gs \
    || echec_test "Ghostscript (gs) absent après installation : copies PDF/A impossibles"

cron_www=$(exec_c runuser -u www-data -- crontab -l 2>/dev/null || true)
printf '%s\n' "$cron_www" | grep -q "$BASE-sauvegarde" || echec_test "cron de sauvegarde absent"
printf '%s\n' "$cron_www" | grep -q "$BASE-veille" || echec_test "cron de veille absent"
printf '%s\n' "$cron_www" | grep -q '# K-GED ingestion' || echec_test "cron d'ingestion absent"
printf '%s\n' "$cron_www" | grep -Eq 'tache\.php ingestion .*--budget=900 .*--tours=35' \
    || echec_test "cron d'ingestion sans budget ni tours suffisants pour un lot copieur"

echo "== 2/6 Seconde exécution (idempotence)"
empreinte_env_1=$(exec_c sha256sum /etc/kged/instance.env | cut -d' ' -f1)
empreinte_vhost_1=$(exec_c sha256sum /etc/apache2/sites-available/kged.conf | cut -d' ' -f1)
empreinte_pool_1=$(exec_c sha256sum /etc/php/8.4/fpm/pool.d/kged.conf | cut -d' ' -f1)
lignes_cron_1=$(printf '%s\n' "$cron_www" | grep -c 'K-GED\|GEDv2 veille' || true)
docs_1=$(valeur_sql "SELECT COUNT(*) FROM $BASE.documents")

exec_installateur "seconde installation (idempotence)" "$TMP/installation-2.log" /source "$VERSION"

[ "$(exec_c readlink /opt/kged/courant)" = "/opt/kged/$VERSION" ] \
    || echec_test "le lien courant a changé à la seconde exécution"
versions=$(exec_c bash -lc "find /opt/kged -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | grep -v '^venv$' | sort")
[ "$versions" = "$VERSION" ] || echec_test "dossiers de version inattendus après idempotence : $versions"
[ "$(exec_c sha256sum /etc/kged/instance.env | cut -d' ' -f1)" = "$empreinte_env_1" ] \
    || echec_test "instance.env réécrit à l'identique lors de la seconde exécution"
[ "$(exec_c sha256sum /etc/apache2/sites-available/kged.conf | cut -d' ' -f1)" = "$empreinte_vhost_1" ] \
    || echec_test "vhost Apache modifié à la seconde exécution"
[ "$(exec_c sha256sum /etc/php/8.4/fpm/pool.d/kged.conf | cut -d' ' -f1)" = "$empreinte_pool_1" ] \
    || echec_test "pool PHP-FPM modifié à la seconde exécution"
cron_www_2=$(exec_c runuser -u www-data -- crontab -l 2>/dev/null || true)
lignes_cron_2=$(printf '%s\n' "$cron_www_2" | grep -c 'K-GED\|GEDv2 veille' || true)
[ "$lignes_cron_1" = "$lignes_cron_2" ] \
    || echec_test "lignes cron dupliquées après seconde exécution ($lignes_cron_1 → $lignes_cron_2)"
[ "$(valeur_sql "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$BASE'")" = "41" ] \
    || echec_test "le nombre de tables a changé après idempotence"
[ "$(valeur_sql "SELECT COUNT(*) FROM $BASE.comptes WHERE identifiant='$ADMIN' AND role='admin'")" = "1" ] \
    || echec_test "le compte administrateur a été dupliqué ou perdu"
docs_2=$(valeur_sql "SELECT COUNT(*) FROM $BASE.documents")
[ "$docs_2" -eq $((docs_1 + 1)) ] \
    || echec_test "la seconde exécution devait seulement ajouter la pièce de contrôle ($docs_1 → $docs_2)"
grep -q 'déjà installée' "$TMP/installation-2.log" \
    || echec_test "la seconde exécution n'a pas signalé la base déjà installée"

echo "== 3/6 Mise à jour simulée avec /sante en échec → retour arrière"
exec_c cp -a /source /tmp/source-casse
exec_c sed -i '1a die("panne simulee");' /tmp/source-casse/public/index.php
exec_c grep -q 'panne simulee' /tmp/source-casse/public/index.php \
    || echec_test "préparation de la version cassée impossible"

docs_avant_maj=$(valeur_sql "SELECT COUNT(*) FROM $BASE.documents")
tables_avant_maj=$(valeur_sql "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$BASE'")
admins_avant_maj=$(valeur_sql "SELECT COUNT(*) FROM $BASE.comptes")

code_maj=0
podman exec "$CONTENEUR" bash /tmp/source-casse/tools/installer/installer-ubuntu.sh \
    --source=/tmp/source-casse --version="${VERSION}-casse" --domaine="$DOMAINE" --base="$BASE" \
    --admin="$ADMIN" --motdepasse="$MOTDEPASSE" >"$TMP/maj-cassee.log" 2>&1 || code_maj=$?
if [ "$code_maj" -eq 0 ]; then
    cat "$TMP/maj-cassee.log" >&2
    echec_test "la mise à jour cassée aurait dû échouer (code 0)"
fi
grep -qi 'retour arrière' "$TMP/maj-cassee.log" \
    || { cat "$TMP/maj-cassee.log" >&2; echec_test "le message de retour arrière est absent"; }
[ "$(exec_c readlink /opt/kged/courant)" = "/opt/kged/$VERSION" ] \
    || echec_test "le lien courant n'est pas revenu à $VERSION après l'échec de /sante"
exec_c test -d /opt/kged/"${VERSION}-casse" \
    || echec_test "la version cassée a été supprimée (aucune suppression attendue)"
sante_ok || echec_test "/sante ne répond pas après le retour arrière"
grep -qi 'retour arrière vérifié' "$TMP/maj-cassee.log" \
    || echec_test "le retour arrière n'a pas été vérifié par /sante"
[ "$(valeur_sql "SELECT COUNT(*) FROM $BASE.documents")" = "$docs_avant_maj" ] \
    || echec_test "les données du fonds ont changé pendant la mise à jour en échec"
[ "$(valeur_sql "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$BASE'")" = "$tables_avant_maj" ] \
    || echec_test "le schéma a changé pendant la mise à jour en échec"
[ "$(valeur_sql "SELECT COUNT(*) FROM $BASE.comptes")" = "$admins_avant_maj" ] \
    || echec_test "les comptes ont changé pendant la mise à jour en échec"
exec_c bash -lc 'ls /srv/kged/sauvegardes/kged-'"$BASE"'-*.tar.gz >/dev/null 2>&1' \
    || echec_test "les sauvegardes ont disparu pendant la mise à jour en échec"

echo "== 4/6 Désinstallation"
compte_fonds_avant=$(exec_c bash -lc 'find /srv/kged/fonds -type f | wc -l | tr -d "[:space:]"')
compte_sauvegardes_avant=$(exec_c bash -lc 'find /srv/kged/sauvegardes -type f | wc -l | tr -d "[:space:]"')
blocs_avant=$(valeur_sql "SELECT COUNT(*) FROM $BASE.documents")
comptes_avant=$(valeur_sql "SELECT COUNT(*) FROM $BASE.comptes")

lancer_etape "désinstallation" "$TMP/desinstallation.log" \
    bash /opt/kged/courant/tools/installer/desinstaller.sh --confirmer
grep -q '/srv/kged' "$TMP/desinstallation.log" \
    || echec_test "la désinstallation ne dit pas que /srv/kged est conservé"
grep -q 'base MariaDB' "$TMP/desinstallation.log" \
    || echec_test "la désinstallation ne dit pas que la base est conservée"
exec_c test ! -e /opt/kged || echec_test "/opt/kged n'a pas été retiré"
exec_c test ! -e /etc/apache2/sites-available/kged.conf || echec_test "le vhost Apache est resté"
exec_c test ! -e /etc/php/8.4/fpm/pool.d/kged.conf || echec_test "le pool PHP-FPM est resté"
[ "$(exec_c bash -lc 'find /srv/kged/fonds -type f | wc -l | tr -d "[:space:]"')" = "$compte_fonds_avant" ] \
    || echec_test "le fonds /srv/kged/fonds a été modifié par la désinstallation"
[ "$(exec_c bash -lc 'find /srv/kged/sauvegardes -type f | wc -l | tr -d "[:space:]"')" = "$compte_sauvegardes_avant" ] \
    || echec_test "les sauvegardes /srv/kged/sauvegardes ont été modifiées par la désinstallation"
[ "$(valeur_sql "SELECT COUNT(*) FROM $BASE.documents")" = "$blocs_avant" ] \
    || echec_test "la table documents a été modifiée par la désinstallation"
[ "$(valeur_sql "SELECT COUNT(*) FROM $BASE.comptes")" = "$comptes_avant" ] \
    || echec_test "la table comptes a été modifiée par la désinstallation"
[ "$(valeur_sql "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$BASE'")" = "41" ] \
    || echec_test "la base a été modifiée par la désinstallation"
cron_apres=$(exec_c runuser -u www-data -- crontab -l 2>/dev/null || true)
if printf '%s\n' "$cron_apres" | grep -q 'K-GED\|GEDv2 veille'; then
    echec_test "des tâches cron K-GED restent après la désinstallation"
fi
if exec_c bash -lc "curl -kfsS --max-time 5 --resolve $DOMAINE:443:127.0.0.1 https://$DOMAINE/sante >/dev/null 2>&1"; then
    echec_test "le service K-GED répond encore après la désinstallation"
fi

echo "== 5/6 Désinstallation relancée (idempotence)"
lancer_etape "seconde désinstallation" "$TMP/desinstallation-2.log" \
    bash /source/tools/installer/desinstaller.sh --confirmer
[ "$(exec_c bash -lc 'find /srv/kged/fonds -type f | wc -l | tr -d "[:space:]"')" = "$compte_fonds_avant" ] \
    || echec_test "la seconde désinstallation a modifié le fonds"

echo "== 6/6 Nettoyage"
echo "TEST INSTALLATEUR UBUNTU : OK — installation, idempotence, retour arrière après /sante en échec, désinstallation sans toucher à /srv/kged ni à la base."
