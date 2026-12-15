# Secteur Annuaire (Active Directory / LDAP) — R7

## Mission
Connecter les utilisateurs par l'annuaire **seulement si l'installation l'a décidé**. Par défaut, aucun
annuaire : les droits sont entièrement gérés par la GED et le serveur de fichiers peut rester « blanc ».

## Chemins
- `src/Annuaire/Configuration.php` : réglages (`SECURITE_DOSSIER/annuaire.json`), désactivés par défaut.
- `src/Annuaire/CoffreSecrets.php` : secret du compte de service chiffré (`ANNUAIRE_CLE` ou clé locale 0600).
- `src/Annuaire/Annuaire.php` : bind LDAPS/StartTLS, refus `userAccountControl & 2`, une requête de
  groupes avec `LDAP_MATCHING_RULE_IN_CHAIN` (1.2.840.113556.1.4.1941).
- `src/Annuaire/SynchronisationGroupes.php` : table de correspondance AD → K-GED ; révocation par
  `actif = 0`, jamais de suppression.
- `src/Annuaire/DetecteurDomaine.php` : information d'appartenance au domaine, sans bind.
- `src/Annuaire/DroitsPartages.php` : contrôle effectif des droits du compte du service.
- `src/Annuaire/Module.php` : `/administration/annuaire` (onglet « Annuaire (Active Directory) » dans
  Personnes et groupes).
- `src/Installation/Module.php` : assistant web `/installation` (étape AD facultative).
- `tools/installer.php` : options `--ad*`, sans AD par défaut.
- `tools/banc-ad.sh` : banc Samba AD jetable (GEDTEST.LAN, alice/bob/carol désactivée, svc-ged).
- `tests/php/Annuaire/` : configuration/chiffrement, refus, repli, écran, dossier verrouillé ; le test
  `BancAdE2eTest` (groupe `lent`) exige le banc.

## Règles
1. Aucun composant hors `src/Annuaire` ne lit `annuaire.json` ; sans AD, rien n'appelle l'annuaire.
2. Le mot de passe d'un utilisateur n'est ni stocké ni journalisé : le compte miroir porte une empreinte
   aléatoire et seul son DN est conservé.
3. Une connexion = **une** requête de groupes ; le repli `memberOf` n'ajoute aucune requête.
4. Un dossier illisible par le compte du service est affiché « Accès réservé », ne s'ouvre pas, et ne
   fait jamais échouer une indexation (`Ged\Socle\AccesFichiers`).
5. Les colonnes d'origine/révocation viennent de la migration `M261213000100AnnuaireAd` ; aucune table
   nouvelle, donc une installation sans AD garde 39 tables.
