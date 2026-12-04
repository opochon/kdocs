# Lot v3-depot-veille — la veille du dépôt fichier tourne toute seule

Agent : DeepCode · Juge : à désigner · Secteur : `depot-fileserver` · Date : 04.12.2026

## Constat

Sur une instance installée, l'écran **Dépôt fichier** affichait « 0 contenu garanti » et
« aucun dernier relevé » : la veille du serveur de fichiers n'avait jamais tourné, et rien ne
l'avait planifiée. L'installateur ne posait qu'un manifeste (photographie), sans versions, sans
garantie, sans tâche planifiée.

## Cible livrée

1. **Planification** — `Planification` + `Ordonnanceur` (`schtasks` Windows, `crontab` Linux,
   neutre en test), toutes les 5 minutes, **idempotente** (réinstaller remplace, ne duplique pas),
   **désinstallable** (`php tools/tache.php veille --retirer`). État lu dans le dépôt :
   `.depot-fileserver/planification.json`.
2. **Commande de contrôle** — `php tools/tache.php veille --etat` rend un JSON : dernière
   exécution, durée (ms), fichiers vus, erreurs nommées, fichiers suivis/présents/disparus,
   contenus garantis et manquants, planification et **prochaine exécution**. `--poser` et
   `--retirer` pilotent la tâche ; `--base=<nom>` vise une instance.
3. **Premier relevé à l'installation** — `Installation::poser()` enchaîne manifeste de départ,
   relevé complet **avec progression** (callback `(vus, total)`), puis planification.
   `tools/mettre-a-niveau.php` réenregistre la planification sans relancer tout le fonds.
4. **Reprise sans tout relire** — le scan réutilise l'empreinte quand `taille` et `mtime` sont
   inchangés et que le fichier n'a pas été touché pendant le relevé précédent (fenêtre de
   prudence d'une seconde). `DepotSepare` ne recalcule plus l'empreinte d'un objet déjà garanti et
   n'écrit plus les correspondances inchangées.
5. **Gestes hors GED** — modification → nouvelle version `vNNN` ; suppression → manifeste
   `etat=absent` + `absent_depuis`, contenu toujours garanti, journal « Disparu du serveur de
   fichiers » ; aucune suppression dans la GED.
6. **Écran Dépôt fichier** — dernier relevé (date, durée, fichiers vus), fichiers suivis,
   contenus garantis (vérifiés / manquants), écarts **du dernier relevé**, prochaine exécution,
   planification et bouton **« Relever maintenant »** (même route, même `data-testid`).

## Écrans et composition (R1..R6)

| Écran | Avant | Après |
|---|---|---|
| `/depot-fileserver` | R1..R6 = 0 (déjà recomposé au lot précédent), mais aucune donnée de veille | **0 écart** ; mêmes règles, informations de veille ajoutées sans saisie dans les lignes ni pile de boutons |

Mesuré par `node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /depot-fileserver --captures var/ui`
(compte `testeur@gedv2.test`, Chromium local) :

```
0 écart(s)  /depot-fileserver
TOTAL 0
```

Tous les `data-testid`, routes, noms de champs et actions POST existants sont conservés. Un seul
bouton primaire (Relever maintenant). Les deux formulaires de liste restent des formulaires courts
sans champ texte ; les actions vivent dans la barre de commandes. Capture :
`var/ui/depot_fileserver.png` (hors git).

## Tests et mesures

| Commande | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/DepotFileserver` | **33 tests / 160 assertions**, verts |
| `php vendor/bin/phpunit tests/php/Ui` | **68 tests / 317 assertions**, 5 ignorés connus |
| `php vendor/bin/phpunit tests/php/DepotFileserver tests/php/Ui` | **101 tests / 477 assertions**, 5 ignorés |
| `npx playwright test tests/e2e/depot-fileserver.spec.ts --project=parcours` | **5/5** (4,4 s) |
| `php tests/oracles/depot-fileserver/porte.php` | **6/6 clauses** |
| `php vendor/bin/phpstan analyse src/DepotFileserver` | **0 erreur** |

Oracle principal : `tests/php/DepotFileserver/VeillePlanifieeTest.php` (5 tests). Il génère
**2 000 fichiers FICTIFS** dans un dossier temporaire, puis :

- installation → manifeste + relevé avec progression (2 000 vus / 2 000 garantis / 2 000 versions)
  + tâche posée **une seule fois** (réinstallation comprise) ;
- modification hors GED → version `v002_<empreinte8>` ;
- suppression hors GED → manifeste `absent` + `absent_depuis`, contenu encore présent dans le
  dépôt séparé ;
- second relevé sans changement → `0` version, `0` écart, **moins de 10 s**. Mesure CLI sur ce
  poste (2 000 fichiers, `tools/tache.php veille`) : premier relevé **72 ms**, second relevé
  **23 ms** — les empreintes et dates inchangées ne sont pas relues.

Un cinquième test vérifie que l'installation en `APP_ENV=test` / base `gedv2_test` ne pose
**aucune tâche système** et ne versionne pas le corpus partagé.

## Fichiers

- Nouveaux : `src/DepotFileserver/Ordonnanceur.php`, `OrdonnanceurWindows.php`,
  `OrdonnanceurLinux.php`, `OrdonnanceurNeutre.php`, `Planification.php`, `Installation.php`,
  `EtatVeille.php` ; `tests/php/DepotFileserver/VeillePlanifieeTest.php`,
  `OrdonnanceurEspion.php`.
- Modifiés (secteur) : `Veille.php` (durée, erreurs, cache, progression), `Scanner.php` (cache
  empreinte + `mtime`), `Arborescence.php` (`mtime`), `DepotSepare.php` (idempotence sans relecture),
  `EcranDepot.php`, `Module.php` (forme de repli), `templates/ecrans/depot-fileserver.twig`.
- Modifiés (minimaux, signalés) : `tools/installer.php` (premier relevé + planification),
  `tools/mettre-a-niveau.php` (planification), `tools/tache.php` (tâches `veille` /
  `etat-veille`, options `--etat`, `--poser`, `--retirer`, `--base`).
- Documentation : `docs/secteurs/depot-fileserver.md` (modèle de données, journal du lot).

## Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, `src/DepotFileserver` = **0 erreur**. `phpstan analyse src`
  global conserve **une erreur pré-existante hors secteur** (`src/Apercu/Outils.php:116`,
  `booleanAnd.leftAlwaysTrue`), signalée ici et non corrigée (chemin d'un autre secteur, baseline
  inchangée). Aucune entrée de baseline ajoutée.
- **php-reviewer** : fonctions courtes, `declare(strict_types=1)` partout, aucun contrôleur
  monolithique, docblocks à jour ; les `catch` nomment l'étape et la cause.
- **security-reviewer** : aucune entrée utilisateur dans une commande sans `escapeshellarg` ;
  `crontab` reçoit son entrée par `proc_open([binaire, '-'])` (sans shell) ; `--base` validé par
  `Ged\Socle\BasesAutorisees` ; aucune donnée supprimée par le produit ; en test, un ordonnanceur
  neutre interdit de toucher au planificateur du poste.
- **silent-failure-hunter** : une panne par fichier est tracée dans `dernier-releve.json` et
  n'arrête pas le passage ; un échec de planification est écrit (`posee=false` + `cause`) et
  affiché ; les écritures de manifeste/journal/état lèvent une exception nommée.
- **Environnement** : `tests/php/Socle/InstallateurTest` ne peut pas démarrer sur ce poste —
  l'installateur s'arrête AVANT le bloc de veille sur « moteur PDF absent (vérifiez PyMuPDF
  dans CMD4_PYTHON) », défaut d'environnement hors lot. Le chemin de mise à jour
  (`tests/php/Socle/MiseANiveauTest`) est **7/7 vert**, et le chemin d'installation complet
  (manifeste → relevé → planification) est couvert par l'oracle à 2 000 fichiers avec un
  ordonnanceur espion.
- **TDD** : oracle rouge au premier lancement (`Interface Ged\DepotFileserver\Ordonnanceur not
  found`), puis vert sans affaiblir les 32 tests existants du secteur.

## Passe 2 — re-vérification (04.12.2026)

Aucun élément restant : les cinq points de la cible et l'écran étaient livrés en passe 1. Cette
passe rejoue la porte sur l'arbre tel quel, **sans modifier le code** :

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/DepotFileserver` | **33 tests / 160 assertions**, verts |
| `php vendor/bin/phpunit tests/php/Ui` | **68 tests / 317 assertions**, 5 ignorés connus |
| `php vendor/bin/phpunit tests/php/Socle/MiseANiveauTest.php` | **7/7** (mise à jour → planification) |
| `php tests/oracles/depot-fileserver/porte.php` | **6/6 clauses** |
| `php vendor/bin/phpstan analyse src/DepotFileserver` | **0 erreur** |
| `node tools/ui/verifier-ecrans.mjs --ecrans /depot-fileserver` | **0 écart**, statut 200 |
| `npx playwright test tests/e2e/depot-fileserver.spec.ts --project=parcours` | **5/5** |
| `php tools/tache.php veille --etat` | JSON : derniers compteurs, erreurs, planification, prochaine exécution |
| `php tools/tache.php veille --poser` / `--retirer` (test) | neutre : aucune tâche du poste touchée |

Note d'environnement : le Chromium attendu par Playwright 1.63 était absent du chemin par défaut
(`/srv/kt/pw-browsers/chromium_headless_shell-1243`) ; les mesures ont été rejouées avec
`PLAYWRIGHT_BROWSERS_PATH=/home/olivier/.cache/ms-playwright` (build 1243 présent). Aucun code
n'en dépend.

La capture `var/ui/depot_fileserver.png` (hors git) montre l'en-tête + barre de commandes (un seul
primaire « Relever maintenant »), l'état de la veille sans saisie dans les lignes et les écarts du
dernier relevé dans le volet de droite : R1..R6 à 0.

## Passe 3 — re-vérification (04.12.2026)

Rien de restant : la passe 2 avait déjà constaté que les cinq points de la cible et l'écran étaient
livrés. Cette passe rejoue la porte sur l'arbre **inchangé** (`git status` propre au départ), sans
modifier une ligne de code ni de test :

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/DepotFileserver` | **33 tests / 160 assertions**, verts (1,5 s) |
| `php vendor/bin/phpunit tests/php/Ui` | **68 tests / 317 assertions**, 5 ignorés connus |
| `php vendor/bin/phpunit tests/php/Socle/MiseANiveauTest.php` | **7 tests / 34 assertions**, verts |
| `php tests/oracles/depot-fileserver/porte.php` | **6/6 clauses** |
| `php vendor/bin/phpstan analyse src/DepotFileserver` | **0 erreur** |
| `node tools/ui/verifier-ecrans.mjs --ecrans /depot-fileserver` | **0 écart**, statut 200 (`TOTAL 0`) |
| `npx playwright test tests/e2e/depot-fileserver.spec.ts --project=parcours` | **5/5** (4,3 s) |
| `php tools/tache.php veille --etat` | JSON complet : compteurs, `dernier_releve`, `erreurs`, `planification`, `prochaine` ; en base `gedv2_test` la planification est `posee=false` (ordonnanceur neutre en test), cause nulle, système Linux nommé |

Notes d'environnement, sans incidence sur le code :

- PHP CLI du poste en **8.5.12** (la pile cible est 8.4) : la suite passe telle quelle.
- Chromium toujours attendu par Playwright 1.63 dans `/srv/kt/pw-browsers` (absent) ; mesure rejouée
  avec `PLAYWRIGHT_BROWSERS_PATH=/home/olivier/.cache/ms-playwright` (build 1243).
- Le serveur de mesure a été arrêté avant Playwright (port 8871 partagé) ; le parcours Playwright
  démarre ses propres serveurs 8871/8872 en `DB_NAME=gedv2_test` / `APP_ENV=test`.

Aucun élément de la mission n'étant restant, cette passe ne livre qu'un commit de rapport : la
dernière ligne de code du secteur reste celle de la passe 2, déjà verte.

## Passe 4 — re-vérification (04.12.2026)

Rien de restant après les passes 1 à 3 : les cinq points de la cible, la commande de contrôle et
l'écran sont livrés. Cette passe rejoue la porte sur l'arbre **inchangé** (`git status` propre au
départ), sans modifier le code, les gabarits ni les tests :

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/DepotFileserver` | **33 tests / 160 assertions**, verts (1,5 s) |
| `php vendor/bin/phpunit tests/php/Ui` | **68 tests / 317 assertions**, 5 ignorés connus |
| `php vendor/bin/phpunit tests/php/Socle/MiseANiveauTest.php` | **7 tests / 34 assertions**, verts |
| `php tests/oracles/depot-fileserver/porte.php` | **6/6 clauses** (scan, modification, déplacement, disparition, garantie/export, restauration) |
| `php vendor/bin/phpstan analyse src/DepotFileserver` | **0 erreur** |
| `node tools/ui/verifier-ecrans.mjs --ecrans /depot-fileserver` | **0 écart**, statut 200 (`TOTAL 0`) |
| `npx playwright test tests/e2e/depot-fileserver.spec.ts --project=parcours` | **5/5** (4,3 s) |
| `php tools/tache.php veille --etat` (base `gedv2_test`, `APP_ENV=test`) | JSON complet : compteurs, `dernier_releve`, `erreurs`, `planification`, `prochaine` ; planification `posee=false` (ordonnanceur neutre en test), système Linux nommé |

Notes d'environnement, sans incidence sur le code :

- PHP CLI du poste en **8.5.12** (pile cible 8.4) ; Playwright 1.63 attend son Chromium dans
  `/srv/kt/pw-browsers` (absent) : mesures rejouées avec
  `PLAYWRIGHT_BROWSERS_PATH=/home/olivier/.cache/ms-playwright` (build 1243 présent).
- Le serveur de mesure 8871 a été arrêté avant Playwright, qui démarre ses propres serveurs
  8871/8872 en `DB_NAME=gedv2_test` / `APP_ENV=test`.
- Les fixtures générées par `tests/e2e/preparer-ecrans.php` (dossiers non suivis
  `2026/`, `.ged/`, `.corbeille/`, `.depot-fileserver/`) ont été retirées après mesure ; l'arbre
  reste propre, aucune donnée suivie n'a été touchée.

Capture `var/ui/depot_fileserver.png` : en-tête + phrase grise, barre `.actions` avec **un seul
primaire** (« Relever maintenant »), dépôt en carte, état de la veille en table sans saisie ni pile
de boutons, écarts du dernier relevé dans le volet de droite. R1..R6 à 0.

Aucun élément de la mission n'étant restant, cette passe ne livre qu'un commit de rapport.

## Passe 5 — re-vérification (04.12.2026)

Rien de restant après les passes 1 à 4 : les cinq points de la cible, la commande de contrôle et
l'écran sont livrés. Cette passe rejoue la porte sur l'arbre **inchangé** (`git status` propre au
départ), sans modifier le code, les gabarits ni les tests :

| Vérification | Résultat |
|---|---|
| `php vendor/bin/phpunit tests/php/DepotFileserver` | **33 tests / 160 assertions**, verts (1,5 s) |
| `php vendor/bin/phpunit tests/php/Ui` | **68 tests / 317 assertions**, 5 ignorés connus |
| `php tests/oracles/depot-fileserver/porte.php` | **6/6 clauses** (scan, modification, déplacement, disparition, garantie/export, restauration) |
| `php vendor/bin/phpstan analyse src/DepotFileserver` | **0 erreur** |
| `node tools/ui/verifier-ecrans.mjs --ecrans /depot-fileserver` | **0 écart**, statut 200 (`TOTAL 0`) |
| `php tools/tache.php veille --etat` (base `gedv2_test`, `APP_ENV=test`) | JSON complet : compteurs, `dernier_releve`, `erreurs`, `planification`, `prochaine` ; planification `posee=false` (ordonnanceur neutre en test), système Linux nommé |

Notes d'environnement, sans incidence sur le code :

- PHP CLI du poste en **8.5.12** (pile cible 8.4) ; Playwright 1.63 attend son Chromium dans
  `/srv/kt/pw-browsers` (absent) : mesure rejouée avec
  `PLAYWRIGHT_BROWSERS_PATH=/home/olivier/.cache/ms-playwright` (build 1243 présent).
- Les fixtures générées par `tests/e2e/preparer-ecrans.php` (dossiers non suivis
  `2026/`, `.ged/`, `.corbeille/`, `.depot-fileserver/`) ont été retirées après mesure ; l'arbre
  reste propre, aucune donnée suivie n'a été touchée.

Capture `var/ui/depot_fileserver.png` : en-tête + phrase grise, barre `.actions` avec **un seul
primaire** (« Relever maintenant »), dépôt en carte, état de la veille en table sans saisie ni pile
de boutons, écarts du dernier relevé dans le volet de droite. R1..R6 à 0.

Aucun élément de la mission n'étant restant, cette passe ne livre qu'un commit de rapport.

ETAT: fini
