#!/usr/bin/env bash
# K-GED — preuve du lot dc-ro3 (lecture seule des partages client, réserves contre-ro).
#
# Ce que la preuve démontre sur des conteneurs neufs :
#   1. Samba où le compte de service svc-ged a les droits d'ÉCRITURE côté serveur sur les deux
#      partages (entreprise et scan), validé par smbclient put/del ;
#   2. l'installateur Ubuntu réel est exécuté SANS option d'écriture :
#        --smb-reception --source 'entreprise=//…/entreprise'
#      → la réception est montée `ro` PAR DÉFAUT (réserve 1) et la source CIFS est déclarée
#      lecture_seule=1 (réserve 4) ; /proc/mounts, la base et .ged/depot-sources.json le confirment ;
#   3. la garde de montage refuse au point d'entrée des CLASSES (Indexation, Pilote, Reconstruction)
#      et des ROUTES HTTP (reconstruction-index, scanner, courrier) quand une source ro est montée
#      rw (réserve 3) ;
#   4. une table de montages illisible ferme la garde et la cause est nommée dans la santé
#      (réserve 7) ;
#   5. les tentatives directes touch/rm/mv par www-data échouent en « Read-only file system » ;
#   6. les empreintes (chemins, types, tailles, SHA-256, fichiers cachés compris) des deux partages
#      sont identiques avant et après.
#
# Nettoyage garanti par trap (conteneurs, réseau, image dérivée et dossier temporaire). Aucun
# conteneur, réseau ou volume d'un autre lot n'est touché. Sortie : OUI/NON par contrôle et bilan
# « PREUVE ro3 : X OUI, 0 NON ». Code 0 seulement si 0 NON.
set -Eeuo pipefail

RACINE=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)
if command -v podman >/dev/null 2>&1; then
    RUNTIME=podman
elif command -v docker >/dev/null 2>&1; then
    RUNTIME=docker
else
    echo 'preuve ro3 : ni podman ni docker disponible' >&2
    exit 1
fi

IMAGE_UBUNTU_BASE="${KGED_PREUVE_IMAGE_UBUNTU:-localhost/kged-rc-systemd:latest}"
IMAGE_SAMBA_BASE="${KGED_PREUVE_IMAGE_SAMBA:-localhost/kged-rc-samba:latest}"
if ! "$RUNTIME" image exists "$IMAGE_SAMBA_BASE" >/dev/null 2>&1; then
    if "$RUNTIME" image exists localhost/kged-ro-samba:latest >/dev/null 2>&1; then
        IMAGE_SAMBA_BASE=localhost/kged-ro-samba:latest
    fi
fi
IMAGE_SAMBA="localhost/kged-ro3-samba:$$"

SUFFIXE="$$"
SAMBA="kged-ro3-samba-$SUFFIXE"
UBUNTU="kged-ro3-ubuntu-$SUFFIXE"
NET="kged-ro3-net-$SUFFIXE"
DOMAINE="ro3.kged.test"
BASE="kged_ro3"
ADMIN="admin@ro3.kged.test"
ADMIN_MDP="MotDePasse-Ro3-2026!"
SMB_COMPTE="svc-ged"
SMB_SECRET="Scan-Ged-2026!"
PORT="${KGED_PREUVE_PORT:-18193}"
while command -v ss >/dev/null 2>&1 && ss -H -ltn 2>/dev/null | awk '{print $4}' | grep -q ":${PORT}$"; do
    PORT=$((PORT + 1))
done
WORK=$(mktemp -d /tmp/kged-ro3-preuve.XXXXXX)
OUI=0
NON=0

ok() {
    OUI=$((OUI + 1))
    printf 'OUI  %s\n' "$1"
}

ko() {
    NON=$((NON + 1))
    printf 'NON  %s\n' "$1" >&2
    exit 1
}

nettoyer() {
    local code=$?
    set +e
    if [ "$code" -ne 0 ] && [ -n "${UBUNTU:-}" ]; then
        printf '\n--- journal installateur (30 dernières lignes) ---\n'
        "$RUNTIME" exec "$UBUNTU" tail -n 30 /var/log/kged-install.log 2>/dev/null || true
        printf '\n--- fin installation (20 dernières lignes) ---\n'
        tail -n 20 "$WORK/installation.out" 2>/dev/null || true
    fi
    if [ -n "${UBUNTU:-}" ]; then "$RUNTIME" rm -f "$UBUNTU" >/dev/null 2>&1 || true; fi
    if [ -n "${SAMBA:-}" ]; then "$RUNTIME" rm -f "$SAMBA" >/dev/null 2>&1 || true; fi
    if [ -n "${NET:-}" ]; then "$RUNTIME" network rm "$NET" >/dev/null 2>&1 || true; fi
    if [ -n "${IMAGE_SAMBA:-}" ]; then "$RUNTIME" rmi -f "$IMAGE_SAMBA" >/dev/null 2>&1 || true; fi
    if [ -n "${WORK:-}" ]; then rm -rf "$WORK"; fi
    trap - EXIT INT TERM
    exit "$code"
}
trap nettoyer EXIT INT TERM

etape() {
    printf '\n=== %s — %s ===\n' "$(date -Iseconds)" "$*"
}

exiger_grep() {
    local motif="$1" fichier="$2" libelle="$3"
    if grep -qE -- "$motif" "$fichier"; then
        ok "$libelle"
    else
        ko "$libelle (motif absent : $motif)"
    fi
}

exiger_jq() {
    local filtre="$1" fichier="$2" libelle="$3"
    if jq -e "$filtre" "$fichier" >/dev/null 2>&1; then
        ok "$libelle"
    else
        ko "$libelle (jq : $filtre)"
    fi
}

releve_partage() {
    local base="$1" f
    (
        cd "$base"
        while IFS= read -r -d '' f; do
            if [ -d "$f" ]; then
                printf 'd %s\n' "$f"
            elif [ -f "$f" ]; then
                printf 'f %s %s %s\n' "$f" "$(stat -c %s "$f")" "$(sha256sum "$f" | cut -d' ' -f1)"
            else
                printf 'a %s\n' "$f"
            fi
        done < <(find . -mindepth 1 -print0 | LC_ALL=C sort -z)
    )
}

etape "1/12 préparation du banc, partages synthétiques et empreintes initiales"
for image in "$IMAGE_UBUNTU_BASE" "$IMAGE_SAMBA_BASE"; do
    "$RUNTIME" image exists "$image" >/dev/null 2>&1 || ko "image de banc absente : $image"
done
ok "images de banc présentes ($IMAGE_UBUNTU_BASE, $IMAGE_SAMBA_BASE)"

mkdir -p \
    "$WORK/shares/entreprise/01 Fournisseurs/Fournisseur Fictif/2026" \
    "$WORK/shares/entreprise/02 Clients/Client Fictif/2026" \
    "$WORK/shares/scan" \
    "$WORK/samba"

for i in $(seq -w 1 20); do
    printf 'Facture synthétique %s — fournisseur fictif, lecture seule exigée.\n' "$i" \
        > "$WORK/shares/entreprise/01 Fournisseurs/Fournisseur Fictif/2026/facture-$i.txt"
done
for i in $(seq -w 1 5); do
    printf 'Contrat synthétique %s — client fictif, lecture seule exigée.\n' "$i" \
        > "$WORK/shares/entreprise/02 Clients/Client Fictif/2026/contrat-$i.txt"
done
printf 'cache technique synthétique\n' > "$WORK/shares/entreprise/.cache-ro3"
printf 'Scan synthétique numéro un\n' > "$WORK/shares/scan/scan-ro-001.txt"
printf 'Scan synthétique numéro deux\n' > "$WORK/shares/scan/scan-ro-002.txt"

cat > "$WORK/samba/smb.conf" <<'EOF'
[global]
   workgroup = GEDTEST
   server string = K-GED banc ro3
   security = user
   map to guest = never
   passdb backend = tdbsam
   log file = /var/log/samba/log.%m
   max log size = 1000
   logging = file
   server min protocol = SMB3_00
   load printers = no
   printing = bsd
   printcap name = /dev/null
   disable spoolss = yes
   dns proxy = no
   hosts allow = 127. 10. 172. 192.
   smb ports = 445

# Le compte de service a, LUI, les droits d'écriture côté serveur sur les deux partages : seul
# le montage ro côté client protège les fichiers.
[scan]
   comment = Reception du copieur (ecriture serveur autorisee)
   path = /shares/scan
   browseable = yes
   read only = no
   writable = yes
   valid users = svc-ged
   force user = svc-ged
   create mask = 0664
   directory mask = 0775

[entreprise]
   comment = Source documentaire (ecriture serveur autorisee)
   path = /shares/entreprise
   browseable = yes
   read only = no
   writable = yes
   guest ok = no
   valid users = svc-ged
   force user = svc-ged
   create mask = 0664
   directory mask = 0775
EOF

cat > "$WORK/samba/entrypoint-ro3.sh" <<EOF
#!/bin/bash
set -e
id -u $SMB_COMPTE >/dev/null 2>&1 || useradd -M -U -s /usr/sbin/nologin $SMB_COMPTE
printf '%s\n%s\n' '$SMB_SECRET' '$SMB_SECRET' | smbpasswd -a -s $SMB_COMPTE >/dev/null
mkdir -p /shares/scan /shares/entreprise
chown -R $SMB_COMPTE:$SMB_COMPTE /shares/scan /shares/entreprise
chmod -R u+rwX /shares/scan /shares/entreprise
exec smbd --foreground --no-process-group
EOF

cat > "$WORK/samba/Containerfile" <<EOF
FROM $IMAGE_SAMBA_BASE
COPY smb.conf /etc/samba/smb.conf
COPY entrypoint-ro3.sh /entrypoint-ro3.sh
RUN chmod 0755 /entrypoint-ro3.sh
ENTRYPOINT ["/entrypoint-ro3.sh"]
EOF

{
    echo '== entreprise =='
    releve_partage "$WORK/shares/entreprise"
    echo '== scan =='
    releve_partage "$WORK/shares/scan"
} > "$WORK/empreintes-avant.txt"
ok "empreintes initiales relevées ($(wc -l < "$WORK/empreintes-avant.txt") lignes)"

etape "2/12 Samba : écriture serveur autorisée pour svc-ged, puis partages montés par l'installateur"
"$RUNTIME" build -t "$IMAGE_SAMBA" "$WORK/samba" > "$WORK/build-samba.out" 2>&1 \
    || { cat "$WORK/build-samba.out"; ko "construction de l'image Samba dérivée"; }
"$RUNTIME" network create "$NET" >/dev/null
"$RUNTIME" run -d --name "$SAMBA" --network "$NET" --security-opt label=disable \
    -v "$WORK/shares/scan":/shares/scan \
    -v "$WORK/shares/entreprise":/shares/entreprise \
    "$IMAGE_SAMBA" >/dev/null

pret_samba=0
for _ in $(seq 1 40); do
    if "$RUNTIME" exec "$SAMBA" smbclient -L 127.0.0.1 -U "$SMB_COMPTE%$SMB_SECRET" >/dev/null 2>&1; then
        pret_samba=1
        break
    fi
    sleep 1
done
if [ "$pret_samba" -eq 1 ]; then ok "Samba prêt"; else "$RUNTIME" logs "$SAMBA" | tail -30; ko "Samba ne répond pas"; fi

printf 'preuve ecriture serveur ro3\n' > "$WORK/preuve-serveur.txt"
"$RUNTIME" cp "$WORK/preuve-serveur.txt" "$SAMBA:/tmp/preuve-serveur.txt"
for partage in entreprise scan; do
    if "$RUNTIME" exec "$SAMBA" smbclient "//127.0.0.1/$partage" -U "$SMB_COMPTE%$SMB_SECRET" \
        -c 'put /tmp/preuve-serveur.txt preuve-serveur.txt; del preuve-serveur.txt' \
        > "$WORK/ecriture-$partage.txt" 2>&1 && [ ! -e "$WORK/shares/$partage/preuve-serveur.txt" ]; then
        ok "écriture puis suppression côté serveur autorisées sur $partage"
    else
        cat "$WORK/ecriture-$partage.txt"
        ko "écriture côté serveur impossible sur $partage"
    fi
done

etape "3/12 conteneur Ubuntu 24.04 neuf et installateur réel exécuté (réception et source ro par défaut)"
"$RUNTIME" run -d --name "$UBUNTU" --hostname kged-ro3 --privileged \
    --security-opt label=disable --security-opt unmask=all \
    --network "$NET" -p "$PORT":80 \
    -v "$RACINE":/source:ro \
    "$IMAGE_UBUNTU_BASE" /sbin/init >/dev/null

pret_systemd=0
for _ in $(seq 1 60); do
    etat=$("$RUNTIME" exec "$UBUNTU" systemctl is-system-running 2>/dev/null || true)
    case "$etat" in running|degraded) pret_systemd=1; break ;; esac
    sleep 2
done
if [ "$pret_systemd" -eq 1 ]; then ok "systemd prêt dans le conteneur Ubuntu"; else "$RUNTIME" logs "$UBUNTU" | tail -30; ko "systemd non prêt"; fi

pret_dns=0
for _ in $(seq 1 30); do
    if "$RUNTIME" exec "$UBUNTU" getent hosts "$SAMBA" >/dev/null 2>&1; then pret_dns=1; break; fi
    sleep 1
done
if [ "$pret_dns" -eq 1 ]; then ok "DNS du banc résolu"; else ko "DNS du banc indisponible"; fi

if "$RUNTIME" exec -e KGED_SMB_SECRET="$SMB_SECRET" -e KGED_ADMIN_PASSWORD="$ADMIN_MDP" "$UBUNTU" \
    bash -lc "cd /source && tools/installer/installer-ubuntu.sh \
        --source=/source \
        --domaine=$DOMAINE --base=$BASE --admin=$ADMIN --http-clair \
        --smb-partage=//$SAMBA/scan --smb-compte=$SMB_COMPTE --smb-reception \
        --source 'entreprise=//$SAMBA/entreprise'" > "$WORK/installation.out" 2>&1; then
    ok "installateur Ubuntu réel exécuté sans option d'écriture (ro par défaut)"
else
    ko "installateur Ubuntu en échec"
fi

"$RUNTIME" exec "$UBUNTU" cat /var/log/kged-install.log > "$WORK/journal-installation.log"
exiger_grep 'Installation terminée avec succès\.' "$WORK/journal-installation.log" \
    "journal installateur : installation terminée avec succès"
exiger_grep 'mode de montage réel lu dans /proc/mounts = ro \(demandé : ro\)' \
    "$WORK/journal-installation.log" "journal installateur : mode réel relu ro dans /proc/mounts"
if [ "$(grep -c 'mode de montage réel lu dans /proc/mounts = ro (demandé : ro)' "$WORK/journal-installation.log")" -ge 2 ]; then
    ok "journal installateur : réception ET source relues en ro"
else
    ko "journal installateur : les deux montages ro ne sont pas journalisés"
fi

# Le cron d'ingestion posé par l'installateur tourne toutes les 2 minutes et partage le verrou
# `tache.lock` avec nos commandes de preuve. Dans ce conteneur jetable, on l'arrête le temps des
# contrôles pour ne pas confondre une collision de verrou avec un comportement de la garde.
if "$RUNTIME" exec "$UBUNTU" systemctl stop cron >/dev/null 2>&1; then
    ok "cron du conteneur de preuve arrêté (aucun chevauchement des verrous)"
else
    ko "arrêt du cron du conteneur impossible"
fi

etape "4/12 montages réels, déclarations GED et santé des sources"
"$RUNTIME" exec "$UBUNTU" bash -lc \
    "grep -E ' /srv/kged/(sources/entreprise|depot-surveille) ' /proc/mounts" \
    > "$WORK/montages-proc-mounts.txt"
exiger_grep ' /srv/kged/depot-surveille cifs ro,' "$WORK/montages-proc-mounts.txt" \
    "/proc/mounts : réception montée ro (par défaut, sans option)"
exiger_grep ' /srv/kged/sources/entreprise cifs ro,' "$WORK/montages-proc-mounts.txt" \
    "/proc/mounts : source CIFS montée ro (par défaut, sans option)"

"$RUNTIME" exec "$UBUNTU" mariadb -uroot -N -B "$BASE" \
    -e "SELECT nom, chemin, lecture_seule FROM sources_dossiers ORDER BY id" \
    > "$WORK/sources-dossiers.txt"
if grep -q $'entreprise\t/srv/kged/sources/entreprise\t1' "$WORK/sources-dossiers.txt"; then
    ok "sources_dossiers : entreprise déclarée lecture_seule=1"
else
    cat "$WORK/sources-dossiers.txt"
    ko "sources_dossiers : entreprise n'est pas déclarée lecture_seule=1"
fi

"$RUNTIME" exec "$UBUNTU" cat /srv/kged/fonds/.ged/depot-sources.json > "$WORK/depot-sources.json"
exiger_jq '.sources[] | select(.id == "smb-reception") | .reception == true and .lecture_seule == true and .chemin == "/srv/kged/depot-surveille"' \
    "$WORK/depot-sources.json" "depot-sources.json : réception déclarée lecture_seule=1"

"$RUNTIME" exec -u www-data -e "GED_ENV=/etc/kged/instance.env" "$UBUNTU" \
    /usr/bin/php8.4 /opt/kged/courant/tools/installer/controler.php sante-sources \
    > "$WORK/sante-installation.json"
exiger_jq '.ok == true' "$WORK/sante-installation.json" "santé des sources lisible"
exiger_jq '.sources[] | select(.nom == "entreprise") | .indexee == true and .etat_indexation == "termine" and .documents >= 20 and .avec_texte >= 20 and .lecture_seule == true and .montage == "ro" and .montage_en_ecart == false' \
    "$WORK/sante-installation.json" "santé : source entreprise indexée, montage réel ro, aucun écart"
exiger_jq '.receptions[] | select(.id == "smb-reception") | .disponible == true and .lecture_seule == true and .montage == "ro" and .montage_en_ecart == false and .alerte == null' \
    "$WORK/sante-installation.json" "santé : réception disponible, ro, aucun écart"

etape "5/12 ingestion des scans depuis le partage de réception ro (originaux conservés)"
ingestion_ok=0
for _ in $(seq 1 10); do
    if "$RUNTIME" exec -u www-data -e "GED_ENV=/etc/kged/instance.env" "$UBUNTU" \
        /usr/bin/php8.4 /opt/kged/courant/tools/tache.php ingestion --budget=30 --tours=10 \
        > "$WORK/ingestion.json" 2> "$WORK/ingestion.err"; then
        if grep -q '"etat":"deja_en_cours"' "$WORK/ingestion.json"; then
            sleep 3
            continue
        fi
        ingestion_ok=1
        break
    fi
    cat "$WORK/ingestion.err" "$WORK/ingestion.json"
    ko "tâche d'ingestion en échec"
done
if [ "$ingestion_ok" -eq 1 ]; then
    ok "tâche d'ingestion exécutée sur partage de réception ro"
else
    cat "$WORK/ingestion.err" "$WORK/ingestion.json"
    ko "tâche d'ingestion bloquée par un autre exécutant"
fi
"$RUNTIME" exec "$UBUNTU" mariadb -uroot -N -B "$BASE" \
    -e "SELECT COUNT(*) FROM documents WHERE meta LIKE '%\"source\":\"reception\"%'" \
    > "$WORK/scans-en-base.txt"
if [ "$(tr -d '[:space:]' < "$WORK/scans-en-base.txt")" = "2" ]; then
    ok "ingestion : les 2 scans du partage de réception sont en base"
else
    cat "$WORK/scans-en-base.txt"
    ko "ingestion : les 2 scans attendus ne sont pas en base"
fi
if [ -f "$WORK/shares/scan/scan-ro-001.txt" ] && [ -f "$WORK/shares/scan/scan-ro-002.txt" ]; then
    ok "les deux originaux du partage de réception sont toujours présents"
else
    ko "un original du partage de réception a disparu"
fi

etape "6/12 écran de santé HTTP et session administrateur réelle"
BASE_URL="http://127.0.0.1:$PORT"
HOTE="Host: $DOMAINE"
JAR="$WORK/cookies.txt"
curl -fsS -c "$JAR" -H "$HOTE" "$BASE_URL/connexion" -o "$WORK/connexion.html"
CSRF=$(grep -o 'name="csrf" value="[^"]*"' "$WORK/connexion.html" | head -1 | sed 's/.*value="//;s/"$//')
[ -n "$CSRF" ] || ko "jeton CSRF de connexion introuvable"
CODE=$(curl -sS -b "$JAR" -c "$JAR" -o /dev/null -w '%{http_code}' -H "$HOTE" -X POST "$BASE_URL/connexion" \
    --data-urlencode "identifiant=$ADMIN" --data-urlencode "mot_de_passe=$ADMIN_MDP" --data-urlencode "csrf=$CSRF")
if [ "$CODE" = "303" ]; then ok "connexion HTTP administrateur (303)"; else ko "connexion HTTP administrateur : code $CODE"; fi
curl -fsS -b "$JAR" -c "$JAR" -H "$HOTE" "$BASE_URL/sources/sante" -o "$WORK/sante.html"
exiger_grep 'ro \(cifs\)' "$WORK/sante.html" "écran /sources/sante : mode ro (cifs) affiché"
exiger_grep 'sante-reception-smb-reception-montage' "$WORK/sante.html" "écran /sources/sante : réception affichée"

csrf_frais() {
    curl -fsS -b "$JAR" -c "$JAR" -H "$HOTE" "$BASE_URL/application" -o "$WORK/page-application.html"
    grep -o 'name="csrf" value="[^"]*"' "$WORK/page-application.html" | head -1 | sed 's/.*value="//;s/"$//'
}

etape "7/12 garde à l'exécution : source ro remontée rw → classes et routes HTTP refusent"
simuler_rw() {
    local point="$1" partage="$2"
    "$RUNTIME" exec "$UBUNTU" umount "$point"
    "$RUNTIME" exec "$UBUNTU" mount -t cifs "$partage" "$point" \
        -o 'credentials=/etc/kged/smb-credentials,uid=www-data,gid=www-data,file_mode=0640,dir_mode=0750,iocharset=utf8,rw'
    "$RUNTIME" exec "$UBUNTU" bash -lc "grep ' $point ' /proc/mounts" >> "$WORK/montages-proc-mounts.txt"
}
restaurer_ro() {
    local point="$1"
    "$RUNTIME" exec "$UBUNTU" umount "$point"
    "$RUNTIME" exec "$UBUNTU" mount "$point"
    "$RUNTIME" exec "$UBUNTU" bash -lc "grep ' $point ' /proc/mounts" >> "$WORK/montages-proc-mounts.txt"
}

cat > "$WORK/preuve-porte.php" <<'PHP'
<?php
declare(strict_types=1);
require '/opt/kged/courant/vendor/autoload.php';
$config = new Ged\Config('/opt/kged/courant');
$pdo = Ged\Base::pdo($config);
$mode = $argv[1] ?? '';
if ($mode === 'indexation') {
    $source = null;
    foreach ((new Ged\Sources\Sources($config, $pdo))->tous() as $candidate) {
        if ($candidate['nom'] === 'entreprise') { $source = $candidate; break; }
    }
    if ($source === null) { fwrite(STDERR, "source entreprise absente\n"); exit(2); }
    try {
        (new Ged\Sources\Indexation($config, $pdo))->passer((int) $source['id'], 1);
        fwrite(STDERR, "NON_REFUSE indexation\n");
        exit(1);
    } catch (Throwable $e) {
        echo 'CLASSE_INDEXATION_REFUSEE: ' . $e->getMessage() . "\n";
        exit(0);
    }
}
if ($mode === 'ingestion') {
    try {
        $pilote = new Ged\Ingestion\Pilote(
            new Ged\Ingestion\Travaux($pdo), [], new Ged\Ingestion\DecoupeurInterne(), null, null,
            Ged\Ingestion\Fabrique::zoneTravail($config), $config,
        );
        $pilote->tic(1);
        fwrite(STDERR, "NON_REFUSE ingestion\n");
        exit(1);
    } catch (Throwable $e) {
        echo 'CLASSE_INGESTION_REFUSEE: ' . $e->getMessage() . "\n";
        exit(0);
    }
}
if ($mode === 'illisible') {
    $montages = new Ged\Sources\Montages('/tmp/ro3-mounts-absents');
    $refus = (new Ged\Sources\GardeMontage($config, $pdo, $montages))->refus();
    if ($refus === null || !str_contains($refus, 'illisible')) {
        fwrite(STDERR, "NON_REFUSE table illisible : " . ($refus ?? 'null') . "\n");
        exit(1);
    }
    $sante = Ged\Sources\Sante::depuisConfig($config, $pdo, $montages)->donnees();
    $alertes = implode(' ; ', array_filter($sante['alertes'], 'is_string'));
    if (!str_contains($alertes, 'garde de montage') || !str_contains($alertes, 'illisible')) {
        fwrite(STDERR, "CAUSE_NON_NOMMEE: $alertes\n");
        exit(1);
    }
    echo 'TABLE_ILLISIBLE_REFUSEE: ' . $refus . "\n";
    echo 'SANTE_CAUSE: ' . $alertes . "\n";
    exit(0);
}
fwrite(STDERR, "mode inconnu : $mode\n");
exit(2);
PHP
"$RUNTIME" cp "$WORK/preuve-porte.php" "$UBUNTU:/tmp/preuve-porte.php"

simuler_rw /srv/kged/sources/entreprise "//$SAMBA/entreprise"
exiger_grep ' /srv/kged/sources/entreprise cifs rw,' "$WORK/montages-proc-mounts.txt" \
    "montage entreprise remonté rw à l'insu de la GED"

code_refus=0
"$RUNTIME" exec -u www-data -e "GED_ENV=/etc/kged/instance.env" "$UBUNTU" \
    /usr/bin/php8.4 /opt/kged/courant/tools/tache.php indexation \
    > "$WORK/refus-indexation.json" 2> "$WORK/refus-indexation.err" || code_refus=$?
if [ "$code_refus" -eq 1 ] && grep -q '"etat":"refusee"' "$WORK/refus-indexation.json" \
    && grep -q 'garde de montage' "$WORK/refus-indexation.json" \
    && grep -q 'garde de montage' "$WORK/refus-indexation.err"; then
    ok "tâche indexation refusée (code 1, cause nommée)"
else
    cat "$WORK/refus-indexation.err" "$WORK/refus-indexation.json"
    ko "tâche indexation non refusée"
fi

if "$RUNTIME" exec -u www-data -e "GED_ENV=/etc/kged/instance.env" "$UBUNTU" \
    /usr/bin/php8.4 /tmp/preuve-porte.php indexation > "$WORK/refus-classe-indexation.txt" 2>&1 \
    && grep -q 'CLASSE_INDEXATION_REFUSEE' "$WORK/refus-classe-indexation.txt" \
    && grep -q 'garde de montage' "$WORK/refus-classe-indexation.txt"; then
    ok "classe Indexation refusée au point d'entrée commun"
else
    cat "$WORK/refus-classe-indexation.txt"
    ko "classe Indexation non refusée"
fi

CSRF=$(csrf_frais); [ -n "$CSRF" ] || ko "jeton CSRF absent avant reconstruction"
CODE=$(curl -sS -b "$JAR" -c "$JAR" -H "$HOTE" -o "$WORK/http-reconstruction.html" -w '%{http_code}' \
    -X POST "$BASE_URL/application/reconstruction-index" --data-urlencode "csrf=$CSRF")
if [ "$CODE" = "503" ] && grep -q 'garde de montage' "$WORK/http-reconstruction.html"; then
    ok "route HTTP /application/reconstruction-index refusée (503, cause nommée)"
else
    cat "$WORK/http-reconstruction.html"
    ko "route HTTP reconstruction-index non refusée (code $CODE)"
fi

CSRF=$(csrf_frais); [ -n "$CSRF" ] || ko "jeton CSRF absent avant scanner"
CODE=$(curl -sS -b "$JAR" -c "$JAR" -H "$HOTE" -o "$WORK/http-scanner.html" -w '%{http_code}' \
    -X POST "$BASE_URL/depot-fileserver/scanner" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "confirmation=1")
if [ "$CODE" = "503" ] && grep -q 'garde de montage' "$WORK/http-scanner.html"; then
    ok "route HTTP /depot-fileserver/scanner refusée (503, cause nommée)"
else
    cat "$WORK/http-scanner.html"
    ko "route HTTP scanner non refusée (code $CODE)"
fi

CSRF=$(csrf_frais); [ -n "$CSRF" ] || ko "jeton CSRF absent avant courrier"
CODE=$(curl -sS -b "$JAR" -c "$JAR" -H "$HOTE" -o "$WORK/http-courrier.html" -w '%{http_code}' \
    -X POST "$BASE_URL/courrier/comptes/1/traiter" --data-urlencode "csrf=$CSRF")
if [ "$CODE" = "503" ] && grep -q 'garde de montage' "$WORK/http-courrier.html"; then
    ok "route HTTP /courrier/comptes/1/traiter refusée (503, cause nommée)"
else
    cat "$WORK/http-courrier.html"
    ko "route HTTP courrier non refusée (code $CODE)"
fi

"$RUNTIME" exec -u www-data -e "GED_ENV=/etc/kged/instance.env" "$UBUNTU" \
    /usr/bin/php8.4 /opt/kged/courant/tools/installer/controler.php sante-sources \
    > "$WORK/sante-ecart-source.json"
exiger_jq '.sources[] | select(.nom == "entreprise") | .montage == "rw" and .montage_en_ecart == true and (.alerte | contains("montage en écriture (rw)"))' \
    "$WORK/sante-ecart-source.json" "santé : écart source ro montée rw nommé"
curl -fsS -b "$JAR" -c "$JAR" -H "$HOTE" "$BASE_URL/sources/sante" -o "$WORK/sante-ecart.html"
exiger_grep 'montage en écriture \(rw\)' "$WORK/sante-ecart.html" "écran de santé : alerte d'écart affichée"
restaurer_ro /srv/kged/sources/entreprise

etape "8/12 garde : réception ro remontée rw → ingestion refusée, santé en écart, puis retour ro"
simuler_rw /srv/kged/depot-surveille "//$SAMBA/scan"
exiger_grep ' /srv/kged/depot-surveille cifs rw,' "$WORK/montages-proc-mounts.txt" \
    "montage réception remonté rw à l'insu de la GED"

code_refus=0
"$RUNTIME" exec -u www-data -e "GED_ENV=/etc/kged/instance.env" "$UBUNTU" \
    /usr/bin/php8.4 /opt/kged/courant/tools/tache.php ingestion --budget=1 --tours=1 \
    > "$WORK/refus-ingestion.json" 2> "$WORK/refus-ingestion.err" || code_refus=$?
if [ "$code_refus" -eq 1 ] && grep -q '"etat":"refusee"' "$WORK/refus-ingestion.json" \
    && grep -q 'garde de montage' "$WORK/refus-ingestion.json" \
    && grep -q 'garde de montage' "$WORK/refus-ingestion.err"; then
    ok "tâche ingestion refusée (code 1, cause nommée)"
else
    cat "$WORK/refus-ingestion.err" "$WORK/refus-ingestion.json"
    ko "tâche ingestion non refusée"
fi

if "$RUNTIME" exec -u www-data -e "GED_ENV=/etc/kged/instance.env" "$UBUNTU" \
    /usr/bin/php8.4 /tmp/preuve-porte.php ingestion > "$WORK/refus-classe-ingestion.txt" 2>&1 \
    && grep -q 'CLASSE_INGESTION_REFUSEE' "$WORK/refus-classe-ingestion.txt" \
    && grep -q 'garde de montage' "$WORK/refus-classe-ingestion.txt"; then
    ok "classe Pilote refusée au point d'entrée commun"
else
    cat "$WORK/refus-classe-ingestion.txt"
    ko "classe Pilote non refusée"
fi

"$RUNTIME" exec -u www-data -e "GED_ENV=/etc/kged/instance.env" "$UBUNTU" \
    /usr/bin/php8.4 /opt/kged/courant/tools/installer/controler.php sante-sources \
    > "$WORK/sante-ecart-reception.json"
exiger_jq '.receptions[] | select(.id == "smb-reception") | .montage == "rw" and .montage_en_ecart == true and (.alerte | contains("montage en écriture (rw)"))' \
    "$WORK/sante-ecart-reception.json" "santé : écart réception ro montée rw nommé"
restaurer_ro /srv/kged/depot-surveille

etape "9/12 garde fermée si la table des montages est illisible (cause nommée dans la santé)"
if "$RUNTIME" exec -u www-data -e "GED_ENV=/etc/kged/instance.env" "$UBUNTU" \
    /usr/bin/php8.4 /tmp/preuve-porte.php illisible > "$WORK/refus-illisible.txt" 2>&1 \
    && grep -q 'TABLE_ILLISIBLE_REFUSEE' "$WORK/refus-illisible.txt" \
    && grep -q 'garde de montage' "$WORK/refus-illisible.txt" \
    && grep -q 'illisible' "$WORK/refus-illisible.txt" \
    && grep -q 'SANTE_CAUSE' "$WORK/refus-illisible.txt"; then
    ok "table de montages illisible : garde fermée et cause nommée dans la santé"
else
    cat "$WORK/refus-illisible.txt"
    ko "table de montages illisible : la garde ou la santé laisse passer"
fi

etape "10/12 tentatives d'écriture DIRECTES par www-data (touch, rm, mv) sur chaque montage ro"
"$RUNTIME" exec "$UBUNTU" bash -lc \
    "grep -E ' /srv/kged/(sources/entreprise|depot-surveille) ' /proc/mounts" \
    > "$WORK/montages-proc-mounts-final.txt"
exiger_grep ' /srv/kged/sources/entreprise cifs ro,' "$WORK/montages-proc-mounts-final.txt" \
    "/proc/mounts final : source entreprise ro"
exiger_grep ' /srv/kged/depot-surveille cifs ro,' "$WORK/montages-proc-mounts-final.txt" \
    "/proc/mounts final : réception ro"

epreuve_ecriture() {
    local point="$1" fichier="$2" libelle="$3" code sortie action
    for action in touch rm mv; do
        code=0
        case "$action" in
            touch)
                sortie=$("$RUNTIME" exec -u www-data "$UBUNTU" touch "$point/.preuve-ro3-touch" 2>&1) || code=$?
                ;;
            rm)
                sortie=$("$RUNTIME" exec -u www-data "$UBUNTU" rm -- "$point/$fichier" 2>&1) || code=$?
                ;;
            mv)
                sortie=$("$RUNTIME" exec -u www-data "$UBUNTU" mv -- "$point/$fichier" "$point/.preuve-ro3-deplace.txt" 2>&1) || code=$?
                ;;
        esac
        if [ "$code" -ne 0 ] && printf '%s' "$sortie" | grep -qi 'read-only file system'; then
            ok "$libelle : $action refusé ($sortie)"
        else
            printf 'code=%s sortie=%s\n' "$code" "$sortie"
            ko "$libelle : $action n'a pas échoué en Read-only file system"
        fi
    done
    if "$RUNTIME" exec "$UBUNTU" test -f "$point/$fichier"; then
        ok "$libelle : fichier cible toujours présent après touch/rm/mv"
    else
        ko "$libelle : le fichier cible a été altéré"
    fi
}

epreuve_ecriture /srv/kged/sources/entreprise \
    '01 Fournisseurs/Fournisseur Fictif/2026/facture-01.txt' 'source entreprise'
epreuve_ecriture /srv/kged/depot-surveille 'scan-ro-001.txt' 'réception scan'

etape "11/12 empreintes SHA-256 des deux partages avant/après"
{
    echo '== entreprise =='
    releve_partage "$WORK/shares/entreprise"
    echo '== scan =='
    releve_partage "$WORK/shares/scan"
} > "$WORK/empreintes-apres.txt"
if cmp -s "$WORK/empreintes-avant.txt" "$WORK/empreintes-apres.txt"; then
    ok "empreintes des deux partages identiques avant/après (chemins, tailles, SHA-256, fichiers cachés)"
else
    diff -u "$WORK/empreintes-avant.txt" "$WORK/empreintes-apres.txt" | head -60 || true
    ko "empreintes des partages différentes avant/après"
fi

etape "12/12 bilan"
printf 'empreintes avant : %s\n' "$(sha256sum "$WORK/empreintes-avant.txt" | cut -d' ' -f1)"
printf 'empreintes après : %s\n' "$(sha256sum "$WORK/empreintes-apres.txt" | cut -d' ' -f1)"
if [ "$NON" -eq 0 ]; then
    printf '\nPREUVE ro3 : %d OUI, 0 NON\n' "$OUI"
else
    printf '\nPREUVE ro3 : %d OUI, %d NON\n' "$OUI" "$NON"
    exit 1
fi
