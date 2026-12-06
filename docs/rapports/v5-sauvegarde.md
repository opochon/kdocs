# LOT v5-sauvegarde — rapport

Agent : DeepCode (trigramme OPO) · Date : 06.12.2026 · Branche : `v5-sauvegarde`
Décision d'Olivier (02.12) : l'archivage peut se faire par sauvegarde de la base et des dossiers.

## 1. Ce qui est livré

### 1.1 Archive complète et cohérente

`php tools/sauvegarde.php` (ou le bouton « Lancer une sauvegarde maintenant ») produit
`<destination>/kged-<base>-AAAAMMJJ-HHMMSS.tar.gz` contenant :

| Élément | Source | Preuve |
|---|---|---|
| `base.sql` | `mariadb-dump --single-transaction --quick --skip-lock-tables --no-tablespaces --routines --triggers --events` | aller-retour réel sur `gedv2_test` (table sonde supprimée puis restaurée) |
| `documents/` | `STORAGE_ROOT` entier : fichiers, `.meta.json`, `.ged/` (nomenclature, règles), `.versions/`, `.corbeille/` | test d'extraction + hash SHA-256 |
| `configuration/.env` | `.env` avec secrets chiffrés (AES-256-GCM, `SAUVEGARDE_CLE`) ou remplacés et signalés | tests « aucun secret en clair » et « secrets chiffrés » |
| `journal/audit.ndjson` | journal d'audit de l'instance | présence vérifiée dans l'archive |
| `manifeste.json` | format, date, base, version, build, nombre de documents, `chemin/taille/sha256` de chaque fichier | `Manifeste::verifier()` rejoue chaque empreinte, nomme les écarts |

Le mot de passe MariaDB ne passe jamais par l'argv : fichier d'options temporaire (0600), supprimé
aussitôt (`DumperMariaDb`, `RestaurateurMariaDb`). Les binaires sont localisés dans l'ordre :
`SAUVEGARDE_MARIADB_DUMP`/`CLIENT`, PATH, installations usuelles (WAMP/XAMPP, `/usr/bin`).

### 1.2 Destination, rétention, garde-fou disque

- Destination locale ou **partage UNC** : `SAUVEGARDE_DESTINATION`, surchargeable par
  `var/sauvegarde.json` depuis l'écran (réglage sans réécrire le `.env`).
- Rétention `7 / 4 / 12` par défaut (quotidiennes / hebdomadaires / mensuelles), configurable.
  Les archives hors quota sont **rangées** sous `<destination>/.anciennes/` et journalisées : aucune
  suppression de donnée par le produit.
- Garde-fou disque : refus **avant** écriture si l'espace libre descendrait sous le seuil (20 % par
  défaut) ; message nommé (destination, % libre, seuil, taille estimée). Une mesure illisible est
  aussi un refus.

### 1.3 Planification et écran

- Planificateur **existant** `Ged\DepotFileserver\Ordonnanceur` (tâche Windows `\GED\<base>-sauvegarde`
  ou crontab), réveil horaire ; `tools/sauvegarde.php --auto` ne sauvegarde qu'une fois par jour
  après l'heure configurée (02:00 par défaut). En environnement de test, l'ordonnanceur neutre est
  forcé : aucun crontab/schtasks n'est touché.
- Écran Application, section « Stockage et sauvegardes » (bloc localisé) :
  dernière réussite, taille, nombre de documents, prochaine exécution, destination, % disque libre,
  état des secrets, alerte d'échec, rétention/destination modifiables, « Lancer une sauvegarde
  maintenant », « Planifier chaque nuit », restauration complète (instance vide + confirmation
  `RESTAURER`), restauration d'un document.
- La ligne « Sauvegarde » des tâches planifiées porte un vrai bouton `Lancer` (POST
  `/application/sauvegarde/lancer`), y compris sur l'écran transposé par défaut ; l'échec y est
  aussi visible (`data-testid="sauvegarde-alerte"`).
- Toutes les mutations sont sous `application:administrer` (`DroitsRoutes`, bloc localisé) et sous
  le CSRF de la garde centrale. Toute issue revient par un paramètre nommé ; jamais un 500 muet.

### 1.4 Restauration sans écrasement

- **Complète** : dans une instance VIDE uniquement (0 document en base, 0 fichier dans le fonds) et
  après confirmation explicite. Le manifeste est vérifié **avant** toute écriture ; sinon refus
  nommé « l'instance n'est pas vide (N documents, M fichiers)… aucun écrasement silencieux ».
  `.env` restauré ne remplace jamais celui de l'instance (`.env.restaure-<ts>`), journal d'audit
  déposé à part sous `var/restaurations/`.
- **Un document** : si le fichier vivant existe, la copie restaurée part sous
  `.restaurations/<horodatage>/` avec son `.meta.json` et ses versions ; le fichier vivant n'est
  jamais remplacé. Les chemins `..`, absolus et lecteurs Windows sont refusés.

## 2. Écran : mesure et comparaison

- Routes mesurées : `/application` et `/application?classique=1` (serveur de test 8871, compte
  synthétique).
- `node tools/ui/verifier-ecrans.mjs --ecrans '/application'` → **0 écart** (R1..R13).
- `node tools/ui/verifier-ecrans.mjs --ecrans '/application?classique=1'` → **0 écart** ; durée
  serveur mesurée ≈ 0,2 s (le `duree_ms` du navigateur inclut le chargement des ressources du cadre
  et varie avec la charge du poste).
- Captures : `var/ui/application.png` (écran par défaut) et
  `var/ui/application-sauvegardes.png` (section). Comparées à
  `maquettes-kged/captures/Application.png` : même en-tête, même rail, mêmes 8 sections, mêmes
  cartes d'état, même table de tâches ; la ligne « Sauvegarde » (présente dans la maquette) est
  désormais reliée à une vraie action. Les valeurs réelles remplacent les valeurs fictives de la
  maquette (stockage 93 % du poste, 21 documents du corpus) — c'est la règle « aucune valeur
  inventée ».

## 3. Tests

| Suite | Résultat |
|---|---|
| `tests/php/Sauvegarde/` (7 fichiers) | **28 tests, 160 assertions** verts |
| `tests/php/Ui/ApplicationSauvegardeTest.php` | 3 tests verts |
| `tests/php/Ui/` complet | 274 tests, 3 échecs **uniquement PDF/A connus et tolérés** (`PdfaEcranTest`) |
| `tests/php/Socle/CorbeilleTest.php` (garde zéro DELETE) | 5 tests verts ; aucun `DELETE FROM` dans `src/Sauvegarde` |
| PHPStan niveau 6 | **0 erreur** |
| `tools/ui/verifier-ecrans.mjs` | 0 écart sur les deux routes de l'écran Application |

Cas couverts : archive complète + manifeste vérifiable, secret absent en clair, secret chiffré,
garde-fou disque, échec de dump journalisé, rétention 7/4/12, archive altérée refusée, aller-retour
réel `mariadb-dump`/client MariaDB, restauration dans une instance vide (hash identiques), refus
d'écrasement (sans confirmation / instance peuplée / manifeste falsifié), restauration d'un document
avec et sans fichier vivant, chemin hors archive refusé, planification idempotente et prochaine
exécution à 02:00 Europe/Zurich, destination UNC, routes HTTP (Lancer, réglages, restauration
refusée nommée).

## 4. Demandes hors secteur (faites, signalées)

- `src/Kernel.php` : `'Sauvegarde'` ajouté à la liste des modules (une entrée).
- `src/Securite/DroitsRoutes.php` : 5 routes POST sous `application:administrer` (bloc localisé).
- `src/Ui/Application.php`, `src/Ui/Ecrans.php`, `src/Ui/Maquette/FournisseurApplication.php`,
  `templates/ecrans/application.twig`, `templates/maquette/pages/Application.twig` : état, section,
  Lancer réel et alerte (blocs localisés, aucun repère existant retiré).
- `.env.example` : bloc `SAUVEGARDE_*` (destination, rétention, heure, seuil, clé, binaires).
- Constat hors secteur : `.env.example` porte des valeurs d'API ressemblant à de vrais secrets
  (préexistant). À traiter par Sécurité/Harness ; le lot ne les recopie jamais en clair dans une
  archive.

## 5. Porte qualité (ECC)

- Analyse statique : `php vendor/bin/phpstan analyse --memory-limit=2G` → `[OK] No errors`.
- Revue sécurité : argv en tableau sans shell, identifiants MariaDB par fichier d'options temporaire,
  archive sans secret en clair prouvée par test, chemins de restauration bornés, archive réduite à un
  nom de fichier de la destination configurée, aucune suppression de donnée utilisateur.
- Revue silence : chaque panne est nommée et journalisée ; registre de destination lisible même si
  le journal d'audit est indisponible (`error_log` de la cause réelle, jamais une erreur avalée).
- TDD : oracles écrits et vus rouges avant le code, non affaiblis ensuite.

## 6. Commits

- `sauvegarde: archive complète, manifeste, rétention et restauration (OPO)`
- `sauvegarde: écran Application, planification et routes (OPO)`
- `sauvegarde: extraction d'archive portable, sans binaire tar (OPO)`

## 7. Correction tentative 1 (refus de porte)

Cause nommée par la porte : `Ged\Tests\Explorateur\ArbreCompletTest` — « arbre complet construit en
1504.4 ms », oracle `assertLessThan(0.5, …)` de `copies/3` ligne 122.

1. **Ce test n'est pas dans un chemin du lot** : `git diff origin/v2...HEAD --
   tests/php/Explorateur/` est vide ; le lot n'a modifié ni l'Explorateur ni son arbre.
2. **L'oracle rejoué était périmé** : la ligne 122 de la copie d'éclat (`assertLessThan(0.5, $duree)`)
   n'existe plus sur `origin/v2` depuis `f5d22473` (correctif v5-e2e-documents tentative 3, 06.12
   21:09), qui mesure la MÉDIANE de cinq passes et un « parcours nu » de référence, budget absolu de
   0,5 s conservé sur machine calme. La branche du lot repose sur ce commit ; le fichier est identique
   à `origin/v2`. Rejoué ici : `ArbreCompletTest` **4 tests / 45 assertions, OK** en 4,9 s.
3. **Défaut réel du lot**, révélé par la porte sous « dépendances d'ordre » : `RestaurationTest`
   vidait la table `documents` de la base de test PARTAGÉE par un `DELETE FROM documents` hors
   transaction. `Apercu\ModuleTest` (aucun `setUp`, lit l'index) rendait alors 404 en lot. Preuve par
   sonde : document id 424242 posé, `RestaurationTest` rejoué → **0** document restant avant
   correctif, **1** après ; `Apercu\ModuleTest` **7/7 vert** après la correction (5 échecs en lot).
4. **Correctif** : le vidage se fait dans une TRANSACTION annulée en `finally`. L'oracle « instance
   vide » est inchangé (0 document pendant la restauration), aucun test affaibli, sauté ni supprimé ;
   la base partagée garde ses lignes pour les classes suivantes.

Rejeu : `RestaurationTest` 8/8 · `Sauvegarde` + `ApplicationSauvegardeTest` 28/28 ·
`ArbreCompletTest` 4/4 · `Apercu\ModuleTest` 7/7 · `PdfaEcranTest` 5/5 · PHPStan `[OK] No errors`.

ETAT: fini
