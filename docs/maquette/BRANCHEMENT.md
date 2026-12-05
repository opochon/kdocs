# Branchement des 21 écrans de la maquette K-GED

> Feuille de route des lots de branchement. Source des clés : `templates/maquette/donnees/<Ecran>.js`
> (`renderVals()` de la maquette), recopiée en JSON par `node tools/ui/maquette-valeurs.mjs`.
> Les gabarits Twig sont GÉNÉRÉS par `python tools/ui/transposer.py C:/maquettes-kged/sources templates/maquette` :
> ils ne se retouchent jamais à la main ; une correction se fait dans la maquette source ou dans le transposeur.

## Règle du contrat

Un fournisseur par écran implémente `Ged\Ui\Maquette\Fournisseur` et rend **exactement** les clés de
`renderVals()`, mêmes noms et mêmes formes. La route rend le gabarit transposé dès que
`Ged\Ui\Maquette\Registre::fournisseur(<Ecran>)` existe (bascule) ; les autres gardent l'ancien gabarit.
`Ged\Ui\Maquette\Ecran` fournit `_inc` (Entete + Rail) depuis `Ged\Ui\Maquette\Contexte` : compteurs réels
« À traiter » et « Workflows », élément actif, initiales du lecteur.

## État au 05.12.2026

| Écran | Clés du contrat `renderVals()` | Fournisseur / service | État |
|---|---|---|---|
| **Accueil** | `kpi, aclasser, cur, noop, taches, recents, activite` | `Ged\Ui\TableauDeBord` + `Ged\Ui\Widgets` | fournisseur préparé (`FournisseurAccueil`), non activé : routes/actions/textes figés du gabarit à corriger hors périmètre ; voir `docs/rapports/v5-brancher-accueil.md` |
| **ATraiter** | `filtres, docs, cur, resume, bilan_*, csrf, lot_url, lot_valide, lot_refus, selection_nombre, types, import` | `Ged\Ui\ATraiter` (bilan, file, proposition du Classeur) | **BRANCHÉ** (`FournisseurATraiter`) |
| **Application** | `secs, sEtat, sAutre, cur, etat, taches` | `Ged\Ui\Application` (État et version, configuration, appairages) | à créer |
| **Archives** | `arch` | `Ged\Archivage\EcranArchives` + `Ged\Archivage\Retention` | à créer |
| **BilanImport** | `fond, kpi, verif, ok, annee, resume, import_id, csrf, verif_nombre, ok_nombre, doublon_nombre, verifier_url, fermer_url, bilan_url, doublon, message, erreur, recents` | `Ged\Ingestion\Imports` + `Ged\Ui\EcranImports` | **BRANCHÉ** (`FournisseurBilanImport`) |
| **Concepteur** | *(aucune clé : écran statique de maquette)* | `Ged\Classement\Concepteur` n'existe pas encore ; fournisseur vide acceptable | à créer (vide) |
| **Conflit** | `fil, bandeau, autre, mien, base_version, actions, etat, note, telechargements, demande_envoyee, succes` | `Ged\Fiche\Extraction` (deux versions, changements, quatre issues) + `Ged\Socle\DepotFichiers` | **BRANCHÉ** (`FournisseurConflit`) ; `mots` = `{texte, del, ins, egal}` (contrat resynchronisé le 05.12) |
| **Corbeille** | `items, total, taille, selection_nombre, selection_texte, restaurer_desactive, message, indisponible, vide, csrf` | `Ged\Ui\Corbeille` (fonds réel) + `Ged\Socle\DepotFichiers` (restaurer/purger) | **BRANCHÉ** (`FournisseurCorbeille`) |
| **DepotSurveille** | `kpis, sources, recus` | `Ged\DepotFileserver\EcranDepot` + `EtatVeille` + `Sources` | à créer |
| **Fiche** | `tabs, tProps, tVersions, tAcces, tActivite, tLiens, versions, acces, activite` | `Ged\Ui\Document` + `Ged\Fiche\Historique` + `Ged\Explorateur\Fiche` + `Ged\Fiche\Verrou` / `Extraction` | **BRANCHÉ** (`FournisseurFiche`) |
| **Instantanes** | `ticks, ev` | `Ged\Instantanes\EcranInstantanes` | à créer |
| **Journaux** | `lignes, detail, onglets, actions, utilisateurs, periodes, par_page, onglet, q, resume, verifiees, integrite_ok, integrite_ecarts, erreur, vide, csrf, export_url` | `Ged\Ui\Journaux` (journal d'audit NDJSON, lecture seule) | **BRANCHÉ** (`FournisseurJournaux`) |
| **Main** | `navW, detW, menu, tree, rows, cols, tabs, isTuiles, isListe, tileW, apercus, icones, btnListe, btnTuiles, voirListe, voirTuiles, tailles, noSel, hasSel, selCount, showDetails, infoBtnStyle, cur, pieceEch, detEch, barStyle, tabApercu, tabProps, tabAcces, tabVersions, props, acces, versions, clearSel, toggleDetails, dragNav, dragDet, moveDrag, endDrag` | `Ged\Explorateur\Liste`, `Arbre`, `Acces`, `Ged\Ui\Document`, `Ged\Ui\Rail` | **BRANCHÉ** (`FournisseurMain`) ; `/explorateur` garde l’ancien écran ; `ecran-documents` et `menu` rendus côté serveur |
| **Metadonnees** | `types, cur, champs` | `Ged\Socle\EcranMetadonnees` + `Nomenclature` + `Champs` | à créer |
| **MonEspace** | `favoris, vues, recents` | `Ged\EspacePartage\EspacePerso` + `Ged\Socle\Vues` | fournisseur préparé (`FournisseurMonEspace`), non activé : routes/actions du gabarit à corriger hors périmètre ; voir `docs/rapports/v5-brancher-accueil.md` |
| **Partages** | `rows` | `Ged\EspacePartage\Partages` + `PartageCourriel` + `Ged\Socle\Collaboration` | **BRANCHÉ** (`FournisseurPartages`) |
| **Personnes** | `tabs, tComptes, tMatrice, comptes, matrice` | `Ged\Permissions\Ecran` + `Ged\Securite\Droits` | à créer |
| **Pieces** | `p` | `Ged\Ui\Document` (vignettes de pièces, composant `Piece`) | **BRANCHÉ** (`FournisseurPieces`, `/documents?ecran=pieces`) ; échelle du composant `Piece` = `0.668235` (source) |
| **Recherche** | `res` | `Ged\Recherche\Ecran` + `Service` + `Pertinence` | **BRANCHÉ** (`FournisseurRecherche`) |
| **Reglages** | *(aucune clé : écran statique de maquette)* | `Ged\Ui\Reglages` (sections et préférences) | à créer (vide) |
| **Workflows** | `taches, circuits, suivi` | `Ged\Workflows\Ecran` + `Circuits` + `Executions` | à créer |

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
| Entete | Rechercher | champ `q` (raccourci Ctrl+K) |
| Rail | Toutes les entrées | routes réelles de `Ged\Ui\Rail` (`menu-<id>`) |

## Limites connues des gabarits générés (lot v5-brancher-fiche)

Les pages transposées étant générées, elles ne sont pas retouchées à la main. Trois valeurs restent
donc figées dans `pages/Fiche.twig` faute de clé dans `renderVals()` : le titre de l'en-tête, le
badge « Validé / v3 / Extrait… » et les champs de l'onglet Propriétés (Titre, Type, Date, Émetteur,
Montant, Échéance, Étiquettes, Dossier, Fichier, N° d'archive, Empreinte). Le fournisseur alimente
déjà les onglets Versions, Accès et Activité, ainsi que les liens de la barre de commandes. Une
correction propre demande d'ajouter ces clés à la maquette source puis de régénérer (transposeur),
pas de modifier `templates/maquette/`.

## Régénérer

```bash
python tools/ui/transposer.py C:/maquettes-kged/sources templates/maquette
node tools/ui/maquette-valeurs.mjs templates/maquette templates/maquette/valeurs
php tools/ui/rendre-maquette.php Journaux var/maquette/Journaux.html
node tools/ui/ecart-maquette.mjs --ecrans Journaux,Corbeille --captures var/maquette
```
