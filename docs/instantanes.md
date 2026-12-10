# Instantanés et « qui a fait quoi » — mécanismes et références

Ce document décrit les mécanismes système employés par le secteur `Instantanes` de K-GED. Les pages
officielles citées ont été lues avant l'écriture des adaptateurs ; chaque famille de commandes a son
double dans `tests/php/Instantanes/` pour que la logique soit prouvée sans privilège système.

## 1. Détection

Au démarrage de l'écran, `Ged\Instantanes\Plateforme` interroge le système avec `PHP_OS_FAMILY`, `stat`,
`findmnt`, `fsutil`/`vssadmin` et `command -v` (jamais un shell : les commandes sont passées en tableau
à `proc_open`, voir https://www.php.net/manual/en/function.proc-open.php). Le résultat est affiché en
pastilles : plateforme et système de fichiers, mécanisme d'instantané retenu, surveillance des
changements, état de l'audit « qui ».

## 2. Instantanés

### Windows — clichés du volume (VSS)

- Vue d'ensemble du service : https://learn.microsoft.com/en-us/windows-server/storage/file-server/volume-shadow-copy-service
- API VSS : https://learn.microsoft.com/en-us/windows/win32/vss/volume-shadow-copy-service-portal
- `vssadmin` : https://learn.microsoft.com/en-us/windows-server/administration/windows-commands/vssadmin
- classe WMI `Win32_ShadowCopy` : https://learn.microsoft.com/en-us/windows/win32/cimwin32prov/win32-shadowcopy
- méthode `Create` : https://learn.microsoft.com/en-us/windows/win32/cimwin32prov/create-method-in-class-win32-shadowcopy

K-GED crée un cliché client-accessible par WMI (`Get-CimInstance`/`Invoke-CimMethod`) et sait aussi
lire la liste par `vssadmin list shadows`. Le cliché est un volume en lecture seule ; la restauration
recopie le fichier depuis son `DeviceObject`. Un cliché VSS ne se crée qu'avec les droits
d'administrateur local ; à défaut K-GED bascule sur l'instantané applicatif et le dit.

### Linux — Btrfs, ZFS, LVM

- Btrfs, sous-volumes et clichés : https://btrfs.readthedocs.io/en/latest/btrfs-subvolume.html
  et https://man7.org/linux/man-pages/man8/btrfs-subvolume.8.html
- ZFS, clichés : https://openzfs.github.io/openzfs-docs/man/master/8/zfs-snapshot.8.html
- LVM, `lvcreate --snapshot` : https://man7.org/linux/man-pages/man8/lvcreate.8.html

Ordre de choix : Btrfs si la racine documentaire est un sous-volume Btrfs (`btrfs subvolume show`),
sinon ZFS si le jeu de données est visible (`zfs list`), sinon LVM si le volume logique est identifiable
(`findmnt`/`lvs`). Un cliché natif est en lecture seule ; un cliché LVM doit être monté pour être
parcouru, et K-GED le dit au lieu de rendre une liste vide.

### Repli — instantané applicatif

Quand aucun mécanisme natif n'est disponible (poste XFS, hébergement mutualisé, droits insuffisants),
K-GED écrit un **manifeste** de la bibliothèque dans `INSTANTANES_ROOT` (par défaut `var/instantanes`) :
chemin relatif, taille, date de modification et empreinte SHA-256 de chaque fichier. Les contenus sont
copiés dans un magasin d'objets adressé par empreinte (`blobs/ab/<sha256>`), donc un fichier inchangé
n'est jamais recopié d'un instantané à l'autre. La restauration lit le blob, sauvegarde d'abord le
fichier vivant sous `restaurations/<horodatage>/`, puis écrit de façon atomique.

## 3. « Qui a fait quoi »

### Windows — journal USN et audit d'accès aux objets

- Journal de modifications USN : https://learn.microsoft.com/en-us/windows/win32/fileio/change-journals
- `fsutil usn` : https://learn.microsoft.com/en-us/windows-server/administration/windows-commands/fsutil-usn
- événement 4663 : https://learn.microsoft.com/en-us/windows/security/threat-protection/auditing/event-4663
- événement 4660 : https://learn.microsoft.com/en-us/windows/security/threat-protection/auditing/event-4660
- audit d'accès aux objets : https://learn.microsoft.com/en-us/windows/security/threat-protection/auditing/audit-object-access
- audit du système de fichiers : https://learn.microsoft.com/en-us/windows/security/threat-protection/auditing/audit-file-system
- SACL : https://learn.microsoft.com/en-us/windows/win32/secauthz/system-access-control-lists

Le journal USN dit **quoi** et **quand**, jamais **qui**. Le « qui » vient des événements 4663/4660 du
journal Sécurité, qui exigent à la fois la stratégie d'audit « Audit File System » et une entrée SACL
sur le dossier. K-GED lit ces événements et les fusionne avec le relevé par chemin et par date. Le
journal USN est **détecté** (`fsutil usn queryjournal`) et annoncé comme disponible ; K-GED ne s'en
sert pas comme source d'événements, car sa sortie CSV ne donne que le nom de feuille et obligerait à
résoudre chaque identifiant parent — le relevé comparatif fournit des chemins relatifs fiables. Sans
SACL/audit actif, l'événement s'affiche « compte inconnu » et l'écran propose « Configurer
automatiquement » en expliquant les droits nécessaires (administrateur local, stratégie d'audit).

### Linux — auditd et notifications noyau

- `auditctl(8)`, règles `-w` : https://man7.org/linux/man-pages/man8/auditctl.8.html
- `audit.rules(7)` : https://man7.org/linux/man-pages/man7/audit.rules.7.html
- `ausearch(8)` : https://man7.org/linux/man-pages/man8/ausearch.8.html
- fanotify : https://man7.org/linux/man-pages/man7/fanotify.7.html et https://docs.kernel.org/filesystems/fanotify.html
- inotify : https://man7.org/linux/man-pages/man7/inotify.7.html et https://docs.kernel.org/filesystems/inotify.html

La règle `auditctl -w <bibliothèque> -p wa -k kged` journalise les écritures et changements
d'attributs. K-GED vérifie `auditctl -s` (audit activé) et `auditctl -l` (règle présente) ; s'il manque
la règle, la page le dit et propose de la poser. La pose à chaud exige root ; la persistance se fait
dans `/etc/audit/rules.d/kged.rules` avec `augenrules --load`, ce que K-GED explique sans l'exécuter à
l'insu de l'administrateur. fanotify et `inotifywait` sont **détectés** et annoncés comme disponibles ;
aucun démon n'étant permis (hébergement mutualisé, pas d'appel PHP long), la surveillance continue
réellement employée est un **relevé comparatif court** : il compare l'arbre au dernier manifeste,
écrit les événements dans `INSTANTANES_ROOT/evenements.ndjson`, et il est **planifié toutes les cinq
minutes** avec les instantanés (ligne cron ou tâche `schtasks`). Une veille noyau permanente par
fanotify/inotify nécessiterait un démon ou un travail CLI long, hors du cadre de ce lot.

## 4. Fusion avec le journal applicatif

Le journal d'audit de l'application (`SECURITE_DOSSIER/audit.ndjson`, ajout seul) est lu et fusionné :
dépôt, classement, nouvelle version, corbeille, restauration. La colonne **Par** distingue ainsi
`application`, `application → corbeille`, `scanner` et `disque · <poste>`. Les événements identiques
(même chemin, même action, même fenêtre de quelques secondes) sont fusionnés : l'action de
l'application est conservée et l'auteur est nommé.

## 5. Planification et exploitation

- `php tools/instantanes/prendre.php [--env=<fichier>]` : prend un instantané (même service que le bouton).
- `php tools/instantanes/relever.php [--env=<fichier>]` : relève les changements (relevé comparatif
  court). `--env` désigne la configuration de l'instance (même effet que `GED_ENV`), lue avant toute
  construction de `Config` : c'est ce que portent les tâches planifiées, qui n'ont ni shell ni
  environnement.
- Windows : deux tâches posées par « Poser la tâche » (`\GED\<base>-instantanes` et
  `\GED\<base>-surveillance`), enregistrées à partir de leur **définition XML**
  (`schtasks /Create /XML`) : `<Command>` et `<Arguments>` y sont séparés, donc la commande ne
  traverse ni shell ni `/TR` (défaut du 10.12.2026 : `escapeshellarg()` supprimait les guillemets
  internes et la tâche sortait en code 1). Commande posée :
  `"<php>" "<racine>\tools\instantanes\prendre.php" --env="<fichier d'instance>"`, et
  `relever.php` toutes les cinq minutes ; sans fichier d'instance, aucun `--env` n'est ajouté.
- Linux : deux lignes cron posées par « Poser la tâche », préfixées par la configuration de
  l'instance : `0 * * * * cd <racine> && GED_ENV=<fichier> php tools/instantanes/prendre.php` et
  `*/5 * * * * cd <racine> && GED_ENV=<fichier> php tools/instantanes/relever.php`.
- « Arrêter la planification » retire la tâche ou les deux lignes ; le relevé est borné (5000 fichiers
  par défaut) pour rester un travail court sur hébergement mutualisé.

Aucune suppression de donnée utilisateur : la rétention marque les instantanés hors fenêtre, elle ne
les efface pas. Les sauvegardes de restauration et le journal sont conservés.

## Crash-test de restauration (HE-058, joué le 09.12.2026)

Objectif : prouver qu'une **vraie perte** sur le disque est réparable, pas seulement qu'un instantané
existe. `tools/recette/crash-test-instantanes.php` crée un fonds synthétique déterministe, prend un
instantané applicatif, puis simule la panne hors application : **30 % des fichiers supprimés, 10 %
écrasés**. La restauration est vérifiée **fichier par fichier par SHA-256**.

| Palier | Fichiers | Supprimés (30 %) | Écrasés (10 %) | Empreintes identiques | Écarts | Durée |
|---|---:|---:|---:|---:|---:|---:|
| Suite unitaire (`CrashTestInstantanesTest`) | 20 | 6 | 2 | 20/20 | 0 | ~2 s |
| Suite unitaire, échelle dossier | 200 | 60 | 20 | 200/200 | 0 | ~3 s |
| Passe manuelle, échelle fonds | 2000 | 600 | 200 | **2000/2000** | **0** | 27 s |

Surveillance, pour chaque changement : quoi (chemin, dossier, action, taille), quand (horodatage ISO),
par quelle source (`disque · <poste>`), et **qui** quand l'audit système est actif — sinon « compte
inconnu », nommé au lieu d'être inventé. `--graine` fixe la sélection : deux exécutions rendent la
**même** sélection (assertion de l'oracle) ; `--nettoyer` efface le bac à sable.

**Reste hors de ce test** : la restauration depuis un **cliché de volume** (VSS sous Windows,
btrfs/zfs sous Linux). Elle dépend de l'administrateur et de la configuration du serveur, pas du code :
`Plateforme::detecter()` la déclare « non configurés » sur ce poste (`vssadmin` présent, aucun cliché).
L'instantané applicatif, lui, est prouvé aux trois paliers ci-dessus.
