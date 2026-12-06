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

## 8. Passe 2 (correcteur OPO, 06.12.2026)

### 8.1 Cause du refus de la porte : arbre non propre

La porte avait refusé `tests/e2e/preparer-edition-serveur.php` modifié mais non committé (ajout du compte
`edition-e2e-chef@gedv2.test`, manager **sans appareil appairé**). Le fichier est désormais committé
(`ad8662cc`) ; l'arbre est propre et le compte sert au nouvel oracle « pas de lien mort ».

### 8.2 Défaut réel trouvé dans le journal de l'agent : boucle serrée du canal local

Le journal du parcours M1 (`var/captures/agent-journal.log`, 06.12) contenait **469 765 avertissements**
`canal local — message non reçu : Toutes les instances des canaux de communication sont occupées`
(**470 039 lignes, 64 Mo**) : quand le tuyau nommé était indisponible, `ServeurIpc` réessayait sans pause
et écrivait une ligne par tentative.

- Correctif `CanalIpc.cs` : pause de **500 ms** entre deux tentatives et **un avertissement au plus toutes
  les 30 s** ; le nom du tuyau est injectable pour l'oracle.
- Oracles xUnit ajoutés (`CanalIpcTests`) : canal occupé → au plus 3 avertissements en 700 ms (sans le
  correctif : des milliers) ; canal libre → le message `kdocs://ouvrir/42` est bien reçu.
- Rouge constaté avant le correctif (3 erreurs de compilation), vert après ; **`dotnet test` complet :
  228 tests, 0 échec** (Word/Excel réels inclus, 3 min 48).
- Binaire reconstruit : `dist/agent-poste/Kdocs.AgentPoste.exe` **53 812 196 octets** (single-file,
  compressé, self-contained win-x64) ; paquet `dist/Kdocs.AgentPoste-Installateur.zip`
  **48 105 538 octets**. `tester-installateur.ps1` rejoué : installation HKCU, clés vérifiées,
  désinstallation propre, données utilisateur conservées ; état HKCU restauré (`kdocs` absent).
- Parcours réel M1 rejoué avec ce binaire : le journal de l'agent passe à **26 lignes / 2 683 octets,
  zéro avertissement** (contre 470 039 lignes / 64 Mo) ; aucune rafale de messages du canal local.

### 8.3 « Ouvrir dans Word » sans agent : aucun lien mort, sur la fiche ET la liste

- Le clic intercepte désormais toujours l'événement (`preventDefault`) avant d'appeler l'agent : même si
  l'élément est un lien de repli, aucun `kdocs://` n'est suivi quand l'agent manque
  (`public/assets/js/ui/fiche-maquette.js`).
- Fiche **classique** (`?vue=classique`, repli) : le serveur ne rend plus de `kdocs://` sans appareil ;
  un encart `agent-fiche-absent-serveur` nomme le manque et un bouton `agent-fiche-installer-serveur`
  mène à `/reglages/appareils#appareils-appairage`.
- Oracles : `EcranEditionTest` (fiche transposée `agent:false` + message + offre ; fiche classique sans
  `kdocs://` et action vers l'appairage) et E2E `edition-serveur.spec.ts` avec le compte sans appareil
  (fiche **et** menu de ligne Documents), qui vérifie aussi que l'URL ne change pas au clic.
- Preuve de rendu direct du gabarit classique (sans base, oracle Twig) :
  `ALERTE=oui · INSTALL=oui · KDOCS=non · CIBLE=appairage` ; contrôle positif avec appareil :
  `ALERTE=non · KDOCS=oui`.

### 8.4 Oracle du parcours F13 : le verdict « rattrapé » était faux négatif

`var/agent-reel/parcours.php` exigeait `+2` versions après rétablissement, même quand Word n'avait émis
qu'un seul enregistrement observable ; le relevé du 06.12 (v4 → v5, **1 entrée en file**, aucune version
pendant la coupure) prouvait pourtant le rattrapage. La condition compte désormais **toutes les entrées
réellement mises en file** (`version_max >= avant + max(1, en_file)`) et exige `en_file >= 1` : elle ne
peut plus passer à vide ni refuser un envoi unique légitime.

Rejoué avec le binaire corrigé le 06.12 à 21:52–21:53 : coupure v4 → v5, `entrees_file=1`,
`versions_pendant_coupure=4`, `serveur_redemarre=true`, **`rattrape=true`**, `versions_finales=5`.

### 8.5 Portes rejouées

| Porte | Résultat |
|---|---|
| `dotnet test` (agent complet) | **228 tests, 0 échec**, 3 min 48 |
| `phpunit tests/php/Edition` | **81 tests / 321 assertions OK** (dont les deux oracles « sans agent ») |
| `phpstan analyse src/Edition tests/php/Edition` | **0 erreur** (2 erreurs de test préexistantes corrigées) |
| Playwright `edition-serveur.spec.ts` | **3/3 OK** (manager, lecteur, manager sans appareil) |
| `verifier-ecrans.mjs /documents/9010` | **0 écart** (R1–R13, seul) |
| `verifier-ecrans.mjs /reglages/appareils` | **0 écart** (R1–R13, seul) |
| `tester-installateur.ps1` | **OK**, HKCU restauré |
| Parcours réel M1 (Word/Excel), rejeu 21:52–21:53 | Word v1→v2 (empreinte `4a0a7827…` identique), Excel v1→v2 (empreinte égale), conflit v2→v3→v4 tracé, coupure v4→v5 `rattrape=true`, badge levé, HKCU `protocole=False run=False` |
| Journal de l'agent après correctif | **26 lignes / 2 683 octets, 0 avertissement** |

Une course de test a été trouvée et corrigée au rejeu : sur la fiche classique du lecteur, le clic sur
l'onglet « Versions » pouvait précéder le câblage du module `ged.js` (onglet encore inerte). L'oracle attend
maintenant la fin du chargement (`waitForLoadState('load')`) avant de cliquer ; **3/3** au rejeu final.
Aucun affaiblissement d'assertion.

### 8.6 Écart R10 transversal, hors secteur

Mesurés ensemble, `/reglages/appareils` (cadre commun `layout.twig`, `data-cadre="v5"`) et les écrans
encore **transposés** (`/documents/9010`, `/application`, `/journaux`…) diffèrent d'en-tête et de rail dans
le DOM (`header.top` inline de la maquette contre `partiels/entete.twig`). Visuellement, la capture de
`/reglages/appareils` reproduit bien l'en-tête de `Reglages.png` (même bleu, même recherche, même
« Nouveau »). La migration des gabarits transposés vers le cadre v5 appartient aux lots d'écrans
concernés : **demande hors secteur**, pas une régression de ce lot. Mesuré seul, chaque écran du lot est à
**0 écart R1–R13**.

## 9. Passe 3 (correcteur OPO, 06.12.2026) — arbre propre et portes rejouées

### 9.1 Le refus « arbre non propre » ne se reproduit pas

À la reprise, `git status --porcelain` est **vide** : aucun fichier modifié ni non suivi. Le fichier mis en
cause par la porte, `tests/e2e/preparer-edition-serveur.php`, est **versionné** et son contenu dans l'arbre
est **identique à `HEAD`** (`git diff --stat` vide) ; il contient le compte additif
`edition-e2e-chef@gedv2.test` introduit en passe 2 (`ad8662cc`) et rien n'a été retiré : l'ajout ne touche
aucune assertion existante. `php -l` : aucune erreur de syntaxe. L'oracle E2E qui l'utilise passe (9.2).
Le refus correspondait donc à un état transitoire du fichier, pas à un reste du lot.

### 9.2 Portes rejouées sur `HEAD` (6f086ea5)

| Porte | Résultat |
|---|---|
| `git status --porcelain` | **propre** (0 ligne) |
| `php -l tests/e2e/preparer-edition-serveur.php` | **aucune erreur** |
| `phpunit tests/php/Edition` | **81 tests / 321 assertions OK** (1 min 18) |
| `phpstan analyse src/Edition tests/php/Edition` | **0 erreur** |
| Playwright `edition-serveur.spec.ts` | **3/3 OK** (28,8 s), ports 8871/8872 libérés au préalable |
| `verifier-ecrans.mjs --ecrans /documents/9010` (seul) | **0 écart** (R1–R13, 1 254 ms) |
| `verifier-ecrans.mjs --ecrans /reglages/appareils` (seul) | **0 écart** (R1–R13, 508 ms) |
| `verifier-ecrans.mjs` les deux ensemble | **2 écarts R10 sur `/reglages/appareils`** : artefact de référence déjà décrit en 8.6 (le premier écran mesuré, la fiche transposée, sert de cadre de référence) ; **aucune régression** du lot |
| HKCU après tests | `kdocs` **absent**, `Run\K-Docs` **absent**, aucun `Kdocs.AgentPoste.exe` |
| Processus de test | serveur `php -S :8871` arrêté, **port libre** ; aucun navigateur/node laissé |

### 9.3 Captures relues et comparées aux maquettes

- `var/ui/documents_9010.png` (1440 px, fraîche) contre `captures/Fiche.png` : même en-tête, même rail,
  barre d'actions sous le titre, trois volets (aperçu / Propriétés), champ+action conformes ; la pièce
  mesurée est un **PDF**, donc l'action principale est bien « Ouvrir » (pas « Ouvrir dans Word »).
- `var/ui/reglages_appareils.png` contre `captures/Reglages.png` : en-tête et rail identiques au cadre,
  `h1` + phrase grise, **un seul primaire** (« Installer l'agent »), cartes Appairage / Appareils / Ce que
  fait l'agent — structure de la maquette.
- `var/captures/word-fiche-ouvert.png` (parcours réel M1) : « **Ouvrir dans Word** » et badge
  « **Ouvert par edition-e2e-manager@gedv2.test sur POSTE-M1-EDITION depuis 21:52** » sur un `.docx`,
  ce que l'oracle Playwright revérifie sur `HEAD` (test « sans agent appairé » compris).

## 10. Passe 4 (correcteur OPO, 06.12.2026) — refus de porte « fichier non commité »

### 10.1 La cause était un état antérieur au commit, pas un reste du lot

- À la reprise, `git status --porcelain --untracked-files=all` rend **0 ligne**.
- `git hash-object tests/e2e/preparer-edition-serveur.php` et
  `git rev-parse HEAD:tests/e2e/preparer-edition-serveur.php` donnent **le même blob**
  (`23efb6310c81f998fd4484f0c1d7fd35fca8cece`) : le contenu de l'arbre est exactement celui de `HEAD`.
- Le seul apport du lot dans ce fichier est **additif** : le compte `edition-e2e-chef@gedv2.test`
  (commit `ad8662cc`, **+10 lignes, 0 suppression**), utilisé par l'oracle « sans agent appairé, pas de
  lien mort ». Aucune assertion existante n'est touchée ; `php -l` : aucune erreur de syntaxe.
- Le refus décrivait donc l'état d'avant `ad8662cc` (fichier modifié en attente de commit), pas un
  travail en cours. Il **ne se reproduit pas** après commit, y compris après une exécution complète des
  portes ci-dessous (elles n'écrivent que sous `var/`, ignoré) : vérifié avant **et** après.

### 10.2 Portes rejouées sur `HEAD` (`c27644d1`)

| Vérification | Résultat |
|---|---|
| `git status --porcelain` avant les portes | **propre** (0 ligne) |
| `phpunit tests/php/Edition` | **81 tests / 321 assertions OK** (40,7 s) |
| `phpstan analyse src/Edition tests/php/Edition` | **0 erreur** |
| Playwright `edition-serveur.spec.ts` (projet `parcours`) | **3/3 OK** (30,3 s) : manager, lecteur, manager sans appareil |
| `verifier-ecrans.mjs --ecrans /documents/9010` (seul) | **0 écart** (R1–R13) |
| `verifier-ecrans.mjs --ecrans /reglages/appareils` (seul) | **0 écart** (R1–R13) |
| `git status --porcelain` après les portes | **propre** (0 ligne) |
| HKCU | `protocole=False run=False`, aucun `Kdocs.AgentPoste.exe` |
| Processus | serveur `php -S :8871` arrêté, ports 8871/8872 **libres**, navigateurs Playwright orphelins arrêtés |

### 10.3 Captures fraîches relues (22:07) contre les maquettes

- `var/ui/documents_9010.png` contre `captures/Fiche.png` : même en-tête et même rail (section
  Administration incluse), fil d'Ariane, `h1` + badges, **barre d'actions sous le titre** avec un seul
  primaire, visionneuse et volet Propriétés à onglets ; la pièce étant un PDF, l'action principale reste
  **« Ouvrir »** (règle « zéro factice ») et non « Ouvrir dans Word ».
- `var/ui/reglages_appareils.png` contre `captures/Reglages.png` : en-tête et rail identiques au cadre,
  `h1` + phrase grise, **un seul primaire** (« Installer l'agent »), cartes Appairage / Appareils / Ce que
  fait l'agent, aucun style en ligne.
- Les preuves du parcours réel M1 (`var/captures/word-fiche-ouvert.png`, `excel-ouvert.png`,
  `conflit-fiche.png`, `reseau-fiche-versions.png`, journal de l'agent) restent celles du run du 06.12
  21:52–21:53, inchangées : aucun code de l'agent ni du serveur n'a bougé depuis.

Aucun test affaibli, aucun `data-testid` renommé, aucune route supprimée, aucun `git push`. Le binaire et
le paquet restent hors dépôt (`dist/`, ignoré).

ETAT: fini
