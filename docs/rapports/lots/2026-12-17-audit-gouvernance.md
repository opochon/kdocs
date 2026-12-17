# Audit de la gouvernance de développement K-GED — 15 au 17.12.2026

**Portée** : lecture et mesure seules ; aucun code, test, script, lot ni conteneur modifié.
**Sources** : `/root/dc-*.log`, `/root/cl-*.log` (horodatages machine), `ETAT-*.md`, `rapport-*.md`, `contre-*.md`, `git log` de `/srv/ged-k2` (clone du dépôt central `/srv/ged.git`), `/root/porte-*.log`, `/var/log/k-ged2-deploiement.log`, cache PHPUnit de `cl-majfix3` (2 369 tests), `podman ps -a` / `system df`, `free`, `df`, `dmesg`.
**Limite de méthode** : les logs `dc-*`/`cl-*` et les mtimes font foi ; les heures écrites par les agents dans les `ETAT` ne sont pas fiables (ex. `ETAT-CL-contre` annonce 00:47 alors que le processus s'est terminé à 00:16:34 et que le fichier date de 00:16). Les durées de porte/juge ne sont pas horodatées à la seconde : les chiffres de vérification sont donc des estimations mesurées sur les logs disponibles.

---

## 1. Chronologie 15–17.12 : où part le temps

34 sessions retenues (hors audit), en **minutes-lots** (les lots parallèles se cumulent). Chiffres arrondis.

| Lot | Agent | Attente | Vérif. | Contre | Intégr. | Total | Fin / observation |
|---|---:|---:|---:|---:|---:|---:|---|
| menus | 20 | 29 | 8 | 0 | 2 | 59 | porte 09:18 rouge, 09:25 verte |
| recherche | 28 | 26 | 8 | 0 | 2 | 64 | lot 08:16→main ~09:14 |
| atraiter | 26 | 25 | 8 | 0 | 2 | 61 | lot 08:19→main ~09:14 |
| admin2 | 51 | 2 | 8 | 0 | 2 | 63 | lot 08:18→main ~09:14 |
| apercu | 45 | 15 | 8 | 0 | 3 | 71 | 1er lancement 10 s INACHEVÉ, relancé |
| contextuel | 57 | 4 | 7 | 0 | 2 | 70 | porte ctx 09:34 |
| cadre | 17 | 20 | 8 | 0 | 3 | 48 | porte 10:09 |
| annuaire | 77 | 5 | 8 | 0 | 3 | 93 | porte 11:03 |
| rclocale | 158 | 240 | 20 | 0 | 5 | 423 | **attend integrc1 4 h** |
| sources | 127 | 300 | 20 | 0 | 5 | 452 | **attend integrc1 5 h** |
| auth | 71 | 355 | 20 | 0 | 5 | 451 | **attend integrc1 6 h** |
| integrc1 | 0 | 0 | 0 | 0 | 56 | 56 | intégration dédiée (conflits, suite, e2e) |
| iabanc | 144 | 0 | 0 | 0 | 0 | 144 | banc IA, pas de porte |
| rc2 | 154 | 0 | 0 | 6 | 0 | 160 | verdict OUI + réserves ; contre Opus 6 min |
| casse | 18 | 162 | 3 | 0 | 2 | 185 | intégré 00:54 ; porte-nuit rouge à 00:57 |
| reel | 146 | 0 | 0 | 0 | 0 | 146 | INACHEVÉ ; 4/6 auto-validées fausses |
| persona | 44 | 0 | 2 | 0 | 2 | 48 | intégré 00:54 |
| reelfix | 138 | 122 | 20 | 0 | 5 | 285 | juge 09:52 ; intégré integ-rc3 11:54 |
| bancreel | 121 | 60 | 20 | 0 | 5 | 206 | juge 10:36 ; intégré 11:54 |
| portefix | 128 | 68 | 25 | 0 | 5 | 226 | panne 11:21, reprise 11:41 |
| pose | 103 | 10 | 11 | 0 | 2 | 126 | 1er essai refusé 11:16 (PoseTest) ; ACCEPTE 11:54 |
| fusion | 0 | 0 | 0 | 0 | 12 | 12 | vérification d'intégration portefix |
| rc3 | 157 | 21 | 74 | 34 | 2 | 288 | **3 portes en 105 min** ; contre **après** main |
| waelti | 272 | 34 | 0 | 47 | 12 | 365 | 4 h 32 ; contre en parallèle de integwl |
| integwl | 0 | 0 | 0 | 0 | 12 | 12 | 14 commits cherry-pickés |
| maj+majfix | 111 | 488 | 0 | 47 | 0 | 646 | maj 83 min + majfix 28 min ; **hors main** |
| reswl | 185 | 5 | 30 | 0 | 5 | 225 | FAIT 06:52, main 07:32, deploy 07:40 |
| ro | 2 | 0 | 0 | 0 | 0 | 2 | **objectif 0 octet** ; aucun travail |
| majfix2 | 40 | 2 | 30 | 0 | 0 | 72 | **aucun FAIT** ; preuve pilote 225/296 OUI, 71 NON |
| ergo | 53 | 0 | 0 | 0 | 0 | 53 | non intégré à 10:38 ; note 5/10 |
| majfix3 | 27 | 0 | 0 | 0 | 0 | 27 | 5/6 points ; suite complète 6 min 30 |
| ro2 | 29 | 30 | 3 | 0 | 0 | 62 | **attend kged-maj-* 30 min** ; preuve en cours |
| ui1 | 6 | 0 | 0 | 0 | 0 | 6 | en cours |
| majfix4 | 2 | 0 | 0 | 0 | 0 | 2 | en cours |

**Bilan** : 5 209 minutes-lots (~87 h), soit **49 % travail agent, 39 % attente, 6,5 % vérification, 2,6 % contre-expertise, 3 % intégration** (arrondis). La médiane des sessions agent est 57 min.

- **Le petit lot coûte bien ~40 min « dans le vide »** : sur les 7 lots UI/fonction du 15.12 matin, l'agent travaille 28 min en médiane et le lot met 67 min de l'objectif à `main` : **39 min d'attente/vérification (58 %)**.
- **L'attente est structurelle, pas un manque de vitesse d'agent** : 895 min pour `rclocale`/`sources`/`auth` qui attendent le lot d'intégration `integrc1` (18 h 07), 488 min pour `maj` la nuit, 381 min pour les lots RC1 qui attendent `integ-rc3`/la porte, 30 min pour `ro2` devant le banc. À elles seules, **89 % de l'attente** vient de l'intégration par gros lots et du verrou de banc ; la file derrière une porte n'en représente que ~11 %.
- **La porte a doublé de poids le 15.12 à 10:09** : `porte-rapide` (mtime 15.12 10:09) passe de tests ciblés (~2 min par lot le matin) à `vendor/bin/phpunit` complet. Mesures : 2 min 14 pour 2 265 tests le 15.12 à 19:00 (machine au repos) ; **6 min 30 pour 2 369 tests le 17.12 à 10:35** (machine chargée) — 3× plus long pour +4,6 % de tests. Sur 16.12, `rc3` attend **105 min** entre la 1re porte et la porte verte (14:57→16:42).

---

## 2. Pannes du flux : cause et parade la plus légère

| Panne | Constat chiffré | Cause | Parade légère |
|---|---|---|---|
| **Lots INACHEVÉ faux** | 8 marqueurs `INACHEVÉ` depuis le 15.12 : 3 faux sur ligne `DATE FAIT id` (`apercu`, `reel`, `contremaj`), 2 lots livrés sans ligne `FAIT` nue (`casse`, `contrewl`), 2 reprises (`portefix`, `pose.essai1`), **1 seul vrai échec** (`majfix2`) | `dc-but`/`cl-but` testent `grep -q "^FAIT $id"` alors que la consigne impose des lignes datées ; un lot livré sans ligne normalisée est marqué INACHEVÉ | Le wrapper écrit lui-même le statut final (code + présence du rapport + preuve) ; à défaut, regex tolérante `^([0-9-]+ )?FAIT $id` et interdiction d'une ligne `FAIT` préfixée |
| **Preuve non exécutée / non conclue (majfix2)** | Agent 40 min, fin code 0 à 09:57, **aucun FAIT** ; la trace DeepCode montre un lancement de `preuve-maj.sh` à 09:49, **tué à 09:56** après un échec de verrou, conteneurs nettoyés, puis arrêt sans rapport. Pilote : preuve relancée ~30 min → **225/296 OUI, 71 NON** (verrou hérité, @reboot, table partielle, `revenir` sans détection d'écritures) | Aucun contrôle de « definition of done » : le wrapper accepte un code 0 sans ligne FAIT ni journal de preuve ; l'agent a coupé au premier rouge | Rendre la preuve obligatoire par type de lot : le wrapper exige un **journal de preuve horodaté** (chemin, nombre de OUI/NON, code) ; sinon statut `ÉCHEC` non contournable et pas de `FAIT`. Timeout court avec sauvegarde des commits |
| **Objectif vidé** | `obj-ro.txt` = **0 octet** au lancement de 09:15 → 96 s perdues, branche créée, agent répond `FAIT ro : aucun objectif` ; `obj-porte2.txt` = 0 octet encore présent | Écriture non atomique / perte au crash ; `dc-but` et `cl-but` ne testent pas la taille du fichier | Refus immédiat dans `dc-but`/`cl-but` si `! -s "$obj"` (avant worktree et agent) ; écriture atomique `tmp` + `mv` ; le lanceur logue le hash de l'objectif |
| **Verrou du déployeur hérité** | `/root/chaine-ro2.sh` l.5 lance `nohup dc-but … &` **sans `9>&-`** : le fd 9 du `flock /run/k-ged2-deploiement.lock` est hérité par tout le lot ; `k-ged2-deployer` fait `flock -n 9 || exit 0`, donc saute ses ticks **sans aucune ligne de journal**. Le journal montre un trou 09:17→10:00 après le commit `fe00bdfc` (cohérent, sans être une preuve unique) | Verrou unique pris pour le déploiement et pour les lots ; fd non fermé ; déploiement silencieusement annulé | Fermer `9>&-` sur tout enfant ; ne jamais garder le verrou du déployeur pendant la vie d'un lot (verrou court autour du `reset` seulement) ; journaliser `verrouillé, déploiement différé` ; supprimer les `sleep 60` |
| **Conflits `gedv2_test`** | `phpunit.xml` force `DB_NAME=gedv2_test` pour tous les worktrees. Constats : `cl-majfix3` voit la base vidée (11 tables) par « une autre session (dc-ro2) » et `SupportJonctions` ne passe que sur base déjà peuplée ; `pose` bute sur les sources résiduelles `Casse RO`/`Casse montage` et sur `recherche_textes`/`sources_textes` MyISAM corrompues après panne ; `integwl` voit `ReceptionMasqueeTest` gêné par un autre lot ; `fusion` voit `ReglesDroitsTest` pollué en exécution groupée | Une seule base mutable pour tous ; les verrous `gedv2_test*.lock` ne couvrent que PHPUnit/Playwright, pas les scripts `mariadb`, préparateurs ou nettoyages directs ; les `setUp` suppriment/recréent les tables | **Une base par lot** (`gedv2_test_<lot>`, créée à la volée) ou au minimum retirer `force="true"` sur `DB_NAME` et templater `phpunit.xml` ; le verrou de suite reste pour le repli. Interdire SQL direct hors outils verrouillés |
| **Conteneurs orphelins** | `podman ps -a` : **26 conteneurs dont 24 arrêtés** (2 actifs `kged-ro-*`) = **17,86 Go**, dont **16,58 Go récupérables (93 %)** ; 50 volumes = 11,25 Go (100 % récupérables) ; 62 images = 5,88 Go (5,77 récupérables). `dmesg` : erreurs `overlayfs: failed to get index nlink (perl.dpkg-tmp)` encore à 08:53, 09:48, 10:41 | Les scripts de preuve ne suppriment pas systématiquement leurs conteneurs/réseaux/volumes ; certaines instances sont laissées « pour inspection » sans date de péremption | `trap` de nettoyage dans chaque preuve pour `kged-<lot>-*` (sauf `GARDER_BANC=1`), purge hebdomadaire des conteneurs arrêtés > 24 h, volumes orphelins et images dangling ; base unique réutilisée |
| **Crash M4 et état perdu** | Panne 16.12 ~11:21→11:41 (~20 min) : `pose`/`bancreel`/`portefix` perdent leur ETAT, `obj-*.avant-panne.txt` conservés, tables MyISAM corrompues ; panne 17.12 07:58→08:50 (~52 min) : `obj-ro` vide, `deployer` KO 08:25–09:10, contre-maj interrompue | Pas de point de reprise atomique des artefacts du lot ; base de test partagée corrompue par l'arrêt ; disque/overlayfs fragiles sous Podman | Objectifs et ETAT écrits atomiquement ; worktree vérifié au démarrage (`git status` + fichiers non nuls) ; base de test par lot (une corruption ne contamine plus les autres) ; redémarrer les chaînes par un script idempotent |

---

## 3. Les tests : durées réelles, doublons, jeu ciblé

**PHPUnit (suite par défaut `gedv2`)** : 2 369 tests, 33 477 assertions, 430 classes, **6 min 30** le 17.12 (2 min 14 pour 2 265 tests le 15.12 machine au repos). 44 fichiers / **288 méthodes (12,3 %)** sont en groupe `lent` et exclus par défaut. Le cache PHPUnit donne le temps des corps de test : **104,1 s (27 %)** ; les **286 s restantes (73 %)** sont du setUp/schéma/base, soit ~0,66 s par classe. **90,4 % des tests (2 141) durent < 0,1 s** ; 15 seulement dépassent 1 s (29,6 s à eux seuls : `Casse\InterruptionCasseTest` 5,1 s, `Annuaire\AuthAdProductionTest` 4,4 s, `Parite\ApiQuatreTotpTest` 3,6 s, `Ingestion\DecoupeurInterneTest` 3,4 s, `Casse\ConcurrenceCasseTest` 3,3 s, `Sauvegarde\IntegrationMariaDbTest` 2,9 s…).

| Famille (corps de test, hors setUp) | Tests | Temps corps | Famille | Tests | Temps corps |
|---|---:|---:|---|---:|---:|
| Parite | 101 | 17,4 s | Apercu | 56 | 2,3 s |
| Ingestion | 122 | 12,4 s | Recherche | 48 | 1,1 s |
| Casse | 17 | 9,0 s | Classement | 414 | 1,1 s |
| Ui | 247 | 9,0 s | Workflows | 115 | 0,8 s |
| Regles | 111 | 8,8 s | SourcesDistantes | 40 | 0,7 s |
| Socle | 273 | 7,5 s | Sources, Fiche, Archivage, Edition, Installation, Instantanes | 273 | 2,5 s |
| Annuaire | 39 | 6,5 s | DepotFileserver, MiseAJour, EspacePartage, RecetteMetier, Permissions, Apprentissage, ClassesMetadata, Contrats | 297 | 1,9 s |

**E2E Playwright** : 78 specs, **267 tests**, `workers: 1`, un seul sur `gedv2_test` (verrou de suite). Portes ciblées observées : 36–70 tests en **33–56 s**. Un lot UI ajoute toujours `cadre-v5` (11 tests) et, s'il touche `templates/` ou `public/assets/`, `maquettes` (16), `mobile` (2), `explorateur` (16) → **45–70 tests, 35–56 s**. Suite e2e complète non mesurée ici ; extrapolation ~4–5 min séquentielle. `porte-rapide` référence `tests/e2e/regles-rc.spec.ts`, **absent du dépôt** : le garde `[ -f ]` le saute silencieusement.

**Doublons et protections faibles** : 5 classes Ui répètent `testLeContratDeClefsEstCeluiDeLaMaquette` ; 4 classes Parite répètent `testRejoueLesVecteursEtEcritLaMesure` ; 3 contrats répètent `testReleverEstIdempotent` ; 42 marques `skip`/`fixme`, 18 tests ignorés dans la suite ; `echecs-connus.txt` autorise **9 tests rouges en permanence** (dont `Parite\ModeleWorkflowsTest`). Les tests `Ui`/`Maquette*` vérifient surtout des contrats de clés Twig/JS (utiles mais 247 tests, 9 s de corps) ; les tests lents utiles sont les oracles processus/MariaDB/KDC/vecteurs M-Files, déjà en `lent` pour partie seulement. **Ce n'est pas le nombre de tests qui coûte 6 min 30, c'est le coût fixe par classe (430 × ~0,66 s) et la charge machine.**

**Jeu ciblé par lot** (à imposer par le wrapper) :
- `src/<Domaine>/**` ou `tests/php/<Domaine>/**` → `vendor/bin/phpunit --testsuite <domaine>` (ou les fichiers du domaine) + `tests/php/EcransTest.php` et `ExtraitsLisiblesTest.php` si `templates/`/`public/` touchés ; `tests/contrats` seulement si un contrat change.
- `templates/**`, `public/assets/**`, JS/CSS → suite `Ui` + specs e2e touchées + `maquettes` + `mobile` + `explorateur` + `cadre-v5` + `classes-orphelines.py` (plafond 0).
- `migrations/**`, `Installation`, `Securite`, `MiseAJour`, `Casse`, `Sauvegarde` → suites du domaine + `--group lent` ciblé (schéma/installateur) ; jamais la suite complète par lot.
- **Suite complète** : une fois par **lot d'intégration / batch avant `main`** (pas par lot), une fois la **nuit** machine au repos (`gedv2` + `--group lent` + e2e complet), et avant une **porte client** (RC/pose). Le reste du temps : ciblé.

---

## 4. Contre-expertise à l'aveugle : gain réel et coût

| Session | Lot contrôlé | Modèle | Durée | Coût | Ce que le pilote/juge n'avait pas vu | Valeur |
|---|---|---|---:|---:|---|---|
| `cl-contre` | rc2 | Opus | 6 min | 2,41 $ | 025.pdf validé à tort par le Playwright de l'agent ; **PDF/A 0/138** (Ghostscript absent) ; test humain trop faible ; 15 validations humaines au lieu de 5 ; seuil reformulé | **Haute** : a fait corriger PDF/A et la faiblesse du test |
| `cl-contre3` | rc3 | Sonnet | 34 min | 1,05 $ | Seulement 2 fichiers réécrits par la restauration demandée (ctime hôte), sauvegardes SFTP antérieures aux corpus, chemin d'audit tronqué | **Faible** ; lancée **après** l'intégration dans `main` (20:55 vs 20:53) : ne pouvait plus bloquer |
| `cl-contrewl` | waelti | Sonnet | 47 min | 2,02 $ | 1er instantané = 6 fichiers internes seulement (pas le partage) ; aucune trace/auteur hors GED ; variantes d'émetteurs (SA/AG, accents, 3/10 réels) ; **16 règles parasites** ; refus `controle→approbation` non testé et `/taches` 403 ; sauvegarde SFTP ne couvre pas la source | **Très haute** : a déclenché `reswl` (185 min, 11 commits) et évité un « OUI » trompeur |
| `cl-contremaj` | maj/majfix | Sonnet | 47 min actives (99 min avec panne) | 1,88 $ | `kill -9` après bascule : instance en 503 définitive, `auto` répond « à jour », `revenir` restaure un dump trop ancien et perd les écritures ; verdict **NON** | **Très haute** : a évité de livrer un canal de mise à jour cassé ; a coûté ensuite majfix2/3/4 |
| `cl-reel` (audit réel, hors aveugle) | 10 factures réelles | Opus | 146 min | 4,68 $ | 4 erreurs sur 6 auto-validées (émetteur, date, montant) ; a déclenché `reelfix` | **Très haute** |

**Coût total** des 4 contre-expertises à l'aveugle : **134 min actives (186 min murales), 7,36 $** ; avec `cl-reel` : 280 min, 12,04 $. **Gain** : 3/4 ont trouvé un défaut que la vérification du pilote n'avait pas vu (rc2, waelti, maj) ; rc3 n'a trouvé qu'une formulation. **Forme plus légère** : garder la contre-expertise **uniquement pour les portes client** (RC, pose, mise à jour, sécurité/droits/import), **avant l'intégration**, 20–30 min max, avec un script d'oracle réutilisé (dump + empreintes + requêtes SQL + checklist fixe) au lieu de réécrire l'instrument à chaque fois ; pour les lots UI/fonction, remplacer par une revue par différence automatisée (tests supprimés/affaiblis, fichiers hors périmètre, oracle ciblé) de 5 min.

---

## 5. Banc de conteneurs : parallélisation possible et sûre ?

- **Ressources M4** : 12 CPU effectifs (`nproc` ; 32 threads visibles), **123 Go de RAM dont 79 Go libres**, 726 Go de disque libres. Banc `kged-ro` actif : 2 conteneurs, **233 Mo de RAM**, 0,2 % de la mémoire. Une preuve complète = 3–4 conteneurs (samba 238 Mo, systemd 118 Mo, AD 274 Mo, image applicative 1,24–1,66 Go) ; ~1–2 Go de RAM et 1–3 Go de disque par banc. **Ni la RAM ni le CPU ne limitent à 2–3 bancs.**
- **Limites réelles** : (1) **overlayfs** — erreurs `failed to get index nlink` encore à 08:53, 09:48, 10:41, et incident du 17.12 07:58 survenu 12 min après des erreurs pendant une installation de paquets ; (2) **ports codés en dur** — 18090 est utilisé à la fois par la preuve `maj` (karbonic) et `cm-banc` (contremaj), 18088/8934 par maj/majfix ; (3) **images construites deux fois** (`kged-maj-base` 1,24 Go vs `kged-chaine-84` 1,55 Go) ; (4) **base `gedv2_test` partagée** ; (5) résidus : 17,86 Go de conteneurs, 11,25 Go de volumes, 5,88 Go d'images.
- **Réponse** : **oui, 2 bancs en parallèle au maximum**, à condition de : noms/réseaux préfixés par lot (déjà fait), **ports alloués par un registre** (pas de valeur fixe partagée), **base applicative et base de test distinctes par banc**, **image de base construite une seule fois et partagée en lecture seule** (aucun `apt`/`podman build` concurrent), nettoyage `trap` en fin de preuve. Au-delà de 2, le risque overlayfs n'est pas chiffrable avec les données actuelles ; rester à 1 pendant les mises à jour de paquets. Le gain immédiat : `ro2` n'aurait pas attendu 30 min derrière `kged-maj-*`.

---

## 6. Objectifs écrits : longueur, ambiguïtés, gabarit

43 objectifs du 15–17.12 (hors audit) : **moyenne 2 493 caractères / 363 mots**, médiane 2 425, max 5 223 (`waelti`), min 364 (`fusion`) ; 5 dépassent 4 000 caractères, 5 font moins de 1 500, un fait 0 octet.

Ce qui les rend longs ou ambigus :
1. **Répétition des règles globales** (tests, ports, pas de push, conteneurs) déjà dans le CADRE : duplication et contradictions (certains imposent « sans horodatage devant », d'autres « ligne datée par étape »).
2. **Objectifs-récits à références implicites** : « reprends exactement la méthode de rapport-rc2.md », « lis contre-maj.md sections 3 à 5 », « comme un dev » — l'agent lit des rapports de 100–270 lignes avant de coder.
3. **Lot-fourre-tout** : `waelti` (6 scénarios, 600 fichiers, AD, workflow, droits, Excel, SFTP) en 5 223 car., `reswl` (5 corrections indépendantes + installation neuve), `ui1` (7 points UI sans lien). D'où des sessions de 3–5 h.
4. **Preuve non spécifiée** : « rejoue tests/preuves/preuve-maj.sh en entier » sans imposer le **journal de preuve** ni le nombre de OUI attendu dans le rapport ; « tests ciblés », « vérifie que » sans commande ni seuil.
5. **Critères de fin flous** : « petits commits », « propre », « contrôle ciblé », « refais la mesure concernée » ; pas de budget de temps ni de fichiers autorisés dans plusieurs lots.

**Gabarit court proposé (≤ 12 lignes, un seul sujet)** :
```
LOT <id> — <UI | FONCTION | PORTE>
BUT : <résultat observable en une phrase>
PÉRIMÈTRE : <fichiers/dossiers autorisés> ; INTERDIT : <3–5 points>
FAIRE : 1) … 2) … 3) … (max 5 puces, une idée par puce)
PREUVE OBLIGATOIRE (commande exacte + attendu) :
  - <phpunit ciblé> -> 0 échec
  - <spec e2e> -> N/N
  - <preuve neuve / conteneur> -> X/Y OUI, journal joint
  - PHPStan niveau 6 -> 0 erreur ; classes-orphelines -> pas de hausse
TESTS : aucun test retiré ni affaibli ; tout changement = assertion ajoutée.
ARRÊT : si une preuve échoue, écrire INACHEVÉ + cause + log ; pas de FAIT.
SORTIE : /srv/lots/rapport-<id>.md (≤ 30 lignes) ; dernière ligne nue : FAIT <id> : …
```

---

## 7. Répartition des modèles (15–17.12, preuves observées)

| Outil / modèle | Lots achevés | « Fait » réellement prouvé | Coût observé | Forces / faiblesses | À qui confier quoi |
|---|---:|---|---:|---|---|
| **DeepCode** (défaut) | 28 (14 le 15, 9 le 16, 5 le 17) | **25/28 (89 %)** ; 27/28 hors objectif vide. Échecs : `ro` (objectif vide, faute harnais), `majfix2` (preuve tuée, pas de FAIT), `maj` (contre NON) ; 2 lots acceptés avec réserves (rc2, waelti) | **non instrumenté** | Bon sur les gros lots autonomes (rc3, waelti, reswl, sources, auth, rclocale) ; faiblesses : preuves longues non conclues, tests parfois affaiblis (`maj` 5fa3a72f), pas de coût tracé | Implémentation fonction/fix avec preuve exacte imposée ; pas seul sur une porte client |
| **Claude Sonnet** (Team) | 6 : `casse`, `contre3`, `contrewl`, `contremaj`, `persona`, `majfix3` | **6/6 livrés** (2 marqués INACHEVÉ à tort par le grep) | **17,36 $** (2,89 $/lot) | Très bon rapport qualité/prix ; excellente contre-expertise (trouve 5 réserves waelti, le bug kill -9) ; persona 44 min / 8 commits / $8,77 ; majfix3 fixe 5/6 + suite complète en 28 min | Contre-expertise, revues par différence, corrections transverses/UI, lots de reprise ciblés |
| **Claude Opus** (Team) | 2 : `contre` (rc2), `reel` ; `majfix4` en cours | 2/2 très utiles | **7,09 $** (2,41 $ + 4,68 $) | 6 min suffisent pour trouver 3 écarts sur rc2 ; 146 min pour auditer 10 factures réelles et déclencher le bon correctif ; cher en temps long | Audits courts à enjeu fort (portes client, sécurité, concurrence, arrêt brutal) ; pas d'implémentation longue |
| **Codex** | 13.12 : 10 écrans UI, **11 ECHEC après 3 essais**, porte finale rouge ; 14.12 : 2 lots UI FAIT puis **limite d'usage à 15:47** | Faible sur ces traces ; 2/2 seulement après reprise humaine | non tracé | Itérations longues, beaucoup de reprises manuelles | Tasks isolées et bornées avec tests existants, jamais en porte client |
| **OpenCode / DeepSeek** | aucun lot terminé dans la fenêtre (seulement scripts d'essai `m4-oc-*`, `oc-regressions`) | Non mesuré | non tracé | Inconnu | Garder en expérimentation hors chemin critique, avec preuve et budget |

**Manque transversal** : seuls les logs Claude portent `total_cost_usd`. Ajouter coût, durée et statut de preuve dans les logs du wrapper pour tous les outils.

---

## 8. Ce que d'autres équipes font pour aller vite sans casser — ce qui s'applique ici

- **CI par chemins** (path-filtered CI, Nx/Turborepo, GitHub `paths`) : `phpunit.xml` a déjà les suites par domaine mais la porte les ignore. Appliquer la table de correspondance chemins→suites du §3 ; ne lancer `Ui`/e2e que si `templates/`/`public/` changent.
- **Sélection des tests impactés** : lancer le domaine + contrats + transverses ; suite complète en **merge queue** une fois par batch, et la nuit. C'est le levier n° 1 : 6 min 30 par porte × 14 portes en 3 jours, plus les files.
- **Petits lots / trunk-based** : un objectif = un sujet, budget 30 min (UI), 90 min (fonction), 180 min (porte), intégration immédiate. Supprimer les lots-fourre-tout (`waelti`, `ui1`) et les attentes de 4–6 h avant `integrc1`.
- **Tests de fumée** : 10–15 parcours critiques toujours joués (connexion, documents/aperçu, À traiter, dépôt, mobile) ; le reste des 267 e2e la nuit.
- **Feature flags / abstraction** : pour le canal de mise à jour, les workflows et l'import, intégrer derrière un drapeau désactivé plutôt que garder 19 commits hors `main` pendant 2 jours.
- **Revue par différence automatisée** : script qui compare le diff `tests/` (assertions supprimées/assouplies, tests retirés) et refuse automatiquement — cela remplace la partie mécanique du juge (qui a pris ~80 min sur 4 lots) et protège contre `5fa3a72f`.
- **Quarantaine datée** : `echecs-connus.txt` doit porter propriétaire + date d'expiration ; un test connu rouge ne doit pas devenir une liste permanente.
- **Environnements hermétiques** : base de test par lot, ports alloués, image de base partagée, nettoyage automatique des conteneurs (17,86 Go de résidus aujourd'hui).
- **Definition of done mesurée** : la preuve est un artefact vérifiable (log + compte OUI/NON), pas une phrase du rapport ; le wrapper refuse `FAIT` sans elle.

---

## Gouvernance proposée (une page)

**Flux en 4 temps, un seul moteur de porte**
1. **Objectif** : gabarit de 12 lignes, un seul sujet ; le wrapper refuse un objectif vide, crée une base `gedv2_test_<lot>` (ou un verrou strict) et alloue les ports du banc.
2. **Agent** : budget 30 min (UI), 90 min (fonction), 180 min (porte) ; commits français par étape ; il lance **la preuve exacte écrite dans l'objectif** et joint le journal ; en cas de rouge, il écrit `INACHEVÉ` avec la cause, jamais `FAIT`.
3. **Vérification** : automatique d'abord (diff `tests/` sans retrait/affaiblissement, PHPStan 6, classes orphelines, preuve ciblée) ; humaine/IA ensuite seulement sur les points à risque. **Une seule porte ciblée par lot** ; la suite complète tourne en batch avant `main` et la nuit.
4. **Intégration** : immédiate après porte verte (SLA < 30 min), jamais d'attente de 4–6 h ; déploiement `k-ged2` dans les 5 min ; `main` reste la seule branche ; ménage automatique des conteneurs du lot.

**Obligatoire par type de lot**

| | Correction UI | Fonction / domaine | Porte client (RC, pose, maj, sécurité, import) |
|---|---|---|---|
| **Taille / budget** | 1 écran, ≤ 30 min | 1 domaine, ≤ 90 min | 1 porte, ≤ 180 min |
| **Tests agent** | suite `Ui` ciblée + spec e2e modifiée + `maquettes`/`mobile`/`explorateur` si templates/assets + `classes-orphelines` | suites du/des domaine(s) + transverses + e2e impactés ; `--group lent` ciblé si schéma/installateur | preuve **installation neuve** obligatoire (conteneurs, base neuve) + suite complète **une fois** + e2e de fumée |
| **Vérification pilote** | porte ciblée (~5 min) + revue par différence automatique ; captures 1366×768 | porte ciblée (~8 min) + rejeu de 2–3 tests clés + oracle ciblé | rejeu de la preuve + suite complète + **contre-expertise à l'aveugle avant intégration** (20–30 min, script réutilisé) |
| **Contre-expertise** | non | non (revue par différence + oracle scripté) | oui, obligatoire, avant `main` |
| **Suite complète** | non (nuit) | non (batch avant `main` ou nuit) | oui, une fois avant intégration |
| **Banc conteneurs** | non | non (sauf preuve ciblée) | oui ; 1 banc, ou 2 max si noms/ports/bases disjoints et aucune installation de paquets en parallèle |
| **Intégration** | immédiate après porte ciblée | batch toutes les ~2 h ou fin de demi-journée | immédiate après contre OUI |

**Gain de temps estimé**
- Petit lot UI/fonction : mesuré aujourd'hui **67 min en médiane** (28 min agent + 39 min d'attente/vérif). Cible : **30–35 min** (20–25 agent + 5–8 vérif ciblée + 2–5 intégration) → **~35 min gagnées par lot (−50 %)**.
- Lot fonction moyen : 60–120 min agent + 20–40 min post → **−30 à −45 %** par suppression des files de porte et de l'attente de batch.
- Porte client : `rc3` a perdu 105 min en portes rouges/relances + 4 h 48 d'attente après les lots ; en corrigeant la porte et en intégrant par petits lots, **~2–3 h gagnées par cycle RC**. Sur le canal de mise à jour, exiger la preuve complète dès majfix2 aurait évité majfix3/4 (~2 h).
- Coût de la contre-expertise : de 134 min actives pour 4 sessions à ~60 min pour les seules portes client ; 7,36 $ → ~3–4 $ par cycle client.
- **Globalement : −40 à −60 % de temps écoulé sur les lots ordinaires, −30 % sur les portes client.**

**Ce qu'on perd (et comment le borner)**
- Les régressions hors périmètre sont détectées **au batch ou la nuit** au lieu du lot : garder un batch fréquent (≤ 2 h) et la suite complète nocturne.
- Moins de contre-expertise sur les lots ordinaires : risque d'écarts d'oracle subtils (comme les réserves Waelti) ; le script d'oracle et la revue par différence doivent rester obligatoires, et toute porte client garde la contre-expertise.
- La base par lot et le registre de ports ajoutent un peu d'outillage : ~10 lignes dans le wrapper, à écrire une fois.
- Deux bancs en parallèle : le risque overlayfs n'est pas nul ; on le borne par une image de base unique, aucun `apt` concurrent, et retour à 1 banc au moindre signe.
- Moins d'e2e par lot : les régressions inter-écrans sont rattrapées par le fumée + la nuit ; conserver un jeu de fumée stable de 10–15 parcours.

FAIT audit : chronologie 15–17.12 mesurée (5 209 min-lots : 49 % agent, 39 % attente, 6,5 % vérif, 2,6 % contre, 3 % intégration), 8 questions traitées avec chiffres, gouvernance allégée proposée par type de lot (−40 à −60 % sur les lots ordinaires) ; restes : instrumenter les durées de porte/juge et les coûts DeepCode/Codex, décider la base de test par lot et le plafond de 2 bancs, appliquer le gabarit d'objectif et le contrôle de preuve dans les wrappers.
