# Sécurité — modèle de menace, réglages client, contrôles

Document de référence pour l'audit de la RC. Il décrit ce que le produit protège, contre qui, et
comment le vérifier. Les règles de travail générales sont dans `AGENTS.md` ; les commandes
d'installation dans `docs/INSTALL.md`.

## 1. Ce qui est protégé

| Actif | Emplacement | Perte/divulgation |
|---|---|---|
| Documents et métadonnées | fonds documentaire (`STORAGE_ROOT`), `.meta.json` | fuite de données du client, perte irréversible |
| Versions, corbeille, PDF/A, aperçus | sous-dossiers techniques du fonds | perte d'historique ou de pièce |
| Journal d'audit et instantanés | `SECURITE_DOSSIER`, `INSTANTANES_ROOT` (hors fonds) | effacement de la trace « qui/quand » |
| Sessions, jetons CSRF, codes TOTP | `SECURITE_DOSSIER`, base | usurpation d'identité |
| Jetons d'application et d'appareil | base, secrets hachés ou chiffrés | accès API non autorisé |
| Secrets d'instance (SMTP, OAuth, clés IA) | `.env`, base chiffrée pour les sauvegardes | connexions sortantes détournées |

Le principe est **refus par défaut** : une route absente du registre des permissions est refusée,
et une pièce n'est servie qu'après vérification du droit de lecture sur son dossier.

## 2. Modèle de menace (court)

| Menace | Réponse du produit |
|---|---|
| Client anonyme sur Internet | aucune route métier sans session ; routes publiques limitées à `/connexion`, `/sante`, partage externe à jeton et API à jeton Bearer |
| Compte authentifié à faibles droits | garde centrale : permission déclarée par route + ACL du dossier le plus précis ; refus 403 nommé et journalisé |
| Vol de session (smartphone perdu) | cookie `HttpOnly; SameSite=Lax`, `Secure` en HTTPS, session côté serveur avec expiration, révocation des appareils |
| Fixation de session | identifiant régénéré à la connexion ; un identifiant fourni par le client n'est jamais adopté |
| Rejeu d'un formulaire | CSRF à usage unique (double soumission + en-tête), consommé avant le métier ; le rejeu rend « déjà utilisé » |
| Force brute sur la connexion | frein progressif par identifiant (5 essais puis attente exponentielle, plafonnée) ; TOTP disponible par compte |
| XSS | échappement Twig, CSP à nonce, `X-Content-Type-Options: nosniff`, aucun script inline sans nonce |
| Injection SQL | requêtes préparées / constructeur de requêtes ; aucune concaténation de saisie |
| Traversée de chemin, chemin absolu, `file://` | résolution confinée au fonds, refus des URI de fichier, testé sur aperçu/fichier/miniature |
| Redirection ouverte via `Host` | hôte validé avant d'être recopié ; redirection HTTPS limitée à un nom d'hôte ou une IPv4 |
| Écoute passive sur réseau public | HTTPS imposé derrière le proxy, HSTS, cookie `Secure` ; redirection http→https en 308 |
| Fichier déposé malveillant | dépôt confiné au dossier d'ingestion, nom de fichier assaini, aucun exécutable servi depuis le fonds |
| Fuite par une réponse d'erreur | 404/403/4xx/5xx nommés (étape, cause, référence), jamais une trace PHP brute |
| Effacement par un utilisateur | corbeille, versions, journal en ajout seul ; la purge est un geste explicite d'administrateur |
| Dépendance compromise | `composer audit` et `npm audit` vides, licences inventoriées, aucune GPL |

Hors périmètre de cette version : antivirus des fichiers déposés, pare-feu applicatif (WAF),
chiffrement du disque du serveur, MCP (aucune route MCP n'existe encore ; toute route future sera
soumise au test d'énumération ci-dessous).

## 3. Réglages pour une installation client

### 3.1 Production

```dotenv
APP_ENV=prod
APP_URL=https://ged.exemple-client.test
APP_URL_PUBLIQUE=https://ged.exemple-client.test
DROITS_MOTEUR=rbac
SECURITE_DOSSIER=/var/lib/k-ged/securite
INSTANTANES_ROOT=/var/lib/k-ged/instantanes
STORAGE_ROOT=/var/lib/k-ged/documents
SECURITE_FORCER_HTTPS=0
```

- `APP_ENV=prod` coupe l'affichage des détails d'erreur ; la référence reste rendue et journalisée.
- `SECURITE_DOSSIER` et `INSTANTANES_ROOT` doivent être **hors** du fonds et **hors** de la racine
  web, sur un volume sauvegardé.
- `STORAGE_ROOT` ne doit jamais être servi directement par le serveur web : seul `public/` est la
  racine du site.
- `SECURITE_FORCER_HTTPS=1` si l'application est exposée directement en HTTP. Derrière un proxy TLS,
  laisser `0` : le proxy annonce `X-Forwarded-Proto: http` et l'application redirige en 308.

### 3.2 Proxy HTTPS (accès smartphone à distance)

Le proxy **doit écraser** l'en-tête `X-Forwarded-Proto` envoyé par le client, jamais le laisser
passer tel quel :

```nginx
proxy_set_header X-Forwarded-Proto $scheme;
proxy_set_header Host $host;
proxy_set_header X-Real-IP $remote_addr;
```

Comportement garanti par le middleware `Ged\Securite\Transport` :

| Requête reçue | Réponse |
|---|---|
| `X-Forwarded-Proto: http` | redirection 308 vers la même URL en `https`, avant toute lecture de session |
| `X-Forwarded-Proto: https` ou TLS direct | réponse normale + `Strict-Transport-Security: max-age=31536000` |
| Aucun en-tête (instance locale) | réponse normale, sans HSTS (le poste de bureau reste utilisable en HTTP) |
| `Host` absent ou invalide | 400 nommé, aucune redirection (pas de redirection ouverte) |

Les cookies de session et de CSRF sont émis avec `HttpOnly; SameSite=Lax`, et avec `Secure` dès que
la requête est en HTTPS (TLS direct ou annoncé par le proxy).

### 3.3 Comptes et droits

- Poser les droits RBAC avec le compte administrateur après l'installation (voir `docs/INSTALL.md`) :
  sans cette étape, une installation neuve refuse les gestes attendus.
- Un compte ne porte qu'un rôle ; les permissions effectives se lisent dans
  `Administration › Personnes et groupes › Matrice`.
- Activer TOTP pour les comptes administrateurs (Profil). Les codes de secours ne sont affichés
  qu'une fois.
- Révoquer les appareils reliés perdus depuis `Réglages › Appareils reliés`.

### 3.4 Serveur

- PHP : `display_errors=Off`, `log_errors=On`, `expose_php=Off`, OPcache actif.
- Base : compte dédié au moindre privilège sur la seule base de la GED.
- Sauvegardes : `SAUVEGARDE_CLE` renseignée pour que les secrets du `.env` soient chiffrés dans
  l'archive ; destination hors du serveur ou sur un support distinct.
- Journaux serveur : conserver les lignes `[GEDv2 <référence>]` ; la référence affichée à
  l'utilisateur permet de retrouver l'erreur sans exposer la trace.

## 4. Ce qui est testé (et par quoi)

| Contrôle | Test / commande | Ce que l'échec signifie |
|---|---|---|
| Toute route enregistrée a une permission déclarée, et réciproquement | `vendor/bin/phpunit tests/php/Securite/EnumerationRoutesTest.php` | une fonctionnalité est devenue publique par oubli, ou une permission est morte |
| Toute mutation de session passe par le CSRF à usage unique | sonde + `EnumerationRoutesTest` | un formulaire peut être rejoué ou déclenché depuis un autre site |
| Aucune route ne rend un 500 muet | `EnumerationRoutesTest` | une erreur serveur n'est pas traçable par l'utilisateur |
| En-têtes de sécurité, CSP à nonce, cookies | `tests/php/Securite/SondeSecuriteTest.php` | une réponse peut exécuter un script ou fuiter un cookie |
| HTTPS, redirection proxy, HSTS | `tests/php/Securite/TransportTest.php` | un smartphone peut envoyer un mot de passe en clair |
| Cookie `Secure` après rotation CSRF | `SondeSecuriteTest` | un jeton rejoué peut partir en clair sur un réseau public |
| Sessions, fixation, CSRF, frein aux essais, journal en ajout seul | `vendor/bin/phpunit tests/php/Securite` | une des protections de base régresse |
| TOTP (RFC 6238, vecteurs) | `vendor/bin/phpunit --filter ApiQuatreTotpTest` | la double authentification ne vérifie plus les codes |
| Traversée de chemin, injections SQL/XSS, partage à jeton, API, upload | `php tools/banc/sonde-securite.php` | un contournement HTTP est accepté |
| Dépendances sans avis de sécurité | `php tools/composer.phar audit` et `npm audit --omit=dev` | une dépendance connue vulnérable est livrée |
| Licences sans GPL | `php tools/banc/licences.php --verifier` (testé par `LicencesTest`) | une dépendance incompatible est intégrée |

Contrôle complet avant livraison :

```sh
php -d memory_limit=4G vendor/bin/phpstan analyse --no-progress
php -d memory_limit=4G vendor/bin/phpunit tests/php/Securite
php tools/banc/sonde-securite.php --base=http://127.0.0.1:8080
php tools/composer.phar audit --no-interaction
npm audit --omit=dev --audit-level=low
php tools/banc/licences.php --verifier
```

La sonde démarre un serveur HTTP isolé sur `gedv2_test` (verrou de base partagé avec PHPUnit),
n'écrit que des sessions éphémères et supprime son compte synthétique en fin de passe. Elle ne touche
ni la base de développement ni l'instance locale.

## 5. Risques résiduels assumés

| Risque | Pourquoi il reste | Réponse d'exploitation |
|---|---|---|
| Frein aux essais par identifiant seulement, pas par IP | un frein par IP pénaliserait un bureau entier derrière un NAT ; le code livré ne prétend pas le faire | limiter le débit au proxy (nginx `limit_req`) et imposer TOTP aux comptes exposés |
| Pas d'antivirus sur les fichiers déposés | dépendance à un moteur externe, hors pile mutualisée | déposer dans un dossier non exécutable, analyser en amont si le client l'exige |
| HSTS posé par l'application, pas par les fichiers statiques servis directement | seules les réponses dynamiques passent par le middleware | poser aussi `Strict-Transport-Security` dans le proxy ou le serveur web |
| `X-Forwarded-Proto` est une déclaration du proxy | l'application ne peut pas vérifier cryptographiquement le pair | le proxy doit écraser l'en-tête envoyé par le client (voir § 3.2) |
| Secrets d'instance dans `.env` | format imposé par l'hébergement mutualisé | droits `0600`, propriétaire du service, sauvegarde chiffrée (`SAUVEGARDE_CLE`) |
| Réutilisation d'un code TOTP pendant sa fenêtre (±1 pas, 90 s) | le vérificateur ne mémorise pas le dernier pas consommé ; ajouter cet état demande une évolution de schéma post-RC | la fenêtre reste courte et un code intercepté suppose TLS déjà rompu ; révoquer la session en cas de doute |

## 6. Réponse à incident

1. Révoquer la session et les appareils du compte concerné (`Administration`, `Réglages`).
2. Lire le journal d'audit (`/journaux`, ajout seul) et vérifier son intégrité (`POST /journaux/verifier`).
3. Restaurer depuis un instantané ou une sauvegarde vérifiée ; ne jamais supprimer les journaux.
4. Mettre à jour les dépendances, régénérer `docs/LICENCES.md`, rejouer la sonde et la suite
   `tests/php/Securite` avant remise en service.
