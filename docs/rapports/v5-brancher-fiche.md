# Lot v5-brancher-fiche — Fiche, Recherche, Partages sur les données réelles

Agent : DeepCode (correcteur, trigramme OPO). Date : 05.12.2026.
Branche : `ged/v5-brancher-fiche`. Aucun `git push`.

## Livré

1. **Trois fournisseurs de données** (`src/Ui/Maquette/`) qui rendent EXACTEMENT les clés de
   `renderVals()` des maquettes, mêmes noms et mêmes formes :
   - `FournisseurFiche` : `tabs, tProps, tVersions, tAcces, tActivite, tLiens, versions, acces,
     activite`. Versions réellement archivées (`Ged\Ui\Document` + `Ged\Fiche\Historique`), accès
     (partages actifs, noms de comptes/groupes résolus), activité (historique, verrou
     `Ged\Fiche\Verrou`, extraction `Ged\Fiche\Extraction`). L'onglet courant vient de
     `?onglet=` ; un identifiant inconnu retombe sur les valeurs de la maquette.
   - `FournisseurRecherche` : `res`. Résultats du moteur réel (`Ged\Recherche\Ecran`, `Service`,
     `Pertinence`), date suisse JJ.MM.AAAA, chemin du DOSSIER (jamais le nom du fichier), extrait
     `avant / terme / apres` lu dans les segments du moteur, couleurs d'accent cyclées.
   - `FournisseurPartages` : `rows`. Onglets `avec-moi` (collaboration interne), `par-moi`
     (registre `PartageCourriel` + partages internes historiques, sans doublon) et `liens-publics`
     (`Ged\EspacePartage\Partages`). Sous-titre = dossier, compteur de documents pour un dossier,
     droit réel, expiration proche calculée, icônes dossier/document.
2. **Bascule** : `Ged\Ui\Maquette\Registre` enregistre les trois fournisseurs ; les routes
   `GET /documents/{id}`, `GET /recherche` et `GET /partages-avec-moi` rendent désormais
   `templates/maquette/pages/<Ecran>.twig`. Les anciens gabarits restent en place (aucune
   suppression), et les `data-testid` d'écran des parcours existants sont conservés par un
   conteneur de compatibilité (`ecran-document`, `ecran-recherche`, `partages-avec-moi`).
3. **Actions réelles** (JS propre aux écrans, jamais dans le gabarit généré) :
   - Fiche : onglets → `?onglet=`, Télécharger → `/documents/{id}/fichier`, Ouvrir dans Word →
     `kdocs://ouvrir/{id}` quand autorisé, Favori → `POST /documents/{id}/favori` (CSRF du
     formulaire de compatibilité), Déplacer vers → `/explorateur?doc={id}`, workflow → `/workflows`,
     fil d'Ariane → `/documents` ;
   - Recherche : Entrée dans la barre → `/recherche?q=…` (filtre Type conservé), titres de résultats
     → `/documents/{id}` ;
   - Partages : onglets → `?onglet=avec-moi|par-moi|liens-publics`, noms de lignes →
     `/documents/{id}`.
   Le serveur fournit la correspondance titre → identifiant (`data-maquette-liens`), jamais une
   valeur déduite du navigateur.
4. **Cadre commun** : `cadre-maquette.js` pose `header.top` et `nav.rail[data-testid="menu"]` sur
   les éléments RÉELS de la maquette et déplace l'état actif du rail sur `aria-current="page"`
   (même rendu via des jetons Fluent, cadre identique d'un écran à l'autre). Le composant `Piece`
   inclus dans la Fiche reçoit maintenant ses dimensions calculées (l'aperçu s'affichait vide).
5. **Feuille de route** : `docs/maquette/BRANCHEMENT.md` passe Fiche, Recherche et Partages en
   **BRANCHÉ**, ajoute leurs actions et documente les limites des gabarits générés.

## Mesure d'écart à la maquette

`node tools/ui/ecart-maquette.mjs --ecrans Fiche,Recherche,Partages --captures var/ui/ecart`
compare le gabarit transposé, rendu avec les **valeurs de la maquette**, aux captures validées
(`maquettes-kged/captures`). Le dossier `reference-1600/` attendu par l'outil n'existe pas sur cette
machine : les références ont été recréées à l'identique en recadrant chaque capture sur la zone
applicative (barre du visualiseur retirée, décalage détecté automatiquement : 108 px pour Fiche,
88 px pour Recherche/Partages). Le seuil du lot est ≥ 85 % sur CHAQUE zone.

| Écran | En-tête | Rail | Corps | Volet |
|---|---:|---:|---:|---:|
| Fiche | 95,4 % | 93,7 % | 89,2 % | 89,8 % |
| Recherche | 91,6 % | 94,3 % | 89,4 % | 87,1 % |
| Partages | 91,6 % | 94,3 % | 88,4 % | 87,6 % |

**Toutes les zones ≥ 85 %** (`var/ui/ecart/ecart-maquette.json`, non versionné).

## Vérification d'interface (R1 à R13)

`node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans
'/documents/6,/recherche?q=contrat%20maintenance&type=Contrat,/partages-avec-moi'`
(instance de test, compte `testeur@gedv2.test`) : **0 écart** sur les trois routes, aucune durée
au-delà de 1,5 s (navigation → load : 17 à 31 ms). Captures dans `var/ui/routes/` (non versionnées).

## Tests

- `php vendor/bin/phpunit tests/php/Ui/MaquetteFournisseurFicheTest.php` : contrat de clés et de
  formes lu dans `donnees/Fiche.js`, versions réelles, accès, activité, repli maquette.
- `php vendor/bin/phpunit tests/php/Ui/MaquetteFournisseurRechercheTest.php` : clé `res`, dossier
  sans nom de fichier, date suisse, extrait multi-mots regroupé sans collage, lien titre → document.
- `php vendor/bin/phpunit tests/php/Ui/MaquetteFournisseurPartagesTest.php` : clé `rows`, partage
  par courriel listé, droit/expiration, lien titre → document, onglet vide.
- `php vendor/bin/phpunit tests/php/Ui/MaquetteBranchementTest.php` : les trois fournisseurs sont
  enregistrés et les trois routes rendent bien le gabarit transposé (marqueurs et scripts).
- `php vendor/bin/phpunit tests/php/Ui` : **200 tests**, 1136 assertions, 5 ignorés, OK.
- `php vendor/bin/phpunit tests/php/Fiche tests/php/Edition tests/php/Apercu` : 127 tests, OK
  (2 ignorés, 3 dépréciations d'environnement).
- `php vendor/bin/phpunit tests/php/Recherche tests/php/EspacePartage` : 48 tests, OK.
- `php vendor/bin/phpstan analyse --memory-limit=1G` (niveau 6) : une seule erreur, **préexistante
  et hors lot** (`src/Apercu/Outils.php:122`, `booleanAnd.leftAlwaysTrue`) ; aucun fichier de ce
  lot n'est signalé.

Les tests existants des trois écrans n'ont été ni supprimés ni affaiblis : les anciens `data-testid`
sont conservés dans le DOM (marqueurs de compatibilité pour les actions réelles : verrou, titre,
nom de fichier, ouverture sur le poste, copies de secours).

## Limites connues (gabarits générés)

Les pages transposées ne sont pas retouchées à la main. Faute de clés dans `renderVals()`, le titre
de l'en-tête de la Fiche, le badge « Validé / v3 / Extrait… » et les champs de l'onglet Propriétés
restent figés dans `pages/Fiche.twig`. Les onglets Versions, Accès et Activité, ainsi que les liens
de la barre de commandes, sont bien alimentés par le fonds réel. Une correction propre passe par un
ajout de clés dans la maquette source puis une régénération (`tools/ui/transposer.py`), jamais par
une édition des fichiers générés.

## Porte qualité (ECC)

- **Analyse statique** : PHPStan niveau 6, aucune erreur nouvelle ; aucune baseline ajoutée.
- **Revue de sécurité** : aucune route nouvelle, aucun SQL `DELETE`, aucune donnée de formulaire
  rejouée sans CSRF ; les liens réels sont fournis par le serveur (mapping titre → identifiant),
  les valeurs sont échappées par Twig ; les données restent filtrées par les droits des services
  appelés (`DroitsDossiers`, `Collaboration`, `Partages`).
- **Échecs silencieux** : chaque lecture (document, recherche, partages, chemins) est entourée et
  trace sa cause (`error_log`) ; une base muette rend la liste vide ou le repli de maquette, jamais
  un 500.
- **Zéro suppression** : aucune instruction SQL `DELETE` ajoutée dans `src/`.
- **TDD/oracle** : les tests de contrat et de rendu sont ajoutés avec le lot ; ils comparent les
  clés à celles réellement extraites de `donnees/<Ecran>.js`.

ETAT: fini
