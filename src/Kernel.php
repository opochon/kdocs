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
            $code = $e instanceof \Ged\Sources\ErreurSource ? $e->statut
                : ($e instanceof \Slim\Exception\HttpException ? $e->getCode() : 500);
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
        foreach (['Securite', 'Annuaire', 'Installation', 'Socle', 'Ingestion', 'Classement', 'Apercu', 'Recherche', 'Workflows', 'Jonctions', 'Edition', 'Ui', 'Archivage', 'DepotFileserver', 'Permissions', 'Fiche', 'Instantanes', 'Sources', 'SourcesDistantes', 'Sauvegarde', 'Coffre', 'DepotTemporaire'] as $secteur) {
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
            $config = new Config($racine);
            $connecte = self::sessionOuverte($q, $config);
            $niveaux = [];
            try {
                $niveaux = (new \Ged\Ingestion\EtatNiveaux($config, Base::pdo($config)))->tous();
            } catch (Throwable $e) {
                // La santé répond même si la base est indisponible : la cause est nommée, jamais un 500 muet.
                // Pour un ANONYME, le message brut reste dans le journal : une erreur de connexion peut
                // citer l'hôte ou le nom de la base, deux informations d'exploitation qui ne sortent pas.
                error_log('[GEDv2 /sante] état des niveaux indisponible : ' . $e->getMessage());
                $niveaux = [[
                    'niveau' => 'indisponible',
                    'message' => $connecte
                        ? 'état des niveaux indisponible : ' . $e->getMessage()
                        : 'état des niveaux indisponible (diagnostic détaillé réservé à une session ouverte)',
                ]];
            }
            // ANONYME = état seul. Le chemin du fonds et le nom de la base sont des informations
            // d'exploitation : ils ne sortent que pour une session ouverte (le diagnostic complet),
            // jamais pour un simple `curl /sante`.
            $etat = [
                'app' => 'gedv2',
                'produit' => \Ged\Ui\Produit::depuisRacine($racine)->enTableau(),
                'niveaux' => $niveaux,
            ];
            if ($connecte) {
                $etat['racine'] = str_replace('\\', '/', $racine);
                $etat['base'] = $config->get('DB_NAME', 'gedv2');
                $etat['php'] = PHP_VERSION;
            }
            $r->getBody()->write((string) json_encode($etat));

            return $r->withHeader('Content-Type', 'application/json');
        });

        return $app;
    }

    /** Une session RÉELLE (cookie + registre) : un cookie inventé ne suffit pas à ouvrir le diagnostic. */
    private static function sessionOuverte(Requete $requete, Config $config): bool
    {
        $id = (string) ($requete->getCookieParams()['gedv2_session'] ?? '');
        if ($id === '') {
            return false;
        }
        try {
            $sessions = new \Ged\Securite\RegistreSessions(
                $config->chemin('SECURITE_DOSSIER', 'var/securite') . '/sessions',
            );

            return $sessions->lire($id) !== null;
        } catch (Throwable) {
            return false;
        }
    }
}
