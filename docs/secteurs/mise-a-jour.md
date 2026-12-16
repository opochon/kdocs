# Secteur Mise à jour (canal de diffusion)

## Mission
Une instance K-GED posée chez un client détecte les versions publiées par Karbonic et peut se
mettre à jour sans perte : archive signée Ed25519, empreinte SHA-256, sauvegarde vérifiée de la
base, bascule atomique du lien `/opt/kged/courant`, contrôles `/sante` + parcours minimal, retour
automatique en cas d'échec. Mode « avertir » (bandeau + bouton dans Administration › Application,
par défaut) ou « automatique la nuit » dans une fenêtre réglable, jamais pendant une sauvegarde ou
une indexation en cours.

## Chemins
- `src/MiseAJour/` : `Signature` (Ed25519), `Catalogue`, `Archive` (tar.gz reproductible et
  extraction sûre), `Publication`, `ClientCatalogue`, `ControleHttp`, `Installation`, `Reglages`,
  `MiseAJour`, `Module` (routes `POST /application/mise-a-jour/{verifier,appliquer,revenir,reglages}`).
- `tools/publier-version.php` : publication côté Karbonic (clé privée hors dépôt, 600, défaut
  `/root/.kged-signature/cle.sec`) ; écrit `versions.json` + `archives/`.
- `tools/mise-a-jour.php` : `verifier|telecharger|appliquer|revenir|auto` (sortie JSON).
- `distribution/karbonic/` : point d'accès PHP autonome (Infomaniak) `index.php`, `admin.php`,
  `lib.php`, `.htaccess`, `config.example.php`, `cle-publique.pub`, notice `LISEZMOI.md`.
- Instance : `INSTANCE_ID`, `CATALOGUE_URL`, `MISE_A_JOUR_MODE`, `MISE_A_JOUR_DEBUT`,
  `MISE_A_JOUR_FIN`, `MAJ_DOSSIER=/srv/kged/maj`, `MAJ_OPT=/opt/kged`, `MAJ_COURANT=/opt/kged/courant`
  dans `/etc/kged/instance.env`. Journal/état/réglages dans `/srv/kged/maj` (jamais dans le fonds ni
  dans le code). Dumps de mise à jour dans `/srv/kged/maj/sauvegardes` (root, 0700).
- Preuves : `tests/preuves/preuve-maj.sh` (conteneurs neufs `kged-maj-*`, port 18088, faux
  karbonic.net local, scénarios a–f) et `tests/e2e/maj-bouton.spec.ts`,
  `tests/e2e/maj-reglages.spec.ts`.
- Installateur : lanceur `/usr/local/sbin/kged-maj` (sudoers limité aux actions fixes), vérification
  quotidienne dans le crontab de `www-data`, tâche auto `/etc/cron.d/kged-maj` (toutes les 15 min,
  sans effet en mode « avertir »).

## Garanties
- La mise à jour ne lit ni n'écrit jamais dans les sources montées ni dans le fonds documentaire.
- Toute entrée d'archive hors dossier cible (`..`, chemin absolu, lien symbolique, type spécial) est
  refusée en le nommant.
- Un échec après le début du geste (dump, extraction, bascule, migration, `/sante`, parcours minimal)
  remet le lien précédent, restaure le dump vérifié, enlève la maintenance et relance les tâches,
  puis journalise le retour. `revenir` refait ce retour à la demande sans supprimer la version ni le dump.
