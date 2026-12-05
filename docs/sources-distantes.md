# Sources distantes — documentation de référence

> Lot `v5-sources-distantes` — 05.12.2026. Ce document fixe les API lues avant d'écrire le code et les
> décisions d'implémentation. Aucun test n'appelle les services réels : les adaptateurs sont exercés sur
> des doubles HTTP (`TransportFactice`).

## 1. Principe

K-GED **indexe sans copier** : les fichiers restent dans OneDrive/SharePoint, Google Drive ou kDrive.
L'index contient les métadonnées, l'empreinte, le texte extrait et une vignette bornée ; le contenu est
lu en flux pour l'extraction, puis jeté. Trois gestes sont explicites et séparés :

1. **Connecter** (mode par défaut) : indexation sans copie, synchronisation incrémentale.
2. **Rapatrier** : copie d'un dossier ou d'une sélection vers le fonds local, après contrôle d'espace
   disque et du quota administrateur ; le fichier devient un document local versionné, avec un lien
   vers son origine.
3. **Envoyer en ligne** : publication d'un document K-GED vers le drive, nouvelle version si le nom
   existe déjà, jamais d'écrasement silencieux ; seule écriture vers les drives, toujours demandée par
   l'utilisateur et journalisée.

## 2. Microsoft Graph — OneDrive / SharePoint

Pages officielles lues :

- `driveItem` (ressource et facettes) : <https://learn.microsoft.com/en-us/graph/api/resources/driveitem?view=graph-rest-1.0>
- Delta d'un driveItem : <https://learn.microsoft.com/en-us/graph/api/driveitem-delta?view=graph-rest-1.0>
- Vue d'ensemble de la requête delta (`@odata.nextLink`, `@odata.deltaLink`, 410 Gone) :
  <https://learn.microsoft.com/en-us/graph/delta-query-overview>
- Pagination : <https://learn.microsoft.com/en-us/graph/paging>
- Limitation et `Retry-After` : <https://learn.microsoft.com/en-us/graph/throttling>
- Téléchargement du contenu : <https://learn.microsoft.com/en-us/graph/api/driveitem-get-content?view=graph-rest-1.0>
- Permissions de l'application : <https://learn.microsoft.com/en-us/graph/permissions-reference#filesreadall>
  (`Files.Read.All`, `Sites.Read.All`), <https://learn.microsoft.com/en-us/graph/permissions-reference#sitesreadall>
- Abonnements (webhooks, facultatifs) : <https://learn.microsoft.com/en-us/graph/webhooks>
- OAuth 2.0 code d'autorisation + PKCE :
  <https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-auth-code-flow>
- Consentement administrateur : <https://learn.microsoft.com/en-us/entra/identity-platform/v2-admin-consent>

Décisions :

- **Lister** : `GET /drives/{drive-id}/items/{item-id}/children?$top=…` (ou `/me/drive/root/children`),
  page suivante par `@odata.nextLink` ; ne jamais reconstruire l'URL opaque.
- **Delta** : `GET /drives/{drive-id}/root/delta` la première fois, puis l'URL `@odata.deltaLink`
  **stockée telle quelle**. `@odata.nextLink` sert uniquement à la pagination courante ; seul
  `@odata.deltaLink` est le jeton persisté. Un `410 Gone` fait repartir d'un delta complet.
- **Contenu** : `GET /drives/{drive-id}/items/{item-id}/content`, suivi des redirections, en flux
  (`CURLOPT_FILE` vers un fichier temporaire ou `php://temp` borné).
- **Droits** : on n'affiche jamais un élément que le jeton ne peut pas lire. Les éléments rendus par
  l'API sont déjà filtrés par Microsoft ; l'adaptateur lit en plus `permissions` /
  `shared` et pose `lisible`, `telechargeable`, avec un refus nommé.
- **OAuth** : code + PKCE (`S256`) pour un compte ; `Files.Read.All` délégué, plus
  `Sites.Read.All` pour SharePoint. L'application peut aussi utiliser un consentement administrateur
  (client credentials) : le même stockage chiffré conserve le jeton.
- **Webhooks** : facultatifs. Le lot ne les exige pas ; la tâche planifiée interroge le delta.

## 3. Google Drive API v3

Pages officielles lues :

- `files.list` (champs partiels, `pageToken`) : <https://developers.google.com/drive/api/v3/reference/files/list>
- Paramètre `fields` : <https://developers.google.com/drive/api/guides/fields-parameter>
- `changes.getStartPageToken` : <https://developers.google.com/drive/api/v3/reference/changes/getStartPageToken>
- `changes.list` : <https://developers.google.com/drive/api/v3/reference/changes/list>
- Suivi des changements : <https://developers.google.com/drive/api/guides/manage-changes>
- Téléchargement (`alt=media`) : <https://developers.google.com/drive/api/guides/manage-downloads>
- Export des Google Docs : <https://developers.google.com/drive/api/v3/reference/files/export>
- Quotas et backoff exponentiel : <https://developers.google.com/drive/api/guides/limits>
- Gestion des erreurs (`429`, `rateLimitExceeded`) : <https://developers.google.com/drive/api/guides/handle-errors>
- OAuth 2.0 : <https://developers.google.com/identity/protocols/oauth2>

Décisions :

- **Lister** : `GET /drive/v3/files?q='{parent}' in parents and trashed=false&fields=nextPageToken,files(id,name,mimeType,size,modifiedTime,md5Checksum,webViewLink,parents,capabilities)&pageSize=…&pageToken=…`.
  `fields` inclut toujours `nextPageToken`, sinon la pagination disparaît.
- **Delta** : premier appel `changes.getStartPageToken`, puis `changes.list?pageToken=…` ;
  `nextPageToken` pour la page suivante, `newStartPageToken` à persister quand la page n'en a plus.
  Un jeton refusé fait repartir du `getStartPageToken`.
- **Contenu** : `files/{id}?alt=media` pour un fichier binaire ; `files/{id}/export?mimeType=…`
  pour un Google Docs/Sheets/Slides (export PDF ou texte). La lecture est un flux.
- **Droits** : `capabilities.canDownload` et la présence de l'élément dans la réponse ; un élément non
  lisible n'est jamais rendu.
- **Quotas** : respect de `Retry-After`, backoff exponentiel avec gigue sur `429`/`5xx`, jamais de
  reprise sur `400/401/403` de permission.

## 4. Infomaniak kDrive

Pages officielles lues :

- API kDrive (index) : <https://developer.infomaniak.com/docs/api>
- OAuth 2.0 Infomaniak : <https://developer.infomaniak.com/docs/api/oauth2>
- Lister les fichiers : <https://developer.infomaniak.com/docs/api/get/2/drive/%7Bdrive_id%7D/files>
- Delta des fichiers : <https://developer.infomaniak.com/docs/api/get/2/drive/%7Bdrive_id%7D/files/delta>
- Télécharger un fichier : <https://developer.infomaniak.com/docs/api/get/2/drive/%7Bdrive_id%7D/files/%7Bfile_id%7D/download>
- Envoyer un fichier : <https://developer.infomaniak.com/docs/api/post/2/drive/%7Bdrive_id%7D/files/upload>
- Lister les drives : <https://developer.infomaniak.com/docs/api/get/2/drive>

Décisions :

- **Lister** : `GET /2/drive/{drive_id}/files?directory_id=…&limit=…&cursor=…`, pagination
  `pagination.cursor` / `pagination.has_more`.
- **Delta** : `GET /2/drive/{drive_id}/files/delta?cursor=…` ; le curseur rendu est le jeton persisté.
- **Contenu** : `GET /2/drive/{drive_id}/files/{file_id}/download`, en flux.
- **Droits** : `capabilities.can_download` / `visibility` ; un élément non lisible n'est jamais rendu.
- **Envoi en ligne** : `POST /2/drive/{drive_id}/files/upload` en `multipart/form-data` (champ
  `file`), `directory_id` et `conflict=rename` pour un nouveau nom, `conflict=new_version` quand
  l'utilisateur demande explicitement une nouvelle version ; jamais `overwrite` silencieux. Le corps
  multipart est préparé dans un fichier temporaire supprimé aussitôt.

## 5. Ce que K-GED stocke (et ne stocke pas)

| Donnée | Où | Remarque |
|---|---|---|
| Métadonnées de l'élément | `sources_elements` (MariaDB) | nom, chemin, MIME, taille, empreinte, dates, lien |
| Texte extrait | `sources_textes` (MyISAM FULLTEXT) | jamais le fichier entier sur disque |
| Empreinte | `sources_elements.empreinte` | SHA-256 du contenu lu en flux |
| Vignette | cache borné `var/cache/sources-distantes/` | plafond global (2 Go par défaut), éviction LRU |
| Jeton OAuth / refresh | `sources_distantes.secret_chiffre` | AES-256-GCM, clé hors dépôt (`GED_SECRETS_CLE` ou fichier 0600) |
| Jeton delta | `sources_distantes.jeton_delta` | URL opaque Graph / pageToken Google / cursor kDrive |
| Journal | `sources_journal` | connexion, synchronisation, rapatriement, envoi, erreurs |

Aucune ligne n'est supprimée : un élément disparu du drive est marqué `absent_le` (le produit ne
supprime jamais une donnée utilisateur). Le cache, lui, est un artefact reconstructible et suit sa
politique LRU.

## 6. Limites et reprise

- `LimiteurDebit` : 5 tentatives au plus, `Retry-After` prioritaire (secondes ou date HTTP), sinon
  backoff exponentiel 1 s, 2 s, 4 s, 8 s avec gigue ; `410 Gone` (Graph) et jeton invalide (Google)
  repartent d'une synchronisation complète, avec un compteur de reprises.
- Parallélisme borné : `SYNCHRO_PARALLELISME` (défaut 4) ; une page est traitée en série, les appels
  de contenu peuvent être regroupés par le planificateur sans dépasser la borne.
- Une synchronisation est **reprise** : le jeton n'est écrit qu'après traitement complet de la page ;
  une coupure laisse le jeton précédent et la prochaine exécution reprend sans doublon (clé
  `(source_id, element_id)` unique, upsert).
- Tâche planifiée : `tools/tache.php sources-distantes` et la section « Tâches planifiées » de
  l'écran Application (même mécanisme que les autres tâches de l'application).

## 7. Espace disque

- Avant tout rapatriement : taille totale annoncée, espace libre vérifié. Refus explicite si le volume
  dépasse le quota administrateur (`SOURCES_QUOTA_RAPATRIEMENT_GO`, défaut 10 Go) **ou** s'il ne reste
  pas au moins 20 % du disque libre (`SOURCES_MARGE_DISQUE`, défaut 0,20). L'écran affiche
  « X Go à rapatrier, Y Go libres » avant confirmation.
- Cache : plafond global `SOURCES_CACHE_GO` (défaut 2 Go), éviction LRU, occupation affichée.
- Fichiers temporaires supprimés dès l'extraction/le rapatriement terminé (`finally`), jamais
  d'accumulation. Le banc d'échelle vérifie qu'après 200 000 éléments indexés l'espace disque reste
  sous le plafond (hors base).
