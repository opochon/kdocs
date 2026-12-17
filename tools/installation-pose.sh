#!/usr/bin/env bash
# K-GED — preuve de la POSE sur INSTALLATION NEUVE avec un partage SMB de plusieurs milliers de
# fichiers, un serveur SFTP et une GED MariaDB/PHP 8.4 en conteneurs jetables.
#
# Rejoue sans geste manuel :
#   - installation neuve (41 tables, compte admin) ;
#   - déclaration de la source SMB montée, puis pose complète (indexation sur place, veille,
#     premier instantané, test de la destination SFTP, première sauvegarde vérifiée) ;
#   - F1 relevé avant/après identique (chemins + SHA-256) ;
#   - F2 aucun fichier technique dans le partage, partage lisible sans la GED ;
#   - F3 100 % indexés (empreintes, métadonnées, texte) et santé par source ;
#   - F4 suppression et modification côté serveur détectées (journal daté) puis restaurées,
#     la version écrasée étant conservée hors de la source ;
#   - F5 archive relue depuis le SFTP, SHA-256 et manifeste exacts, restauration de document exacte ;
#   - F6 un dossier refusé par ACL côté serveur n'apparaît pas dans l'index ;
#   - F7 un dossier `multi.<nom>` est UN document (ses pièces sont des annexes).
#
# Usage : tools/installation-pose.sh
# Variables facultatives : KGED_POSE_IMAGE (image PHP 8.4 avec pdo_mysql, cifs-utils, acl, sftp).
set -uo pipefail

RACINE=$(cd "$(dirname "$0")/.." && pwd)
BASE=gedv2_test
ADMIN=admin@example.test
MOTDEPASSE=motdepasse-fictif
IMAGE_PHP=${KGED_POSE_IMAGE:-localhost/kged-pose-84}
IMAGE_DB=docker.io/library/mariadb:10.11
IMAGE_SAMBA=${KGED_SAMBA_IMAGE:-localhost/kged-rc-samba:latest}

TAG=$$-$(date +%s)
DB=kged-pose-db-$TAG
SAMBA=kged-pose-samba-$TAG
SFTP=kged-pose-sftp-$TAG
APP=kged-pose-app-$TAG
RESEAU=kged-pose-net-$TAG
TMP=$(mktemp -d "${TMPDIR:-/tmp}/kged-pose.XXXXXX") || exit 1

APP_DIR=$TMP/app
FONDS=$TMP/fonds
SECURITE=$TMP/securite
INSTANTANES=$TMP/instantanes
DEPOT=$TMP/depot
INDEX=$TMP/index-sources
TRANSIT=$TMP/sauvegardes-transit
PARTAGE=$TMP/partage
SFTP_ROOT=$TMP/sftp

echec() {
    echo "POSE INSTALLATION NEUVE : ÉCHEC — $*" >&2
    exit 1
}

nettoyer() {
    local code=$?
    if [ "$code" -ne 0 ]; then
        echo "--- journaux de l'application ---" >&2
        podman logs "$APP" 2>&1 | tail -20 >&2 || true
        echo "--- journaux MariaDB ---" >&2
        podman logs "$DB" 2>&1 | tail -10 >&2 || true
        echo "--- journaux Samba ---" >&2
        podman logs "$SAMBA" 2>&1 | tail -10 >&2 || true
        for f in "$TMP"/*.json "$TMP"/*.err "$TMP"/*.log; do
            [ -f "$f" ] && { echo "--- $(basename "$f") ---" >&2; tail -20 "$f" >&2; }
        done
    fi
    podman rm -f "$APP" "$SFTP" "$SAMBA" "$DB" >/dev/null 2>&1 || true
    podman network rm -f "$RESEAU" >/dev/null 2>&1 || true
    rm -rf "$TMP"
    exit "$code"
}
trap nettoyer EXIT INT TERM

command -v podman >/dev/null 2>&1 || echec "podman est requis"
command -v ssh-keygen >/dev/null 2>&1 || echec "ssh-keygen est requis (clé SFTP de test)"
command -v jq >/dev/null 2>&1 || echec "jq est requis"

echo "== 1/9 images et arborescence temporaire"
if ! podman image exists "$IMAGE_PHP"; then
    mkdir -p "$TMP/image"
    cat > "$TMP/image/Containerfile" <<'CONTAINERFILE'
FROM localhost/kged-chaine-84:latest
RUN apt-get update && apt-get install -y --no-install-recommends cifs-utils acl openssh-client openssh-server mariadb-client procps iproute2 && rm -rf /var/lib/apt/lists/*
CONTAINERFILE
    podman build -t "$IMAGE_PHP" "$TMP/image" >/dev/null || echec "construction de l'image $IMAGE_PHP impossible"
fi
podman image exists "$IMAGE_DB" || podman pull "$IMAGE_DB" >/dev/null 2>&1 || echec "image MariaDB indisponible"
podman image exists "$IMAGE_SAMBA" || echec "image Samba $IMAGE_SAMBA indisponible"

mkdir -p "$APP_DIR" "$FONDS" "$SECURITE" "$INSTANTANES" "$DEPOT" "$INDEX" "$TRANSIT" "$PARTAGE" "$SFTP_ROOT"
cp -a "$RACINE"/{src,tools,agent,public,migrations,templates,produit.json,composer.json,composer.lock} "$APP_DIR/" || echec "copie de l'application"
[ -f "$RACINE/vendor/autoload.php" ] && cp -a "$RACINE/vendor" "$APP_DIR/" || echec "dépendances vendor absentes"
mkdir -p "$APP_DIR/var"
chown -R 33:33 "$APP_DIR" "$FONDS" "$SECURITE" "$INSTANTANES" "$DEPOT" "$INDEX" "$TRANSIT"
chmod 0775 "$FONDS" "$SECURITE" "$INSTANTANES" "$DEPOT" "$INDEX" "$TRANSIT"
chmod 0777 "$PARTAGE" "$SFTP_ROOT"

# Corpus SMB : 3 000 fichiers visibles + un dossier multi.contrat (2 pièces) + un dossier refusé
# par ACL côté serveur. Aucun nom de client : tout est synthétique.
echo "== 2/9 corpus SMB (3 000 fichiers, multi, dossier ACL refusé)"
for d in $(seq -w 0 29); do
    mkdir -p "$PARTAGE/dossier-$d"
    for f in $(seq -w 0 99); do
        printf 'document synthétique %s/%s — preuve de pose\n' "$d" "$f" > "$PARTAGE/dossier-$d/fichier-$f.txt"
    done
done
mkdir -p "$PARTAGE/multi.contrat" "$PARTAGE/confidentiel"
printf 'pièce principale du contrat\n' > "$PARTAGE/multi.contrat/principal.txt"
printf 'annexe du contrat\n' > "$PARTAGE/multi.contrat/annexe.txt"
printf 'secret refusé par ACL\n' > "$PARTAGE/confidentiel/secret.txt"
chmod -R a+rX "$PARTAGE"
chmod -R a+rwX "$PARTAGE/dossier-"* "$PARTAGE/multi.contrat"
# ACL POSIX côté serveur Samba (ged-svc = uid 1001) : le dossier refusé ne doit rien livrer.
UID_GED=$(podman run --rm --entrypoint id "$IMAGE_SAMBA" -u ged-svc 2>/dev/null | tr -dc '0-9')
UID_GED=${UID_GED:-1001}
setfacl -m "u:$UID_GED:---" "$PARTAGE/confidentiel" || echec "pose de l'ACL refusée impossible"
# Le point racine reste traversable et inscriptible par le service pour F4 (restauration).
setfacl -m "u:$UID_GED:rwx" "$PARTAGE"

releve_partage() {
    (
        cd "$PARTAGE" || exit 1
        find . -mindepth 1 -printf '%P\t%y\n' | sort
        find . -type f -print0 | sort -z | while IFS= read -r -d '' f; do
            printf '%s\t%s\n' "${f#./}" "$(sha256sum "$f" | cut -d' ' -f1)"
        done
    )
}
releve_partage > "$TMP/avant.txt" || echec "relevé avant impossible"
HASH_SUPPRIME=$(sha256sum "$PARTAGE/dossier-00/fichier-00.txt" | cut -d' ' -f1)
HASH_MODIFIE=$(sha256sum "$PARTAGE/dossier-01/fichier-01.txt" | cut -d' ' -f1)

echo "== 3/9 MariaDB, Samba, SFTP et conteneur applicatif"
podman network create "$RESEAU" >/dev/null 2>&1 || echec "réseau podman impossible"

podman run -d --name "$DB" --network "$RESEAU" -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 "$IMAGE_DB" >/dev/null \
    || echec "démarrage MariaDB impossible"
pret=0
for _ in $(seq 1 60); do
    if podman exec "$DB" mariadb -h127.0.0.1 -P3306 -uroot -e 'SELECT 1' >/dev/null 2>&1; then pret=1; break; fi
    sleep 1
done
[ "$pret" -eq 1 ] || echec "MariaDB n'a pas répondu"
podman exec -i "$DB" mariadb -uroot >/dev/null <<SQL || echec "compte MariaDB impossible"
CREATE USER 'ged'@'%' IDENTIFIED BY '$MOTDEPASSE';
GRANT ALL PRIVILEGES ON *.* TO 'ged'@'%' WITH GRANT OPTION;
FLUSH PRIVILEGES;
SQL

printf 'username=ged-svc\npassword=Scan-Ged-2026!\n' > "$TMP/smb-credentials"
chmod 600 "$TMP/smb-credentials"
podman run -d --name "$SAMBA" --network "$RESEAU" --security-opt label=disable \
    -v "$PARTAGE":/shares/scan "$IMAGE_SAMBA" >/dev/null || echec "démarrage Samba impossible"
pret=0
for _ in $(seq 1 30); do
    if podman exec "$SAMBA" smbclient -L 127.0.0.1 -U 'ged-svc%Scan-Ged-2026!' >/dev/null 2>&1; then pret=1; break; fi
    sleep 1
done
[ "$pret" -eq 1 ] || echec "Samba n'a pas répondu"
SAMBA_IP=$(podman inspect "$SAMBA" --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}')
[ -n "$SAMBA_IP" ] || echec "adresse du conteneur Samba introuvable"

ssh-keygen -q -t ed25519 -N '' -f "$TMP/sftp_cle" || echec "génération de la clé SFTP impossible"
cp "$TMP/sftp_cle.pub" "$TMP/sftp_authorized"
chmod 0600 "$TMP/sftp_cle" "$TMP/sftp_authorized"
chown 33:33 "$TMP/sftp_cle"
cat > "$TMP/sftp-start.sh" <<'EOF'
#!/bin/bash
set -e
mkdir -p /run/sshd /etc/ssh
ssh-keygen -A >/dev/null 2>&1 || true
id -u sftpuser >/dev/null 2>&1 || useradd -M -d /sauvegardes -s /usr/sbin/nologin sftpuser
passwd -d sftpuser >/dev/null 2>&1 || true
cp /authorized_keys /etc/ssh/pose_authorized_keys
chown root:root /etc/ssh/pose_authorized_keys
chmod 644 /etc/ssh/pose_authorized_keys
cat > /etc/ssh/sshd_config_pose <<'CONF'
Port 22
ListenAddress 0.0.0.0
HostKey /etc/ssh/ssh_host_ed25519_key
PasswordAuthentication no
KbdInteractiveAuthentication no
PubkeyAuthentication yes
AuthorizedKeysFile /etc/ssh/pose_authorized_keys
PermitRootLogin no
UsePAM no
PidFile /run/sshd.pid
Subsystem sftp internal-sftp
ForceCommand internal-sftp
CONF
exec /usr/sbin/sshd -D -e -f /etc/ssh/sshd_config_pose
EOF
chmod 0755 "$TMP/sftp-start.sh"
podman run -d --name "$SFTP" --network "$RESEAU" --security-opt label=disable \
    -v "$TMP/sftp-start.sh":/start.sh:ro,Z -v "$TMP/sftp_authorized":/authorized_keys:ro,Z \
    -v "$SFTP_ROOT":/sauvegardes "$IMAGE_PHP" /start.sh >/dev/null || echec "démarrage SFTP impossible"
pret=0
for _ in $(seq 1 20); do
    if podman exec "$SFTP" test -f /etc/ssh/ssh_host_ed25519_key >/dev/null 2>&1; then pret=1; break; fi
    sleep 1
done
[ "$pret" -eq 1 ] || echec "sshd SFTP n'a pas démarré"
SFTP_IP=$(podman inspect "$SFTP" --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}')
[ -n "$SFTP_IP" ] || echec "adresse du conteneur SFTP introuvable"

ENV=(
    -e DB_HOST="$DB" -e DB_PORT=3306 -e DB_NAME="$BASE" -e DB_USER=ged -e DB_PASS="$MOTDEPASSE" -e DB_SSL=0
    -e APP_ENV=prod -e APP_URL=http://127.0.0.1
    -e STORAGE_ROOT=/fonds -e DEPOT_SEPARE=/depot -e SECURITE_DOSSIER=/securite
    -e INSTANTANES_ROOT=/instantanes -e INDEX_SOURCES_ROOT=/index-sources
    -e SAUVEGARDE_DESTINATION=/sauvegardes -e SAUVEGARDE_TYPE=sftp
    -e SAUVEGARDE_SFTP_HOTE="$SFTP_IP" -e SAUVEGARDE_SFTP_PORT=22
    -e SAUVEGARDE_SFTP_UTILISATEUR=sftpuser -e SAUVEGARDE_SFTP_CHEMIN=/sauvegardes
    -e SAUVEGARDE_SFTP_CLE=/cle-sftp -e SAUVEGARDE_SPOOL=/sauvegardes-transit
    -e SAUVEGARDE_REGLAGES=/app/var/sauvegarde.json
    -e TWIG_CACHE=/app/var/twig -e EXIGER_VOLUME_SEPARE=0
    -e CMD4_PYTHON=/opt/pdf/bin/python3 -e TESSERACT_LANGUES=fra
)
VOLUMES=(
    -v "$APP_DIR":/app -v "$FONDS":/fonds -v "$SECURITE":/securite -v "$INSTANTANES":/instantanes
    -v "$DEPOT":/depot -v "$INDEX":/index-sources -v "$TRANSIT":/sauvegardes-transit
    -v "$TMP/sftp_cle":/cle-sftp:ro,Z -v "$TMP/smb-credentials":/creds:ro,Z
)
podman run -d --name "$APP" --privileged --network "$RESEAU" --security-opt label=disable \
    "${VOLUMES[@]}" "${ENV[@]}" -w /app "$IMAGE_PHP" sleep infinity >/dev/null || echec "conteneur applicatif impossible"
podman exec "$APP" mkdir -p /sources/entreprise /fonds/.ged
podman exec "$APP" chown 33:33 /sources /sources/entreprise
podman exec "$APP" mount -t cifs "//$SAMBA_IP/scan" /sources/entreprise \
    -o credentials=/creds,uid=33,gid=33,file_mode=0640,dir_mode=0750,vers=3.0,iocharset=utf8 \
    || echec "montage CIFS du partage source impossible"

echo "== 4/9 installation neuve (41 tables) et déclaration de la source"
printf 'témoin de sauvegarde de la pose\n' > "$FONDS/temoin.txt"
printf '{"titre":"Témoin de sauvegarde","type":"Divers"}\n' > "$FONDS/temoin.txt.meta.json"
chown 33:33 "$FONDS/temoin.txt" "$FONDS/temoin.txt.meta.json"
podman exec -u www-data "$APP" sh -c 'cd /app && php tools/installer.php gedv2_test --admin=admin@example.test --motdepasse=motdepasse-fictif --sans-pose' \
    > "$TMP/installation.log" 2>&1 || { cat "$TMP/installation.log" >&2; echec "installation neuve en échec"; }
grep -q 'Installation de « gedv2_test » : 41 tables' "$TMP/installation.log" || echec "schéma 41 tables non atteint"
podman exec -u www-data "$APP" sh -c 'cd /app && php tools/installer/controler.php source Entreprise /sources/entreprise' \
    > "$TMP/source.json" 2> "$TMP/source.err" || { cat "$TMP/source.json" "$TMP/source.err" >&2; echec "déclaration de la source SMB en échec"; }
jq -e '.ok == true and .source.nom == "Entreprise"' "$TMP/source.json" >/dev/null || echec "source SMB non relue"
SOURCE_ID=$(jq -r '.source.id' "$TMP/source.json")

echo "== 5/9 pose automatique : indexation sur place, veille, instantané, sauvegarde SFTP vérifiée"
podman exec -u www-data "$APP" sh -c 'cd /app && php tools/poser-pose.php --base=gedv2_test --duree-max=900 --budget=15' \
    > "$TMP/pose.json" 2> "$TMP/pose.err" || { cat "$TMP/pose.err" "$TMP/pose.json" >&2; echec "pose complète en échec"; }
jq -e '.ok == true' "$TMP/pose.json" >/dev/null || { cat "$TMP/pose.json" >&2; echec "la pose signale des erreurs"; }
jq -e --argjson sid "$SOURCE_ID" '[.sources[] | select(.id == $sid)][0].indexation.complet == true' "$TMP/pose.json" >/dev/null \
    || { cat "$TMP/pose.json" >&2; echec "F3 : la source SMB n'est pas 100 % indexée à la fin de la pose"; }
jq -e '.instantane.ok == true' "$TMP/pose.json" >/dev/null || echec "premier instantané absent"
jq -e '.sauvegarde.ok == true and .verification.ok == true' "$TMP/pose.json" >/dev/null || echec "première sauvegarde non vérifiée"

echo "== 6/9 F1, F2, F3, F6, F7 : relevé, fichiers techniques, index et ACL"
releve_partage > "$TMP/apres.txt" || echec "relevé après impossible"
if ! cmp -s "$TMP/avant.txt" "$TMP/apres.txt"; then
    diff -u "$TMP/avant.txt" "$TMP/apres.txt" | head -40 >&2 || true
    echec "F1 : l'arborescence ou les empreintes de la source ont changé pendant la pose"
fi
echo "   F1 OK : relevé avant/après identique (chemins + SHA-256, $(wc -l < "$TMP/avant.txt") lignes)"

if find "$PARTAGE" -mindepth 1 \( -name '.*' -o -name '*.meta.json' -o -name '*.tmp' -o -name '*.part' \) -print | grep -q .; then
    find "$PARTAGE" -mindepth 1 \( -name '.*' -o -name '*.meta.json' -o -name '*.tmp' -o -name '*.part' \) -print >&2
    echec "F2 : un fichier technique est présent dans le partage"
fi
# Le partage est lisible sans la GED : un conteneur sans application monte le CIFS et lit un fichier.
podman run --rm --privileged --network "$RESEAU" --security-opt label=disable -v "$TMP/smb-credentials":/creds:ro,Z \
    --entrypoint sh "$IMAGE_PHP" -c "set -e; mkdir -p /mnt; mount -t cifs //$SAMBA_IP/scan /mnt -o credentials=/creds,uid=33,gid=33,ro,vers=3.0,iocharset=utf8; test \"\$(cat /mnt/dossier-00/fichier-00.txt)\" = 'document synthétique 00/00 — preuve de pose'" \
    || echec "F2 : partage illisible sans la GED"
echo "   F2 OK : aucun fichier technique dans le partage, lecture directe hors GED réussie"

DOCUMENTS=$(podman exec "$DB" mariadb -uroot -N -B "$BASE" -e "SELECT COUNT(*) FROM documents WHERE source_id=$SOURCE_ID AND supprime_le IS NULL AND absent_depuis IS NULL")
EMPREINTES=$(podman exec "$DB" mariadb -uroot -N -B "$BASE" -e "SELECT COUNT(*) FROM documents WHERE source_id=$SOURCE_ID AND supprime_le IS NULL AND absent_depuis IS NULL AND CHAR_LENGTH(empreinte)=64")
TEXTES=$(podman exec "$DB" mariadb -uroot -N -B "$BASE" -e "SELECT COUNT(*) FROM recherche_textes t JOIN documents d ON d.id=t.document_id WHERE d.source_id=$SOURCE_ID AND d.supprime_le IS NULL AND d.absent_depuis IS NULL AND t.absent_le IS NULL")
[ "$DOCUMENTS" = "3001" ] || echec "F3 : 3001 documents attendus (3 000 fichiers + multi.contrat), $DOCUMENTS trouvés"
[ "$EMPREINTES" = "3001" ] || echec "F3 : empreintes manquantes ($EMPREINTES/3001)"
[ "$TEXTES" = "3001" ] || echec "F3 : textes indexés manquants ($TEXTES/3001)"
echo "   F3 OK : $DOCUMENTS/$DOCUMENTS documents indexés, $EMPREINTES empreintes, $TEXTES textes"

DOCS_REFUSES=$(podman exec "$DB" mariadb -uroot -N -B "$BASE" -e "SELECT COUNT(*) FROM documents WHERE source_id=$SOURCE_ID AND chemin_relatif LIKE 'confidentiel%'")
[ "$DOCS_REFUSES" = "0" ] || echec "F6 : un document du dossier refusé par ACL est présent dans l'index"
REFUS_PHP=$(podman exec -u www-data "$APP" php -r 'require "/app/vendor/autoload.php"; $c=new \Ged\Config("/app"); foreach ((new \Ged\Sources\Sources($c))->tous() as $s) { if ($s["nom"] === "Entreprise") { echo \Ged\Securite\AclNtfs::refuse($s["racine"] . "/confidentiel") ? "1" : "0"; } }')
[ "$REFUS_PHP" = "1" ] || echec "F6 : le refus ACL serveur n'est pas constaté sur le montage CIFS"
echo "   F6 OK : dossier refusé par ACL absent de l'index (0 document) et refus constaté"

MULTI=$(podman exec "$DB" mariadb -uroot -N -B "$BASE" -e "SELECT COUNT(*) FROM documents WHERE source_id=$SOURCE_ID AND chemin_relatif='multi.contrat' AND supprime_le IS NULL")
MULTI_PIECES=$(podman exec "$DB" mariadb -uroot -N -B "$BASE" -e "SELECT JSON_LENGTH(JSON_EXTRACT(meta,'$.pieces')) FROM documents WHERE source_id=$SOURCE_ID AND chemin_relatif='multi.contrat'")
MULTI_ENFANTS=$(podman exec "$DB" mariadb -uroot -N -B "$BASE" -e "SELECT COUNT(*) FROM documents WHERE source_id=$SOURCE_ID AND chemin_relatif LIKE 'multi.contrat/%'")
[ "$MULTI" = "1" ] && [ "$MULTI_PIECES" = "2" ] && [ "$MULTI_ENFANTS" = "0" ] \
    || echec "F7 : multi.contrat doit être UN document à 2 pièces (documents=$MULTI, pièces=$MULTI_PIECES, enfants=$MULTI_ENFANTS)"
echo "   F7 OK : multi.contrat = 1 document, 2 pièces/annexes"

podman exec -u www-data "$APP" sh -c 'cd /app && php tools/installer/controler.php sante-sources' \
    > "$TMP/sante.json" 2> "$TMP/sante.err" || { cat "$TMP/sante.json" "$TMP/sante.err" >&2; echec "écran de santé des sources illisible"; }
jq -e --argjson sid "$SOURCE_ID" '
    .ok == true and
    (([.sources[] | select(.id == $sid)][0]) as $s |
        $s.indexee == true and $s.etat_indexation == "termine" and
        $s.dernier_instantane != null and $s.derniere_sauvegarde != null and
        ($s.destination | startswith("sftp://")) and
        $s.prochaine_execution != null and
        ($s.alerte != null))
' "$TMP/sante.json" >/dev/null || { cat "$TMP/sante.json" >&2; echec "santé par source incomplète"; }
echo "   Santé par source OK : indexée, instantané, sauvegarde SFTP, prochaine exécution, alerte"

echo "== 7/9 F4 : suppression et modification côté serveur, veille, restauration"
rm -f "$PARTAGE/dossier-00/fichier-00.txt"
printf 'contenu modifié directement sur le serveur, hors GED\n' > "$PARTAGE/dossier-01/fichier-01.txt"
HASH_MODIFIE_APRES=$(sha256sum "$PARTAGE/dossier-01/fichier-01.txt" | cut -d' ' -f1)

podman exec -u www-data "$APP" sh -c 'cd /app && php tools/tache.php veille --base=gedv2_test' \
    > "$TMP/veille.json" 2> "$TMP/veille.err" || { cat "$TMP/veille.json" "$TMP/veille.err" >&2; echec "tâche de veille en échec"; }
jq -e --argjson sid "$SOURCE_ID" '([.sources[] | select(.source == $sid)][0].veille) as $v | $v.supprimes >= 1 and $v.modifies >= 1' "$TMP/veille.json" >/dev/null \
    || { cat "$TMP/veille.json" >&2; echec "F4 : la veille n'a pas constaté la suppression ET la modification"; }
ABSENT=$(podman exec "$DB" mariadb -uroot -N -B "$BASE" -e "SELECT COUNT(*) FROM documents WHERE source_id=$SOURCE_ID AND chemin_relatif='dossier-00/fichier-00.txt' AND absent_depuis IS NOT NULL")
[ "$ABSENT" = "1" ] || echec "F4 : la suppression n'est pas datée dans l'index"
podman exec -u www-data "$APP" sh -c "grep -q '\"type\":\"modifie\"' /index-sources/source-$SOURCE_ID/journal.ndjson && grep -q '\"type\":\"supprime\"' /index-sources/source-$SOURCE_ID/journal.ndjson" \
    || echec "F4 : le journal de veille ne trace pas les deux gestes"
# Restauration de l'état précédent à partir du dépôt séparé, hors partage.
podman exec -u www-data -e SOURCE_ID="$SOURCE_ID" -e HASH_SUPPRIME="$HASH_SUPPRIME" -e HASH_MODIFIE="$HASH_MODIFIE" "$APP" php -r '
require "/app/vendor/autoload.php";
$config = new \Ged\Config("/app");
$r = \Ged\DepotFileserver\Restauration::depuisConfig($config, (int) getenv("SOURCE_ID"));
$a = $r->restaurer(getenv("HASH_SUPPRIME"), "dossier-00/fichier-00.txt", "pose-test");
$b = $r->restaurer(getenv("HASH_MODIFIE"), "dossier-01/fichier-01.txt", "pose-test");
echo json_encode(["supprime" => $a, "modifie" => $b], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
' > "$TMP/restauration.json" 2> "$TMP/restauration.err" || { cat "$TMP/restauration.json" "$TMP/restauration.err" >&2; echec "F4 : restauration impossible"; }
[ -f "$PARTAGE/dossier-00/fichier-00.txt" ] || echec "F4 : fichier supprimé non restauré"
[ "$(sha256sum "$PARTAGE/dossier-00/fichier-00.txt" | cut -d' ' -f1)" = "$HASH_SUPPRIME" ] || echec "F4 : contenu restauré du fichier supprimé différent"
[ "$(sha256sum "$PARTAGE/dossier-01/fichier-01.txt" | cut -d' ' -f1)" = "$HASH_MODIFIE" ] || echec "F4 : contenu restauré du fichier modifié différent"
COPIE=$(jq -r '.modifie.copie // empty' "$TMP/restauration.json")
HASH_COPIE=""
if [ -n "$COPIE" ]; then
    HASH_COPIE=$(podman exec -u www-data "$APP" sha256sum "$COPIE" 2>/dev/null | cut -d' ' -f1)
fi
[ -n "$COPIE" ] && [[ "$COPIE" == /index-sources/* ]] && [ "$HASH_COPIE" = "$HASH_MODIFIE_APRES" ] \
    || echec "F4 : la version écrasée n'a pas été conservée hors partage"
# Un fichier supprimé restauré ne laisse aucun fichier technique dans le partage.
if find "$PARTAGE" -mindepth 1 -name '*.part' -o -name '.*' | grep -q .; then
    echec "F4 : la restauration a laissé un fichier technique dans le partage"
fi
echo "   F4 OK : gestes détectés, journal daté, contenus restaurés (SHA-256 identiques), version écrasée conservée"

echo "== 8/9 F5 : relecture SFTP exacte et restauration de document"
ARCHIVE=$(jq -r '.sauvegarde.fichier' "$TMP/pose.json")
SHA_POSE=$(jq -r '.verification.sha256' "$TMP/pose.json")
[ -n "$ARCHIVE" ] && [ -f "$SFTP_ROOT/$ARCHIVE" ] || echec "F5 : archive absente du serveur SFTP ($ARCHIVE)"
SHA_SFTP=$(sha256sum "$SFTP_ROOT/$ARCHIVE" | cut -d' ' -f1)
[ "$SHA_SFTP" = "$SHA_POSE" ] || echec "F5 : SHA-256 de l'archive SFTP différent de la sauvegarde vérifiée"
podman exec -u www-data "$APP" sh -c "cd /app && php tools/installer/controler.php verifier-sauvegarde '$ARCHIVE'" \
    > "$TMP/verif-sftp.json" 2> "$TMP/verif-sftp.err" || { cat "$TMP/verif-sftp.json" "$TMP/verif-sftp.err" >&2; echec "F5 : relecture SFTP en échec"; }
jq -e --arg sha "$SHA_POSE" '.ok == true and .sha256 == $sha and .fichiers > 0 and .documents >= 1' "$TMP/verif-sftp.json" >/dev/null \
    || { cat "$TMP/verif-sftp.json" >&2; echec "F5 : manifeste relu depuis SFTP non conforme"; }
SHA_TEMOIN=$(sha256sum "$FONDS/temoin.txt" | cut -d' ' -f1)
podman exec -u www-data "$APP" sh -c "cd /app && php tools/sauvegarde.php --depuis='$ARCHIVE' --document=temoin.txt" \
    > "$TMP/restauration-sftp.json" 2> "$TMP/restauration-sftp.err" || { cat "$TMP/restauration-sftp.json" "$TMP/restauration-sftp.err" >&2; echec "F5 : restauration de document depuis SFTP en échec"; }
CHEMIN_RESTAURE=$(jq -r '.chemin // empty' "$TMP/restauration-sftp.json")
[ -n "$CHEMIN_RESTAURE" ] && [ -f "$FONDS/$CHEMIN_RESTAURE" ] || echec "F5 : document restauré absent ($CHEMIN_RESTAURE)"
[ "$(sha256sum "$FONDS/$CHEMIN_RESTAURE" | cut -d' ' -f1)" = "$SHA_TEMOIN" ] || echec "F5 : contenu restauré depuis SFTP différent (SHA-256)"
echo "   F5 OK : archive SFTP SHA-256 $SHA_SFTP, manifeste vérifié, document restauré à l'identique"

echo "== 9/9 planification et bilan"
[ -f "$FONDS/.depot-fileserver/planification.json" ] || echec "planification de la veille absente"
[ -n "$(find "$TRANSIT" -path '*/.sauvegarde/planification.json' -print -quit)" ] || echec "planification de la sauvegarde absente"
jq -e '.planification.veille != null and .planification.sauvegarde != null' "$TMP/pose.json" >/dev/null || echec "bilan de planification incomplet"
echo "POSE INSTALLATION NEUVE : OK — F1 à F7 prouvés (3 000 fichiers + multi, ACL refusée, veille/restauration, SFTP exact, santé par source)."
