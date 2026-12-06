# LOT v5-zero-maquette-2 — plus aucune valeur de maquette sur un écran réel

Date : 06.12.2026 — trigramme OPO.

## Constat de départ (rc2_261205_2223)

Quatre valeurs non branchées étaient visibles sur une instance alimentée par des données réelles :

1. **Personnes** : le volet du seul compte affichait « MB », « Marie B. », « marie.b@exemple.ch »,
   les groupes « Comptabilité » / « Direction », « Double authentification active · dernière connexion
   aujourd’hui 08:12 » et des accès « 2026 › Facture / 2026 › Contrat ».
2. **Instantanés** : « Windows Server 2022 · NTFS détecté », « Clichés du volume (VSS) actifs · toutes
   les heures », « Instantanés (168) », « 23 changements · 4 suppressions », une période figée au
   03.12.2026 18:00, « Restaurer la sélection (2) », et un volet « Plan atelier rez.pdf / Luc R. ».
3. **Documents** : la colonne statut affichait les codes bruts `a_controler` et `valide`.
4. **Documents** : la colonne titre affichait « n° Releve_de_compte… », c’est-à-dire le nom de fichier
   préfixé « n° », au lieu du titre réel.

## Ce qui a été fait

### 1. Un extracteur commun : `Ged\Ui\Maquette\TextesMaquette`

`TextesMaquette::duGabarit()` lit les gabarits générés de `templates/maquette/pages/*.twig` et extrait
les fragments qui ressemblent à une **donnée** : date, heure, montant, compteur, adresse électronique,
extension de fichier, chemin, nom propre avec initiale (`Marie B.`), état système (`Windows`, `NTFS`,
`VSS`, `Double authentification`, `Veille active`), séparateurs de données (`·`, `›`, `✕`). Les
libellés d’interface et les phrases d’explication sont exclus.

La même extraction sert :

- au **garde-fou de rendu** `Ecran::sansDonneesDeMaquette()` : une chaîne extraite qui ne vient pas
  d’une valeur réelle est remplacée par `—` (ou `non configuré` pour un état système) ;
- à l’**oracle transversal** `MaquetteZeroFacticeTest::testAucuneValeurFigeeDesGabaritsNeResteAffichee()`.

Aucune liste de chaînes n’est recopiée dans le test.

### 2. Les zones structurantes sont rendues avec les valeurs réelles (avant le garde-fou)

`Ecran::appliquerDonneesReelles()` remplace localement les blocs que le transposeur avait figés. Aucun
gabarit généré n’est retouché à la main ; les partiels sont dans `templates/maquette/partiels/`.

| Écran | Valeurs retirées / traitées | Source réelle |
|---|---|---|
| **Personnes** | `MB`, `Marie B.`, `marie.b@exemple.ch`, `Comptabilité ✕`, `Direction ✕`, `Double authentification active … 08:12`, `2026 › Facture`, `2026 › Contrat`, rôle figé | `_meta.detail` : compte sélectionné (`?compte=` ou premier), initiales, nom, courriel, groupes, rôle, état TOTP lu dans `securite_totp`, dernière connexion lue dans le journal d’audit, accès ACL lus dans `securite_dossiers_droits`. Sans groupe / sans ACL / sans TOTP : `non configuré` |
| **Instantanés** | `Windows Server 2022 · NTFS détecté`, `Clichés du volume (VSS) actifs · toutes les heures`, `Surveillance du disque active`, `Audit « qui » actif`, `Instantanés (168)`, `23 changements · 4 suppressions`, `du 03.12.2026 18:00 à maintenant`, `Restaurer la sélection (2)`, `Restaurer tout le dossier au 03.12 18:00`, chips `Supprimé ✕`, volet `Plan atelier rez.pdf`, `Luc R.`, `PC-ATELIER`, `2,4 Mo · 3 versions`, `04.12.2026 09:14:07`, `Atelier › Plans` | `_meta.pastilles` de `Ged\Instantanes\Plateforme` (OS, FS, instantané, surveillance, audit), `_meta.onglets` + `instantanes_nombre`, `_meta.periode`, `_meta.resume`, `_meta.selection_nombre`, `_meta.evenement` et `_meta.copies` réels ; volet partiel `instantanes-volet.twig` |
| **Documents (Main)** | codes `a_controler`, `valide`, `brouillon`, `classe_auto` ; `n° <nom_de_fichier>` | `Libelles::statut()` ; `num` = numéro réel uniquement, sinon le préfixe « n° » est supprimé et le titre reste seul |
| **Réglages** | initiales `OP`, `Double authentification : activée`, `Ce navigateur · Windows`, `Téléphone · hier 19:02`, `Marie B.` | `_meta.initiales`, `_meta.totp_actif` lu via `Ged\Securite\Totp`, appareil/session non lisibles → `non configuré`, délégué réel ou vide |
| **Dépôt surveillé** | `Source « Scanner bureau »`, `depot@k-ged.local`, `dernier passage il y a 40 s` | `_meta.source` (nom, chemin, dernier passage réels), `_meta.adresse_depot` réelle ou `non configuré`, état de veille réel ; le texte garde « Veille active / suspendue » pour que le script de l’écran continue de le retrouver |
| **Accueil** | `Bonjour Olivier`, `Vendredi 4 décembre · 12 documents à classer, 3 tâches de workflow` | `meta.prenom`, `meta.date`, `meta.resume` |
| **Archives** | `Documents archivés (1 204)`, `Échéances de conservation (9)`, `Paquets exportés (3)`, valeur d’exemple `ARC-2026-00`, volet `Facture n° 3920 — fournitures`, `ARC-2026-00412`, `PDF/A-2b validé`, `SHA-256 3c9e…a1f0`, `Pièce comptable · 10 ans`, `31.12.2036` | `_meta.documents`, `_meta.echeances`, `_meta.paquets`, `_meta.recherche`, `_meta.selection` ; volet partiel `archives-volet.twig` |
| **Fiche** | `Contrat de maintenance informatique 2027`, `2026 › Contrat`, `Contrat_maintenance_2027.docx · 88 Ko · aperçu PDF généré`, `ARC-2026-00412`, `vérifiée ce matin`, `Extrait par vous jusqu’à 17:00`, `Page 1 / 6`, liens et notes figés | titre, dossier lisible, fichier, ASN, empreinte, extraction, nombre de pages réels ; une valeur absente est `—` |
| **Workflows** | `Mes tâches (3)`, `Suivis par moi (5)`, `Circuits (4)`, `Facture n° 4471 — matériel réseau`, `Circuit « Factures fournisseurs »` | compteurs réels de `taches` et `circuits` ; « Suivis par moi » sans compteur inventé ; les autres valeurs figées passent au garde-fou |
| **Métadonnées** | `Types de document (12)`, `Listes de valeurs (6)`, `Étiquettes (24)` | nombre réel de types ; listes et étiquettes sans compteur inventé |
| **Partages** | `Avec moi (6)`, `Par moi (4)`, `Liens publics (2)` | `_meta.compteurs` du fournisseur |
| **Les autres écrans branchés** (À traiter, BilanImport, Concepteur, Corbeille, Journaux, Recherche, SourcesDistantes, etc.) | chaînes d’exemple extraites automatiquement (`Condition · émetteur`, `Doublon (1)`, `Olivier P.`, `Groupe Comptabilité · 2 j`, `Facture n° 4471…`, `23 résultats · 0,08 s`, etc.) | neutralisées par le garde-fou quand le fournisseur ne les fournit pas : `—` ou `non configuré` |

### 3. Table unique des statuts

`Ged\Ui\Libelles::STATUTS` et `Libelles::statut()` sont la seule source des libellés de statut du fonds :

- `a_controler` → **À contrôler** ;
- `a_valider` → **À valider** ;
- `valide` → **Validé** ;
- `recu` → **Reçu**, `decoupe` → **Découpe en cours**, `pret` → **Prêt**, etc.

`FournisseurMain` ne transmet plus le code brut dans la pastille. En complément,
`Ecran::neutraliserCodesStatut()` remplace un code qui occupe **tout un nœud texte** ; il ne fait
volontairement pas de remplacement de sous-chaîne, qui corromprait la prose française
(« Aucune archive sélectionnée » ne devient plus « Aucune Archivé sélectionnée »).

### 4. Oracle transversal

`tests/php/Ui/MaquetteZeroFacticeTest.php` contient désormais :

- `testAucuneValeurFigeeDesGabaritsNeResteAffichee()` : pour chaque écran du Registre, extrait les
  chaînes de `donnees/*.js` **et** de `TextesMaquette::duGabarit()`, rend l’écran avec les valeurs
  réelles de test, et échoue si une chaîne non fournie par le fournisseur reste dans le texte affiché
  ou si un code de statut avec underscore apparaît ;
- `testLesOngletsDesEcransBranchesNeMontrentPasLeCompteDeLaMaquette()` : vérifie les onglets réels de
  Workflows, Métadonnées, Partages, Archives et Instantanés et refuse les anciens compteurs
  (`Mes tâches (3)`, `Listes de valeurs (6)`, `Avec moi (6)`, `Documents archivés (1 204)`,
  `Instantanés (168)`) ainsi qu’un onglet réduit à `—` ;
- `testLesStatutsDeLaBibliothequeSontDesLibelles()` : plus aucun code brut dans la bibliothèque ;
- `testLaColonneTitreNeMontrePasUnNomDeFichierSansNumero()` : un document sans numéro n’affiche ni
  « n° » ni le nom de fichier ;
- `testLeVoletDUnePersonneMontreLeCompteReelEtNonLaMaquette()` : le volet du compte réel n’affiche
  ni `Marie B.`, ni `08:12`, ni `2026 › Facture` ; 2FA et dernière connexion sont lues ;
- `testLesPastillesInstantanesViennentDeLaPlateforme()` : pas de `Windows Server 2022`, pas de
  « toutes les heures », pas de fichier `Plan atelier rez.pdf`.

Les compteurs d’onglets « réels » sont listés une seule fois dans `TextesMaquette::ONGLETS_REELS` :
l’extraction ignore leurs anciens libellés, et l’oracle vérifie la valeur effectivement rendue.

## Vérifications

| Commande | Résultat |
|---|---|
| `php -d memory_limit=2G vendor/bin/phpstan analyse --no-progress` | **0 erreur** |
| `phpunit tests/php/Ui/MaquetteZeroFacticeTest.php` | **8 tests / 1 955 assertions, vert** |
| `phpunit --filter 'MaquetteZeroFacticeTest\|MaquetteFournisseurMainTest\|MaquetteFournisseursAdmin1Test\|MaquetteFournisseursResteTest\|MaquetteFournisseurPartagesTest\|MaquetteBranchementTest\|VisionneuseReelleTest\|MaquetteGabaritsTest\|MaquetteBasculeTest\|RecetteRc1Test\|RecetteRc2Test'` | **83 tests / 3 006 assertions, vert** |
| Tous les fichiers `tests/php/Ui/*Test.php` lancés séparément | seuls échecs : `DepotPartoutTest` (2, `rename` Windows « Accès refusé », environnement) et `PdfaEcranTest` (3 échecs PDF/A connus et tolérés) |
| `phpunit tests/php/EcransTest.php tests/php/Edition` | 84 tests ; 3 échecs `ApiEditionTest` par `rename` Windows « Accès refusé », hors périmètre |
| `php -l` sur les 9 fichiers PHP modifiés + `node --check` sur les 2 scripts UI | **OK** |
| Captures sur l’instance de test (`tools/ui/capture-page.cjs`, compte `mesure-ecrans@`) | Personnes, Instantanés, Documents, Accueil, Archives, Réglages, Dépôt surveillé, Fiche : comparées aux captures de `maquettes-kged/captures/`. Les valeurs sont désormais réelles ; la structure Fluent (en-tête unique, rail, barre d’actions, volets) est inchangée. |

### Comparaison visuelle (exigence v5)

- **Personnes** : volet = `Archive Admin / archive-admin@gedv2.test`, groupes `non configuré`,
  sécurité `Double authentification non configurée · dernière connexion 06.12.2026 12:22`,
  accès `non configuré`. Plus de MB / Marie B. / 08:12.
- **Instantanés** : pastilles `Windows · NTFS détecté`, `Clichés du volume (VSS) actifs`,
  `Surveillance du disque active (relevé comparatif, journal USN disponible)`,
  `Audit « qui » inactif — compte inconnu` (état réel), onglet `Instantanés (0)`, période
  `du 06.12.2026 à maintenant`, résumé `4 352 changements · 0 suppression`, volet sur
  l’événement sélectionné et ses copies réelles.
- **Documents** : statuts `À contrôler` / `Validé` ; colonne titre = titre seul, sans `n°`.
- **Réglages** : avatar `ME`, `Double authentification : désactivée`, sessions `non configuré`.
- **Dépôt surveillé** : source `Dépôt du fonds`, `Veille active · dernier passage il y a 0 s`,
  adresse de dépôt `non configuré` (aucune adresse configurée).
- **Fiche** : titre réel `E2E facture profil …`, `Page 1 / —`, dossier/fichier/ASN/empreinte réels,
  `Extraction non configurée`.

## Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, 0 erreur (3 erreurs introduites puis corrigées :
  offset `sel` toujours présent, `array_values` sur une liste, `is_int` sur un entier déjà rétréci).
- **php-reviewer** : `declare(strict_types=1)` conservé ; aucun `catch (Throwable)` muet ajouté ;
  les erreurs de lecture (audit, TOTP, ACL) sont nommées dans le journal et l’écran affiche
  `non configuré` ; les gabarits générés ne sont pas retouchés.
- **security-reviewer** : lectures seules sur `comptes`, `securite_totp`, `securite_dossiers_droits`
  et le journal d’audit ; aucun secret TOTP n’est lu ni affiché ; aucune entrée utilisateur n’entre
  dans une requête SQL ; aucun `DELETE` ajouté dans `src/`.
- **silent-failure-hunter** : les lectures d’état échouent explicitement vers `non configuré` ;
  les avertissements d’E/S transitoires du journal d’audit sont tus mais l’absence de donnée est
  affichée, jamais une date inventée ; aucun 500 muet.
- **TDD** : oracle transversal et oracles ciblés ajoutés/étendus ; aucun test affaibli. Les deux
  tests de contrat qui listaient les clés racines acceptent désormais `_meta` (hors contrat) tout en
  vérifiant l’ordre exact des clés de `renderVals()`.

## Fichiers touchés

- `src/Ui/Libelles.php` (table unique + `statut()`)
- `src/Ui/Maquette/TextesMaquette.php` (nouveau : extraction automatique des données figées)
- `src/Ui/Maquette/Ecran.php` (garde-fou, valeurs réelles par écran, statuts, onglets)
- `src/Ui/Maquette/FournisseurMain.php` (statuts libellés, numéro optionnel)
- `src/Ui/Maquette/FournisseurPersonnes.php` (volet réel : TOTP, dernière connexion, ACL)
- `src/Ui/Maquette/FournisseurInstantanes.php` (compteurs et volet réels)
- `src/Ui/Maquette/FournisseurPartages.php` (compteurs réels)
- `src/Ui/Maquette/FournisseurDepotSurveille.php` (source et adresse réelles)
- `src/Ui/Maquette/FournisseurReglages.php` (état TOTP réel)
- `templates/maquette/partiels/{personnes,instantanes,archives}-*.twig` (nouveaux partiels)
- `public/assets/js/ui/personnes-maquette.js` (volet réalimenté par le détail réel)
- `public/assets/js/ui/instantanes-maquette.js` (puces de filtre d’action, menus préservés)
- `tests/php/Ui/MaquetteZeroFacticeTest.php`, `MaquetteFournisseursAdmin1Test.php`,
  `MaquetteFournisseurPartagesTest.php`

## Demandes / remarques hors secteur

- Le volet **Réglages** affiche encore le courriel dans « Nom affiché » et laisse « E-mail » vide :
  c’est un défaut de câblage du formulaire réel, pas une valeur de maquette. Il appartient au secteur
  Réglages / formulaire.
- Des modifications d’autres lots étaient déjà présentes dans le worktree (`src/Ui/Ecrans.php`,
  `src/Ui/Module.php`, `src/Fiche/*`, `src/Ingestion/EditionPieces.php`,
  `public/assets/css/fluent-ged.css`, `tests/e2e/*`) : elles ne sont **pas** incluses dans ce lot.
- Les 2 échecs `DepotPartoutTest` et 3 échecs `ApiEditionTest` sont des `rename` Windows
  « Accès refusé » dans `Slim\Psr7\UploadedFile` (environnement), sans rapport avec ce changement.
- Les 3 échecs `PdfaEcranTest` sont les échecs PDF/A connus et tolérés.

ETAT: fini
