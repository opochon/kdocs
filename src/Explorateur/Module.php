<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Config;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;

/**
 * Points d'entrée JSON bornés de l'explorateur. Toutes les routes déclarent `documents:lire` dans le
 * registre de DroitsRoutes (même permission que la Bibliothèque) ; le périmètre ACL/visibilité est posé
 * par les services (`Liste`, `Arbre`, `Fiche`) DANS chaque requête. Aucune route n'est publique.
 *
 * Ce module est appelé par `Apercu\Module::enregistrer()` : le Kernel n'est pas modifié (contrat commun).
 * La page `/explorateur` sert de point de montage autonome au gabarit partiel ; la coque Bootstrap la
 * branchera dans la Bibliothèque.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $app->get('/explorateur', function (Requete $req, Reponse $rep) use ($vue): Reponse {
            return $vue->rendre($rep, 'explorateur.twig', ['titre' => 'Explorateur']);
        });

        $app->get('/explorateur/arbre', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/arbre', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return (new Arbre($config, $compte, $administrateur))->enfants($req->getQueryParams()['dossier'] ?? '');
            });
        });

        $app->get('/explorateur/categories', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/categories', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return (new Arbre($config, $compte, $administrateur))->categories($req->getQueryParams()['dossier'] ?? '');
            });
        });

        $app->get('/explorateur/liste', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/liste', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return (new Liste($config, $compte, $administrateur))->donnees($req->getQueryParams());
            });
        });

        $app->get('/explorateur/document/{id:[0-9]+}', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/document/{id}', static function () use ($args, $req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return (new Fiche($config, $compte, $administrateur))->donnees((int) ($args['id'] ?? 0));
            });
        });
    }

    /**
     * @param callable():array<string, mixed> $action
     */
    private static function executer(Reponse $rep, Requete $req, string $etape, callable $action): Reponse
    {
        try {
            return self::json($rep, $action());
        } catch (ErreurExplorateur $e) {
            return self::erreur($rep, $e->statut, $e->etape, $e->cause);
        } catch (\PDOException $e) {
            $reference = self::reference($etape);
            error_log(sprintf('[GEDv2 explorateur %s] %s %s : %s', $reference, $req->getMethod(),
                $req->getUri()->getPath(), $e->getMessage()));

            return self::erreur($rep, 503, $etape, 'index documentaire indisponible', $reference);
        } catch (\Throwable $e) {
            $reference = self::reference($etape);
            error_log(sprintf('[GEDv2 explorateur %s] %s %s : %s (%s:%d)', $reference, $req->getMethod(),
                $req->getUri()->getPath(), $e->getMessage(), $e->getFile(), $e->getLine()));

            return self::erreur($rep, 500, $etape, 'erreur interne', $reference);
        }
    }

    /** @return array{0:?int, 1:bool} compte réel (null = oracle) et rôle administrateur */
    private static function lecteur(Requete $req): array
    {
        $session = $req->getAttribute('ged.session');
        $compte = is_array($session) && is_int($session['compte'] ?? null) && $session['compte'] > 0
            ? $session['compte'] : null;
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];

        return [$compte, in_array('*', $permissions, true)];
    }

    /** @param array<string, mixed> $donnees */
    private static function json(Reponse $rep, array $donnees, int $statut = 200): Reponse
    {
        $corps = json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rep->getBody()->write($corps === false ? '{}' : $corps);

        return $rep->withStatus($statut)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }

    private static function erreur(Reponse $rep, int $statut, string $etape, string $cause, ?string $reference = null): Reponse
    {
        return self::json($rep, [
            'etape' => $etape,
            'cause' => $cause,
            'reference' => $reference ?? self::reference($etape),
        ], $statut);
    }

    private static function reference(string $etape): string
    {
        return substr(hash('sha256', 'explorateur:' . $etape . microtime()), 0, 10);
    }
}
