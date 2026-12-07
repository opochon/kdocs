# Branchement des 21 écrans de la maquette K-GED

> Feuille de route des lots de branchement. Source des clés : `templates/maquette/donnees/<Ecran>.js`
> (`renderVals()` de la maquette), recopiée en JSON par `node tools/ui/maquette-valeurs.mjs`.
> Les gabarits Twig sont GÉNÉRÉS par `python tools/ui/transposer.py C:/maquettes-kged/sources templates/maquette` :
> ils ne se retouchent jamais à la main ; une correction se fait dans la maquette source ou dans le transposeur.

## Règle du contrat

Un fournisseur par écran implémente `Ged\Ui\Maquette\Fournisseur` et rend **exactement** les clés de
`renderVals()`, mêmes noms et mêmes formes.

**Point de bascule unique** (lot v5-socle-bascule) : la route appelle
`Ged\Ui\Maquette\Bascule::repondre($rep, $req, '<Ecran>', $config)` **avant** de construire l'ancien écran.
La méthode rend le gabarit transposé si `Registre::fournisseur('<Ecran>')` existe et que
`templates/maquette/pages/<Ecran>.twig` est présent ; sinon elle rend `null` et la route continue à
l'identique. Ajouter un fournisseur au `Registre` suffit donc pour basculer un écran dont la route est
déjà branchée (`/journaux`, `/corbeille`, `/documents`, `/documents/<id>/conflit`,
`/documents?ecran=pieces`, et les écrans maîtres d'`Ecrans`).

`Ged\Ui\Maquette\Ecran` fournit `_inc` (Entete + Rail) depuis `Ged\Ui\Maquette\Contexte` : compteurs réels
« À traiter » et « Workflows », élément actif, initiales du lecteur. L'en-tête et le rail sont les MÊMES
composants sur toutes les pages (`composants/Entete.twig`, `composants/Rail.twig`) ; le transposeur
remplace tout en-tête ou rail recopié dans une page par leur inclusion. L'en-tête commun affiche la
version lue dans `build` (global posé par `Ecran` : `build.libelle`, `title` = `build.titre`).

## État au 05.12.2026

| Écran | Clés du contrat `renderVals()` | Fournisseur / service | État |
|---|---|---|---|
| **Accueil** | `kpi, aclasser, cur, noop, taches, recents, activite` | `Ged\Ui\TableauDeBord` + `Ged\Ui\Widgets` (KPI, file, workflows, récents, activité) | **BRANCHÉ** (`FournisseurAccueil`, lot v5-brancher-accueil2, enregistré au `Registre`) ; gestes de la convention (validation dans le widget avec CSRF et exceptions tracées, Tout voir, personnalisation) + valeurs réelles dans `meta` posées par `accueil-maquette.js` ; la route `/tableau-de-bord` appelle `Bascule::repondre` (lot v5-socle-bascule) avant l'ancien écran, donc l'enregistrement au `Registre` a suffi à basculer l'écran ; routes/actions/textes figés du gabarit à corriger hors périmètre, voir `docs/rapports/v5-brancher-accueil.md` |
| **ATraiter** | `filtres, docs, cur, resume, bilan_*, csrf, lot_url, lot_valide, lot_refus, selection_nombre, types, import` | `Ged\Ui\ATraiter` (bilan, file, proposition du Classeur) | **BRANCHÉ** (`FournisseurATraiter`) ; la route `/a-traiter` passe par `Bascule::repondre` (sondage `?etat=1` et `?edition` restent hors bascule) |
| **Application** | `secs, sEtat, sAutre, cur, etat, taches` | `Ged\Ui\Application` (État et version, configuration, appairages) | **BRANCHÉ** (`FournisseurApplication`) ; cartes d'état et tâches réelles (`Build::libelle()`), les autres sections gardent l'écran complet réel sur `?classique=1#<ancre>` ; version, actions des tâches et garde de session apportées par le lot v5-brancher-admin2 (voir `docs/rapports/v5-brancher-admin2.md` et `docs/rapports/v5-brancher-reste.md`) |
| **Archives** | `arch` | `Ged\Archivage\EcranArchives` + `Ged\Archivage\Retention` | **BRANCHÉ** (`FournisseurArchives`) ; filtre de droits de la route réutilisé (`ModuleArchivage::filtrerParDroits`), dates suisses, `_meta` (onglets, compteurs, recherche, détail), gestes avancés sur `?classique=1` ; sans identité rien n'est lu (liste vide, cause nommée dans `_meta`), et un lecteur non administrateur dont le compte n'est pas vérifiable est refusé (lot v5-brancher-admin2) |
| **BilanImport** | `fond, kpi, verif, ok, annee, resume, import_id, csrf, verif_nombre, ok_nombre, doublon_nombre, verifier_url, fermer_url, bilan_url, doublon, message, erreur, recents` | `Ged\Ingestion\Imports` + `Ged\Ui\EcranImports` | **BRANCHÉ** (`FournisseurBilanImport`) |
| **SourcesDistantes** | *(aucune capture de maquette : composition calquée sur Application)* | `Ged\SourcesDistantes\Ecran` (lecture seule, secrets retirés) | **BRANCHÉ** (`FournisseurSourcesDistantes`, page composée `pages/SourcesDistantes.twig`) ; écritures sur les POST CSRF existants |
| **Concepteur** | *(aucune clé : écran statique de maquette)* | `Ged\Workflows\Ecran` (circuit édité) | **BRANCHÉ** (`FournisseurConcepteur`) ; le nom et les étapes réels remplacent l'exemple, l'éditeur complet reste sur `?classique=1` |
| **Conflit** | `fil, bandeau, autre, mien, base_version, actions, etat, note, telechargements, demande_envoyee, succes` | `Ged\Fiche\Extraction` (deux versions, changements, quatre issues) + `Ged\Socle\DepotFichiers` | **BRANCHÉ** (`FournisseurConflit`) ; `mots` = `{texte, del, ins, egal}` (contrat resynchronisé le 05.12) |
| **Corbeille** | `items, total, taille, selection_nombre, selection_texte, restaurer_desactive, message, indisponible, vide, csrf` | `Ged\Ui\Corbeille` (fonds réel) + `Ged\Socle\DepotFichiers` (restaurer/purger) | **BRANCHÉ** (`FournisseurCorbeille`) |
| **Fiche** | `tabs, tProps, tVersions, tAcces, tActivite, tLiens, versions, acces, activite` | `Ged\Ui\Document` + `Ged\Fiche\Historique` + `Ged\Explorateur\Fiche` + `Ged\Fiche\Verrou` / `Extraction` | **BRANCHÉ** (`FournisseurFiche`) |
| **DepotSurveille** | `kpis, sources, recus` | `Ged\DepotFileserver\EcranDepot` + `EtatVeille` + `Sources` | **BRANCHÉ** (`FournisseurDepotSurveille`) ; ancien écran (`relevé`, `garantie`, `export`, journal) sur `?classique=1` |
| **Instantanes** | `ticks, ev` | `Ged\Instantanes\EcranInstantanes` | **BRANCHÉ** (`FournisseurInstantanes`) ; frise, événements et détail réels, sélection initiale vide, gestes POST sous CSRF ; service d'instantanés injectable pour l'oracle et sources réelles sans sélection implicite (lot v5-brancher-admin2) |
| **Journaux** | `lignes, detail, onglets, actions, utilisateurs, periodes, par_page, onglet, q, resume, verifiees, integrite_ok, integrite_ecarts, erreur, vide, csrf, export_url` | `Ged\Ui\Journaux` (journal d'audit NDJSON, lecture seule) | **BRANCHÉ** (`FournisseurJournaux`) |
| **Main** | `navW, detW, menu, tree, rows, cols, tabs, isTuiles, isListe, tileW, apercus, icones, btnListe, btnTuiles, voirListe, voirTuiles, tailles, noSel, hasSel, selCount, showDetails, infoBtnStyle, cur, pieceEch, detEch, barStyle, tabApercu, tabProps, tabAcces, tabVersions, props, acces, versions, clearSel, toggleDetails, dragNav, dragDet, moveDrag, endDrag` | `Ged\Explorateur\Liste`, `Arbre`, `Acces`, `Ged\Ui\Document`, `Ged\Ui\Rail` | **BRANCHÉ** (`FournisseurMain`) ; `/explorateur` garde l’ancien écran ; `/documents` passe par `Bascule`, en-tête et rail COMMUNS (mêmes composants que Journaux), arbre Documents dans le rail ; `ecran-documents` et `menu` rendus côté serveur |
| **Metadonnees** | `types, cur, champs` | `Ged\Socle\EcranMetadonnees` + `Nomenclature` + `Champs` | **BRANCHÉ** (`FournisseurMetadonnees`) ; onglets listes/étiquettes/règles sur `?onglet=` / `?classique=1` |
| **MonEspace** | `favoris, vues, recents` | `Ged\EspacePartage\EspacePerso` + `Ged\Socle\Vues` | **BRANCHÉ** (`FournisseurMonEspace`, lot v5-brancher-accueil2) ; favoris ouvrables et retirables (CSRF), vues ouvrables avec compteur réel du moteur de recherche, personnalisation des widgets dans `monespace-maquette.js` |
| **Partages** | `rows` | `Ged\EspacePartage\Partages` + `PartageCourriel` + `Ged\Socle\Collaboration` | **BRANCHÉ** (`FournisseurPartages`) |
| **Personnes** | `tabs, tComptes, tMatrice, comptes, matrice` | `Ged\Permissions\Ecran` + `Ged\Securite\Droits` | **BRANCHÉ** (`FournisseurPersonnes`) ; ancien volet/formulaires sur `?classique=1` |
| **MatricePermissions** | `tabs, tComptes, tMatrice, comptes, matrice` (page Personnes) | `Ged\Permissions\Ecran` + `Ged\Securite\Droits` (lecture seule) | **BRANCHÉ** (`FournisseurMatricePermissions`, alias de la page validée Personnes, onglet matrice) |
| **Pieces** | `p` | `Ged\Ui\Document` (vignettes de pièces, composant `Piece`) | **BRANCHÉ** (`FournisseurPieces`, `/documents?ecran=pieces`) ; échelle du composant `Piece` = `0.668235` (source) |
| **Recherche** | `res` | `Ged\Recherche\Ecran` + `Service` + `Pertinence` | **BRANCHÉ** (`FournisseurRecherche`) |
| **Reglages** | *(aucune clé : écran statique de maquette)* | `Ged\Ui\Reglages` (sections et préférences) | **BRANCHÉ** (`FournisseurReglages`) ; préférences réelles posées par le JS, écran complet sur `?classique=1` ; `formulaires()` expose au POST les données réelles du lecteur et le CSRF (lot v5-brancher-admin2) |
| **Workflows** | `taches, circuits, suivi` | `Ged\Workflows\Ecran` + `Circuits` + `Executions` | **BRANCHÉ** (`FournisseurWorkflows`) ; éditeur/catalogue/administration/journal sur `?classique=1` |
| **AppareilsRelies** | *(page composée : aucune source de maquette dédiée)* | `Ged\Edition\AgentPoste` + `Ged\Edition\CodeAppairage` + `Ged\Jonctions\Jetons` | **BRANCHÉ** (`FournisseurAppareilsRelies`, lot v5-ecran-appareils) ; `/reglages/appareils` passe par `Bascule::repondre`, gabarit `pages/AppareilsRelies.twig` sur le cadre commun (Entete/Rail), appairage + révocation + paquet réel ; l'ancien écran reste la réponse de repli (mobile, gabarit absent) |

## Passe 2 des trois écrans branchés (05.12.2026)

Les contrats `renderVals()` restent inchangés ; la passe 2 branche les gestes et les valeurs que le
gabarit généré ne porte pas dans ses clés :

- **Fiche** : le badge de version est mis à jour avec la version réelle (`data-maquette-fiche`) ; les
  onglets et panneaux portent `onglet-versions`, `panneau-versions`, etc. Le menu « … » ouvre la
  **vue classique** (`?vue=classique`) qui garde toutes les actions avancées (versions, notes, liens,
  partage, relations, verrou, scellement). Les retours de formulaire (PRG) y reviennent aussi.
- **Recherche** : la barre affiche le terme réel, le compteur et la durée du moteur
  (`data-maquette-recherche`) ; chaque ligne visible porte `resultat-<id>` et son menu « … »
  (`menu-resultat-<id>`) propose Ouvrir, Télécharger, Versions, Déplacer et **Documents semblables**
  (`/recherche?semblable=<id>`). Le bouton « Enregistrer la recherche » poste sur `/recherche/vue`.
- **Partages** : les compteurs des onglets sont réels (`data-maquette-partages`), chaque ligne porte
  `partage-ligne-<id>` / `partage-document-<id>`, et son menu « … » propose Ouvrir, Télécharger,
  Masquer, Renvoyer et Révoquer (formulaires POST avec CSRF). La barre de commandes agit sur la ligne
  sélectionnée et « Filtrer » recharge avec `?partageur=`.
- Les trois routes acceptent `?vue=classique` : c'est le filet qui garantit qu'aucune fonction de
  l'ancien écran n'est retirée.

## Formes attendues (extrait)

- **Journaux** : `lignes` = `[{d, p, a, o, src, c, detailJson, style}]` ; `detail` = `{titre, sous_titre, objet, champs[], avant_apres[{champ,avant,apres}], a_avant_apres, empreinte, precedent, lien, vide}` ; `actions` / `utilisateurs` / `periodes` = `[{valeur, libelle, sel}]` ; `onglets` = `[{id, libelle, url, style}]`.
- **Corbeille** : `items` = `[{id, n, o, le, par, purge, sel, gel, ico, fond, trait, pc, restaurer_url, purger_url, detailJson, style}]` ; `selection_*` et `restaurer_desactive` portent l'état de la barre de commandes.
- **Main** : la moitié des clés sont des comportements (`clearSel`, `toggleDetails`, `drag*`) : le fournisseur rend des **valeurs** ; les gestes restent dans le JS de l'écran, jamais dans le gabarit.
- **Conflit** : `autre` / `mien` = `{auteur, initiales, couleur, version, quand, commentaire, changements[{titre, mots[{texte, del, ins, egal}]}], texte, texte_seul, compte}` ; `actions` = `{ouvert, csrf, fusionner_url, poster_url, deposer_libelle, garder_libelle, demander_libelle}`.
- **Pieces** : `p` = `[{k, e, n, d, m, c, t, s}]` ; le composant `Piece` reçoit l'échelle de la source (`0.668235`), sinon cinq pièces ne tiennent pas sur la planche 1600 px et l'écart mesuré chute.

## Correctifs de la porte d'acceptation (05.12.2026)

Trois échecs PHPUnit étaient apparus sur base neuve après la bascule : `EcransTest` (deux fois) et
`Fiche\ModuleTest`. Cause : les gabarits transposés de Main et Conflit n'avaient pas conservé les
repères serveur `ecran-documents`, `menu` et `ecran-conflit` (seul le JS les posait après chargement).
Correctif : ajout des attributs dans la **source de maquette** (`Main.dc.html`, `Conflit.dc.html`) puis
régénération ciblée des deux gabarits — aucun test n'a été adapté ni affaibli. Même passe : contrat
`mots` de Conflit resynchronisé sur `{texte, del, ins, egal}` (la source émettait encore `op`), échelle
du composant `Piece` resynchronisée sur la source, et le JS de Main remonte désormais le menu au-dessus
de l'arbre (il l'ajoutait à la fin du rail).

## Gestes

Un **geste** est tout élément actionnable de la maquette : lien, bouton, formulaire, champ. Le
transposeur le rend paramétrable par le fournisseur, **avec la valeur de la maquette comme repli**.
Sans clé `gestes`, le rendu est donc exactement celui de la maquette ; un fournisseur peut brancher
seulement ce qu'il sait faire.

### Convention

Le transposeur dérive une clé stable `<ecran>.<libellé>` (slug ASCII du texte ou de `aria-label`,
suffixe `-2`, `-3` en cas de doublon) :

| Attribut de la maquette | Expression Twig générée | Repli si `gestes` absent |
|---|---|---|
| `href="/documents/<id>"` | `href="{{ gestes['journaux.ouvrir-le-document'].href|default('/documents/42') }}"` | la valeur de la maquette |
| `<form action="…" method="post">` | `action="{{ gestes['journaux.formulaire'].action|default('…') }}"` + `method` | idem |
| `<input name="q">` | `name="{{ gestes['journaux.recherche'].champs.q|default('q') }}"` | `q` |
| `<input name="csrf" value="…">` | `value="{{ gestes['…'].csrf|default('…') }}"` | la valeur de la maquette |
| `data-testid="…"` | `data-testid="{{ gestes['…'].testid|default('…') }}"` | l'identifiant dérivé |
| `id="…"` | `id="{{ gestes['…'].id|default('…') }}"` | la valeur de la maquette |

Un formulaire `POST` sans jeton reçoit en plus
`<input type="hidden" name="csrf" value="{{ gestes['…'].csrf|default(csrf|default('')) }}">`.
Une valeur déjà Twig (`{{ … }}`) n'est **jamais** réécrite : un fournisseur qui a branché un geste à la
main garde la main. La carte `gestes` est passée par `Ged\Ui\Maquette\Ecran` en global Twig : elle est
visible aussi dans les inclusions `with … only` (`Entete`, `Rail`).

### Exemple — Journaux

Une transposition standard de la maquette Journaux dérive ces clés (les valeurs de la maquette restent
le repli) :

```twig
<button class="k-btn" data-testid="{{ gestes['journaux.exporter-csv'].testid|default('exporter-csv') }}">Exporter (CSV)</button>
<button class="k-btn" data-testid="{{ gestes['journaux.verifier-lintegrite'].testid|default('verifier-lintegrite') }}">Vérifier l’intégrité</button>
<a href="{{ gestes['journaux.ouvrir-le-document'].href|default('Fiche.dc.html') }}"
   data-testid="{{ gestes['journaux.ouvrir-le-document'].testid|default('ouvrir-le-document') }}">Ouvrir le document</a>
```

Un fournisseur qui veut activer ces gestes rend la carte correspondante à côté de ses données :

```php
return [
    // … lignes, detail, onglets, actions, csrf, … (clés du contrat renderVals())
    'gestes' => [
        'journaux.exporter-csv' => ['testid' => 'journaux-exporter'],
        'journaux.verifier-lintegrite' => ['testid' => 'journaux-verifier'],
        'journaux.ouvrir-le-document' => ['href' => $lienDocument, 'testid' => 'journal-lien-document'],
    ],
];
```

Le gabarit Journaux **livré** dans le dépôt est déjà branché à la main sur ses routes réelles
(`export_url`, formulaire CSRF `POST /journaux/verifier`, `onglets`, filtre `GET /journaux`) : il ne
dépend donc pas de la carte `gestes` pour fonctionner, et une transposition complète ne doit pas
l'écraser. Il accepte seulement la surcharge du `data-testid` de son lien d'export
(`journaux.exporter-csv`), utilisée par un habillage d'écran. La carte complète sert aux écrans dont
le gabarit est encore le produit brut du transposeur (tous les autres, cf. test
`MaquetteSocleBasculeTest::testLesPagesSansFournisseurExposentLeursGestesAuFuturFournisseur`).
L'en-tête commun suit la même convention : `entete.recherche-globale` (`action`, `method`,
`champs.q`, `testid`) et `entete.nouveau` (`href`).

Un fournisseur qui ne rend pas `gestes` (mesure, ancien écran) affiche la maquette telle quelle : aucun
écran ne dépend de la présence de la carte.

## Actions de la maquette (contrat.json)

Les inclusions Entete/Rail sont branchées sur `Contexte` ; les boutons de Journaux et Corbeille portent
leur route réelle :

| Écran | Élément | Route / requête |
|---|---|---|
| Journaux | Exporter (CSV) | `GET /journaux/export.csv?<filtres>` |
| Journaux | Vérifier l’intégrité | `POST /journaux/verifier` (CSRF, redirection `?integrite=`) |
| Journaux | Filtres (période, personne, action, lignes, recherche) | `GET /journaux` |
| Journaux | Ouvrir le document (volet) | `GET /documents/<id>` |
| Corbeille | Restaurer (sélection) | `POST /corbeille/<id>/restaurer` (une requête par ligne cochée) |
| Corbeille | Purger… (administrateur) | `POST /corbeille/<id>/purger` (confirmation + CSRF) |
| ATraiter | Filtres, pièces de la file | `GET /a-traiter?filtre=…` / `GET /a-traiter?doc=<id>` |
| ATraiter | Valider et suivant | `POST /a-traiter/<id>/valider` (CSRF, formulaire réel) |
| ATraiter | Valider la sélection | `POST /a-traiter/valider-lot` (une case par pièce) |
| ATraiter | Passer / Éditer les pages | `GET /a-traiter?doc=<id>` / `GET /a-traiter?doc=<id>&edition=1` (ancien écran, visionneuse) |
| ATraiter | Mes imports / Règles / Déposer | `/imports` · `/metadonnees?onglet=regles-classement` · `/deposer` |
| BilanImport | Vérifier les N | `GET /a-traiter?import=<id>` |
| BilanImport | Pièce à vérifier / pièce classée | `GET /a-traiter?import=<id>&doc=<id>` / `GET /documents/<id>` |
| BilanImport | Voir l’original / Importer quand même / Ignorer | `GET /documents/<id>` / `POST /imports/<id>/doublon` (CSRF) |
| BilanImport | Fermer / Mes imports | `GET /imports` |
| Main | Dossier, arbre, vignettes, tailles, onglets, sélection | `GET /documents?dossier=<chemin>&doc=<id>&sel=<ids>&affichage=<liste\|vignettes>&taille=<S\|M\|L>&tab=<onglet>` |
| Main | Ouvrir / Télécharger / menu de ligne | `GET /documents/<id>`, `GET /documents/<id>/fichier`, actions de ligne du JS |
| Conflit | Fusionner dans Word | `GET /documents/<id>/conflit/<jeton>/comparaison` |
| Conflit | Déposer / Garder / Demander | `POST /documents/<id>/conflit/<jeton>` (CSRF, champ `decision`) |
| Conflit | Télécharger une copie | `GET /documents/<id>/conflit/<jeton>/copie?cote=<mine\|autre\|base>` |
| Pieces | Planche de référence | `GET /documents?ecran=pieces&ids=<ids>` (composant `Piece`, droit `documents:lire`) |
| Fiche | Onglets Propriétés/Versions/Accès/Activité/Liens | `GET /documents/<id>?onglet=<libellé>` (geste JS) |
| Fiche | Télécharger | `GET /documents/<id>/fichier` |
| Fiche | Ouvrir dans Word | `kdocs://ouvrir/<id>` (lien fourni quand le compte peut modifier et que le format est éditable) |
| Fiche | Favori | `POST /documents/<id>/favori` (CSRF) |
| Fiche | Déplacer vers / Lancer un workflow | `GET /explorateur?doc=<id>` / `GET /workflows` |
| Recherche | Entrée dans la barre | `GET /recherche?q=<terme>` (filtre Type conservé) |
| Recherche | Titre d’un résultat | `GET /documents/<id>` (mapping titre → id fourni par le serveur) |
| Partages | Onglets Avec moi / Par moi / Liens publics | `GET /partages-avec-moi?onglet=avec-moi|par-moi|liens-publics` (geste JS) |
| Partages | Nom d’une ligne | `GET /documents/<id>` (mapping titre → id fourni par le serveur) |
| Metadonnees | Exporter / Importer | `POST /metadonnees/definition` (action=exporter\|importer, CSRF) |
| Metadonnees | Onglets Listes / Étiquettes / Règles | `GET /metadonnees?onglet=listes\|etiquettes\|regles` (ancien écran) |
| Metadonnees | Choisir / renommer / désactiver un type | `GET /metadonnees?type=<id>`, `POST /metadonnees/type` (action=renommer\|desactiver ; `origine=maquette` → retour `?onglet=types&type=<id>`) |
| Metadonnees | Ajouter un champ | `GET /metadonnees?classique=1&onglet=types&type=<id>` (modale de l'ancien écran) |
| Personnes | Onglets Personnes / Groupes / Rôles / Matrice | `GET /administration/comptes`, `/administration/groupes`, `/administration/roles`, `/administration/comptes?onglet=matrice` |
| Personnes | Inviter / Modifier / Réinitialiser / Enregistrer / + Ajouter / Annuler | `GET /administration/comptes?classique=1` (volet et formulaires) |
| Personnes | Désactiver la ligne cochée | `POST /administration/comptes` (action=basculer, id, actif, CSRF) |
| DepotSurveille | Suspendre / Reprendre | `POST /depot-fileserver/veille` (action=suspendre\|reprendre, CSRF) |
| DepotSurveille | Enregistrer la source / Tester maintenant | `GET /depot-fileserver?classique=1&source=<id>` (formulaire réel), `POST /depot-fileserver/scanner` (confirmation=1) |
| DepotSurveille | Relever / Vérifier la garantie / Exporter | `POST /depot-fileserver/scanner\|verifier\|exporter` (confirmation=1), ou `?classique=1` |
| Workflows | Approuver / Refuser une tâche | `POST /workflows/transitions` (document_id, vers, CSRF) |
| Workflows | Nouveau circuit / Éditeur / Catalogue / Administration | `GET /workflows?classique=1` et ses liens réels |
| Entete | Rechercher | champ `q` (raccourci Ctrl+K) |
| Rail | Toutes les entrées | routes réelles de `Ged\Ui\Rail` (`menu-<id>`) |

## Données réelles et gabarits générés (lot v5-brancher-fiche, passe 3)

Les pages transposées étant générées, elles ne sont pas retouchées à la main. Le contrat
`renderVals()` reste inchangé ; les valeurs qui n'y figurent pas (en-tête, champs de l'onglet
Propriétés, liens et notes, aperçu) sont exposées **hors contrat** par le fournisseur et posées par
le script de l'écran sur les éléments visibles.

- **Fiche** : `FournisseurFiche::meta` porte le titre, le type, la date suisse, l'émetteur, le
  montant, l'échéance, les étiquettes, le dossier, le fichier (taille + aperçu PDF), le n° d'archive,
  l'empreinte, le nombre de pages, le statut, l'extraction, les liens et les notes réels. Le script
  `fiche-maquette.js` remplace le titre, le fil d'Ariane, les pastilles « Validé / Extrait… », les
  champs Propriétés, les paires Dossier/Fichier/Archive/Empreinte et l'onglet « Liens et notes ».
  La zone d'aperçu charge la **miniature réelle** (`/documents/<id>/miniature`) quand elle existe
  (fait constaté côté serveur, aucun 404), sinon elle nomme l'absence.
- **Recherche** : la barre, le compteur, les puces actives, les lignes et l'état vide/aide sont
  alimentés par `data-maquette-recherche` / `data-maquette-liens`. L'état vide et l'aide sont
  déplacés DANS la zone des résultats (jamais au-dessus de l'en-tête). Le volet de droite nomme le
  premier résultat réel et affiche sa miniature quand elle existe.
- **Partages** : les libellés d'onglets et la barre sont corrigés par le script à partir de
  `data-maquette-partages` ; chaque ligne porte son menu « … » et ses actions réelles.

Reste une correction de fond : ajouter ces clés à la maquette source puis régénérer (transposeur),
pour que les gabarits n'aient plus besoin du script de substitution. En attendant, `?vue=classique`
garde toutes les fonctions avancées accessibles sur les trois écrans.

### Passe 4 — états vides dans la composition (05.12.2026)

- **Partages** : le marqueur `partages-vide`, rendu avant le gabarit pour les parcours, est déplacé
  DANS la liste (conteneur de défilement du gabarit) au lieu d'être démasqué en haut du `<body>`.
- **Recherche** : `recherche-vide` et `recherche-aide` sont insérés en TÊTE de la liste des
  résultats (une recherche vide peut rendre tout le fonds), donc visibles sans défilement.
- **Fiche** : le badge d'extraction vient de `Ged\Fiche\Extraction` et l'activité nomme aussi
  `Ged\Fiche\Verrou` ; un test PHPUnit fixe l'oracle de ces deux sources.

### Passe 5 — onglet et entête de colonne de Partages (05.12.2026)

- **Partages** : `?onglet=par-moi` et `?onglet=liens-publics` rendent la bonne source ; le script
  lit `meta.onglet` et déplace le style actif du gabarit (gras + soulignement) sur l'onglet réel,
  avec `aria-selected`. Les autres onglets sont remis à l'état inactif.
- **Partages** : dans « Par moi », la troisième colonne porte le destinataire ; elle s'appelle
  « Partagé avec » au lieu de l'en-tête statique « Partagé par ». Correction de fond à porter dans
  la maquette source, qui ne modélise qu'un seul en-tête pour les trois onglets.

## Passe 6 — derniers écrans (v5-brancher-reste, 05.12.2026)

Sept écrans absents du Registre sont désormais branchés. Les cinq écrans de la
maquette gardent leur gabarit transposé ; les deux écrans d'application sans
source de maquette (`MatricePermissions`, `SourcesDistantes`) sont composés avec
le MÊME cadre (Entete/Rail), sans recopie de HTML de maquette.

| Écran | Fournisseur | Route | Gestes réels |
|---|---|---|---|
| **Instantanes** | `FournisseurInstantanes` | `/instantanes` | onglets `?onglet=`, filtres d'action/source, `POST /instantanes/prendre`, `POST /instantanes/restaurer` (CSRF), `GET /instantanes/rapport.csv` |
| **Archives** | `FournisseurArchives` | `/archives` | onglets `?onglet=documents\|echeances\|paquets`, recherche `?n=`, `POST /archives/verifier` (CSRF), ouverture `/documents/<id>` |
| **Application** | `FournisseurApplication` | `/application` | cartes d'état et tâches réelles ; « Lancer » sur la route du secteur ; autres sections sur `?classique=1` |
| **Reglages** | `FournisseurReglages` | `/reglages` | profil, affichage, notifications et absence réels ; `POST /reglages` (CSRF, une section par requête), `POST /deconnexion` ; sécurité sur `?classique=1` |
| **Concepteur** | `FournisseurConcepteur` | `/workflows/circuits/<id>/editeur` | nom, gabarit, étapes et règles réels ; publier/tester/supprimer restent dans l'éditeur complet `?classique=1` |
| **MatricePermissions** | `FournisseurMatricePermissions` | `/administration/matrice` | page validée de Personnes, onglet matrice actif ; rôles et permissions réels, lecture seule |
| **SourcesDistantes** | `FournisseurSourcesDistantes` | `/sources-distantes` | lecture seule par défaut ; Connecter/OAuth, synchroniser, tranche, rapatrier, envoyer, cache : POST CSRF existants ; aucun jeton affiché |

- `_meta` (hors contrat) porte les routes, le détail sélectionné et les
  préférences ; le JS de chaque écran le relit dans `#ged-maquette-valeurs`.
  Aucune valeur de la maquette n'est conservée comme réelle.
- `Ecran::inclusions()` fournit un cadre commun de repli aux pages qui n'ont
  pas d'entrée dans `contrat.json` (`MatricePermissions`, `SourcesDistantes`).
- `?classique=1` reste le filet de toutes les fonctions avancées (Instantanes,
  Application, Reglages, Concepteur, Archives). Pour Instantanes, le repli a été
  ajouté à la relance de la porte d'acceptation : la route par défaut rend le
  gabarit transposé, `?classique=1` rend l'écran complet réel (pastilles,
  onglets, rétention, planification, audit, restauration).
- Concepteur : un essai à blanc (`?essai=`) rend l'éditeur classique, seul à
  porter le chemin calculé et la mention « zéro écriture » ; sans essai, le
  gabarit transposé reste la réponse par défaut.
- Mesure `ecart-maquette` (zones entete/rail/corps/volet) : Instantanes 91,2 /
  94,3 / 86,5 / 86,0 ; Archives 88,2 / 94,3 / 88,8 / 89,4 ; Application 91,1 /
  94,3 / 92,2 / 91,9 ; Reglages 88,2 / 92,0 / 92,6 / 97,3 ; Concepteur 88,2 /
  94,6 / 89,5 / 86,0 (référence locale découpée de `captures/Concepteur.png`
  à l'en-tête bleu, y = 88 : `reference-1600/Concepteur.png` est absent).
- `verifier-ecrans.mjs` : **0 écart** sur les sept routes (R1–R13).
- Sources distantes : `sansSecret()` retire récursivement toute clé
  `jeton/token/secret/authorization/bearer/password` avant le rendu ; un test
  vérifie qu'un jeton OAuth connu n'apparaît ni dans le JSON ni dans le HTML.

### Passe 7 — Appareils reliés (v5-ecran-appareils, 07.12.2026)

Dernier écran de `tools/ui/maquettes.json` absent du Registre. Sa page n'a pas de
`renderVals()` : c'est une page COMPOSÉE avec le cadre commun, comme
`MatricePermissions` et `SourcesDistantes`.

- **Fournisseur** `Ged\Ui\Maquette\FournisseurAppareilsRelies` : appareils
  `kdocs` réels (`AgentPoste`), paquet de l'agent réellement publié (ou `null`
  nommé), code d'appairage de la session (`CodeAppairage`, affiché une fois),
  commande d'installation, jeton CSRF, gestes (installer, créer un code,
  révoquer). Aucun jeton d'appareil n'est lu ni affiché.
- **Route** : `EcranAppareils::afficher()` appelle `Bascule::repondre(...,
  'AppareilsRelies', $config)` AVANT de construire l'ancien écran ; sans
  gabarit (ou sur mobile), l'ancien écran reste la réponse.
- **Gabarit** `templates/maquette/pages/AppareilsRelies.twig` : Entete + Rail
  communs, `.page`, `.actions` (un seul primaire « Installer l'agent »),
  cartes, liste `table.table` et menu « … » Bootstrap pour la révocation.
  Aucun style en ligne, aucune couleur nouvelle ; les métriques de cadre sont
  dans le bloc localisé de `fluent-ged.css`.
- **Mesure** : `verifier-ecrans.mjs` **0 écart** à 1440 et 1280 px (R1–R13).
  `ecart-maquette` : en-tête 88,0 / rail 89,5 / corps 91,8 / volet 95,7 % avec
  une **référence locale** découpée de `captures/Reglages.png` à y = 88 (la
  capture `AppareilsRelies.png` n'est pas présente dans `~/maquettes-kged` sur
  M4 ; la page reprend le cadre validé de Réglages). Le rendu de mesure des
  pages composées charge désormais les feuilles du framework
  (`tools/ui/rendre-maquette.php`) : sans elles, le gabarit était mesuré sans
  mise en page.
- `templates/maquette/valeurs/AppareilsRelies.json` est une **fixture de
  mesure** produite à partir des valeurs réelles du fournisseur (aucune route
  ne la lit, aucune valeur inventée) ; elle rend `ecart-maquette` rejouable.

## Régénérer

```bash
# Transposition complète, ou ciblée sur les composants retouchés
python tools/ui/transposer.py C:/maquettes-kged/sources templates/maquette
python tools/ui/transposer.py C:/maquettes-kged/sources templates/maquette --ecrans Entete,Rail,Main
node tools/ui/maquette-valeurs.mjs templates/maquette templates/maquette/valeurs
php tools/ui/rendre-maquette.php Journaux var/maquette/Journaux.html
node tools/ui/ecart-maquette.mjs --ecrans Journaux,Corbeille,Main --captures var/maquette
```

Le lot v5-socle-bascule a régénéré `composants/Entete.twig`, `composants/Rail.twig`, `pages/Main.twig`
et toutes les pages **non branchées** (16 écrans : Accueil, ATraiter, Application, Archives,
BilanImport, Concepteur, DepotSurveille, Fiche, Instantanes, Metadonnees, MonEspace, Partages,
Personnes, Recherche, Reglages, Workflows) pour qu'elles exposent leurs gestes au futur fournisseur.
Les gabarits déjà branchés à la main (`Journaux`, `Corbeille`, `Main`, `Conflit`, `Pieces`) restent
inchangés. Sur cette machine les sources hors dépôt sont la maquette d'origine : une transposition
complète réécrit les gestes au gabarit standard, il faut donc relire le diff avant de copier un écran
déjà paramétré (la convention « Gestes » est additive, jamais une régression fonctionnelle).
Régénération ciblée du reste sans toucher aux cinq écrans branchés :

```bash
python tools/ui/transposer.py C:/maquettes-kged/sources templates/maquette \
  --ecrans ATraiter,Accueil,Application,Archives,BilanImport,Concepteur,DepotSurveille,Fiche,Instantanes,Metadonnees,MonEspace,Partages,Personnes,Recherche,Reglages,Workflows
```
