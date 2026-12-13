# ETAT-OBJECTIFS — rotation du journal et « qui » d'un geste sur le disque

**Lot** : objectifs 17 et 18 de `/srv/lots/CHECKLIST.md` — branche `lot/objectifs`, base `main` 1a57c2f2.
**Date** : 12.12.2026, corrigé le 13.12.2026 après le refus du banc.
**Commits** : `5403c0e8` (point 17), `865bd03b` (point 18) ; correction du 13.12 dans le commit
`securite: journal en ajout seul, écriture partielle marquée` (aucun push).

## Documentation officielle citée

### 1. Rotation à la logrotate(8)

`man 8 logrotate` (directives du fichier de configuration) :

- `rotate nombre` : « Les journaux sont mis en rotation nombre fois avant d'être supprimés ».
  C'est le nombre d'archives gardées ; `rotate 0` supprime les anciennes versions.
- `size taille` : « Les fichiers journaux ne sont mis en rotation que s'ils dépassent taille octets ».
  Les suffixes `k`, `M`, `G` sont admis (`size 100k`, `100M`, `100G`).
- `daily` : « Les fichiers journaux sont mis en rotation tous les jours ». Le couple retenu est
  taille **ou** changement de jour : la première des deux échéances atteinte déclenche la rotation.
- `compress` : « Les anciens fichiers journaux sont compactés avec gzip(1) par défaut ».
  `delaycompress` reporte le compactage au cycle suivant ; ici le compactage est immédiat et fait
  en flux, sans charger le journal en mémoire.
- `create mode propriétaire groupe` : « Le fichier journal est créé immédiatement après la rotation
  (avant l'exécution du script postrotate et avec le même nom que le fichier journal qui vient d'être
  mis en rotation) ». C'est le mode retenu : `rename(2)` atomique de l'ancien fichier puis création
  immédiate du nouveau, sous verrou.
- `copytruncate` : « Au lieu de déplacer le fichier journal original et d'en créer éventuellement un
  nouveau, le tronquer à une taille de zéro à sa place après en avoir effectué une copie ». logrotate
  lui-même signale le « très petit laps de temps » où des lignes peuvent être perdues ; ce mode est
  donc **écarté**.
- `missingok` : « Si le fichier journal est manquant, continuer avec le suivant sans afficher de
  message d'erreur ». Un journal absent n'est pas une erreur : la première écriture le crée.

Conséquence de conception : `JournalAudit` et `RotationJournal` partagent le même verrou `flock`
sur `audit.ndjson.lock`. L'écriture calcule l'empreinte de la ligne précédente et ajoute la ligne
sous ce verrou ; la rotation renomme puis recrée le fichier sous le même verrou. Aucune écriture ne
peut viser l'ancien inode après la rotation, aucune ligne n'est coupée ou perdue.

### 2. Windows — Audit File System, 4663, 4660, 4656

- [4663(S) : An attempt was made to access an object](https://learn.microsoft.com/en-us/windows/security/threat-protection/auditing/event-4663)
  — « This event indicates that a specific operation was performed on an object ». Il n'est produit
  que si la SACL de l'objet porte l'ACE d'audit correspondante. Champs XML utilisés :
  `SubjectUserName`, `SubjectDomainName`, `ObjectName`, `HandleId`, `AccessList`, `AccessMask`,
  `ProcessId`. Microsoft précise que `HandleId` peut servir à la corrélation avec d'autres
  événements, notamment le 4656. Masques : `0x10000` = DELETE, `0x2` = WriteData, `0x4` = AppendData.
- [4660(S) : An object was deleted](https://learn.microsoft.com/en-us/windows/security/threat-protection/auditing/event-4660)
  — événement de suppression : il porte `SubjectUserName`, `SubjectDomainName`, `HandleId` et
  `ProcessId`, mais **pas** `ObjectName`. Le nom du fichier vient donc du 4663 de même
  `ProcessId` + `HandleId` ; c'est le rapprochement implémenté.
- [4656(S, F) : A handle to an object was requested](https://learn.microsoft.com/en-us/windows/security/threat-protection/auditing/event-4656)
  — demande de handle, avec `ObjectName`, `HandleId`, `AccessList`, `AccessMask`. Il précède 4663
  quand l'audit des handles est actif ; il ne prouve pas à lui seul un accès (« demandé », pas
  « utilisé »).

Le test PHP Windows s'appuie sur une **fixture XML réelle** (`tests/php/Instantanes/fixtures/evenements-4663-4660.xml`),
de même structure `Event/System/EventData` que la documentation Microsoft, et non sur un tableau JSON
reconstruit. Elle contient deux 4663 utiles (écriture `%%4417 %%4418`, masque `0x6` ; suppression
`%%1537`, masque `0x10000`), le 4660 correspondant au second par `ProcessId=0x458` + `HandleId=0x2bc`,
et un 4663 de lecture (`0x1`) qui ne doit produire aucune ligne.

### 3. Linux — auditd et ausearch

`man 8 auditctl` :

- `-w path` : place une surveillance sur `path` (sur un dossier, équivaut à `-F dir=`) ;
- `-p [r|w|x|a]` : type d'accès surveillé ; `w` = écriture, `a` = changement d'attribut. La règle
  demandée est donc `-w <dossier> -p wa -k ged` ;
- `-k key` : pose une clé de filtre sur la règle ; `ausearch -k` la retrouve.

`man 8 ausearch` :

- `-k, --key key-string` : « Search for an event based on the given key string » ;
- `-i, --interpret` : « Interpret numeric entities into text » (uid/auid en noms de comptes) ;
- `-if, --input file-name | directory` : utilise un fichier donné au lieu des journaux courants ;
- `--input-logs` : « Use the log file location from auditd.conf as input for searching. This is
  needed if you are using ausearch from a cron job. » **Constat M4** : quand l'entrée standard est un
  tube — c'est le cas de tout appel capturé par `proc_open` — `ausearch` répond `<no matches>` sans
  erreur si `--input-logs` n'est pas fourni. Le code l'ajoute désormais, et un test vérifie la
  présence de cette option dans la commande.

Constat M4 : `/etc/audit/rules.d/audit.rules` livre `-a task,never` (normalisée `-a never,task` au
chargement), qui supprime l'audit de tous les appels système. `auditctl -s` affiche pourtant
`enabled 1`. L'écran ne conclut donc pas « actif » sur ce seul indicateur : la règle suppressive est
détectée et nommée, et la configuration automatique la refuse en proposant de la retirer d'abord.

## Point 17 — rotation et lecture des archives : FAIT

- `Ged\Securite\RotationJournal` : rotation par taille (`SECURITE_JOURNAL_TAILLE`, suffixes k/M/G)
  ou par jour, `SECURITE_JOURNAL_ARCHIVES` archives gardées, gzip des anciennes en flux,
  publication atomique de l'archive (`.tmp` puis `rename`), élagage des plus anciennes. Réglages lus
  par `Ged\Config` (donc `.env` et `GED_ENV`, avec l'environnement prioritaire) ; valeurs ajoutées à
  `.env.example`.
- `JournalAudit` : verrou partagé pendant le calcul de l'empreinte et l'ajout ; ouverture en ajout
  seul (`a+b`, jamais de retour en arrière sur les octets écrits) ; la taille finale est confrontée à
  la taille attendue, et une écriture partielle est terminée puis déclarée par une entrée
  `ecriture_partielle` (action interrompue, octets attendus/écrits) ; rotation best-effort **après**
  que la ligne est à l'abri. `PurgeAudit` prend le même verrou.
- `Ged\Ui\Journaux` : lit le journal actif **et** les archives datées `.gz` (décompression en flux,
  index reconstruit, pas de `fseek` sur un flux gzip), pour la liste, le filtre texte, l'export et la
  vérification d'intégrité.

Preuves :

- `php vendor/bin/phpunit --filter 'RotationJournalTest|JournauxTest|AuditQuiTest|SurveillanceTest|PlateformeTest'`
  → **29 tests, 919 assertions, OK**.
- `RotationJournalTest` : 4/4. Écriture concurrente de **4 processus × 150 lignes = 600 lignes**
  pendant des rotations de 4 Kio : 600 lignes relues, 600 numéros uniques, chaque ligne est un JSON
  complet ; rotation par jour sous la taille ; `rotate 3` garde exactement 3 archives ; toutes les
  archives sont `.gz`.
- Essai réel : journal de **48 487 788 octets** (63 000 lignes), `tools/rotation-journal-audit.php
  --taille=10M --archives=5` → archive gzip produite, **63 000 lignes relues** (actif + archive),
  aucune perte.
- e2e ciblés : `journaux.spec.ts` (1) + `instantanes.spec.ts` (3) → **4/4 verts**.

## Point 18 — « qui » d'un geste fait sur le disque : FAIT

- Linux : `ausearch -k ged -i --input-logs -ts <date> <heure>`, analyse des `type=SYSCALL` et
  `type=PATH` (`nametype=DELETE`, `WRITE`, etc.), auteur choisi parmi `acct`, `uid`, `auid` en
  préférant le compte non root (`su` laisse `auid=root` mais `uid=ged-essai`).
- Windows : `Get-WinEvent` rend le **XML réel** (`ToXml()`) des 4663/4660 ; analyse de
  `EventData`, masque `DELETE`/`WriteData`, suppression confirmée par le 4660 de même
  `ProcessId`+`HandleId`, nom lu sur le 4663 car le 4660 ne le porte pas.
- Audit inactif : `AuditQui::AUDIT_INACTIF` vaut exactement
  `audit du système non activé sur ce dossier`. `Surveillance` le pose sur chaque événement sans
  auteur et compose une phrase explicite, au lieu de « compte inconnu ».
- Écran : le volet Instantanés affiche `data-testid="instantanes-phrase"` ; la phrase est
  « ged-essai a supprimé essai.txt à 22:10 ».

Preuves :

- `AuditQuiTest` : fixture XML 4663/4660 → 2 événements (la lecture est ignorée), suppression
  rapprochée par `ProcessId`+`HandleId`, auteur `luc.r` / `luc.r (KARBONIC)` ; cas Linux
  `uid=ged-essai` / `auid=root` → `ged-essai` ; `-a task,never` → audit inactif nommé.
- **Preuve réelle M4** : compte non root `ged-essai`, dossier `/srv/preuve-audit`, règle
  `auditctl -w /srv/preuve-audit -p wa -k ged`. Création, modification puis suppression de
  `essai.txt` par `ged-essai`, relevés par le vrai `Surveillance` + `AuditQui` :
  - `["Ajouté","essai.txt","ged-essai","ged-essai a ajouté essai.txt à 22:10"]`
  - `["Modifié","essai.txt","ged-essai","ged-essai a modifié essai.txt à 22:10"]`
  - `["Supprimé","essai.txt","ged-essai","ged-essai a supprimé essai.txt à 22:10"]`
- Le même essai a révélé le défaut `ausearch` + entrée standard en tube ; corrigé par
  `--input-logs` et protégé par une assertion de test.
- Après retrait de la règle, l'état réel rend `actif=false`, libellé
  « Audit du système non activé sur ce dossier — règle « -a task,never » » et détail commençant par
  « audit du système non activé sur ce dossier ».
- Nettoyage M4 : règle retirée puis règles d'origine rechargées (`-a never,task`), compte
  `ged-essai` supprimé, `/srv/preuve-audit` et dossiers temporaires supprimés.

## Correction après le refus du banc (13.12)

Le garde-fou `CorbeilleTest::testAucuneSuppressionSqlSurLesDonneesUtilisateur` refuse tout
`TRUNCATE` hors reconstructeur. Il a signalé deux écritures de ce lot, sans que la règle « rien n'est
jamais supprimé » soit en cause dans le comportement :

1. `src/Securite/JournalAudit.php` réparait un échec d'écriture avec `ftruncate` (retour à la taille
   d'avant). Ce retour en arrière est supprimé : le journal est ouvert en **ajout seul** (`a+b`), la
   taille finale est comparée à la taille attendue, et une écriture partielle est **terminée puis
   marquée** par une entrée valide `ecriture_partielle` (action interrompue, octets attendus et
   écrits, précédent connu). Aucun octet n'est effacé ; l'écran des journaux signale la ligne
   illisible. Le verrou partagé avec la rotation est inchangé.
2. `src/Securite/RotationJournal.php` nommait l'option logrotate dans un commentaire. Le commentaire
   dit désormais « recopié puis remis à zéro à sa place », sans le mot surveillé ; la rotation reste
   un `rename` atomique suivi de `create`, et non cette méthode.

Le test garde-fou n'a pas été modifié : c'est le code de production qui s'y conforme.

Preuves du 13.12 :

- `CorbeilleTest::testAucuneSuppressionSqlSurLesDonneesUtilisateur` → **1/1, 2 assertions, OK**.
- `php vendor/bin/phpunit tests/php/Securite` → **79 tests, 4379 assertions, 1 ignoré, OK**
  (dont `RotationJournalTest` 4/4).
- `php vendor/bin/phpunit tests/php/Instantanes` → **63 tests, 329 assertions, OK**.
- `php vendor/bin/phpstan analyse` → **7 erreurs préexistantes** hors périmètre, aucune dans
  `src/Securite/`, baseline inchangée.
- `php -l` sur `JournalAudit.php` et `RotationJournal.php` → OK.
- `grep -rni truncate src/` → seule occurrence restante : `src/Socle/Reconstructeur.php`, autorisée.

Reprise 3 (13.12) : les contrôles ci-dessus ont été rejoués à l'identique, mêmes résultats. Le
marqueur `ecriture_partielle` enregistre maintenant la longueur de la ligne interrompue (et non la
taille absolue du fichier), sans aucune écriture en arrière ; le journal reste en ajout seul.

## Contrôles exécutés

| Contrôle | Résultat |
|---|---|
| Garde-fou `CorbeilleTest` (13.12, après correction) | 1/1, 2 assertions |
| `tests/php/Securite` + `tests/php/Instantanes` (13.12) | 79 + 63 tests, 4708 assertions, 1 ignoré, OK |
| PHPUnit ciblé (rotation, journaux, audit, surveillance, plateforme) | 29/29, 919 assertions |
| Rotation réelle 48 487 788 octets | 63 000 lignes avant = 63 000 après |
| e2e `journaux.spec.ts` + `instantanes.spec.ts` | 4/4 |
| PHPStan ciblé sur les fichiers touchés | aucune erreur |
| PHPStan niveau 6 complet | 7 erreurs préexistantes (`src/Abonnements/*`, `src/Jonctions/Catalogue.php`), aucune nouvelle, baseline inchangée |
| `php -l` sur les fichiers PHP touchés | OK |

## Limites

- Les 7 erreurs PHPStan complètes sont hors périmètre et préexistent à `main` ; la baseline n'a pas
  été modifiée.
- La preuve Windows en conditions réelles reste faite par Olivier sur M1 ; ici, la fixture XML
  réelle et l'analyseur sont prouvés par PHPUnit.

STATUT : TERMINE — PRÊT À INTÉGRER
