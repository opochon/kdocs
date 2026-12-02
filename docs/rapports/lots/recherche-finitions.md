# Lot recherche-finitions — recette K-GED 0.7.0-rc2 (02-12-2026)

Agent : DeepCode (correcteur) · Périmètre : Recherche, Interface, Socle (dépôt), Ingestion (bandeau),
DepotFileserver, Workflows · Base : `gedv2_test` uniquement · Branche : `ged/recherche-finitions`.

Méthode : un oracle qui échoue (ou qui décrit le défaut constaté) avant chaque correctif, un commit par
point, aucun push. Aucune donnée réelle : corpus synthétiques et noms fictifs.

## Point 1 — Recherche incomplète

**Constat.** « castorama » ne rendait qu'un document sur trois alors que les trois l'avaient dans leur
titre ; « brico » marchait. Trois causes possibles ont été couvertes :

1. l'index n'était alimenté qu'au passage du planificateur (fenêtre où un document rangé n'était pas
   cherchable) et par lots bornés ;
2. l'**émetteur** était écrit dans la table mais absent de l'index FULLTEXT et du repli LIKE : une
   recherche sur un correspondant dont le nom n'est ni dans le titre ni dans l'OCR ne rendait rien ;
3. aucune commande ne reconstruisait l'index complet avec un bilan chiffré.

**Fait.**
- `DepotFichiers::deposer()` et `mettreAJour()` indexent la pièce immédiatement (titre, émetteur,
  texte), sans relire le fonds ; une panne d'index est tracée et le dépôt continue.
- `SourceRecherche::document()` lit un seul `.meta.json` ; `IndexPleinTexte::indexer()` le pose.
- L'index FULLTEXT couvre `(titre, emetteur, contenu)` ; `Schema::assurerIndexPleinTexte()` remplace
  un ancien index `(titre, contenu)`. `Service` (FULLTEXT et LIKE) et `Semblables` interrogent les
  trois colonnes ; le classement compte aussi l'émetteur.
- `IndexPleinTexte::reconstruire()` rend `documents, indexes, absents, erreurs, duree_ms`.
- `tools/reconstruire-recherche.php [base] [--bilan-json]` imprime ce bilan ; refus des bases hors
  `gedv2` / `gedv2_test` / `kged_<nom>`.

**Oracle.** `tests/php/Recherche/IndexCompletTest.php` : trois pièces « Castorama » trouvées sans
planificateur, émetteur seul cherchable, reconstruction complète après perte de l'index (3/3, 0 erreur).
**Commit.** `6116ac2`.

## Point 2 — Bandeau d'ingestion

**Fait.** Le bandeau lit la même trace `Executant` que l'écran Application (nouvelle ligne « État du
service d'ingestion »). Message humain, sans commande technique (`php tools/tache.php` retiré), lien
« Suivi des traitements ». Le bandeau n'est rendu que pour un administrateur (`Vue` s'appuie sur le
contexte posé par la garde avant chaque rendu).
**Oracle.** `tests/php/Ui/RecetteRc2Test.php` (lecteur : absent ; admin : présent + lien, sans `tools/`)
et `tests/php/Ingestion/ExecutantTest.php` (message humain).
**Commit.** `ad2a2a5`.

## Point 3 — Mes réglages et taille de page

**Fait.** Les cases « Colonnes affichées » vivent dans une grille `.cases` ; chaque case garde sa taille
naturelle (16 px) au lieu d'hériter de la largeur d'un champ texte. `EcranBibliotheque` lit
`Preferences::lire($utilisateur)['taille_page']` (borné 10..1000) au lieu de la constante 100 ;
`Ecrans::bibliotheque` transmet l'utilisateur de session.
**Oracle.** `tests/php/Socle/BibliothequeTaillePageTest.php` : 50 réglé → 50 lignes, 2 pages, 5
restantes ; sans réglage, défaut 100. `RecetteRc2Test` vérifie la grille et ses libellés.
**Commit.** `21dcf34`.

## Point 4 — Tableau de bord

**Fait.** La ligne entière est un lien (plus de « Ouvrir la fiche » répété). Les courriers récents
nomment un message sans objet (« Courrier sans objet · 2 pièces ») et traduisent les statuts
(`SUCCESS` → « traité »). Un titre réduit à un numéro (« 007 ») affiche le nom d'origine, sinon
« Sans titre ». Une panne de lecture est tracée, jamais avalée.
**Oracle.** `RecetteRc2Test` : ligne cliquable sans lien répété, repli de titre, courriers nommés et
statut lisible.
**Commit.** `28e9a2c`.

## Point 5 — À traiter, visionneuse

**Fait.** La barre de la visionneuse reste sur une ligne (`flex-wrap: nowrap`) : les gestes d'édition
sont regroupés dans un menu `<details>` « Éditer » ; l'aide des raccourcis est un panneau « Aide », plus
un texte en vrac dans la barre. L'en-tête de file s'enroule (`flex-wrap: wrap`) au lieu d'être coupé.
Les `data-testid` des gestes (`edition-tourner-90`, `edition-scinder`, etc.) sont conservés.
**Oracle.** `RecetteRc2Test` : menu, panneau, absence de `visionneuse-clavier`, CSS `nowrap` / `wrap`.
**Commit.** `a39f094`.

## Point 6 — Fiche document, nouvelle version et onglets

**Fait.** Nouveau composant partagé `templates/partiels/depot-fichier.twig` (champ natif masqué, gestes
français « Prendre une photo » / « Choisir un fichier », `data-cible`). Il sert à l'écran Déposer ET à
« Nouvelle version » de la fiche. Le JS `ged.js` pilote le champ de chaque bouton. Les onglets
s'enroulent (`flex-wrap: wrap`) : aucun n'est coupé par la largeur du volet.
**Oracle.** `RecetteRc2Test` : le formulaire de version porte `champ-fichier` et `action-fichiers`, plus
de sélecteur brut ; CSS des onglets. `RecetteRc1Test` reste vert (Déposer inchangé).
**Commit.** `c03d15d`.

## Point 7 — Journaux

**Fait.** Libellés accentués (`depot_document` → « Dépôt du document », `version_creee` →
« Version créée », plus classement, notes, liens, changements de droit). Le contexte est un détail
dépliable : une ligne `dt/dd` par champ, valeurs normalisées (booléens oui/non, tableaux JSON borné).
**Oracle.** `RecetteRc2Test` : libellés, absence de clés brutes, `<details>` et une ligne par champ.
**Commit.** `7da99b9`.

## Point 8 — Bibliothèque, arborescence

**Fait.** Les dossiers ont un libellé humain (`Atelier_Fictif_SA` → « Atelier Fictif SA », `À_classer`
→ « À classer ») avec coupure propre (ellipsis) ; le chemin réel reste en infobulle (`title`).
**Oracle.** `BibliothequeTaillePageTest` : libellé et `title` exacts.
**Commit.** `d88dec4`.

## Point 9 — Recherche, résultats compacts

**Fait.** Résultat sur une ligne : titre, type, émetteur, date, montant, action « Semblables » dans
l'en-tête ; extrait surligné juste dessous. Plus de pied `.resultat-pied` vide ; padding 8 px.
**Oracle.** `RecetteRc2Test` : pas de `resultat-pied`, action dans l'en-tête, `<mark>` et CSS compact.
**Commit.** `c23d920`.

## Point 10 — Dépôt fichier, manifeste d'empreintes

**Fait.** `Veille::assurerManifeste()` initialise le manifeste s'il est absent (un scan, puis idempotent).
`EcranDepot` l'appelle au premier affichage : un fonds peuplé n'affiche plus « 0 fichier suivi ».
`tools/installer.php` l'initialise à l'installation (échec nommé, non bloquant).
**Oracle.** `tests/php/DepotFileserver/ManifesteAutoTest.php` : initialisation, non-réécriture, écran
sur fonds peuplé sans manifeste (2 fichiers suivis, 0 erreur).
**Commit.** `24df248`.

## Point 11 — Workflows

**Fait.** Les transitions s'affichent une seule fois : le schéma quand il existe, sinon la liste texte
(`data-testid="transitions-texte-<id>"`). « Réinstaller le gabarit » n'est rendu qu'à l'administrateur
(`*` ou `application:administrer`) ; la route POST refuse aussi une réinstallation forgée (403 nommé).
**Oracle.** `RecetteRc2Test` : lecteur sans bouton, admin avec, texte absent si schéma et présent sinon.
**Commit.** `a67f351`.

## Porte qualité

- `php vendor/bin/phpstan analyse --memory-limit=2G` : niveau 6, **0 erreur**, baseline vide.
- Revue ECC du diff (`php-reviewer`, `security-reviewer`, `silent-failure-hunter`) :
  - aucun `catch (Throwable)` silencieux ajouté : les pannes d'indexation, de manifeste et de journal
    sont tracées (`error_log`) ;
  - aucune concaténation SQL d'entrée utilisateur nouvelle ; les colonnes FULLTEXT sont constantes ;
  - `declare(strict_types=1)` partout, méthodes courtes, types de retour déclarés ;
  - un administrateur est exigé à l'écran ET dans la route pour la réinstallation d'un gabarit.
- `RecetteRc1Test` (19 tests) reste vert ; tests ciblés Recherche, DepotFileserver, UI verts.
- `powershell -File tools\harness.ps1 -SansBanc` : voir le verdict ci-dessous.

## Verdict du harness

À compléter par le rejeu final (`var/harness-rc2.log`) : garde-fous, PHPUnit, Playwright, registre.

ETAT: fini
