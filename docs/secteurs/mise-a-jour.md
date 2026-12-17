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
- `tools/mise-a-jour.php` : `verifier|telecharger|appliquer|revenir|auto|reprendre`
  (sortie JSON). `revenir --sauvegarder` autorise explicitement un retour malgré des écritures
  postérieures au dump, après sauvegarde de l'état présent.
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
  sans effet en mode « avertir »), `@reboot` et unité systemd `kged-maj-reprise.service` qui
  appellent `kged-maj reprendre` au démarrage, filet `kged-maj reprendre --si-abandonnee` chaque
  minute (le cron Debian/Ubuntu saute `@reboot` si `/run/crond.reboot` a survécu). Verrou `flock`
  ouvert en close-on-exec, détenteur déclaré, verrou mort écarté (jamais supprimé).

## Garanties
- La mise à jour ne lit ni n'écrit jamais dans les sources montées ni dans le fonds documentaire.
- Toute entrée d'archive hors dossier cible (`..`, chemin absolu, lien symbolique, type spécial) est
  refusée en le nommant.
- Chaque étape est écrite AVANT d'être exécutée dans `$MAJ_DOSSIER/operation.json` (fichier
  temporaire + `fsync` + `rename` atomique). L'ordre est sûr : la migration et le dump sont
  terminés AVANT la bascule du lien ; un arrêt brutal (kill -9, coupure, OOM) laisse donc un état
  lisible et reprenable. Au démarrage comme au début de chaque appel de l'outil, une opération
  abandonnée (verrou libre + `en_cours:true`) est soit terminée, soit annulée : lien d'avant,
  dump d'avant, maintenance levée, tâches cron restaurées depuis la copie prise avant l'opération.
  `auto` et `appliquer` ne répondent jamais « à jour » tant qu'une reprise n'a pas rendu l'instance
  cohérente.
- Un échec après le début du geste (dump, extraction, migration, bascule, `/sante`, parcours minimal)
  remet le lien précédent, restaure le dump vérifié, enlève la maintenance et relance les tâches,
  puis journalise le retour. `revenir` refait ce retour à la demande sans supprimer la version ni le
  dump, mais REFUSE nommément (code 2) si des écritures ont eu lieu depuis la dernière mise à jour
  réussie (empreinte de la base différente, ou absente) ; `--sauvegarder` sauvegarde d'abord l'état
  présent et l'annonce dans le résultat (`dump_securite`).
- Le contrôle d'espace disque couvre toutes les destinations réellement écrites : `MAJ_OPT`
  (nouvelle version), `$MAJ_DOSSIER/archives` (archive), `$MAJ_DOSSIER/sauvegardes` (dump) et le
  volume de données MariaDB (`@@datadir`, migration), avec addition des besoins partageant un même
  volume.
- Charge signée Ed25519 : en-tête canonique `kged-ed25519-v1` (`Signature::EN_TETE`, notice de
  diffusion `LISEZMOI.md`).

## Parc et poussée (lot parc)
L'instance joint un inventaire (`Inventaire.php`) à chaque appel du catalogue ; la réponse peut porter `poussee`
(`Catalogue::poussee()`, ignorée si la version n'est pas au catalogue). `MiseAJour::auto()` l'honore même en mode « avertir »
si la vérification date de moins d'une heure ; « nuit » attend la fenêtre, « immédiat » non ; jamais de descente de version.
Vérification cron toutes les 15 min (`poser_cron_maj`). Reprise, signature et vérification d'archive : inchangées.
