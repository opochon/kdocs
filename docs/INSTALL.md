# Installation de K-GED (Linux et Windows/WAMP)

Objectif : une installation neuve qui répond à `/sante` **sans rouge en moins de 10 minutes**, avec un
fonds documentaire vide, une base MariaDB et un serveur web. Les moteurs de lecture et les aperçus
sont facultatifs : leur absence est toujours une cause nommée, jamais une erreur 500.

> Le dossier fait foi. La base n'est qu'un index reconstructible ; les fichiers, leurs `.meta.json`,
> les versions et le journal restent lisibles sans l'application.

## 1. Prérequis

| Élément | Minimum | Recommandé | Rôle | Obligatoire |
|---|---|---|---|---|
| PHP CLI + FPM | 8.4 | 8.4 (ou 8.5 avec les versions verrouillées) | Application Slim 4 / Twig 3 | oui |
| Extensions PHP | `json`, `mbstring`, `pdo_mysql`, `xml`, `gd`, `intl`, `zip`, `curl`, `fileinfo` | idem + `opcache` | Lecture, images, courriel, cache | oui |
| MariaDB | 10.11 | 11.8 | Index documentaire, droits, files | oui |
| Serveur web | Apache 2.4 ou nginx + PHP-FPM | Apache 2.4 + PHP-FPM | HTTP/HTTPS | oui |
| Composer | 2.7 | 2.8 | Dépendances PHP | oui |
| Poppler (`pdftoppm`, `pdftotext`) | — | dernière | Vignettes PDF, texte | recommandé |
| Ghostscript (`gs`) | 10.x | dernière | Copies d'archivage PDF/A-2b (installé par l'installateur Ubuntu) | recommandé |
| LibreOffice sans interface | 7.4 | 24.x / 26.x | Aperçu DOCX/XLSX/PPTX/ODT | recommandé |
| Tesseract + langues `fra`, `deu`, `eng`, `ita` | 5.x | 5.5 | OCR de repli (niveau 0) | recommandé |
| `extract-msg` (Python) ou `msgconvert` (Perl) | — | extract-msg 0.58 | Aperçu Outlook `.msg` | facultatif |
| ImageMagick (`magick`) | — | 7.x | TIFF/AVIF vers PNG | facultatif |
| Serveur compatible OpenAI (llama.cpp) | — | LightOnOCR + Qwen local | Niveau 1 : OCR et classement | facultatif |
| `auditd` (Linux) ou Audit File System (Windows) | — | activé | « Qui » des changements hors application | facultatif |

**Espace disque** : prévoir au moins 3 × la taille du fonds (fonds + versions + instantanés), et 20 %
libres pour les sauvegardes. **Réseau** : les modèles locaux et le serveur web n'ont pas besoin
d'Internet ; seul `composer install` et l'installation des paquets en ont besoin.

## 2. Installation Linux (Fedora / RHEL)

```bash
sudo dnf install -y php php-cli php-fpm php-mbstring php-pdo php-mysqlnd php-json php-xml \
  php-gd php-intl php-zip php-opcache mariadb-server httpd composer poppler-utils \
  tesseract tesseract-langpack-fra tesseract-langpack-deu tesseract-langpack-eng \
  tesseract-langpack-ita libreoffice-writer libreoffice-calc libreoffice-impress
sudo systemctl enable --now mariadb httpd php-fpm
```

Debian/Ubuntu : mêmes paquets sous les noms `php8.4-fpm php8.4-mbstring php8.4-mysql
php8.4-xml php8.4-gd php8.4-intl php8.4-zip mariadb-server apache2 composer poppler-utils
tesseract-ocr tesseract-ocr-fra tesseract-ocr-deu tesseract-ocr-eng tesseract-ocr-ita
libreoffice-writer libreoffice-calc libreoffice-impress`.

Base et compte applicatif (remplacer le mot de passe) :

```sql
CREATE DATABASE gedv2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'ged'@'127.0.0.1' IDENTIFIED BY 'mot-de-passe-fort';
GRANT ALL PRIVILEGES ON gedv2.* TO 'ged'@'127.0.0.1';
FLUSH PRIVILEGES;
```

Configuration et dépendances :

```bash
cd /var/www/gedv2
cp .env.example .env
# Éditer .env : APP_URL, DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, STORAGE_ROOT,
# SECURITE_DOSSIER, INSTANTANES_ROOT, LIBREOFFICE_CHEMIN, TESSERACT_*.
composer install --no-dev --optimize-autoloader
```

Puis l'installation (elle refuse une base peuplée sans `--remplacer`, et fait alors un dump avant).
Elle pose le schéma, le compte admin **et les droits RBAC** : un compte neuf peut ouvrir les écrans
protégés immédiatement.

```bash
php tools/installer.php gedv2 --admin=admin@example.test --motdepasse='mot-de-passe-fort' --tache-planifiee
```

Le vhost Apache minimal (mod `rewrite`, `AllowOverride All`) :

```apache
<VirtualHost *:80>
    ServerName ged.example.test
    DocumentRoot /var/www/gedv2/public
    <Directory /var/www/gedv2/public>
        AllowOverride All
        Require all granted
    </Directory>
    ErrorLog  /var/log/httpd/ged-error.log
    CustomLog /var/log/httpd/ged-access.log combined
</VirtualHost>
```

Pour un essai local sans Apache, le serveur intégré suffit (jamais en production) :

```bash
GED_ENV=/var/www/gedv2/instance.env php -S 0.0.0.0:8080 -t public public/index.php
```

Vérification immédiate :

```bash
curl -fsS http://127.0.0.1:8080/sante | php -r '$j=json_decode(stream_get_contents(STDIN),true); foreach($j["niveaux"] as $n){echo $n["niveau"]," : ",$n["etat"],"\n";}'
```

Tâches courtes (cron ; aucun démon obligatoire). `--env=<fichier>` désigne la configuration de
l'instance (même effet que `GED_ENV`), lue avant toute construction de `Config` — c'est la forme que
posent les tâches créées par le produit, et celle à employer dans une tâche qui n'hérite d'aucun
environnement :

```cron
*/2 * * * * cd /var/www/gedv2 && /usr/bin/php tools/tache.php ingestion --budget=900 --tours=35 --env=/var/www/gedv2/instance.env
*/5 * * * * cd /var/www/gedv2 && /usr/bin/php tools/instantanes/relever.php --env=/var/www/gedv2/instance.env
0 * * * *   cd /var/www/gedv2 && /usr/bin/php tools/instantanes/prendre.php --env=/var/www/gedv2/instance.env
*/5 * * * * cd /var/www/gedv2 && /usr/bin/php tools/tache.php veille --base=gedv2 --env=/var/www/gedv2/instance.env
```

Pare-feu (si le serveur web et les modèles doivent être joignables sur le réseau local) :

```bash
sudo firewall-cmd --permanent --add-port=8080/tcp --add-port=9091/tcp --add-port=9092/tcp
sudo firewall-cmd --reload
```

## 3. Installation Windows / WAMP

1. Installer **WAMP 3.4 x64** avec Apache 2.4, PHP 8.4 VC17 et MariaDB 11.
2. Activer les extensions `mbstring`, `pdo_mysql`, `gd`, `intl`, `zip`, `curl`, `fileinfo`, `opcache`
   dans `php.ini` ; redémarrer WAMP.
3. Installer **Composer** (installeur Windows officiel) puis, dans le dossier du dépôt :

```bat
copy .env.example .env
composer install --no-dev --optimize-autoloader
```

4. Éditer `.env` (mêmes clés que Linux, chemins Windows entre guillemets si nécessaire) :

```dotenv
DB_HOST=127.0.0.1
DB_PORT=3307
DB_NAME=gedv2
DB_USER=root
DB_PASS=
STORAGE_ROOT=C:/ged-local/fonds
SECURITE_DOSSIER=C:/ged-local/securite
INSTANTANES_ROOT=C:/ged-local/instantanes
LIBREOFFICE_CHEMIN=C:\Program Files\LibreOffice\program\soffice.exe
TESSERACT_BINAIRE=C:\Program Files\Tesseract-OCR\tesseract.exe
```

5. Créer la base dans phpMyAdmin ou en ligne de commande, puis :

```bat
php tools\installer.php gedv2 --admin=admin@example.test --motdepasse=mot-de-passe-fort --tache-planifiee
```

L'installateur pose la tâche `\GED\gedv2-ingestion` toutes les deux minutes et la veille du dépôt
fichier. Ces tâches sont enregistrées à partir de leur **définition XML** (`schtasks /Create /XML`) :
c'est la seule forme qui remette chaque argument tel quel au programme. `/TR` reçoit la commande en
UN argument, et `escapeshellarg()` en supprime les guillemets internes — défaut du 10.12.2026, la
tâche enregistrée ne portait plus `set "GED_ENV=…"`, `GED_ENV` recevait le chemin suivi d'espaces et
la veille sortait en code 1 sans relever le fonds. La commande posée appelle php DIRECTEMENT avec
`--env="<fichier d'instance>"` (voir `docs/instantanes.md` §5).

Si les instantanés sont utilisés, l'écran « Instantanés » pose les deux tâches de la même façon ;
à la main, la définition XML est la voie sûre :

```bat
schtasks /Create /TN "\GED\gedv2-instantanes" /XML C:\gedv2\tache-instantanes.xml /F
```

Le fichier XML doit être en **Unicode UTF-16** (doc Microsoft `schtasks create`, option `/xml`) et
porte `<Command>` et `<Arguments>` séparés :

```xml
<?xml version="1.0" encoding="UTF-16"?>
<Task version="1.2" xmlns="http://schemas.microsoft.com/windows/2004/02/mit/task">
  <Triggers><TimeTrigger><StartBoundary>2026-12-10T08:00:00</StartBoundary>
    <Repetition><Interval>PT60M</Interval></Repetition></TimeTrigger></Triggers>
  <Principals><Principal id="Author"><LogonType>InteractiveToken</LogonType></Principal></Principals>
  <Settings><MultipleInstancesPolicy>IgnoreNew</MultipleInstancesPolicy></Settings>
  <Actions Context="Author"><Exec>
    <Command>C:\php\php.exe</Command>
    <Arguments>"C:\gedv2\tools\instantanes\prendre.php" --env="C:\gedv2\instance.env"</Arguments>
  </Exec></Actions>
</Task>
```

Contrôle : `schtasks /Query /TN "\GED\gedv2-veille" /XML` doit montrer l'exécutable et les arguments
exacts, et `php tools\tache.php veille --etat --env=C:\gedv2\instance.env` publie le dernier résultat
de la tâche (`derniere_execution` : code, date, cause nommée si le code n'est pas 0).

6. Vérifier `http://k-ged.localhost/sante` : niveau 0 prêt, niveau 1 prêt si un moteur local est
   configuré, niveau 2 « non configuré » (aucun envoi sur Internet par défaut).

## 4. Niveau 1 : modèles locaux (llama.cpp)

Les serveurs sont des services sans état, joignables par HTTP compatible OpenAI. Sur la machine qui
les héberge, dans la toolbox/le conteneur qui possède les modèles (cascade décidée, GMKtec) :

```bash
llama-server -m /chemin/LightOnOCR-2-1B-Q8_0.gguf --mmproj /chemin/mmproj-F16.gguf \
  -a kged-ocr2 --host 0.0.0.0 --port 8095 --ctx-size 8192 --parallel 1 --no-webui \
  --api-key-file "$HOME/.config/llama/ged-api-key"
llama-server -m /chemin/gemma-4-26B-A4B-it-UD-Q6_K_XL.gguf --mmproj /chemin/mmproj-BF16.gguf \
  -a kged-classement --host 0.0.0.0 --port 8091 --ctx-size 16384 --jinja --no-webui \
  --api-key-file "$HOME/.config/llama/ged-api-key"
```

`--api-key-file` contient une clé par ligne (mode `0600`, hors dépôt) ; `--api-key 'clé'` est
équivalent. Vérifier l'authentification :

```bash
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8095/v1/models          # 401 attendu
curl -sS -H "Authorization: Bearer $CLE" -o /dev/null -w '%{http_code}\n' \
  http://127.0.0.1:8095/v1/models                                                   # 200 attendu
```

Côté GED, dans `instance.env` (ou `.env`) — ces valeurs sont aussi posées par l'installateur avec
`--ia-url/--ia-modele/--ia-raisonnement=off` et `--ocr-vision-url/--ocr-vision-modele` :

```dotenv
# Cascade F8 : texte natif → Tesseract → LightOnOCR-2 si la qualité est insuffisante.
OCR_VISION_URL=http://192.168.1.10:8095/v1
OCR_VISION_MODELE=kged-ocr2
OCR_VISION_CLE=la-meme-cle
OCR_VISION_RAISONNEMENT=off
OCR_VISION_MAX_TOKENS=2048
OCR_QUALITE_MIN_CARACTERES=20
OCR_QUALITE_RATIO_MOTS=0.65
OCR_QUALITE_RATIO_LIGNES_UNIQUES=0.65
# Classement : Gemma 26B sans raisonnement.
IA_URL=http://192.168.1.10:8091/v1
IA_MODELE=kged-classement
IA_CLE=la-meme-cle
IA_DELAI=180
IA_RAISONNEMENT=off
IA_MAX_TOKENS=3000
TESSERACT_LANGUES=fra+deu+ita+eng
```

Puis vérifier et rafraîchir le cache lu par `/sante` :

```bash
GED_ENV=/var/www/gedv2/instance.env php tools/verifier-niveaux.php
```

Une ligne cron ou un timer systemd utilisateur peut appeler ce script chaque minute : il ne traite
aucun document et ne remplit que le cache court de disponibilité.

## 5. Aperçus et préchauffage

Formats pris en charge : PDF, images (PNG/JPG/GIF/WebP/BMP/AVIF/TIFF), DOCX/XLSX/PPTX/ODT/ODS/ODP/RTF/
CSV, EML, TXT, puis MSG. Les artefacts sont écrits **hors requête** dans `<fonds>/.apercu/` ; la
visionneuse ne fait que les servir.

```bash
# Préfabriquer/repréparer tous les aperçus du fonds (idempotent, borné)
php tools/miniatures.php

# Vérifier un .msg réel avec le convertisseur installé
python3 tools/apercu/msg-vers-eml.py message.msg /tmp/message.eml
```

Pour Outlook `.msg`, installer l'un des deux fournisseurs :

```bash
# Linux / macOS / Windows : Python
python3 -m pip install --user extract-msg
# ou Perl
cpanm Email::Outlook::Message   # fournit msgconvert
```

Sans convertisseur, l'aperçu affiche **« convertisseur .msg absent »** ; le fichier original reste
téléchargeable. Sur un poste sans root, les binaires peuvent être installés en espace utilisateur :
voir la section 8.

## 6. Instantanés et crash-test

```bash
# Prendre un instantané (bouton de l'écran ou tâche planifiée)
php tools/instantanes/prendre.php
# Relever les changements du disque (quoi/quand, qui si auditd est actif)
php tools/instantanes/relever.php
# Crash-test répétable : 30 % supprimés, 10 % écrasés, restauration SHA-256 vérifiée
php tools/recette/crash-test-instantanes.php --fichiers=200 --graine=42
```

Pour nommer l'auteur des changements hors application sous Linux (root requis) :

```bash
sudo auditctl -w /var/www/gedv2/storage/documents -p wa -k kged
echo '-w /var/www/gedv2/storage/documents -p wa -k kged' | sudo tee /etc/audit/rules.d/kged.rules
sudo augenrules --load
```

Sans cette règle, l'écran des instantanés affiche honnêtement « compte inconnu » : le quoi et le quand
restent toujours renseignés, le qui est alors la seule information manquante.

## 7. Mise à jour et sauvegarde

```bash
composer install --no-dev --optimize-autoloader
php tools/mettre-a-niveau.php
```

La mise à niveau applique les migrations en attente, vérifie l'équivalence des droits et repose la
veille. Aucune donnée utilisateur n'est supprimée : corbeille, versions et journal restent.

## 8. Installation sans root (poste de recette Linux)

Quand `sudo` n'est pas disponible, les mêmes binaires s'installent dans `~/.local` :

```bash
# Tesseract + langues (paquets Fedora extraits, sans root)
mkdir -p /tmp/tess && cd /tmp/tess
dnf download tesseract tesseract-langpack-fra tesseract-langpack-deu tesseract-langpack-ita
for r in *.rpm; do rpm2cpio "$r" | (cd /tmp/tess/root && cpio -idm); done
mkdir -p ~/.local/opt/tesseract ~/.local/share/tesseract/tessdata
cp /tmp/tess/root/usr/bin/tesseract ~/.local/opt/tesseract/
cp /tmp/tess/root/usr/share/tesseract/tessdata/*.traineddata ~/.local/share/tesseract/tessdata/
# ~/.local/bin/tesseract : wrapper qui exporte TESSDATA_PREFIX puis exec le binaire

# LibreOffice headless (paquets Fedora extraits)
mkdir -p /tmp/lo && cd /tmp/lo
dnf download --resolve libreoffice-writer libreoffice-calc libreoffice-impress
mkdir -p ~/.local/opt/libreoffice
for r in *.rpm; do rpm2cpio "$r" | (cd ~/.local/opt/libreoffice && cpio -idm); done
# ~/.local/bin/soffice : wrapper qui exporte LD_LIBRARY_PATH, URE_BOOTSTRAP et SAL_USE_VCLPLUGIN=svp
```

Sur cette machine de recette, les wrappers installés sont `~/.local/bin/tesseract` et
`~/.local/bin/soffice` ; `TESSERACT_BINAIRE` et `LIBREOFFICE_CHEMIN` les désignent explicitement.
PHP exige `pdo_mysql`, `mbstring`, `gd`, `intl`, `zip`, `curl` et `xml` : vérifier avec
`php -m` avant de lancer `composer install`.

## 9. Contrôle final (2 minutes)

```bash
php -v
php -m | grep -E 'pdo_mysql|mbstring|gd|intl|zip|curl|xml'
composer check-platform-reqs
php tools/installer.php gedv2 --migrer
curl -fsS http://127.0.0.1:8080/sante
php tools/verifier-niveaux.php
php tools/recette/crash-test-instantanes.php --fichiers=20 --graine=7 --json
```

Attendu : PHP sans erreur, dépendances « success », `/sante` avec `niveau_0` et `niveau_1`
**prêts** si les moteurs sont configurés, puis un JSON `"ok": true` pour le crash-test. Un rouge
nomme toujours sa cause ; aucun écran ne renvoie un 500 muet.

## 10. Installation neuve rejouée dans des conteneurs vierges

Le minimum annoncé est **PHP 8.4** (voir §1) et **MariaDB 10.11**. Pour prouver qu'une machine vierge
passe vraiment, sans dépendre de l'état du poste :

```bash
tools/installation-vierge.sh
```

Le script démarre MariaDB 10.11 et PHP 8.4 dans des conteneurs podman neufs (aucun volume, aucune base
réutilisée), construit une fois une image PHP 8.4 avec `pdo_mysql` si elle manque, puis rejoue :
installation complète (`tools/installer.php`, 39 tables, compte admin, droits RBAC), connexion HTTP
réelle (cookie de session et jeton CSRF), dépôt d'une pièce (`POST /deposer`) et vérification en base.
Sortie attendue :

```
INSTALLATION VIERGE : OK — PHP 8.4, MariaDB 10.11, 39 tables, 1 compte, 1 travail, connexion et dépôt réels.
```

Prérequis du poste qui lance le contrôle : `podman` et `curl`. Tout écart sort en code 1 avec un
message nommé, et les conteneurs sont retirés à la fin. La variable `KGED_PHP_IMAGE` permet de désigner
une image PHP 8.4 + `pdo_mysql` déjà construite (utile hors ligne).
