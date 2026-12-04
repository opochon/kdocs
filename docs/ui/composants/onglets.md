# Onglets

Navigation secondaire : `ul.nav.nav-tabs` et liens vers de vraies routes/ancres, chacun avec data-testid.
Consommateurs : Application et Personnes/groupes/rôles/permissions.
Panneaux sur place : `partiels/onglets-details.twig` et `cadre.js`, avec role tablist/tab/tabpanel,
aria-controls, aria-selected et un unique tabindex=0. Les flèches, Home/End activent et focalisent.
Ne pas utiliser un faux lien # sans contenu. Un écran futur ouvre la page bientôt du cadre.
Oracle : cadre-v5 teste les quatre onglets du volet ; les tests PHP gardent les routes historiques.
