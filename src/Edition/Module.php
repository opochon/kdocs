<?php

declare(strict_types=1);

namespace Ged\Edition;

use Ged\Base;
use Ged\Config;
use Ged\Jonctions\Appairage;
use Ged\Jonctions\Dossiers;
use Ged\Jonctions\Jetons;
use Ged\Jonctions\Mailer;
use Ged\Jonctions\Profil;
use Ged\Securite\DroitsDossiers;
use Ged\Ui\Vue;
use Slim\App;

/**
 * Point d'entrée autonome du secteur Édition depuis le poste, appelé automatiquement par Kernel.
 *
 * L'API sous jeton d'appareil est déclarée « publique » au sens de la garde de session (voir
 * `Ged\Securite\DroitsRoutes`) : la porte réelle est le jeton vérifié dans le secteur, jamais un
 * cookie. La route de récupération d'une copie de secours passe, elle, par la session normale (CSRF et
 * droit `documents:modifier` vérifiés par la garde centrale).
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $pdo = Base::pdo($config);
        $jetons = new Jetons($pdo);
        $api = new Api($config, $jetons, new DroitsDossiers($pdo));

        // « Réglages › Appareils reliés » : l'agent local (appairage, révocation, paquet publié).
        // L'appairage est celui de `Jonctions` (code unique + vérification, jeton haché en base) :
        // ce secteur ne réimplémente ni l'échange ni le courriel.
        $mailer = Mailer::depuisConfig($config);
        $profil = new Profil($pdo, $mailer);
        $appareils = new EcranAppareils(
            $vue,
            $config,
            $jetons,
            new Appairage($jetons, $pdo, new Dossiers($pdo, new DroitsDossiers($pdo)), $profil, $mailer, $config->get('GED_NOM', 'GEDv2')),
            new AgentPoste($config, $jetons),
            new CodeAppairage($config),
        );
        $app->get('/reglages/appareils', [$appareils, 'afficher']);
        $app->post('/reglages/appareils/appairage', [$appareils, 'ouvrirAppairage']);
        $app->post('/reglages/appareils/{id:[0-9]+}/revoquer', [$appareils, 'revoquer']);
        $app->get('/reglages/appareils/agent', [$appareils, 'telechargerAgent']);
        $app->get('/reglages/appareils/connecteur', [$appareils, 'telechargerConnecteur']);

        // API de l'agent local (jeton d'appareil, hors session).
        $app->get('/api/v1/edition/documents/{id:[0-9]+}', [$api, 'document']);
        $app->get('/api/v1/edition/documents/{id:[0-9]+}/fichier', [$api, 'fichier']);
        $app->post('/api/v1/edition/documents/{id:[0-9]+}/versions', [$api, 'version']);
        $app->post('/api/v1/edition/documents/{id:[0-9]+}/ouverture', [$api, 'ouverture']);
        $app->post('/api/v1/edition/documents/{id:[0-9]+}/signal', [$api, 'signal']);
        $app->post('/api/v1/edition/documents/{id:[0-9]+}/fermeture', [$api, 'fermeture']);
        $app->post('/api/v1/edition/documents/{id:[0-9]+}/secours', [$api, 'secours']);
        $app->get('/api/v1/edition/documents/{id:[0-9]+}/secours', [$api, 'secoursListe']);

        // Fiche : récupérer une copie de secours en nouvelle version (session + CSRF).
        $app->post('/documents/{id:[0-9]+}/secours/recuperer', [$api, 'recupererSecours']);
    }
}
