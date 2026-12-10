# Clients, versions et cache — décisions du 10.12.2026

## Trois logiciels, deux socles

| Logiciel | Rôle | Session | Service | Pilote |
|---|---|---|---|---|
| **Connecteur** | lien avec l'app en ligne, `kdocs://`, ouverture Office, versions, purge | oui | non | non |
| **Montage en dossier** | monte le fonds dans `C:\K`, cache chiffré, épinglage | oui | **oui** (SYSTEM) | Dokan (LGPL) |
| **Montage en lettre** | monte le fonds sur `M:`, même socle, même cache | oui | **oui** (SYSTEM) | Dokan (LGPL) |

Trois binaires, **deux socles** : le connecteur ne partage rien avec le montage ; les deux montages
partagent `kdocs-mount-core` (même code, deux points de montage). C'est ce qui évite le job en
doublon.

Pourquoi le mode « dossier » est un montage et non une copie : un dossier synchronisé qui contient de
**vrais fichiers** ne peut pas être chiffré — les applications doivent les lire. Le cache chiffré
étant non négociable, le dossier est un **point de montage**. Un vrai dossier synchronisé en clair
serait un quatrième logiciel : refusé pour l'instant.

Le connecteur ne partage rien du montage : ni clé de cache, ni pilote, ni accès au chiffré. C'est
aussi ce qui le rend petit et sans risque.

## Téléchargement des deux clients

- **Servis par l'instance** (`/clients`), pas seulement par une page de publication : la version du
  client doit correspondre au contrat d'API de l'instance qui la sert.
- **Manifeste signé** : nom, version, système minimal, taille, SHA-256. L'agent se met à jour depuis
  le même manifeste (le téléchargement en flux existe déjà côté agent).
- **Deux liens sur « Mon profil › Appareils »** : « Installer le connecteur » et « Installer le
  montage », avec la version et l'empreinte affichées.
- **Signature Authenticode obligatoire** : sans elle, SmartScreen et les antivirus d'entreprise
  bloquent, et l'installation par parc devient impossible.

## Versions du document

- **Mode 1 confirmé** : l'auto-enregistrement des 5 minutes crée une version marquée `auto`, prise
  sur une copie (`SaveCopyAs`, `WordOpenXML` pour Word). Le document reste « non enregistré » côté
  Office, donc « fermer sans enregistrer » fonctionne toujours.
- **À la réouverture**, c'est la dernière version qui est téléchargée, et elle est **consultable
  comme les autres** : aperçu, téléchargement, restauration.
- **Zéro delta** : l'égalité se juge sur l'**empreinte de contenu**, jamais sur les octets du
  fichier. Word, Excel et LibreOffice réécrivent leurs métadonnées d'enregistrement (date de
  modification, durée d'édition, révision) à chaque enregistrement : les octets changent toujours.
  Pour un paquet OOXML (`docx`, `xlsm`, `pptx`…) ou ODF (`odt`, `ods`, `odp`), l'empreinte porte sur
  les entrées du ZIP triées par nom (nom + contenu décompressé), **sans** les parties de métadonnées
  d'enregistrement : `docProps/core.xml` et `docProps/app.xml` (ECMA-376 Part 2 §10.1.5 « Core
  Properties Part » et Part 1 §15.2 « Extended Properties »), et `meta.xml` pour ODF (OASIS ODF 1.2
  Part 1 §3.2 `<office:meta>`). Un réenregistrement sans changement donne donc la même empreinte :
  **aucune version n'est créée**, le journal note « zéro delta », et le document de travail reste
  purgeable. La version envoyée garde, elle, le SHA-256 des octets attendu par le serveur. Tout autre
  format — et tout paquet que la bibliothèque ZIP ne sait pas lire — retombe sur le SHA-256 des
  octets : jamais d'erreur bloquante, jamais de faux « zéro delta ».
- **Rolling** : on garde **tous les enregistrements manuels** ; des autos, on ne garde que la
  **dernière de la session** (et la première comme point de reprise). Au-delà d'un seuil (N versions
  ou D jours), les autos intermédiaires sont compactées.
- **Compression** : `docx`, `xlsx`, `pptx` sont déjà des ZIP, le PDF est déjà compressé — gzip
  n'apportera presque rien. Le gain réel vient du **dédoublonnage par empreinte** : un contenu
  identique n'est stocké qu'une fois. À mesurer avant d'implémenter, pas à supposer.

## Cache chiffré et révocation

- **Non négociable** pour le montage, en dossier comme en lettre.
- **Service Windows en SYSTEM** : il détient la clé, monte et démonte, purge. L'agent de session lui
  parle par un canal local ; la session n'a jamais la clé en clair durablement.
- **« Révoquer le cache »** : le serveur pousse la commande ; le service démonte, supprime le cache
  et détruit la clé (crypto-effacement). S'applique **au prochain contact**.
- **Limite à écrire** : un administrateur local d'un poste compromis peut toujours vider la mémoire
  du service. La révocation protège contre la perte et le vol, pas contre un poste maîtrisé par
  l'attaquant.
- Le service client ne contredit pas la règle « aucun démon obligatoire » : celle-ci vise le serveur
  en hébergement mutualisé.

## Points ouverts

- Seuils de rétention : combien de versions, combien de jours.
- Le mode « dossier » est-il le défaut, ou la lettre ?
- Épinglage hors ligne automatique par dossier, ou geste explicite ?
- Emplacement du cache : volume dédié ou dossier utilisateur ?

## Ce qui est implémenté (lot `connecteur`, 10.12.2026)

Le connecteur Rust n'est plus un squelette : il fait le trajet complet, sans pilote ni service.

| Contrat ci-dessus | Où c'est appliqué |
|---|---|
| `kdocs://` strict | `kdocs_core::lien` + `kdocs-connecteur analyser` |
| Installation sans droits administrateur | `HKCU\Software\Classes\kdocs`, copie dans `%LOCALAPPDATA%\K-Docs\Connecteur` |
| Jeton d'appareil jamais en clair | `CryptProtectData` (portée utilisateur), fichier `jeton.bin` |
| Document de travail en clair + purge | `%LOCALAPPDATA%\K-Docs\Travail\<id>`, purge après fermeture **durable** (trois lectures exclusives espacées) et confirmation (`kdocs_core::purge`) ; jamais si aucune application n'a tenu le fichier |
| Une version par enregistrement, conflit = version parallèle | file d'envoi persistante, `version_base` transmise, réponse `conflit` du serveur |
| Zéro delta | empreinte de **contenu** (OOXML/ODF : entrées triées, métadonnées d'enregistrement
exclues ; sinon SHA-256 des octets) comparée à la dernière version connue, journal « zéro delta » |
| Hors ligne, rien de perdu | entrées sur disque, instantané figé, renvoi ordonné avec la version rendue par le serveur |
| Manifeste signé (nom, version, système, taille, SHA-256) | `dist/clients.json` écrit par `clients/publier.ps1`, lu et vérifié par `Ged\Edition\AgentPoste::connecteur` |
| Deux liens sur « Appareils » | « Installer le connecteur » quand le manifeste est publié, sinon « Installer l'agent » (C#) |

Reste : la **signature Authenticode** (obligatoire avant diffusion de parc) et l'**auto-version des
5 minutes** prise sur une copie (`SaveCopyAs`/COM). Les oracles du client sont
`clients/crates/kdocs-connecteur/tests/serveur_local.rs` (faux serveur HTTP local) et les tests
unitaires des règles (`cargo test --all`, `clients\verifier.ps1`).
