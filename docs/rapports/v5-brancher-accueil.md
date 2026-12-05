# Lot v5-brancher-accueil

## Journal de travail — 05.12.2026

- Consignes transverses, boîtes tous/GED, BRANCHEMENT, fournisseurs Journaux/Corbeille et tests lus.
- R19 : PARTIE. Réutiliser Widgets (propositions, ACL, compteurs, workflows, activité), EspacePerso et Vues ; aucun second moteur de données.
- Cartographie déjà présente : Accueil → `/tableau-de-bord`, MonEspace → `/favoris` dans `tools/ui/maquettes.json`.
- Constat préalable : les deux gabarits générés gardent des liens `*.dc.html`, des boutons sans contrat d'action ni data-testid. Accueil contient en dur le prénom, la date et le compteur 12. Les formes des lignes ne portent aucun identifiant ni URL de document. `Ecran::scripts()` ne charge aucun JS pour ces écrans.
- Fournisseurs préparés : clés et formes actuelles, KPI de Widgets (mêmes requêtes et ACL que l'écran existant), favoris/récents d'EspacePerso, critères de Vues. Compteurs sans source (vues), confiance et échéances sans source : `—`. Identité issue de `ged.session`, session absente refusée avant toute lecture.
- Aucun enregistrement dans Registre : les gabarits ne permettent pas encore les actions. Les routes actuelles sont conservées. Aucun changement des tests e2e existants ni des fichiers générés.
- Après lecture du code des routes : `src/Ui/Module.php:677` rend directement l'ancien gabarit Accueil ; `Module::espacePerso()` fait de même pour MonEspace. Contrairement au principe annoncé dans BRANCHEMENT, l'ajout au Registre ne suffit pas : seuls Journaux et Corbeille consultent actuellement ce registre.

## Demande hors secteur

Le transposeur doit rendre variables les textes de données et les destinations/actions, avec identifiants de documents, formulaires CSRF, data-testid et états vides/erreurs. Le chargeur commun doit accepter les scripts de ces deux écrans. `src/Ui/Module.php` doit consulter le Registre sur ces deux routes. Ces trois fichiers ne sont pas autorisés par le périmètre exclusif du lot. Aucun gabarit généré corrigé à la main.

Fonctions à préserver lors de la bascule : personnalisation et réinitialisation des widgets, recherche rapide, imports, favoris, partages ; validation avec exceptions tracées (sans date/émetteur inconnu), correction, transitions réelles des workflows, création et ouverture des vues. Les formes actuelles `favoris`, `recents`, `taches`, `aclasser` ne portent aucun ID/URL consommable dans le gabarit ; ajouter des valeurs PHP seules n'active aucun de ces gestes. Le formulaire d'Accueil n'a ni action, ni name, ni CSRF ; le prénom, la date et le badge 12 sont des littéraux Twig.

## Preuves et mesures

Oracle initial : `php vendor/bin/phpunit tests/php/Ui/MaquetteFournisseursAccueilTest.php` → `Tests: 2, Assertions: 2, Errors: 2` (classes des deux fournisseurs absentes). Après implémentation et compléments : `OK (5 tests, 35 assertions)`.

Tests : extraction des clés depuis `donnees/<Ecran>.js`, égalité des KPI avec Widgets, données personnelles isolées par utilisateur, formes des favoris/récents, dates, filtres et compteur inconnu d'une vue, échappement Twig du titre, refus sans session. Ce sont des preuves sur données synthétiques : aucune preuve d'adoption sur une instance réelle.

`php vendor/bin/phpunit tests/php/Ui` → `OK (194 tests, 1106 assertions)`.

Mesure demandée :

```
node tools/ui/ecart-maquette.mjs --ecrans Accueil,MonEspace --reference F:/DATA/DEVELOPPEMENT/_hors-depot/maquettes-kged/reference-1600 --captures var/ui/v5-brancher-accueil
```

| Écran | En-tête | Rail | Corps | Volet | Porte ≥ 85 % partout |
|---|---:|---:|---:|---:|---|
| Accueil | 94,8 % | 94,6 % | 81,1 % | 88,1 % | ROUGE |
| MonEspace | 91,3 % | 94,2 % | 84,4 % | 83,1 % | ROUGE |

Mesure des gabarits existants avec les valeurs de vérification, avant toute bascule. Captures et références ouvertes et comparées : mêmes grandes zones ; police/épaisseurs différentes, décalages verticaux des cartes et des champs ; largeur de la colonne droite de MonEspace différente. Aucun seuil ni référence modifié. Les corrections visuelles relèvent du transposeur/composants générés.

Instance de test préparée par `php tests/e2e/preparer-ecrans.php` ; serveur propre sur 8871 avec `DB_NAME=gedv2_test`, `APP_ENV=test`, fonds `tests/corpus/apercu/documents`. Captures réalisées par `node tools/ui/capture-page.cjs` sur les deux routes, après stabilisation ; ouvertes : elles montrent toujours les anciens écrans, avec widgets personnalisables. Captures hors git : `var/ui/v5-brancher-accueil/*-route.png`.

`node tools/ui/verifier-ecrans.mjs --base http://127.0.0.1:8871 --ecrans /tableau-de-bord,/favoris --captures var/ui/v5-brancher-accueil/regles --sortie var/ui/v5-brancher-accueil/regles.json` → HTTP 200, 187/484 ms, `TOTAL 0` sur les anciens écrans. Le premier appel avec les noms d'écrans était invalide (l'outil attend des routes) ; corrigé sans modifier l'outil. Ce résultat ne valide pas une bascule.

## Porte qualité

- `php vendor/bin/phpstan analyse --memory-limit=2G --no-progress` : `[OK] No errors`, baseline inchangée. Une erreur intermédiaire sur le type déclaré de `Vues::lister()` a été résolue en réutilisant `Vues::criteresRecherche()` pour les critères de recherche.
- Revue contre php-reviewer, security-reviewer, silent-failure-hunter : aucun SQL ajouté, aucune mutation, identité provenant de la session, ACL déléguées aux services existants, échappement Twig éprouvé. Les erreurs de sources remontent ; aucune conversion locale d'une panne en compteur zéro. Aucun constat critique/élevé dans le diff livré.
- Porte produit non franchie : rendu HTTP transposé/actions et e2e après bascule restent à effectuer ; comparaison visuelle rouge. Pas de jugement indépendant demandé comme si le lot était terminé.
- Dépendances Playwright installées localement (`npm ci --ignore-scripts`), aucun changement du manifeste/verrou. Serveur de test arrêté ; navigateurs fermés par les outils.

## Reste

Après extension du périmètre ou livraison du socle corrigé : enrichir/régénérer les contrats des deux écrans, brancher leurs scripts et routes, enregistrer les fournisseurs, préserver les fonctions listées, ajouter les tests de rendu HTTP transposé puis rejouer les e2e existants et la porte visuelle. Aucun push.

Commit tenté après revue du `git diff --stat`, chemins nommés un à un : impossible de créer `F:/DATA/DEVELOPPEMENT/GEDv2/.git/worktrees/v5-brancher-accueil/index.lock` (`Permission denied`). Le gitdir réel est hors des racines inscriptibles de cette session. Aucun contournement ; les cinq fichiers restent sur disque pour le pilote. Le commit intermédiaire `eba93b8c` préexistait à cette tentative (rapport initial uniquement).

ETAT: bloqué: bascule complète impossible dans le périmètre exclusif (Module, Ecran et transposeur à corriger) ; porte visuelle rouge
