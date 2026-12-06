# Courrier Microsoft 365 et Gmail

Créer un compte dans Application → Courrier, choisir Microsoft 365 ou Gmail,
saisir son adresse complète, enregistrer puis ouvrir le compte et cliquer
**Se connecter**. Le flux Web utilise un code d'autorisation, PKCE S256 et un état
à usage unique lié à la session. Retour : `APP_URL/courrier/oauth`.

Les serveurs sont imposés : `outlook.office365.com:993` ou `imap.gmail.com:993`,
avec vérification TLS. Les deux jetons sont chiffrés par le Coffre existant.
Sauvegarder sa clé ; aucun jeton ne doit être copié dans un journal ou `.env`.
Le renouvellement intervient automatiquement avant une connexion IMAP si le
jeton expire dans moins de 60 secondes, avec conservation ou rotation du refresh
token selon la réponse du fournisseur. Le journal OAuth contient uniquement
identifiant de compte, événement et date UTC.

**Tester la relève** vérifie IMAP ; **Traiter maintenant** applique les règles.
Sans règle explicite, aucun message n'est déplacé ni marqué. Les lectures
utilisent `BODY.PEEK[]`. Ce lot ne pose aucune tâche système périodique.
L'ancienne entrée `.env` `INGESTION_IMAP_*` reste distincte des comptes Courrier.

## Réglages Microsoft Entra

1. **Identité → Applications → Inscriptions d'applications** : ouvrir
   l'inscription déjà utilisée par OneDrive. Conserver l'ID d'application dans
   `ONEDRIVE_CLIENT_ID` et la **valeur** du secret actif dans
   `ONEDRIVE_CLIENT_SECRET` (pas l'identifiant du secret).
2. **Authentification → Plateforme Web → URI de redirection** : ajouter
   exactement `https://<hôte-public-K-GED>/courrier/oauth`, tout en conservant le
   retour Sources distantes. `APP_URL` doit correspondre à cette origine publique.
   HTTPS en production, HTTP localhost seulement en développement.
3. **Autorisations API → Ajouter une autorisation → API utilisées par mon
   organisation → Office 365 Exchange Online → Autorisations déléguées** :
   cocher **IMAP.AccessAsUser.All**. Ajouter **offline_access** aux permissions
   OpenID déléguées si absente. Conserver les permissions OneDrive.
   Ne pas choisir `IMAP.AccessAsApp`, ni Graph `Mail.Read` pour IMAP.
4. Accorder le consentement administrateur si la politique du tenant l'exige.
   Dans Exchange, vérifier licence Exchange Online et accès IMAP autorisé pour
   la boîte. Les politiques d'accès conditionnel continuent de s'appliquer.
5. Portées demandées :
   `https://outlook.office.com/IMAP.AccessAsUser.All offline_access`.
   L'autorisation courrier est distincte de celle de Graph/OneDrive.
6. Le flux choisi est **Web avec redirection** : aucun flux implicite, aucune
   activation des flux de clients publics n'est nécessaire. Le flux par code
   d'appareil a été étudié et n'est pas utilisé par cette implémentation.
   Pour une inscription limitée à un annuaire, définir `ONEDRIVE_TENANT_ID`
   avec l'ID d'annuaire (tenant) affiché dans la Vue d'ensemble Entra, ou son
   domaine vérifié. Sans cette valeur, le courrier utilise `/common`, pour une
   inscription multitenant. Ne pas changer les types de comptes pris en charge
   de l'inscription existante pour connecter une seule organisation.

**Révocation** : le bouton invalide les jetons locaux et met le compte en veille.
Microsoft ne propose pas de révocation individuelle via son endpoint de jetons.
Retirer aussi le consentement dans les autorisations du compte Microsoft ou
auprès de l'administrateur Entra. K-GED n'appelle pas une révocation globale des
sessions, qui affecterait les autres applications. Réactiver le compte après
une nouvelle connexion si l'on souhaite reprendre les traitements.

Références : [IMAP OAuth Microsoft](https://learn.microsoft.com/en-us/exchange/client-developer/legacy-protocols/how-to-authenticate-an-imap-pop-smtp-application-by-using-oauth),
[code d'appareil](https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-device-code).

## Réglages Google Cloud

1. Sélectionner le **projet existant** des Sources distantes Google Drive.
   **Google Auth Platform → Clients** : ouvrir le client OAuth de type
   **Application Web**, avec son ID dans `GOOGLE_CLIENT_ID` et son secret dans
   `GOOGLE_CLIENT_SECRET`.
2. Ajouter exactement `https://<hôte-public-K-GED>/courrier/oauth` aux **URI de
   redirection autorisés**, sans retirer celui de Drive.
3. **Branding / Audience / Data Access** : renseigner application, contacts et
   domaines autorisés. Choisir Interne pour une organisation Workspace éligible,
   sinon Externe. En phase Testing, ajouter les utilisateurs de test dans Audience.
4. **Data Access → Add or remove scopes** : ajouter
   `https://mail.google.com/`, portée **Restricted** exigée par IMAP. Les seules
   portées Gmail API `gmail.readonly` ou Drive ne donnent pas accès à IMAP.
   Conserver les portées Drive existantes.
5. Si la console ne propose pas les portées Gmail, activer **Gmail API** dans
   **APIs & Services → Library** puis revenir à Data Access. Ce lot utilise
   IMAP XOAUTH2 et n'appelle pas l'API REST Gmail.
6. Une application externe publiée doit suivre la vérification Google des
   portées restreintes et l'évaluation de sécurité lorsqu'elle s'applique.
   Google demande de justifier l'usage de la portée IMAP complète ; son accord
   n'est pas garanti. En Testing externe, le refresh token courrier peut expirer
   après sept jours : publier et terminer la vérification pour un usage durable.
7. Si Workspace contrôle les applications tierces, autoriser ce client OAuth
   et Gmail/IMAP dans la console d'administration. Vérifier les politiques IMAP.
   Aucune délégation à l'échelle du domaine n'est requise.
8. K-GED demande `access_type=offline`, `prompt=consent` et PKCE. Choisir chez
   Google le compte correspondant à l'adresse saisie dans K-GED.

**Révocation** : déconnexion locale immédiate puis appel de
`https://oauth2.googleapis.com/revoke`. Google retire les portées du projet pour
cet utilisateur : cela peut aussi invalider les accès Drive des Sources
distantes utilisant ce projet. En cas d'échec distant, le compte reste déconnecté
localement et K-GED nomme l'échec ; retirer alors l'accès dans les connexions
aux applications tierces du compte Google.

Références : [Gmail XOAUTH2](https://developers.google.com/workspace/gmail/imap/xoauth2-protocol),
[OAuth Web et révocation](https://developers.google.com/identity/protocols/oauth2/web-server),
[portées Gmail API](https://developers.google.com/workspace/gmail/api/auth/scopes).
