# K-GED (GEDv2) — consignes pour tout agent ou développeur

Lire `REPRISE.md` d'abord : état, URL de test, déploiement. Ce fichier ne donne que les règles.

## Ce qu'est la GED
Le **dossier fait foi** : chaque document est un fichier lisible sans l'application, ses métadonnées
sont dans un `.meta.json` à côté de lui ; la base MariaDB n'est qu'un index reconstructible.
Cahier des charges fonctionnel : Paperless-ngx puis M-Files (fonctions, jamais de code : GPLv3).

## Pile
PHP 8.4, Slim 4, Twig 3, MariaDB 11 (127.0.0.1:3307), JS natif. Doit tourner en hébergement
mutualisé : aucun démon obligatoire, traitements lourds en jobs courts avec reprise.

## Règles
1. **Petite zone.** Un lot touche un sujet précis ; il ne modifie pas ce qui est hors de son sujet.
2. **Ne rien casser.** Un lot qui casse un écran ou une fonction qui marchait est refusé.
3. **PHPStan niveau 6** (`vendor/bin/phpstan analyse`) : zéro erreur, la baseline ne grossit pas.
4. **PHPUnit** vert sur la partie touchée (`vendor/bin/phpunit --filter …`) ; un test qui ne protège
   rien d'utile pour l'utilisateur se supprime plutôt que de se maintenir.
5. **Zéro donnée réelle, zéro nom de client** dans le dépôt.
6. **Zéro suppression** de donnée utilisateur par le produit : corbeille, versions, journal.
7. **Interface** : un seul moteur de rendu (voir REPRISE.md) ; une erreur se nomme, jamais un 500 muet.
8. **Commits** en français `secteur: ce qui change` ; jamais `git add -A`. La fusion dans `v2` est faite
   par le pilote (Claude), qui juge le lot.
9. **Rien ne traîne.** Un lot ou un chantier terminé est d'abord centralisé (fusionné dans `main`, poussé sur`n   `origin/v2`), puis aussitôt retiré : copie de travail, branche locale et distante, base et fichiers de test.
   En cours de chantier, les commits sont rapatriés sur M1 et poussés toutes les 30 min
   (tâche `\GED\centraliser-chantiers`).

## Bases
`gedv2` (dev), `gedv2_test` (tests, forcée par phpunit.xml), `kged_local` (instance k-ged.localhost,
jamais touchée par un lot). Jamais les bases `kdocs*` ni `ktime*`.

## Structure
Chaque domaine expose ses routes par `src/<Domaine>/Module.php`, appelé par `src/Kernel.php`.
Connexion : `Ged\Base::pdo($config)`. Tables : `src/<Domaine>/Schema.php` (idempotent).
Notes par domaine (mission, chemins) : `docs/secteurs/`. Règles d'écran : `docs/ui/REGLES-ECRANS.md`.