# Parité SharePoint / GEDv2

Mesure **mécanique** : l’inventaire est extrait de la table des matières publique de la
documentation développeur SharePoint (`https://learn.microsoft.com/en-us/sharepoint/dev/toc.json`)
par `tools/parite/extraire-sharepoint.py --capturer`, avec une règle écrite (API REST + famille
documentaire). Aucune ligne de code Microsoft n’est lue ni copiée.

Un élément n’est `couvert` que si l’équivalent GEDv2 **existe** (classe chargée) et si la preuve
citée est un **fichier exécutable du dépôt**. Une exclusion sans raison écrite rend le juge rouge.

## Synthèse

| Total | Couverts | Absents | Non prouvés | Exclus | Parité stricte | Parité hors exclusions |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 30 | 17 | 1 | 0 | 12 | 56,67 % | 94,44 % |

## sharepoint

| Fonction SharePoint | Référence publique | Statut | Équivalent GEDv2 | Preuve | Commentaire |
| --- | --- | --- | --- | --- | --- |
| Access the SOAP API | https://learn.microsoft.com/en-us/sharepoint/dev/general-development/accessing-the-soap-api | exclu | - | - | soap-microsoft : GEDv2 n'expose pas SOAP. |
| Back up and restore a search service application | https://learn.microsoft.com/en-us/sharepoint/dev/general-development/how-to-back-up-and-restore-a-search-service-application-in-sharepoint-using | exclu | - | - | sauvegarde-infra-microsoft : relève de l'exploitant, pas de la GED. |
| CSOM methods for applying retention labels | https://learn.microsoft.com/en-us/sharepoint/dev/apis/csom-methods-for-applying-retention-labels | couvert-autrement | `Ged\Archivage\Retention` | `tests/php/Archivage/RetentionTest.php` | Rétention calculée dans le fonds (échéances, gel, destruction) ; pas d'étiquettes Microsoft 365. |
| Create file classification request | https://learn.microsoft.com/en-us/sharepoint/dev/apis/syntex/rest-createclassificationrequest | couvert-autrement | `Ged\Jonctions\ClassificationApi` | `tests/php/Jonctions/ApiClassificationTest.php` | POST /api/v1/classification/fichier : une pièce est classée par le fonds (type, émetteur, date, dossier, confiance, manques), dans les droits du jeton ; aucun service Microsoft. |
| Create folder classification request | https://learn.microsoft.com/en-us/sharepoint/dev/apis/syntex/rest-createfolderclassificationrequest | couvert-autrement | `Ged\Jonctions\ClassificationApi` | `tests/php/Jonctions/ApiClassificationTest.php` | POST /api/v1/classification/dossier : un dossier est classé par agrégat réel (types, émetteurs, manques, troncature nommée), borné par les droits du jeton. |
| Create subscription | https://learn.microsoft.com/en-us/sharepoint/dev/apis/webhooks/lists/create-subscription | couvert | `Ged\Abonnements\Abonnements` | `tests/php/Abonnements/AbonnementsTest.php` | Créer un abonnement : POST /api/v1/abonnements (administrateur, URL anti-SSRF, secret rendu une fois). |
| Delete subscription | https://learn.microsoft.com/en-us/sharepoint/dev/apis/webhooks/lists/delete-subscription | couvert | `Ged\Abonnements\Abonnements` | `tests/php/Abonnements/AbonnementsTest.php` | Révoquer un abonnement : DELETE /api/v1/abonnements/{id} (204, secret invalidé). |
| Entra-ID access to Azure containers | https://learn.microsoft.com/en-us/sharepoint/dev/apis/migration-entra-id-access | exclu | - | - | migration-externe : accès Entra ID aux conteneurs Azure de migration. |
| Get subscription | https://learn.microsoft.com/en-us/sharepoint/dev/apis/webhooks/lists/get-subscription | couvert | `Ged\Abonnements\Abonnements` | `tests/php/Abonnements/AbonnementsTest.php` | Lire un abonnement : GET /api/v1/abonnements/{id} (propriétaire ou administrateur). |
| List webhooks | https://learn.microsoft.com/en-us/sharepoint/dev/apis/webhooks/lists/overview-sharepoint-list-webhooks | couvert | `Ged\Abonnements\Abonnements` | `tests/php/Abonnements/AbonnementsTest.php` | Lister les abonnements : GET /api/v1/abonnements ; livraison signée HMAC par la CLI, journal des livraisons. |
| ListView Command Set extension | https://learn.microsoft.com/en-us/sharepoint/dev/spfx/extensions/get-started/building-simple-cmdset-with-dialog-api | exclu | - | - | extension-spfx : surface SharePoint Framework, pas une capacité de GED. |
| Manifest Files | https://learn.microsoft.com/en-us/sharepoint/dev/apis/migration-manifest | exclu | - | - | migration-externe : manifestes de migration SharePoint. |
| MediaServiceMetadata discontinued | https://learn.microsoft.com/en-us/sharepoint/dev/apis/csom/mediaservicemetadata-field-value-is-no-longer-available | exclu | - | - | fonction Microsoft retirée (discontinued) : aucun équivalent à comparer. |
| OneNote Folders | https://learn.microsoft.com/en-us/sharepoint/dev/apis/onenote-migration-service | exclu | - | - | migration-externe : migration OneNote. |
| Restrict UDF code access security permissions | https://learn.microsoft.com/en-us/sharepoint/dev/general-development/how-to-restrict-udf-code-access-security-permissions | exclu | - | - | code-sandbox-sharepoint : aucune exécution de code utilisateur. |
| Retrieve query suggestions using the Search REST service | https://learn.microsoft.com/en-us/sharepoint/dev/general-development/retrieving-query-suggestions-using-the-search-rest-service | couvert-autrement | `Ged\Jonctions\PariteApi` | `tests/php/Parite/ApiDeuxVuesTest.php` | GET /api/v1/autocomplete?terme=… : suggestions de titres réelles, bornées par les droits (SearchAutoCompleteView). |
| Search REST API | https://learn.microsoft.com/en-us/sharepoint/dev/general-development/sharepoint-search-rest-api-overview | couvert | `Ged\Recherche\Service` | `tests/php/Recherche/ServiceTest.php` |  |
| Sensitivity Labels | https://learn.microsoft.com/en-us/sharepoint/dev/apis/sp-migration-api-and-sensitivity-labels | absent | - | - | Aucune classification de sensibilité (Syntex/ Purview) dans GEDv2. |
| SharePoint Asynchronous Metadata Read (AMR) API Overview | https://learn.microsoft.com/en-us/sharepoint/dev/apis/export-amr-api | exclu | - | - | lecture-meta-asynchrone-microsoft : idem. |
| SharePoint Asynchronous Metadata Read (AMR) API Reference | https://learn.microsoft.com/en-us/sharepoint/dev/apis/amr-api-reference | exclu | - | - | lecture-meta-asynchrone-microsoft : GEDv2 lit l'index local, pas l'API AMR. |
| Sharing | https://learn.microsoft.com/en-us/sharepoint/dev/apis/migration-api-shared | exclu | - | - | migration-externe : GEDv2 n'exécute pas la Migration API SharePoint. |
| Support % and # in files and folders with ResourcePath API | https://learn.microsoft.com/en-us/sharepoint/dev/solution-guidance/supporting-and-in-file-and-folder-with-the-resourcepath-api | couvert-autrement | `Ged\Socle\Fichiers` | `tests/php/Socle/AssainirSegmentTest.php` | Les noms de fichiers et de dossiers sont normalisés à l'ingestion ; aucun caractère réservé n'atteint le fonds. |
| SyncHubSiteTheme | https://learn.microsoft.com/en-us/sharepoint/dev/features/hub-site/rest-synchubsitetheme-method | exclu | - | - | hub-sites-sharepoint : notion de hub site absente de GEDv2. |
| Synchronize items | https://learn.microsoft.com/en-us/sharepoint/dev/sp-add-ins/synchronize-sharepoint-items-using-the-rest-service | couvert | `Ged\DepotFileserver\Veille` | `tests/php/DepotFileserver/VeilleTest.php` |  |
| Update subscription | https://learn.microsoft.com/en-us/sharepoint/dev/apis/webhooks/lists/update-subscription | couvert | `Ged\Abonnements\Abonnements` | `tests/php/Abonnements/AbonnementsTest.php` | Remplacer ou modifier un abonnement : PUT/PATCH /api/v1/abonnements/{id}. |
| Upload a file | https://learn.microsoft.com/en-us/sharepoint/dev/sp-add-ins/upload-a-file-by-using-the-rest-api-and-jquery | couvert | `Ged\Socle\DepotFichiers` | `tests/e2e/depot-partout.spec.ts` |  |
| Use OData query operations | https://learn.microsoft.com/en-us/sharepoint/dev/sp-add-ins/use-odata-query-operations-in-sharepoint-rest-requests | couvert-autrement | `Ged\Recherche\Requete` | `tests/php/Recherche/ServiceTest.php` | Filtres (type, émetteur, date, montant) et tris sont posés côté serveur, sans syntaxe OData publique. |
| Using the SharePoint search Query APIs | https://learn.microsoft.com/en-us/sharepoint/dev/general-development/using-the-sharepoint-search-query-apis | couvert-autrement | `Ged\Recherche\Service` | `tests/php/Recherche/ServiceTest.php` | Le moteur expose une requête unique (termes, filtres, ACL) ; pas d'API Query distincte côté HTTP. |
| Work with folders and files | https://learn.microsoft.com/en-us/sharepoint/dev/sp-add-ins/working-with-folders-and-files-with-rest | couvert | `Ged\Explorateur\Dossiers` | `tests/php/Explorateur/MutationsTest.php` |  |
| Work with lists and list items | https://learn.microsoft.com/en-us/sharepoint/dev/sp-add-ins/working-with-lists-and-list-items-with-rest | couvert | `Ged\Socle\Listes` | `tests/php/Socle/ListesTest.php` |  |

_Tableau régénéré par `php tools/parite/juge-sharepoint.php` ; ne pas retoucher à la main._
