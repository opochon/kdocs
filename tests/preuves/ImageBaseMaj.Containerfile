# Image de base de la preuve du canal de mise à jour (tests/preuves/preuve-maj.sh).
# Construite UNE fois puis réutilisée par les conteneurs neufs kged-maj-* : elle contient
# uniquement les paquets listés par installer_paquets() de l'installateur, le venv PyMuPDF et
# composer.phar. L'installation de K-GED elle-même reste faite par installer-ubuntu.sh seul.
FROM docker.io/library/ubuntu:24.04
ENV DEBIAN_FRONTEND=noninteractive
RUN apt-get update -qq \
 && apt-get install -y --no-install-recommends software-properties-common ca-certificates gnupg curl \
 && add-apt-repository -y ppa:ondrej/php \
 && apt-get update -qq \
 && apt-get install -y --no-install-recommends \
    apache2 libapache2-mod-auth-gssapi mariadb-server mariadb-client poppler-utils ghostscript \
    tesseract-ocr tesseract-ocr-fra tesseract-ocr-deu \
    libreoffice-core-nogui libreoffice-writer-nogui libreoffice-calc-nogui libreoffice-impress-nogui \
    cifs-utils acl openssh-client wireguard-tools openssl cron sudo python3 python3-venv unzip \
    php8.4-fpm php8.4-cli php8.4-mysql php8.4-mbstring php8.4-xml php8.4-gd php8.4-intl \
    php8.4-zip php8.4-curl php8.4-ldap php8.4-opcache \
 && mkdir -p /opt/kged \
 && python3 -m venv /opt/kged/venv \
 && /opt/kged/venv/bin/pip install --disable-pip-version-check --no-cache-dir pymupdf==1.26.7 \
 && curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar -o /opt/kged/composer.phar \
 && chmod 0755 /opt/kged/composer.phar \
 && apt-get clean \
 && rm -rf /var/lib/apt/lists/*
