<?php

declare(strict_types=1);

namespace Ged\Coffre;

use Ged\Config;
use Ged\Securite\JournalAudit;
use Ged\Ui\Ecrans;
use Ged\Ui\Page;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Throwable;

/**
 * Écran « Coffre local » (HE-059) : l'état RÉEL du mode monté, la cible demandée, les documents de
 * travail présents sur le poste, et les deux gestes (monter / démonter) sous CSRF et permission
 * d'administration. Aucune promesse : sans Dokany, le montage est refusé avec sa cause.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $app->get('/coffre', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $coffre = new CoffreLocal($config);
            $etat = $coffre->etat();
            $query = $req->getQueryParams();

            return Page::repondre($rep, $req, $vue, 'Coffre local', 'pages/coffre.twig', [
                'etat' => $etat,
                'documents' => $coffre->documentsDeTravail(),
                'csrf' => Ecrans::jetonCsrf($req),
                'succes' => trim((string) ($query['succes'] ?? '')),
                'erreur' => trim((string) ($query['erreur'] ?? '')),
            ], 'coffre', 'ecran-coffre');
        });

        $app->post('/coffre/monter', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            try {
                $etat = (new CoffreLocal($config))->monter((string) ($corps['cible'] ?? ''));

                return self::rediriger($rep, ['succes' => 'Coffre monté sur ' . $etat['cible'] . '.']);
            } catch (Throwable $e) {
                error_log('[GEDv2 coffre] POST /coffre/monter : ' . $e->getMessage());

                return self::rediriger($rep, ['erreur' => 'Montage du coffre : ' . $e->getMessage()]);
            }
        });

        $app->post('/coffre/demonter', function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                (new CoffreLocal($config))->demonter();

                return self::rediriger($rep, ['succes' => 'Coffre démonté : la lettre n’est plus servie par la GED.']);
            } catch (Throwable $e) {
                error_log('[GEDv2 coffre] POST /coffre/demonter : ' . $e->getMessage());

                return self::rediriger($rep, ['erreur' => 'Démontage du coffre : ' . $e->getMessage()]);
            }
        });

        $app->post('/coffre/configuration', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $brut = $corps['purge_heures'] ?? null;
            if (!is_numeric($brut)) {
                return self::rediriger($rep, ['erreur' => 'Durée de purge : indiquez un nombre d’heures entre '
                    . CoffreLocal::PURGE_HEURES_MIN . ' et ' . CoffreLocal::PURGE_HEURES_MAX . '.']);
            }
            try {
                $etat = (new CoffreLocal($config))->enregistrerPurge((int) $brut);

                return self::rediriger($rep, ['succes' => 'Durée de purge enregistrée : ' . $etat['purge_libelle']
                    . '. L’agent K-Docs l’applique sur le poste après fermeture et confirmation ; le serveur ne peut pas purger à distance le dossier d’un autre poste.']);
            } catch (Throwable $e) {
                error_log('[GEDv2 coffre] POST /coffre/configuration : ' . $e->getMessage());

                return self::rediriger($rep, ['erreur' => 'Configuration du coffre : ' . $e->getMessage()]);
            }
        });
    }

    /** @param array<string, string> $parametres */
    private static function rediriger(Reponse $rep, array $parametres): Reponse
    {
        $requete = http_build_query($parametres);

        return $rep->withHeader('Location', '/coffre' . ($requete !== '' ? '?' . $requete : ''))->withStatus(303);
    }
}
