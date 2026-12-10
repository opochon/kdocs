<?php

declare(strict_types=1);

namespace Ged;

use Ged\Ui\Ecrans;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Slim\Factory\AppFactory;
use Throwable;

/**
 * Assemblage de l'application. Un seul endroit décide des routes et du traitement des erreurs.
 */
final class Kernel
{
    /** @return App<\Psr\Container\ContainerInterface> */
    public static function creer(string $racine): App
    {
        $config = new Config($racine);
        // Cache Twig : les gabarits sont compilés une fois, pas à chaque requête (lot v3-perf). Le
        // rechargement automatique reste actif hors production, pour que le développement voie le disque.
        $vue = new Vue(
            $racine . '/templates',
            $config->chemin('TWIG_CACHE', 'var/cache/twig'),
            $config->get('APP_ENV', 'dev') !== 'prod',
        );
        $app = AppFactory::create();
        $app->addRoutingMiddleware();

        // Une erreur se NOMME (étape, cause, référence transmissible), jamais un 500 muet.
        $erreurs = $app->addErrorMiddleware($config->get('APP_ENV', 'dev') === 'dev', true, true);
        $erreurs->setDefaultErrorHandler(function (Requete $req, Throwable $e, bool $details) use ($app, $vue): Reponse {
            $code = $e instanceof \Slim\Exception\HttpException ? $e->getCode() : 500;
            $reference = substr(hash('sha256', $e::class . $e->getMessage() . microtime()), 0, 10);
            error_log(sprintf('[GEDv2 %s] %s %s : %s (%s:%d)', $reference, $req->getMethod(), $req->getUri()->getPath(),
                $e->getMessage(), $e->getFile(), $e->getLine()));

            return $vue->rendre($app->getResponseFactory()->createResponse(), 'erreur.twig', [
                'code' => $code,
                'etape' => $req->getMethod() . ' ' . $req->getUri()->getPath(),
                'cause' => $code === 404 ? 'Cette page n’existe pas.' : ($details ? $e->getMessage() : 'Erreur interne.'),
                'reference' => $reference,
            ], $code);
        });

        // Modules de secteur : chacun enregistre SES routes et middlewares dans sa propre classe
        // `Ged\<Secteur>\Module::enregistrer()`. Aucun agent n'a besoin de modifier ce fichier.
        // « Ui » (Interface) ajouté par le lot V2-03-écran : modification minimale signalée dans
        // docs/secteurs/interface.md (l'écran « À traiter » porte sa route de validation).
        // « Edition » (édition depuis le poste, F13) ajouté par le lot ged-edition-serveur : une ligne,
        // signalée dans docs/secteurs/edition-poste.md (rubrique « Chemins »).
        // « DepotFileserver » (famille archivage / versions, lot ged-mfiles-oracle-1) ajouté par le
        // même mécanisme : une ligne, signalée dans docs/secteurs/depot-fileserver.md.
        // « Permissions » (famille permissions dynamiques, lot ged-mfiles-permissions-1) : une ligne,
        // signalée dans docs/secteurs/permissions.md.
        // « Fiche » (famille fiche & rendu, lot ged-mfiles-fiche-1) : une ligne, signalée dans
        // docs/secteurs/fiche-rendu.md (titre, nom de fichier, verrouillage / check-out).
        foreach (['Securite', 'Socle', 'Ingestion', 'Classement', 'Apercu', 'Recherche', 'Workflows', 'Jonctions', 'Edition', 'Ui', 'Archivage', 'DepotFileserver', 'Permissions', 'Fiche', 'Instantanes', 'SourcesDistantes', 'Sauvegarde', 'Coffre', 'DepotTemporaire'] as $secteur) {
            $module = 'Ged\\' . $secteur . '\\Module';
            if (class_exists($module)) {
                $module::enregistrer($app, $config, $vue);
            }
        }

        $ecrans = new Ecrans($vue);
        $app->get('/', fn (Requete $q, Reponse $r) => $r->withHeader('Location', '/a-traiter')->withStatus(302));
        $app->get('/a-traiter', [$ecrans, 'aTraiter']);
        $app->get('/bibliotheque', [$ecrans, 'bibliotheque']);
        $app->get('/recherche', [$ecrans, 'recherche']);
        $app->get('/api/v1/recherche/suggestions', [$ecrans, 'suggestions']);
        $app->get('/documents/{id:[0-9]+}', [$ecrans, 'document']);
        $app->get('/workflows', [$ecrans, 'workflows']);
        $app->get('/application', [$ecrans, 'application']);
        $app->get('/sante', function (Requete $q, Reponse $r) use ($racine): Reponse {
            // Garde-fou du harness : prouve QUEL code et QUELLE base répondent.
            $config = new Config($racine);
            $niveaux = [];
            try {
                $niveaux = (new \Ged\Ingestion\EtatNiveaux($config, Base::pdo($config)))->tous();
            } catch (Throwable $e) {
                // La santé répond même si la base est indisponible : la cause est nommée, jamais un 500 muet.
                $niveaux = [['niveau' => 'indisponible', 'message' => 'état des niveaux indisponible : ' . $e->getMessage()]];
            }
            $r->getBody()->write((string) json_encode(['app' => 'gedv2', 'racine' => str_replace('\\', '/', $racine),
                'base' => $config->get('DB_NAME', 'gedv2'), 'php' => PHP_VERSION,
                'produit' => \Ged\Ui\Produit::depuisRacine($racine)->enTableau(), 'niveaux' => $niveaux]));

            return $r->withHeader('Content-Type', 'application/json');
        });

        return $app;
    }
}
