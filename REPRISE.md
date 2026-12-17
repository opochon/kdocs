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

## Points ouverts — état au 17.12, 17 h (tenu à jour ici, pas de mémoire)

**Mise à jour 18 h 45 — train 1217-2 servi (`4089969d`)** : À traiter refait (actions en haut,
champs directs, volet 420 px), menu à 7 entrées + Administration rendue une fois, compteur unique
des tâches de workflow, portail à clé + parc (inventaire, version poussée / tirée, vérification
15 min), conducteur GED (file prioritaire, train automatique, à installer sur M4). Suite :
2 495 tests, 7 échecs connus, 0 nouveau ; PHPStan 0. Revue des tests : les assertions retirées
sont remplacées par les nouvelles règles voulues (menu, ordre du volet) — vérifié à la main ;
défaut de `/root/train2.sh` : il fusionne malgré un REFUS de revue (le conducteur doit arrêter).
**Bloquant pour la mise en ligne du portail** : la clé d'hôte SSH de l'hébergement karbonic.net
(6d65o.ftp.infomaniak.com) ne correspond plus à celle connue ; le FTP est enfermé dans la racine
web, donc la configuration hors web exige SSH. À vérifier dans le manager Infomaniak.

**RC1 = `rc1` sur `58536b00`**, servie sur k-ged2.local depuis 16 h 50.

**Contenu de la RC1** (train 1217-1 + raison-ia) : lecture seule des partages, canal de mise à
jour sans casse, interface simplifiée, compteurs de l'arbre, extrait de recherche, titre de
facture, numérisation multipage sur smartphone, raison « IA indisponible » recalculée.
Suite complète : 2 466 tests, 7 échecs, tous antérieurs et datés dans `tests/echecs-connus.txt` ;
PHPStan 0 ; revue des tests sans affaiblissement.

**k-ged2 reclassé avec l'IA** (deux passages, 44 documents corrigés, 0 erreur, 0 fichier déplacé,
empreintes des originaux identiques) : facture Waelti « FACTURE 2026-118 », plus aucune raison
« IA indisponible ». 14 documents restent « émetteur à identifier ».

**À vérifier par Olivier sur k-ged2** : écran simplifié ; « Émetteur à identifier » (ui3 n'a pas
reproduit le 0) ; bouton multipage sur un vrai téléphone ; Ctrl K, retour arrière, clic dossier.

**Défauts connus, lot à lancer** : l'arbre complet fait 4 011 requêtes au lieu de 8 (lenteur de
Documents) ; visionneuse mobile (2 tests) ; `tools/lots/base-test.php` ouvre un PDO.

**Après RC1** : restauration au-delà de v1, clavier dans À traiter, Office en deux actions,
garde-base (bases de test isolées par lot), K-Engine en service.

**Waelti**
1. Simulation sur M4 (`kged_waelti`, fonds tiré de l'import WinBiz et de l'arborescence du partage) :
   **en attente de l'accord d'Olivier** pour lire en lecture seule l'arborescence de
   `\\SRVRDP01\entreprise` et `scan` depuis WAELTI-AUDITE (bloqué par le mode automatique).
2. Pose WAELTIGED01 après 22 h : Ubuntu, GED, montage en lecture seule, indexation, premier
   instantané, pont IA vers M4, aucun accès utilisateur — après la simulation.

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