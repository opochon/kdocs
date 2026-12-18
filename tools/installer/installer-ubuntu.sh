#!/usr/bin/env bash
# K-GED — installateur de production pour Ubuntu Server 24.04 LTS.
#
# Idempotent et relançable : une seconde exécution ne recrée ni la base, ni le compte admin, ni les
# tâches planifiées, et ne réécrit aucun fichier dont le contenu n'a pas changé. Journal complet dans
# /var/log/kged-install.log (0600, sans mot de passe). S'arrête au premier échec avec une cause nommée.
#
# Ce que fait le script :
#   1. paquets (Apache 2, PHP 8.4 FPM + extensions, MariaDB, Poppler, Ghostscript, Tesseract fra/deu, LibreOffice
#      sans interface, cifs-utils, wireguard-tools, cron, outils Python) ;
#   2. base et utilisateur MariaDB (mot de passe aléatoire), configuration d'instance en 0600 hors du
#      dossier public (/etc/kged/instance.env, référencé par GED_ENV et par un lien .env dans le code) ;
#   3. code déployé dans /opt/kged/<version> avec lien /opt/kged/courant ; mise à jour = nouvelle
#      version + bascule du lien + contrôle /sante, retour au lien précédent si /sante échoue (le CODE
#      seulement : jamais les données) ;
#   4. fonds dans /srv/kged/fonds, sauvegardes dans /srv/kged/sauvegardes, autres dossiers d'instance
#      sous /srv/kged (sécurité, instantanés, dépôt séparé, travail, cache, mails) ;
#   5. vhost HTTPS (certificat fourni ou autorité locale générée) avec redirection http → https ;
#   6. sauvegarde nocturne vérifiée posée par `tools/sauvegarde.php --poser` (cron de www-data) ;
#   7. partage SMB facultatif monté dans un dossier surveillé via /etc/fstab, identifiants en 0600 ;
#   8. annuaire Active Directory / LDAP facultatif via le connecteur existant `src/Annuaire`, avec
#      SSO Kerberos/SPNEGO (libapache2-mod-auth-gssapi, krb5.conf, keytab 0600, SPN HTTP/<domaine>) ;
#   9. compte administrateur initial (mot de passe aléatoire affiché une fois, jamais journalisé) ;
#  10. contrôle complet : /sante 200, redirection http → https, écriture/lecture d'une pièce de test
#      puis mise à la corbeille, sauvegarde réelle relue par son manifeste, récapitulatif.
#
# Usage : sudo tools/installer/installer-ubuntu.sh [options]   (voir --help ou LISEZMOI.md)

set -Eeuo pipefail
umask 022

LOG=/var/log/kged-install.log

OPT=/opt/kged
COURANT="$OPT/courant"
ETC=/etc/kged
ENVFILE="$ETC/instance.env"
SSO_KEYTAB="$ETC/kged.keytab"
DATA=/srv/kged
FONDS="$DATA/fonds"
SAUVEGARDES="$DATA/sauvegardes"
TLS_DIR=/etc/ssl/kged
APACHE_CONF=/etc/apache2/sites-available/kged.conf
POOL_FPM=/etc/php/8.4/fpm/pool.d/kged.conf
PHP=/usr/bin/php8.4
FPM=/usr/sbin/php-fpm8.4
VENV="$OPT/venv"
VENV_PY="$VENV/bin/python3"
COMPOSER="$OPT/composer.phar"
WSUSER=www-data
WSGROUP=www-data

VERSION=""
SOURCE=""
DOMAINE="kged.localhost"
CERT=""
CLE=""
BASE="kged_prod"
ADMIN=""
ADMIN_PASSWORD="${KGED_ADMIN_PASSWORD:-}"
ADMIN_A_AFFICHER=""
SMB_PARTAGE=""
SMB_COMPTE="${KGED_SMB_COMPTE:-}"
SMB_SECRET="${KGED_SMB_SECRET:-}"
SMB_POINT="$DATA/depot-surveille"
SMB_RECEPTION=0
RECEPTION_ECRITURE=0
SOURCE_ECRITURE=0
SAUVEGARDE_TYPE=""
SAUVEGARDE_TYPE_EXPLICITE=0
SAUVEGARDE_DESTINATION_EXPLICITE=0
SAUVEGARDE_SMB_PARTAGE=""
SAUVEGARDE_SMB_POINT="$DATA/sauvegardes-smb"
SAUVEGARDE_SFTP_HOTE=""
SAUVEGARDE_SFTP_PORT="22"
SAUVEGARDE_SFTP_UTILISATEUR=""
SAUVEGARDE_SFTP_CHEMIN="/"
SAUVEGARDE_SFTP_CLE=""
SAUVEGARDE_SFTP_CLE_FICHIER=""
CATALOGUE_CLE_FICHIER=""
HTTP_CLAIR=0
CATALOGUE_URL="${KGED_CATALOGUE_URL:-https://karbonic.net/versions.json}"
CATALOGUE_EXPLICITE=0
MAJ_MODE="avertir"
MAJ_MODE_EXPLICITE=0
MAJ_DEBUT="02:00"
MAJ_DEBUT_EXPLICITE=0
MAJ_FIN="05:00"
MAJ_FIN_EXPLICITE=0
INSTANCE_ID=""
MAJ_DOSSIER="$DATA/maj"
declare -a SOURCES_CIFS=()
AD=0
AD_DOMAINE=""
AD_SERVEUR=""
AD_BASE_DN=""
AD_COMPTE=""
AD_SECRET=""
AD_SECRET_FICHIER=""
AD_TLS="ldaps"
AD_TLS_EXPLICITE=0
AD_CERTIFICAT="1"
AD_DROITS_MAX="0"
AD_CORRESPONDANCES=()
IA_URL=""
IA_MODELE=""
IA_CLE="${KGED_IA_CLE:-}"
IA_CLE_FOURNIE=0
[ -n "$IA_CLE" ] && IA_CLE_FOURNIE=1
IA_DELAI=""
IA_RAISONNEMENT=""
IA_MAX_TOKENS=""
OCR_VISION_URL=""
OCR_VISION_MODELE=""
OCR_VISION_CLE="${KGED_OCR_VISION_CLE:-}"
OCR_VISION_CLE_FOURNIE=0
[ -n "$OCR_VISION_CLE" ] && OCR_VISION_CLE_FOURNIE=1
OCR_VISION_DELAI=""
OCR_VISION_RAISONNEMENT=""
OCR_VISION_MAX_TOKENS=""

TLS_CA=""
PREVIOUS=""
VERSION_DIR=""
DB_PASS=""
SAUVEGARDE_CLE=""
ANNUAIRE_CLE=""
LIBREOFFICE_BIN=""

usage() {
    cat <<'EOF'
K-GED — installateur de production Ubuntu Server 24.04 LTS

Usage :
  sudo tools/installer/installer-ubuntu.sh [options]

Options principales :
  --version=<version>        version déployée sous /opt/kged/<version> (défaut : produit.json)
  --source=<dossier>         dossier du code source (défaut : racine du dépôt de ce script)
  --source "nom=//serveur/partage"  dossier source documentaire CIFS (répétable ; monté en
                             lecture seule `ro` par défaut sous /srv/kged/sources/<nom> avec le
                             compte de service SMB ; --source-ecriture pour le monter en écriture)
  --source-ecriture          choix explicite : monte les dossiers sources (`--source`) en
                             écriture (`rw`) au lieu de la lecture seule `ro` par défaut
  --domaine=<fqdn>           nom public du serveur (défaut : kged.localhost)
  --base=<kged_xxxx>         nom de la base MariaDB (défaut : kged_prod, formes kged_<nom>)
  --admin=<courriel>         compte administrateur initial (défaut : admin@<domaine>)
  --motdepasse=<secret>      mot de passe admin initial (défaut : aléatoire, affiché une fois)
                             (ou variable KGED_ADMIN_PASSWORD)
  --certificat=<fichier.pem> certificat TLS fourni (chaîne PEM ; peut contenir la clé privée)
  --cle=<fichier.key>        clé privée TLS (nécessaire si le certificat ne la contient pas)
                             Sans certificat fourni : autorité locale générée sous /etc/ssl/kged.
  --http-clair               sert aussi l'application en HTTP sur le port 80, sans redirection
                             (accès de test sur réseau local de confiance ; HTTPS reste servi).
                             Par défaut, le port 80 redirige en 301 vers HTTPS.

Canal de mise à jour (facultatif ; valeurs posées par l'installateur) :
  --catalogue-url=<url>      URL de versions.json sur karbonic.net
  --catalogue-cle-fichier=<fichier>  clé d'accès au catalogue (copiée en 0600 sous /etc/kged/catalogue.cle)
                             (défaut : https://karbonic.net/versions.json)
  --maj-mode=avertir|auto    mode par défaut de mise à jour (défaut : avertir)
  --maj-debut=HH:MM          début de la fenêtre automatique (défaut : 02:00, Europe/Zurich)
  --maj-fin=HH:MM            fin de la fenêtre automatique (défaut : 05:00, Europe/Zurich)

Partage SMB (facultatif, dossier d'ingestion surveillé ou de réception) :
  --smb-partage=//serveur/partage   partage à monter
  --smb-compte=<compte>             compte de service SMB
  --smb-secret=<mot de passe>       mot de passe SMB (ou variable KGED_SMB_SECRET)
  --smb-point=<dossier>             point de montage (défaut : /srv/kged/depot-surveille)
  --smb-reception                   dossier de réception : les originaux restent dans le partage
                                    (la GED en copie une pièce stable ; ni déplacement ni suppression)
  --reception-ecriture              choix explicite : monte le partage de réception en écriture
                                    (`rw`) ; par défaut il est monté en lecture seule (`ro`)

Destination de sauvegarde (facultatif ; défaut : dossier local $SAUVEGARDES) :
  --sauvegarde-destination=<dossier>  dossier local de sauvegarde
  --sauvegarde-smb=//serveur/partage  partage SMB/NAS monté sous /srv/kged/sauvegardes-smb
                                     (compte de service SMB : --smb-compte et --smb-secret)
  --sauvegarde-sftp-hote=<hote>       hôte SFTP (active SFTP avec les options suivantes)
  --sauvegarde-sftp-port=<port>       port SFTP (défaut : 22)
  --sauvegarde-sftp-compte=<compte>   compte SFTP
  --sauvegarde-sftp-chemin=<dossier>  dossier distant (défaut : /)
  --sauvegarde-sftp-cle=<fichier>     clé privée SFTP, copiée en 0600 sous /etc/kged
  (le test de connexion et la première restauration vérifiée sont faits automatiquement)

Annuaire Active Directory / LDAP (facultatif) :
  --ad-domaine=exemple.lan          domaine AD : détecte DNS SRV + rootDSE (LDAPS 636 puis StartTLS 389)
  --ad-compte=svc-ged@exemple.lan   compte de service (avec --ad-domaine, préremplit et teste la connexion)
  --ad-secret-fichier=<fichier>     lit le mot de passe depuis ce fichier (0600 conseillé)
  --ad-serveur=ldaps://hote:636     serveur LDAP/LDAPS explicite (facultatif si --ad-domaine)
  --ad-base-dn=DC=exemple,DC=lan    base DN explicite (facultatif si --ad-domaine)
  --ad-tls=ldaps|starttls           mode TLS (défaut : ldaps)
  --ad-certificat=0|1               vérification du certificat serveur (défaut : 1)
  --ad-droits-max=0|1               exiger les droits maximaux du compte de service (défaut : 0)
  --ad-correspondance=AD=GED        correspondance groupe AD → rôle/groupe K-GED (répétable)
  Sans --ad-secret-fichier, le mot de passe est lu sur l'ENTRÉE STANDARD (jamais en argument).
  Sans option AD, aucun annuaire n'est activé : l'écran web détecte au premier accès.

IA locale compatible OpenAI (facultatif, niveau 1) :
  --ia-url=http://hote:port/v1       point d'entrée du serveur de classement (ou …/chat/completions)
  --ia-modele=<modele>               modèle de classement (exige --ia-url)
  --ia-cle=<secret>                  clé éventuelle (ou variable KGED_IA_CLE)
  --ia-delai=<secondes>              délai d'un appel de classement (défaut : 180)
  --ia-raisonnement=auto|on|off      chat_template_kwargs.enable_thinking (défaut : auto)
  --ia-max-tokens=<jetons>           jetons générés max par classement (défaut : 3000)
  --ocr-vision-url=http://hote:port/v1  point d'entrée du moteur de vision (OCR niveau 1)
  --ocr-vision-modele=<modele>       modèle de vision (exige --ocr-vision-url)
  --ocr-vision-cle=<secret>          clé éventuelle (ou variable KGED_OCR_VISION_CLE)
  --ocr-vision-delai=<secondes>      délai d'un appel de vision (défaut : 120)
  --ocr-vision-raisonnement=auto|on|off  raisonnement du modèle OCR (défaut : off)
  --ocr-vision-max-tokens=<jetons>   jetons générés max par page (défaut : 2048)
  Sans --ia-url/--ia-modele, aucun moteur de classement n'est configuré : les règles seules
  continuent de proposer les pièces, sans appel réseau.

Authentification Windows (SSO Kerberos/SPNEGO, avec --ad) :
  L'installateur pose libapache2-mod-auth-gssapi, détecte le domaine (krb5.conf) et prépare la
  Location Apache /connexion/sso protégée par GSSAPI. Le keytab du compte de service est attendu
  dans /etc/kged/kged.keytab (mode 0600, propriétaire www-data), avec le SPN HTTP/<domaine>.
  Deux commandes côté AD (Windows), une seule fois :
    setspn -A HTTP/<domaine> <compte-service>
    ktpass -princ HTTP/<domaine>@<REALM> -mapuser <DOMAINE>\<compte-service> -crypto AES256-SHA1 -ptype KRB5_NT_PRINCIPAL -pass * -out kged.keytab
  puis copier kged.keytab sur le serveur dans /etc/kged/kged.keytab (chmod 600). Si le navigateur
  n'offre aucun ticket, l'écran de connexion garde le formulaire, sans erreur.

  --help                            affiche cette aide

Le fonds est placé dans /srv/kged/fonds et les sauvegardes dans /srv/kged/sauvegardes. La
configuration d'instance (dont le mot de passe de la base) vit dans /etc/kged/instance.env (0600,
hors du dossier public). Journal : /var/log/kged-install.log.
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

journaliser_fichier() {
    local fichier="$1" ligne
    while IFS= read -r ligne || [ -n "$ligne" ]; do
        if [[ "$ligne" =~ mot[[:space:]]de[[:space:]]passe[[:space:]]*: ]]; then
            journal "  [ligne contenant un mot de passe masquée dans le journal]"
        else
            journal "  $ligne"
        fi
    done < "$fichier"
}

# MODE DE MONTAGE RÉEL lu dans /proc/mounts : source de vérité du drapeau effectif (`ro`/`rw`) du
# montage noyau, et non de la seule option demandée. Affiche ro, rw, absent ou inconnu.
mode_montage_reel() {
    local point="$1" fichier="${2:-/proc/mounts}" point_proc options
    point_proc=$(printf '%s' "$point" | sed 's/ /\\040/g')
    options=$(awk -v p="$point_proc" '$2 == p { print $4; exit }' "$fichier" 2>/dev/null || true)
    if [ -z "$options" ]; then
        printf 'absent'
    elif printf ',%s,' "$options" | grep -q ',ro,'; then
        printf 'ro'
    elif printf ',%s,' "$options" | grep -q ',rw,'; then
        printf 'rw'
    else
        printf 'inconnu'
    fi
}

# Applique le mode demandé à un montage déjà présent quand /proc/mounts dit l'inverse (mise à jour
# d'une installation existante) puis revérifie le mode réel. Refus nommé si le mode ne correspond pas.
exiger_mode_montage() {
    local point="$1" attendu="$2" contexte="$3" mode_reel
    mode_reel=$(mode_montage_reel "$point")
    if [ "$mode_reel" != "$attendu" ]; then
        if ! mount -o "remount,$attendu" "$point" >/dev/null 2>&1; then
            echec "$contexte : $point est monté en mode « $mode_reel » alors que « $attendu » est exigé (remontage impossible ; démontez puis relancez)"
        fi
        mode_reel=$(mode_montage_reel "$point")
    fi
    if [ "$mode_reel" != "$attendu" ]; then
        echec "$contexte : $point est monté en mode « $mode_reel » dans /proc/mounts alors que « $attendu » est exigé"
    fi
}

executer() {
    local description="$1"
    shift
    journal "→ $description"
    local sortie code=0
    sortie=$(mktemp)
    if "$@" >"$sortie" 2>&1; then
        code=0
    else
        code=$?
    fi
    journaliser_fichier "$sortie"
    rm -f "$sortie"
    if [ "$code" -ne 0 ]; then
        echec "$description (code $code)"
    fi
}

est_systemd() {
    [ -d /run/systemd/system ] && command -v systemctl >/dev/null 2>&1
}

paquet_installe() {
    dpkg-query -W -f='${Status}' "$1" 2>/dev/null | grep -q 'install ok installed'
}

lire_env() {
    local cle="$1" fichier="$2"
    [ -f "$fichier" ] || return 0
    grep -E "^${cle}=" "$fichier" 2>/dev/null | tail -n 1 | cut -d= -f2- || true
}

sql_echapper() {
    printf '%s' "$1" | sed -e 's/\\/\\\\/g' -e "s/'/\\\\'/g"
}

installer_fichier() {
    local dest="$1" mode="$2" owner="$3"
    local dossier
    dossier=$(dirname "$dest")
    mkdir -p "$dossier"
    local tmp
    tmp=$(mktemp "$dossier/.kged-tmp.XXXXXX")
    cat > "$tmp"
    chmod "$mode" "$tmp"
    chown "$owner" "$tmp"
    if [ -f "$dest" ] && cmp -s "$tmp" "$dest"; then
        rm -f "$tmp"
        return 0
    fi
    mv -f "$tmp" "$dest"
}

basculer_version() {
    local cible="$1"
    local tmp="$OPT/.courant.$$.$RANDOM"
    ln -sfn "$cible" "$tmp"
    mv -Tf "$tmp" "$COURANT"
}

executer_www() {
    local description="$1"
    shift
    local script="$1"
    shift
    journal "→ $description"
    local sortie code=0
    sortie=$(mktemp)
    if runuser -u "$WSUSER" -- env GED_ENV="$ENVFILE" "$PHP" "$script" "$@" >"$sortie" 2>&1; then
        code=0
    else
        code=$?
    fi
    journaliser_fichier "$sortie"
    rm -f "$sortie"
    return "$code"
}

demarrer_mariadb() {
    if est_systemd; then
        systemctl enable mariadb >/dev/null 2>&1 || true
        systemctl start mariadb >/dev/null 2>&1 || systemctl restart mariadb >/dev/null 2>&1 || true
    else
        mkdir -p /run/mysqld
        chown mysql:mysql /run/mysqld
        if ! service mariadb status >/dev/null 2>&1; then
            if ! service mariadb start >/dev/null 2>&1; then
                journal "Démarrage MariaDB par l'init : échec, démarrage direct de mariadbd-safe."
                mkdir -p /var/log/mysql
                nohup mariadbd-safe --skip-syslog --user=mysql >/var/log/mysql/kged-mariadbd-safe.log 2>&1 &
            fi
        fi
    fi
    local i
    for i in $(seq 1 60); do
        if mariadb-admin --protocol=socket -uroot ping >/dev/null 2>&1; then
            journal "MariaDB répond (socket local)."
            return 0
        fi
        sleep 1
    done
    echec "MariaDB n'a pas répondu en 60 s (voir /var/log/mysql/erreur.log ou journalctl -u mariadb)"
}

demarrer_cron() {
    if est_systemd; then
        systemctl enable cron >/dev/null 2>&1 || true
        systemctl start cron >/dev/null 2>&1 || true
    else
        if ! service cron status >/dev/null 2>&1; then
            service cron start >/dev/null 2>&1 || nohup /usr/sbin/cron >/dev/null 2>&1 &
        fi
    fi
}

verifier_config_php_fpm() {
    mkdir -p /run/php
    chown "$WSUSER:$WSGROUP" /run/php
    if ! "$FPM" -t >/dev/null 2>&1; then
        journal "Configuration PHP-FPM invalide :"
        "$FPM" -t >&2 2>&1 || true
        echec "php-fpm8.4 -t a refusé la configuration $POOL_FPM"
    fi
}

verifier_config_apache() {
    if ! apache2ctl configtest >/dev/null 2>&1; then
        journal "Configuration Apache invalide :"
        apache2ctl configtest >&2 2>&1 || true
        echec "apache2ctl configtest a échoué (vhost $APACHE_CONF)"
    fi
}

recharger_php_fpm() {
    verifier_config_php_fpm
    if est_systemd; then
        systemctl enable php8.4-fpm >/dev/null 2>&1 || true
        if systemctl is-active --quiet php8.4-fpm; then
            systemctl reload php8.4-fpm || systemctl restart php8.4-fpm
        else
            systemctl start php8.4-fpm
        fi
    else
        if service php8.4-fpm status >/dev/null 2>&1; then
            service php8.4-fpm reload >/dev/null 2>&1 || { service php8.4-fpm stop >/dev/null 2>&1 || true; service php8.4-fpm start >/dev/null 2>&1; }
        else
            service php8.4-fpm start >/dev/null 2>&1 || "$FPM" -D
        fi
    fi
    journal "PHP-FPM rechargé (pool kged, socket /run/php/php8.4-fpm-kged.sock)."
}

recharger_apache() {
    verifier_config_apache
    if est_systemd; then
        systemctl enable apache2 >/dev/null 2>&1 || true
        if systemctl is-active --quiet apache2; then
            systemctl reload apache2 || systemctl restart apache2
        else
            systemctl start apache2
        fi
    else
        if service apache2 status >/dev/null 2>&1; then
            service apache2 reload >/dev/null 2>&1 || { service apache2 stop >/dev/null 2>&1 || true; sleep 1; service apache2 start >/dev/null 2>&1; }
        else
            service apache2 start >/dev/null 2>&1 || apache2ctl start
        fi
    fi
    journal "Apache rechargé (vhost HTTPS $APACHE_CONF)."
}

# Après une bascule de /opt/kged/courant, un simple rechargement gracieux d'Apache peut conserver
# l'ancien chemin résolu du DocumentRoot (constaté : la nouvelle version n'était pas servie). Un
# arrêt puis un démarrage complets re-résolvent le lien symbolique et vident le cache realpath de
# PHP-FPM : c'est ce que font ces deux fonctions pour la mise à jour et le retour arrière.
redemarrer_php_fpm() {
    verifier_config_php_fpm
    if est_systemd; then
        systemctl enable php8.4-fpm >/dev/null 2>&1 || true
        systemctl restart php8.4-fpm
    else
        service php8.4-fpm stop >/dev/null 2>&1 || true
        local i
        for i in $(seq 1 20); do
            service php8.4-fpm status >/dev/null 2>&1 || break
            sleep 0.5
        done
        service php8.4-fpm start >/dev/null 2>&1 || "$FPM" -D
    fi
    local j
    for j in $(seq 1 20); do
        [ -S /run/php/php8.4-fpm-kged.sock ] && break
        sleep 0.5
    done
    journal "PHP-FPM redémarré (pool kged)."
}

redemarrer_apache() {
    verifier_config_apache
    if est_systemd; then
        systemctl enable apache2 >/dev/null 2>&1 || true
        systemctl restart apache2
    else
        service apache2 stop >/dev/null 2>&1 || true
        local i
        for i in $(seq 1 20); do
            service apache2 status >/dev/null 2>&1 || break
            sleep 0.5
        done
        service apache2 start >/dev/null 2>&1 || apache2ctl start
    fi
    journal "Apache redémarré (vhost HTTPS $APACHE_CONF)."
}

sante_json_valide() {
    "$PHP" -r '
        $j = json_decode((string) stream_get_contents(STDIN), true);
        if (!is_array($j) || ($j["app"] ?? "") !== "gedv2") { exit(1); }
        $niveaux = $j["niveaux"] ?? null;
        if (!is_array($niveaux) || $niveaux === []) { exit(1); }
        foreach ($niveaux as $niveau) {
            if (!is_array($niveau) || ($niveau["niveau"] ?? "") === "indisponible") { exit(1); }
        }
        exit(0);
    ' < "$1"
}

sante_http() {
    local mode="$1" corps="$2"
    local opts=(-sS --max-time 8 --resolve "$DOMAINE:443:127.0.0.1" -o "$corps" -w '%{http_code}')
    if [ "$mode" = "strict" ] && [ -n "$TLS_CA" ]; then
        opts+=(--cacert "$TLS_CA")
    fi
    if [ "$mode" = "insecure" ]; then
        opts+=(-k)
    fi
    curl "${opts[@]}" "https://$DOMAINE/sante" 2>/dev/null || printf '000'
}

verifier_sante() {
    local essais="${1:-15}" i=0 code
    local corps
    corps=$(mktemp)
    local modes=("strict")
    if [ -z "$TLS_CA" ]; then
        modes=("strict" "insecure")
    fi
    while [ "$i" -lt "$essais" ]; do
        local mode
        for mode in "${modes[@]}"; do
            code=$(sante_http "$mode" "$corps")
            if [ "$code" = "200" ] && sante_json_valide "$corps"; then
                if [ "$mode" = "insecure" ]; then
                    journal "Contrôle /sante local avec vérification TLS désactivée (certificat fourni hors magasin système)."
                fi
                rm -f "$corps"
                return 0
            fi
        done
        sleep 1
        i=$((i + 1))
    done
    rm -f "$corps"
    return 1
}

nombre_tables_base() {
    mariadb --protocol=socket -uroot -N -B -e \
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$BASE'" 2>/dev/null || printf '0'
}

nombre_admins() {
    mariadb --protocol=socket -uroot -N -B "$BASE" -e \
        "SELECT COUNT(*) FROM comptes WHERE role IN ('admin', 'administrateur')" 2>/dev/null || printf '0'
}

retour_arriere() {
    local precedent="$1"
    journal "Retour arrière du CODE : bascule de $COURANT vers $precedent (aucune donnée n'est touchée)."
    basculer_version "$precedent"
    redemarrer_php_fpm
    redemarrer_apache
    if verifier_sante 12; then
        journal "Retour arrière vérifié : /sante répond à nouveau en 200 avec la version précédente."
    else
        journal "ATTENTION : /sante ne répond pas après le retour arrière du code."
    fi
}

afficher_admin_initial() {
    printf '\n=== COMPTE ADMINISTRATEUR INITIAL ===\nIdentifiant : %s\nMot de passe : %s\n(À noter maintenant : il n’est ni récupérable ni journalisé.)\n\n' \
        "$ADMIN" "$ADMIN_A_AFFICHER"
}

# ------------------------------------------------------------------ options
while [ $# -gt 0 ]; do
    opt="$1"
    val=""
    if [[ "$opt" == --*=* ]]; then
        val="${opt#*=}"
        opt="${opt%%=*}"
    elif [[ "$opt" == "--version" || "$opt" == "--source" || "$opt" == "--domaine" || "$opt" == "--base" \
        || "$opt" == "--admin" || "$opt" == "--motdepasse" || "$opt" == "--certificat" || "$opt" == "--cle" \
        || "$opt" == "--smb-partage" || "$opt" == "--smb-compte" || "$opt" == "--smb-secret" || "$opt" == "--smb-point" \
        || "$opt" == "--ad-domaine" || "$opt" == "--ad-serveur" || "$opt" == "--ad-base-dn" || "$opt" == "--ad-compte" \
        || "$opt" == "--ad-secret-fichier" || "$opt" == "--ad-secret" \
        || "$opt" == "--ad-tls" || "$opt" == "--ad-certificat" || "$opt" == "--ad-droits-max" || "$opt" == "--ad-correspondance" \
        || "$opt" == "--ia-url" || "$opt" == "--ia-modele" || "$opt" == "--ia-cle" || "$opt" == "--ia-delai" \
        || "$opt" == "--ia-raisonnement" || "$opt" == "--ia-max-tokens" \
        || "$opt" == "--ocr-vision-url" || "$opt" == "--ocr-vision-modele" || "$opt" == "--ocr-vision-cle" || "$opt" == "--ocr-vision-delai" \
        || "$opt" == "--ocr-vision-raisonnement" || "$opt" == "--ocr-vision-max-tokens" \
        || "$opt" == "--sauvegarde-destination" || "$opt" == "--sauvegarde-smb" \
        || "$opt" == "--sauvegarde-sftp-hote" || "$opt" == "--sauvegarde-sftp-port" \
        || "$opt" == "--sauvegarde-sftp-compte" || "$opt" == "--sauvegarde-sftp-chemin" \
        || "$opt" == "--sauvegarde-sftp-cle" \
        || "$opt" == "--catalogue-url" || "$opt" == "--catalogue-cle-fichier" || "$opt" == "--maj-mode" || "$opt" == "--maj-debut" || "$opt" == "--maj-fin" ]]; then
        [ $# -ge 2 ] || { echo "installateur : valeur manquante pour $opt" >&2; exit 1; }
        val="$2"
        shift
    fi
    case "$opt" in
        --version) VERSION="$val" ;;
        --source)
            if [[ "$val" == *=//* ]]; then
                SOURCES_CIFS+=("$val")
            else
                SOURCE="$val"
            fi
            ;;
        --domaine) DOMAINE="$val" ;;
        --base) BASE="$val" ;;
        --admin) ADMIN="$val" ;;
        --motdepasse) ADMIN_PASSWORD="$val" ;;
        --certificat) CERT="$val" ;;
        --cle) CLE="$val" ;;
        --smb-partage) SMB_PARTAGE="$val" ;;
        --smb-compte) SMB_COMPTE="$val" ;;
        --smb-secret) SMB_SECRET="$val" ;;
        --smb-point) SMB_POINT="$val" ;;
        --smb-reception) SMB_RECEPTION=1 ;;
        --reception-ecriture) RECEPTION_ECRITURE=1 ;;
        --source-ecriture) SOURCE_ECRITURE=1 ;;
        --sauvegarde-destination) SAUVEGARDES="$val"; SAUVEGARDE_DESTINATION_EXPLICITE=1 ;;
        --sauvegarde-smb) SAUVEGARDE_SMB_PARTAGE="$val"; SAUVEGARDE_TYPE="smb"; SAUVEGARDE_TYPE_EXPLICITE=1 ;;
        --sauvegarde-sftp-hote) SAUVEGARDE_SFTP_HOTE="$val"; SAUVEGARDE_TYPE="sftp"; SAUVEGARDE_TYPE_EXPLICITE=1 ;;
        --sauvegarde-sftp-port) SAUVEGARDE_SFTP_PORT="$val"; SAUVEGARDE_TYPE="sftp"; SAUVEGARDE_TYPE_EXPLICITE=1 ;;
        --sauvegarde-sftp-compte) SAUVEGARDE_SFTP_UTILISATEUR="$val"; SAUVEGARDE_TYPE="sftp"; SAUVEGARDE_TYPE_EXPLICITE=1 ;;
        --sauvegarde-sftp-chemin) SAUVEGARDE_SFTP_CHEMIN="$val"; SAUVEGARDE_TYPE="sftp"; SAUVEGARDE_TYPE_EXPLICITE=1 ;;
        --sauvegarde-sftp-cle) SAUVEGARDE_SFTP_CLE_FICHIER="$val"; SAUVEGARDE_TYPE="sftp"; SAUVEGARDE_TYPE_EXPLICITE=1 ;;
        --http-clair) HTTP_CLAIR=1 ;;
        --catalogue-url) CATALOGUE_URL="$val"; CATALOGUE_EXPLICITE=1 ;;
        --catalogue-cle-fichier) CATALOGUE_CLE_FICHIER="$val" ;;
        --maj-mode) MAJ_MODE="$val"; MAJ_MODE_EXPLICITE=1 ;;
        --maj-debut) MAJ_DEBUT="$val"; MAJ_DEBUT_EXPLICITE=1 ;;
        --maj-fin) MAJ_FIN="$val"; MAJ_FIN_EXPLICITE=1 ;;
        --ad) AD=1 ;;
        --ad-domaine) AD_DOMAINE="$val"; AD=1 ;;
        --ad-serveur) AD_SERVEUR="$val"; AD=1 ;;
        --ad-base-dn) AD_BASE_DN="$val"; AD=1 ;;
        --ad-compte) AD_COMPTE="$val"; AD=1 ;;
        --ad-secret-fichier) AD_SECRET_FICHIER="$val"; AD=1 ;;
        --ad-secret)
            echo "installateur : le mot de passe Active Directory ne doit jamais être passé en argument ; utilisez --ad-secret-fichier ou l’entrée standard." >&2
            exit 1 ;;
        --ad-tls) AD_TLS="$val"; AD_TLS_EXPLICITE=1; AD=1 ;;
        --ad-certificat) AD_CERTIFICAT="$val"; AD=1 ;;
        --ad-droits-max) AD_DROITS_MAX="$val"; AD=1 ;;
        --ad-correspondance) AD_CORRESPONDANCES+=("$val"); AD=1 ;;
        --ia-url) IA_URL="$val" ;;
        --ia-modele) IA_MODELE="$val" ;;
        --ia-cle) IA_CLE="$val"; IA_CLE_FOURNIE=1 ;;
        --ia-delai) IA_DELAI="$val" ;;
        --ia-raisonnement) IA_RAISONNEMENT="$val" ;;
        --ia-max-tokens) IA_MAX_TOKENS="$val" ;;
        --ocr-vision-url) OCR_VISION_URL="$val" ;;
        --ocr-vision-modele) OCR_VISION_MODELE="$val" ;;
        --ocr-vision-cle) OCR_VISION_CLE="$val"; OCR_VISION_CLE_FOURNIE=1 ;;
        --ocr-vision-delai) OCR_VISION_DELAI="$val" ;;
        --ocr-vision-raisonnement) OCR_VISION_RAISONNEMENT="$val" ;;
        --ocr-vision-max-tokens) OCR_VISION_MAX_TOKENS="$val" ;;
        --help|-h) usage; exit 0 ;;
        *) echo "installateur : option inconnue « $opt » (voir --help)" >&2; exit 1 ;;
    esac
    shift
done

# ------------------------------------------------------------------ prérequis et validation
if [ "$(id -u)" -ne 0 ]; then
    echo "installateur : root requis (sudo tools/installer/installer-ubuntu.sh)" >&2
    exit 1
fi
if [ ! -e "$LOG" ]; then
    touch "$LOG"
    chmod 600 "$LOG"
fi
journal "────────────────────────────────────────────────────────────────────"
journal "Installation K-GED — $(date '+%Y-%m-%d %H:%M:%S %Z')"

trap 'statut=$?; if [ "$statut" -ne 0 ]; then journal "ÉCHEC (code $statut, ligne $LINENO) : $BASH_COMMAND" >&2; fi' ERR

if [ -r /etc/os-release ]; then
    os_id=$(sed -n 's/^ID=//p' /etc/os-release | head -n 1 | tr -d '"')
    os_version_id=$(sed -n 's/^VERSION_ID=//p' /etc/os-release | head -n 1 | tr -d '"')
    os_pretty=$(sed -n 's/^PRETTY_NAME=//p' /etc/os-release | head -n 1 | tr -d '"')
else
    echec "/etc/os-release illisible : Ubuntu Server 24.04 LTS est requis"
fi
if [ "$os_id" != "ubuntu" ] || [ "$os_version_id" != "24.04" ]; then
    echec "cet installateur exige Ubuntu Server 24.04 LTS (détecté : ${os_pretty:-inconnu})"
fi

if [ -z "$SOURCE" ]; then
    SOURCE=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)
else
    [ -d "$SOURCE" ] || echec "dossier source introuvable : $SOURCE"
    SOURCE=$(cd "$SOURCE" && pwd -P)
fi
for requis in composer.json composer.lock produit.json public/index.php src/Kernel.php tools/installer/installer-ubuntu.sh tools/mise-a-jour.php distribution/karbonic/cle-publique.pub; do
    [ -e "$SOURCE/$requis" ] || echec "source incomplète : $SOURCE/$requis est absent"
done

if [ -z "$VERSION" ]; then
    VERSION=$(sed -n 's/^[[:space:]]*"version"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$SOURCE/produit.json" | head -n 1)
fi
[[ "$VERSION" =~ ^[A-Za-z0-9._+-]+$ ]] && [ "$VERSION" != "." ] && [ "$VERSION" != ".." ] \
    || echec "version invalide : « $VERSION »"
[[ "$DOMAINE" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$ ]] \
    || echec "nom de domaine invalide : « $DOMAINE »"
DOMAINE=$(printf '%s' "$DOMAINE" | tr '[:upper:]' '[:lower:]')
if [ -n "$CATALOGUE_CLE_FICHIER" ] && [ ! -r "$CATALOGUE_CLE_FICHIER" ]; then
    echec "clé d'accès au catalogue illisible : $CATALOGUE_CLE_FICHIER"
fi
[[ "$CATALOGUE_URL" =~ ^https?://[^[:space:]]+$ ]] \
    || echec "URL de catalogue invalide : « $CATALOGUE_URL » (http:// ou https:// attendu)"
case "$MAJ_MODE" in
    avertir) ;;
    auto|automatique|automatique_la_nuit) MAJ_MODE="auto" ;;
    *) echec "mode de mise à jour invalide : « $MAJ_MODE » (avertir ou auto attendu)" ;;
esac
[[ "$MAJ_DEBUT" =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]] || echec "heure de début de mise à jour invalide : « $MAJ_DEBUT » (HH:MM attendu)"
[[ "$MAJ_FIN" =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]] || echec "heure de fin de mise à jour invalide : « $MAJ_FIN » (HH:MM attendu)"
[ "$MAJ_DEBUT" != "$MAJ_FIN" ] || echec "fenêtre de mise à jour invalide : début et fin identiques ($MAJ_DEBUT)"
[[ "$BASE" =~ ^kged_[a-z0-9][a-z0-9_]{0,39}$ ]] \
    || echec "nom de base invalide : « $BASE » (formes permises : kged_<nom> en minuscules, chiffres, _)"
if [ -z "$ADMIN" ]; then
    ADMIN="admin@$DOMAINE"
fi
[[ "$ADMIN" =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ ]] \
    || echec "adresse de courriel administrateur invalide : « $ADMIN »"
if [ -n "$CERT" ]; then
    [ -r "$CERT" ] || echec "certificat TLS illisible : $CERT"
    if [ -n "$CLE" ]; then
        [ -r "$CLE" ] || echec "clé privée TLS illisible : $CLE"
    fi
elif [ -n "$CLE" ]; then
    echec "--cle exige --certificat"
fi
if [ "$SMB_RECEPTION" -eq 1 ] && [ -z "$SMB_PARTAGE" ]; then
    echec "--smb-reception exige --smb-partage"
fi
if [ "$RECEPTION_ECRITURE" -eq 1 ] && [ "$SMB_RECEPTION" -ne 1 ]; then
    echec "--reception-ecriture exige --smb-reception et --smb-partage"
fi
if [ "$SOURCE_ECRITURE" -eq 1 ] && [ "${#SOURCES_CIFS[@]}" -eq 0 ]; then
    echec "--source-ecriture exige au moins un --source nom=//serveur/partage"
fi
if [ -n "$SMB_PARTAGE" ] || [ "${#SOURCES_CIFS[@]}" -gt 0 ] || [ -n "$SMB_COMPTE" ] || [ -n "$SMB_SECRET" ]; then
    if [ -n "$SMB_PARTAGE" ] || [ "${#SOURCES_CIFS[@]}" -gt 0 ]; then
        [ -n "$SMB_COMPTE" ] && [ -n "$SMB_SECRET" ] \
            || echec "partage SMB : --smb-compte et --smb-secret sont exigés pour --smb-partage et --source"
    else
        echec "partage SMB : --smb-partage, --smb-compte et --smb-secret sont exigés ensemble"
    fi
    [[ "$SMB_SECRET" != *$'\n'* && "$SMB_SECRET" != *$'\r'* ]] || echec "secret SMB sur plusieurs lignes interdit"
    [[ "$SMB_COMPTE" != *$'\n'* && "$SMB_COMPTE" != *$'\r'* ]] || echec "compte SMB sur plusieurs lignes interdit"
    if [ -n "$SMB_PARTAGE" ]; then
        [[ "$SMB_PARTAGE" =~ ^//[^/[:space:]]+/[^/[:space:]]+$ ]] \
            || echec "partage SMB invalide : « $SMB_PARTAGE » (forme attendue : //serveur/partage)"
        [[ "$SMB_POINT" == /* && "$SMB_POINT" != "/" ]] || echec "point de montage SMB invalide : « $SMB_POINT »"
    fi
fi
if [ "${#SOURCES_CIFS[@]}" -gt 0 ]; then
    declare -A _sources_noms=() _sources_partages=()
    for entree in "${SOURCES_CIFS[@]}"; do
        [[ "$entree" =~ ^([A-Za-z0-9][A-Za-z0-9._-]*)=(//[^/[:space:]]+/[^/[:space:]]+)$ ]] \
            || echec "dossier source invalide : « $entree » (forme attendue : nom=//serveur/partage)"
        nom="${BASH_REMATCH[1]}"
        partage="${BASH_REMATCH[2]}"
        slug=$(printf '%s' "$nom" | tr '[:upper:]_' '[:lower:]-')
        [ -z "${_sources_noms[$slug]:-}" ] || echec "dossier source en double : « $nom »"
        [ -z "${_sources_partages[$partage]:-}" ] || echec "partage source en double : « $partage »"
        _sources_noms[$slug]=1
        _sources_partages[$partage]=1
    done
    unset _sources_noms _sources_partages
fi
if [ "$AD" -eq 1 ]; then
    if [ -n "$AD_DOMAINE" ]; then
        [ -n "$AD_COMPTE" ] || echec "annuaire : --ad-compte est exigé avec --ad-domaine pour tester la connexion"
    else
        [ -n "$AD_SERVEUR" ] && [ -n "$AD_BASE_DN" ] && [ -n "$AD_COMPTE" ] \
            || echec "annuaire : --ad-domaine et --ad-compte, ou --ad-serveur, --ad-base-dn et --ad-compte, sont exigés"
    fi
    if [ -n "$AD_SECRET_FICHIER" ]; then
        [ -r "$AD_SECRET_FICHIER" ] || echec "annuaire : fichier du mot de passe illisible : $AD_SECRET_FICHIER"
        IFS= read -r AD_SECRET < "$AD_SECRET_FICHIER" || true
        AD_SECRET="${AD_SECRET%$'\r'}"
    fi
    if [ -z "$AD_SECRET" ]; then
        if [ -t 0 ]; then
            read -r -s -p "Mot de passe du compte de service Active Directory : " AD_SECRET
            printf '\n' >&2
        else
            IFS= read -r AD_SECRET || true
            AD_SECRET="${AD_SECRET%$'\r'}"
        fi
    fi
    [ -n "$AD_SECRET" ] || echec "annuaire : mot de passe du compte de service exigé (entrée standard ou --ad-secret-fichier)"
    [[ "$AD_TLS" == "ldaps" || "$AD_TLS" == "starttls" ]] || echec "--ad-tls attend ldaps ou starttls"
    [[ "$AD_CERTIFICAT" == "0" || "$AD_CERTIFICAT" == "1" ]] || echec "--ad-certificat attend 0 ou 1"
    [[ "$AD_DROITS_MAX" == "0" || "$AD_DROITS_MAX" == "1" ]] || echec "--ad-droits-max attend 0 ou 1"
fi
if [ -n "$IA_URL" ] || [ -n "$IA_MODELE" ] || [ "$IA_CLE_FOURNIE" -eq 1 ] || [ -n "$IA_DELAI" ] \
    || [ -n "$IA_RAISONNEMENT" ] || [ -n "$IA_MAX_TOKENS" ]; then
    [ -n "$IA_URL" ] && [ -n "$IA_MODELE" ] \
        || echec "IA : --ia-url et --ia-modele sont exigés ensemble"
    [[ "$IA_URL" =~ ^https?://[^[:space:]]+$ ]] || echec "IA : URL invalide « $IA_URL » (http:// ou https:// attendu)"
    [[ "$IA_MODELE" != *$'\n'* && "$IA_MODELE" != *$'\r'* ]] || echec "IA : nom de modèle sur plusieurs lignes interdit"
    if [ -n "$IA_DELAI" ]; then
        [[ "$IA_DELAI" =~ ^[0-9]+$ ]] && [ "$IA_DELAI" -ge 5 ] || echec "IA : --ia-delai attend un entier ≥ 5 secondes"
    fi
    if [ -n "$IA_RAISONNEMENT" ]; then
        [[ "$IA_RAISONNEMENT" == "auto" || "$IA_RAISONNEMENT" == "on" || "$IA_RAISONNEMENT" == "off" ]] \
            || echec "IA : --ia-raisonnement attend auto, on ou off"
    fi
    if [ -n "$IA_MAX_TOKENS" ]; then
        [[ "$IA_MAX_TOKENS" =~ ^[0-9]+$ ]] && [ "$IA_MAX_TOKENS" -ge 64 ] \
            || echec "IA : --ia-max-tokens attend un entier ≥ 64"
    fi
fi
if [ -n "$OCR_VISION_URL" ] || [ -n "$OCR_VISION_MODELE" ] || [ "$OCR_VISION_CLE_FOURNIE" -eq 1 ] || [ -n "$OCR_VISION_DELAI" ] \
    || [ -n "$OCR_VISION_RAISONNEMENT" ] || [ -n "$OCR_VISION_MAX_TOKENS" ]; then
    [ -n "$OCR_VISION_URL" ] && [ -n "$OCR_VISION_MODELE" ] \
        || echec "OCR vision : --ocr-vision-url et --ocr-vision-modele sont exigés ensemble"
    [[ "$OCR_VISION_URL" =~ ^https?://[^[:space:]]+$ ]] || echec "OCR vision : URL invalide « $OCR_VISION_URL » (http:// ou https:// attendu)"
    [[ "$OCR_VISION_MODELE" != *$'\n'* && "$OCR_VISION_MODELE" != *$'\r'* ]] || echec "OCR vision : nom de modèle sur plusieurs lignes interdit"
    if [ -n "$OCR_VISION_DELAI" ]; then
        [[ "$OCR_VISION_DELAI" =~ ^[0-9]+$ ]] && [ "$OCR_VISION_DELAI" -ge 5 ] || echec "OCR vision : --ocr-vision-delai attend un entier ≥ 5 secondes"
    fi
    if [ -n "$OCR_VISION_RAISONNEMENT" ]; then
        [[ "$OCR_VISION_RAISONNEMENT" == "auto" || "$OCR_VISION_RAISONNEMENT" == "on" || "$OCR_VISION_RAISONNEMENT" == "off" ]] \
            || echec "OCR vision : --ocr-vision-raisonnement attend auto, on ou off"
    fi
    if [ -n "$OCR_VISION_MAX_TOKENS" ]; then
        [[ "$OCR_VISION_MAX_TOKENS" =~ ^[0-9]+$ ]] && [ "$OCR_VISION_MAX_TOKENS" -ge 64 ] \
            || echec "OCR vision : --ocr-vision-max-tokens attend un entier ≥ 64"
    fi
fi

journal "Source : $SOURCE"
journal "Version : $VERSION — domaine : $DOMAINE — base : $BASE"
journal "Fonds : $FONDS — sauvegardes : $SAUVEGARDES"

# ------------------------------------------------------------------ 1. paquets
installer_paquets() {
    local paquets=(
        apache2 libapache2-mod-auth-gssapi mariadb-server mariadb-client poppler-utils ghostscript
        tesseract-ocr tesseract-ocr-fra tesseract-ocr-deu
        libreoffice-core-nogui libreoffice-writer-nogui libreoffice-calc-nogui libreoffice-impress-nogui
        cifs-utils acl openssh-client wireguard-tools openssl curl ca-certificates gnupg software-properties-common
        cron sudo python3 python3-venv unzip
        php8.4-fpm php8.4-cli php8.4-mysql php8.4-mbstring php8.4-xml php8.4-gd php8.4-intl
        php8.4-zip php8.4-curl php8.4-ldap php8.4-opcache
    )
    local manquants=() p
    for p in "${paquets[@]}"; do
        if ! paquet_installe "$p"; then
            manquants+=("$p")
        fi
    done
    if [ "${#manquants[@]}" -eq 0 ]; then
        journal "Paquets requis déjà installés."
    else
        journal "Installation des paquets manquants (${#manquants[@]})…"
        export DEBIAN_FRONTEND=noninteractive
        local apt_opts=(-o Acquire::http::Timeout=30 -o Acquire::https::Timeout=30 -o Acquire::Retries=3)
        executer "apt-get update" apt-get "${apt_opts[@]}" update -qq
        if ! apt-cache policy php8.4-fpm 2>/dev/null | grep -q 'Candidate: 8\.4'; then
            if [ ! -x /usr/bin/add-apt-repository ]; then
                executer "installation des prérequis du dépôt PHP (software-properties-common)" \
                    apt-get "${apt_opts[@]}" install -y --no-install-recommends software-properties-common ca-certificates gnupg curl
            fi
            if ! grep -Rqs 'ondrej/php' /etc/apt/sources.list /etc/apt/sources.list.d/ 2>/dev/null; then
                executer "ajout du dépôt PHP 8.4 (ppa:ondrej/php)" add-apt-repository -y ppa:ondrej/php
                executer "apt-get update après ajout du dépôt" apt-get "${apt_opts[@]}" update -qq
            fi
        fi
        executer "apt-get install (paquets K-GED)" \
            apt-get "${apt_opts[@]}" install -y --no-install-recommends "${manquants[@]}"
    fi

    for binaire in /usr/bin/php8.4 /usr/sbin/php-fpm8.4 /usr/bin/mariadb /usr/bin/mariadb-dump /usr/bin/soffice /usr/bin/gs; do
        [ -x "$binaire" ] || echec "binaire requis absent après installation : $binaire"
    done
    local extensions=(json mbstring pdo_mysql xml gd intl zip curl ldap sodium fileinfo)
    local modules ext
    modules=$("$PHP" -m 2>/dev/null || true)
    for ext in "${extensions[@]}"; do
        if ! printf '%s\n' "$modules" | grep -iqx "$ext"; then
            echec "extension PHP requise absente : $ext"
        fi
    done
    journal "PHP $("$PHP" -r 'echo PHP_VERSION;') et extensions requises présentes."
    journal "MariaDB : $(mariadb --version 2>/dev/null | head -n 1)"
    journal "Ghostscript : $(gs --version 2>/dev/null | head -n 1)"
}

# ------------------------------------------------------------------ 2. Python PyMuPDF
installer_python() {
    mkdir -p "$OPT"
    if [ -x "$VENV_PY" ] && "$VENV_PY" -c 'import pymupdf' >/dev/null 2>&1; then
        journal "PyMuPDF déjà présent dans $VENV."
        return 0
    fi
    if [ ! -x "$VENV_PY" ]; then
        executer "création de l'environnement Python $VENV" python3 -m venv "$VENV"
    fi
    executer "installation de PyMuPDF dans $VENV" \
        "$VENV/bin/pip" install --disable-pip-version-check --no-cache-dir pymupdf==1.26.7
    "$VENV_PY" -c 'import pymupdf' >/dev/null 2>&1 \
        || echec "PyMuPDF reste indisponible dans $VENV (l'installateur PHP en a besoin pour la retouche PDF)"
    journal "PyMuPDF disponible : $("$VENV_PY" -c 'import pymupdf; print(pymupdf.VersionBind)')"
}

# ------------------------------------------------------------------ 3. Composer
installer_composer() {
    mkdir -p "$OPT"
    if [ -s "$COMPOSER" ]; then
        journal "Composer déjà présent : $COMPOSER"
        return 0
    fi
    local tmpdir
    tmpdir=$(mktemp -d)
    local installeur="$tmpdir/composer-setup.php" signature="$tmpdir/installer.sig"
    if ! curl -fsSL --max-time 60 https://composer.github.io/installer.sig -o "$signature"; then
        rm -rf "$tmpdir"
        echec "téléchargement de la signature Composer impossible (réseau requis)"
    fi
    if ! curl -fsSL --max-time 120 https://getcomposer.org/installer -o "$installeur"; then
        rm -rf "$tmpdir"
        echec "téléchargement de l'installateur Composer impossible (réseau requis)"
    fi
    local attendue obtenue
    attendue=$(tr -d '[:space:]' < "$signature")
    obtenue=$("$PHP" -r 'echo hash_file("sha384", $argv[1]);' "$installeur")
    if [ -z "$attendue" ] || [ "$attendue" != "$obtenue" ]; then
        rm -rf "$tmpdir"
        echec "signature SHA-384 de l'installateur Composer invalide"
    fi
    executer "installation de Composer dans $COMPOSER" \
        "$PHP" "$installeur" --quiet --install-dir="$OPT" --filename=composer.phar
    rm -rf "$tmpdir"
    chmod 0755 "$COMPOSER"
    journal "Composer installé : $("$PHP" "$COMPOSER" --version 2>/dev/null | head -n 1)"
}

# ------------------------------------------------------------------ 4. arborescence des données
installer_arborescence() {
    mkdir -p "$ETC" "$DATA" "$FONDS" "$SAUVEGARDES" \
        "$DATA/securite" "$DATA/instantanes" "$DATA/depot-separe" "$DATA/export-depot-fileserver" \
        "$DATA/secours" "$DATA/travail" "$DATA/cache" "$DATA/cache/twig" "$DATA/mails" "$DATA/depot-surveille" \
        "$MAJ_DOSSIER" "$MAJ_DOSSIER/archives" "$MAJ_DOSSIER/sauvegardes"
    chown root:"$WSGROUP" "$ETC"
    chmod 0750 "$ETC"
    # Le dossier racine /srv/kged reste la propriété de root mais son groupe www-data peut le
    # traverser ; chaque dossier de données appartient à www-data et lui seul y écrit.
    chown root:"$WSGROUP" "$DATA"
    chmod 0750 "$DATA"
    local d
    for d in "$FONDS" "$SAUVEGARDES" "$DATA/securite" "$DATA/instantanes" "$DATA/depot-separe" \
        "$DATA/export-depot-fileserver" "$DATA/secours" "$DATA/travail" "$DATA/cache" \
        "$DATA/cache/twig" "$DATA/mails" "$DATA/depot-surveille" "$MAJ_DOSSIER"; do
        # Relance : un partage déjà monté (souvent en lecture seule) garde les droits de son
        # montage ; on ne touche ni à son propriétaire ni à son mode.
        if mountpoint -q "$d"; then
            continue
        fi
        chown "$WSUSER:$WSGROUP" "$d"
        chmod 0750 "$d"
    done
    chown root:root "$MAJ_DOSSIER/archives" "$MAJ_DOSSIER/sauvegardes"
    chmod 0700 "$MAJ_DOSSIER/archives" "$MAJ_DOSSIER/sauvegardes"
    journal "Arborescence de données prête sous $DATA (fonds et sauvegardes appartiennent à $WSUSER ; dossier de mise à jour : $MAJ_DOSSIER)."
}

# ------------------------------------------------------------------ 5. valeurs d'instance
preparer_valeurs_env() {
    INSTANCE_ID=$(lire_env INSTANCE_ID "$ENVFILE")
    if [ -z "$INSTANCE_ID" ]; then
        INSTANCE_ID="kged-$(openssl rand -hex 8)"
    fi
    if [ "$CATALOGUE_EXPLICITE" -eq 0 ]; then
        CATALOGUE_URL=$(lire_env CATALOGUE_URL "$ENVFILE")
    fi
    CATALOGUE_URL="${CATALOGUE_URL:-https://karbonic.net/versions.json}"
    if [ "$MAJ_MODE_EXPLICITE" -eq 0 ]; then
        MAJ_MODE=$(lire_env MISE_A_JOUR_MODE "$ENVFILE")
    fi
    MAJ_MODE="${MAJ_MODE:-avertir}"
    case "$MAJ_MODE" in
        auto|automatique|automatique_la_nuit) MAJ_MODE="auto" ;;
        *) MAJ_MODE="avertir" ;;
    esac
    if [ "$MAJ_DEBUT_EXPLICITE" -eq 0 ]; then
        MAJ_DEBUT=$(lire_env MISE_A_JOUR_DEBUT "$ENVFILE")
    fi
    MAJ_DEBUT="${MAJ_DEBUT:-02:00}"
    if [ "$MAJ_FIN_EXPLICITE" -eq 0 ]; then
        MAJ_FIN=$(lire_env MISE_A_JOUR_FIN "$ENVFILE")
    fi
    MAJ_FIN="${MAJ_FIN:-05:00}"
    if [ "$SAUVEGARDE_DESTINATION_EXPLICITE" -eq 0 ]; then
        local destination_existante
        destination_existante=$(lire_env SAUVEGARDE_DESTINATION "$ENVFILE")
        if [ -n "$destination_existante" ]; then
            SAUVEGARDES="$destination_existante"
        fi
    fi
    if [ "$SAUVEGARDE_TYPE_EXPLICITE" -eq 0 ]; then
        SAUVEGARDE_TYPE=$(lire_env SAUVEGARDE_TYPE "$ENVFILE")
    fi
    SAUVEGARDE_TYPE="${SAUVEGARDE_TYPE:-dossier}"
    case "$SAUVEGARDE_TYPE" in
        dossier|smb|sftp) ;;
        *) echo "installateur : type de sauvegarde invalide « $SAUVEGARDE_TYPE » (dossier, smb ou sftp)" >&2; exit 1 ;;
    esac
    if [ "$SAUVEGARDE_TYPE" = "smb" ]; then
        [ -n "$SAUVEGARDE_SMB_PARTAGE" ] || SAUVEGARDE_SMB_PARTAGE=$(lire_env SAUVEGARDE_SMB_PARTAGE "$ENVFILE")
        [[ "$SAUVEGARDE_SMB_PARTAGE" =~ ^//[^/[:space:]]+/[^/[:space:]]+$ ]] \
            || { echo "installateur : --sauvegarde-smb attend //serveur/partage" >&2; exit 1; }
        [ -n "$SMB_COMPTE" ] && [ -n "$SMB_SECRET" ] \
            || { echo "installateur : --sauvegarde-smb exige --smb-compte et --smb-secret" >&2; exit 1; }
    fi
    if [ "$SAUVEGARDE_TYPE" = "sftp" ]; then
        [ -n "$SAUVEGARDE_SFTP_HOTE" ] || SAUVEGARDE_SFTP_HOTE=$(lire_env SAUVEGARDE_SFTP_HOTE "$ENVFILE")
        [ -n "$SAUVEGARDE_SFTP_UTILISATEUR" ] || SAUVEGARDE_SFTP_UTILISATEUR=$(lire_env SAUVEGARDE_SFTP_UTILISATEUR "$ENVFILE")
        [ -n "$SAUVEGARDE_SFTP_CHEMIN" ] || SAUVEGARDE_SFTP_CHEMIN=$(lire_env SAUVEGARDE_SFTP_CHEMIN "$ENVFILE")
        [ -n "$SAUVEGARDE_SFTP_CLE" ] || SAUVEGARDE_SFTP_CLE=$(lire_env SAUVEGARDE_SFTP_CLE "$ENVFILE")
        [ -n "$SAUVEGARDE_SFTP_HOTE" ] && [ -n "$SAUVEGARDE_SFTP_UTILISATEUR" ] \
            || { echo "installateur : SFTP exige --sauvegarde-sftp-hote et --sauvegarde-sftp-compte" >&2; exit 1; }
        if [ -z "$SAUVEGARDE_SFTP_CLE_FICHIER" ] && [ -z "$SAUVEGARDE_SFTP_CLE" ]; then
            echo "installateur : SFTP exige --sauvegarde-sftp-cle" >&2
            exit 1
        fi
        if [ -n "$SAUVEGARDE_SFTP_CLE_FICHIER" ] && [ ! -r "$SAUVEGARDE_SFTP_CLE_FICHIER" ]; then
            echo "installateur : clé privée SFTP illisible : $SAUVEGARDE_SFTP_CLE_FICHIER" >&2
            exit 1
        fi
        [[ "$SAUVEGARDE_SFTP_PORT" =~ ^[0-9]+$ ]] || { echo "installateur : port SFTP invalide" >&2; exit 1; }
    fi
    DB_PASS=$(lire_env DB_PASS "$ENVFILE")
    if [ -z "$DB_PASS" ]; then
        DB_PASS=$(openssl rand -hex 24)
    fi
    SAUVEGARDE_CLE=$(lire_env SAUVEGARDE_CLE "$ENVFILE")
    if [ -z "$SAUVEGARDE_CLE" ]; then
        SAUVEGARDE_CLE=$(openssl rand -base64 32 | tr -d '\n')
    fi
    ANNUAIRE_CLE=$(lire_env ANNUAIRE_CLE "$ENVFILE")
    if [ -z "$ANNUAIRE_CLE" ]; then
        ANNUAIRE_CLE=$(openssl rand -base64 32 | tr -d '\n')
    fi
    if [ -x /usr/bin/soffice ]; then
        LIBREOFFICE_BIN=/usr/bin/soffice
    else
        LIBREOFFICE_BIN=$(command -v soffice 2>/dev/null || true)
    fi
}

ecrire_env() {
    local tmp
    tmp=$(mktemp "$ETC/.instance.env.XXXXXX")
    chmod 600 "$tmp"

    declare -A managed=()
    local ordre=()
    local paire cle valeur
    while IFS='|' read -r cle valeur; do
        managed["$cle"]="$valeur"
        ordre+=("$cle")
    done <<EOF
APP_ENV|prod
APP_URL|https://$DOMAINE
DB_HOST|127.0.0.1
DB_PORT|3306
DB_NAME|$BASE
DB_USER|kged
DB_PASS|$DB_PASS
DROITS_MOTEUR|rbac
RANGEMENT|sur_place
STORAGE_ROOT|$FONDS
DEPOT_SEPARE|$DATA/depot-separe
DEPOT_EXPORT|$DATA/export-depot-fileserver
SECOURS_ROOT|$DATA/secours
SECURITE_DOSSIER|$DATA/securite
SECURITE_FORCER_HTTPS|0
INSTANTANES_ROOT|$DATA/instantanes
INGESTION_TRAVAIL|$DATA/travail
GED_MAIL_DOSSIER|$DATA/mails
TWIG_CACHE|$DATA/cache/twig
SAUVEGARDE_DESTINATION|$SAUVEGARDES
SAUVEGARDE_TYPE|${SAUVEGARDE_TYPE:-dossier}
SAUVEGARDE_CLE|$SAUVEGARDE_CLE
SAUVEGARDE_HEURE|2
SAUVEGARDE_QUOTIDIENNES|7
SAUVEGARDE_HEBDOMADAIRES|4
SAUVEGARDE_MENSUELLES|12
SAUVEGARDE_DISQUE_MIN_POURCENT|20
EXIGER_VOLUME_SEPARE|0
CMD4_PYTHON|$VENV_PY
TESSERACT_BINAIRE|tesseract
TESSERACT_LANGUES|fra+deu
LIBREOFFICE_CHEMIN|$LIBREOFFICE_BIN
ANNUAIRE_CLE|$ANNUAIRE_CLE
INSTANCE_ID|$INSTANCE_ID
CATALOGUE_URL|$CATALOGUE_URL
MISE_A_JOUR_MODE|$MAJ_MODE
MISE_A_JOUR_DEBUT|$MAJ_DEBUT
MISE_A_JOUR_FIN|$MAJ_FIN
MAJ_DOSSIER|$MAJ_DOSSIER
MAJ_OPT|$OPT
MAJ_COURANT|$COURANT
EOF
    if [ "${SAUVEGARDE_TYPE:-dossier}" = "smb" ]; then
        managed[SAUVEGARDE_SMB_PARTAGE]="$SAUVEGARDE_SMB_PARTAGE"
        ordre+=(SAUVEGARDE_SMB_PARTAGE)
    fi
    if [ "${SAUVEGARDE_TYPE:-dossier}" = "sftp" ]; then
        managed[SAUVEGARDE_SFTP_HOTE]="$SAUVEGARDE_SFTP_HOTE"
        managed[SAUVEGARDE_SFTP_PORT]="$SAUVEGARDE_SFTP_PORT"
        managed[SAUVEGARDE_SFTP_UTILISATEUR]="$SAUVEGARDE_SFTP_UTILISATEUR"
        managed[SAUVEGARDE_SFTP_CHEMIN]="/${SAUVEGARDE_SFTP_CHEMIN#/}"
        managed[SAUVEGARDE_SFTP_CLE]="$SAUVEGARDE_SFTP_CLE"
        ordre+=(SAUVEGARDE_SFTP_HOTE SAUVEGARDE_SFTP_PORT SAUVEGARDE_SFTP_UTILISATEUR SAUVEGARDE_SFTP_CHEMIN SAUVEGARDE_SFTP_CLE)
    fi
    declare -A retirer=()
    if [ -z "$CERT" ]; then
        managed[MAJ_CA_TLS]="$TLS_DIR/autorite-locale.crt"
        ordre+=(MAJ_CA_TLS)
    else
        retirer[MAJ_CA_TLS]=1
    fi
    if [ -n "$SMB_PARTAGE" ]; then
        if [ "$SMB_RECEPTION" -eq 1 ]; then
            # Dossier de réception : la source est déclarée dans .ged/depot-sources.json
            # (reception=true) et aucun INGESTION_DOSSIER ne doit consommer/déplacer les originaux.
            retirer[INGESTION_DOSSIER]=1
        else
            managed[INGESTION_DOSSIER]="$SMB_POINT"
            ordre+=(INGESTION_DOSSIER)
        fi
    fi
    if [ -n "$IA_URL" ]; then
        managed[IA_URL]="$IA_URL"
        managed[IA_MODELE]="$IA_MODELE"
        ordre+=(IA_URL IA_MODELE)
        if [ "$IA_CLE_FOURNIE" -eq 1 ]; then
            managed[IA_CLE]="$IA_CLE"
            ordre+=(IA_CLE)
        fi
        managed[IA_DELAI]="${IA_DELAI:-180}"
        ordre+=(IA_DELAI)
        managed[IA_RAISONNEMENT]="${IA_RAISONNEMENT:-auto}"
        ordre+=(IA_RAISONNEMENT)
        managed[IA_MAX_TOKENS]="${IA_MAX_TOKENS:-3000}"
        ordre+=(IA_MAX_TOKENS)
    fi
    if [ -n "$OCR_VISION_URL" ]; then
        managed[OCR_VISION_URL]="$OCR_VISION_URL"
        managed[OCR_VISION_MODELE]="$OCR_VISION_MODELE"
        ordre+=(OCR_VISION_URL OCR_VISION_MODELE)
        if [ "$OCR_VISION_CLE_FOURNIE" -eq 1 ]; then
            managed[OCR_VISION_CLE]="$OCR_VISION_CLE"
            ordre+=(OCR_VISION_CLE)
        fi
        managed[OCR_VISION_DELAI_S]="${OCR_VISION_DELAI:-120}"
        ordre+=(OCR_VISION_DELAI_S)
        managed[OCR_VISION_RAISONNEMENT]="${OCR_VISION_RAISONNEMENT:-off}"
        ordre+=(OCR_VISION_RAISONNEMENT)
        managed[OCR_VISION_MAX_TOKENS]="${OCR_VISION_MAX_TOKENS:-2048}"
        ordre+=(OCR_VISION_MAX_TOKENS)
    fi

    declare -A vu=()
    local ligne
    if [ ! -f "$ENVFILE" ]; then
        printf '%s\n' "# K-GED — configuration de l'instance (gérée par l'installateur Ubuntu, 0600)" >> "$tmp"
    else
        while IFS= read -r ligne || [ -n "$ligne" ]; do
            if [[ "$ligne" =~ ^([A-Za-z_][A-Za-z0-9_]*)=(.*)$ ]]; then
                cle="${BASH_REMATCH[1]}"
                if [ -n "${retirer[$cle]+x}" ]; then
                    continue
                fi
                if [ -n "${managed[$cle]+x}" ]; then
                    if [ -z "${vu[$cle]+x}" ]; then
                        printf '%s=%s\n' "$cle" "${managed[$cle]}" >> "$tmp"
                        vu["$cle"]=1
                    fi
                    continue
                fi
            fi
            printf '%s\n' "$ligne" >> "$tmp"
        done < "$ENVFILE"
    fi
    for cle in "${ordre[@]}"; do
        if [ -z "${vu[$cle]+x}" ]; then
            printf '%s=%s\n' "$cle" "${managed[$cle]}" >> "$tmp"
        fi
    done
    chown "$WSUSER:$WSGROUP" "$tmp"
    chmod 600 "$tmp"
    if [ -f "$ENVFILE" ] && cmp -s "$tmp" "$ENVFILE"; then
        rm -f "$tmp"
    else
        mv -f "$tmp" "$ENVFILE"
    fi
    chown "$WSUSER:$WSGROUP" "$ENVFILE"
    chmod 600 "$ENVFILE"
    journal "Configuration d'instance écrite : $ENVFILE (0600, hors dossier public)."
}

# ------------------------------------------------------------------ 6. base MariaDB
creer_base() {
    demarrer_mariadb
    local pass_sql
    pass_sql=$(sql_echapper "$DB_PASS")
    if ! mariadb --protocol=socket -uroot <<SQL
CREATE DATABASE IF NOT EXISTS \`$BASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'kged'@'127.0.0.1' IDENTIFIED BY '$pass_sql';
ALTER USER 'kged'@'127.0.0.1' IDENTIFIED BY '$pass_sql';
CREATE USER IF NOT EXISTS 'kged'@'localhost' IDENTIFIED BY '$pass_sql';
ALTER USER 'kged'@'localhost' IDENTIFIED BY '$pass_sql';
GRANT ALL PRIVILEGES ON \`$BASE\`.* TO 'kged'@'127.0.0.1';
GRANT ALL PRIVILEGES ON \`$BASE\`.* TO 'kged'@'localhost';
FLUSH PRIVILEGES;
SQL
    then
        echec "création de la base $BASE ou de l'utilisateur MariaDB impossible"
    fi
    local tmpmot
    tmpmot=$(mktemp)
    chmod 600 "$tmpmot"
    {
        printf '[client]\nhost=127.0.0.1\nport=3306\nuser=kged\n'
        printf 'password="%s"\n' "$(printf '%s' "$DB_PASS" | sed -e 's/\\/\\\\/g' -e 's/"/\\\\"/g')"
    } > "$tmpmot"
    if ! mariadb --defaults-extra-file="$tmpmot" -N -B -e 'SELECT 1' "$BASE" >/dev/null 2>&1; then
        rm -f "$tmpmot"
        echec "connexion applicative à la base $BASE impossible avec l'utilisateur kged"
    fi
    rm -f "$tmpmot"
    journal "Base MariaDB « $BASE » et utilisateur kged prêts (mot de passe aléatoire non journalisé)."
}

# ------------------------------------------------------------------ 7. certificats TLS
preparer_certificats() {
    mkdir -p "$TLS_DIR"
    chmod 0755 "$TLS_DIR"
    local srv_cert="$TLS_DIR/serveur.crt" srv_key="$TLS_DIR/serveur.key"

    if [ -n "$CERT" ]; then
        local key_source="$CLE"
        local tmpkey=""
        if [ -z "$key_source" ]; then
            if grep -q 'PRIVATE KEY' "$CERT"; then
                tmpkey=$(mktemp)
                awk '/-----BEGIN .*PRIVATE KEY-----/{p=1} p{print}' "$CERT" > "$tmpkey"
                key_source="$tmpkey"
            else
                echec "certificat fourni sans clé privée : ajoutez --cle=<fichier.key>"
            fi
        fi
        if ! openssl x509 -in "$CERT" -noout >/dev/null 2>&1; then
            [ -n "$tmpkey" ] && rm -f "$tmpkey"
            echec "certificat TLS illisible : $CERT"
        fi
        if ! openssl pkey -in "$key_source" -noout >/dev/null 2>&1; then
            [ -n "$tmpkey" ] && rm -f "$tmpkey"
            echec "clé privée TLS illisible : ${CLE:-$CERT}"
        fi
        local pub_cert pub_cle
        pub_cert=$(openssl x509 -in "$CERT" -noout -pubkey 2>/dev/null || true)
        pub_cle=$(openssl pkey -in "$key_source" -pubout 2>/dev/null || true)
        if [ -z "$pub_cert" ] || [ "$pub_cert" != "$pub_cle" ]; then
            [ -n "$tmpkey" ] && rm -f "$tmpkey"
            echec "le certificat fourni et la clé privée ne correspondent pas"
        fi
        if [ "$CERT" != "$srv_cert" ]; then
            install -m 0644 "$CERT" "$srv_cert"
        fi
        if [ "$key_source" != "$srv_key" ]; then
            install -m 0600 "$key_source" "$srv_key"
        fi
        [ -n "$tmpkey" ] && rm -f "$tmpkey"
        chown root:root "$srv_cert" "$srv_key"
        TLS_CA=""
        journal "Certificat TLS fourni installé sous $TLS_DIR."
        return 0
    fi

    local ca_cert="$TLS_DIR/autorite-locale.crt" ca_key="$TLS_DIR/autorite-locale.key"
    if [ ! -s "$ca_key" ] || [ ! -s "$ca_cert" ] || ! openssl x509 -in "$ca_cert" -noout >/dev/null 2>&1; then
        openssl req -x509 -newkey rsa:2048 -sha256 -nodes -days 3650 \
            -keyout "$ca_key" -out "$ca_cert" \
            -subj "/CN=K-GED Autorité locale ($DOMAINE)" \
            -addext "basicConstraints=critical,CA:TRUE" \
            -addext "keyUsage=critical,keyCertSign,cRLSign" >/dev/null 2>&1 \
            || echec "génération de l'autorité locale TLS impossible"
        chmod 0600 "$ca_key"
        chmod 0644 "$ca_cert"
        journal "Autorité locale TLS générée : $ca_cert"
    else
        journal "Autorité locale TLS existante conservée : $ca_cert"
    fi

    local domaine_echappe="${DOMAINE//./\\.}"
    local a_regenere=0
    if [ ! -s "$srv_cert" ] || [ ! -s "$srv_key" ] \
        || ! openssl x509 -in "$srv_cert" -noout -checkend 86400 >/dev/null 2>&1 \
        || ! openssl x509 -in "$srv_cert" -noout -ext subjectAltName 2>/dev/null | grep -Eq "DNS:${domaine_echappe}([,[:space:]]|$)" \
        || [ "$(openssl x509 -in "$srv_cert" -noout -pubkey 2>/dev/null || true)" != "$(openssl pkey -in "$srv_key" -pubout 2>/dev/null || true)" ]; then
        local csr ext
        csr=$(mktemp)
        ext=$(mktemp)
        openssl req -newkey rsa:2048 -sha256 -nodes -keyout "$srv_key.tmp" -out "$csr" \
            -subj "/CN=$DOMAINE" >/dev/null 2>&1 || echec "génération de la clé serveur TLS impossible"
        cat > "$ext" <<EOF
subjectAltName=DNS:$DOMAINE,DNS:localhost,IP:127.0.0.1,IP:::1
basicConstraints=CA:FALSE
keyUsage=digitalSignature,keyEncipherment
extendedKeyUsage=serverAuth
EOF
        openssl x509 -req -in "$csr" -CA "$ca_cert" -CAkey "$ca_key" -CAcreateserial \
            -out "$srv_cert.tmp" -days 825 -sha256 -extfile "$ext" >/dev/null 2>&1 \
            || { rm -f "$csr" "$ext" "$srv_key.tmp" "$srv_cert.tmp"; echec "signature du certificat serveur par l'autorité locale impossible"; }
        mv -f "$srv_key.tmp" "$srv_key"
        mv -f "$srv_cert.tmp" "$srv_cert"
        chmod 0600 "$srv_key"
        chmod 0644 "$srv_cert"
        rm -f "$csr" "$ext"
        a_regenere=1
    fi
    TLS_CA="$ca_cert"
    if [ "$a_regenere" -eq 1 ]; then
        journal "Certificat serveur TLS généré pour $DOMAINE (autorité locale)."
    else
        journal "Certificat serveur TLS existant conservé pour $DOMAINE."
    fi
}

# ------------------------------------------------------------------ 8. code déployé
deployer_version() {
    VERSION_DIR="$OPT/$VERSION"
    mkdir -p "$OPT"
    chmod 0755 "$OPT"
    if [ ! -d "$VERSION_DIR" ]; then
        journal "Déploiement du code $VERSION dans $VERSION_DIR…"
        mkdir -p "$VERSION_DIR"
        local element
        for element in src public templates migrations tools agent distribution composer.json composer.lock produit.json; do
            [ -e "$SOURCE/$element" ] || echec "élément de code absent de la source : $element"
            cp -a "$SOURCE/$element" "$VERSION_DIR/"
        done
        mkdir -p "$VERSION_DIR/var"
        chown -R root:root "$VERSION_DIR"
        chown "$WSUSER:$WSGROUP" "$VERSION_DIR/var"
        chmod 0755 "$VERSION_DIR" "$VERSION_DIR/var"
        # Le code déployé ne contient jamais de .env de secrets : lien vers la configuration d'instance.
        ln -sfn "$ENVFILE" "$VERSION_DIR/.env"
        journal "Code copié dans $VERSION_DIR (sans vendor, var, .git ni données)."
    else
        journal "Code $VERSION déjà présent dans $VERSION_DIR : copie ignorée (idempotence)."
        mkdir -p "$VERSION_DIR/var"
        chown "$WSUSER:$WSGROUP" "$VERSION_DIR/var"
        ln -sfn "$ENVFILE" "$VERSION_DIR/.env"
    fi

    if [ ! -f "$VERSION_DIR/vendor/autoload.php" ]; then
        journal "Installation des dépendances PHP (composer install --no-dev)…"
        local sortie code=0
        sortie=$(mktemp)
        if (cd "$VERSION_DIR" && COMPOSER_ALLOW_SUPERUSER=1 "$PHP" "$COMPOSER" install --no-dev --no-interaction --prefer-dist --no-progress --optimize-autoloader) >"$sortie" 2>&1; then
            code=0
        else
            code=$?
        fi
        journaliser_fichier "$sortie"
        rm -f "$sortie"
        if [ "$code" -ne 0 ]; then
            echec "composer install a échoué dans $VERSION_DIR (code $code)"
        fi
        chmod -R a+rX "$VERSION_DIR/vendor"
        journal "Dépendances PHP installées dans $VERSION_DIR/vendor."
    else
        journal "Dépendances PHP déjà présentes dans $VERSION_DIR/vendor."
    fi
    for requis in vendor/autoload.php public/index.php agent/editer_pdf.py tools/tache.php tools/sauvegarde.php tools/mise-a-jour.php distribution/karbonic/cle-publique.pub distribution/karbonic/index.php distribution/karbonic/admin.php tools/installer/controler.php tools/installer/configurer-ad.php tools/installer/creer-admin.php; do
        [ -e "$VERSION_DIR/$requis" ] || echec "déploiement incomplet : $VERSION_DIR/$requis est absent"
    done
    ln -sfn "$ENVFILE" "$VERSION_DIR/.env"
    chown "$WSUSER:$WSGROUP" "$VERSION_DIR/var"
}

# ------------------------------------------------------------------ 9. PHP-FPM et Apache
configurer_php_fpm() {
    mkdir -p /etc/php/8.4/fpm/pool.d /run/php
    installer_fichier "$POOL_FPM" 0644 root:root <<EOF
; K-GED — pool PHP-FPM de production, généré par tools/installer/installer-ubuntu.sh
[kged]
user = $WSUSER
group = $WSGROUP
listen = /run/php/php8.4-fpm-kged.sock
listen.owner = $WSUSER
listen.group = $WSGROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 3
env[GED_ENV] = $ENVFILE
php_admin_value[memory_limit] = 256M
php_admin_value[upload_max_filesize] = 64M
php_admin_value[post_max_size] = 64M
EOF
    journal "Pool PHP-FPM posé : $POOL_FPM."
}

# Détecte le domaine Kerberos : krb5.conf existant, base DN de l'AD, smb.conf, ou domaine fourni.
detecter_realm_ad() {
    local realm=""
    if [ "$AD" -eq 1 ] && [ -n "$AD_BASE_DN" ]; then
        realm=$(printf '%s' "$AD_BASE_DN" | tr ',' '\n' \
            | sed -n 's/^[[:space:]]*[Dd][Cc][[:space:]]*=[[:space:]]*//p' \
            | paste -sd. - | tr '[:lower:]' '[:upper:]')
    fi
    if [ -z "$realm" ] && [ -f /etc/krb5.conf ]; then
        realm=$(sed -n 's/^[[:space:]]*default_realm[[:space:]]*=[[:space:]]*//Ip' /etc/krb5.conf | head -n 1 | tr -d '[:space:]' | tr '[:lower:]' '[:upper:]')
    fi
    if [ -z "$realm" ] && [ -f /etc/samba/smb.conf ]; then
        realm=$(sed -n 's/^[[:space:]]*realm[[:space:]]*=[[:space:]]*//Ip' /etc/samba/smb.conf | head -n 1 | tr -d '[:space:]' | tr '[:lower:]' '[:upper:]')
    fi
    # Le domaine fourni (`--ad-domaine=waeltisa.lan`) suffit à nommer le realm Kerberos ; la
    # détection DNS SRV / rootDSE du contrôleur reste faite plus loin par configurer-ad.php.
    if [ -z "$realm" ] && [ "$AD" -eq 1 ] && [ -n "$AD_DOMAINE" ]; then
        realm=$(printf '%s' "$AD_DOMAINE" | tr '[:lower:]' '[:upper:]')
    fi
    printf '%s' "$realm"
}

# Prépare le SSO Kerberos/SPNEGO : krb5.conf détecté depuis le domaine, keytab 0600, commandes AD.
preparer_sso() {
    local realm kdc domaine_bas compte_court domaine_court
    realm=$(detecter_realm_ad)
    if [ "$AD" -eq 1 ] && [ -z "$realm" ]; then
        echec "SSO : impossible de détecter le domaine Kerberos (renseignez --ad-base-dn=DC=…)"
    fi
    kdc=""
    if [ -n "$AD_SERVEUR" ]; then
        kdc=$(printf '%s' "$AD_SERVEUR" | sed -E 's#^ldaps?://##; s#/.*$##; s#:[0-9]+$##')
    fi
    if [ -n "$realm" ]; then
        domaine_bas=$(printf '%s' "$realm" | tr '[:upper:]' '[:lower:]')
        if [ -f /etc/krb5.conf ] && grep -qE '^[[:space:]]*default_realm[[:space:]]*=' /etc/krb5.conf; then
            journal "SSO : /etc/krb5.conf existant conservé (realm $(sed -n 's/^[[:space:]]*default_realm[[:space:]]*=[[:space:]]*//Ip' /etc/krb5.conf | head -n 1))."
        elif [ -n "$kdc" ]; then
            installer_fichier /etc/krb5.conf 0644 root:root <<EOF
# K-GED — configuration Kerberos générée depuis le domaine $realm (tools/installer/installer-ubuntu.sh)
[libdefaults]
    default_realm = $realm
    dns_lookup_kdc = true
    dns_lookup_realm = false
    rdns = false
    ticket_lifetime = 24h
    forwardable = true

[realms]
    $realm = {
        kdc = $kdc
        admin_server = $kdc
    }

[domain_realm]
    .$domaine_bas = $realm
    $domaine_bas = $realm
EOF
            journal "SSO : /etc/krb5.conf généré pour le domaine $realm (KDC $kdc)."
        else
            installer_fichier /etc/krb5.conf 0644 root:root <<EOF
# K-GED — configuration Kerberos générée depuis le domaine $realm (tools/installer/installer-ubuntu.sh)
[libdefaults]
    default_realm = $realm
    dns_lookup_kdc = true
    dns_lookup_realm = false
    rdns = false
    ticket_lifetime = 24h
    forwardable = true

[domain_realm]
    .$domaine_bas = $realm
    $domaine_bas = $realm
EOF
            journal "SSO : /etc/krb5.conf généré pour le domaine $realm (KDC découverts par DNS)."
        fi
    else
        journal "SSO : aucun domaine Kerberos détecté (annuaire non activé)."
    fi

    if [ -f "$SSO_KEYTAB" ]; then
        chown "$WSUSER:$WSGROUP" "$SSO_KEYTAB"
        chmod 0600 "$SSO_KEYTAB"
        journal "SSO : keytab présent dans $SSO_KEYTAB (mode 0600, $WSUSER:$WSGROUP)."
    else
        journal "SSO : keytab attendu dans $SSO_KEYTAB (mode 0600, $WSUSER:$WSGROUP) — à déposer après ktpass."
    fi
    if [ "$AD" -eq 1 ]; then
        compte_court="${AD_COMPTE%%@*}"
        [ -n "$compte_court" ] || compte_court="svc-ged"
        domaine_court="${realm%%.*}"
        journal "SSO : deux commandes à passer côté AD (Windows), une seule fois :"
        journal "  setspn -A HTTP/$DOMAINE $compte_court"
        journal "  ktpass -princ HTTP/$DOMAINE@$realm -mapuser $domaine_court\\$compte_court -crypto AES256-SHA1 -ptype KRB5_NT_PRINCIPAL -pass * -out kged.keytab"
        journal "  puis copier kged.keytab dans $SSO_KEYTAB (chmod 600, chown $WSUSER:$WSGROUP)."
    fi
}

configurer_apache() {
    mkdir -p /etc/apache2/sites-available /etc/apache2/sites-enabled
    local modules=(ssl rewrite headers proxy_fcgi setenvif env)
    if [ "$AD" -eq 1 ]; then
        modules+=(auth_gssapi)
    fi
    a2enmod -q "${modules[@]}" >/dev/null 2>&1 \
        || echec "activation des modules Apache requis (${modules[*]}) impossible"
    local sso_bloc=""
    if [ "$AD" -eq 1 ]; then
        sso_bloc=$(cat <<SSO
    # SSO Windows : Kerberos/SPNEGO via mod_auth_gssapi. Seule cette Location protégée peut poser
    # REMOTE_USER ; la GED exige en plus le marqueur GED_SSO_MODULE écrit ici par Apache.
    <Location "/connexion/sso">
        AuthType GSSAPI
        AuthName "K-GED"
        GssapiCredStore keytab:$SSO_KEYTAB
        GssapiBasicAuth Off
        GssapiNegotiateOnce On
        GssapiLocalName On
        Require valid-user
        SetEnv GED_SSO_MODULE auth_gssapi
        RequestHeader unset REMOTE_USER
        RequestHeader unset X-Remote-User
    </Location>
SSO
)
    fi
    local hote_http
    if [ "$HTTP_CLAIR" -eq 1 ]; then
        hote_http=$(cat <<HTTP80
<VirtualHost *:80>
    ServerName $DOMAINE
    DocumentRoot $COURANT/public
    DirectoryIndex index.php
    # HTTP clair demandé par --http-clair : service direct, sans redirection vers HTTPS.
    RequestHeader unset REMOTE_USER
    RequestHeader unset X-Remote-User
    RequestHeader unset GED-SSO-MODULE
$sso_bloc
    <Directory $COURANT/public>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
        FallbackResource /index.php
        # API REST : le jeton Bearer arrive par l'en-tête Authorization, que CGI/FPM masque sinon.
        CGIPassAuth On
    </Directory>
    <FilesMatch "\\.php$">
        SetHandler "proxy:unix:/run/php/php8.4-fpm-kged.sock|fcgi://localhost"
    </FilesMatch>
    ErrorLog \${APACHE_LOG_DIR}/kged-error.log
    CustomLog \${APACHE_LOG_DIR}/kged-access.log combined
</VirtualHost>
HTTP80
)
    else
        hote_http=$(cat <<HTTP80
<VirtualHost *:80>
    ServerName $DOMAINE
    RewriteEngine On
    RewriteRule ^ https://$DOMAINE%{REQUEST_URI} [R=301,L,QSA]
</VirtualHost>
HTTP80
)
    fi
    installer_fichier "$APACHE_CONF" 0644 root:root <<EOF
# K-GED — vhost de production, généré par tools/installer/installer-ubuntu.sh
$hote_http

<VirtualHost *:443>
    ServerName $DOMAINE
    DocumentRoot $COURANT/public
    DirectoryIndex index.php
    SSLEngine on
    SSLCertificateFile $TLS_DIR/serveur.crt
    SSLCertificateKeyFile $TLS_DIR/serveur.key
    # Jamais d'identité SSO venue d'un en-tête HTTP : seul mod_auth_gssapi pose REMOTE_USER.
    RequestHeader unset REMOTE_USER
    RequestHeader unset X-Remote-User
    RequestHeader unset GED-SSO-MODULE
$sso_bloc
    <Directory $COURANT/public>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
        FallbackResource /index.php
        # API REST : le jeton Bearer arrive par l'en-tête Authorization, que CGI/FPM masque sinon.
        CGIPassAuth On
    </Directory>
    <FilesMatch "\.php$">
        SetHandler "proxy:unix:/run/php/php8.4-fpm-kged.sock|fcgi://localhost"
    </FilesMatch>
    ErrorLog \${APACHE_LOG_DIR}/kged-error.log
    CustomLog \${APACHE_LOG_DIR}/kged-access.log combined
</VirtualHost>
EOF
    a2ensite -q kged >/dev/null 2>&1 || echec "activation du site Apache kged impossible"
    if [ -L /etc/apache2/sites-enabled/000-default.conf ]; then
        a2dissite -q 000-default >/dev/null 2>&1 || true
    fi
    if [ "$HTTP_CLAIR" -eq 1 ]; then
        journal "Vhost HTTPS posé : $APACHE_CONF (HTTP clair sur le port 80, sans redirection)."
    else
        journal "Vhost HTTPS posé : $APACHE_CONF (redirection http → https)."
    fi
}

# ------------------------------------------------------------------ 10. partages SMB et dossiers sources
# Écrit (ou conserve à l'identique) le fichier d'identifiants du compte de service SMB en 0600.
# Utilisé par le partage d'ingestion ET par chaque dossier source CIFS.
ecrire_identifiants_smb() {
    local creds="$ETC/smb-credentials"
    local tmp
    tmp=$(mktemp "$ETC/.smb-credentials.XXXXXX")
    chmod 600 "$tmp"
    printf 'username=%s\npassword=%s\n' "$SMB_COMPTE" "$SMB_SECRET" > "$tmp"
    chown root:root "$tmp"
    if [ -f "$creds" ] && cmp -s "$tmp" "$creds"; then
        rm -f "$tmp"
    else
        mv -f "$tmp" "$creds"
    fi
    chown root:root "$creds"
    chmod 600 "$creds"
    journal "Identifiants SMB écrits dans $creds (0600)."
    SMB_CREDS="$creds"
}

configurer_smb() {
    ecrire_identifiants_smb
    local creds="$SMB_CREDS"
    local tmpfstab options mode_attendu mode_reel
    # La réception (scans) est montée en lecture seule PAR DÉFAUT : le noyau refuse alors toute
    # écriture, même quand le compte de service a les droits côté serveur. Seule l'option explicite
    # --reception-ecriture demande rw. Le dossier surveillé d'ingestion garde rw (il déplace).
    mode_attendu="rw"
    if [ "$SMB_RECEPTION" -eq 1 ] && [ "$RECEPTION_ECRITURE" -eq 0 ]; then
        mode_attendu="ro"
    fi
    options="credentials=$creds,uid=$WSUSER,gid=$WSGROUP,file_mode=0640,dir_mode=0750,iocharset=utf8,nofail,_netdev"
    if [ "$mode_attendu" = "ro" ]; then
        options="ro,$options"
    else
        options="rw,$options"
    fi

    mkdir -p "$SMB_POINT"
    chown "$WSUSER:$WSGROUP" "$SMB_POINT"
    chmod 0750 "$SMB_POINT"
    if [ ! -f /etc/fstab.kged-avant ]; then
        cp -a /etc/fstab /etc/fstab.kged-avant
    fi
    tmpfstab=$(mktemp /etc/.fstab.kged.XXXXXX)
    awk -v point="$SMB_POINT" -v marque="# kged-depot-smb" '$0 != marque && $2 != point { print }' /etc/fstab > "$tmpfstab"
    printf '%s\n' "# kged-depot-smb" >> "$tmpfstab"
    printf '%s %s cifs %s 0 0\n' "$SMB_PARTAGE" "$SMB_POINT" "$options" >> "$tmpfstab"
    chmod 0644 "$tmpfstab"
    chown root:root "$tmpfstab"
    if cmp -s "$tmpfstab" /etc/fstab; then
        rm -f "$tmpfstab"
    else
        mv -f "$tmpfstab" /etc/fstab
    fi
    if [ "$SMB_RECEPTION" -eq 1 ]; then
        journal "Entrée /etc/fstab posée pour $SMB_PARTAGE → $SMB_POINT (dossier de réception SMB, mode demandé : $mode_attendu)."
    else
        journal "Entrée /etc/fstab posée pour $SMB_PARTAGE → $SMB_POINT (dossier surveillé INGESTION_DOSSIER, mode demandé : $mode_attendu)."
    fi
    if mountpoint -q "$SMB_POINT"; then
        journal "Partage SMB déjà monté sur $SMB_POINT."
    else
        if ! mount "$SMB_POINT" >/dev/null 2>&1; then
            echec "montage du partage SMB $SMB_PARTAGE sur $SMB_POINT impossible (vérifiez partage, compte et réseau)"
        fi
        journal "Partage SMB monté sur $SMB_POINT."
    fi
    mode_reel=$(mode_montage_reel "$SMB_POINT")
    journal "Partage SMB $SMB_POINT : mode de montage réel lu dans /proc/mounts = $mode_reel (demandé : $mode_attendu)."
    exiger_mode_montage "$SMB_POINT" "$mode_attendu" "partage SMB $SMB_PARTAGE"
    if [ "$SMB_RECEPTION" -eq 1 ]; then
        if [ "$RECEPTION_ECRITURE" -eq 1 ]; then
            journal "CHOIX EXPLICITE : --reception-ecriture — le partage de réception $SMB_POINT est monté en écriture (rw) et déclaré lecture/écriture."
        fi
        local -a args_reception=("$VERSION_DIR/tools/installer/controler.php" reception "$SMB_POINT" "Partage SMB (réception)")
        if [ "$RECEPTION_ECRITURE" -eq 0 ]; then
            args_reception+=(--lecture-seule)
        else
            args_reception+=(--ecriture)
        fi
        if ! executer_www "déclaration du partage SMB $SMB_PARTAGE comme dossier de réception (originaux conservés)" \
            "${args_reception[@]}"; then
            echec "déclaration du dossier de réception SMB $SMB_POINT en échec"
        fi
    fi
}

# Dossiers sources documentaires (`--source "nom=//serveur/partage"`, répétable) : chaque partage est
# monté sous /srv/kged/sources/<nom> avec le compte de service et le même fichier credentials 0600.
# Les points de montage sont ensuite déclarés dans Application › Stockage › Dossiers sources.
configurer_sources_cifs() {
    [ "${#SOURCES_CIFS[@]}" -gt 0 ] || return 0
    ecrire_identifiants_smb
    local creds="$SMB_CREDS"
    local mode_attendu="ro" options mode_reel
    if [ "$SOURCE_ECRITURE" -eq 1 ]; then
        mode_attendu="rw"
        journal "CHOIX EXPLICITE : --source-ecriture — les dossiers sources seront montés en écriture (rw) au lieu de la lecture seule ro par défaut."
    fi
    options="credentials=$creds,uid=$WSUSER,gid=$WSGROUP,file_mode=0640,dir_mode=0750,iocharset=utf8,nofail,_netdev"
    if [ "$mode_attendu" = "ro" ]; then
        options="ro,$options"
    else
        options="rw,$options"
    fi
    mkdir -p "$DATA/sources"
    chown "$WSUSER:$WSGROUP" "$DATA/sources"
    chmod 0750 "$DATA/sources"
    if [ ! -f /etc/fstab.kged-avant ]; then
        cp -a /etc/fstab /etc/fstab.kged-avant
    fi

    local tmpfstab exclusions entree nom partage slug point
    tmpfstab=$(mktemp /etc/.fstab.kged.XXXXXX)
    exclusions=$(mktemp)
    for entree in "${SOURCES_CIFS[@]}"; do
        nom="${entree%%=*}"
        slug=$(printf '%s' "$nom" | tr '[:upper:]_' '[:lower:]-')
        point="$DATA/sources/$slug"
        printf '%s\n%s\n' "# kged-source-$slug" "$point" >> "$exclusions"
    done
    grep -v -F -f "$exclusions" /etc/fstab > "$tmpfstab" || true
    rm -f "$exclusions"

    for entree in "${SOURCES_CIFS[@]}"; do
        nom="${entree%%=*}"
        partage="${entree#*=}"
        slug=$(printf '%s' "$nom" | tr '[:upper:]_' '[:lower:]-')
        point="$DATA/sources/$slug"
        mkdir -p "$point"
        chown "$WSUSER:$WSGROUP" "$point"
        chmod 0750 "$point"
        printf '%s\n' "# kged-source-$slug" >> "$tmpfstab"
        printf '%s %s cifs %s 0 0\n' "$partage" "$point" "$options" >> "$tmpfstab"
        journal "Dossier source CIFS déclaré : $nom → $partage sur $point (credentials $creds, 0600, mode demandé : $mode_attendu)."
    done

    chmod 0644 "$tmpfstab"
    chown root:root "$tmpfstab"
    if cmp -s "$tmpfstab" /etc/fstab; then
        rm -f "$tmpfstab"
    else
        mv -f "$tmpfstab" /etc/fstab
    fi

    for entree in "${SOURCES_CIFS[@]}"; do
        nom="${entree%%=*}"
        partage="${entree#*=}"
        slug=$(printf '%s' "$nom" | tr '[:upper:]_' '[:lower:]-')
        point="$DATA/sources/$slug"
        if mountpoint -q "$point"; then
            journal "Dossier source CIFS déjà monté sur $point."
        else
            if ! mount "$point" >/dev/null 2>&1; then
                echec "montage du dossier source CIFS $partage sur $point impossible (vérifiez partage, compte et réseau)"
            fi
            journal "Dossier source CIFS $partage monté sur $point."
        fi
        mode_reel=$(mode_montage_reel "$point")
        journal "Dossier source CIFS $nom ($point) : mode de montage réel lu dans /proc/mounts = $mode_reel (demandé : $mode_attendu)."
        exiger_mode_montage "$point" "$mode_attendu" "dossier source CIFS $nom"
    done
}

# ------------------------------------------------------------------ 10bis. destination de sauvegarde distante
# Monte un partage SMB/NAS de sauvegarde ou installe la clé SFTP en 0600. Le dossier de transit
# SFTP reste local ; l'archive vérifiée y est fabriquée puis envoyée par sftp (voir Destination).
configurer_sauvegarde_distante() {
    if [ "${SAUVEGARDE_TYPE:-dossier}" = "smb" ]; then
        ecrire_identifiants_smb
        local creds="$SMB_CREDS"
        mkdir -p "$SAUVEGARDE_SMB_POINT"
        chown "$WSUSER:$WSGROUP" "$SAUVEGARDE_SMB_POINT"
        chmod 0750 "$SAUVEGARDE_SMB_POINT"
        if [ ! -f /etc/fstab.kged-avant ]; then
            cp -a /etc/fstab /etc/fstab.kged-avant
        fi
        local tmpfstab
        tmpfstab=$(mktemp /etc/.fstab.kged.XXXXXX)
        awk -v point="$SAUVEGARDE_SMB_POINT" -v marque="# kged-sauvegarde-smb" '$0 != marque && $2 != point { print }' /etc/fstab > "$tmpfstab"
        printf '%s\n' "# kged-sauvegarde-smb" >> "$tmpfstab"
        printf '%s %s cifs credentials=%s,uid=%s,gid=%s,file_mode=0640,dir_mode=0750,iocharset=utf8,nofail,_netdev 0 0\n' \
            "$SAUVEGARDE_SMB_PARTAGE" "$SAUVEGARDE_SMB_POINT" "$creds" "$WSUSER" "$WSGROUP" >> "$tmpfstab"
        chmod 0644 "$tmpfstab"
        chown root:root "$tmpfstab"
        if cmp -s "$tmpfstab" /etc/fstab; then rm -f "$tmpfstab"; else mv -f "$tmpfstab" /etc/fstab; fi
        if mountpoint -q "$SAUVEGARDE_SMB_POINT"; then
            journal "Sauvegarde SMB déjà montée sur $SAUVEGARDE_SMB_POINT."
        else
            mount "$SAUVEGARDE_SMB_POINT" >/dev/null 2>&1 \
                || echec "montage du partage de sauvegarde SMB $SAUVEGARDE_SMB_PARTAGE sur $SAUVEGARDE_SMB_POINT impossible"
            journal "Sauvegarde SMB montée sur $SAUVEGARDE_SMB_POINT ($SAUVEGARDE_SMB_PARTAGE)."
        fi
        SAUVEGARDES="$SAUVEGARDE_SMB_POINT"
    fi
    if [ "${SAUVEGARDE_TYPE:-dossier}" = "sftp" ]; then
        local cle="$SAUVEGARDE_SFTP_CLE"
        if [ -n "$SAUVEGARDE_SFTP_CLE_FICHIER" ]; then
            cle="$ETC/sauvegarde-sftp.key"
            local tmpcle
            tmpcle=$(mktemp "$ETC/.sauvegarde-sftp.XXXXXX")
            cat "$SAUVEGARDE_SFTP_CLE_FICHIER" > "$tmpcle"
            chown "$WSUSER:$WSGROUP" "$tmpcle"
            chmod 600 "$tmpcle"
            mv -f "$tmpcle" "$cle"
        fi
        [ -r "$cle" ] || echec "clé privée SFTP illisible : $cle"
        SAUVEGARDE_SFTP_CLE="$cle"
        SAUVEGARDE_SFTP_CHEMIN="/${SAUVEGARDE_SFTP_CHEMIN#/}"
        journal "Destination SFTP configurée : ${SAUVEGARDE_SFTP_UTILISATEUR}@${SAUVEGARDE_SFTP_HOTE}:${SAUVEGARDE_SFTP_PORT}${SAUVEGARDE_SFTP_CHEMIN} (clé $cle, 0600)."
    fi
}

# Clé d'accès au catalogue karbonic.net : copiée en 0600 (lisible du seul compte web), jamais journalisée.
installer_cle_catalogue() {
    [ -n "$CATALOGUE_CLE_FICHIER" ] || return 0
    local tmp
    tmp=$(mktemp "$ETC/.catalogue.XXXXXX")
    tr -d '[:space:]' < "$CATALOGUE_CLE_FICHIER" > "$tmp"
    [ -s "$tmp" ] || { rm -f "$tmp"; echec "clé d'accès au catalogue vide : $CATALOGUE_CLE_FICHIER"; }
    chown "$WSUSER:$WSGROUP" "$tmp"
    chmod 600 "$tmp"
    mv -f "$tmp" "$ETC/catalogue.cle"
    journal "Clé d'accès au catalogue installée : $ETC/catalogue.cle (0600)."
}

# ------------------------------------------------------------------ 11. AD
configurer_ad() {
    local args=(
        "--ad-compte=$AD_COMPTE"
        "--ad-certificat=$AD_CERTIFICAT"
        "--ad-droits-max=$AD_DROITS_MAX"
    )
    [ -n "$AD_DOMAINE" ] && args+=("--ad-domaine=$AD_DOMAINE")
    [ -n "$AD_SERVEUR" ] && args+=("--ad-serveur=$AD_SERVEUR")
    [ -n "$AD_BASE_DN" ] && args+=("--ad-base-dn=$AD_BASE_DN")
    if [ "$AD_TLS_EXPLICITE" -eq 1 ]; then
        args+=("--ad-tls=$AD_TLS")
    fi
    local paire
    for paire in "${AD_CORRESPONDANCES[@]}"; do
        args+=("--ad-correspondance=$paire")
    done
    journal "→ Configuration de l'annuaire Active Directory / LDAP (connecteur src/Annuaire)…"
    local sortie code=0
    sortie=$(mktemp)
    # Le secret passe par l'ENTRÉE STANDARD du script PHP, jamais par argv ni par l'environnement.
    if printf '%s\n' "$AD_SECRET" | runuser -u "$WSUSER" -- env GED_ENV="$ENVFILE" \
        "$PHP" "$COURANT/tools/installer/configurer-ad.php" "${args[@]}" >"$sortie" 2>&1; then
        code=0
    else
        code=$?
    fi
    unset AD_SECRET
    journaliser_fichier "$sortie"
    rm -f "$sortie"
    if [ "$code" -ne 0 ]; then
        echec "configuration de l'annuaire Active Directory impossible (code $code)"
    fi
    local cible="${AD_SERVEUR:-${AD_DOMAINE:-détecté}}"
    journal "Annuaire Active Directory activé sur $cible ($AD_TLS)."
}

# ------------------------------------------------------------------ 12. cron ingestion et sauvegarde
poser_cron_ingestion() {
    local tmp tmp2
    tmp=$(mktemp)
    tmp2=$(mktemp)
    runuser -u "$WSUSER" -- crontab -l >"$tmp" 2>/dev/null || true
    grep -v '# K-GED ingestion' "$tmp" > "$tmp2" || true
    # Lot copieur : le budget d'un tour (900 s) et le nombre de tours (35) laissent traiter un lot
    # entier de plusieurs dizaines de pièces avec un modèle local raisonneur (~42 s/pièce), le verrou
    # d'ingestion empêchant deux passages de se chevaucher.
    printf '*/2 * * * * GED_ENV=%s %s %s/tools/tache.php ingestion --budget=900 --tours=35 --env=%s # K-GED ingestion\n' \
        "$ENVFILE" "$PHP" "$COURANT" "$ENVFILE" >> "$tmp2"
    if ! runuser -u "$WSUSER" -- crontab - < "$tmp2" >/dev/null 2>&1; then
        rm -f "$tmp" "$tmp2"
        echec "pose de la tâche cron d'ingestion pour $WSUSER impossible"
    fi
    rm -f "$tmp" "$tmp2"
    journal "Tâche cron d'ingestion posée pour $WSUSER (toutes les 2 minutes, budget 900 s, 35 tours)."
}

poser_lanceur_maj() {
    installer_fichier /usr/local/sbin/kged-maj 0755 root:root <<'EOF'
#!/usr/bin/env bash
# K-GED — lanceur privilégié de la mise à jour (actions fixes, jamais de commande libre).
set -euo pipefail
PHP=/usr/bin/php8.4
ENVFILE=/etc/kged/instance.env
SCRIPT=/opt/kged/courant/tools/mise-a-jour.php
action="${1:-}"
shift || true
case "$action" in
    verifier|telecharger|appliquer|revenir|auto|reprendre) ;;
    *) echo "kged-maj : action inconnue" >&2; exit 64 ;;
esac
detache=0
if [ "${1:-}" = "--detache" ]; then
    detache=1
    shift
fi
if [ "$detache" -eq 1 ]; then
    nohup "$PHP" "$SCRIPT" "$action" --env="$ENVFILE" "$@" >>/var/log/kged-maj.log 2>&1 </dev/null &
    exit 0
fi
exec "$PHP" "$SCRIPT" "$action" --env="$ENVFILE" "$@"
EOF
    chmod 0755 /usr/local/sbin/kged-maj
    installer_fichier /etc/sudoers.d/kged-maj 0440 root:root <<'EOF'
# K-GED — mise à jour applicative déclenchée par l'administration (actions fixes uniquement)
www-data ALL=(root) NOPASSWD: /usr/local/sbin/kged-maj verifier
www-data ALL=(root) NOPASSWD: /usr/local/sbin/kged-maj telecharger
www-data ALL=(root) NOPASSWD: /usr/local/sbin/kged-maj appliquer
www-data ALL=(root) NOPASSWD: /usr/local/sbin/kged-maj appliquer --detache
www-data ALL=(root) NOPASSWD: /usr/local/sbin/kged-maj revenir
www-data ALL=(root) NOPASSWD: /usr/local/sbin/kged-maj revenir --detache
EOF
    if command -v visudo >/dev/null 2>&1; then
        visudo -cf /etc/sudoers.d/kged-maj >/dev/null 2>&1 || echec "règle sudoers kged-maj invalide"
    fi
    touch /var/log/kged-maj.log
    chown root:"$WSGROUP" /var/log/kged-maj.log
    chmod 0640 /var/log/kged-maj.log
    journal "Lanceur privilégié de mise à jour posé : /usr/local/sbin/kged-maj (sudoers limité aux actions fixes)."
}

poser_cron_maj() {
    local tmp tmp2
    tmp=$(mktemp)
    tmp2=$(mktemp)
    runuser -u "$WSUSER" -- crontab -l >"$tmp" 2>/dev/null || true
    grep -v 'mise-a-jour.php' "$tmp" > "$tmp2" || true
    printf '*/15 * * * * GED_ENV=%s %s %s/tools/mise-a-jour.php verifier --env=%s # K-GED mise a jour verification\n' \
        "$ENVFILE" "$PHP" "$COURANT" "$ENVFILE" >> "$tmp2"
    if ! runuser -u "$WSUSER" -- crontab - < "$tmp2" >/dev/null 2>&1; then
        rm -f "$tmp" "$tmp2"
        echec "pose de la tâche cron de vérification des mises à jour impossible"
    fi
    rm -f "$tmp" "$tmp2"
    installer_fichier /etc/cron.d/kged-maj 0644 root:root <<EOF
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
# K-GED — mise à jour automatique de nuit (ne fait rien en mode « avertir »)
*/15 * * * * root /usr/local/sbin/kged-maj auto >> /var/log/kged-maj.log 2>&1
# K-GED — reprise au démarrage d'une mise à jour interrompue (arrêt brutal, coupure de courant)
@reboot root /usr/local/sbin/kged-maj reprendre >> /var/log/kged-maj.log 2>&1
# K-GED — filet de reprise chaque minute : le cron Debian/Ubuntu saute @reboot si /run/crond.reboot
# a survécu (cron relancé sans redémarrage, conteneur) ; silencieux tant que rien n'est abandonné.
* * * * * root /usr/local/sbin/kged-maj reprendre --si-abandonnee >> /var/log/kged-maj.log 2>&1
EOF
    installer_fichier /etc/systemd/system/kged-maj-reprise.service 0644 root:root <<'EOF'
[Unit]
Description=K-GED — reprise d'une mise à jour interrompue
After=local-fs.target mariadb.service network-online.target
Wants=network-online.target

[Service]
Type=oneshot
ExecStart=/usr/local/sbin/kged-maj reprendre
TimeoutStartSec=600
RemainAfterExit=no

[Install]
WantedBy=multi-user.target
EOF
    if est_systemd; then
        systemctl daemon-reload >/dev/null 2>&1 || true
        systemctl enable kged-maj-reprise.service >/dev/null 2>&1 || true
    fi
    journal "Tâches de mise à jour posées : vérification quotidienne (www-data), fenêtre automatique et reprise au démarrage (/etc/cron.d/kged-maj, unité systemd kged-maj-reprise)."
}

poser_sauvegarde() {
    local sortie code=0
    sortie=$(mktemp)
    journal "→ Pose de la sauvegarde nocturne (tools/sauvegarde.php --poser)…"
    if runuser -u "$WSUSER" -- env GED_ENV="$ENVFILE" "$PHP" "$COURANT/tools/sauvegarde.php" --poser >"$sortie" 2>&1; then
        code=0
    else
        code=$?
    fi
    journaliser_fichier "$sortie"
    rm -f "$sortie"
    if [ "$code" -ne 0 ]; then
        echec "pose de la sauvegarde nocturne impossible (code $code)"
    fi
    journal "Sauvegarde nocturne planifiée pour $WSUSER (destination $SAUVEGARDES)."
}

# Déclare les dossiers sources CIFS montés (sans doublon) pour qu'ils soient indexés sur place et
# surveillés ; l'état de la veille et le dépôt séparé vivent HORS du partage.
declarer_sources_cifs() {
    [ "${#SOURCES_CIFS[@]}" -gt 0 ] || return 0
    local entree nom slug point
    local -a args_source
    for entree in "${SOURCES_CIFS[@]}"; do
        nom="${entree%%=*}"
        slug=$(printf '%s' "$nom" | tr '[:upper:]_' '[:lower:]-')
        point="$DATA/sources/$slug"
        args_source=("$COURANT/tools/installer/controler.php" source "$nom" "$point")
        if [ "$SOURCE_ECRITURE" -eq 0 ]; then
            args_source+=(--lecture-seule)
        else
            args_source+=(--ecriture)
        fi
        if ! executer_www "déclaration de la source documentaire $nom ($point)" "${args_source[@]}"; then
            echec "déclaration de la source CIFS $nom en échec"
        fi
    done
}

# POSE COMPLÈTE : indexation sur place de chaque source (boucles courtes reprenables), veille hors
# GED, premier instantané, test de la destination, première sauvegarde vérifiée, planifications.
poser_pose() {
    journal "→ Pose complète : indexation sur place des sources, veille, instantané, sauvegarde vérifiée…"
    local sortie code=0
    sortie=$(mktemp)
    # 900 s : même enveloppe que la preuve de pose ; un partage réel de 3 000 fichiers variés
    # (bureautique, PDF, images, sous-dossiers profonds) terminait à 300 s avec 100 textes restants.
    if runuser -u "$WSUSER" -- env GED_ENV="$ENVFILE" "$PHP" "$COURANT/tools/poser-pose.php" \
        --base="$BASE" --duree-max=900 --budget=15 >"$sortie" 2>&1; then
        code=0
    else
        code=$?
    fi
    journaliser_fichier "$sortie"
    local resume
    resume=$(tail -n 1 "$sortie" 2>/dev/null || true)
    rm -f "$sortie"
    if [ "$code" -ne 0 ]; then
        echec "pose de l'installation en échec (code $code) : $resume"
    fi
    journal "Pose terminée : sources indexées sur place, veille posée, premier instantané et sauvegarde vérifiée."
}

# ------------------------------------------------------------------ 13. contrôle final
controle_final() {
    journal "Contrôle final de l'installation…"

    if ! verifier_sante 15; then
        echec "contrôle final : /sante ne répond pas 200 avec un état valide (voir /var/log/apache2/kged-error.log)"
    fi
    journal "Contrôle /sante : 200 (application gedv2, niveaux valides)."

    if [ "$HTTP_CLAIR" -eq 1 ]; then
        local sante_http_clair
        sante_http_clair=$(curl -sS --max-time 10 --resolve "$DOMAINE:80:127.0.0.1" \
            -o /dev/null -w '%{http_code}' "http://$DOMAINE/sante" 2>/dev/null || printf '000')
        if [ "$sante_http_clair" != "200" ]; then
            echec "contrôle final : /sante en HTTP clair ne répond pas 200 ($sante_http_clair)"
        fi
        journal "Contrôle HTTP clair : /sante 200 sur le port 80, sans redirection."
    else
        local redirection
        redirection=$(curl -sS --max-time 10 --resolve "$DOMAINE:80:127.0.0.1" \
            -o /dev/null -w '%{http_code} %{redirect_url}' "http://$DOMAINE/sante" 2>/dev/null || printf '000 ')
        if ! printf '%s' "$redirection" | grep -Eq '^30[128] https://'"${DOMAINE//./\\.}"'/'; then
            echec "contrôle final : la redirection http → https ne répond pas comme attendu ($redirection)"
        fi
        journal "Contrôle redirection http → https : $redirection"
    fi

    local mode
    mode=$(stat -c '%a' "$ENVFILE")
    if [ "$mode" != "600" ]; then
        echec "contrôle final : $ENVFILE est en mode $mode au lieu de 600"
    fi
    if [ -e "$COURANT/public/.env" ]; then
        echec "contrôle final : un fichier .env est présent dans le dossier public"
    fi
    journal "Contrôle configuration d'instance : $ENVFILE en 600, absent de $COURANT/public."

    local sortie code=0
    sortie=$(mktemp)
    journal "→ Contrôle écriture/lecture d'une pièce de test puis corbeille…"
    if runuser -u "$WSUSER" -- env GED_ENV="$ENVFILE" "$PHP" "$COURANT/tools/installer/controler.php" piece >"$sortie" 2>&1; then
        code=0
    else
        code=$?
    fi
    journaliser_fichier "$sortie"
    local piece_json
    piece_json=$(cat "$sortie")
    rm -f "$sortie"
    if [ "$code" -ne 0 ]; then
        echec "contrôle final : pièce de test (écriture/lecture/corbeille) en échec"
    fi
    journal "Contrôle pièce de test : déposée, relue, mise à la corbeille (rien supprimé)."

    sortie=$(mktemp)
    journal "→ Sauvegarde à blanc puis relecture du manifeste…"
    if runuser -u "$WSUSER" -- env GED_ENV="$ENVFILE" "$PHP" "$COURANT/tools/sauvegarde.php" >"$sortie" 2>&1; then
        code=0
    else
        code=$?
    fi
    journaliser_fichier "$sortie"
    local sauvegarde_json
    sauvegarde_json=$(cat "$sortie")
    rm -f "$sortie"
    if [ "$code" -ne 0 ]; then
        echec "contrôle final : la sauvegarde à blanc a échoué (code $code)"
    fi
    local archive
    archive=$("$PHP" -r '$j = json_decode(stream_get_contents(STDIN), true); echo is_array($j) ? (string) ($j["fichier"] ?? "") : "";' <<< "$sauvegarde_json")
    if ! [[ "$archive" =~ ^[A-Za-z0-9_.-]+\.tar\.gz$ ]]; then
        echec "contrôle final : nom d'archive de sauvegarde invalide ($archive)"
    fi
    local relecture code2=0
    relecture=$(mktemp)
    if [ "${SAUVEGARDE_TYPE:-dossier}" = "sftp" ]; then
        if runuser -u "$WSUSER" -- env GED_ENV="$ENVFILE" "$PHP" "$COURANT/tools/installer/controler.php" verifier-sauvegarde "$archive" >"$relecture" 2>&1; then
            code2=0
        else
            code2=$?
        fi
    else
        if [ ! -f "$SAUVEGARDES/$archive" ]; then
            echec "contrôle final : archive de sauvegarde introuvable ($archive)"
        fi
        if runuser -u "$WSUSER" -- env GED_ENV="$ENVFILE" "$PHP" "$COURANT/tools/installer/controler.php" sauvegarde "$SAUVEGARDES/$archive" >"$relecture" 2>&1; then
            code2=0
        else
            code2=$?
        fi
    fi
    journaliser_fichier "$relecture"
    rm -f "$relecture"
    if [ "$code2" -ne 0 ]; then
        echec "contrôle final : relecture de la sauvegarde $archive en échec"
    fi
    journal "Contrôle sauvegarde : $archive relue depuis la destination, manifeste SHA-256 valide."

    sortie=$(mktemp)
    if ! runuser -u "$WSUSER" -- env GED_ENV="$ENVFILE" "$PHP" "$COURANT/tools/sauvegarde.php" --etat >"$sortie" 2>&1; then
        rm -f "$sortie"
        echec "contrôle final : état de la planification de sauvegarde illisible"
    fi
    if ! "$PHP" -r '$j = json_decode(stream_get_contents(STDIN), true); exit(is_array($j) && !empty($j["planification"]["posee"]) && !empty($j["binaires"]["dump"]) && !empty($j["binaires"]["client"]) ? 0 : 1);' < "$sortie"; then
        rm -f "$sortie"
        echec "contrôle final : la sauvegarde planifiée ou les binaires MariaDB manquent"
    fi
    rm -f "$sortie"
    journal "Contrôle planification sauvegarde : tâche posée, mariadb-dump et client présents."

    local cron_www
    cron_www=$(mktemp)
    runuser -u "$WSUSER" -- crontab -l >"$cron_www" 2>/dev/null || true
    if ! grep -q "$BASE-veille" "$cron_www" \
        || ! grep -q "$BASE-sauvegarde" "$cron_www" \
        || ! grep -q '# K-GED ingestion' "$cron_www" \
        || ! grep -q 'mise-a-jour.php verifier' "$cron_www"; then
        rm -f "$cron_www"
        echec "contrôle final : une tâche cron K-GED manque dans le crontab de $WSUSER"
    fi
    rm -f "$cron_www"
    [ -x /usr/local/sbin/kged-maj ] || echec "contrôle final : lanceur /usr/local/sbin/kged-maj absent ou non exécutable"
    [ -f /etc/sudoers.d/kged-maj ] || echec "contrôle final : règle sudoers de mise à jour absente"
    [ -f /etc/cron.d/kged-maj ] || echec "contrôle final : tâche cron automatique de mise à jour absente"
    grep -q '@reboot.*kged-maj reprendre' /etc/cron.d/kged-maj || echec "contrôle final : reprise @reboot de mise à jour absente"
    [ -f /etc/systemd/system/kged-maj-reprise.service ] || echec "contrôle final : unité systemd de reprise de mise à jour absente"
    grep -q '^INSTANCE_ID=' "$ENVFILE" || echec "contrôle final : identifiant d'instance absent de $ENVFILE"
    grep -q '^CATALOGUE_URL=' "$ENVFILE" || echec "contrôle final : URL du catalogue absente de $ENVFILE"
    journal "Contrôle planificateur : veille, instantanés, sauvegarde, ingestion et mise à jour posés pour $WSUSER."

    if [ "${#SOURCES_CIFS[@]}" -gt 0 ]; then
        sortie=$(mktemp)
        if runuser -u "$WSUSER" -- env GED_ENV="$ENVFILE" "$PHP" "$COURANT/tools/installer/controler.php" sante-sources >"$sortie" 2>&1; then
            code=0
        else
            code=$?
        fi
        journaliser_fichier "$sortie"
        if [ "$code" -ne 0 ] || ! "$PHP" -r '$j = json_decode(stream_get_contents(STDIN), true); if (!is_array($j) || empty($j["sources"])) { exit(1); } foreach ($j["sources"] as $s) { if (($s["nom"] ?? "") === "Documents") { continue; } if (($s["etat_indexation"] ?? "jamais") === "jamais" || ($s["disponible"] ?? false) === false) { exit(1); } } exit(0);' < "$sortie"; then
            rm -f "$sortie"
            echec "contrôle final : une source CIFS n'est pas déclarée/indexée ou son montage est absent"
        fi
        rm -f "$sortie"
        journal "Contrôle santé sources : sources déclarées, indexation sur place lancée, montages présents."
    fi

    if [ "$AD" -eq 1 ]; then
        journal "Contrôle annuaire : actif sur ${AD_SERVEUR:-${AD_DOMAINE:-contrôleur détecté}}."
        apache2ctl -M 2>/dev/null | grep -q 'auth_gssapi_module' \
            || echec "contrôle SSO : le module Apache auth_gssapi n'est pas chargé"
        if [ -f /etc/krb5.conf ] && grep -qE '^[[:space:]]*default_realm[[:space:]]*=' /etc/krb5.conf; then
            journal "Contrôle SSO : /etc/krb5.conf présent (realm $(sed -n 's/^[[:space:]]*default_realm[[:space:]]*=[[:space:]]*//Ip' /etc/krb5.conf | head -n 1))."
        else
            journal "Contrôle SSO : /etc/krb5.conf sans default_realm — vérifiez le domaine Kerberos."
        fi
        if [ -f "$SSO_KEYTAB" ]; then
            local mode_keytab
            mode_keytab=$(stat -c '%a' "$SSO_KEYTAB")
            [ "$mode_keytab" = "600" ] || echec "contrôle SSO : $SSO_KEYTAB est en mode $mode_keytab au lieu de 600"
            journal "Contrôle SSO : keytab $SSO_KEYTAB présent en 0600 (SPN HTTP/$DOMAINE)."
        else
            journal "Contrôle SSO : keytab $SSO_KEYTAB absent — déposez celui produit par ktpass (chmod 600) pour activer le SSO."
        fi
    else
        journal "Contrôle annuaire : non activé (aucun annuaire, droits gérés dans la GED)."
    fi

    if [ -n "$SMB_PARTAGE" ] && [ "$SMB_RECEPTION" -eq 1 ]; then
        if grep -Fqx "INGESTION_DOSSIER=$SMB_POINT" "$ENVFILE"; then
            echec "contrôle final : le partage de réception $SMB_POINT est aussi déclaré comme dossier surveillé (INGESTION_DOSSIER)"
        fi
        sortie=$(mktemp)
        if runuser -u "$WSUSER" -- env GED_ENV="$ENVFILE" "$PHP" "$COURANT/tools/installer/controler.php" \
            etat-reception "$SMB_POINT" >"$sortie" 2>&1; then
            code=0
        else
            code=$?
        fi
        journaliser_fichier "$sortie"
        rm -f "$sortie"
        if [ "$code" -ne 0 ]; then
            echec "contrôle final : dossier de réception SMB $SMB_POINT non déclaré dans le fonds"
        fi
        journal "Contrôle partage SMB : $SMB_POINT déclaré dossier de réception (originaux conservés)."
    fi
}

# ------------------------------------------------------------------ 14. récapitulatif
recapitulatif() {
    local tables version_courante
    tables=$(nombre_tables_base)
    version_courante=$(readlink "$COURANT" || true)
    printf '\n'
    journal "════════════════════ RÉCAPITULATIF ════════════════════"
    journal "Version déployée     : $VERSION ($version_courante)"
    journal "URL                  : https://$DOMAINE"
    if [ "$HTTP_CLAIR" -eq 1 ]; then
        journal "HTTP clair           : http://$DOMAINE (port 80, sans redirection)"
    fi
    journal "Compte administrateur: $ADMIN"
    journal "Base MariaDB         : $BASE ($tables tables), utilisateur kged"
    journal "Configuration        : $ENVFILE (0600, hors public)"
    journal "Fonds documentaire   : $FONDS"
    if [ "${SAUVEGARDE_TYPE:-dossier}" = "sftp" ]; then
        journal "Sauvegardes          : sftp://${SAUVEGARDE_SFTP_UTILISATEUR}@${SAUVEGARDE_SFTP_HOTE}:${SAUVEGARDE_SFTP_PORT}${SAUVEGARDE_SFTP_CHEMIN} (planifiée chaque nuit à 02:00, heure Europe/Zurich)"
    elif [ "${SAUVEGARDE_TYPE:-dossier}" = "smb" ]; then
        journal "Sauvegardes          : $SAUVEGARDE_SMB_PARTAGE monté sur $SAUVEGARDES (planifiée chaque nuit à 02:00, heure Europe/Zurich)"
    else
        journal "Sauvegardes          : $SAUVEGARDES (planifiée chaque nuit à 02:00, heure Europe/Zurich)"
    fi
    journal "Instance K-GED         : $INSTANCE_ID"
    journal "Mise à jour            : catalogue $CATALOGUE_URL — mode $MAJ_MODE (fenêtre $MAJ_DEBUT–$MAJ_FIN, heure Europe/Zurich)"
    journal "Journal d'installation: $LOG"
    if [ -n "$CERT" ]; then
        journal "TLS                  : certificat fourni, installé sous $TLS_DIR"
    else
        journal "TLS                  : autorité locale $TLS_DIR/autorite-locale.crt (à installer sur les postes)"
    fi
    if [ -n "$SMB_PARTAGE" ]; then
        if [ "$SMB_RECEPTION" -eq 1 ]; then
            journal "Partage SMB réception: $SMB_PARTAGE monté sur $SMB_POINT (mode réel lu dans /proc/mounts : $(mode_montage_reel "$SMB_POINT"), originaux conservés)"
        else
            journal "Partage SMB surveillé: $SMB_PARTAGE monté sur $SMB_POINT (mode réel lu dans /proc/mounts : $(mode_montage_reel "$SMB_POINT"))"
        fi
    fi
    if [ "${#SOURCES_CIFS[@]}" -gt 0 ]; then
        for entree in "${SOURCES_CIFS[@]}"; do
            nom="${entree%%=*}"
            partage="${entree#*=}"
            slug=$(printf '%s' "$nom" | tr '[:upper:]_' '[:lower:]-')
            journal "Dossier source CIFS   : $nom → $partage monté sur $DATA/sources/$slug (mode réel lu dans /proc/mounts : $(mode_montage_reel "$DATA/sources/$slug"), déclaré et indexé sur place, veille hors GED)"
        done
    fi
    if [ "$AD" -eq 1 ]; then
        journal "Annuaire             : Active Directory activé sur ${AD_SERVEUR:-${AD_DOMAINE:-contrôleur détecté}}"
        journal "SSO Windows          : Kerberos/SPNEGO mod_auth_gssapi, SPN HTTP/$DOMAINE, keytab $SSO_KEYTAB (0600)"
    else
        journal "Annuaire             : non activé"
    fi
    if [ -n "$IA_URL" ]; then
        journal "IA classement         : $IA_URL (modèle $IA_MODELE, délai ${IA_DELAI:-180} s, raisonnement ${IA_RAISONNEMENT:-auto}, max_tokens ${IA_MAX_TOKENS:-3000})"
    else
        journal "IA classement         : non configurée (règles seules)"
    fi
    if [ -n "$OCR_VISION_URL" ]; then
        journal "IA vision (OCR)       : $OCR_VISION_URL (modèle $OCR_VISION_MODELE, délai ${OCR_VISION_DELAI:-120} s, raisonnement ${OCR_VISION_RAISONNEMENT:-off}, max_tokens ${OCR_VISION_MAX_TOKENS:-2048})"
    else
        journal "IA vision (OCR)       : non configurée (texte natif + Tesseract)"
    fi
    if [ -n "$ADMIN_A_AFFICHER" ]; then
        printf 'Compte administrateur initial : %s\nMot de passe (affiché une seule fois, non journalisé) : %s\n' \
            "$ADMIN" "$ADMIN_A_AFFICHER"
    fi
    journal "Installation terminée avec succès."
}

# ------------------------------------------------------------------ orchestration
installer_paquets
installer_python
installer_composer
installer_arborescence
preparer_valeurs_env
deployer_version
configurer_sauvegarde_distante
installer_cle_catalogue
ecrire_env
creer_base
preparer_certificats
configurer_php_fpm
preparer_sso
configurer_apache
demarrer_cron
if [ -n "$SMB_PARTAGE" ]; then
    configurer_smb
fi
if [ "${#SOURCES_CIFS[@]}" -gt 0 ]; then
    configurer_sources_cifs
fi

if [ -L "$COURANT" ]; then
    PREVIOUS=$(readlink "$COURANT" || true)
fi

if [ -z "$PREVIOUS" ]; then
    journal "Première installation : lien $COURANT → $VERSION_DIR."
    basculer_version "$VERSION_DIR"
fi
recharger_php_fpm
recharger_apache

if [ -n "$PREVIOUS" ] && [ "$PREVIOUS" != "$VERSION_DIR" ]; then
    journal "Mise à jour : nouvelle version $VERSION, précédente $PREVIOUS."
    basculer_version "$VERSION_DIR"
    redemarrer_php_fpm
    redemarrer_apache
    if ! verifier_sante 15; then
        retour_arriere "$PREVIOUS"
        echec "mise à jour $VERSION : /sante en échec — code remis sur $PREVIOUS (aucune donnée modifiée)"
    fi
    if ! executer_www "mise à niveau de la base $BASE (migrations + droits)" "$COURANT/tools/mettre-a-niveau.php" "$BASE"; then
        retour_arriere "$PREVIOUS"
        echec "mise à jour $VERSION : mise à niveau en échec — code remis sur $PREVIOUS (aucune donnée supprimée)"
    fi
    if ! verifier_sante 15; then
        retour_arriere "$PREVIOUS"
        echec "mise à jour $VERSION : /sante en échec après migration — code remis sur $PREVIOUS (aucune donnée supprimée)"
    fi
    journal "Mise à jour $VERSION validée : /sante 200, base à niveau."
else
    nb_tables=$(nombre_tables_base)
    if [ "$nb_tables" -eq 0 ]; then
        journal "Installation neuve de la base $BASE."
        if [ -z "$ADMIN_PASSWORD" ]; then
            ADMIN_PASSWORD=$(openssl rand -hex 10)
            ADMIN_A_AFFICHER="$ADMIN_PASSWORD"
            afficher_admin_initial
        fi
        if ! executer_www "création du schéma, du compte administrateur et des droits" \
            "$COURANT/tools/installer.php" "$BASE" "--admin=$ADMIN" "--motdepasse=$ADMIN_PASSWORD" "--sans-pose"; then
            echec "installation initiale de la base $BASE en échec"
        fi
        journal "Compte administrateur initial créé : $ADMIN."
    else
        journal "Base $BASE déjà installée ($nb_tables tables) : aucune réinitialisation, les données sont conservées."
        if ! executer_www "mise à niveau idempotente de la base $BASE" \
            "$COURANT/tools/mettre-a-niveau.php" "$BASE"; then
            echec "mise à niveau de la base existante $BASE en échec"
        fi
        if [ "$(nombre_admins)" -lt 1 ]; then
            journal "Aucun compte administrateur en base : création du compte initial (reprise après échec)."
            if [ -z "$ADMIN_PASSWORD" ]; then
                ADMIN_PASSWORD=$(openssl rand -hex 10)
                ADMIN_A_AFFICHER="$ADMIN_PASSWORD"
                afficher_admin_initial
            fi
            if ! executer_www "création du compte administrateur initial manquant" \
                "$COURANT/tools/installer/creer-admin.php" "--admin=$ADMIN" "--motdepasse=$ADMIN_PASSWORD"; then
                echec "création du compte administrateur initial en échec"
            fi
            journal "Compte administrateur initial créé : $ADMIN."
        fi
    fi
    if ! verifier_sante 15; then
        echec "/sante ne répond pas 200 avec un état valide après installation (voir /var/log/apache2/kged-error.log)"
    fi
    journal "Contrôle /sante : 200."
fi

if [ "$AD" -eq 1 ]; then
    configurer_ad
fi
poser_cron_ingestion
poser_cron_maj
poser_lanceur_maj
poser_sauvegarde
declarer_sources_cifs
poser_pose
controle_final
recapitulatif
