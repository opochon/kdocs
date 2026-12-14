<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Base;
use Ged\Classement\ApprentissageRegles\Service;
use Ged\Config;
use Ged\Ui\Ecrans;
use Ged\Ui\Page;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Throwable;

/**
 * Routes du secteur Classement : l'écran d'administration « Apprentissage » et ses trois gestes
 * humains (Valider / Modifier / Refuser). Chaque route déclare sa permission dans
 * `Ged\Securite\DroitsRoutes` ; la garde centrale vérifie session, permission et CSRF avant d'arriver
 * ici. L'analyse est en lecture seule ; aucune pièce n'est déplacée sans validation humaine.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $app->get('/apprentissage', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $parametres = $req->getQueryParams();
            try {
                $service = new Service($config);
                $donnees = $service->donnees();
            } catch (Throwable $e) {
                error_log('[GEDv2 apprentissage] lecture impossible : ' . $e->getMessage());
                $donnees = [
                    'regles' => [], 'derniere_analyse' => [], 'groupements' => [],
                    'ia' => ['configuree' => false, 'modele' => ''],
                ];
                $donnees['erreur'] = 'registre d’apprentissage illisible : ' . $e->getMessage();
            }
            $donnees['csrf'] = Ecrans::jetonCsrf($req);
            $donnees['dossier'] = trim((string) ($parametres['dossier'] ?? ''));
            $donnees['message'] = trim((string) ($parametres['message'] ?? ''));
            $donnees['erreur'] = trim((string) ($donnees['erreur'] ?? ($parametres['erreur'] ?? '')));

            return Page::repondre($rep, $req, $vue, 'Apprentissage du classement', 'pages/apprentissage.twig',
                $donnees, 'metadonnees', 'ecran-apprentissage');
        });

        $app->post('/apprentissage/analyser', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $dossier = trim((string) ($corps['dossier'] ?? ''));
            try {
                $resultat = (new Service($config))->analyser($dossier, self::auteur($req));
                $analyse = $resultat['analyse'];
                $message = sprintf(
                    'Analyse terminée : %d pièce(s) lue(s), %d règle(s) candidate(s)',
                    (int) ($analyse['pieces'] ?? 0),
                    count($resultat['regles']),
                );
                if ((int) ($analyse['pieces_ignorees'] ?? 0) > 0) {
                    $message .= ', ' . (int) $analyse['pieces_ignorees'] . ' pièce(s) sans métadonnées ignorée(s)';
                }
                if (($analyse['tronque'] ?? false) === true) {
                    $message .= ' (parcours borné)';
                }
                $message .= '.';
                if ($resultat['ia']['utilisee']) {
                    $message .= ' Les groupes non tranchés ont été nommés par l’IA.';
                }

                return $rep->withHeader('Location', '/apprentissage?dossier=' . rawurlencode($dossier)
                    . '&message=' . rawurlencode($message))->withStatus(303);
            } catch (Throwable $e) {
                return self::erreur($vue, $rep, 422, 'POST /apprentissage/analyser', $e->getMessage());
            }
        });

        $app->post('/apprentissage/regle/{id:[A-Za-z0-9_-]+}/valider',
            function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
                $id = (string) ($args['id'] ?? '');
                try {
                    $resultat = (new Service($config, Base::pdo($config)))->valider($id, self::auteur($req));
                    $message = 'Règle validée : elle s’applique désormais aux nouvelles pièces et aux pièces « À traiter »'
                        . ((int) $resultat['reproposees'] > 0
                            ? ' (' . (int) $resultat['reproposees'] . ' proposition(s) mise(s) à jour).'
                            : '.');

                    return $rep->withHeader('Location', '/apprentissage?message=' . rawurlencode($message))->withStatus(303);
                } catch (Throwable $e) {
                    return self::erreur($vue, $rep, 422, 'POST /apprentissage/regle/{id}/valider', $e->getMessage());
                }
            });

        $app->post('/apprentissage/regle/{id:[A-Za-z0-9_-]+}/modifier',
            function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
                $id = (string) ($args['id'] ?? '');
                $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
                $changements = [];
                foreach (['nom', 'condition_type', 'condition_emetteur', 'action_dossier'] as $cle) {
                    if (array_key_exists($cle, $corps)) {
                        $changements[$cle] = trim((string) $corps[$cle]);
                    }
                }
                try {
                    (new Service($config, Base::pdo($config)))->modifier($id, $changements, self::auteur($req));

                    return $rep->withHeader('Location', '/apprentissage?message='
                        . rawurlencode('Règle modifiée : la modification est enregistrée.'))->withStatus(303);
                } catch (Throwable $e) {
                    return self::erreur($vue, $rep, 422, 'POST /apprentissage/regle/{id}/modifier', $e->getMessage());
                }
            });

        $app->post('/apprentissage/regle/{id:[A-Za-z0-9_-]+}/refuser',
            function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
                $id = (string) ($args['id'] ?? '');
                try {
                    (new Service($config, Base::pdo($config)))->refuser($id, self::auteur($req));

                    return $rep->withHeader('Location', '/apprentissage?message='
                        . rawurlencode('Règle refusée : elle reste visible avec l’état « refusée ».'))->withStatus(303);
                } catch (Throwable $e) {
                    return self::erreur($vue, $rep, 422, 'POST /apprentissage/regle/{id}/refuser', $e->getMessage());
                }
            });
    }

    private static function auteur(Requete $req): string
    {
        $session = $req->getAttribute('ged.session');

        return is_array($session) ? (string) ($session['utilisateur'] ?? 'console') : 'console';
    }

    private static function erreur(Vue $vue, Reponse $rep, int $code, string $etape, string $cause): Reponse
    {
        return $vue->rendre($rep, 'erreur.twig', [
            'code' => $code,
            'etape' => $etape,
            'cause' => $cause,
            'reference' => substr(hash('sha256', 'apprentissage:' . $cause . microtime()), 0, 10),
        ], $code);
    }
}
