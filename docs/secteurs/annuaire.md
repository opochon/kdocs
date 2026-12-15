# Secteur Annuaire (Active Directory / LDAP) — R7

## Mission
Connecter les utilisateurs par l'annuaire **seulement si l'installation l'a décidé**. Par défaut, aucun
annuaire : les droits sont entièrement gérés par la GED et le serveur de fichiers peut rester « blanc ».

## Chemins
- `src/Annuaire/Configuration.php` : réglages (`SECURITE_DOSSIER/annuaire.json`), désactivés par défaut.
- `src/Annuaire/CoffreSecrets.php` : secret du compte de service chiffré (`ANNUAIRE_CLE` ou clé locale 0600).
- `src/Annuaire/Annuaire.php` : bind LDAPS/StartTLS, refus `userAccountControl & 2`, une requête de
  groupes avec `LDAP_MATCHING_RULE_IN_CHAIN` (1.2.840.113556.1.4.1941) ; `profilParIdentifiant()`
  sert le SSO Kerberos/SPNEGO (recherche par le compte de service, aucun mot de passe reçu).
- `src/Annuaire/SynchronisationGroupes.php` : table de correspondance AD → K-GED ; révocation par
  `actif = 0`, jamais de suppression.
- `src/Annuaire/RepliHorsLigne.php` : vérificateur local **argon2id** mis à jour à chaque connexion AD
  par mot de passe réussie, validité configurable (`repli_jours`, 14 jours par défaut), derniers
  groupes AD conservés.
- `src/Annuaire/EtatDisponibilite.php` : mémoire courte de l'indisponibilité pour le bandeau
  « annuaire indisponible, connexion en mode secours ».
- `src/Annuaire/ClientLdapSimule.php` : annuaire simulé réservé à `APP_ENV=test` et à
  `ANNUAIRE_SIMULATION` (e2e), jamais instancié en production.
- `src/Securite/Sso.php` : frontière de confiance — `REMOTE_USER` n'est lu que si Apache
  `mod_auth_gssapi` a posé la variable serveur `GED_SSO_MODULE=auth_gssapi` ; aucun en-tête HTTP.
- `src/Annuaire/DetecteurDomaine.php` : information d'appartenance au domaine, sans bind.
- `src/Annuaire/DroitsPartages.php` : contrôle effectif des droits du compte du service.
- `src/Annuaire/Module.php` : `/administration/annuaire` (onglet « Annuaire (Active Directory) » dans
  Personnes et groupes, avec `repli_jours`).
- `src/Installation/Module.php` : assistant web `/installation` (étape AD facultative).
- `tools/installer.php` : options `--ad*`, sans AD par défaut.
- `tools/installer/installer-ubuntu.sh` + `LISEZMOI.md` : paquet `libapache2-mod-auth-gssapi`,
  `krb5.conf` détecté depuis le domaine, keytab `/etc/kged/kged.keytab` en 0600, Location Apache
  `/connexion/sso`, commandes AD `setspn`/`ktpass`.
- `tools/banc-ad.sh` : banc Samba AD jetable (GEDTEST.LAN, alice/bob/carol désactivée, svc-ged), avec
  KDC exposé sur `BANC_AD_PORT_KRB`, SPN `HTTP/ged.gedtest.lan` et keytab exporté en 0600
  (`BANC_AD_KEYTAB`, `BANC_AD_KRB5_CONFIG`).
- `tests/php/Annuaire/` : configuration/chiffrement, refus, repli, écran, dossier verrouillé ; les tests
  `BancAdE2eTest` (bind LDAPS/groupe réel) et `BancAdKerberosTest` (ticket réel `kinit`/`kvno`, keytab,
  profil SSO sans mot de passe) sont du groupe `lent` et exigent le banc.
- `tests/e2e/annuaire-ad.spec.ts` : connexion AD simulée, repli hors ligne et bandeau mode secours.

## Règles
1. Aucun composant hors `src/Annuaire` ne lit `annuaire.json` ; sans AD, rien n'appelle l'annuaire.
2. Le mot de passe d'un utilisateur n'est jamais stocké en clair ni journalisé : le compte miroir porte
   une empreinte aléatoire, seul son DN est conservé, et le vérificateur de secours est un **argon2id**
   mis à jour à chaque connexion AD par mot de passe réussie.
3. Une connexion = **une** requête de groupes ; le repli `memberOf` n'ajoute aucune requête.
4. Un dossier illisible par le compte du service est affiché « Accès réservé », ne s'ouvre pas, et ne
   fait jamais échouer une indexation (`Ged\Socle\AccesFichiers`).
5. Les colonnes d'origine/révocation viennent de la migration `M261213000100AnnuaireAd`, celles du
   repli hors ligne de `M261215000200RepliAnnuaire` ; aucune table nouvelle, donc une installation
   sans AD garde 40 tables.
6. L'AD injoignable n'empêche pas un utilisateur déjà connu de travailler : son vérificateur argon2id
   valide et ses derniers groupes connus le laissent entrer en mode secours ; l'AD qui répond refuse
   immédiatement un compte désactivé (aucun repli dans ce cas).
7. `REMOTE_USER` n'est jamais accepté depuis un en-tête HTTP : seule la variable serveur posée par
   `mod_auth_gssapi` avec `GED_SSO_MODULE=auth_gssapi` ouvre une session SSO.
