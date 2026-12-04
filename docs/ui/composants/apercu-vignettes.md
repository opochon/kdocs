# Aperçus et vignettes réels

Réutiliser `Ged\Apercu\Miniature`, `Source`, `Piece`, le job miniatures et `/documents/{id}/miniature`.
PDF : première page rendue par Poppler/Ghostscript ; images : conversion PNG ; bureautique : PDF intermédiaire.
Artefacts serveur dans `.apercu/`, jamais une image de maquette. Les requêtes HTTP servent le cache ;
la fabrication est un travail court repris par `php tools/tache.php miniatures` ou la commande existante.
Documents demande les images manquantes par lot et charge les fichiers visibles avec IntersectionObserver.
Un fichier sans vignette est identifié par une icône de format pendant l'attente, jamais simulé par un rectangle.
L'aperçu complet utilise l'aiguilleur de `apercu/aiguilleur.js` ; le volet ne reconvertit pas le fichier.
Corpus : cinq PDF fictifs `tests/corpus/demo`. `tests/e2e/preparer-demo.php` dépose ces vrais fichiers
et fabrique leurs vraies miniatures sous base/fonds de TEST imposés. Oracle : tests Apercu + captures.
