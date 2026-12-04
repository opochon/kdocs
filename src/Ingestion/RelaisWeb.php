<?php

declare(strict_types=1);

namespace Ged\Ingestion;

use Ged\Base;
use Ged\Config;

/**
 * Secours sans démon (hébergement mutualisé, ou tâche planifiée absente) : APRÈS l'envoi d'une réponse web,
 * si aucun exécutant n'est passé depuis INGESTION_RELAIS_MINUTES (3 par défaut) et que des documents
 * attendent, la requête fait un tour court d'ingestion (budget borné) sous le même verrou que
 * tools/tache.php. Le visiteur n'attend jamais : la réponse est déjà partie (fastcgi_finish_request).
 * Désactivable : INGESTION_RELAIS_WEB=0. Ne coûte qu'une lecture de fichier quand l'exécutant est à jour.
 */
final class RelaisWeb
{
    public static function apresReponse(Config $config): void
    {
        $mode = $config->get('INGESTION_RELAIS_WEB', '1');
        $detache = function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
        // Sans moyen de libérer le visiteur (mod_php, php-cgi), on ne le fait jamais attendre, sauf choix explicite.
        if ($mode === '0' || PHP_SAPI === 'cli' || (!$detache && $mode !== 'force')) {
            return;
        }
        $executant = Executant::depuisConfig($config);
        if (!$executant->doitRelayer(max(1, (int) $config->get('INGESTION_RELAIS_MINUTES', '3')))) {
            return;
        }
        $travail = Fabrique::zoneTravail($config);
        if (!is_dir($travail) && !@mkdir($travail, 0775, true) && !is_dir($travail)) {
            return;
        }
        $verrou = @fopen($travail . '/tache.lock', 'c');
        if ($verrou === false || !flock($verrou, LOCK_EX | LOCK_NB)) {
            return;   // un exécutant tourne déjà
        }
        try {
            $pdo = Base::pdo($config);
            if (Executant::enAttente($pdo) === 0) {
                $executant->noter('relais-web', ['en_attente' => 0]);

                return;
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
            ignore_user_abort(true);
            @set_time_limit(120);
            $depot = class_exists(\Ged\Socle\DepotFichiers::class) ? new \Ged\Socle\DepotFichiers($config) : null;
            $bilan = Fabrique::pilote($config, $pdo, $depot, Fabrique::classeur($config, $pdo))
                ->tic(max(1, (int) $config->get('INGESTION_RELAIS_BUDGET', '5')));
            // Jamais de DDL sur un chemin HTTP (DdlHorsHttpTest) : le schéma est posé par l'installeur.
            \Ged\Recherche\IndexPleinTexte::depuis($config, $pdo)->synchroniser(50);
            $executant->noter('relais-web', $bilan);
        } catch (\Throwable $e) {
            $executant->noter('relais-web', ['erreurs' => 1, 'alertes' => [$e->getMessage()]]);
        } finally {
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }
    }
}
