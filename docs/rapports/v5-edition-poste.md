# Rapport de lot — v5-edition-poste

**Secteur** : édition sur poste (F13) · **Branche** : `ged/v5-edition-poste` · **Auteur** : OPO
**Date** : 06.12.2026 · **Porte** : agent désigné par le secteur (à rejouer)

## 1. Ce qui est livré

### 1.1 L'agent, enfin construit, packagé et téléchargeable

- SDK .NET **10.0.404** installé par winget (`Microsoft.DotNet.SDK.10`, portée utilisateur), puis
  publication **self-contained win-x64 / single-file** :
  `dist/agent-poste/Kdocs.AgentPoste.exe` (53,8 Mo, un seul fichier, aucune dépendance .NET à installer).
- Paquet d'installation **sans droits administrateur** : `dist/Kdocs.AgentPoste-Installateur.zip`
  (exe + `installer-agent.ps1` + `LISEZMOI.txt`). `dist/` est ignoré par git ; le binaire n'entre
  jamais dans le dépôt.
- L'installateur écrit uniquement sous `HKCU` : protocole `kdocs://`
  (`Software\Classes\kdocs`), démarrage à l'ouverture de session
  (`...\CurrentVersion\Run\K-Docs`), icône de barre des tâches (WinForms `NotifyIcon`).
  Données, journaux, file d'envoi et copies de secours sous `%LOCALAPPDATA%\K-Docs`.
- Le paquet est servi par **`GET /reglages/appareils/agent`** et proposé par le bouton
  « Installer l'agent » de l'écran **Réglages › Appareils reliés**. Absence du paquet = **404 nommé**
  (« paquet de l'agent absent »), jamais un 500 muet.

Défauts réels corrigés pendant la mise au point de l'installateur :
1. `"$AdresseServeur…"` : PowerShell avalait l'ellipse dans le nom de variable → `${AdresseServeur}`.
2. `$LASTEXITCODE` n'est pas garanti pour un WinExe → `Start-Process -Wait -PassThru` + `ExitCode`.
3. Mise à jour impossible quand l'agent tournait → arrêt de `Kdocs.AgentPoste` puis attente avant copie.

### 1.2 Appairage

- Écran **`GET /reglages/appareils`** (`src/Edition/EcranAppareils.php`,
  `templates/ecrans/edition-appareils.twig`), relié depuis « Mon profil › Appareils reliés ».
- Code d'appairage **unique** (256 bits) + **code de vérification** courts, affichés **une seule fois**
  dans la session qui les crée. La base ne garde que l'empreinte SHA-256 ; le code clair vit 15 min
  dans `EDITION_CACHE` (`src/Edition/CodeAppairage.php`) et n'apparaît **ni dans l'URL, ni dans un
  journal**. `Jonctions\Appairage::ouvrir()` rend désormais le code clair à l'appelant pour cet
  affichage unique.
- Commande d'installation prête à copier (serveur + code + vérification + nom du poste, **jamais le
  jeton**), révocation d'un appareil, liste des appareils `kdocs` actifs.
- Routes ajoutées à `DroitsRoutes` (permission `documents:lire`, session + CSRF) et au banc de
  sécurité (charges CSRF défensives).

### 1.3 Boutons d'ouverture, badge et conflit visibles

- **Fiche** : le bouton principal devient « Ouvrir dans Word », « Ouvrir dans Excel » ou
  « Ouvrir dans PowerPoint » selon `Ged\Edition\Formats`, pour un compte qui peut modifier ; le lien
  est `kdocs://ouvrir/<id>` (action + identifiant numérique uniquement).
- **Liste Documents** : le menu de ligne propose la même action, avec le bon libellé.
- **Agent absent ou non appairé** : le clic n'ouvre pas un lien mort ; un encart nomme le manque et
  propose l'installation. **Agent appairé mais muet** : après 1,8 s sans blur/navigation, le même
  encart s'affiche (« l'agent ne répond pas » + installation).
- **Badge visible** dans la fiche :
  `Ouvert par <compte> sur <POSTE> depuis HH:MM` (`document-ouverture-visible`), avec la mention
  « Peut-être abandonné » au-delà du délai. Preuve visuelle :
  `var/captures/word-fiche-ouvert.png`.
- **Versions** : chaque enregistrement stable déposé par l'agent crée une version, avec l'empreinte
  SHA-256 du fichier et le commentaire « Enregistré depuis le poste sur POSTE ». L'auteur est le
  compte, le poste vient du jeton ; **le jeton n'est jamais écrit**.
- **Conflit visible** : une version parallèle (`version_parallele` dans `document_collaboration`)
  apparaît désormais dans la fiche, en plus des conflits de check-out web, avec auteur et date
  (`src/Ui/Document.php`, `conflits()`). L'alerte `fiche-conflit-visible` renvoie vers la comparaison.
- **Messages Outlook** : `.msg` / `.eml` sont en **lecture seule** (`Formats::LECTURE_SEULE`) ;
  « Ouvrir » = aperçu/téléchargement, jamais `kdocs://`, et l'API refuse leur versionnage (403 nommé).

## 2. Parcours réel sur M1 (vrai Word, vrai Excel)

Environnement : Windows M1, Word et Excel installés, agent réel enrôlé sur `POSTE-M1-EDITION`,
serveur de test `http://127.0.0.1:8876`, base `gedv2_test`. Résultat machine
`var/agent-reel/parcours-resultat.json` (run du 06.12.2026, 18:51–18:54 UTC) :

| Scénario | Attendu | Constat |
|---|---|---|
| Word depuis la fiche | Word s'ouvre sur la copie locale, Ctrl+S → version, empreinte identique, fermeture → badge levé | **v1 → v2**, `empreinte_locale = empreinte_serveur = b1a2b867…` ; `badge_leve = true` |
| Excel depuis la fiche | idem | **v1 → v2**, `empreinte_locale = empreinte_serveur = bedf7dc0…` ; `empreinte_egale = true` |
| Modification concurrente | version parallèle, rien d'écrasé | v2 → dépôt concurrent **v3** → Ctrl+S Word **v4**, `parallele_tracee = true` |
| Coupure réseau | envoi mis en file, rattrapé au retour | file = **1** entrée, aucune version pendant la coupure, serveur redémarré, **v4 → v5** livrée |
| Restauration HKCU | état d'origine | `protocole=False run=False` (aucun protocole ni démarrage avant le test) |

Un run antérieur, avec le même code de file (avant le verrou d'instance unique), a mis **2
enregistrements hors ligne** en file et les a livrés après redémarrage (**v4 → v6**). Le run final
ci-dessus n'a produit qu'un enregistrement hors ligne (le second Ctrl+S n'a pas été émis par le
pilote Word) ; la file et le rattrapage sont néanmoins prouvés sur les deux runs.

### Journal de l'agent (extrait, `var/captures/agent-journal.log`)

```
2026-12-06T19:51:… INFO  enrôlement      poste « POSTE-M1-EDITION » relié au compte edition-e2e-manager@gedv2.test
2026-12-06T19:51:… INFO  surveillance    dossier de travail surveillé : C:\Users\opochon\AppData\Local\K-Docs\Travail
2026-12-06T19:51:… INFO  ouverture depuis la GED  document 6174 ouvert … (version 2)
2026-12-06T19:51:… INFO  ouverture       document 6174 signalé ouvert
2026-12-06T19:52:… INFO  file d’envoi    document 6174 mis en file (base v2, 827b46a44174…)
2026-12-06T19:52:… INFO  file d’envoi    document 6174 livré en version 4 (conflit signalé, rien d’écrasé)
2026-12-06T19:52:… INFO  file d’envoi    document 6174 mis en file (base v4, da56e257a070…)
2026-12-06T19:52:… INFO  file d’envoi    document 6174 livré en version 5
```

### Défauts produits trouvés et corrigés par ce parcours

1. **Ctrl+S perdu sous verrou Word** : `IOException` sur le fichier tenu par Office. L'empreinte et
   la mise en file sont maintenant **réessayées 20 s** (`CoordinateurEnvoi`), avec un avertissement
   nommé au-delà ; l'instantané est copié en **lecture partagée** (`FileShare.ReadWrite | Delete`)
   au lieu de `File.Copy`, car Word garde le handle ouvert après l'enregistrement.
2. **Badge jamais levé** : l'entretien des ouvertures était derrière la passe de copies de secours
   (2 min, parfois bloquée par une boîte Office). Passe dédiée **toutes les 10 s**
   (`AgentPosteApplication`), indépendante des copies de secours.
3. **Document fantôme** : un document d'une session précédente, supprimé de la GED, faisait échouer
   toute la passe (`404`). Chaque geste est isolé ; un refus définitif n'est plus réessayé et
   n'empêche pas la fermeture des autres documents (`ServiceOuvertures`).
4. **Double instance** : deux lancements rapprochés pouvaient démarrer deux agents (double
   surveillance, versions en double). Un **mutex de session** `Local\Kdocs.AgentPoste.Instance`
   garantit une instance unique ; la seconde transmet son lien et se retire (`Program.cs`).
5. Fichiers techniques Word (`.wbk`, `.asd`) ignorés par la surveillance : ce ne sont pas des
   versions.

### Captures

| Fichier | Ce qu'on voit |
|---|---|
| `var/captures/word-fiche-ouvert.png` | fiche avec **« Ouvrir dans Word »** et badge **« Ouvert par edition-e2e-manager@gedv2.test sur POSTE-M1-EDITION depuis 19:51 »** |
| `var/captures/word-fiche-versions.png` | historique des versions après Ctrl+S |
| `var/captures/word-fiche-ferme.png` | badge levé après fermeture de Word |
| `var/captures/excel-ouvert.png` | Excel ouvert sur la copie locale |
| `var/captures/conflit-fiche.png` | fiche au moment de la version parallèle (v4) ; l'alerte `fiche-conflit-visible` est couverte par `EcranEditionTest::testLaFicheRendVisibleUneVersionParallele` (capture antérieure à l'ajout de l'alerte, non régénérée à cause du banc concurrent qui casse `gedv2_test`) |
| `var/captures/reseau-fiche-versions.png` | versions après rattrapage réseau |
| `var/ui/reglages_appareils.png` | écran Appareils reliés composé (Fluent 2) |
| `var/ui/documents_9010.png` | fiche Documents composée |

## 3. Sécurité

- URL `kdocs://` : **action + identifiant numérique** seulement ; analyse stricte existante
  (`ouvrir/<id>`), aucune donnée métier, aucun jeton.
- L'agent ne parle **qu'à l'adresse fixée à l'enrôlement** (`ClientEdition`), pas à l'URL reçue.
- Jeton d'appareil : **empreinte SHA-256 en base**, chiffré DPAPI sur le poste, jamais journalisé ;
  l'écran d'appairage ne l'affiche jamais.
- CSRF sur les deux POST de l'écran ; permission `documents:lire` ; révocation = marquage, aucune
  suppression de donnée utilisateur.
- Aucune requête `DELETE` sur les données utilisateur ajoutée par ce lot.

## 4. Portes qualité exécutées

| Porte | Résultat |
|---|---|
| `phpstan analyse` (fichiers du lot) | **0 erreur** |
| `phpunit tests/php/Edition` | **78 tests / 299 assertions OK** (run propre) ; après ajout du test de conflit visible, `EcranEditionTest` **5/5 OK**. Les relances globales suivantes ont été polluées par un agent concurrent (`eclat.xml`) qui supprime `document_versions` / recrée `version` en pleine exécution : erreurs `table not found` / `column already exists`, **sans rapport avec le lot**. |
| `phpunit tests/php/Jonctions/AppairageTest.php` | **4 tests / 36 assertions OK** |
| `dotnet test` (agent complet, F13 réel inclus) | **226 tests, 0 échec**, 43 s |
| `tools/ui/verifier-ecrans.mjs` | **0 écart** sur `/documents/9010` et `/reglages/appareils` à 1440 px |
| `tools/banc/sonde-securite.php` | nos 2 routes POST ne figurent plus dans les échecs (charges CSRF ajoutées) ; le banc échoue encore sur **47 routes d'autres secteurs** (pré-existant) |
| `tools/banc/contrat.php` | échoue sur `GET /archives : 500`, route **hors lot** (pré-existant) ; aucune route du lot en échec |
| `tools/ui/capture-page.cjs` | utilisé pour toutes les captures ; repli `playwright` → `@playwright/test` ajouté car `@playwright/test` n'est pas installé dans ce worktree |

## 5. Écrans et composition

- Un seul en-tête, un seul rail ; barre d'actions sous le titre ; bouton primaire unique par écran.
- Composants Fluent 2 / Bootstrap / Twig existants ; **aucun HTML de maquette copié, aucun style
  inline**. L'écran Appareils est transposé avec `Bascule` et les jetons `ged.css`.
- `tools/ui/maquettes.json` déclare `AppareilsRelies` ; capture et comparaison visuelle réalisées.
- Libellés et dates exacts de la maquette ; `data-testid` sur chaque élément actionnable du lot.

## 6. Outlook — ce qu'il faudrait pour « Classer dans K-GED » (hors lot)

Un complément Outlook devrait :
1. lire le message sélectionné (`.msg`/`.eml`) et le déposer comme **pièce non versionnée**
   (type Courrier, expéditeur, date, objet) via le **canal local de l'agent**, jamais avec le jeton ;
2. proposer le classement dans un dossier et l'ajout d'étiquettes ;
3. rattacher le message à un document existant (relation typée).

Prérequis : trancher **Office.js vs COM/VSTO** (étape 0 du secteur), puis ajouter un contrat
`POST /api/v1/edition/messages` (multipart + métadonnées) et la liste blanche `.msg/.eml` en dépôt,
sans jamais en faire une version bureautique. Ce lot se limite à l'ouverture en lecture seule.

## 7. Limites et points à rejouer

- Les relances PHPUnit globales sont sensibles aux agents concurrents qui manipulent `gedv2_test` ;
  la porte doit être rejouée avec le verrou de base partagé, hors `eclat.xml`.
- Le run final de coupure réseau n'a émis qu'un enregistrement hors ligne ; le multi-envoi (2 en
  file, v4 → v6) est prouvé par le run précédent, à rejouer si l'on veut les deux dans un même
  relevé.
- Le banc contrat échoue sur `GET /archives` (hors lot) ; la sonde sur 47 routes POST d'autres
  secteurs. Aucune de ces routes n'appartient à `v5-edition-poste`.
- Aucun `git push` effectué ; binaire et paquet restent dans `dist/` (ignoré).

ETAT: fini
