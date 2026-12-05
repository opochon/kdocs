# Lot v5-brancher-fiche — Fiche, Recherche, Partages sur les données réelles

Agent : DeepCode (correcteur, trigramme OPO). Date : 05.12.2026.
Branche : `ged/v5-brancher-fiche`. Aucun `git push`.

## Livré (passe 1)

1. **Trois fournisseurs de données** (`src/Ui/Maquette/`) qui rendent EXACTEMENT les clés de
   `renderVals()` des maquettes, mêmes noms et mêmes formes :
   - `FournisseurFiche` : `tabs, tProps, tVersions, tAcces, tActivite, tLiens, versions, acces,
     activite` (fonds réel, verrou `Ged\Fiche\Verrou`, extraction `Ged\Fiche\Extraction`) ;
   - `FournisseurRecherche` : `res` (moteur réel `Ged\Recherche\Ecran`, dates suisses, chemin du
     dossier, extrait `avant / terme / apres`) ;
   - `FournisseurPartages` : `rows` (partages internes, registre `PartageCourriel`, liens publics).
2. **Bascule** : `Ged\Ui\Maquette\Registre` enregistre les trois fournisseurs ; les routes
   `GET /documents/{id}`, `GET /recherche`, `GET /partages-avec-moi` rendent le gabarit transposé.
3. **Actions réelles** et marqueurs de compatibilité ; `docs/maquette/BRANCHEMENT.md` passe les trois
   écrans en **BRANCHÉ**.

## Passe 2 — correctif du 05.12 (OPO)

La passe 1 laissait trois régressions mesurables : les e2e existants de Recherche et Partages ne
trouvaient plus leurs `data-testid`, plusieurs boutons du gabarit étaient inertes, et les fonctions
avancées de la Fiche (versions, notes, liens, partage, relations, verrou) n'étaient plus atteignables.
La passe 2 les corrige sans toucher aux gabarits générés.

### Recherche

- `FournisseurRecherche` expose désormais, hors contrat `res`, le terme réel, le total, la durée, les
  filtres actifs et la source « Documents semblables » (propriétés publiques, aucune clé ajoutée à
  `valeurs()`).
- `recherche-maquette.js` pose les repères sur les éléments **visibles** : barre avec le terme réel,
  compteur `recherche-compte`, ligne `resultat-<id>`, menu `menu-resultat-<id>`, état vide
  `recherche-vide`, bannière `recherche-semblables`. Le menu d'action propose Ouvrir, Télécharger,
  Versions, Déplacer et **Documents semblables** (`/recherche?semblable=<id>`). Les puces de filtre,
  le tri et « Enregistrer la recherche » (`POST /recherche/vue`) agissent sur les routes réelles.
- `?vue=classique` rend l'ancien écran complet (filtres à formulaire, tri, enregistrement de vue).

### Partages

- `FournisseurPartages` expose les compteurs réels des trois onglets, les métadonnées des lignes
  (identifiant du partage, document, destinataire, droit, statut du courriel), les partageurs et le
  jeton CSRF.
- `partages-maquette.js` remplace les compteurs figés, pose `partage-ligne-<id>` et
  `partage-document-<id>` sur les lignes visibles, et construit le menu « … » (Ouvrir, Télécharger,
  Masquer, Renvoyer, Révoquer). La barre de commandes agit sur la ligne sélectionnée, « Ajouter à Mon
  espace » poste sur `/documents/{id}/favori`, « Filtrer » recharge avec `?partageur=`. Les retours
  `renvoye` / `revoque` sont affichés.
- `?vue=classique` reste disponible.

### Fiche

- `fiche-maquette.js` remet les repères des parcours sur les éléments visibles : onglets
  (`onglet-versions`, `onglet-historique`, …), panneaux (`panneau-versions`, …), version courante
  (mise à jour depuis `data-maquette-fiche`), lignes de version (`version-ligne-<n>`,
  `telecharger-copie-conflit`).
- Toutes les commandes du gabarit ont une route réelle : Télécharger, Ouvrir dans Word, Favori,
  Déplacer, Workflow. Les gestes avancés (Partager, Nouvelle version, Réintégrer, verrou, notes,
  liens, relations, scellement) passent par le menu « … » qui ouvre la **vue classique**
  (`?vue=classique`) ; aucun bouton visible n'est muet, aucun `href="#"` ne subsiste.
- Les retours de formulaire (PRG : `version_succes`, `conflit`, `archivage_succes`, `partage_externe`,
  `favori_succes`, etc.) reviennent sur la vue classique, qui affiche le message nommé et la suite des
  gestes. Le lien de partage à usage unique n'est pas perdu.

### Tests d'oracle et infrastructure

- Les comptes réels des oracles `preparer-v2-12d.php`, `preparer-relations.php` et
  `preparer-edition-serveur.php` reçoivent désormais leur **rôle RBAC** (`affecterRole`), en plus des
  droits de dossier. Sans cela, le premier test sur une base neuve recevait « permission
  insuffisante » (le moteur par défaut est RBAC, la colonne `comptes.role` ne suffit pas).
- Les e2e des écrans ont été adaptés aux nouveaux chemins : pour les gestes avancés de la Fiche, ils
  passent par `?vue=classique` (le comportement vérifié est identique) ; pour la liste des documents,
  ils visent le dossier réel (`?dossier=edition-serveur/Documents`).

## Mesure d'écart à la maquette

`node tools/ui/ecart-maquette.mjs --ecrans Fiche,Recherche,Partages --captures var/ui/ecart`
compare le gabarit transposé, rendu avec les **valeurs de la maquette**, aux captures validées.
Le seuil du lot est ≥ 85 % sur CHAQUE zone.

| Écran | En-tête | Rail | Corps | Volet |
|---|---:|---:|---:|---:|
| Fiche | 95,4 % | 93,7 % | 89,2 % | 89,8 % |
| Recherche | 91,6 % | 94,3 % | 89,4 % | 87,1 % |
| Partages | 91,6 % | 94,3 % | 88,4 % | 87,6 % |

**Toutes les zones ≥ 85 %** (`var/ui/ecart/ecart-maquette.json`, non versionné). La passe 2 ne change
que le JS des écrans : le rendu statique mesuré est inchangé.

## Vérification d'interface (R1 à R13)

`node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans
'/documents/43,/recherche?q=contrat%20maintenance&type=Contrat,/partages-avec-moi'`
(instance de test, compte `testeur@gedv2.test`) : **0 écart** sur les trois routes, durées
navigation → load 59 / 24 / 21 ms (aucune au-delà de 1,5 s). Captures dans `var/ui/routes/`.

Contrôle dédié des trois écrans (même compte) : `a[href="#"]` visibles = 0, boutons visibles sans
mécanisme = 0, erreurs console = 0 ; les trois menus « … » s'ouvrent avec leurs actions réelles.

## Tests

- `php vendor/bin/phpunit tests/php/Ui` : **203 tests**, 1164 assertions, 5 ignorés, OK.
- `php vendor/bin/phpunit tests/php/Fiche tests/php/Edition tests/php/Apercu` : 127 tests, OK
  (2 ignorés, 3 dépréciations d'environnement).
- `php vendor/bin/phpunit tests/php/Recherche tests/php/EspacePartage` : 48 tests, OK.
- `php vendor/bin/phpstan analyse src/Ui/... --memory-limit=1G` : `[OK] No errors` sur les fichiers
  modifiés (niveau 6).
- E2E (Playwright, projet `parcours`), exécutés ensemble : **34 passed**
  (`recherche` 4, `parite-masse` 5, `maquettes` 12, `archivage` 4, `collaboration-v2-12d` 5,
  `relations` 2, `espace-perso` 2).
- `conflit-versions` : 6/7. Le 7e échoue sur l'environnement (`aperçu indisponible : LibreOffice
  absent`) ; comportement attendu hors station équipée.
- `edition-serveur` : 1/2. Le test manager passe toutes les étapes d'édition ; l'étape 4 (« la
  Bibliothèque le montre aussi ») cherche `ouvert-<id>`, marqueur qui n'est plus rendu par le nouvel
  écran Documents (hors lot).

## Limites connues (gabarits générés)

Les pages transposées ne sont pas retouchées à la main. Faute de clés dans `renderVals()`, le titre de
l'en-tête de la Fiche et les champs de l'onglet Propriétés restent figés dans `pages/Fiche.twig` (le
numéro de version est corrigé par le script). Le panneau d'aperçu de droite de Recherche reste celui
de la maquette (`renderVals()` ne fournit que `res`). Une correction propre passe par un ajout de clés
dans la maquette source puis une régénération (`tools/ui/transposer.py`).

## Écarts hors lot (demandes hors secteur)

- **Écran Documents** (lot Documents) : `templates/` contient un `a[href="#"]` masqué
  (`details-ouvrir-fiche`) et des boutons `data-cmd` / `data-vue`, ce qui fait échouer l'oracle
  transversal `actions-v2-11` sur `/bibliotheque` ; `actions-v2-12c` « un dossier filtre ses
  sous-dossiers » échoue aussi. Le marqueur `ouvert-<id>` de l'ancienne bibliothèque n'est plus rendu
  par le nouvel écran Documents (`edition-serveur`, étape 4).
- **Écran Application** : `actions-v2-11` signale un bouton visible sans mécanisme sur
  `/application`.
- **Environnement** : `conflit-versions` attend « aperçu PDF généré » ; la station n'a pas
  LibreOffice (`aperçu indisponible : LibreOffice absent`). Échec PDF/A/aperçu connu.

Ces points ne touchent aucun fichier de ce lot ; ils sont notés ici pour l'agent propriétaire.

## Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, aucune erreur sur les fichiers du lot.
- **Revue de sécurité** : aucun SQL `DELETE`, les actions de ligne (renvoyer / révoquer / favori)
  portent le jeton CSRF, les valeurs sont échappées par Twig, les liens réels sont fournis par le
  serveur (mapping titre → identifiant), les données restent filtrées par les services appelés.
- **Échecs silencieux** : chaque lecture (document, recherche, partages, chemins) est entourée et
  trace sa cause (`error_log`) ; une base muette rend la liste vide ou le repli de maquette, jamais
  un 500.
- **Zéro suppression** : aucune instruction SQL `DELETE` ajoutée dans `src/`.
- **TDD/oracle** : les tests de contrat comparent les clés à celles extraites de `donnees/<Ecran>.js` ;
  les nouveaux tests de métadonnées et de vue classique échouaient avant le correctif.

ETAT: fini
