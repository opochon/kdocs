# Installateur de production K-GED — Ubuntu Server 24.04 LTS

`tools/installer/installer-ubuntu.sh` installe K-GED sur une VM Ubuntu Server 24.04 LTS pour une PME.
Le script est **idempotent** et **relançable** : une seconde exécution ne recrée ni la base, ni le
compte administrateur, ni les tâches planifiées, et ne réécrit pas un fichier dont le contenu n'a pas
changé. Il s'arrête au **premier échec** avec un message nommé et journalise tout dans
`/var/log/kged-install.log` (mode `0600`, **sans aucun mot de passe**).

Le dossier fait foi : le fonds documentaire reste dans `/srv/kged/fonds`, lisible sans l'application,
et la base MariaDB n'est qu'un index reconstructible.

## 1. Prérequis

- Ubuntu Server **24.04 LTS** (le script refuse toute autre version) ;
- accès `root` (`sudo`) ;
- accès réseau pendant l'installation : dépôts Ubuntu, PPA `ppa:ondrej/php` (PHP 8.4), Composer et
  PyMuPDF ; MariaDB 10.11 et Apache 2.4 viennent des dépôts Ubuntu ;
- un nom DNS ou une entrée `/etc/hosts` pour le domaine choisi (défaut : `kged.localhost`) ;
- pour le SMB : un partage `//serveur/partage` joignable et un compte de service ;
- pour l'annuaire : un serveur LDAP/AD joignable et un compte de service (facultatif) ;
- pour le SSO Windows (Kerberos/SPNEGO) : le domaine Active Directory (realm), le nom DNS de la GED
  (`--domaine`, qui forme le SPN `HTTP/<domaine>`) et un keytab du compte de service à déposer en
  `/etc/kged/kged.keytab` (**0600**, propriétaire `www-data`).

## 2. Commande et paramètres

```bash
sudo tools/installer/installer-ubuntu.sh [options]
```

| Paramètre | Défaut | Rôle |
|---|---|---|
| `--version=<version>` | `version` de `produit.json` | Nom du dossier déployé sous `/opt/kged/<version>`. |
| `--source=<dossier>` | racine du dépôt du script | Code source à déployer (doit contenir `composer.json`, `public/`, `src/`…). |
| `--source "nom=//serveur/partage"` | — | Dossier source documentaire CIFS, **répétable** : monté en lecture seule (`ro` par défaut) sous `/srv/kged/sources/<nom>` avec le compte de service SMB, déclaré dans `sources_dossiers` avec `lecture_seule=1`, indexé sur place (empreintes, métadonnées, texte) et surveillé hors GED par la pose automatique. Le nom ne contient que lettres/chiffres/`. _ -` ; les noms sont mis en minuscules pour le point de montage. |
| `--source-ecriture` | désactivé | Choix explicite et journalisé : monte les dossiers sources (`--source`) en écriture (`rw`) au lieu de la lecture seule `ro` par défaut. Exige au moins un `--source`. |
| `--domaine=<fqdn>` | `kged.localhost` | Nom public du serveur (vhost Apache, `APP_URL`, certificat local). |
| `--base=<kged_xxxx>` | `kged_prod` | Base MariaDB, forme obligatoire `kged_<nom>` en minuscules/chiffres/`_`. |
| `--admin=<courriel>` | `admin@<domaine>` | Compte administrateur initial (adresse de courriel obligatoire). |
| `--motdepasse=<secret>` | aléatoire, affiché une fois | Mot de passe initial (ou variable `KGED_ADMIN_PASSWORD`). |
| `--certificat=<fichier.pem>` | autorité locale générée | Certificat TLS fourni (chaîne PEM, peut contenir la clé). |
| `--cle=<fichier.key>` | — | Clé privée TLS si elle n'est pas dans le fichier du certificat. |
| `--http-clair` | désactivé | Sert aussi l'application en HTTP sur le port 80, sans redirection (accès de test sur réseau local de confiance ; HTTPS reste servi). Par défaut, le port 80 redirige en 301 vers HTTPS. |
| `--catalogue-url=<url>` | `https://karbonic.net/versions.json` | URL du catalogue de versions de mise à jour. |
| `--maj-mode=avertir\|auto` | `avertir` | Mode par défaut : bandeau + bouton (« avertir ») ou automatique la nuit dans la fenêtre. |
| `--maj-debut=HH:MM` | `02:00` | Début de la fenêtre automatique (heure Europe/Zurich). |
| `--maj-fin=HH:MM` | `05:00` | Fin de la fenêtre automatique (heure Europe/Zurich). |
| `--smb-partage=//serveur/partage` | — | Partage SMB à monter dans le dossier surveillé ou de réception. |
| `--smb-compte=<compte>` | — | Compte de service SMB (partage d'ingestion et dossiers sources ; ou variable `KGED_SMB_COMPTE`). |
| `--smb-secret=<secret>` | — | Mot de passe SMB (ou variable `KGED_SMB_SECRET`). |
| `--smb-point=<dossier>` | `/srv/kged/depot-surveille` | Point de montage (dossier surveillé `INGESTION_DOSSIER` ou dossier de réception). |
| `--smb-reception` | désactivé | Déclare le partage monté comme dossier de réception : les originaux restent dans le partage (copie seule, ni déplacement ni suppression) et le dossier n'est pas `INGESTION_DOSSIER`. Le partage est monté en lecture seule (`ro` lu dans `/proc/mounts`) et déclaré `lecture_seule=1` par défaut. |
| `--reception-ecriture` | désactivé | Choix explicite et journalisé : monte le partage de réception en écriture (`rw`) au lieu de la lecture seule `ro` par défaut. Exige `--smb-reception` et `--smb-partage`. |
| `--sauvegarde-destination=<dossier>` | `/srv/kged/sauvegardes` | Dossier local de sauvegarde (ou dossier de transit SFTP). |
| `--sauvegarde-smb=//serveur/partage` | — | Partage SMB/NAS de sauvegarde, monté sous `/srv/kged/sauvegardes-smb` avec le compte de service SMB (`--smb-compte`, `--smb-secret`). |
| `--sauvegarde-sftp-hote=<hote>` | — | Hôte SFTP ; active la destination SFTP avec `--sauvegarde-sftp-compte` et `--sauvegarde-sftp-cle`. |
| `--sauvegarde-sftp-port=<port>` | `22` | Port SFTP. |
| `--sauvegarde-sftp-compte=<compte>` | — | Compte SFTP. |
| `--sauvegarde-sftp-chemin=<dossier>` | `/` | Dossier distant SFTP. |
| `--sauvegarde-sftp-cle=<fichier>` | — | Clé privée SFTP, copiée en `0600` sous `/etc/kged/sauvegarde-sftp.key`. |
| `--ad` | désactivé | Active l'annuaire Active Directory / LDAP. |
| `--ad-domaine=exemple.lan` | — | Domaine AD : détecte les contrôleurs par DNS SRV `_ldap._tcp.dc._msdcs.<domaine>`, lit le rootDSE et propose LDAPS 636 puis StartTLS 389. Préremplit aussi serveur, base DN, port et TLS. |
| `--ad-compte=svc-ged@exemple.lan` | — | Compte de service de l'annuaire. Avec `--ad-domaine`, la détection puis le test de connexion réel sont lancés avant enregistrement. |
| `--ad-secret-fichier=<fichier>` | — | Lit le mot de passe du compte de service dans le fichier (première ligne ; `0600` conseillé). |
| `--ad-serveur=ldaps://hote:636` | — | Serveur LDAP/LDAPS explicite (facultatif si `--ad-domaine`). |
| `--ad-base-dn=DC=exemple,DC=lan` | — | Base DN explicite (facultatif si `--ad-domaine`). |
| `--ad-tls=ldaps\|starttls` | `ldaps` | Mode TLS de la connexion. |
| `--ad-certificat=0\|1` | `1` | Vérification du certificat du serveur LDAP. |
| `--ad-droits-max=0\|1` | `0` | Exige les droits maximaux du compte de service (contrôle `DroitsPartages`). |
| `--ad-correspondance=AD=GED` | — | Correspondance groupe AD → rôle ou groupe K-GED (répétable). |
| `--ia-url=http://hote:port/v1` | — | Serveur compatible OpenAI pour le classement (niveau 1, facultatif). |
| `--ia-modele=<modele>` | — | Modèle de classement (exige `--ia-url`). |
| `--ia-cle=<secret>` | — | Clé éventuelle du serveur de classement (ou variable `KGED_IA_CLE`). |
| `--ia-delai=<secondes>` | `180` | Délai maximal d'un appel de classement (adapté à un modèle local raisonneur). |
| `--ia-raisonnement=auto\|on\|off` | `auto` | `chat_template_kwargs.enable_thinking` du classement : `auto` laisse le serveur décider, `on` active le raisonnement, `off` le coupe. |
| `--ia-max-tokens=<jetons>` | `3000` | Jetons générés au plus par classement (raisonnement compris). |
| `--ocr-vision-url=http://hote:port/v1` | — | Serveur compatible OpenAI pour l'OCR vision (niveau 1, facultatif). |
| `--ocr-vision-modele=<modele>` | — | Modèle de vision (exige `--ocr-vision-url`). |
| `--ocr-vision-cle=<secret>` | — | Clé éventuelle du moteur de vision (ou variable `KGED_OCR_VISION_CLE`). |
| `--ocr-vision-delai=<secondes>` | `120` | Délai maximal d'un appel de vision. |
| `--ocr-vision-raisonnement=auto\|on\|off` | `off` | Raisonnement du moteur OCR : coupé par défaut (transcription fidèle, réponse dans `content`). |
| `--ocr-vision-max-tokens=<jetons>` | `2048` | Jetons générés au plus par page OCR. |
| `--help` | — | Affiche l'aide. |

Exemple minimal (autorité TLS locale, base `kged_prod`, compte `admin@kged.localhost`) :

```bash
sudo tools/installer/installer-ubuntu.sh --domaine=kged.localhost --admin=admin@kged.localhost
```

Exemple avec certificat fourni, SMB et Active Directory (mot de passe lu sur l'entrée standard) :

```bash
sudo KGED_SMB_SECRET='…' tools/installer/installer-ubuntu.sh \
  --domaine=ged.exemple.lan --admin=admin@exemple.lan \
  --certificat=/etc/ssl/certs/ged-fullchain.pem --cle=/etc/ssl/private/ged.key \
  --smb-partage=//nas01/ged-depot --smb-compte=svc-ged \
  --ad-domaine=exemple.lan --ad-compte=svc-ged@exemple.lan \
  --ad-correspondance=GG-GED-Comptabilite=administrateur
# Le mot de passe du compte de service est demandé sur le terminal (ou piped sur stdin).
```

Exemple avec deux dossiers sources CIFS (le même compte de service SMB les monte tous les deux) :

```bash
sudo KGED_SMB_COMPTE='svc-ged' KGED_SMB_SECRET='…' tools/installer/installer-ubuntu.sh \
  --domaine=ged.exemple.lan --admin=admin@exemple.lan \
  --source "entreprise=//nas01/entreprise" \
  --source "comptabilite=//nas01/comptabilite"
```

Les partages sont montés sous `/srv/kged/sources/entreprise` et `/srv/kged/sources/comptabilite`. Dans
l'application, ouvrez **Application › Stockage › Dossiers sources** puis déclarez chaque source avec
ce chemin monté, son mode (lecture seule ou lecture/écriture) et ses groupes autorisés : les chemins
restent ceux du disque, le dossier fait foi.

Variante non interactive avec un fichier `0600` (jamais `--ad-secret=…` en argument) :

```bash
sudo tools/installer/installer-ubuntu.sh --domaine=ged.exemple.lan --admin=admin@exemple.lan \
  --ad-domaine=exemple.lan --ad-compte=svc-ged@exemple.lan \
  --ad-secret-fichier=/root/ad-secret
```

Sans aucune option AD, aucun annuaire n'est activé : l'écran `Application › Sécurité et connexion`
(ou `Personnes et groupes › Annuaire`) effectue la détection DNS/rootDSE au premier accès et propose
les valeurs à enregistrer.

## 3. Ce que l'installateur fait

1. **Paquets** : Apache 2, PHP 8.4 FPM et les extensions requises par `composer.json` et les secteurs
   (`pdo_mysql`, `mbstring`, `xml`, `gd`, `intl`, `zip`, `curl`, `ldap`, `sodium`, `opcache`, `fileinfo`),
   MariaDB 10.11, `poppler-utils`, `ghostscript` (copies d'archivage PDF/A-2b), `tesseract-ocr` + `fra`/`deu`, LibreOffice sans interface
   (`libreoffice-core-nogui`, `writer-nogui`, `calc-nogui`, `impress-nogui`) pour l'aperçu Office,
   `cifs-utils`, `wireguard-tools`, `cron`, `libapache2-mod-auth-gssapi`, Python 3 et les outils de
   construction. PHP 8.4 est installé depuis `ppa:ondrej/php` (absent des dépôts Ubuntu 24.04).
2. **Moteur PDF** : environnement Python `/opt/kged/venv` avec PyMuPDF, référencé par `CMD4_PYTHON`.
3. **Composer** : `/opt/kged/composer.phar` (installateur officiel vérifié SHA-384), puis
   `composer install --no-dev --optimize-autoloader` dans le dossier de version.
4. **Base MariaDB** : base `kged_<nom>` (`utf8mb4_unicode_ci`) et utilisateur `kged` (connexions
   `127.0.0.1` et `localhost`) avec un mot de passe aléatoire. Le mot de passe n'est jamais affiché ni
   journalisé ; en cas de réexécution, le mot de passe existant est conservé.
5. **Configuration d'instance** : `/etc/kged/instance.env`, mode **0600**, propriétaire `www-data`,
   **hors du dossier public**. Il porte `DB_*`, les chemins `/srv/kged/…`, `SAUVEGARDE_*`, `CMD4_PYTHON`,
   `TESSERACT_*`, `LIBREOFFICE_CHEMIN`, `ANNUAIRE_CLE`… Le code déployé y accède par `GED_ENV` (pool
   PHP-FPM et tâches) et par un lien `.env` dans `/opt/kged/<version>/`, jamais dans `public/`.
6. **Code versionné** : copie du code (sans `vendor`, `var`, `.env`, `.git`) dans `/opt/kged/<version>`,
   puis lien atomique `/opt/kged/courant`. Les données ne sont jamais dans `/opt/kged`.
7. **HTTPS** : vhost Apache `kged` (port 443, PHP-FPM pool `kged`) et redirection 301 http → https.
   Si `--certificat` est fourni, il est installé sous `/etc/ssl/kged/serveur.crt` (clé en `0600`).
   Sinon une **autorité locale** est générée sous `/etc/ssl/kged/autorite-locale.crt` (à installer sur
   les postes pour supprimer l'avertissement de navigateur). Avec `--http-clair`, le port 80 sert
   directement l'application (sans redirection) en plus du HTTPS, pour un accès de test sur réseau
   local de confiance.
8. **Données** : `/srv/kged/fonds` (fonds documentaire), `/srv/kged/sauvegardes` (archives), plus
   `/srv/kged/{securite,instantanes,depot-separe,export-depot-fileserver,secours,travail,cache,mails}`.
   Tous appartiennent à `www-data` (mode `0750`).
9. **Sauvegarde nocturne** : `tools/sauvegarde.php --poser` est exécuté en tant que `www-data`, ce qui
   pose la tâche cron vérifiée (réveil horaire, sauvegarde à 02:00 heure Europe/Zurich) dans le crontab
   de `www-data`. La veille du dépôt fichier et les instantanés sont posés par l'installation/mise à
   niveau de l'application ; l'ingestion tourne toutes les 2 minutes (`# K-GED ingestion`) avec un
   budget de 900 s et jusqu'à 35 tours par passage, de quoi traiter un lot copieur complet avec un
   modèle local raisonneur.
   **Canal de mise à jour** : l'installateur ajoute `INSTANCE_ID` (aléatoire, stable), `CATALOGUE_URL`,
   `MISE_A_JOUR_MODE` (`avertir` par défaut), `MISE_A_JOUR_DEBUT`/`MISE_A_JOUR_FIN` et
   `MAJ_DOSSIER=/srv/kged/maj` dans `/etc/kged/instance.env`. Il pose le lanceur privilégié
   `/usr/local/sbin/kged-maj` (actions fixes, sudoers limité), une vérification quotidienne dans le
   crontab de `www-data`, la tâche `/etc/cron.d/kged-maj` (toutes les 15 min, active seulement en
   mode automatique dans la fenêtre) et la reprise au démarrage (`@reboot` dans
   `/etc/cron.d/kged-maj` et unité systemd `kged-maj-reprise.service` appelant
   `kged-maj reprendre`, plus un filet chaque minute `kged-maj reprendre --si-abandonnee`, silencieux
   tant que rien n'est abandonné, car le cron Debian/Ubuntu saute `@reboot` si `/run/crond.reboot` a survécu). Chaque étape d'une mise à jour est journalisée atomiquement avant
   d'être exécutée ; la migration passe avant la bascule du lien. Un arrêt brutal est détecté et
   réparé au démarrage ou au début de tout appel de l'outil. La mise à jour se déclenche depuis
   Administration › Application (bandeau « nouvelle version disponible », bouton « Mettre à jour »)
   ou par `tools/mise-a-jour.php verifier|telecharger|appliquer|revenir|auto|reprendre`.
   `revenir` refuse si des écritures ont eu lieu depuis la dernière mise à jour réussie, sauf
   option explicite `--sauvegarder` (sauvegarde d'abord l'état présent).
10. **SMB et dossiers sources (facultatif)** : identifiants dans `/etc/kged/smb-credentials`
    (**0600**, `root:root`, jamais journalisé), entrée idempotente dans `/etc/fstab` (sauvegarde
    initiale dans `/etc/fstab.kged-avant`), montage immédiat.
    - `--smb-partage=//serveur/partage` monte le dossier d'ingestion surveillé sur `--smb-point`
      (défaut `/srv/kged/depot-surveille`) et pose `INGESTION_DOSSIER=<point de montage>` (les
      fichiers pris sont déplacés dans la zone de travail). Avec `--smb-reception`, il est déclaré
      dans `.ged/depot-sources.json` comme dossier de réception (`reception=true`) et
      `INGESTION_DOSSIER` n'est pas posé : les originaux restent dans le partage, la GED en copie
      une pièce stable. Le partage de réception est monté `ro` **par défaut** et déclaré
      `lecture_seule=1` ; seul `--reception-ecriture` (choix explicite, journalisé) le monte `rw` ;
    - chaque `--source "nom=//serveur/partage"` (répétable) est monté sous
      `/srv/kged/sources/<nom minuscule>` avec les mêmes identifiants ; une entrée idempotente
      `# kged-source-<nom>` posée dans `/etc/fstab` porte `ro` **par défaut** (option
      `--source-ecriture` pour `rw`, choix explicite journalisé), le point de montage appartient à
      `www-data` (`0750`), puis le montage est effectué immédiatement. La source est déclarée
      `lecture_seule=1` dans la GED par défaut. Les dossiers sources ne remplacent pas
      `INGESTION_DOSSIER` ; ils se déclarent ensuite dans **Application › Stockage › Dossiers
      sources** (nom affiché, chemin monté, lecture seule, groupes AD/GED).
    Tous les montages utilisent `nofail,_netdev,iocharset=utf8`, `uid=www-data,gid=www-data`.
    Le mode de montage **réel** est relu dans `/proc/mounts` par l'installateur (journal) et par
    l'écran **Santé des sources** ; si une source déclarée en lecture seule est montée `rw`, les
    tâches et les routes d'indexation/ingestion refusent de démarrer et la santé le signale. Si
    `/proc/1/mounts` et `/proc/mounts` sont illisibles, la garde refuse (cause nommée dans la santé).
11. **IA locale compatible OpenAI (facultatif, niveau 1)** : `--ia-url`/`--ia-modele`
    écrivent `IA_URL`, `IA_MODELE`, `IA_CLE` (si fournie), `IA_DELAI` (180 s par défaut, adapté à
    un modèle local raisonneur), `IA_RAISONNEMENT` (`auto` par défaut) et `IA_MAX_TOKENS` (3000 par
    défaut) dans `/etc/kged/instance.env` ; `--ocr-vision-url`/`--ocr-vision-modele` font de même
    pour `OCR_VISION_URL`, `OCR_VISION_MODELE`, `OCR_VISION_CLE`, `OCR_VISION_DELAI_S`,
    `OCR_VISION_RAISONNEMENT` (`off` par défaut) et `OCR_VISION_MAX_TOKENS` (2048 par défaut).
    Sans ces options, aucun appel réseau n'est fait : les règles seules proposent les pièces.
    Cascade décidée (F8, GMKtec) : texte natif du PDF → Tesseract → LightOnOCR-2-1B uniquement si
    la qualité du texte est insuffisante (`OCR_QUALITE_MIN_CARACTERES=20`,
    `OCR_QUALITE_RATIO_MOTS=0.65`, `OCR_QUALITE_RATIO_LIGNES_UNIQUES=0.65`, réglables dans
    `/etc/kged/instance.env`) → classement Gemma 26B sans raisonnement. Les deux URL se posent
    d'un coup :
    ```bash
    sudo tools/installer/installer-ubuntu.sh --domaine=<fqdn> --admin=<courriel> \
      --ia-url=http://127.0.0.1:8091/v1 --ia-modele=kged-classement \
      --ia-delai=180 --ia-raisonnement=off --ia-max-tokens=3000 \
      --ocr-vision-url=http://127.0.0.1:8095/v1 --ocr-vision-modele=kged-ocr2 \
      --ocr-vision-delai=120 --ocr-vision-raisonnement=off --ocr-vision-max-tokens=2048
    ```
12. **Active Directory / LDAP (facultatif)** : réutilise le connecteur existant `src/Annuaire`
    (`Annuaire`, `Configuration`, `DetecteurAd`, `DroitsPartages`, chiffrement par `CoffreSecrets`) via
    `tools/installer/configurer-ad.php`. Avec `--ad-domaine`, les contrôleurs sont découverts par DNS
    SRV puis le rootDSE (`defaultNamingContext`, `dnsHostName`, `supportedLDAPVersion`) est lu en
    essayant LDAPS 636 puis StartTLS 389 ; les valeurs détectées préremplissent la configuration et
    un test de connexion réel (bind du compte de service + recherche) est exécuté avant enregistrement.
    Le mot de passe est lu sur l'entrée standard ou via `--ad-secret-fichier`, jamais en argument de
    ligne de commande ; il est chiffré avec une clé hors base (`ANNUAIRE_CLE` dans
    `/etc/kged/instance.env` 0600, ou fichier local 0600 hors public) et n'est jamais réaffiché ni
    journalisé. Une correspondance peut viser un groupe ou un rôle GED. Sans paramètres AD, aucun
    annuaire n'est activé ; l'écran web effectue la détection au premier accès.
    Avec `--ad`, l'installateur prépare aussi le **SSO Windows** (voir section 3 bis) : paquet
    `libapache2-mod-auth-gssapi`, module Apache `auth_gssapi`, `krb5.conf` détecté depuis le domaine
    (`--ad-base-dn` ou `krb5.conf`/`smb.conf` existant), Location Apache `/connexion/sso`, et
    vérification du mode **0600** du keytab `/etc/kged/kged.keytab`.
13. **Compte administrateur initial** : créé par `tools/installer.php` sur base neuve. Le mot de passe
    est aléatoire (20 caractères hexadécimaux) s'il n'est pas fourni ; il est affiché **une seule fois**
    sur la console et n'est jamais écrit dans le journal. Si une exécution précédente a posé le schéma
    sans créer le compte, la relance le crée via `tools/installer/creer-admin.php` sans écraser de compte.
14. **Contrôle final** :
    - `GET https://<domaine>/sante` → HTTP 200, JSON `app=gedv2`, aucun niveau `indisponible` ;
    - redirection `http://` → `https://` en 301/302/308 (ou `GET http://<domaine>/sante` → HTTP 200
      avec `--http-clair`) ;
    - `/etc/kged/instance.env` en `0600` et absence de `.env` dans `public/` ;
    - dépôt d'une pièce de test dans le fonds, relecture depuis le disque, puis mise à la **corbeille**
      (aucune suppression : la pièce reste sous `.corbeille/`) via `tools/installer/controler.php piece` ;
    - sauvegarde réelle (`tools/sauvegarde.php`), puis extraction et vérification SHA-256 du manifeste
      par `tools/installer/controler.php sauvegarde <archive>` ;
    - planification de sauvegarde posée, binaires `mariadb-dump`/`mariadb` présents, lignes cron
      veille/sauvegarde/ingestion présentes ;
    - avec `--ad` : module Apache `auth_gssapi` chargé, `krb5.conf` avec `default_realm`, keytab
      `/etc/kged/kged.keytab` en `0600` s'il est présent (sinon la commande à suivre est rappelée) ;
    - récapitulatif final (URL, compte admin, chemins, base, TLS, annuaire, SSO, SMB).

## 3 bis. Active Directory : SSO Windows (Kerberos/SPNEGO) et repli hors ligne

Avec `--ad`, les utilisateurs AD se connectent avec leur compte Windows :

- **Bind LDAP** : la GED cherche l'utilisateur avec le compte de service (LDAPS ou StartTLS), puis
  fait le bind de l'utilisateur ; un compte désactivé (`userAccountControl` bit 2) est refusé même
  avec le bon mot de passe. Les groupes AD (imbriqués compris, règle `LDAP_MATCHING_RULE_IN_CHAIN`)
  donnent les rôles et les accès aux dossiers/sources par la table de correspondance de l'écran
  Administration › Personnes et groupes › Annuaire.
- **SSO depuis la session Windows** : Apache `mod_auth_gssapi` protège la seule Location
  `/connexion/sso` (paquet `libapache2-mod-auth-gssapi`).
  - keytab du compte de service : `/etc/kged/kged.keytab`, mode **0600**, propriétaire `www-data` ;
  - SPN attendu : `HTTP/<domaine>` où `<domaine>` est le nom DNS de la GED (`--domaine`, ex.
    `ged.exemple.lan`), et non le nom du contrôleur de domaine ;
  - `krb5.conf` : realm détecté depuis `--ad-base-dn` (ou `default_realm` déjà présent, ou
    `realm` de `smb.conf`) ; KDC renseigné depuis l'hôte de `--ad-serveur` ;
  - `GssapiBasicAuth Off` et `GssapiNegotiateOnce On` : aucun dialogue mot de passe navigateur. Si le
    navigateur n'offre pas de ticket, la sonde `/connexion/sso` reçoit un 401 qu'elle ignore : la page
    reste sur le formulaire de connexion, sans erreur ;
  - la GED ne fait confiance à `REMOTE_USER` que si Apache a posé en plus la variable serveur
    `GED_SSO_MODULE=auth_gssapi` dans cette Location ; un en-tête HTTP `REMOTE_USER` (qui devient
    `HTTP_REMOTE_USER`) est ignoré et journalisé comme refus.
- **Deux commandes à passer côté AD (Windows), une seule fois**, sur le contrôleur de domaine, avec
  un compte disposant des droits de modification du compte de service (ex. `svc-ged` dans le domaine
  `EXEMPLE.LAN`, pour une GED publiée sous `https://ged.exemple.lan`) :

  ```bat
  setspn -A HTTP/ged.exemple.lan svc-ged
  ktpass -princ HTTP/ged.exemple.lan@EXEMPLE.LAN -mapuser EXEMPLE\svc-ged -crypto AES256-SHA1 -ptype KRB5_NT_PRINCIPAL -pass * -out kged.keytab
  ```

  `-pass *` demande le mot de passe du compte de service (il devient celui du compte : gardez-le
  identique au secret `--ad-secret`/`KGED_AD_SECRET`, ou mettez-le à jour dans l'écran Annuaire).
  Copier ensuite `kged.keytab` sur la VM GED dans `/etc/kged/kged.keytab`, puis :

  ```bash
  sudo chown www-data:www-data /etc/kged/kged.keytab
  sudo chmod 0600 /etc/kged/kged.keytab
  ```

  Le SPN doit correspondre EXACTEMENT au nom utilisé dans l'URL du navigateur (pas d'alias/CNAME
  non déclaré). Vérification utile sur un poste Windows joint au domaine : `klist` puis
  `kvno HTTP/ged.exemple.lan`.
- **Repli si l'AD est injoignable** : chaque connexion AD par mot de passe réussie met à jour un
  vérificateur local **argon2id** (`comptes.repli_empreinte`, instant `repli_maj_le`, derniers groupes
  AD dans `repli_groupes`). Si l'annuaire ne répond plus, ces utilisateurs déjà connus peuvent encore
  se connecter pendant la durée réglée dans l'écran Annuaire (« Repli hors ligne — validité du
  vérificateur local », **14 jours par défaut**, 90 jours maximum) ; leurs derniers groupes connus
  restent actifs et l'écran de connexion affiche « Annuaire indisponible, connexion en mode secours ».
  Les comptes locaux GED (administrateur de secours, comptes hors AD) restent utilisables en
  parallèle. Dès que l'AD répond, un compte désactivé dans l'AD est refusé : aucun repli n'est
  appliqué quand l'annuaire a répondu. Toute connexion en mode secours est journalisée
  (`connexion_secours`) et aucun mot de passe n'est jamais journalisé.

## 4. Mise à jour et retour arrière

Une mise à jour se fait en lançant l'installateur du **nouveau code** (version différente lue dans
`produit.json`, ou `--version=<nouvelle version>`) avec les mêmes paramètres principaux :

```bash
sudo tools/installer/installer-ubuntu.sh --domaine=… --base=… --admin=…
```

Déroulé :

1. nouvelle copie dans `/opt/kged/<nouvelle-version>` + `composer install` ;
2. bascule atomique de `/opt/kged/courant` vers la nouvelle version ;
3. rechargement de PHP-FPM et d'Apache, puis contrôle `/sante` ;
4. si `/sante` échoue : **retour immédiat** du lien `/opt/kged/courant` vers la version précédente,
   rechargement et vérification que `/sante` répond à nouveau ; code de sortie non nul et cause nommée ;
5. si `/sante` réussit : `tools/mettre-a-niveau.php` (migrations + droits RBAC, idempotent), puis
   nouveau contrôle `/sante` (retour arrière du code si échec) ;
6. les tâches planifiées sont reposées pour pointer sur le nouveau code.

**Le retour arrière ne touche que le CODE** : la base, le fonds, les sauvegardes, les versions et le
journal ne sont jamais restaurés ni supprimés par l'installateur. La version précédente reste sous
`/opt/kged/<version>` (aucune suppression) et peut être remise en service.

## 5. Désinstallation

```bash
sudo tools/installer/desinstaller.sh --confirmer
```

Retire les tâches cron K-GED de `www-data`, le site Apache `kged`, le pool PHP-FPM `kged`, arrête Apache
et PHP-FPM, et supprime le code `/opt/kged`. **Ne touche jamais** à `/srv/kged` (fonds, sauvegardes,
versions, instantanés, sécurité), **ni à la base MariaDB** (aucune table ni ligne supprimée), ni à
`/etc/kged/instance.env` et `/etc/ssl/kged`, conservés pour permettre une réinstallation. Le script le
dit explicitement dans sa sortie et dans `/var/log/kged-desinstallation.log`.

## 6. Journal et diagnostic

- `/var/log/kged-install.log` : journal horodaté de l'installateur (mode `0600`, lignes de mot de passe
  masquées) ;
- `/var/log/apache2/kged-error.log` et `kged-access.log` : journaux du vhost ;
- `/var/log/kged-desinstallation.log` : journal de la désinstallation ;
- `GED_ENV=/etc/kged/instance.env php /opt/kged/courant/tools/sauvegarde.php --etat` : état de la
  planification et des binaires de sauvegarde ;
- `GED_ENV=/etc/kged/instance.env php /opt/kged/courant/tools/tache.php veille --etat` : état de la veille.

## 7. Test reproductible en conteneur

`tools/installer/tester-ubuntu.sh` rejoue l'installation réelle dans un conteneur Podman
`ubuntu:24.04` (sans systemd : les services sont démarrés par l'installateur via les scripts d'init) :

```bash
tools/installer/tester-ubuntu.sh
```

Le scénario vérifie : installation complète, seconde exécution (idempotence), mise à jour simulée avec
`/sante` en échec puis retour arrière du lien vérifié et `/sante` rétabli, et désinstallation
(`/srv/kged` et la base intacts). Le conteneur et les fichiers temporaires sont retirés à la fin
(sauf `KGED_TEST_GARDER=1`).
