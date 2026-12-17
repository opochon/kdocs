# K-GED — reprise (17.12.2026, 9 h)

Point d'entrée unique de la GED. Règles de travail : `AGENTS.md`. Seuils RC : `docs/REGLES-RC.md`.
Ce fichier décrit l'état présent ; l'historique est dans `git log` et dans les rapports de lots (`/srv/lots/rapport-*.md` sur M4, `docs/rapports/`).

## Où est quoi

| Élément | Emplacement |
|---|---|
| Dépôt central | M4 (GMKtec) `/srv/ged.git`, **une seule branche : `main`** |
| Copie de référence | M1 `F:\DATA\DEVELOPPEMENT\GEDv2` ; suit M4 en avance rapide et pousse sur GitHub chaque heure (tâche `\GEDv2-sauvegarde-push`) |
| GitHub | `opochon/kdocs`, `main` seul. Tâche `\GED\relais-v2-vers-M4` : GitHub → M4, `main` seulement (le nom de la tâche est historique) |
| **Instance de test d'Olivier** | **http://k-ged2.local** : M4, `/srv/ged-k2`, redéployée depuis `main` toutes les 5 min avec migrations (`/usr/local/bin/k-ged2-deployer`, journal `/var/log/k-ged2-deploiement.log`), base `kged_m4` |
| Instance de développement M1 | http://k-ged.localhost/ (WAMP sert la copie de référence), base `kged_local`, réglages `C:\ged-local\instance.env` |
| IA locale | M4 via haproxy : 9091 = `kged-classement` (Gemma 4 26B-A4B), 9092 = `lightonocr-2-1b` ; M1 y accède par le tunnel `\GED\tunnels-gmktec` |
| Lots | M4 `/srv/lots/<lot>` ; `/usr/local/bin/dc-but` (DeepCode) ou `cl-but` (Claude, compte Team) ; objectif `obj-<id>.txt`, état `ETAT-DC-<id>.md` / `ETAT-CL-<id>.md`, journal `/root/<lot>.log` |

## Flux de travail (gouvernance allégée du 17.12, audit `docs/rapports/lots/2026-12-17-audit-gouvernance.md`)

Constat de l'audit : du 15 au 17.12, 39 % du temps était de l'attente, surtout des lots finis qui attendaient une intégration groupée. Un petit lot mettait 67 min pour 28 min de travail. Gain visé : 40 à 60 % sur les lots ordinaires.

1. **Objectif court** (gabarit de 12 lignes, un seul sujet) : BUT, PÉRIMÈTRE et INTERDIT, FAIRE (5 puces au plus), PREUVE OBLIGATOIRE (commande exacte et attendu), `JOURNAL-PREUVE: <chemin>` si une preuve est exigée, SORTIE. Le lanceur refuse un objectif vide.
2. **L'agent lance lui-même sa preuve.** Pas de « FAIT » sans journal de preuve : le lanceur écrit « ÉCHEC » sinon. Si une preuve est rouge, il écrit INACHEVÉ avec la cause.
3. **Vérification du pilote** : revue automatique des différences de tests (aucune assertion retirée ni assouplie), tests ciblés selon les chemins modifiés, PHPStan 6. Pas de suite complète par lot.
4. **Intégration immédiate** après vérification, jamais d'attente groupée. La suite PHPUnit complète tourne une fois avant `main` pour un ensemble de lots (environ toutes les 2 h), et la nuit.

| | Correction d'interface | Fonction | Porte client (RC, pose, mise à jour, droits, import) |
|---|---|---|---|
| Budget | 30 min | 90 min | 180 min |
| Tests | suite Ui ciblée et specs e2e touchées | domaines touchés et transverses | preuve sur installation neuve et suite complète une fois |
| Contre-expertise à l'aveugle | non | non | **oui, avant l'intégration** (20 à 30 min) |
| Banc de conteneurs | non | si preuve ciblée | oui ; **2 bancs en parallèle au plus**, noms, ports et bases distincts, aucune installation de paquets en parallèle |

Lots en cours d'outillage (`outil1`) : base de test par lot (`gedv2_test_<lot>`), choix des tests ciblés, revue des tests, registre de ports, nettoyage automatique des bancs, échecs connus datés.

## Contrôles

| Contrôle | Commande | État au 17.12 |
|---|---|---|
| Analyse statique | `php -d memory_limit=4G vendor/bin/phpstan analyse` (niveau 6) | 0 erreur |
| Tests | `vendor/bin/phpunit`, base `gedv2_test` ; **référence sous Linux (M4)** | dossiers concernés verts (1 381 tests après `reswl`) ; sur M1 (Windows), 83 rouges dus à l'environnement (sodium, bash, liens symboliques, disque) |
| Interface | un seul moteur de rendu ; feuille `kg.css` | 7 feuilles mortes retirées ; `fluent-ged.css` ne sert plus qu'au test e2e `cadre-v5` |

## Points ouverts — état au 17.12, 16 h 10 (tenu à jour ici, pas de mémoire)

`main` = `4396538b`, servi sur k-ged2.local depuis 16 h 00 (build `rc2_261217_1551`).

**Train 1217-1 intégré à 16 h** (ro3, majfix4, ui3, essentiel2, multipage2) : une suite complète,
2 461 tests, 7 échecs, tous déjà rouges sur `main` avant le train (contrôlé étape par étape) ;
PHPStan 0. Inscrits dans `tests/echecs-connus.txt` jusqu'au 31.12.
- Lecture seule des partages, canal de mise à jour sans casse, interface simplifiée, compteurs de
  l'arbre, extrait de recherche, titre de facture, numérisation multipage sur smartphone.
- Réserve de la mise à jour à afficher à l'écran : `revenir` retire de la base les écritures faites
  depuis la mise à jour (elles restent dans le dump de sécurité).

**En cours** : reclassement IA de k-ged2 (essai lancé à 16 h 03 ; puis application, empreintes de
966 originaux contrôlées avant / après). Il fait disparaître « IA indisponible ».

**Retours du test manuel (build 0917) → où ils en sont**

| Retour | Traité par | État |
|---|---|---|
| Interface pas plus simple | essentiel2 | servi, à vérifier par Olivier |
| Compteurs de l'arbre | ui3 | servi |
| « Émetteur à identifier » à 0 | ui3 | non reproduit par ui3 : à revérifier sur k-ged2 |
| « pelle » sans raison, extrait non surligné | ui3 | servi |
| Titre « Payable à 30 jours… » | ui3 + reclassement | servi / reclassement en cours |
| « IA indisponible » | reclassement | en cours |
| Numérisation multipage (critère 10) | multipage2 | servi ; à valider sur un vrai téléphone |
| Ctrl K, retour arrière, clic dossier vide | ui1 | servi : à revérifier |
| Restauration au-delà de v1 (6), clavier (3), Office (5) | — | après RC1 |

**Défauts trouvés par le train, à traiter en lot** : l'arbre complet fait 4 011 requêtes au lieu
de 8 (lenteur de Documents) ; visionneuse mobile (2 tests) ; `tools/lots/base-test.php` ouvre un PDO.

**Ensuite, dans l'ordre**
1. Fin du reclassement IA, puis étiquette RC1.
2. Simulation Waelti sur M4 : instance séparée `kged_waelti`, fonds généré depuis l'import WinBiz de
   Waelti (`ktime_wbimport`) et l'arborescence du partage (noms lus via `svc-ged`, rien d'écrit).
3. Pose WAELTIGED01 après 22 h : Ubuntu, GED, montage en lecture seule, indexation, premier
   instantané, pont IA vers M4, aucun accès utilisateur.

**Leçon du jour (outillage)** : un `vendor` lié par lien symbolique fait charger le `src` du dossier
d'origine (Composer résout le chemin réel). Toujours copier `vendor` et régénérer l'autoload.

**Répartition des machines** : M4 sert k-ged2, l'IA locale et les portes K-Time ; les lots GED
passent sur M2/M3 après la pose (environnement Linux à préparer).

**Décision en attente d'Olivier** : supprimer les ~60 anciens dossiers de lots de M4 (≈ 4 Go).

## Pose chez Waelti (jeu à blanc, sans accès utilisateur)

Olivier a donné son accord le 17.12 pour lire les droits et démarrer WAELTIGED01.
- **Constaté le 17.12** : `svc-ged` hérite de « Modifier » sur `entreprise` et de « Contrôle total » sur `scan` (groupe BUILTIN\Utilisateurs de SRVRDP01). Windows ne protège donc pas le partage. La lecture seule doit venir du montage côté VM ; on ne touche pas aux droits du serveur client.
- Les propriétaires NTFS sont des comptes individuels : le « créé par » fonctionnera.
- **node00** : PROD avec 798 Go libres, 24 Go de RAM libres sur 94. WAELTIGED01 a 4 vCPU, 6 Go et des disques de 40 et 200 Go ; Ubuntu n'y est pas encore installé.
- **Conditions de la pose** : canal de mise à jour contre-expertisé OUI, montage en lecture seule prouvé, puis pose de nuit après 22 h.
- **Après la pose** : relevé « qui a modifié » sans rien activer sur Windows (propriétaire NTFS, verrous Office `~$`, sessions relevées par NETWATCH) ; stockage externe des sauvegardes (NAS SYNCHX de Waelti ou KARBONICNAS01 en SFTP).

## Incident M4 du 17.12

Vers 7 h 58, M4 a cessé de répondre : SSH fermé pour tous, commandes introuvables, journal muet. Aucune erreur de mémoire ni de disque n'a été relevée. Des erreurs `overlayfs` (« failed to get index nlink ») sont apparues 12 min avant, pendant une installation de paquets dans un banc Podman. Olivier a redémarré la machine et mis à jour le noyau (6.19.10 → 7.3.9). Le message `overlayfs` est réapparu sous le nouveau noyau, sans blocage pour l'instant. Séquelle : une référence `lot/dc-ro` vide dans `/srv/ged-k2`, retirée. Le dépôt central `/srv/ged.git` est intact (`fsck` propre). D'où la règle : **un seul banc de conteneurs à la fois**, avec une image de base construite une fois puis réutilisée.

## Après RC1 — ergonomie vers 10/10 (avis externe du 16.12)

On ne refond rien ; on fait évoluer les composants dans le framework et on garde l'identité visuelle.
Au programme :
- un inspecteur documentaire unique ;
- la validation par exception dans À traiter, au clavier ;
- la mémoire du contexte ;
- des facettes dans la recherche ;
- une administration organisée par responsabilité ;
- un accueil orienté travail ;
- un usage smartphone limité à l'essentiel ;
- une recette ergonomique mesurable.

Deux points sont à arbitrer par Olivier : « Mes tâches » (jamais demandé) et la place de l'éditeur de workflows.

## Ménage en attente (accord d'Olivier)

M4 `/srv/lots` : environ 60 dossiers de lots déjà intégrés ou périmés, environ 4 Go. On garde les lots en cours, les corpus, les contre-expertises et les rapports.