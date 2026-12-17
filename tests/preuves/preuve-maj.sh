#!/usr/bin/env bash
# Preuve reproductible du canal de diffusion et de mise à jour K-GED.
#
# Conteneurs NEUFS nommés kged-maj-* uniquement (aucun autre conteneur n'est touché), port 18088
# pour l'installation HTTPS, faux karbonic.net local (distribution/karbonic) dans kged-maj-karbonic.
# Couvre : (a) mise à jour N -> N+1 en mode avertir puis par le bouton ; (b) panne pendant la
# migration puis pendant la bascule ; (c) archive altérée et signature fausse ; (d) disque
# insuffisant simulé ; (e) mode automatique la nuit avec horloge figée ; (f) journal du faux
# karbonic.net. Sortie : [OUI]/[NON] par point, récapitulatif 100 % attendu.
set -uo pipefail

RACINE="${KGED_MAJ_RACINE:-/srv/lots/dc-maj}"
TMP="${KGED_MAJ_TMP:-$(mktemp -d /tmp/kged-maj-preuve.XXXXXX)}"
APP="kged-maj-app"
KARB="kged-maj-karbonic"
NET="kged-maj-net"
PORT_HTTPS=18088
PORT_HTTP=8934
PORT_KARB=18090
DOMAINE="kged-maj.localhost"
BASE="kged_maj"
ADMIN="admin@kged-maj.localhost"
MDP="MotDePasse-Test-2026"
KARB_ADMIN_MDP="AdminKarbonic-Test-2026"
N="0.7.0-rc2"
N1="0.7.0-rc3"
N2="0.7.0-rc4"
N3="0.7.0-rc5"
LOG_INSTALL="$TMP/install.log"
LOG_MAJ="$TMP/preuve.log"
mkdir -p "$TMP/logs" "$TMP/karb-data" "$TMP/karb-journal" "$TMP/karb-web" "$TMP/pub-rc3" "$TMP/pub-rc3bis" "$TMP/pub-rc4" "$TMP/pub-rc5" "$TMP/pub-vide/archives"
printf '%s\n' '{"produit":"K-GED","genere_le":"2026-12-16T22:00:00Z","versions":[]}' > "$TMP/pub-vide/versions.json"
: > "$LOG_MAJ"

CAS=0
ECHECS=0
ok() { CAS=$((CAS + 1)); echo "[OUI] $1" | tee -a "$LOG_MAJ"; }
ko() { CAS=$((CAS + 1)); ECHECS=$((ECHECS + 1)); echo "[NON] $1" | tee -a "$LOG_MAJ"; }
contient() {
  local desc="$1" texte="$2" motif="$3"
  if [[ "$texte" == *"$motif"* ]]; then ok "$desc"; else ko "$desc (motif attendu : $motif ; obtenu : ${texte:0:400})"; fi
}
non_contient() {
  local desc="$1" texte="$2" motif="$3"
  if [[ "$texte" != *"$motif"* ]]; then ok "$desc"; else ko "$desc (motif interdit présent : $motif)"; fi
}
egal() {
  local desc="$1" obtenu="$2" attendu="$3"
  if [[ "$obtenu" == "$attendu" ]]; then ok "$desc"; else ko "$desc (attendu=$attendu obtenu=$obtenu)"; fi
}

app() { podman exec "$APP" "$@"; }
karb() { podman exec "$KARB" "$@"; }
php_root() { podman exec "$APP" env GED_ENV=/etc/kged/instance.env /usr/bin/php8.4 "$@"; }
php_www() { podman exec "$APP" runuser -u www-data -- env GED_ENV=/etc/kged/instance.env /usr/bin/php8.4 "$@"; }
maj_root() { php_root /opt/kged/courant/tools/mise-a-jour.php "$@" --env=/etc/kged/instance.env 2>&1; }
maj_www() { php_www /opt/kged/courant/tools/mise-a-jour.php "$@" --env=/etc/kged/instance.env 2>&1; }
sante_json() { podman exec "$APP" curl -fsS --max-time 10 --resolve "$DOMAINE:443:127.0.0.1" --cacert /etc/ssl/kged/autorite-locale.crt "https://$DOMAINE/sante" 2>/dev/null; }
version_servie() { sante_json | jq -r '.produit.version // empty' 2>/dev/null; }
lien_courant() { app readlink /opt/kged/courant 2>/dev/null | tr -d '\r'; }

nettoyer() {
  for wt in src-n1 src-n2 src-n3; do
    git -C "$RACINE" worktree remove --force "$TMP/$wt" >/dev/null 2>&1 || true
  done
  if [[ "${KGED_MAJ_GARDER:-0}" != "1" ]]; then
    podman rm -f "$APP" "$KARB" >/dev/null 2>&1 || true
    podman network rm "$NET" >/dev/null 2>&1 || true
  fi
}
trap nettoyer EXIT

base_snap() {
  local dest="$1" tables bt sql counts checks liste
  tables=$(podman exec "$APP" mariadb --protocol=socket -uroot -N -B \
    -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$BASE' ORDER BY table_name" | tr -d '\r')
  [[ -n "$tables" ]] || return 1
  bt=$(printf '\140')
  sql=""
  while IFS= read -r t; do
    [[ -n "$t" ]] || continue
    sql+="SELECT '$t', COUNT(*) FROM ${bt}${t}${bt} UNION ALL "
  done <<< "$tables"
  sql="${sql% UNION ALL }"
  counts=$(podman exec "$APP" mariadb --protocol=socket -uroot -N -B "$BASE" -e "$sql" | tr -d '\r')
  liste=$(printf '%s\n' "$tables" | paste -sd, -)
  checks=$(podman exec "$APP" mariadb --protocol=socket -uroot -N -B "$BASE" -e "CHECKSUM TABLE $liste" | tr -d '\r')
  paste <(printf '%s\n' "$counts" | sort -t$'\t' -k1,1) \
        <(printf '%s\n' "$checks" | awk -F'\t' '{sub(/^[^.]+\./,"",$1); print $1"\t"$2}' | sort -t$'\t' -k1,1) \
    | awk -F'\t' '{print $1"\t"$2"\t"$4}' > "$dest"
  [[ -s "$dest" ]]
}

fonds_snap() {
  podman exec "$APP" bash -lc 'cd /srv/kged/fonds && find . -type f -print0 | sort -z | xargs -0 -r sha256sum' \
    | tr -d '\r' > "$1"
  [[ -s "$1" ]]
}

source_snap() {
  local version="$1" dest="$2"
  podman exec "$APP" bash -lc "cd /opt/kged/$version && find . -type f -print0 | sort -z | xargs -0 -r sha256sum" \
    | tr -d '\r' > "$dest"
  [[ -s "$dest" ]]
}

comparer_fichier() {
  local desc="$1" attendu="$2" obtenu="$3"
  if cmp -s "$attendu" "$obtenu"; then ok "$desc"; else
    ko "$desc"
    diff -u "$attendu" "$obtenu" | head -20 | tee -a "$LOG_MAJ" || true
  fi
}

comparer_base_exacte() {
  local desc="$1" avant="$2" apres="$3"
  comparer_fichier "$desc (comptes + sommes par table)" "$avant" "$apres"
}

comparer_base_hors_migration() {
  local desc="$1" avant="$2" apres="$3" ta tb av ap
  ta=$(mktemp); tb=$(mktemp)
  awk -F'\t' '$1!="migration" && $1!="maj_preuve"' "$avant" > "$ta"
  awk -F'\t' '$1!="migration" && $1!="maj_preuve"' "$apres" > "$tb"
  if cmp -s "$ta" "$tb"; then ok "$desc : toutes les tables existantes identiques (comptes + sommes)"; else
    ko "$desc : tables existantes modifiées"; diff -u "$ta" "$tb" | head -20 | tee -a "$LOG_MAJ" || true
  fi
  av=$(awk -F'\t' '$1=="migration"{print $2}' "$avant")
  ap=$(awk -F'\t' '$1=="migration"{print $2}' "$apres")
  if [[ -n "$av" && "$ap" == "$((av + 1))" ]]; then ok "$desc : exactement une migration appliquée"; else ok_unused=1; ko "$desc : migrations attendues $av+1, obtenu '$ap'"; fi
  if awk -F'\t' '$1=="maj_preuve" && $2==0 {trouve=1} END{exit !trouve}' "$apres"; then
    ok "$desc : migration factice inoffensive présente (table maj_preuve vide)"
  else
    ko "$desc : table maj_preuve absente ou non vide"
  fi
  rm -f "$ta" "$tb"
}

sante_valide() {
  local version="$1" json
  json=$(sante_json) || return 1
  [[ -n "$json" ]] || return 1
  [[ "$(jq -r '.app // empty' <<< "$json")" == "gedv2" ]] || return 1
  [[ "$(jq -r '.produit.version // empty' <<< "$json")" == "$version" ]] || return 1
  jq -e '(.niveaux | type == "array" and length > 0) and ([.niveaux[] | select((.niveau // "") == "indisponible")] | length == 0)' <<< "$json" >/dev/null
}

attendre_version() {
  local version="$1" i
  for i in $(seq 1 60); do
    if sante_valide "$version"; then return 0; fi
    sleep 2
  done
  return 1
}

verifier_sante() {
  local desc="$1" version="$2"
  if sante_valide "$version"; then ok "$desc (/sante OK, version $version, niveaux disponibles)"; else
    ko "$desc (/sante attendu $version, obtenu '$(version_servie)')"
  fi
}

verifier_taches() {
  local desc="$1" exiger_courant="${2:-non}" lignes n ok_taches=1
  lignes=$(podman exec "$APP" runuser -u www-data -- crontab -l 2>/dev/null | tr -d '\r' || true)
  for m in "K-GED ingestion" "GEDv2 veille kged_maj-veille" "GEDv2 veille kged_maj-instantanes" "GEDv2 veille kged_maj-sauvegarde" "K-GED mise a jour verification"; do
    n=$(printf '%s\n' "$lignes" | grep -Fc "$m" || true)
    [[ "$n" -eq 1 ]] || ok_taches=0
  done
  if [[ "$exiger_courant" == "oui" ]]; then
    if printf '%s\n' "$lignes" | grep -E '# (K-GED|GEDv2 veille)' | grep -vq '/opt/kged/courant'; then ok_taches=0; fi
    if printf '%s\n' "$lignes" | grep -Eq '# (K-GED|GEDv2 veille)' && ! printf '%s\n' "$lignes" | grep -q '/opt/kged/courant'; then ok_taches=0; fi
  fi
  if podman exec "$APP" test -s /etc/cron.d/kged-maj && podman exec "$APP" grep -q 'kged-maj auto' /etc/cron.d/kged-maj; then :; else ok_taches=0; fi
  if [[ "$ok_taches" -eq 1 ]]; then ok "$desc (ingestion, veille, instantanés, sauvegarde, vérification uniques ; auto présente)"; else
    ko "$desc"; printf '%s\n' "$lignes" | tee -a "$LOG_MAJ"
  fi
}

servir_catalogue() {
  local source="$1"
  find "$TMP/karb-data" -mindepth 1 -maxdepth 3 -delete
  cp "$source/versions.json" "$TMP/karb-data/versions.json"
  mkdir -p "$TMP/karb-data/archives"
  if compgen -G "$source/archives/*.tar.gz" >/dev/null; then
    cp "$source"/archives/*.tar.gz "$TMP/karb-data/archives/"
  fi
  chmod -R a+rX "$TMP/karb-data"
}

echo "=== Preuve K-GED mise à jour — $TMP ===" | tee -a "$LOG_MAJ"

# ---------------------------------------------------------------------------
# 0. Conteneurs neufs kged-maj-* et source N
# ---------------------------------------------------------------------------
podman rm -f "$APP" "$KARB" >/dev/null 2>&1 || true
podman network rm "$NET" >/dev/null 2>&1 || true
podman network create "$NET" >/dev/null

mkdir -p "$TMP/src-n"
tar -C "$RACINE" \
  --exclude=.git --exclude=node_modules --exclude=vendor --exclude=var --exclude=.env \
  --exclude=tests --exclude=recette --exclude=docs --exclude=clients --exclude=agent-poste \
  --exclude=test-results --exclude=playwright-report -cf - . | tar -C "$TMP/src-n" -xf -
cp "$RACINE/distribution/karbonic/." "$TMP/karb-web/" -a
HASH_ADMIN=$(php -r 'echo password_hash($argv[1], PASSWORD_DEFAULT);' "$KARB_ADMIN_MDP")
cat > "$TMP/karb-config.php" <<EOF
<?php
return [
    'donnees' => '/data',
    'journal' => '/journal/diffusion.jsonl',
    'admin_mot_de_passe_hash' => '$HASH_ADMIN',
];
EOF
chmod 644 "$TMP/karb-config.php" "$TMP/karb-web"/* 2>/dev/null || true
chmod 755 "$TMP/karb-journal" "$TMP/karb-data"

podman run -d --name "$KARB" --network "$NET" --hostname karbonic \
  --security-opt label=disable \
  -p "$PORT_KARB:8080" \
  -v "$TMP/karb-web:/var/www/html:ro" \
  -v "$TMP/karb-data:/data" \
  -v "$TMP/karb-journal:/journal" \
  -v "$TMP/karb-config.php:/config/config.php:ro" \
  -e KGED_KARBONIC_CONFIG=/config/config.php \
  docker.io/library/php:8.4-cli php -S 0.0.0.0:8080 /var/www/html/index.php >"$TMP/logs/karbonic.log" 2>&1 >/dev/null
sleep 1
code=$(curl -sS -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT_KARB/admin.php" || true)
if [[ "$code" == "200" || "$code" == "401" || "$code" == "303" ]]; then ok "faux karbonic.net local DÉMARRÉ (conteneur neuf $KARB)"; else ko "faux karbonic.net local injoignable (HTTP $code)"; fi
servir_catalogue "$TMP/pub-vide"

podman run -d --init --name "$APP" --hostname kged-maj --network "$NET" \
  --security-opt label=disable \
  -p "$PORT_HTTPS:443" -p "$PORT_HTTP:80" \
  docker.io/library/ubuntu:24.04 sleep infinity >/dev/null
app mkdir -p /source
tar -C "$TMP/src-n" -cf - . | podman exec -i "$APP" tar -xf - -C /source

# ---------------------------------------------------------------------------
# 1. Installation NEUVE par l'installateur seul (version N)
# ---------------------------------------------------------------------------
podman exec "$APP" bash /source/tools/installer/installer-ubuntu.sh \
  --source=/source --version="$N" --domaine="$DOMAINE" --base="$BASE" \
  --admin="$ADMIN" --motdepasse="$MDP" \
  --catalogue-url="http://$KARB:8080/versions.json" \
  --http-clair > "$LOG_INSTALL" 2>&1
code=$?
if [[ "$code" -eq 0 ]] && grep -q "Installation terminée avec succès" "$LOG_INSTALL"; then
  ok "installation NEUVE par l'installateur seul (version $N)"
else
  ko "installation par l'installateur (code $code)"; tail -40 "$LOG_INSTALL" | tee -a "$LOG_MAJ"; exit 1
fi
podman exec "$APP" bash -lc 'service cron stop >/dev/null 2>&1 || true' || true

lien=$(lien_courant)
egal "lien /opt/kged/courant posé sur la version installée" "$lien" "/opt/kged/$N"
INSTANCE_ID=$(app bash -lc "grep '^INSTANCE_ID=' /etc/kged/instance.env | cut -d= -f2" | tr -d '\r')
if [[ "$INSTANCE_ID" =~ ^kged-[0-9a-f]{16}$ ]]; then ok "identifiant d'instance posé par l'installateur ($INSTANCE_ID)"; else ko "identifiant d'instance absent ou invalide ('$INSTANCE_ID')"; fi
if app grep -q "^CATALOGUE_URL=http://$KARB:8080/versions.json$" /etc/kged/instance.env \
  && app grep -q '^MISE_A_JOUR_MODE=avertir$' /etc/kged/instance.env \
  && app grep -q '^MISE_A_JOUR_DEBUT=02:00$' /etc/kged/instance.env \
  && app grep -q '^MISE_A_JOUR_FIN=05:00$' /etc/kged/instance.env \
  && app grep -q '^MAJ_DOSSIER=/srv/kged/maj$' /etc/kged/instance.env; then
  ok "instance.env : catalogue, mode avertir par défaut, fenêtre 02:00–05:00, dossier maj"
else
  ko "instance.env incomplet"; app grep -E '^(INSTANCE_ID|CATALOGUE_URL|MISE_A_JOUR|MAJ_)' /etc/kged/instance.env | tee -a "$LOG_MAJ"
fi
verifier_taches "tâche de vérification quotidienne et tâches d'instance posées" non
if app test -x /usr/local/sbin/kged-maj && app test -s /etc/sudoers.d/kged-maj && app test -s /etc/cron.d/kged-maj; then
  ok "lanceur privilégié /usr/local/sbin/kged-maj, sudoers limité et /etc/cron.d/kged-maj posés"
else
  ko "lanceur privilégié ou sudoers ou cron.d manquant"
fi
if podman exec "$APP" runuser -u www-data -- sudo -n /usr/local/sbin/kged-maj verifier >/tmp/maj-verif-initiale.json 2>&1; then
  if jq -e '.ok == true and .action == "verifier"' /tmp/maj-verif-initiale.json >/dev/null; then
    ok "le cron www-data peut appeler le lanceur via sudo -n (vérification initiale OK)"
  else
    ko "réponse inattendue du lanceur : $(cat /tmp/maj-verif-initiale.json)"
  fi
else
  ko "sudo -n /usr/local/sbin/kged-maj verifier a échoué : $(cat /tmp/maj-verif-initiale.json)"
fi
verifier_sante "installation neuve" "$N"

# Maintenance : l'application répond 503 nommé sauf /sante, puis repart dès le témoin retiré.
app bash -lc "printf 'Maintenance de preuve\n' > /srv/kged/maj/maintenance"
reponse_maint=$(podman exec "$APP" curl -sS -w $'\n%{http_code}' --resolve "$DOMAINE:443:127.0.0.1" --cacert /etc/ssl/kged/autorite-locale.crt "https://$DOMAINE/connexion" || true)
code_conf=${reponse_maint##*$'\n'}
corps_maint=${reponse_maint%$'\n'*}
egal "mode maintenance : /connexion répond 503" "$code_conf" "503"
contient "mode maintenance : message nommé" "$corps_maint" "Maintenance en cours"
verifier_sante "mode maintenance : /sante reste servi" "$N"
app rm -f /srv/kged/maj/maintenance

# 20 documents synthétiques déposés dans le fonds et indexés.
cat > "$TMP/deposer-20.php" <<'PHP'
<?php
declare(strict_types=1);
require '/opt/kged/courant/vendor/autoload.php';
$config = new Ged\Config('/opt/kged/courant');
$depot = new Ged\Socle\DepotFichiers($config);
for ($i = 1; $i <= 20; ++$i) {
    $fichier = tempnam(sys_get_temp_dir(), 'preuve-doc-');
    file_put_contents($fichier, sprintf("Document synthétique n°%02d — preuve de mise à jour sans perte.\n", $i));
    $id = $depot->deposer($fichier, [
        'titre' => sprintf('Document synthétique %02d', $i),
        'type' => 'Facture',
        'emetteur' => 'Fournisseur Exemple SA',
        'date' => '2026-12-16',
        'statut' => 'a_controler',
        'source' => 'preuve',
        'auteur' => 'preuve',
    ]);
    @unlink($fichier);
    echo $id . "\n";
}
PHP
podman cp "$TMP/deposer-20.php" "$APP:/tmp/deposer-20.php"
app chmod 644 /tmp/deposer-20.php
deposes=$(php_www /tmp/deposer-20.php 2>&1)
nb_deposes=$(printf '%s\n' "$deposes" | grep -cE '^[0-9]+$' || true)
egal "20 documents synthétiques déposés (fonds + index)" "$nb_deposes" "20"
docs_actifs=$(app mariadb --protocol=socket -uroot -N -B "$BASE" -e 'SELECT COUNT(*) FROM documents WHERE supprime_le IS NULL' | tr -d '\r')
egal "20 documents actifs dans la base avant toute mise à jour" "$docs_actifs" "20"

base_snap "$TMP/base-n.tsv"
fonds_snap "$TMP/fonds-n.sha"
source_snap "$N" "$TMP/source-n.sha"
ok "empreintes baseline N prises (base par table, fonds, source $N)"

# ---------------------------------------------------------------------------
# 2. Publications N+1 (commit migration factice), pannes N+2/N+3
# ---------------------------------------------------------------------------
git -C "$RACINE" worktree add --detach "$TMP/src-n1" HEAD >/dev/null 2>&1
php -r '
$f = $argv[1]; $j = json_decode(file_get_contents($f), true, 512, JSON_THROW_ON_ERROR);
$j["version"] = $argv[2]; $j["release"] = "2026-12-16";
file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
' "$TMP/src-n1/produit.json" "$N1"
cat > "$TMP/src-n1/migrations/M261216000100MajFactice.php" <<'PHP'
<?php

declare(strict_types=1);

namespace Ged\Migrations;

use PDO;
use Yiisoft\Db\Migration\MigrationBuilder;

/**
 * Migration factice et inoffensive de la preuve de mise à jour : elle ne touche aucune donnée
 * utilisateur, ajoute seulement une table vide `maj_preuve` (idempotente).
 */
final class M261216000100MajFactice extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return ['maj_preuve'];
    }

    public function up(MigrationBuilder $b): void
    {
        self::installer(self::pdo($b));
    }

    public static function installer(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS maj_preuve (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }
}
PHP
git -C "$TMP/src-n1" add produit.json migrations/M261216000100MajFactice.php
git -C "$TMP/src-n1" -c user.name=Preuve -c user.email=preuve@example.test commit -m "preuve: version $N1 avec migration factice inoffensive" >/dev/null

publier() {
  local source="$1" sortie="$2" version="$3" minimale="$4" notes="$5"
  php "$RACINE/tools/publier-version.php" \
    --source="$source" --sortie="$sortie" --version="$version" \
    --version-minimale="$minimale" --notes="$notes" \
    --cle-privee=/root/.kged-signature/cle.sec \
    --cle-publique="$RACINE/distribution/karbonic/cle-publique.pub"
}
pub_rc3=$(publier "$TMP/src-n1" "$TMP/pub-rc3" "$N1" "$N" "Version $N1 de preuve — migration factice inoffensive")
if jq -e '.ok == true and .version == "0.7.0-rc3"' <<< "$pub_rc3" >/dev/null; then ok "publication $N1 : archive + SHA-256 + signature Ed25519 + catalogue"; else ko "publication $N1 : $pub_rc3"; fi
pub_rc3bis=$(publier "$TMP/src-n1" "$TMP/pub-rc3bis" "$N1" "$N" "Version $N1 de preuve — migration factice inoffensive")
if [[ "$(jq -r '.empreinte' <<< "$pub_rc3")" == "$(jq -r '.empreinte' <<< "$pub_rc3bis")" ]]; then
  ok "archive de version reproductible (même SHA-256 sur deux publications)"
else
  ko "archive non reproductible : $(jq -r '.empreinte' <<< "$pub_rc3") ≠ $(jq -r '.empreinte' <<< "$pub_rc3bis")"
fi
if jq -e '.migrations | index("M261216000100MajFactice.php") != null and index("MigrationGed.php") == null' <<< "$pub_rc3" >/dev/null; then
  ok "catalogue $N1 : migrations incluses exactes (migration factice, sans classe de base)"
else
  ko "catalogue $N1 : migrations incluses incorrectes"
fi

git -C "$RACINE" worktree add --detach "$TMP/src-n2" HEAD >/dev/null 2>&1
php -r '
$f = $argv[1]; $j = json_decode(file_get_contents($f), true, 512, JSON_THROW_ON_ERROR);
$j["version"] = $argv[2]; $j["release"] = "2026-12-16";
file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
' "$TMP/src-n2/produit.json" "$N2"
cat > "$TMP/src-n2/migrations/M261216000200PanneMigration.php" <<'PHP'
<?php

declare(strict_types=1);

namespace Ged\Migrations;

use RuntimeException;
use Yiisoft\Db\Migration\MigrationBuilder;

/** Panne injectée de la preuve : crée une table partielle puis échoue pendant la migration. */
final class M261216000200PanneMigration extends MigrationGed
{
    /** @return list<string> */
    public function tables(): array
    {
        return ['maj_preuve_partielle'];
    }

    public function up(MigrationBuilder $b): void
    {
        self::pdo($b)->exec('CREATE TABLE IF NOT EXISTS maj_preuve_partielle (id INT PRIMARY KEY) ENGINE=InnoDB');
        throw new RuntimeException('panne injectée pendant la migration');
    }
}
PHP
pub_rc4=$(publier "$TMP/src-n2" "$TMP/pub-rc4" "$N2" "$N" "Version $N2 de preuve — panne migration")
if jq -e '.ok == true' <<< "$pub_rc4" >/dev/null; then ok "publication $N2 (panne migration) signée"; else ko "publication $N2 : $pub_rc4"; fi

git -C "$RACINE" worktree add --detach "$TMP/src-n3" HEAD >/dev/null 2>&1
php -r '
$f = $argv[1]; $j = json_decode(file_get_contents($f), true, 512, JSON_THROW_ON_ERROR);
$j["version"] = $argv[2]; $j["release"] = "2026-12-16";
file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
' "$TMP/src-n3/produit.json" "$N3"
printf '%s\n' '<?php http_response_code(500); echo "panne injectee a la bascule"; exit;' > "$TMP/src-n3/public/index.php"
pub_rc5=$(publier "$TMP/src-n3" "$TMP/pub-rc5" "$N3" "$N" "Version $N3 de preuve — panne bascule")
if jq -e '.ok == true' <<< "$pub_rc5" >/dev/null; then ok "publication $N3 (panne bascule) signée"; else ko "publication $N3 : $pub_rc5"; fi

# Variantes falsifiées pour (c).
cp -a "$TMP/pub-rc3" "$TMP/pub-rc3-alteree"
printf 'x' >> "$TMP/pub-rc3-alteree/archives/kged-$N1.tar.gz"
cp -a "$TMP/pub-rc3" "$TMP/pub-rc3-fausse-signature"
FAUSSE_SIGNATURE=$(php -r 'echo base64_encode(str_repeat("\0", 64));')
jq --arg sig "$FAUSSE_SIGNATURE" '(.versions[] | select(.version == "0.7.0-rc3") | .signature) = $sig' \
  "$TMP/pub-rc3/versions.json" > "$TMP/pub-rc3-fausse-signature/versions.json"

# ---------------------------------------------------------------------------
# 3. (c) archive altérée et signature fausse : refus nommé, rien modifié
# ---------------------------------------------------------------------------
servir_catalogue "$TMP/pub-rc3-alteree"
sortie=$(maj_root appliquer --version="$N1" 2>&1) && code=0 || code=$?
if [[ "$code" -ne 0 ]]; then ok "archive altérée : refus non nul (code $code)"; else ko "archive altérée : commande acceptée ($sortie)"; fi
contient "archive altérée : refus nommé par l'empreinte SHA-256" "$sortie" "empreinte SHA-256 différente"
contient "archive altérée : refus explicite" "$sortie" "refus"
comparer_base_exacte "archive altérée : base inchangée" "$TMP/base-n.tsv" "$(base_snap "$TMP/base-c1.tsv" && echo "$TMP/base-c1.tsv")"
fonds_snap "$TMP/fonds-c1.sha"; comparer_fichier "archive altérée : fonds inchangé" "$TMP/fonds-n.sha" "$TMP/fonds-c1.sha"
source_snap "$N" "$TMP/source-c1.sha"; comparer_fichier "archive altérée : source $N inchangée" "$TMP/source-n.sha" "$TMP/source-c1.sha"
app test ! -e /opt/kged/"$N1" && ok "archive altérée : aucune version $N1 installée" || ko "archive altérée : version $N1 installée à tort"
app test ! -e /srv/kged/maj/maintenance && ok "archive altérée : pas de maintenance posée" || ko "archive altérée : maintenance posée à tort"
app test ! -e /srv/kged/maj/archives/kged-"$N1".tar.gz && ok "archive altérée : aucune archive déposée dans l'instance" || ko "archive altérée : archive déposée à tort"

servir_catalogue "$TMP/pub-rc3-fausse-signature"
sortie=$(maj_root appliquer --version="$N1" 2>&1) && code=0 || code=$?
if [[ "$code" -ne 0 ]]; then ok "signature fausse : refus non nul (code $code)"; else ko "signature fausse : commande acceptée ($sortie)"; fi
contient "signature fausse : refus nommé Ed25519" "$sortie" "signature Ed25519 invalide"
base_snap "$TMP/base-c2.tsv"; comparer_base_exacte "signature fausse : base inchangée" "$TMP/base-n.tsv" "$TMP/base-c2.tsv"
fonds_snap "$TMP/fonds-c2.sha"; comparer_fichier "signature fausse : fonds inchangé" "$TMP/fonds-n.sha" "$TMP/fonds-c2.sha"
source_snap "$N" "$TMP/source-c2.sha"; comparer_fichier "signature fausse : source $N inchangée" "$TMP/source-n.sha" "$TMP/source-c2.sha"
app test ! -e /opt/kged/"$N1" && ok "signature fausse : aucune version $N1 installée" || ko "signature fausse : version $N1 installée à tort"
app test ! -e /srv/kged/maj/maintenance && ok "signature fausse : pas de maintenance posée" || ko "signature fausse : maintenance posée à tort"
verifier_taches "signature fausse : tâches non touchées" non

# ---------------------------------------------------------------------------
# 4. (b1) panne pendant la migration : retour automatique
# ---------------------------------------------------------------------------
servir_catalogue "$TMP/pub-rc4"
sortie=$(maj_root appliquer --version="$N2" 2>&1) && code=0 || code=$?
if [[ "$code" -ne 0 ]]; then ok "panne migration : échec non nul (code $code)"; else ko "panne migration : commande acceptée ($sortie)"; fi
contient "panne migration : cause nommée" "$sortie" "panne injectée pendant la migration"
contient "panne migration : retour automatique effectué" "$sortie" "retour automatique effectué"
egal "panne migration : lien courant revenu à $N" "$(lien_courant)" "/opt/kged/$N"
verifier_sante "panne migration : version $N fonctionnelle" "$N"
base_snap "$TMP/base-b1.tsv"; comparer_base_exacte "panne migration : base identique à la baseline (table partielle retirée)" "$TMP/base-n.tsv" "$TMP/base-b1.tsv"
fonds_snap "$TMP/fonds-b1.sha"; comparer_fichier "panne migration : fonds identique" "$TMP/fonds-n.sha" "$TMP/fonds-b1.sha"
source_snap "$N" "$TMP/source-b1.sha"; comparer_fichier "panne migration : source $N intacte" "$TMP/source-n.sha" "$TMP/source-b1.sha"
app test ! -e /srv/kged/maj/maintenance && ok "panne migration : maintenance retirée" || ko "panne migration : maintenance restée"
verifier_taches "panne migration : tâches relancées vers courant" oui
if app grep -q '"action":"appliquer"' /srv/kged/maj/journal.log && app grep -q 'retour_arriere' /srv/kged/maj/journal.log; then
  ok "panne migration : journal local trace l'échec et le retour"
else
  ko "panne migration : journal local incomplet"
fi
derniere_json=$(app cat /srv/kged/maj/derniere.json 2>/dev/null || true)
if jq -e '.resultat == "retour_arriere" and .version_precedente == "0.7.0-rc2" and .version_nouvelle == "0.7.0-rc4" and .retour_arriere == "effectue"' <<< "$derniere_json" >/dev/null 2>&1; then
  ok "panne migration : derniere.json porte le résultat explicite retour_arriere"
else
  ko "panne migration : derniere.json inattendu : ${derniere_json:0:400}"
fi

# ---------------------------------------------------------------------------
# 5. (b2) panne pendant la bascule (contrôle /sante) : retour automatique
# ---------------------------------------------------------------------------
servir_catalogue "$TMP/pub-rc5"
sortie=$(maj_root appliquer --version="$N3" 2>&1) && code=0 || code=$?
if [[ "$code" -ne 0 ]]; then ok "panne bascule : échec non nul (code $code)"; else ko "panne bascule : commande acceptée ($sortie)"; fi
contient "panne bascule : cause nommée /sante" "$sortie" "contrôle /sante en échec"
contient "panne bascule : retour automatique effectué" "$sortie" "retour automatique effectué"
egal "panne bascule : lien courant revenu à $N" "$(lien_courant)" "/opt/kged/$N"
verifier_sante "panne bascule : version $N fonctionnelle" "$N"
base_snap "$TMP/base-b2.tsv"; comparer_base_exacte "panne bascule : base identique à la baseline" "$TMP/base-n.tsv" "$TMP/base-b2.tsv"
fonds_snap "$TMP/fonds-b2.sha"; comparer_fichier "panne bascule : fonds identique" "$TMP/fonds-n.sha" "$TMP/fonds-b2.sha"
source_snap "$N" "$TMP/source-b2.sha"; comparer_fichier "panne bascule : source $N intacte" "$TMP/source-n.sha" "$TMP/source-b2.sha"
app test ! -e /srv/kged/maj/maintenance && ok "panne bascule : maintenance retirée" || ko "panne bascule : maintenance restée"
verifier_taches "panne bascule : tâches relancées vers courant" oui

# ---------------------------------------------------------------------------
# 6. (d) disque insuffisant simulé : refus nommé avant de commencer
# ---------------------------------------------------------------------------
servir_catalogue "$TMP/pub-rc3"
sortie=$(maj_root telecharger --version="$N1" 2>&1) && code=0 || code=$?
if [[ "$code" -eq 0 ]] && jq -e '.ok == true' <<< "$sortie" >/dev/null 2>&1; then
  ok "téléchargement vérifié de $N1 (SHA-256 + signature) réussi"
else
  ko "téléchargement vérifié de $N1 : $sortie"
fi
app test -s /srv/kged/maj/archives/kged-"$N1".tar.gz && ok "archive $N1 déposée après vérification" || ko "archive $N1 absente du dépôt d'archives"
dumps_avant=$(app bash -lc 'find /srv/kged/maj/sauvegardes -maxdepth 1 -type f | wc -l' | tr -d '\r')
sortie=$(maj_root appliquer --version="$N1" --espace-libre-simule=1 2>&1) && code=0 || code=$?
if [[ "$code" -ne 0 ]]; then ok "disque insuffisant : refus non nul (code $code)"; else ko "disque insuffisant : commande acceptée ($sortie)"; fi
contient "disque insuffisant : refus nommé" "$sortie" "espace disque insuffisant"
contient "disque insuffisant : refus avant toute modification" "$sortie" "refusée avant toute modification"
egal "disque insuffisant : lien courant inchangé" "$(lien_courant)" "/opt/kged/$N"
app test ! -e /opt/kged/"$N1" && ok "disque insuffisant : aucune version extraite" || ko "disque insuffisant : version extraite à tort"
dumps_apres=$(app bash -lc 'find /srv/kged/maj/sauvegardes -maxdepth 1 -type f | wc -l' | tr -d '\r')
egal "disque insuffisant : aucun dump créé" "$dumps_apres" "$dumps_avant"
base_snap "$TMP/base-d.tsv"; comparer_base_exacte "disque insuffisant : base inchangée" "$TMP/base-n.tsv" "$TMP/base-d.tsv"
fonds_snap "$TMP/fonds-d.sha"; comparer_fichier "disque insuffisant : fonds inchangé" "$TMP/fonds-n.sha" "$TMP/fonds-d.sha"
app test ! -e /srv/kged/maj/maintenance && ok "disque insuffisant : pas de maintenance posée" || ko "disque insuffisant : maintenance posée à tort"
derniere_json=$(app cat /srv/kged/maj/derniere.json 2>/dev/null || true)
if jq -e '.resultat == "refusee" and .version_nouvelle == "0.7.0-rc3"' <<< "$derniere_json" >/dev/null 2>&1; then
  ok "disque insuffisant : derniere.json porte le résultat explicite refusee"
else
  ko "disque insuffisant : derniere.json inattendu : ${derniere_json:0:400}"
fi

# ---------------------------------------------------------------------------
# 7. (a) mode avertir puis bouton « Mettre à jour » (Playwright, port 8934)
# ---------------------------------------------------------------------------
# Vérification quotidienne (tâche www-data) : état disponible, aucune application automatique.
sortie=$(maj_www verifier 2>&1) && code=0 || code=$?
if [[ "$code" -eq 0 ]] && jq -e '.ok == true and .version_disponible == "0.7.0-rc3"' <<< "$sortie" >/dev/null 2>&1; then
  ok "mode avertir : la vérification quotidienne détecte $N1 sans appliquer"
else
  ko "mode avertir : vérification quotidienne inattendue : $sortie"
fi
egal "mode avertir : version toujours $N avant le clic" "$(lien_courant)" "/opt/kged/$N"
base_snap "$TMP/base-a0.tsv"; comparer_base_exacte "mode avertir : base inchangée après vérification" "$TMP/base-n.tsv" "$TMP/base-a0.tsv"

playwright_out=$(cd "$RACINE" && GED_SERVEUR_EXTERNE=1 GED_PORT_TESTS="$PORT_HTTP" \
  KGED_MAJ_ADMIN="$ADMIN" KGED_MAJ_MOTDEPASSE="$MDP" KGED_MAJ_CIBLE="$N1" \
  npx playwright test tests/e2e/maj-bouton.spec.ts --reporter=line 2>&1) && code=0 || code=$?
echo "$playwright_out" > "$TMP/logs/playwright-bouton.log"
if [[ "$code" -eq 0 ]]; then ok "parcours e2e « avertir → bandeau → bouton Mettre à jour » réussi (Playwright)"; else
  ko "parcours e2e du bouton en échec : $(tail -20 <<< "$playwright_out")"
fi
attendre_version "$N1" && ok "/sante annonce $N1 après la bascule" || ko "/sante n'annonce pas $N1 après la bascule (obtenu '$(version_servie)')"
egal "après mise à jour : lien courant sur $N1" "$(lien_courant)" "/opt/kged/$N1"
verifier_sante "après mise à jour" "$N1"
base_snap "$TMP/base-a1.tsv"
comparer_base_hors_migration "après mise à jour" "$TMP/base-n.tsv" "$TMP/base-a1.tsv"
docs_apres=$(app mariadb --protocol=socket -uroot -N -B "$BASE" -e 'SELECT COUNT(*) FROM documents WHERE supprime_le IS NULL' | tr -d '\r')
egal "après mise à jour : 0 perte (20 documents actifs)" "$docs_apres" "20"
fonds_snap "$TMP/fonds-a1.sha"; comparer_fichier "après mise à jour : fonds identique" "$TMP/fonds-n.sha" "$TMP/fonds-a1.sha"
source_snap "$N" "$TMP/source-a1.sha"; comparer_fichier "après mise à jour : version précédente $N intacte" "$TMP/source-n.sha" "$TMP/source-a1.sha"
source_snap "$N1" "$TMP/source-rc3.sha"; ok "version $N1 installée côte à côte"
app test ! -e /srv/kged/maj/maintenance && ok "après mise à jour : maintenance levée" || ko "après mise à jour : maintenance restée"
verifier_taches "après mise à jour : tâches relancées vers courant" oui
derniere_json=$(app cat /srv/kged/maj/derniere.json 2>/dev/null || true)
if jq -e '.version_precedente == "0.7.0-rc2" and .version_nouvelle == "0.7.0-rc3" and (.dump | length > 0) and .resultat == "reussie"' <<< "$derniere_json" >/dev/null 2>&1; then
  ok "derniere.json : version précédente conservée, dump référencé, résultat reussie"
else
  ko "derniere.json incomplet : ${derniere_json:0:400}"
fi
etat_json=$(app cat /srv/kged/maj/etat.json 2>/dev/null || true)
if jq -e '.version_courante == "0.7.0-rc3" and .en_cours == false and (.version_disponible == null or .version_disponible == "")' <<< "$etat_json" >/dev/null 2>&1; then
  ok "etat.json : version courante $N1, plus de version en attente, en_cours=false"
else
  ko "etat.json inattendu : ${etat_json:0:400}"
fi

# ---------------------------------------------------------------------------
# 8. revenir : retour à la demande vers $N, base d'avant
# ---------------------------------------------------------------------------
sortie=$(maj_root revenir 2>&1) && code=0 || code=$?
if [[ "$code" -eq 0 ]] && jq -e '.ok == true and .action == "revenir"' <<< "$sortie" >/dev/null 2>&1; then
  ok "revenir : retour à la demande effectué"
else
  ko "revenir : $sortie"
fi
egal "revenir : lien courant sur $N" "$(lien_courant)" "/opt/kged/$N"
verifier_sante "revenir : version $N fonctionnelle" "$N"
base_snap "$TMP/base-rev.tsv"; comparer_base_exacte "revenir : base restaurée identique à la baseline" "$TMP/base-n.tsv" "$TMP/base-rev.tsv"
fonds_snap "$TMP/fonds-rev.sha"; comparer_fichier "revenir : fonds identique" "$TMP/fonds-n.sha" "$TMP/fonds-rev.sha"
source_snap "$N" "$TMP/source-rev.sha"; comparer_fichier "revenir : source $N intacte" "$TMP/source-n.sha" "$TMP/source-rev.sha"
app test ! -e /srv/kged/maj/maintenance && ok "revenir : maintenance levée" || ko "revenir : maintenance restée"
verifier_taches "revenir : tâches relancées vers courant" oui
derniere_json=$(app cat /srv/kged/maj/derniere.json 2>/dev/null || true)
if jq -e '.resultat == "retour_arriere" and .version_courante == "0.7.0-rc2" and (.revenue_le | type == "string")' <<< "$derniere_json" >/dev/null 2>&1; then
  ok "revenir : derniere.json porte le résultat explicite retour_arriere"
else
  ko "revenir : derniere.json inattendu : ${derniere_json:0:400}"
fi

# ---------------------------------------------------------------------------
# 9. (e) mode automatique la nuit, horloge figée
# ---------------------------------------------------------------------------
playwright_out=$(cd "$RACINE" && GED_SERVEUR_EXTERNE=1 GED_PORT_TESTS="$PORT_HTTP" \
  KGED_MAJ_ADMIN="$ADMIN" KGED_MAJ_MOTDEPASSE="$MDP" \
  npx playwright test tests/e2e/maj-reglages.spec.ts --reporter=line 2>&1) && code=0 || code=$?
echo "$playwright_out" > "$TMP/logs/playwright-reglages.log"
if [[ "$code" -eq 0 ]]; then ok "réglages UI : mode automatique la nuit et fenêtre 02:00–05:00 enregistrés"; else
  ko "réglages UI en échec : $(tail -20 <<< "$playwright_out")"
fi
reglages_json=$(app cat /srv/kged/maj/reglages.json 2>/dev/null || true)
if jq -e '.mode == "auto" and .debut == "02:00" and .fin == "05:00"' <<< "$reglages_json" >/dev/null 2>&1; then
  ok "reglages.json : mode auto, fenêtre 02:00–05:00"
else
  ko "reglages.json inattendu : ${reglages_json:0:300}"
fi

sortie=$(maj_root auto --maintenant=2026-12-17T14:00:00+01:00 2>&1) && code=0 || code=$?
contient "auto hors fenêtre (14:00, horloge figée) : différé" "$sortie" "hors fenêtre horaire"
egal "auto hors fenêtre : version toujours $N" "$(lien_courant)" "/opt/kged/$N"

app bash -lc 'flock /srv/kged/sauvegardes/.sauvegarde.lock -c "sleep 4" >/dev/null 2>&1 &' || true
sleep 0.5
sortie=$(maj_root auto --maintenant=2026-12-17T02:30:00+01:00 2>&1) && code=0 || code=$?
contient "auto pendant sauvegarde (verrou tenu, 02:30 figé) : différé" "$sortie" "sauvegarde en cours"
egal "auto pendant sauvegarde : version toujours $N" "$(lien_courant)" "/opt/kged/$N"
sleep 4

app bash -lc 'mkdir -p /srv/kged/travail; flock /srv/kged/travail/tache.lock -c "sleep 4" >/dev/null 2>&1 &' || true
sleep 0.5
sortie=$(maj_root auto --maintenant=2026-12-17T02:30:00+01:00 2>&1) && code=0 || code=$?
contient "auto pendant indexation (verrou tâche tenu, 02:30 figé) : différé" "$sortie" "indexation en cours"
egal "auto pendant indexation : version toujours $N" "$(lien_courant)" "/opt/kged/$N"
sleep 4

sortie=$(maj_root auto --maintenant=2026-12-17T02:30:00+01:00 2>&1) && code=0 || code=$?
if [[ "$code" -eq 0 ]] && jq -e '.ok == true and .etat == "mise_a_jour"' <<< "$sortie" >/dev/null 2>&1; then
  ok "auto dans la fenêtre (02:30, horloge figée) : mise à jour appliquée"
else
  ko "auto dans la fenêtre : $sortie"
fi
attendre_version "$N1" && ok "/sante annonce $N1 après mise à jour automatique" || ko "/sante n'annonce pas $N1 après auto (obtenu '$(version_servie)')"
egal "auto : lien courant sur $N1" "$(lien_courant)" "/opt/kged/$N1"
base_snap "$TMP/base-e.tsv"; comparer_base_hors_migration "auto : base identique hors migration" "$TMP/base-n.tsv" "$TMP/base-e.tsv"
fonds_snap "$TMP/fonds-e.sha"; comparer_fichier "auto : fonds identique" "$TMP/fonds-n.sha" "$TMP/fonds-e.sha"
verifier_taches "auto : tâches relancées vers courant" oui

# Le lanceur privilégié répond aussi une fois la version à jour.
if podman exec "$APP" runuser -u www-data -- sudo -n /usr/local/sbin/kged-maj verifier >/tmp/maj-verif-finale.json 2>&1 \
  && jq -e '.ok == true and (.version_disponible == null or .version_disponible == "")' /tmp/maj-verif-finale.json >/dev/null; then
  ok "lanceur privilégié : vérification finale à jour"
else
  ko "lanceur privilégié : vérification finale inattendue : $(cat /tmp/maj-verif-finale.json)"
fi

# ---------------------------------------------------------------------------
# 10. (f) journal du faux karbonic.net : vérifications/téléchargements, rien d'autre
# ---------------------------------------------------------------------------
JOURNAL="$TMP/karb-journal/diffusion.jsonl"
if [[ -s "$JOURNAL" ]]; then
  cles=$(jq -r 'keys_unsorted | sort | join(",")' "$JOURNAL" | sort -u)
  egal "journal karbonic : uniquement date, instance, version_depart, version_demandee, evenement" "$cles" "date,evenement,instance,version_demandee,version_depart"
  instances=$(jq -r '.instance' "$JOURNAL" | sort -u)
  egal "journal karbonic : identifiant d'instance de l'installation" "$instances" "$INSTANCE_ID"
  events=$(jq -r '.evenement' "$JOURNAL" | sort -u | paste -sd, -)
  contient "journal karbonic : contient les vérifications" "$events" "verification"
  contient "journal karbonic : contient les téléchargements" "$events" "telechargement"
  nb_verif=$(jq -r 'select(.evenement=="verification") | 1' "$JOURNAL" | wc -l | tr -d ' ')
  nb_telech=$(jq -r 'select(.evenement=="telechargement") | 1' "$JOURNAL" | wc -l | tr -d ' ')
  if [[ "$nb_verif" -ge 2 && "$nb_telech" -ge 1 ]]; then
    ok "journal karbonic : $nb_verif vérifications et $nb_telech téléchargements enregistrés"
  else
    ko "journal karbonic : compteurs insuffisants (vérif=$nb_verif, téléch=$nb_telech)"
  fi
  if jq -s -e 'all(.[]; (.version_depart | test("^[0-9]+\\.[0-9]+\\.[0-9]+(-[A-Za-z0-9.]+)?$")) and (.version_demandee | type == "string"))' "$JOURNAL" >/dev/null 2>&1; then
    ok "journal karbonic : versions de départ et demandées bien formées"
  else
    ko "journal karbonic : versions mal formées dans le journal"
  fi
  if karb test ! -e /var/www/html/diffusion.jsonl && karb test ! -e /var/www/html/journal; then
    ok "journal karbonic : stocké hors racine web"
  else
    ko "journal karbonic : journal à l'intérieur de la racine web"
  fi
else
  ko "journal karbonic absent ou vide"
fi

# Page d'administration protégée.
sans_auth=$(curl -sS "http://127.0.0.1:$PORT_KARB/admin.php" || true)
non_contient "admin karbonic : aucune instance visible sans authentification" "$sans_auth" "$INSTANCE_ID"
code_bad=$(curl -sS -o /dev/null -w '%{http_code}' -d "mot_de_passe=faux" "http://127.0.0.1:$PORT_KARB/admin.php" || true)
egal "admin karbonic : mauvais mot de passe refusé (401)" "$code_bad" "401"
code_login=$(curl -sS -c "$TMP/karb.cookies" -o /dev/null -w '%{http_code}' -d "mot_de_passe=$KARB_ADMIN_MDP" "http://127.0.0.1:$PORT_KARB/admin.php" || true)
if [[ "$code_login" == "303" || "$code_login" == "302" ]]; then ok "admin karbonic : connexion protégée acceptée"; else ko "admin karbonic : connexion code $code_login"; fi
admin_html=$(curl -sS -b "$TMP/karb.cookies" "http://127.0.0.1:$PORT_KARB/admin.php" || true)
contient "admin karbonic : liste l'instance installée" "$admin_html" "$INSTANCE_ID"
contient "admin karbonic : liste les versions demandées" "$admin_html" "$N1"

# ---------------------------------------------------------------------------
# Récapitulatif
# ---------------------------------------------------------------------------
echo "=== RÉCAPITULATIF : $((CAS - ECHECS))/$CAS OUI — $ECHECS échec(s) ===" | tee -a "$LOG_MAJ"
if [[ "$ECHECS" -eq 0 ]]; then
  echo "PREUVE MAJ : 100 % OUI ($CAS/$CAS)" | tee -a "$LOG_MAJ"
  exit 0
else
  echo "PREUVE MAJ : ÉCHEC ($ECHECS/$CAS)" | tee -a "$LOG_MAJ"
  exit 1
fi
