# LOT v5-phpunit-memoire — rapport de lot

Rapport complet, mesures et porte qualité : [`docs/rapports/v5-phpunit-memoire.md`](../v5-phpunit-memoire.md).

Résumé : la suite complète s'arrêtait à 128 Mo sur `AdaptateurKDrive.php:180` (`mime_content_type`).
La cause n'est pas l'adaptateur : l'arène de l'allocateur PHP restait à ~107 Mo après ~2 000 tests
(`EcransTest` puis le journal de 5 000 entrées de `FusionTest`), et l'allocation suivante échouait.

Corrections : type MIME kDrive déduit de l'extension (plus de libmagic), journal d'`Instantanes`
borné en octets et décoré seulement sur la page rendue, arène rendue au système entre deux tests
(`gc_mem_caches`, sans relever `memory_limit`). Deux oracles ajoutés, aucun test affaibli.

ETAT: fini
