# Diffusion K-GED — point d'accès karbonic.net (notice de déploiement)

Ce dossier contient le point d'accès PHP **autonome** (aucun Composer, aucun framework) destiné à
l'hébergement mutualisé Infomaniak de `karbonic.net`. **Rien n'a été déployé sur karbonic.net par
ce lot** : les fichiers sont livrés ici, la mise en ligne est un geste d'exploitation.

## Fichiers livrés

| Fichier | Rôle |
|---|---|
| `index.php` | Sert `GET /versions.json` et `GET /archives/<fichier>` ; journalise chaque vérification et chaque téléchargement. |
| `admin.php` | Page d'administration protégée listant les instances connues et leurs versions. |
| `lib.php` | Fonctions communes (configuration hors racine web, journalisation minimale). |
| `.htaccess` | Réécritures Apache (`/versions.json`, `/archives/…`) et interdit `config.php`/`lib.php`. |
| `config.example.php` | Modèle de configuration à copier **hors racine web**. |
| `cle-publique.pub` | Clé publique Ed25519 livrée dans le dépôt (32 octets Base64, en-tête `kged-ed25519-v1`). |

## Ce qui se journalise (et rien d'autre)

Une ligne JSON par requête dans le fichier désigné par `journal` (obligatoirement **hors racine
web** ; le code refuse une configuration qui le placerait dans la racine web) :

```json
{"date":"2026-12-16T21:00:00Z","instance":"kged-…","version_depart":"0.7.0-rc2","version_demandee":"0.7.0-rc3","evenement":"verification"}
```

- `evenement` vaut `verification` ou `telechargement` ;
- **aucune** adresse IP, aucun agent utilisateur, aucun chemin de requête, aucune donnée client ;
- les valeurs sont bornées à 80 caractères et purgées des caractères de contrôle.

## Préparation de la clé de signature (côté Karbonic uniquement)

La clé privée ne doit **jamais** entrer dans le dépôt Git ni dans la racine web. Emplacement par
défaut de `tools/publier-version.php` : `/root/.kged-signature/cle.sec`, droits **600**.

Si le couple de clés doit être régénéré (la clé publique correspondante doit alors remplacer
`distribution/karbonic/cle-publique.pub` dans le dépôt et dans les archives publiées) :

```bash
sudo install -d -m 700 /root/.kged-signature
php -r '
  $kp = sodium_crypto_sign_keypair();
  $pk = sodium_crypto_sign_publickey($kp);
  $sk = sodium_crypto_sign_secretkey($kp);
  file_put_contents("/root/.kged-signature/cle.sec", "kged-ed25519-v1\n".base64_encode($sk)."\n");
  chmod("/root/.kged-signature/cle.sec", 0600);
  file_put_contents("distribution/karbonic/cle-publique.pub", "kged-ed25519-v1\n".base64_encode($pk)."\n");
'
```

## Publication d'une version

Depuis le dépôt K-GED, sur la machine de publication (pas sur la racine web) :

```bash
php tools/publier-version.php \
  --sortie=/chemin/vers/karbonic/donnees \
  --notes="Corrections et migration …"
```

Le dossier `--sortie` reçoit `versions.json` et `archives/kged-<version>.tar.gz`. L'archive est
**reproductible** (entrées triées, mtime 0, uid/gid 0, gzip sans date) et contient le code utile
avec le `vendor` de production (`composer install --no-dev --optimize-autoloader`), sans `.git`,
sans tests, sans `var`, sans `.env`. La clé privée par défaut est `/root/.kged-signature/cle.sec`
(droits 600 exigés) ; `--cle-privee=<chemin>` permet de la désigner ailleurs. Le catalogue porte
pour chaque version : `version`, `date`, `empreinte` (SHA-256), `signature` (Ed25519 détachée sur
la charge canonique dont l'en-tête est **`kged-ed25519-v1`** :
`kged-ed25519-v1\n<version>\n<sha256>\n`), `archive`, `migrations`, `notes`, `version_minimale`.
Aucune autre valeur d'en-tête n'est signée ni acceptée par le client (`Signature::EN_TETE`).

## Déploiement sur Infomaniak (karbonic.net)

1. Créer un dossier **hors racine web** pour les données et le journal, par exemple
   `/home/<compte>/karbonic-donnees/` (contenant `versions.json` et `archives/`) et
   `/home/<compte>/karbonic-journal/diffusion.jsonl`. Le dossier des données doit être lisible par
   PHP, le dossier du journal inscriptible par PHP.
2. Copier le contenu de `distribution/karbonic/` (sans `config.example.php`) dans la racine web
   du site, par exemple `.../karbonic.net/`.
3. Copier `config.example.php` vers un emplacement **hors racine web**, par exemple
   `/home/<compte>/karbonic-config.php`, puis y renseigner :
   - `donnees` : chemin absolu du dossier de publication (`versions.json` + `archives/`) ;
   - `journal` : chemin absolu du journal JSONL, hors racine web ;
   - `admin_mot_de_passe_hash` : produire avec
     `php -r 'echo password_hash("votre-mot-de-passe", PASSWORD_DEFAULT), "\n";'`.
4. Déclarer `KGED_KARBONIC_CONFIG=/home/<compte>/karbonic-config.php` dans l'environnement PHP
   (panneau Infomaniak) ou placer le fichier en `../config-karbonic.php` par rapport à la racine
   web (le code le cherche à cet endroit).
5. Vérifier que `mod_rewrite` est actif (le `.htaccess` fait pointer `/versions.json` et
   `/archives/<fichier>` vers `index.php`). En cas de doute, l'appel direct
   `index.php?action=catalogue` et `index.php?action=archive&fichier=…` reste fonctionnel.
6. Mettre en ligne `versions.json` et `archives/` dans le dossier `donnees`, puis tester :
   ```bash
   curl -fsS -H "Authorization: Bearer $CLE" "https://karbonic.net/versions.json?instance=test&version=0.7.0-rc2"
   curl -fsS -H "Authorization: Bearer $CLE" "https://karbonic.net/archives/kged-0.7.0-rc3.tar.gz?instance=test&version=0.7.0-rc2&cible=0.7.0-rc3" -o /tmp/archive.tar.gz
   curl -fsS -c /tmp/cookies -d 'mot_de_passe=…' https://karbonic.net/admin.php
   ```
7. Le journal doit contenir exactement une ligne par appel ci-dessus (vérification puis
   téléchargement) avec `date`, `instance`, `version_depart`, `version_demandee`, `evenement` et `client` (libellé de la clé, jamais la clé).

## Sécurité

- Aucun mot de passe par défaut : sans `admin_mot_de_passe_hash`, `admin.php` répond 503.
- La session d'administration utilise un cookie `HttpOnly`, `SameSite=Lax` et `Secure` en HTTPS.
- `admin.php` n'affiche aucune donnée d'instance avant authentification.
- Les archives sont servies par leur seul nom de fichier validé (`[A-Za-z0-9._-]+\.tar\.gz`),
  jamais par un chemin arbitraire.
- La clé privée de signature reste sur la machine de publication ; elle n'est ni dans le dépôt,
  ni dans l'archive, ni sur karbonic.net.

## Clés d'accès par client

Catalogue et archives exigent `Authorization: Bearer <clé>` : sans clé valide, réponse 401 uniforme
(rien sur les versions publiées). Une clé par client, hachée (`password_hash`) dans `cles` de la
configuration hors racine web (`'libellé' => 'hachage'`).

- Créer une clé : `php distribution/karbonic/nouvelle-cle.php waelti` imprime la clé (à remettre une
  seule fois au client) et la ligne à coller dans `cles`. Révoquer = retirer la ligne.
- Côté client : fichier 0600 `/etc/kged/catalogue.cle`, installé par
  `installer-ubuntu.sh --catalogue-cle-fichier=<fichier>` (réglage `MAJ_CATALOGUE_CLE_FICHIER` pour un autre chemin).
- Le journal porte le libellé du client ; `admin.php` compte les téléchargements par client et par version.

## Parc et version poussée

- **Inventaire** : à chaque vérification (toutes les 15 min) l'instance envoie, avec sa clé, son identifiant, le libellé client
  (`CLIENT_LIBELLE` dans `instance.env`), son nom d'hôte, sa version, la précédente et le dernier résultat de mise à jour
  (ok / échec / annulée + étape). Aucune donnée documentaire. État dans `parc.json` à côté du journal (hors racine web).
- **admin.php « Parc »** : une ligne par instance, filtre par client, historique des versions (clic sur l'instance),
  « en retard » si l'instance n'a pas été vue depuis 48 h.
- **Pousser** : dans admin.php, fixer une version cible pour une instance ou un client, en « fenêtre de nuit » ou « dès la
  prochaine vérification » ; version vide = retirer. Refusée si la version est absente du catalogue ou si sa signature
  Ed25519 ne se vérifie pas (clé `cle_publique` de la config, défaut `cle-publique.pub`). Les décisions sont gardées dans
  `cibles.json` (historique, rien n'est effacé). Le portail ne se connecte jamais à l'instance : elle lit la cible dans la
  réponse du catalogue (`poussee`) et l'applique avec le mécanisme habituel ; l'archive reste contrôlée (empreinte + signature).
- **Tirer** : écran Application > Mise à jour (« Vérifier », « Mettre à jour »), ou `kged-maj verifier` / `kged-maj appliquer`.
