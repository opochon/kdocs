# Rapport de lot — v5-double-ui-1

**Secteur** : interface / double UI · **Branche** : `ged/v5-double-ui-1`
**Auteur** : DeepCode (correcteur), trigramme **OPO** · **Date** : 08.12.2026
**Base mesurée** : `v2` `79cacb4c` · **Porte** : juge désigné par le secteur (à rejouer)

## 1. Mission, décision et méthode

Le KPI « 24/24 » compte les **fournisseurs enregistrés** au `Registre`, pas les actions joignables
dans le rendu par défaut. Le comptage statique des gabarits (formulaires / `data-testid`) ne prouve
rien : le rendu par défaut délègue des gestes au JS après chargement. Ce lot **mesure le DOM rendu**
des 24 écrans du Registre, écrit l’inventaire des actions restées au classique et pose une garde.

**Résultat de la mesure (08.12.2026, `v2` `79cacb4c`)** :

| Indicateur | Valeur |
|---|---:|
| Écrans du Registre mesurés | **24** |
| Écrans avec un chemin classique joignable par URL | **14** |
| Écrans sans commutateur classique (une seule vue, ou ancien écran en repli seulement) | **10** |
| `data-testid` présents en classique et absents du défaut | **3 175** |
| Formulaires classiques absents du défaut | **53** |
| Actions candidates (formulaires, boutons, `[data-action]`, liens à testid) | **299** |
| Actions réellement seulement classiques (inventaire) | **235** |
| dont `porter` / `abandonner` / `portee` | **129 / 106 / 0** |
| Boutons « morts » au sens strict (ni form, ni `data-action`, ni `href`) | **151** |
| dont réellement sans handler après lecture du JS | **16** (14 lignes de types liées par libellé + 2 constats) |

Les 10 écrans sans commutateur : Accueil, BilanImport, Conflit, Corbeille, Journaux,
MatricePermissions, MonEspace, Pieces, SourcesDistantes, AppareilsRelies. Pour eux, l’ancien écran
n’est plus joignable par une URL de bureau : il ne reste que le repli (mobile, gabarit absent ou
erreur). Le lot ne les déclare pas « complets » : il constate qu’il n’y a **pas de seconde couche
mesurable par URL** ce jour.

### 1.1 Définitions (mesure, pas jugement)

- **Action** : formulaire, `button`, `[role=button]`, `[role=tab]`, `input[type=submit|button]`,
  lien porteur d’un `data-testid`, élément `[data-action]`. L’en-tête, le rail et le pied communs
  sont exclus ; le **volet de détails** (hors `<main>` sur plusieurs écrans) est inclus.
- **Action seulement classique** : clé présente dans le DOM classique, absente du défaut, et dont
  aucune trace n’est produite par un script **réellement chargé par le défaut** (testid, `data-action`,
  route de formulaire). Les clés sont normalisées (`{n}` pour les nombres, `{jeton}` pour les
  empreintes) pour être stables d’un fonds à l’autre.
- **Bouton mort** : bouton visible sans formulaire ancêtre, sans `data-action`, sans `href`. On
  cherche ensuite sa trace dans le JS du défaut (testid, attribut `data-*`, libellé, Bootstrap,
  onglets) ; s’il n’y en a aucune, il est **sans handler**.

### 1.2 Commandes rejouables (une seule commande de mesure)

```bash
node tools/ui/mesurer-double-ui.mjs --sortie var/double-ui.json
```

La commande est autonome : elle enchaîne les préparateurs E2E synthétiques
(`preparer-double-ui.php` : imports, workflows, écrans, conflit, circuits), démarre elle-même un
`php -S` de test sur `127.0.0.1:8871` si aucun serveur ne répond, lit le DOM des 24 écrans, puis
écrit **`var/double-ui.json`** (liste brute, écran par écran). Base `gedv2_test`, compte
`mesure-ecrans@gedv2.test` (administrateur, nécessaire pour Archives et Sources distantes),
`STORAGE_ROOT=tests/corpus/apercu/documents`. Aucune donnée réelle.

L’inventaire committé a été fabriqué **une fois** à partir de cette mesure :

```bash
node tools/ui/inventaire-double-ui.mjs --mesure var/double-ui.json --sortie docs/maquette/DOUBLE-UI.json
```

Il est ensuite **gelé** : la garde lit le fichier committé, jamais le générateur. Chaque écran porte
un `plafond` ; l’inventaire ne peut que décroître.

## 2. Ce que la lecture DOM change par rapport au comptage statique

Le comptage statique annonçait par exemple Fiche 0/28 contre 23/165, Metadonnees 0/12 contre 26/131,
Application 2/12 contre 19/147. La lecture DOM confirme le **sens** de l’écart (le défaut porte bien
des actions, le classique en porte davantage) mais elle change la liste :

- 299 actions candidates au total, dont **64 sont déjà produites par le JS du défaut** (mêmes gestes
  sous d’autres repères, ou testids posés à l’exécution) : elles ne sont pas des fonctions restées
  au classique et ne sont pas dans l’inventaire.
- **235 actions** sont réellement seulement classiques. Elles sont toutes inventoriées, avec un
  état et un motif, au § 4 et dans `docs/maquette/DOUBLE-UI.json`.
- Les écrans les plus « doubles » sont **Concepteur** (32), **Application** (32), **Instantanes**
  (31), **Main** (28), **Fiche** (24), **Recherche** (18), **Workflows** (15), **Metadonnees** (14),
  **ATraiter** (11), **Reglages** (9), **Archives** (8), **DepotSurveille** (7), **Personnes** (5),
  **Partages** (1).
- Les 11 écrans cités par la mission sont confirmés ; la mesure en ajoute **3** que le comptage
  statique n’avait pas listés : **Instantanes**, **Recherche** et **Partages** (tous trois acceptent
  un commutateur `?classique=1` / `?vue=classique` et gardent des actions propres).
- Les deux seuls boutons réellement sans handler sont **un geste de masse** (Instantanes :
  « Restaurer tout le dossier au … ») et **un indicateur de page** (Main : « Page 1 / 2 »). Les 14
  « types de document » de Metadonnees sont bien liés par `metadonnees-maquette.js` (liaison par
  libellé, données réelles) : le détecteur statique ne voit pas leurs noms, la lecture du JS si.

> Note de lecture : dans les listes T+ du § 4, `entete-commun` et `logo-accueil` sont des repères du
> **cadre commun**, pas des fonctions d’écran ; ils ne figurent pas dans l'inventaire des actions
> (qui ne retient que les gestes interactifs). De même, `entete-commun` est présent dans le DOM des
> deux versions mais avec un repère différent : il apparaît donc dans la différence brute.

## 3. Tableau mécanique par écran (DOM rendu, 24 écrans)

Légende : **T+** = data-testid présents en classique et absents du défaut ; **F+** = formulaires
(méthode + action) présents en classique et absents du défaut ; **AM** = actions candidates
(formulaires, boutons, `[data-action]`, liens à testid) ; **AR** = actions résiduelles après retrait
de celles qu’un script du défaut produit déjà ; **BM** = boutons « morts » au sens strict (ni form,
ni `data-action`, ni `href`) ; **BSH** = boutons réellement sans handler après lecture du JS.

| # | Écran | URL par défaut | URL classique | T+ | F+ | AM | AR | BM | BSH |
|---:|---|---|---|---:|---:|---:|---:|---:|---:|
| 1 | **Accueil** | `/tableau-de-bord` | — (aucun commutateur) | 0 | 0 | 0 | 0 | 8 | 0 |
| 2 | **ATraiter** | `/a-traiter` | `/a-traiter?doc=4&edition=1` | 23 | 5 | 15 | 11 | 2 | 0 |
| 3 | **Application** | `/application` | `/application?classique=1` | 93 | 10 | 32 | 32 | 3 | 0 |
| 4 | **Archives** | `/archives` | `/archives?classique=1` | 15 | 1 | 8 | 8 | 8 | 0 |
| 5 | **BilanImport** | `/imports?import=1` | — (aucun commutateur) | 0 | 0 | 0 | 0 | 2 | 0 |
| 6 | **Concepteur** | `/workflows/circuits/27/editeur` | `/workflows/circuits/27/editeur?classique=1` | 115 | 1 | 32 | 32 | 6 | 0 |
| 7 | **Conflit** | `/documents/9001/conflit/3844be2a6c46bdba` | — (aucun commutateur) | 0 | 0 | 0 | 0 | 2 | 0 |
| 8 | **Corbeille** | `/corbeille` | — (aucun commutateur) | 0 | 0 | 0 | 0 | 6 | 0 |
| 9 | **DepotSurveille** | `/depot-fileserver` | `/depot-fileserver?classique=1` | 70 | 6 | 14 | 7 | 10 | 0 |
| 10 | **Fiche** | `/documents/9010` | `/documents/9010?vue=classique` | 75 | 10 | 28 | 24 | 7 | 0 |
| 11 | **Instantanes** | `/instantanes` | `/instantanes?classique=1` | 2173 | 4 | 35 | 31 | 10 | 1 |
| 12 | **Journaux** | `/journaux` | — (aucun commutateur) | 0 | 0 | 0 | 0 | 2 | 0 |
| 13 | **Main** | `/documents?doc=9010` | `/explorateur?doc=9010` | 152 | 3 | 47 | 28 | 8 | 1 |
| 14 | **MatricePermissions** | `/administration/matrice` | — (aucun commutateur) | 0 | 0 | 0 | 0 | 6 | 0 |
| 15 | **Metadonnees** | `/metadonnees` | `/metadonnees?classique=1` | 118 | 5 | 26 | 14 | 26 | 14 |
| 16 | **MonEspace** | `/favoris` | — (aucun commutateur) | 0 | 0 | 0 | 0 | 4 | 0 |
| 17 | **Partages** | `/partages-avec-moi` | `/partages-avec-moi?vue=classique` | 3 | 1 | 1 | 1 | 2 | 0 |
| 18 | **Personnes** | `/administration/comptes` | `/administration/comptes?classique=1` | 194 | 1 | 7 | 5 | 13 | 0 |
| 19 | **Pieces** | `/documents?ecran=pieces` | — (aucun commutateur) | 0 | 0 | 0 | 0 | 0 | 0 |
| 20 | **Recherche** | `/recherche?q=contrat%20maintenance&type=Contrat` | `/recherche?q=contrat%20maintenance&type=Contrat&vue=classique` | 64 | 1 | 29 | 18 | 3 | 0 |
| 21 | **Reglages** | `/reglages` | `/reglages?classique=1` | 35 | 1 | 9 | 9 | 7 | 0 |
| 22 | **SourcesDistantes** | `/sources-distantes` | — (aucun commutateur) | 0 | 0 | 0 | 0 | 6 | 0 |
| 23 | **Workflows** | `/workflows` | `/workflows?classique=1` | 45 | 4 | 16 | 15 | 8 | 0 |
| 24 | **AppareilsRelies** | `/reglages/appareils` | — (aucun commutateur) | 0 | 0 | 0 | 0 | 2 | 0 |
| | **TOTAL** | | | **3175** | **53** | **299** | **235** | **151** | **16** |

Les deux écrans qui portent l’essentiel des T+ sont Instantanes (séries de lignes d’audit,
`instantanes-deplier-{n}`, `instantanes-detail-{n}`, etc.) et Concepteur (outils du graphe).
Ces séries sont regroupées par famille normalisée ci-dessous ; la liste brute, valeur par valeur,
est dans `var/double-ui.json` (sortie de la commande unique de mesure).

## 4. Détail par écran : ce qui manque, formulaire par formulaire, bouton par bouton

### Accueil

- Défaut : `/tableau-de-bord` — HTTP 200
- Classique : aucun commutateur (une seule vue)
- Gabarit transposé unique ; aucun chemin classique exposé par la route.
- Testids classiques absents du défaut (0) : aucun
- Formulaires classiques absents du défaut : aucun
- Boutons « morts » bruts : 8, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques : aucune.**

### ATraiter

- Défaut : `/a-traiter` — HTTP 200
- Classique : `/a-traiter?doc=4&edition=1` — HTTP 200
- La bascule est refusée dès que `?edition` est présent (visionneuse d’édition).
- Testids classiques absents du défaut (23) : `action-deposer`, `chemin-rangement`, `edition-annuler`, `edition-fusion-choix`, `edition-fusionner`, `edition-retirer`, `edition-scinder`, `edition-tourner-{n}` ×2, `entete-commun`, `etiquettes-choisies`, `etiquettes-connues`, `etiquettes-retirees`, `file-repli`, `logo-accueil`, `visionneuse-aide`, `visionneuse-aide-bouton`, `visionneuse-aide-panneau`, `visionneuse-menu-edition`, `visionneuse-menu-edition-bouton`, `visionneuse-zoom`, `visionneuse-zoom-arriere`, `visionneuse-zoom-avant`
- Formulaires classiques absents du défaut :
  - `POST /a-traiter/4/pages/tourner` — champs : `csrf`, `page`
  - `POST /a-traiter/4/pages/scinder` — champs : `csrf`, `page`
  - `POST /a-traiter/4/pages/fusionner` — champs : `csrf`, `avec`
  - `POST /a-traiter/4/pages/retirer` — champs : `csrf`, `page`
  - `POST /a-traiter/4/pages/annuler` — champs : `csrf`
- Boutons « morts » bruts : 2, tous portés par le JS ou Bootstrap (aucun sans handler).
- Déjà couverts par le JS du défaut (donc hors inventaire) : 2 action(s) par `atraiter-maquette.js` ; 2 action(s) par `visionneuse.js`.
- **Actions seulement classiques (11)** :

| Action (clé stable) | Libellé | État | Motif |
|---|---|---|---|
| `form:POST /a-traiter/{n}/pages/annuler [csrf]` | form:POST /a-traiter/{n}/pages/annuler [csrf] | **porter** | geste d’édition des pages (rotation, scission, fusion, retrait, annulation) absent du défaut. |
| `form:POST /a-traiter/{n}/pages/fusionner [csrf,avec]` | form:POST /a-traiter/{n}/pages/fusionner [csrf,avec] | **porter** | geste d’édition des pages (rotation, scission, fusion, retrait, annulation) absent du défaut. |
| `form:POST /a-traiter/{n}/pages/retirer [csrf,page]` | form:POST /a-traiter/{n}/pages/retirer [csrf,page] | **porter** | geste d’édition des pages (rotation, scission, fusion, retrait, annulation) absent du défaut. |
| `form:POST /a-traiter/{n}/pages/scinder [csrf,page]` | form:POST /a-traiter/{n}/pages/scinder [csrf,page] | **porter** | geste d’édition des pages (rotation, scission, fusion, retrait, annulation) absent du défaut. |
| `form:POST /a-traiter/{n}/pages/tourner [csrf,page]` | form:POST /a-traiter/{n}/pages/tourner [csrf,page] | **porter** | geste d’édition des pages (rotation, scission, fusion, retrait, annulation) absent du défaut. |
| `geste:testid:action-deposer` | Déposer des documents | **abandonner** | déposer des documents : route /deposer déjà offerte par l’en-tête et le rail. |
| `geste:testid:edition-annuler` | geste:testid:edition-annuler | **porter** | geste d’édition des pages (rotation, scission, fusion, retrait, annulation) absent du défaut. |
| `geste:testid:edition-fusionner` | geste:testid:edition-fusionner | **porter** | geste d’édition des pages (rotation, scission, fusion, retrait, annulation) absent du défaut. |
| `geste:testid:edition-retirer` | geste:testid:edition-retirer | **porter** | geste d’édition des pages (rotation, scission, fusion, retrait, annulation) absent du défaut. |
| `geste:testid:visionneuse-zoom-arriere` | − | **abandonner** | contrôle de la visionneuse du défaut : même fonction servie par `visionneuse.js` sous un autre repère. |
| `geste:testid:visionneuse-zoom-avant` | + | **abandonner** | contrôle de la visionneuse du défaut : même fonction servie par `visionneuse.js` sous un autre repère. |

### Application

- Défaut : `/application` — HTTP 200
- Classique : `/application?classique=1` — HTTP 200
- Sections de configuration, reconstruction et PDF/A gardées en classique.
- Testids classiques absents du défaut (93) : `apercus-file`, `apercus-outil`, `apercus-rattrapage`, `application-etat-{n}` ×6, `application-etat-version`, `application-notes-version`, `application-verifier`, `configuration-enregistrer`, `configuration-langue`, `configuration-source`, `configuration-titre`, `emetteur-ajouter`, `emetteur-motif`, `emetteur-nom`, `emetteurs`, `emetteurs-liste`, `emetteurs-vide`, `emplacement-ajouter`, `emplacement-chemin`, `emplacement-nom`, `emplacements`, `emplacements-liste`, `emplacements-vide`, `entete-commun`, `etat-cmm`, `etat-ktime`, `formulaire-configuration`, `formulaire-emetteur`, `formulaire-emplacement`, `formulaire-restauration-document`, `formulaire-sauvegarde`, `lien-appareils`, `lien-partages-externes`, `lien-section-comptes`, `lien-section-corbeille`, `lien-section-depot`, `lien-section-groupes`, `lien-section-journaux`, `lien-section-metadonnees`, `lien-section-permissions`, `lien-section-roles`, `lien-section-sources`, `lien-sources-distantes`, `logo-accueil`, `reconstruction-index`, `reconstruction-lancer`, `reglage-administration`, `reglage-adresse-ingestion`, `reglage-connecteurs`, `reglage-derniere-tache`, `reglage-dossier-ingestion`, `reglage-editeur-pdf`, `reglage-executant`, `reglage-executant-suivi`, `reglage-habitude`, `reglage-ia`, `reglage-ingestion`, `reglage-modele-ia`, `reglage-racine`, `reglage-rangement`, `reglage-referentiels`, `reglage-seuil`, `reglage-stockage`, `reglage-utilisateurs`, `sauvegarde-aucune`, `sauvegarde-destination`, `sauvegarde-destination-champ`, `sauvegarde-disque-inconnu`, `sauvegarde-document-archive`, `sauvegarde-document-chemin`, `sauvegarde-enregistrer`, `sauvegarde-etat`, `sauvegarde-hebdomadaires`, `sauvegarde-heure`, `sauvegarde-instance-occupee`, `sauvegarde-lancer`, `sauvegarde-mensuelles`, `sauvegarde-planifier`, `sauvegarde-prochaine`, `sauvegarde-quotidiennes`, `sauvegarde-restaurer-document`, `sauvegarde-secrets`, `sauvegarde-seuil`, `sauvegardes`, `sauvegardes-liste`, `tache-lancer-7`, `tache-planifiee-{n}` ×2
- Formulaires classiques absents du défaut :
  - `POST /depot-fileserver/scanner` — champs : `csrf`
  - `POST /instantanes/prendre` — champs : `csrf`
  - `POST /instantanes/relever` — champs : `csrf`
  - `POST /archives/verifier` — champs : `csrf`
  - `POST /application/configuration` — testid `formulaire-configuration` — champs : `csrf`, `titre`, `langue`
  - `POST /application/emetteur` — testid `formulaire-emetteur` — champs : `csrf`, `nom`, `motif`
  - `POST /application/emplacement` — testid `formulaire-emplacement` — champs : `csrf`, `nom`, `chemin`
  - `POST /application/reconstruction-index` — champs : `csrf`
  - `POST /application/sauvegarde/configurer` — testid `formulaire-sauvegarde` — champs : `csrf`, `destination`, `quotidiennes`, `hebdomadaires`, `mensuelles`, `heure`, `seuil_disque`
  - `POST /application/sauvegarde/restaurer-document` — testid `formulaire-restauration-document` — champs : `csrf`, `archive`, `chemin`
- Boutons « morts » bruts : 3, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques (32)** :

| Action (clé stable) | Libellé | État | Motif |
|---|---|---|---|
| `form:POST /application/configuration [formulaire-configuration]` | Titre Langue fr de it en Enregistrer | **porter** | configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut. |
| `form:POST /application/emetteur [formulaire-emetteur]` | Nom de l’émetteur Règle de reconnaissance (facultatif) Ajouter l’émetteur | **porter** | configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut. |
| `form:POST /application/emplacement [formulaire-emplacement]` | Nom de l’emplacement Chemin de classement Ajouter l’emplacement | **porter** | configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut. |
| `form:POST /application/reconstruction-index [csrf]` | Lancer la reconstruction | **porter** | configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut. |
| `form:POST /application/sauvegarde/configurer [formulaire-sauvegarde]` | Destination (dossier local ou partage UNC) Rétention · quotidiennes Hebdomadaires Mensuell | **porter** | configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut. |
| `form:POST /application/sauvegarde/restaurer-document [formulaire-restauration-document]` | Restaurer un seul document (chemin relatif dans le fonds) Restaurer le document Si le fich | **porter** | configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut. |
| `form:POST /archives/verifier [csrf]` | Lancer | **abandonner** | formulaire d’un widget d’un autre écran, présent dans la vue classique complète. |
| `form:POST /depot-fileserver/scanner [csrf]` | Lancer | **abandonner** | formulaire d’un widget d’un autre écran, présent dans la vue classique complète. |
| `form:POST /instantanes/prendre [csrf]` | Lancer | **abandonner** | formulaire d’un widget d’un autre écran, présent dans la vue classique complète. |
| `form:POST /instantanes/relever [csrf]` | Lancer | **abandonner** | formulaire d’un widget d’un autre écran, présent dans la vue classique complète. |
| `geste:testid:application-verifier` | Vérifier | **abandonner** | lien « Vérifier » vers /application : simple rechargement de l’écran. |
| `geste:testid:configuration-enregistrer` | Enregistrer | **porter** | configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut. |
| `geste:testid:emetteur-ajouter` | Ajouter l’émetteur | **porter** | configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut. |
| `geste:testid:emplacement-ajouter` | Ajouter l’emplacement | **porter** | configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut. |
| `geste:testid:lien-appareils` | Mon profil et appareils reliés | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:lien-partages-externes` | Voir les permissions effectives | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:lien-section-comptes` | Gérer les comptes | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:lien-section-corbeille` | Documents retirés | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:lien-section-depot` | Veille et export du fonds | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:lien-section-groupes` | Gérer les groupes | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:lien-section-journaux` | Journal d’audit | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:lien-section-metadonnees` | Types, champs et étiquettes | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:lien-section-permissions` | Voir les permissions | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:lien-section-roles` | Gérer les rôles | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:lien-section-sources` | Connexions et synchronisation | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:lien-sources-distantes` | Sources distantes | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:reconstruction-lancer` | Lancer la reconstruction | **porter** | configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut. |
| `geste:testid:reglage-executant-suivi` | Suivi des traitements | **abandonner** | lien de section : navigation déjà offerte par le rail. |
| `geste:testid:sauvegarde-enregistrer` | Enregistrer | **porter** | configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut. |
| `geste:testid:sauvegarde-lancer` | Lancer une sauvegarde maintenant | **porter** | configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut. |
| `geste:testid:sauvegarde-planifier` | Planifier chaque nuit | **porter** | configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut. |
| `geste:testid:sauvegarde-restaurer-document` | Restaurer le document | **porter** | configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut. |

### Archives

- Défaut : `/archives` — HTTP 200
- Classique : `/archives?classique=1` — HTTP 200
- Liste, volet et gestes avancés (vérification, durées, destruction) en classique.
- Testids classiques absents du défaut (15) : `archives-detail-certificat`, `archives-filtre-echeance`, `archives-filtre-type`, `archives-filtrer`, `archives-filtres`, `archives-gel-juridique`, `archives-onglet-documents`, `archives-onglet-echeances`, `archives-onglet-paquets`, `archives-paquet`, `archives-recherche`, `archives-regles`, `archives-retrouver`, `entete-commun`, `logo-accueil`
- Formulaires classiques absents du défaut :
  - `GET /archives` — testid `archives-filtres` — champs : `onglet`, `n`, `type`, `echeance`
- Boutons « morts » bruts : 8, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques (8)** :

| Action (clé stable) | Libellé | État | Motif |
|---|---|---|---|
| `form:GET /archives [archives-filtres]` | N° d’archive Retrouver ou cherchez par titre, émetteur, année… Tous les types Toutes Dans  | **abandonner** | onglet, filtre ou recherche déjà servis par le défaut (`archives-maquette.js`). |
| `geste:testid:archives-detail-certificat` | Certificat d’intégrité | **porter** | geste de la fiche d’archive (certificat, gel) absent du défaut. |
| `geste:testid:archives-filtrer` | Filtrer | **abandonner** | onglet, filtre ou recherche déjà servis par le défaut (`archives-maquette.js`). |
| `geste:testid:archives-gel-juridique` | Gel juridique | **porter** | geste de la fiche d’archive (certificat, gel) absent du défaut. |
| `geste:testid:archives-onglet-documents` | Documents archivés (0) | **abandonner** | onglet, filtre ou recherche déjà servis par le défaut (`archives-maquette.js`). |
| `geste:testid:archives-onglet-echeances` | Échéances de conservation (0) | **abandonner** | onglet, filtre ou recherche déjà servis par le défaut (`archives-maquette.js`). |
| `geste:testid:archives-onglet-paquets` | Paquets exportés (0) | **abandonner** | onglet, filtre ou recherche déjà servis par le défaut (`archives-maquette.js`). |
| `geste:testid:archives-retrouver` | Retrouver | **abandonner** | onglet, filtre ou recherche déjà servis par le défaut (`archives-maquette.js`). |

### BilanImport

- Défaut : `/imports?import=1` — HTTP 200
- Classique : aucun commutateur (une seule vue)
- Aucun commutateur classique : la route rend le gabarit transposé ou son repli.
- Testids classiques absents du défaut (0) : aucun
- Formulaires classiques absents du défaut : aucun
- Boutons « morts » bruts : 2, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques : aucune.**

### Concepteur

- Défaut : `/workflows/circuits/27/editeur` — HTTP 200
- Classique : `/workflows/circuits/27/editeur?classique=1` — HTTP 200
- Éditeur graphique complet (chemin calculé, essai à blanc) en classique.
- Testids classiques absents du défaut (115) : `action-ajouter-etat`, `action-enregistrer`, `action-essai-editeur`, `action-fermer-reglages`, `action-retour`, `depot-liste`, `depot-panneau-fermer`, `dialogue`, `dialogue-annuler`, `dialogue-champ`, `dialogue-champ-boite`, `dialogue-message`, `dialogue-titre`, `dialogue-valider`, `ecran-ordinateur`, `ecran-workflows-editeur`, `entete-commun`, `entree-e{n}-default` ×4, `entree-r{n}_a{n}-default` ×2, `entree-r{n}_c{n}-default` ×4, `essai`, `essai-declencheur`, `essai-document`, `formulaire-essai`, `graphe-texte`, `lien-l{n}_{n}` ×4, `lien-l{n}_a{n}` ×2, `lien-t{n}` ×3, `liste-liens`, `liste-noeuds`, `logo-accueil`, `noeud-e{n}` ×4, `noeud-r{n}_a{n}` ×2, `noeud-r{n}_c{n}` ×4, `noeud-r{n}_t` ×2, `outil-action_appeler_jonction`, `outil-action_assigner`, `outil-action_demander_validation`, `outil-action_etiqueter`, `outil-action_notifier`, `outil-action_poser`, `outil-condition_date`, `outil-condition_delai_echeance_jours`, `outil-condition_emetteur`, `outil-condition_etiquette`, `outil-condition_etiquettes`, `outil-condition_montant`, `outil-condition_texte`, `outil-condition_titre`, `outil-condition_type`, `outil-declencheur`, `outil-etat`, `panneau-reglages`, `selection-e{n}` ×4, `selection-r{n}_a{n}` ×2, `selection-r{n}_c{n}` ×4, `selection-r{n}_t` ×2, `sortie-e{n}-default` ×4, `sortie-r{n}_a{n}-default` ×2, `sortie-r{n}_c{n}-default` ×4, `sortie-r{n}_t-default` ×2, `statut-enregistrement`, `trait-l{n}_{n}` ×4, `trait-l{n}_a{n}` ×2, `trait-t{n}` ×3, `workflows-aide`, `workflows-ajuster`, `workflows-canevas`, `workflows-outils`, `workflows-zoom`, `workflows-zoom-arriere`, `workflows-zoom-avant`
- Formulaires classiques absents du défaut :
  - `POST /workflows/essai` — testid `formulaire-essai` — champs : `csrf`, `circuit`, `document_id`, `declencheur`
- Boutons « morts » bruts : 6, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques (32)** :

| Action (clé stable) | Libellé | État | Motif |
|---|---|---|---|
| `form:POST /workflows/essai [formulaire-essai]` | Document Facture F-ORACLE-1 — Facture E2E document à classer 4462da35 — Facture E2E docume | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:action-ajouter-etat` | Ajouter un état | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:action-enregistrer` | Enregistrer le circuit | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:action-essai-editeur` | Tester à blanc | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:action-fermer-reglages` | × | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:action-retour` | Retour à la liste | **abandonner** | retour à la liste : navigation déjà offerte par le rail. |
| `geste:testid:dialogue-annuler` | Annuler | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:dialogue-valider` | Confirmer | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-action_appeler_jonction` | Appeler une jonction | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-action_assigner` | Assigner | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-action_demander_validation` | Demander une validation | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-action_etiqueter` | Étiqueter | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-action_notifier` | Notifier | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-action_poser` | Poser un champ | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-condition_date` | Date | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-condition_delai_echeance_jours` | Délai d'échéance (jours) | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-condition_emetteur` | Émetteur | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-condition_etiquette` | Étiquette | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-condition_etiquettes` | Étiquettes (liste) | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-condition_montant` | Montant | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-condition_texte` | Texte | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-condition_titre` | Titre | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-condition_type` | Type de document | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-declencheur` | Déclencheur | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:outil-etat` | État | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:selection-e{n}` | geste:testid:selection-e{n} | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:selection-r{n}_a{n}` | geste:testid:selection-r{n}_a{n} | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:selection-r{n}_c{n}` | geste:testid:selection-r{n}_c{n} | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:selection-r{n}_t` | geste:testid:selection-r{n}_t | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:workflows-ajuster` | ⤢ | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:workflows-zoom-arriere` | − | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |
| `geste:testid:workflows-zoom-avant` | + | **porter** | éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut. |

### Conflit

- Défaut : `/documents/9001/conflit/3844be2a6c46bdba` — HTTP 200
- Classique : aucun commutateur (une seule vue)
- Aucun commutateur classique ; le gabarit transposé et son repli partagent la route.
- Testids classiques absents du défaut (0) : aucun
- Formulaires classiques absents du défaut : aucun
- Boutons « morts » bruts : 2, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques : aucune.**

### Corbeille

- Défaut : `/corbeille` — HTTP 200
- Classique : aucun commutateur (une seule vue)
- Aucun commutateur classique.
- Testids classiques absents du défaut (0) : aucun
- Formulaires classiques absents du défaut : aucun
- Boutons « morts » bruts : 6, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques : aucune.**

### DepotSurveille

- Défaut : `/depot-fileserver` — HTTP 200
- Classique : `/depot-fileserver?classique=1` — HTTP 200
- Relevé, garantie, export et journal de l’ancien écran en classique.
- Testids classiques absents du défaut (70) : `depot-adresse-depot`, `depot-courrier-oauth`, `depot-dernier-{n}` ×30, `depot-fileserver-aucun-releve`, `depot-fileserver-depot`, `depot-fileserver-dernier-releve`, `depot-fileserver-envoyer`, `depot-fileserver-fichiers`, `depot-fileserver-file`, `depot-fileserver-garantie`, `depot-fileserver-garantis`, `depot-fileserver-journal`, `depot-fileserver-journal-vide`, `depot-fileserver-parcourir`, `depot-fileserver-planification`, `depot-fileserver-presents`, `depot-fileserver-prochaine`, `depot-fileserver-progression`, `depot-fileserver-racine`, `depot-fileserver-resume`, `depot-fileserver-veille`, `depot-fileserver-zone`, `depot-indicateur-attente`, `depot-indicateur-erreurs`, `depot-indicateur-garantis`, `depot-indicateur-recus`, `depot-source-chemin`, `depot-source-destination`, `depot-source-doublons`, `depot-source-enregistrer`, `depot-source-fichiers`, `depot-source-nom`, `depot-source-nouvelle`, `depot-source-reglage`, `depot-source-regle`, `depot-source-regler-depot-du-fonds`, `depot-source-tester`, `depot-sources`, `depot-veille-basculer`, `entete-commun`, `logo-accueil`
- Formulaires classiques absents du défaut :
  - `POST /depot-fileserver/scanner` — champs : `csrf`, `classique`, `confirmation`
  - `POST /depot-fileserver/veille` — champs : `csrf`, `classique`
  - `POST /depot-fileserver/verifier` — champs : `csrf`, `classique`, `confirmation`
  - `POST /depot-fileserver/exporter` — champs : `csrf`, `classique`, `confirmation`
  - `POST /depot-fileserver/source` — champs : `csrf`, `classique`, `id`, `nom`, `chemin`, `regle`, `destination`, `fichiers`, `doublons`, `ocr`, `separer`
  - `POST /depot-fileserver/deposer?classique=1` — testid `depot-fileserver-depot` — champs : `csrf`, `classique`, `fichiers[]`
- Boutons « morts » bruts : 10, tous portés par le JS ou Bootstrap (aucun sans handler).
- Déjà couverts par le JS du défaut (donc hors inventaire) : 7 action(s) par `depot-maquette.js`.
- **Actions seulement classiques (7)** :

| Action (clé stable) | Libellé | État | Motif |
|---|---|---|---|
| `form:POST /depot-fileserver/deposer?classique={n} [depot-fileserver-depot]` | Glissez vos fichiers ici Parcourir Déposer Aucun fichier choisi | **porter** | dépôt de fichiers ou test de source absent du défaut. |
| `form:POST /depot-fileserver/source [csrf,classique,id,nom]` | Nom de la source Dossier surveillé Après import Destination À traiter (classement proposé) | **porter** | dépôt de fichiers ou test de source absent du défaut. |
| `geste:testid:depot-courrier-oauth` | Microsoft 365 / Gmail | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:depot-fileserver-envoyer` | Déposer | **porter** | dépôt de fichiers ou test de source absent du défaut. |
| `geste:testid:depot-fileserver-parcourir` | Parcourir | **porter** | dépôt de fichiers ou test de source absent du défaut. |
| `geste:testid:depot-source-regler-depot-du-fonds` | … | **abandonner** | lien de réglage de source : navigation dans la même page. |
| `geste:testid:depot-source-tester` | Tester maintenant | **porter** | dépôt de fichiers ou test de source absent du défaut. |

### Fiche

- Défaut : `/documents/9010` — HTTP 200
- Classique : `/documents/9010?vue=classique` — HTTP 200
- `?vue=classique` rend l’ancienne fiche complète (actions avancées).
- Testids classiques absents du défaut (75) : `action-deplacer`, `action-extraire`, `action-historique-versions`, `action-ouvrir`, `action-partager`, `action-retour`, `apercu-pied`, `archivage-etat`, `dialogue-nouvelle-version`, `document-asn`, `document-confirmation-scellement`, `document-confirmer-scellement`, `document-envoyer-version`, `document-extraire`, `document-fichier-source`, `document-fichier-version`, `document-fil`, `document-nom-origine`, `document-nouvelle-version`, `document-pages`, `document-proprietaire`, `document-sceller`, `document-storage-type`, `entete-commun`, `favori-ajouter`, `favori-formulaire`, `fil-ariane-{n}` ×2, `fil-ariane-racine`, `lien-ajouter`, `lien-cible`, `lien-enregistrer`, `lien-libelle`, `logo-accueil`, `nom-fichier-enregistrer`, `note-ajouter`, `note-enregistrer`, `note-texte`, `onglet-métadonnées`, `onglet-partager`, `onglet-relations`, `panneau-historique`, `panneau-liens`, `panneau-notes`, `panneau-partager`, `panneau-relations`, `panneau-relations-liste`, `panneau-secours`, `panneau-versions`, `partage-cible`, `partage-expiration`, `partage-externe-creer`, `partage-externe-envoyer`, `partage-interne`, `partage-interne-envoyer`, `partage-voir-liens`, `relation-ajouter`, `relation-cible`, `relation-enregistrer`, `relation-type`, `relations-vides`, `restaurer-version-1`, `secours-titre`, `telecharger-version-1`, `titre-objet-enregistrer`, `verrou-libre`, `version-ligne-1`, `version-menu-1`, `visionneuse-aide`, `visionneuse-aide-bouton`, `visionneuse-aide-panneau`, `visionneuse-rotation`, `visionneuse-zoom`, `visionneuse-zoom-arriere`, `visionneuse-zoom-avant`
- Formulaires classiques absents du défaut :
  - `POST /documents/9010/favori` — testid `favori-formulaire` — champs : `csrf`
  - `POST /documents/9010/extraire` — testid `document-extraire` — champs : `csrf`, `minutes`
  - `POST /documents/9010/sceller` — testid `document-confirmation-scellement` — champs : `csrf`
  - `POST /documents/9010/versions` — testid `document-nouvelle-version` — champs : `csrf`, `fichier`
  - `POST /documents/9010/versions/1/restaurer` — champs : `csrf`
  - `POST /documents/9010/notes` — testid `note-ajouter` — champs : `csrf`, `action`, `texte`
  - `POST /documents/9010/liens` — testid `lien-ajouter` — champs : `csrf`, `action`, `cible`, `libelle`
  - `POST /documents/9010/partages` — testid `partage-interne` — champs : `csrf`, `action`, `cible_type`, `cible`
  - `POST /documents/9010/partages/externe` — testid `partage-externe-creer` — champs : `csrf`, `expiration`
  - `POST /documents/9010/relations` — testid `relation-ajouter` — champs : `csrf`, `action`, `type`, `cible`
- Boutons « morts » bruts : 7, tous portés par le JS ou Bootstrap (aucun sans handler).
- Déjà couverts par le JS du défaut (donc hors inventaire) : 4 action(s) par `fiche-maquette.js`.
- **Actions seulement classiques (24)** :

| Action (clé stable) | Libellé | État | Motif |
|---|---|---|---|
| `form:POST /documents/{n}/liens [lien-ajouter]` | Document cible Libellé Lier | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `form:POST /documents/{n}/notes [note-ajouter]` | Nouvelle note Ajouter la note | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `form:POST /documents/{n}/partages [partage-interne]` | Destinataire CompteGroupe Numéro Partager en interne | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `form:POST /documents/{n}/partages/externe [partage-externe-creer]` | Expiration obligatoire Créer le lien externe | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `form:POST /documents/{n}/relations [relation-ajouter]` | Type de relation RéférenceDépendanceAffectationSous-objet Document cible Lier | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `form:POST /documents/{n}/versions [document-nouvelle-version]` | Nouvelle version Fichier de la nouvelle version Annuler Envoyer la version | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `form:POST /documents/{n}/versions/{n}/restaurer [csrf]` | Restaurer v1 | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `geste:testid:document-envoyer-version` | Envoyer la version | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `geste:testid:lien-enregistrer` | Lier | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `geste:testid:nom-fichier-enregistrer` | Enregistrer | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `geste:testid:note-enregistrer` | Ajouter la note | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `geste:testid:onglet-métadonnées` | Propriétés | **abandonner** | onglet déjà présent dans le défaut sous `onglet-metadonnees` / bouton Partager. |
| `geste:testid:onglet-partager` | Partager | **abandonner** | onglet déjà présent dans le défaut sous `onglet-metadonnees` / bouton Partager. |
| `geste:testid:onglet-relations` | Relations | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `geste:testid:partage-externe-envoyer` | Créer le lien externe | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `geste:testid:partage-interne-envoyer` | Partager en interne | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `geste:testid:partage-voir-liens` | Voir tous mes liens de partage | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:relation-enregistrer` | Lier | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `geste:testid:restaurer-version-{n}` | Restaurer v1 | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `geste:testid:titre-objet-enregistrer` | Enregistrer | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `geste:testid:version-menu-{n}` | … | **porter** | formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut. |
| `geste:testid:visionneuse-rotation` | Rotation | **abandonner** | contrôle de la visionneuse du défaut : même fonction servie par `visionneuse.js` sous un autre repère. |
| `geste:testid:visionneuse-zoom-arriere` | − | **abandonner** | contrôle de la visionneuse du défaut : même fonction servie par `visionneuse.js` sous un autre repère. |
| `geste:testid:visionneuse-zoom-avant` | + | **abandonner** | contrôle de la visionneuse du défaut : même fonction servie par `visionneuse.js` sous un autre repère. |

### Instantanes

- Défaut : `/instantanes` — HTTP 200
- Classique : `/instantanes?classique=1` — HTTP 200
- Rétention, planification, audit et restauration en classique.
- Testids classiques absents du défaut (2173) : `entete-commun`, `instantanes-aller-restaurer`, `instantanes-appliquer-periode`, `instantanes-audit`, `instantanes-audit-configurer`, `instantanes-copie-1`, `instantanes-debut`, `instantanes-deplier-{n}` ×102, `instantanes-detail-{n}` ×300, `instantanes-detail-brut-{n}-{n}` ×402, `instantanes-detail-chemin`, `instantanes-detail-groupe-{n}` ×102, `instantanes-detail-titre`, `instantanes-details`, `instantanes-exporter`, `instantanes-exporter-{n}` ×300, `instantanes-filtre-ajoute`, `instantanes-filtre-modifie`, `instantanes-filtre-par`, `instantanes-filtre-personne`, `instantanes-filtre-renomme`, `instantanes-filtre-supprime`, `instantanes-filtrer`, `instantanes-filtres`, `instantanes-fin`, `instantanes-historique`, `instantanes-liste`, `instantanes-menu-{n}` ×300, `instantanes-onglet-activite`, `instantanes-onglet-instantanes`, `instantanes-onglet-restaurer`, `instantanes-onglets`, `instantanes-pastilles`, `instantanes-personne-{n}` ×28, `instantanes-prendre`, `instantanes-quoi-{n}` ×300, `instantanes-recherche`, `instantanes-reglages`, `instantanes-restaurer`, `instantanes-restaurer-selection`, `instantanes-restaurer-selection-bouton`, `instantanes-resume`, `instantanes-selection-{n}` ×300, `instantanes-source-application`, `instantanes-source-corbeille`, `instantanes-source-disque`, `instantanes-source-scanner`, `logo-accueil`
- Formulaires classiques absents du défaut :
  - `POST /instantanes/prendre` — champs : `csrf`
  - `POST /instantanes/audit/configurer` — champs : `csrf`
  - `GET /instantanes` — champs : `onglet`, `debut`, `fin`
  - `POST /instantanes/restaurer` — testid `instantanes-restaurer-selection` — champs : `csrf`, `origine`
- Boutons « morts » bruts : 10 ; sans handler après lecture du JS :
  - `restaurer-tout-le-dossier-au-03-12-18-00` « Restaurer tout le dossier au 08.12.2026 09:48 »
- Déjà couverts par le JS du défaut (donc hors inventaire) : 4 action(s) par `instantanes-maquette.js`.
- **Actions seulement classiques (31)** :

| Action (clé stable) | Libellé | État | Motif |
|---|---|---|---|
| `form:POST /instantanes/audit/configurer [csrf]` | Configurer automatiquement | **porter** | période, filtre ou configuration d’audit absents du défaut. |
| `form:POST /instantanes/restaurer [instantanes-restaurer-selection]` | ↺ Restaurer la sélection ( 0 ) Exporter le rapport Revenir à un instant | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-aller-restaurer` | Revenir à un instant | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-appliquer-periode` | Appliquer | **porter** | période, filtre ou configuration d’audit absents du défaut. |
| `geste:testid:instantanes-audit-configurer` | Configurer automatiquement | **porter** | période, filtre ou configuration d’audit absents du défaut. |
| `geste:testid:instantanes-deplier-{n}` | ▸ | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-detail-{n}` | Voir le détail | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-exporter` | Exporter le rapport | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-exporter-{n}` | Exporter le rapport | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-filtre-ajoute` | Ajouté | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-filtre-modifie` | Modifié | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-filtre-par` | Par l’application / par le disque | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-filtre-personne` | Personne | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-filtre-renomme` | Renommé / déplacé | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-filtre-supprime` | Supprimé | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-filtrer` | Filtrer | **porter** | période, filtre ou configuration d’audit absents du défaut. |
| `geste:testid:instantanes-historique` | Historique du fichier | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-menu-{n}` | … | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-onglet-activite` | Qui a fait quoi | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-onglet-instantanes` | Instantanés | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-onglet-restaurer` | Revenir à un instant | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-personne-{n}` | ingestion | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-prendre` | Prendre un instantané | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-quoi-{n}` | Contrat_de_maintenance_informatique_2027.docx .e2e-conflit | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-reglages` | Réglages | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-restaurer` | ↺ Restaurer à son emplacement | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-restaurer-selection-bouton` | ↺ Restaurer la sélection ( 0 ) | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-source-application` | Application | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-source-corbeille` | Corbeille | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-source-disque` | Disque | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |
| `geste:testid:instantanes-source-scanner` | Scanner | **abandonner** | onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap. |

### Journaux

- Défaut : `/journaux` — HTTP 200
- Classique : aucun commutateur (une seule vue)
- Aucun commutateur classique.
- Testids classiques absents du défaut (0) : aucun
- Formulaires classiques absents du défaut : aucun
- Boutons « morts » bruts : 2, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques : aucune.**

### Main

- Défaut : `/documents?doc=9010` — HTTP 200
- Classique : `/explorateur?doc=9010` — HTTP 200
- `/explorateur` garde l’ancien écran ; `/documents` rend le gabarit transposé.
- Testids classiques absents du défaut (152) : `acces-accorder`, `acces-accorder-bouton`, `acces-arreter-heritage`, `acces-groupe-{n}` ×24, `acces-heritage`, `acces-liste`, `acces-niveau-{n}` ×24, `acces-resultat`, `acces-verifier-bouton`, `acces-verifier-champ`, `action-appliquer-masse`, `action-colonnes`, `action-creer-vue`, `action-enregistrer-vue`, `apercu-chemin`, `apercu-pdf`, `apercu-pdf-barre`, `apercu-pdf-page`, `apercu-pdf-precedent`, `apercu-pdf-recherche`, `apercu-pdf-suivant`, `apercu-pdf-texte`, `apercu-plein-ecran`, `arbre-dossier`, `arbre-vide`, `barre-masse`, `barre-selection`, `coche-tout-resultat`, `colonne-date`, `colonne-dossier`, `colonne-emetteur`, `colonne-montant`, `colonne-statut`, `colonne-taille`, `colonne-type`, `colonnes-tout-afficher`, `compte-documents`, `deplacer-cible`, `deplacer-valider`, `details-acces`, `details-onglets`, `details-versions`, `documents-classer`, `documents-deplacer`, `documents-filtres`, `documents-filtres-effacer`, `documents-fin-liste`, `documents-nouveau-dossier`, `documents-nouveau-fichiers`, `documents-ouvrir`, `documents-partager`, `documents-progression`, `documents-renommer`, `documents-selection`, `documents-supprimer`, `documents-taille-l`, `documents-taille-m`, `documents-taille-s`, `documents-telecharger`, `documents-versions`, `documents-vue-e{n}e-vue-epinglee-{jeton}` ×3, `documents-vue-tous`, `dossier-2026`, `dossier-2026-Contrat`, `dossier-2026-Contrat-Partenaire_Fictif_SA`, `dossier-2026-Courrier`, `dossier-2026-Courrier-Émetteur_Fictif`, `dossier-2026-Décompte`, `dossier-2026-Facture`, `dossier-2026-Facture-Fournisseur_Fictif_SA`, `dossier-2026-Police d'assurance`, `dossier-2026-Relevé`, `dossier-creer`, `dossier-nom`, `dossier-Partages`, `dossier-Partages-Demo`, `entete-commun`, `explorateur-apercu-contenu`, `explorateur-recherche`, `explorateur-vide`, `formulaire-masse`, `lien-droits-dossier`, `logo-accueil`, `masse-action`, `masse-confirmation`, `masse-dossier`, `masse-emetteur`, `masse-etiquettes`, `masse-type`, `nom-nouvelle-vue`, `panneau-acces`, `panneau-champs`, `panneau-versions`, `partager-copier`, `partager-lien`, `renommer-nom`, `renommer-valider`, `selection-annuler`, `supprimer-confirmer`, `version-1`, `version-comparer-1`, `version-ouvrir-1`, `version-restaurer-1`, `vues`
- Formulaires classiques absents du défaut :
  - `POST /bibliotheque/masse` — testid `formulaire-masse` — champs : `csrf`, `vue`, `dossier`, `type`, `emetteur`, `de`, `a`, `etiquette`, `champ_cle`, `champ_op`, `champ_valeur`, `tout_resultat`, `action`, `masse_type`, `masse_etiquettes`, `masse_emetteur`, `masse_dossier`
  - `POST (action absente)` — champs : `nom`
  - `POST /bibliotheque/vue` — champs : `csrf`, `type`, `emetteur`, `de`, `a`, `etiquette`, `champ_cle`, `champ_op`, `champ_valeur`, `nom`
- Boutons « morts » bruts : 8 ; sans handler après lecture du JS :
  - `page-1-2` « — »
- Déjà couverts par le JS du défaut (donc hors inventaire) : 1 action(s) par `ged.js` ; 18 action(s) par `main-maquette.js`.
- **Actions seulement classiques (28)** :

| Action (clé stable) | Libellé | État | Motif |
|---|---|---|---|
| `form:POST (action absente)` | Mettre à la corbeille Rien n’est effacé : les pièces vont dans la corbeille et peuvent êtr | **abandonner** | formulaire dynamique ou contrôle PDF déjà produit par `main-maquette.js` / `visionneuse.js`. |
| `form:POST (action absente) [cible]` | Déplacer Dossier de destination Déplacer Annuler | **abandonner** | formulaire dynamique ou contrôle PDF déjà produit par `main-maquette.js` / `visionneuse.js`. |
| `form:POST (action absente) [nom]` | Nouveau dossier Il sera créé dans Documents. Nom du dossier Créer Annuler | **abandonner** | formulaire dynamique ou contrôle PDF déjà produit par `main-maquette.js` / `visionneuse.js`. |
| `form:POST /bibliotheque/vue [csrf,type,emetteur,de]` | Enregistrer cette vue La vue retient les filtres et le tri affichés. Elle ne déplace aucun | **abandonner** | formulaire dynamique ou contrôle PDF déjà produit par `main-maquette.js` / `visionneuse.js`. |
| `geste:testid:acces-accorder-bouton` | + Accorder l’accès | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:acces-verifier-bouton` | Vérifier | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:action-appliquer-masse` | Appliquer | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:action-creer-vue` | Créer la vue | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:action-enregistrer-vue` | Enregistrer cette vue… | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:apercu-pdf-precedent` | ‹ | **abandonner** | contrôle de la visionneuse du défaut : même fonction servie par `visionneuse.js` sous un autre repère. |
| `geste:testid:apercu-pdf-suivant` | › | **abandonner** | contrôle de la visionneuse du défaut : même fonction servie par `visionneuse.js` sous un autre repère. |
| `geste:testid:colonnes-tout-afficher` | Tout afficher | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:deplacer-valider` | Déplacer | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:documents-filtres-effacer` | Tout effacer | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:documents-renommer` | Renommer | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:documents-vue-e{n}e-vue-epinglee-{jeton}` | E2E vue épinglée 4462da35 | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:documents-vue-tous` | Tous les documents | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:dossier-creer` | Créer | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:lien-droits-dossier` | Droits du dossier | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:partager-copier` | Copier | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:renommer-valider` | Renommer | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:supprimer-confirmer` | Mettre à la corbeille | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:version-comparer-{n}` | Comparer | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:version-ouvrir-{n}` | Ouvrir | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:testid:version-restaurer-{n}` | Restaurer | **porter** | commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut. |
| `geste:texte:+` | + | **abandonner** | contrôle de la visionneuse du défaut : même fonction servie par `visionneuse.js` sous un autre repère. |
| `geste:texte:×` | × | **abandonner** | contrôle de la visionneuse du défaut : même fonction servie par `visionneuse.js` sous un autre repère. |
| `geste:texte:−` | − | **abandonner** | contrôle de la visionneuse du défaut : même fonction servie par `visionneuse.js` sous un autre repère. |

### MatricePermissions

- Défaut : `/administration/matrice` — HTTP 200
- Classique : aucun commutateur (une seule vue)
- Ancienne matrice seulement en repli (bascule inactive) ; aucun commutateur par URL.
- Testids classiques absents du défaut (0) : aucun
- Formulaires classiques absents du défaut : aucun
- Boutons « morts » bruts : 6, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques : aucune.**

### Metadonnees

- Défaut : `/metadonnees` — HTTP 200
- Classique : `/metadonnees?classique=1` — HTTP 200
- Listes, étiquettes et règles de l’ancien écran en classique.
- Testids classiques absents du défaut (118) : `action-ajouter-champ`, `action-ajouter-correspondance`, `action-ajouter-etiquette`, `action-ajouter-type`, `action-basculer-{n}` ×14, `action-basculer-type`, `action-exporter-definition`, `action-importer-definition`, `action-ouvrir-champ`, `action-ouvrir-nouveau-type`, `action-poser-graine`, `action-renommer-{n}` ×14, `action-renommer-type`, `aucun-champ`, `champ-liste`, `champ-nature`, `champ-nom-champ`, `champ-obligatoire`, `champ-options`, `champ-type-doc`, `champs-facture`, `correspondance-algorithme`, `correspondance-champ`, `correspondance-motif`, `correspondance-valeur`, `correspondances-admin`, `correspondances-vide`, `entete-commun`, `etiquette-boite`, `etiquette-couleur`, `etiquette-nom`, `etiquette-parent`, `etiquettes-admin`, `etiquettes-liste`, `etiquettes-vide`, `formulaire-correspondance`, `formulaire-nouveau-champ`, `formulaire-nouveau-type`, `formule-graine`, `logo-accueil`, `menu-renommer-{n}` ×14, `menu-type-{n}` ×14, `nom-nouveau-type`, `onglet-correspondances`, `onglet-etiquettes`, `onglet-listes`, `onglet-regles`, `onglet-regles-classement`, `onglet-types`, `renommer-nom-{n}` ×14, `retour-application`, `table-correspondances`, `table-types`
- Formulaires classiques absents du défaut :
  - `POST /metadonnees/definition` — champs : `csrf`
  - `POST /metadonnees/type` — champs : `csrf`, `id`, `action`
  - `POST /metadonnees/etiquette` — champs : `csrf`, `action`, `nom`, `couleur`, `parent`, `boite_reception`
  - `POST /metadonnees/champ` — testid `formulaire-nouveau-champ` — champs : `csrf`, `type`, `nom`, `nature`, `liste`, `obligatoire`, `options`
  - `POST /metadonnees/correspondance` — testid `formulaire-correspondance` — champs : `csrf`, `action`, `champ`, `algorithme`, `motif`, `valeur`
- Boutons « morts » bruts : 26 ; sans handler après lecture du JS :
  - `type-1` « Facture 8 »
  - `type-2` « Note de crédit 0 »
  - `type-3` « Contrat 4 »
  - `type-4` « Correspondance 0 »
  - `type-5` « Reçu 0 »
  - `type-6` « Document RH 0 »
  - `type-7` « Autre 0 »
  - `type-8` « Relevé 1 »
  - `type-9` « Décompte 1 »
  - `type-10` « Courrier 2 »
  - `type-11` « Confirmation de commande 0 »
  - `type-12` « Police d’assurance 0 »
  - `type-13` « Décision 0 »
  - `type-14` « Attestation 1 »
- Déjà couverts par le JS du défaut (donc hors inventaire) : 12 action(s) par `metadonnees-maquette.js`.
- **Actions seulement classiques (14)** :

| Action (clé stable) | Libellé | État | Motif |
|---|---|---|---|
| `form:POST /metadonnees/champ [formulaire-nouveau-champ]` | Ajouter un champ Type de document FactureNote de créditContratCorrespondanceReçuDocument R | **porter** | formulaire ou action d’administration des métadonnées absent du défaut. |
| `form:POST /metadonnees/correspondance [formulaire-correspondance]` | Ajouter une règle Champtypeemetteurdossieretiquettes AlgorithmeMATCH_ALLMATCH_ANYMATCH_LIT | **porter** | formulaire ou action d’administration des métadonnées absent du défaut. |
| `form:POST /metadonnees/etiquette [csrf,action,nom,couleur]` | Nom de l’étiquette Couleur (#RRGGBB) Parente (facultatif)— racine — Ajouter l’étiquette Bo | **porter** | formulaire ou action d’administration des métadonnées absent du défaut. |
| `form:POST /metadonnees/type [formulaire-nouveau-type]` | Nouveau type de document Nom du type Annuler Ajouter le type | **porter** | formulaire ou action d’administration des métadonnées absent du défaut. |
| `form:POST /metadonnees/type [formule-graine]` | form:POST /metadonnees/type [formule-graine] | **porter** | formulaire ou action d’administration des métadonnées absent du défaut. |
| `geste:testid:action-ajouter-champ` | Ajouter le champ | **porter** | formulaire ou action d’administration des métadonnées absent du défaut. |
| `geste:testid:action-ajouter-correspondance` | Ajouter la règle | **porter** | formulaire ou action d’administration des métadonnées absent du défaut. |
| `geste:testid:action-ajouter-etiquette` | Ajouter l’étiquette | **porter** | formulaire ou action d’administration des métadonnées absent du défaut. |
| `geste:testid:action-ajouter-type` | Ajouter le type | **porter** | formulaire ou action d’administration des métadonnées absent du défaut. |
| `geste:testid:action-poser-graine` | geste:testid:action-poser-graine | **porter** | formulaire ou action d’administration des métadonnées absent du défaut. |
| `geste:testid:menu-renommer-{n}` | Renommer | **porter** | formulaire ou action d’administration des métadonnées absent du défaut. |
| `geste:testid:menu-type-{n}` | … | **abandonner** | menu « … » d’une ligne de type ; la ligne elle-même porte déjà l’action. |
| `geste:testid:onglet-correspondances` | Règles de classement | **porter** | formulaire ou action d’administration des métadonnées absent du défaut. |
| `geste:testid:onglet-regles-classement` | Règles explicites | **porter** | formulaire ou action d’administration des métadonnées absent du défaut. |

### MonEspace

- Défaut : `/favoris` — HTTP 200
- Classique : aucun commutateur (une seule vue)
- Aucun commutateur classique.
- Testids classiques absents du défaut (0) : aucun
- Formulaires classiques absents du défaut : aucun
- Boutons « morts » bruts : 4, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques : aucune.**

### Partages

- Défaut : `/partages-avec-moi` — HTTP 200
- Classique : `/partages-avec-moi?vue=classique` — HTTP 200
- `?vue=classique` garde l’ancien écran complet.
- Testids classiques absents du défaut (3) : `barre-commandes`, `entete-commun`, `logo-accueil`
- Formulaires classiques absents du défaut :
  - `POST #` — champs : `csrf`
- Boutons « morts » bruts : 2, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques (1)** :

| Action (clé stable) | Libellé | État | Motif |
|---|---|---|---|
| `form:POST # [csrf]` | Ajouter à Mon espace | **abandonner** | formulaire placeholder `action="#"` de l’ancien écran ; les gestes réels sont dans `partages-maquette.js`. |

### Personnes

- Défaut : `/administration/comptes` — HTTP 200
- Classique : `/administration/comptes?classique=1` — HTTP 200
- Volets et formulaires de l’ancien écran en classique.
- Testids classiques absents du défaut (194) : `action-comptes`, `action-groupes`, `action-permissions`, `action-roles`, `compte-basculer-{n}` ×46, `entete-commun`, `logo-accueil`, `menu-compte-{n}` ×46, `menu-details-compte-{n}` ×46, `menu-modifier-compte-{n}` ×46, `navigation-personnes`, `onglets-administration`, `table-comptes`, `volet-compte-fermer`
- Formulaires classiques absents du défaut :
  - `POST /administration/comptes` — champs : `csrf`, `action`, `id`, `actif`
- Boutons « morts » bruts : 13, tous portés par le JS ou Bootstrap (aucun sans handler).
- Déjà couverts par le JS du défaut (donc hors inventaire) : 2 action(s) par `personnes-maquette.js`.
- **Actions seulement classiques (5)** :

| Action (clé stable) | Libellé | État | Motif |
|---|---|---|---|
| `geste:testid:compte-basculer-{n}` | Désactiver | **abandonner** | doublon du défaut : `personnes-maquette.js` porte Inviter/Modifier/Réinitialiser/Désactiver sous d’autres repères. |
| `geste:testid:menu-compte-{n}` | … | **abandonner** | doublon du défaut : `personnes-maquette.js` porte Inviter/Modifier/Réinitialiser/Désactiver sous d’autres repères. |
| `geste:testid:menu-details-compte-{n}` | Ouvrir les détails | **abandonner** | doublon du défaut : `personnes-maquette.js` porte Inviter/Modifier/Réinitialiser/Désactiver sous d’autres repères. |
| `geste:testid:menu-modifier-compte-{n}` | Modifier le rôle | **abandonner** | doublon du défaut : `personnes-maquette.js` porte Inviter/Modifier/Réinitialiser/Désactiver sous d’autres repères. |
| `geste:testid:volet-compte-fermer` | × | **abandonner** | doublon du défaut : `personnes-maquette.js` porte Inviter/Modifier/Réinitialiser/Désactiver sous d’autres repères. |

### Pieces

- Défaut : `/documents?ecran=pieces` — HTTP 200
- Classique : aucun commutateur (une seule vue)
- Aucun commutateur classique.
- Testids classiques absents du défaut (0) : aucun
- Formulaires classiques absents du défaut : aucun
- Boutons « morts » bruts : 0, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques : aucune.**

### Recherche

- Défaut : `/recherche?q=contrat%20maintenance&type=Contrat` — HTTP 200
- Classique : `/recherche?q=contrat%20maintenance&type=Contrat&vue=classique` — HTTP 200
- `?vue=classique` garde les filtres à formulaire et l’enregistrement de vue.
- Testids classiques absents du défaut (64) : `action-colonnes`, `action-creer-vue-recherche`, `barre-commandes`, `bloc-vue-recherche`, `champ-filtre-dossier`, `champ-filtre-emetteur`, `champ-filtre-etiquette`, `champ-filtre-statut`, `colonne-date`, `colonne-dossier`, `colonne-emetteur`, `colonne-type`, `details-recherche-miniature`, `details-recherche-occurrences`, `details-recherche-ouvrir`, `details-recherche-telecharger`, `entete-commun`, `filtre-date`, `filtre-date-debut`, `filtre-date-fin`, `formulaire-recherche`, `formulaire-vue-recherche`, `logo-accueil`, `nom-vue-recherche`, `recherche-date-{n}` ×3, `recherche-emetteur-{n}` ×3, `resultat-{n}-deplacer` ×4, `resultat-{n}-historique` ×4, `resultat-{n}-ouvrir` ×4, `resultat-{n}-partager` ×4, `resultat-{n}-telecharger` ×4, `resultats`, `selection-deplacer`, `selection-historique`, `selection-ouvrir`, `selection-partager`, `selection-telecharger`, `semblables-{n}` ×4, `tri-date`, `tri-pertinence`, `tri-titre`, `volet-details-recherche`
- Formulaires classiques absents du défaut :
  - `POST /recherche/vue` — testid `formulaire-vue-recherche` — champs : `csrf`, `q`, `type`, `emetteur`, `date_debut`, `date_fin`, `montant_min`, `montant_max`, `dossier`, `etiquette`, `statut`, `nom`
- Boutons « morts » bruts : 3, tous portés par le JS ou Bootstrap (aucun sans handler).
- Déjà couverts par le JS du défaut (donc hors inventaire) : 11 action(s) par `recherche-maquette.js`.
- **Actions seulement classiques (18)** :

| Action (clé stable) | Libellé | État | Motif |
|---|---|---|---|
| `form:GET /recherche [formulaire-recherche]` | 3 résultats · 0,01 s | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |
| `form:POST /recherche/vue [formulaire-vue-recherche]` | form:POST /recherche/vue [formulaire-vue-recherche] | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |
| `geste:testid:action-colonnes` | Colonnes | **porter** | volet de détails ou configuration des colonnes absents du défaut. |
| `geste:testid:details-recherche-ouvrir` | Ouvrir | **porter** | volet de détails ou configuration des colonnes absents du défaut. |
| `geste:testid:details-recherche-telecharger` | Télécharger le document | **porter** | volet de détails ou configuration des colonnes absents du défaut. |
| `geste:testid:filtre-date` | Date ▾ | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |
| `geste:testid:resultat-{n}-deplacer` | Déplacer | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |
| `geste:testid:resultat-{n}-historique` | Historique des versions | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |
| `geste:testid:resultat-{n}-ouvrir` | Ouvrir | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |
| `geste:testid:resultat-{n}-partager` | Partager | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |
| `geste:testid:resultat-{n}-telecharger` | Télécharger | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |
| `geste:testid:selection-deplacer` | Déplacer | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |
| `geste:testid:selection-historique` | Historique des versions | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |
| `geste:testid:selection-partager` | Partager | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |
| `geste:testid:selection-telecharger` | Télécharger | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |
| `geste:testid:tri-date` | Date | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |
| `geste:testid:tri-pertinence` | Pertinence | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |
| `geste:testid:tri-titre` | Titre | **abandonner** | doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue). |

### Reglages

- Défaut : `/reglages` — HTTP 200
- Classique : `/reglages?classique=1` — HTTP 200
- Sécurité et sections absentes de la maquette en classique.
- Testids classiques absents du défaut (35) : `action-enregistrer-reglages`, `entete-commun`, `formulaire-reglages-generaux`, `lien-reglage-comptes`, `lien-reglage-groupes`, `logo-accueil`, `reglage-colonne-added`, `reglage-colonne-asn`, `reglage-colonne-correspondent`, `reglage-colonne-created`, `reglage-colonne-custom_fields`, `reglage-colonne-document_type`, `reglage-colonne-notes`, `reglage-colonne-owner`, `reglage-colonne-page_count`, `reglage-colonne-shared`, `reglage-colonne-storage_path`, `reglage-colonne-tags`, `reglage-colonne-title`, `reglage-colonne-title_custom`, `reglage-densite`, `reglage-general`, `reglage-langue`, `reglage-mode`, `reglage-onglet-absence`, `reglage-onglet-notifications`, `reglage-onglet-permissions`, `reglage-onglet-profil`, `reglage-onglet-reglages-generaux`, `reglage-onglet-securite`, `reglage-onglet-vues`, `reglage-page-accueil`, `reglage-section`, `reglage-taille`, `reglage-theme`
- Formulaires classiques absents du défaut :
  - `POST /reglages` — testid `formulaire-reglages-generaux` — champs : `csrf`, `classique`, `section`, `mode_affichage`, `densite`, `theme`, `page_accueil`, `langue`, `taille_page`, `colonnes[]`, `colonnes[]`, `colonnes[]`, `colonnes[]`, `colonnes[]`, `colonnes[]`, `colonnes[]`, `colonnes[]`, `colonnes[]`, `colonnes[]`, `colonnes[]`, `colonnes[]`, `colonnes[]`, `colonnes[]`
- Boutons « morts » bruts : 7, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques (9)** :

| Action (clé stable) | Libellé | État | Motif |
|---|---|---|---|
| `form:POST /reglages [formulaire-reglages-generaux]` | Vue des dossiers Tableau Petites cartes Grandes cartes Présentation par défaut des résulta | **abandonner** | doublon du bouton `enregistrer` de `reglages-maquette.js`. |
| `geste:testid:action-enregistrer-reglages` | Enregistrer | **abandonner** | doublon du bouton `enregistrer` de `reglages-maquette.js`. |
| `geste:testid:reglage-onglet-absence` | Absence et délégation | **abandonner** | section déjà présente dans la page par défaut (profil, affichage, notifications, absence). |
| `geste:testid:reglage-onglet-notifications` | Notifications | **abandonner** | section déjà présente dans la page par défaut (profil, affichage, notifications, absence). |
| `geste:testid:reglage-onglet-permissions` | Mes permissions | **porter** | section Sécurité, Vues ou Permissions absente de la page par défaut. |
| `geste:testid:reglage-onglet-profil` | Profil | **abandonner** | section déjà présente dans la page par défaut (profil, affichage, notifications, absence). |
| `geste:testid:reglage-onglet-reglages-generaux` | Affichage | **abandonner** | section déjà présente dans la page par défaut (profil, affichage, notifications, absence). |
| `geste:testid:reglage-onglet-securite` | Sécurité et sessions | **porter** | section Sécurité, Vues ou Permissions absente de la page par défaut. |
| `geste:testid:reglage-onglet-vues` | Vues enregistrées | **porter** | section Sécurité, Vues ou Permissions absente de la page par défaut. |

### SourcesDistantes

- Défaut : `/sources-distantes` — HTTP 200
- Classique : aucun commutateur (une seule vue)
- Page composée ; aucune bascule classique par URL.
- Testids classiques absents du défaut (0) : aucun
- Formulaires classiques absents du défaut : aucun
- Boutons « morts » bruts : 6, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques : aucune.**

### Workflows

- Défaut : `/workflows` — HTTP 200
- Classique : `/workflows?classique=1` — HTTP 200
- Éditeur, catalogue, administration et journal en classique.
- Testids classiques absents du défaut (45) : `action-installer-contrat_a_echeance`, `action-installer-facture_a_seuil`, `action-nouveau-circuit`, `action-ouvrir-creation`, `barre-commandes`, `circuit-{n}` ×2, `circuit-nom`, `circuits`, `detail-circuit-{n}` ×2, `detail-circuit-{n}-lien` ×2, `diagramme-circuit-{n}` ×2, `diagramme-transition-30-a_renouveler-resilie`, `diagramme-transition-27-a_valider-refuse`, `diagramme-transition-27-a_valider-valide`, `diagramme-transition-30-actif-a_renouveler`, `diagramme-transition-27-recu-a_valider`, `editer-circuit-{n}` ×2, `entete-commun`, `etat-circuit-{n}` ×2, `formulaire-nouveau-circuit`, `journal`, `lien-admin`, `lien-catalogue`, `liste-circuits`, `logo-accueil`, `menu-admin-circuit-{n}` ×2, `menu-circuit-{n}` ×2, `menu-editer-circuit-{n}` ×2, `regle-{n}` ×3, `regle-{n}-basculer` ×3, `regles`, `volet-creation-circuit`
- Formulaires classiques absents du défaut :
  - `POST /workflows/gabarits/facture_a_seuil` — champs : `csrf`
  - `POST /workflows/gabarits/contrat_a_echeance` — champs : `csrf`
  - `POST /workflows/regles/28/basculer` — champs : `csrf`, `actif`
  - `POST /workflows/circuits` — testid `formulaire-nouveau-circuit` — champs : `csrf`, `nom`
- Boutons « morts » bruts : 8, tous portés par le JS ou Bootstrap (aucun sans handler).
- Déjà couverts par le JS du défaut (donc hors inventaire) : 1 action(s) par `workflows-maquette.js`.
- **Actions seulement classiques (15)** :

| Action (clé stable) | Libellé | État | Motif |
|---|---|---|---|
| `form:POST /workflows/circuits [formulaire-nouveau-circuit]` | Nom du circuit Créer Le circuit créé s’ouvre dans l’éditeur : états, transitions et droits | **porter** | circuit, règle ou gabarit réel absent du défaut. |
| `form:POST /workflows/gabarits/contrat_a_echeance [csrf]` | Réinstaller « Contrat à échéance » | **porter** | circuit, règle ou gabarit réel absent du défaut. |
| `form:POST /workflows/gabarits/facture_a_seuil [csrf]` | Réinstaller « Facture à seuil » | **porter** | circuit, règle ou gabarit réel absent du défaut. |
| `form:POST /workflows/regles/{n}/basculer [csrf,actif]` | Mettre en veille | **porter** | circuit, règle ou gabarit réel absent du défaut. |
| `geste:testid:action-installer-contrat_a_echeance` | Réinstaller « Contrat à échéance » | **porter** | circuit, règle ou gabarit réel absent du défaut. |
| `geste:testid:action-installer-facture_a_seuil` | Réinstaller « Facture à seuil » | **porter** | circuit, règle ou gabarit réel absent du défaut. |
| `geste:testid:action-nouveau-circuit` | Créer | **porter** | circuit, règle ou gabarit réel absent du défaut. |
| `geste:testid:detail-circuit-{n}-lien` | Voir les transitions | **abandonner** | doublon du lien `circuit-<id>` qui ouvre déjà l’éditeur dans le défaut. |
| `geste:testid:editer-circuit-{n}` | Facture à seuil | **abandonner** | doublon du lien `circuit-<id>` qui ouvre déjà l’éditeur dans le défaut. |
| `geste:testid:lien-admin` | Administration des workflows | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:lien-catalogue` | Catalogue des composants | **abandonner** | lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre. |
| `geste:testid:menu-admin-circuit-{n}` | Administration | **porter** | circuit, règle ou gabarit réel absent du défaut. |
| `geste:testid:menu-circuit-{n}` | … | **porter** | circuit, règle ou gabarit réel absent du défaut. |
| `geste:testid:menu-editer-circuit-{n}` | Ouvrir l’éditeur | **abandonner** | doublon du lien `circuit-<id>` qui ouvre déjà l’éditeur dans le défaut. |
| `geste:testid:regle-{n}-basculer` | Mettre en veille | **porter** | circuit, règle ou gabarit réel absent du défaut. |

### AppareilsRelies

- Défaut : `/reglages/appareils` — HTTP 200
- Classique : aucun commutateur (une seule vue)
- Page composée ; l’ancien écran n’est que le repli (mobile ou gabarit absent).
- Testids classiques absents du défaut (0) : aucun
- Formulaires classiques absents du défaut : aucun
- Boutons « morts » bruts : 2, tous portés par le JS ou Bootstrap (aucun sans handler).
- **Actions seulement classiques : aucune.**
## 5. Inventaire committé et garde-cliquet

**Fichier** : `docs/maquette/DOUBLE-UI.json` — 24 écrans, **235 actions**, `plafond` par écran.
Chaque entrée porte `cle` (clé stable normalisée), `libelle`, `etat`, `motif`. Les états sont
`porter` (**129**), `abandonner` (**106**), `portee` (**0**).

**Pourquoi aucune action `portee` ?** Ce lot ne supprime rien et ne modifie aucune route : une action
`portee` serait une action déjà retirée du classique, or le classique sert encore toutes les actions
inventoriées. L’état `portee` est réservé aux lots qui retireront le chemin classique ; la règle B de
la garde est néanmoins implémentée et prouvée rouge ci-dessous, pour être prête.

**Garde** : `tests/e2e/double-ui.spec.ts`. Elle lit l’inventaire committé, rejoue la mesure DOM sur
les 24 écrans et échoue si :

- **A.** une action classique absente de l’inventaire apparaît (nouvelle couche) ;
- **B.** une action marquée `portee` est encore servie par le chemin classique ;
- **C.** le nombre d’actions résiduelles d’un écran dépasse son `plafond` (l’inventaire ne fait que
  décroître ; on ne l’agrandit jamais pour faire passer la garde).

Commande :

```bash
./node_modules/.bin/playwright test tests/e2e/double-ui.spec.ts --project=parcours
```

### 5.1 Preuves rouge puis verte

| Étape | Manipulation | Résultat observé |
|---|---|---|
| **Verte** | inventaire committé | `1 passed (1,3 min)` |
| **Rouge A** | retrait de `geste:testid:action-deposer` (ATraiter) de l’inventaire | `1 failed` — `Actions classiques hors inventaire (nouvelle couche) : ATraiter :: geste:testid:action-deposer` |
| **Rouge B** | `action-deposer` marquée `portee` dans l’inventaire | `1 failed` — `Actions marquées portées mais encore servies par le classique : ATraiter :: geste:testid:action-deposer` |
| **Verte après restauration** | fichier restauré à l’identique | garde rejouée dans la suite `parcours` (voir § 7) |

L’inventaire a été restauré après chaque contre-épreuve ; le fichier committé est celui de l’état
vert.

## 6. Inventaire des points d’appel (chiffré)

Commandes de comptage (rejouables telles quelles) :

```bash
rg -o "Bascule::repondre" src | wc -l                     # 25 occurrences
rg -l "Bascule::repondre" src | wc -l                     # 13 fichiers
rg -o "'ecrans/[a-z0-9-]+\.twig'" src | wc -l             # 42 rendus
rg -o "'ecrans/[a-z0-9-]+\.twig'" src | sort -u | wc -l   # 35 gabarits distincts
rg -o "classique" src | wc -l                             # 94 occurrences
rg -l "classique" src | wc -l                             # 17 fichiers
rg -o "classique" public/assets/js | wc -l                # 83 occurrences
rg -l "classique" public/assets/js | wc -l                # 12 fichiers
find templates/ecrans -name '*.twig' | wc -l              # 36
find templates/maquette -name '*.twig' | wc -l            # 36
```

| Point d’appel | Nombre | Détail |
|---|---:|---|
| `Bascule::repondre` | **24 appels** (25 occurrences) | 24 appels réels dans 12 fichiers de routes + 1 mention dans la doc de `Bascule.php` |
| Rendus `templates/ecrans/*.twig` encore actifs | **42 rendus**, **35 gabarits distincts** | 36 fichiers sur disque ; `ecrans/bibliotheque.twig` n’est plus référencé (la route redirige vers `/documents`) |
| Occurrences de « classique » dans `src` | **94** | 17 fichiers |
| Occurrences de « classique » dans `public/assets/js` | **83** | 12 fichiers |
| Gabarits dans `templates/ecrans` | **36** | tous `.twig` |
| Gabarits dans `templates/maquette` | **36** | 24 pages + 7 composants + 5 partiels |

Les 12 fichiers de routes qui appellent la bascule : `Archivage/Module`, `DepotFileserver/Module`,
`Edition/EcranAppareils`, `Explorateur/Module`, `Fiche/Module`, `Instantanes/Module`,
`Securite/Module`, `Socle/Module`, `SourcesDistantes/Module`, `Ui/Ecrans`, `Ui/Module`,
`Workflows/Module`.

## 7. Porte qualité

| Couche | Commande | Résultat |
|---|---|---|
| Analyse statique | `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | **[OK] No errors** (niveau 6, baseline inchangée) |
| PHPUnit — secteur Ui | `php vendor/bin/phpunit --colors=never tests/php/Ui` | **OK (306 tests, 4 528 assertions)** |
| PHPUnit — suite complète | `php vendor/bin/phpunit --colors=never` | **non concluante sur ce poste** : blocage préexistant dans `tests/php/Apercu` (LibreOffice/PDF-A, 610/2 080 après 10 min). Aucun fichier PHP de `src` n’est touché par ce lot ; les échecs PDF/A sont ceux tolérés par la mission commune. Le rejeu du juge sur un poste outillé reste la référence. |
| Playwright — garde | `./node_modules/.bin/playwright test tests/e2e/double-ui.spec.ts --project=parcours` | **1 passed** (1,3 min) ; rouge A et rouge B prouvés au § 5.1 |
| Playwright — suite `parcours` | `./node_modules/.bin/playwright test --project=parcours` | **190 passed, 2 failed, 2 did not run** ; les deux échecs (`relations`, `workflows`) rejoués seuls : **2 passed** (42,6 s). La garde `double-ui` est passée dans la suite. Flakes d’état partagé (`gedv2_test`) et de délai de clic, non reproductibles ; aucun échec ne touche le lot. |

## 8. Limites nommées et décisions

1. **Pas de seconde couche par URL sur 10 écrans.** MatricePermissions, SourcesDistantes et
   AppareilsRelies sont des pages composées ; Conflit, Corbeille, Journaux, Accueil, BilanImport,
   MonEspace et Pieces n’ont aucun commutateur. L’ancien écran reste le repli (mobile ou gabarit
   absent), mais il n’est pas joignable en bureau : la mesure ne peut pas le comparer par URL. Ce
   n’est pas une preuve de complétude ; c’est un constat de mesure.
2. **Actions dépendantes d’un état.** Certaines actions du défaut n’existent qu’après une sélection
   ou l’ouverture d’un volet. La mesure est faite à l’URL par défaut ; les actions dont le JS du
   défaut porte le testid, le `data-action` ou la route sont classées « déjà couvertes par le JS »
   et exclues de l’inventaire. Les 14 lignes `type-<n>` de Metadonnees sont dans ce cas (liaison par
   libellé dans `metadonnees-maquette.js`), même si le détecteur statique ne voit pas leurs noms.
3. **Deux boutons réellement sans handler.**
   - Instantanes : `restaurer-tout-le-dossier-au-03-12-18-00` (libellé réel « Restaurer tout le
     dossier au … ») n’a aucun handler ; la restauration par sélection, elle, est portée par
     `instantanes-maquette.js`. Proposition : **abandonner** la restauration de masse (aucune route
     de masse, geste dangereux) ou la porter dans un lot dédié avec confirmation.
   - Main : `page-1-2` est un **indicateur de page** (« — » à l’exécution), pas une action ; la barre
     de la visionneuse porte déjà page/précédent/suivant. Proposition : **abandonner** le repère.
4. **URL de mesure dynamiques.** Les URL du § 4 contiennent les identifiants du fonds du jour
   (`doc=4`, `circuit=86`, jeton de conflit). La commande unique les régénère ; aucune valeur n’est
   figée dans l’inventaire (clés normalisées `{n}` / `{jeton}`).
5. **Aucune suppression, aucune route modifiée, aucun comportement visible changé.** Le lot ajoute
   trois outils de mesure (`mesurer-double-ui.mjs`, `double-ui.mesure.mjs`,
   `inventaire-double-ui.mjs`), un préparateur de test (`preparer-double-ui.php`), l’inventaire et la
   garde. Les gabarits, les routes et le JS produit sont inchangés.
6. **Le préparateur de mesure protège le corpus committé.** `preparer-workflows.php` vide son
   `STORAGE_ROOT` ; lancé avec le corpus, il effaçait 32 pièces (`201`…`215`) et faisait échouer les
   parcours suivants. `preparer-double-ui.php` lui donne désormais son fonds d’oracle
   (`var/oracles/workflows/documents`) et sauvegarde/restaure les fichiers committés de la racine du
   corpus. Vérifié : après préparation, `git status` ne compte **aucune** suppression dans
   `tests/corpus/apercu/documents`.

## 9. Fichiers du lot

| Fichier | Rôle |
|---|---|
| `tools/ui/double-ui.mesure.mjs` | snapshot DOM partagé, clés d’action, couverture JS, boutons morts |
| `tools/ui/mesurer-double-ui.mjs` | commande unique de mesure (préparation + serveur autonome + `var/double-ui.json`) |
| `tools/ui/inventaire-double-ui.mjs` | fabrique l’inventaire committé à partir de la mesure (une fois, puis gelé) |
| `tests/e2e/preparer-double-ui.php` | fonds synthétique de la mesure et de la garde |
| `tests/e2e/double-ui.spec.ts` | garde-cliquet A/B/C |
| `docs/maquette/DOUBLE-UI.json` | inventaire committé (235 actions, plafonds) |
| `docs/rapports/v5-double-ui-1.md` | ce rapport |

---

**ETAT: fini**
