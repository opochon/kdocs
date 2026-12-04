# Pastilles d’état

Réutiliser `.chip.badge` avec `ok`, `warn` ou `badge-neutre`, ou le badge Fluent des listes dynamiques.
Toujours conserver le libellé textuel (Validé, À contrôler, etc.) : la couleur ne porte pas seule l'état.
La couleur vient exclusivement des jetons Fluent ou de leurs classes Bootstrap adaptées.
Exemple Twig : `<span class="chip ok badge text-bg-success">Validé</span>`.
Utilisations existantes : Application, À traiter, fiches et listes Documents. Les libellés métier viennent
des métadonnées, jamais d'un état inventé pour embellir une capture.
Oracle : R8 contrôle les valeurs courtes non tronquées ; tests des écrans consommateurs.
