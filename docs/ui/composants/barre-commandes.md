# Barre de commandes

Composant : `partiels/barre-commandes.twig`, CSS `.barre-commandes.actions`.
Utilisé par Documents, Recherche et la bibliothèque historique. Expose les blocs Twig `commandes` et `affichage` ;
`libelle_commandes` fournit le nom accessible. Les actions permanentes restent à gauche ; le bloc d'affichage
utilise `.commandes-affichage` à droite. Un seul primaire par barre. Pas de styles dans le gabarit.
Exemple : `{% embed 'partiels/barre-commandes.twig' %}{% block commandes %}…{% endblock %}{% endembed %}`.
Les blocs qui emploient des macros Twig les importent dans leur propre portée.
Oracle : Ui PHPUnit, cadre-v5 et vérificateur R1/R5/R6.
