# Menu de gauche

Source unique : `Ged\Ui\Rail`, rendu par `partiels/rail.twig`.
Huit entrées principales, Administration avec ses sept entrées si `application:administrer`, puis Mes réglages.
Les repères historiques restent stables. Les routes de groupes, rôles et permissions restent accessibles
par les onglets de Personnes et groupes ; aucune route métier n'est renommée.
`ecran` fixe `aria-current=page`. Les fiches Documents et les sous-pages Personnes héritent de leur entrée.
À traiter suit les droits du compte. Workflows compte le même périmètre que le widget, sans sa limite de huit.
Une panne du compteur Workflows reste inconnue (badge absent), jamais transformée en zéro.
Largeur de référence 240 px, hauteur de ligne 36 px, jetons Fluent. Mobile : navigation commune existante.
Oracles : RailMenuTest, CadreCompteurTest, R10/R11 et cadre-v5.

La navigation Personnes est un partiel commun intégré aux onglets existants, sans doublon de barre.
Les repères `action-*` des anciens onglets restent cliquables à l'intérieur des liens `menu-*` relocalisés.
