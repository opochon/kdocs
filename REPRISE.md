# K-GED — reprise (16.12.2026, 17 h 30)

Point d'entrée unique pour reprendre la GED. Règles de travail : `AGENTS.md`. Seuils RC : `docs/REGLES-RC.md`.
Ce fichier remplace la version du 08.12 (moteur « classique », branche `v2`, fabrique M2/M3 : tout cela est terminé).

## Où est quoi

| Élément | Emplacement |
|---|---|
| Dépôt central | M4 (GMKtec) `/srv/ged.git` (nu), **une seule branche : `main`** |
| Copie de référence | M1 `F:\DATA\DEVELOPPEMENT\GEDv2`, `main`, suit M4 en avance rapide puis pousse sur GitHub (tâche `\GEDv2-sauvegarde-push`, chaque heure) |
| GitHub | `opochon/kdocs`, `main` seul (`v2` retirée le 16.12, entièrement contenue dans `main`) ; tâche `\GED\relais-v2-vers-M4` = GitHub → M4, `main` seulement |
| Instance d'Olivier | http://k-ged.localhost/ (M1, WAMP sert directement la copie de référence), base `kged_local`, fonds `C:\ged-local\fonds`, réglages `C:\ged-local\instance.env` (variable `GED_ENV`) |
| Instance M4 | `k-ged2.local` : `/srv/ged-k2`, redéployée depuis `/srv/ged.git` toutes les 5 min (`/usr/local/bin/k-ged2-deployer`), base `kged_m4`, `/srv/ged-k2.env` ; recette `k-ged2r.local`, base `kged_recette` |
| IA locale | M4, derrière haproxy : 9091 = alias `kged-classement` (**Gemma 4 26B-A4B**, Q6), 9092 = `lightonocr-2-1b`. M1 les joint par tunnel en 127.0.0.1 (tâche `\GED\tunnels-gmktec`). Réglages de référence : `/srv/lots/rapport-bancreel.md` |
| Lots | M4 `/srv/lots/<lot>`, lancés par `/usr/local/bin/dc-but <id> <port> <minutes> <objectif>` (DeepCode, mode objectif) ; état `ETAT-DC-<id>.md`, journal `/root/dc-<id>.log`, rapports `/srv/lots/rapport-*.md` |
| Tests (base) | `gedv2_test` uniquement (`phpunit.xml`), jamais l'instance |

**Porter un correctif depuis M1** : commit sur `main`, `git push gmktec:/srv/ged.git main`, puis `git push origin main`.
Jamais de branche durable : un lot travaille sur `lot/<id>` dans son dossier, puis il est intégré dans `main` et son dossier est retiré.

## Contrôles

| Contrôle | Commande | État au 16.12 |
|---|---|---|
| Analyse statique | `php -d memory_limit=4G vendor\bin\phpstan analyse` (niveau 6) | **0 erreur** (`ac449af1`) |
| Tests | `php -d memory_limit=4G vendor\bin\phpunit` | voir « Mesures du 16.12 » plus bas |
| Code mort | `php -d memory_limit=4G vendor\bin\phpstan analyse -c phpstan-mort.neon` | à rejouer avant RC1 |
| Interface | un seul moteur de rendu (`templates/maquette`, `templates/cadre`) ; une seule feuille `public/assets/css/kg.css` | l'écran classique est retiré ; 7 feuilles mortes retirées le 16.12 ; `fluent-ged.css` reste, car le seul utilisateur est la page de test de `tests/e2e/cadre-v5.spec.ts` (à basculer sur `kg.css`, puis à retirer) |

## Porte RC1

Une RC1, c'est « ça tourne chez moi correctement », sur installation neuve et sur des documents dont on connaît la réponse.

- **Répétition n° 2** (`/srv/lots/rapport-rc2.md`, 16.12, 00 h 09) : **OUI** sur tous les seuils (0 perte, 0 doublon, 0 original déplacé, 0 erreur auto-validée, 81 % et 85 % d'auto-validation). Contre-expertise à l'aveugle concordante (`/srv/lots/contre-rc2.md`).
- **Répétition n° 3** (`lot/dc-rc3`, lancée le 16.12 à 16 h 42, 240 min max.) : installation neuve par l'installateur seul ; 10 vraies factures (sans apprentissage), 69 PDF et 69 scans image ; **pose sur un serveur de fichiers de 3 000 fichiers** : indexation complète, premier instantané, sauvegarde SFTP vérifiée, suppression et modification côté serveur détectées (qui, quand) puis restaurées, restauration depuis SFTP vérifiée par SHA-256. Verdict attendu : `/srv/lots/rapport-rc3.md`.
- **Répétition « Waelti simulé »** (`lot/dc-waelti`, lancée le 16.12 à 17 h 40, 300 min max., objectif `/srv/lots/obj-waelti.txt`) : décision d'Olivier du 16.12 — la RC1 inclut les **workflows de bout en bout**, l'**apprentissage** et les **droits**, et rien ne se joue chez Waelti qui n'ait été simulé ici. Banc : AD Samba « WAELTISA » (stephane, catherine, valerie, david, sandra, svc-ged), partage bricolé (« 01 Fournisseurs », « 09 Divers », ~600 fichiers, surtout des Excel), sous-dossier « Scans ». Scénarios : pose, règles déduites de l'arborescence existante, 30 factures simulées + 10 réelles, corrections retenues, circuit facture dessiné dans l'éditeur visuel (contrôle par catherine, approbation par stephane au-delà de 1 000 CHF), droits de chaque compte sur chaque surface, versions Excel, restauration SFTP. Oracle écrit avant toute mesure (`/srv/lots/waelti-sim/attendu/`). Verdict : `/srv/lots/rapport-waelti-sim.md`, avec le pas-à-pas à rejouer tel quel sur WAELTIGED01.
- **RC1** = rc3 OUI **et** « Waelti simulé » OUI, puis contre-expertise à l'aveugle des deux. La pose réelle sur WAELTIGED01 vient seulement après.- **Si les deux répétitions sont OUI partout** : `produit.json` passe en RC1, puis tag de version sur `main`, puis contre-expertise à l'aveugle de rc3 (comme rc2).
- Juste après rc3, la tâche `\GED\kged_local-reclasser-gemma` repasse les 56 pièces « À traiter » de k-ged.localhost par Gemma (essai à blanc, puis application), une seule fois. Rapports dans `C:\ged-local\gouvernance\`.

## Reste avant RC1 — inspection externe du 16.12 confrontée au dépôt

| Prio | Point de l'inspection | État réel |
|---|---|---|
| P0 | Restauration après destruction ou corruption | couvert par rc3 (suppression, modification et restauration SFTP vérifiées) |
| P0 | Cloisonnement des droits sur les sources distantes | **à faire** : test dédié (règle unique `DroitsDossiers` déjà prouvée sur explorateur, recherche, aperçu, téléchargement et API) |
| P0 | Mise à jour d'une installation existante sans perte | **à faire** : installer la version rc2, y déposer des documents, mettre à jour vers `main`, puis comparer empreintes, réglages et comptes |
| P1 | Tests ignorés | 41 marques `skip`/`fixme` dans `tests/` : à trier (supprimer l'obsolète, réactiver le reste) |
| P1 | Signature Authenticode des connecteurs Windows | nécessite un certificat de signature de code (achat) |
| P1 | Microsoft 365, Google Drive, kDrive en réel | après RC1, sur ses gros lots réels, sans copie ni explosion du disque |
| P1 | Mesure consolidée du classement | rc3 la produit sur les trois corpus (réel, PDF, scans) |
| — | « 2 échecs PHPUnit, 7 erreurs PHPStan » (`LOT-ETAT.md`) | PHPStan : 0. PHPUnit : voir mesures |
| — | « 9 feuilles CSS » | une seule chargée par l'application (`kg.css`) ; 7 mortes retirées ; `fluent-ged.css` ne sert plus qu'à un test e2e |
| — | Documents de reprise désynchronisés | ce fichier fait foi ; les états de lots anciens sont rangés sous `docs/rapports/lots/` |

Constat complémentaire : `public/assets/js/ui/accueil-maquette.js` pose des styles en ligne (`style.cssText`, couleurs codées en dur). Ces styles sont à ramener dans `kg.css` lors du chantier ergonomique.

## Après RC1 — ergonomie vers 10/10 (avis externe du 16.12)

Principe retenu : pas de refonte, pas de nouvelles fonctions visibles ; on fait évoluer les composants existants dans le framework.
On garde l'identité actuelle (bleu, dossiers jaunes, arborescence, densité, sobriété).

1. **Inspecteur documentaire unique**, commun à Documents, Recherche, Favoris et Corbeille : aperçu, métadonnées, versions, droits effectifs, liens.
2. **Validation par exception dans À traiter** : un champ sûr ne demande rien, un champ incertain est mis en évidence et renvoie à sa zone dans le document. Raccourcis clavier (Ctrl+Entrée valider et suivant, Alt+flèches, Tab champ incertain suivant).
3. **Mémoire du contexte** : retour à la même position, sélection conservée au rafraîchissement, colonnes (largeur, ordre, visibilité) mémorisées.
4. **Recherche** : facettes avec compteurs, extraits, raison de la correspondance, accès à la page concernée.
5. **Administration par responsabilité** (accès, organisation, ingestion, connexions, protection, maintenance) ; Instantanés à deux niveaux : synthèse pour le patron, détail technique replié.
6. **Accueil orienté travail** (à faire, en cours, récents, dossiers habituels) ; l'état technique est réservé à l'administrateur.
7. **Smartphone** : photo multipage, recherche, consultation, validation, et rien de plus.
8. **Recette ergonomique mesurable** sur 1366 × 768 : retrouver un document connu en moins de 5 s, valider en une action, traiter un lot sans souris, restaurer une version en moins de 15 s.

Deux points à arbitrer avant de lancer le chantier, car ils contredisent des décisions déjà prises :
- **« Mes tâches »** dans Workflows : Olivier ne l'a jamais demandé (le flux voulu est ingestion → classement → classement automatique).
- **Éditeur de workflows** : l'avis le place en dernier et sans éditeur nodal ; Olivier a demandé le 14.12 que l'éditeur visuel fonctionne et que les workflows soient déduits de l'existant.

## Ménage en attente (M4 `/srv/lots`, 4 Go)

Vérifié le 16.12 : tous les lots git sont intégrés dans `main` (y compris les 13 commits rebasés de `dc-apercu`, `dc-apprentissage`, `dc-auth`, `dc-contextuel`, `dc-editeur`, `dc-pose` et `dc-sources`).
Les copies non git (`integ-*`, `fiabilite*`, `regles`, `ui-dc`, etc.) sont d'anciennes copies de code.
`codex-ui` contient 34 modifications du 14.12 jamais commitées, déjà couvertes par le lot `dc-classes` intégré depuis.
À conserver : `dc-rc3`, `rc3-work`, `corpus-reel`, `corpus-scans-image`, `contre-rc2`, les rapports et objectifs.

## Mesures du 16.12
- **PHPStan niveau 6** : 0 erreur après `ac449af1` (la seule erreur venait de l'annotation des instantanés du jour).
- **PHPUnit sur M1 (Windows, WAMP PHP 8.4)** : 2 329 tests, 32 510 assertions, 40 erreurs, 43 échecs, 16 ignorés, en 12 min.
  La grande majorité vient de l'environnement de M1 et non du code : extension `sodium` absente du PHP de WAMP (24 cas, annuaire),
  tests de l'installateur Ubuntu qui exigent `bash` (une quinzaine), garde-fou disque (M1 n'a plus que 25 Go libres, 5,4 %),
  liens symboliques et noms de fichiers interdits sous Windows, SFTP.
  **La suite de référence se joue sous Linux sur M4.** Elle se rejoue sur `main` juste après rc3, qui utilise la même base de test.
  Les cas qui resteront rouges sous Linux deviennent chacun un petit lot.
  À regarder en priorité même sous Windows : `MaquetteFournisseurMainTest` (index absent), `DdlHorsHttpTest` (le schéma ne doit jamais
  se poser depuis une requête), `PlafondRequetesTest`, `ModeleWorkflowsTest`, `DossiersVidesTest`.
- **IA** : l'instance d'Olivier visait encore `qwen3-30b-a3b`, que M4 ne sert plus ; elle est réalignée sur M4 (`kged-classement` = Gemma,
  délai 180 s, raisonnement coupé ; ancienne configuration gardée en `instance.env.avant-ia-*`). L'affichage « en attente » du moteur
  local vient d'un défaut de `verifier-niveaux` corrigé par rc3 (`2aef22b9`), qui reste à intégrer dans `main`.
- **Après le verdict rc3, dans l'ordre** : intégrer `lot/dc-rc3` dans `main` (rebase sur `main`, tests ciblés), suite PHPUnit complète sous
  Linux, puis repassage Gemma des pièces « À traiter » (automatique), puis RC1 si tout est vert.
## Point du 16.12, 21 h

- **rc3 : OUI sur tous les seuils** (`/srv/lots/rapport-rc3.md`). Vraies factures : 10/10 auto-validées, 0 erreur. PDF : 61/69 (88 %), 0 erreur. Scans : 60/69 (87 %), 0 erreur. 148/148 originaux intacts, 148/148 PDF/A. Pose : 3 100/3 100 fichiers indexés, 0 fichier source modifié, restaurations exactes au SHA-256, y compris depuis SFTP.
  Les 3 correctifs (sonde IA, délai de pose à 900 s, chemin d'une pièce de source externe dans À traiter) sont intégrés dans `main` (`e4eaabb3`) : 305 tests verts sous Linux, PHPStan 0. Contre-expertise à l'aveugle lancée (`lot/cl-contre3`, résultat dans `/srv/lots/contre-rc3.md`).
- **Restes de rc3 hors seuils**, à traiter en petits lots :
  - un aperçu direct d'une pièce de source externe répond 404 quand le `.meta.json` manque ;
  - le « qui » d'un geste fait directement sur le serveur n'est pas attribuable sans `auditd` (à documenter dans l'installateur, et à proposer à la pose) ;
  - le libellé du chemin de la copie de version écrasée est tronqué lors d'une restauration externe.
- **Repassage Gemma de k-ged.localhost : fait.** Sur les 56 pièces, 37 ont été reclassées et 26 rangées ailleurs ; 0 erreur ; 946 fichiers avant et après, empreintes identiques. 13 restent sans émetteur faute de source lisible corroborée, ce qui est voulu.
  Défaut relevé : 74 avertissements PHP dans `yiisoft/db` (`replacePlaceholders`, paramètres positionnels dont les clés ne commencent pas à 0) pendant l'écriture. Ils sont absents en essai à blanc et dans les tests. Petit lot à faire : reproduire sur une copie de base sous Linux, trouver l'appel, corriger avec un test.
- **« Waelti simulé »** : en cours. Scénarios 1 et 2 OUI (pose 600/600, partage inchangé ; apprentissage 8/8 règles exactes, modifiables dans l'éditeur). Défauts corrigés en route : installateur sans `--ad-base-dn`, en-tête `Authorization` perdu entre Apache et PHP-FPM, À traiter sur les sources montées, dossier Scans non masqué, fuite de chemin par `/explorateur/acces?dossier=Scans`.
- **La suite PHPUnit complète sous Linux sur `main`** se joue après « Waelti simulé », qui utilise la même base de test.
- **M1** : le disque C: n'a plus que 24 Go libres (F: en a 2,5 To). Il y a 372 processus, dont des dizaines de sessions Claude et Node ouvertes depuis la veille. C'est la cause probable des échecs `getaddrinfo() thread failed` vers GitHub.
## Point du 16.12, 23 h

- **« Waelti simulé » : FAIT, OUI sur les 6 scénarios** (`/srv/lots/rapport-waelti-sim.md`) : 600/600 indexés sans modifier le partage, apprentissage 8/8, 40/40 scans et 3/3 corrections, circuit facture 40/40 (13 refus nommés), droits 30/30 avec rejeu des fuites du 11.12, versions Excel et restaurations exactes. Contre-expertise à l'aveugle en cours (`lot/cl-contrewl`, `/srv/lots/contre-wl.md`).
- **Intégration** : les 14 commits de Waelti entrent en conflit avec le correctif rc3 d'À traiter (même résolution de chemin des sources externes). Le lot `lot/dc-integwl` les rejoue sur `main` en gardant les deux comportements, chacun prouvé par son test ; je pousse après vérification.
- **Canal de mise à jour** : le lot `lot/dc-maj` (catalogue signé sur karbonic.net, suivi des téléchargements, mise à jour avec retour arrière automatique) est en cours. Preuves exigées sur une installation existante. **Condition de la pose chez Waelti.**
- **Pose chez Waelti (jeu à blanc, sans accès utilisateur)** : au plus tôt le 17.12 au soir, si les trois lots sont OUI. Mesuré le 16.12 : PROD de node00 avec 798 Go libres, 24 Go de RAM libres sur 94 ; WAELTIGED01 a 4 vCPU, 6 Go et des disques de 40 et 200 Go, et Ubuntu n'y est pas encore installé. En attente de l'accord d'Olivier : lire les droits NTFS de `svc-ged` sur `entreprise` et `scan` (SRVRDP01), et démarrer la VM.
- **« Qui a modifié quoi »**, sans stratégie de groupe ni service Windows : propriétaire NTFS (création), fichiers de verrou Office `~$` (modification), sessions relevées par NETWATCH (attribution probable), suppression horodatée avec les personnes connectées à ce moment. À construire en lot après la pose.
## Point de nuit, 17.12, 4 h

- **« Waelti simulé » intégré dans `main` (`6b3c05da`)** : les 14 commits plus un correctif d'intégration, avec une résolution unique du conflit rc3/Waelti dans À traiter. Tests rejoués par le pilote sous Linux : 805 tests et 9 935 assertions verts, PHPStan 0. M4, M1 et GitHub sont alignés.
- **Contre-expertise de « Waelti simulé » : OUI avec réserves** (`/srv/lots/contre-wl.md`). Aucun seuil ne tombe, mais le rapport de l'agent passait sous silence :
  - un émetteur faux (S30, « SA » au lieu de « AG ») et des variantes d'accent (« Brico Depot ») ;
  - 3 dossiers de vraies factures sur 10 qui diffèrent de l'oracle par la casse ou la ponctuation ;
  - 16 règles de correction parasites ;
  - un premier instantané qui ne couvre pas la source ;
  - aucune trace durable des modifications faites hors GED ;
  - des refus `controle→approbation` non testés, et `/taches` en 403.

  Lot `lot/dc-reswl` lancé pour tout corriger, avec un rejeu sur installation neuve contre l'oracle.
- **Canal de mise à jour (`lot/dc-maj`) : NON intégré.** Il a annoncé 124/124, mais le commit `5fa3a72f` avait retiré deux contrôles : le résultat « réussie » dans `derniere.json`, et la version cible affichée dans le test e2e. Lot `lot/dc-majfix` lancé : les contrôles sont rétablis, et c'est le code qui doit les satisfaire. Une contre-expertise à l'aveugle suivra.
- **Pose chez Waelti** : toujours suspendue à `majfix` et à sa contre-expertise, à `reswl`, et à l'accord d'Olivier (lecture des droits de `svc-ged`, démarrage de WAELTIGED01).
## Point du matin, 17.12, 8 h

- **Réserves de « Waelti simulé » corrigées et intégrées** (`lot/dc-reswl`, 11 commits) :
  - l'instantané couvre la source (registre complet, 600/600) ;
  - les modifications faites hors GED sont persistées, avec un « qui » certain ou probable ;
  - un canon unique par émetteur fixe aussi le nom du dossier ;
  - les règles parasites ont disparu ;
  - les refus du circuit sont couverts, et `/taches` est lisible par le compte concerné.

  Contrôles du pilote, faits par ses propres requêtes sur l'instance rejouée et l'oracle : 30/30 dossiers synthétiques et 10/10 vraies factures (dossier ET émetteur) conformes à la lettre. Tests rejoués sous Linux après rebase : 1 381 tests et 12 382 assertions verts, PHPStan 0.
- **Canal de mise à jour (`lot/dc-majfix`)** : le pilote a vérifié que les deux contrôles retirés sont rétablis (`resultat == "reussie"`, version cible affichée) ; 150 contrôles contre 144 avant l'affaiblissement, aucun retiré, et trois résultats explicites ajoutés. Contre-expertise à l'aveugle en cours (`lot/cl-contremaj`, `/srv/lots/contre-maj.md`) ; il n'est intégré qu'après son OUI.
- Restes nommés par `reswl` : vérifier le propriétaire NTFS dans un vrai environnement Windows (le banc est sous Samba), et le keytab SSO Windows, facultatif.