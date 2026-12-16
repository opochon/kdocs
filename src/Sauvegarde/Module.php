<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use Ged\Config;
use Ged\Securite\JournalAudit;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Throwable;

/**
 * Routes du secteur Sauvegarde, appelées par l'écran Application. Toutes les mutations sont des
 * POST sous CSRF et sous `application:administrer` (garde centrale) ; chaque issue revient à
 * l'écran par un paramètre nommé, jamais par un 500 muet.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        unset($vue);

        $app->post('/application/sauvegarde/lancer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                $entree = (new Sauvegarde($config))->lancer(self::auteur($req));

                return self::retour($rep, 'reussie', (string) $entree['fichier']);
            } catch (Throwable $e) {
                error_log('[GEDv2 sauvegarde] POST /application/sauvegarde/lancer : ' . $e->getMessage());

                return self::retour($rep, 'echec', $e->getMessage());
            }
        });

        $app->post('/application/sauvegarde/configurer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            try {
                $reglages = (new Reglages($config))->enregistrer($corps);
                self::journaliser($config, $req, 'sauvegarde_reglages', [
                    'destination' => (string) $reglages['destination'],
                    'type' => (string) $reglages['type'],
                    'quotidiennes' => (int) $reglages['quotidiennes'],
                    'hebdomadaires' => (int) $reglages['hebdomadaires'],
                    'mensuelles' => (int) $reglages['mensuelles'],
                ]);

                return self::retour($rep, 'reglages', (string) $reglages['destination']);
            } catch (Throwable $e) {
                return self::retour($rep, 'echec', $e->getMessage());
            }
        });

        $app->post('/application/sauvegarde/tester', function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                $resultat = (new Destination($config))->tester();
                self::journaliser($config, $req, 'sauvegarde_test_connexion', [
                    'ok' => $resultat['ok'] ? '1' : '0',
                    'message' => $resultat['message'],
                ]);

                return self::retour($rep, $resultat['ok'] ? 'test-ok' : 'echec', $resultat['message']);
            } catch (Throwable $e) {
                return self::retour($rep, 'echec', 'Test de connexion : ' . $e->getMessage());
            }
        });

        $app->post('/application/sauvegarde/planifier', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            try {
                $reglages = (new Reglages($config))->lire();
                $planification = Planification::pour($config, null, (int) $reglages['heure']);
                $action = (string) ($corps['action'] ?? 'poser');
                $resultat = $action === 'retirer' ? $planification->retirer() : $planification->poser();

                return self::retour($rep, $resultat['ok'] ? 'planifiee' : 'echec', $resultat['message']);
            } catch (Throwable $e) {
                return self::retour($rep, 'echec', 'Planification : ' . $e->getMessage());
            }
        });

        $app->post('/application/sauvegarde/restaurer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            try {
                $archive = self::archive($config, (string) ($corps['archive'] ?? ''));
                $confirmation = trim((string) ($corps['confirmation'] ?? ''));
                $bilan = (new Restauration($config))->restaurerComplete(
                    $archive,
                    $confirmation === 'RESTAURER',
                    self::auteur($req),
                );

                return self::retour($rep, 'restauree', (int) $bilan['documents'] . ' document(s), '
                    . (int) $bilan['fichiers'] . ' fichier(s) vérifiés');
            } catch (Throwable $e) {
                error_log('[GEDv2 sauvegarde] POST /application/sauvegarde/restaurer : ' . $e->getMessage());

                return self::retour($rep, 'echec', 'Restauration : ' . $e->getMessage());
            }
        });

        $app->post('/application/sauvegarde/restaurer-document', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            try {
                $archive = self::archive($config, (string) ($corps['archive'] ?? ''));
                $chemin = trim((string) ($corps['chemin'] ?? ''));
                $bilan = (new Restauration($config))->restaurerDocument($archive, $chemin, self::auteur($req));

                return self::retour($rep, 'document', (string) $bilan['chemin']
                    . ($bilan['ecrase'] ? ' (copie sous .restaurations/, le fichier vivant est intact)' : ''));
            } catch (Throwable $e) {
                return self::retour($rep, 'echec', 'Restauration du document : ' . $e->getMessage());
            }
        });
    }

    /** Une archive ne peut venir que de la destination configurée, par son seul nom de fichier. */
    private static function archive(Config $config, string $nom): string
    {
        return Destination::resoudreArchive($config, $nom);
    }

    private static function auteur(Requete $req): string
    {
        $session = $req->getAttribute('ged.session');
        $auteur = is_array($session) ? trim((string) ($session['utilisateur'] ?? '')) : '';

        return $auteur !== '' ? $auteur : 'inconnu';
    }

    private static function retour(Reponse $rep, string $etat, string $message): Reponse
    {
        return $rep->withHeader('Location', '/application?' . http_build_query([
            'classique' => '1',
            'sauvegarde' => $etat,
            'message' => mb_substr($message, 0, 300),
        ], '', '&', PHP_QUERY_RFC3986) . '#s-3')->withStatus(303);
    }

    /** @param array<string, scalar|null> $contexte */
    private static function journaliser(Config $config, Requete $req, string $action, array $contexte): void
    {
        try {
            (new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson'))
                ->ajouter($action, self::auteur($req), $contexte);
        } catch (Throwable $e) {
            error_log('[GEDv2 sauvegarde] journal indisponible : ' . $e->getMessage());
        }
    }
}
