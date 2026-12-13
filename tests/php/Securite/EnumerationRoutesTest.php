<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Kernel;
use Ged\Securite\DroitsRoutes;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Énumération de TOUTES les routes enregistrées (Kernel et chaque Module de secteur).
 *
 * L'oracle échoue dès qu'une route existe sans permission déclarée, qu'une permission déclarée ne
 * correspond à aucune route, qu'une mutation échappe au CSRF central ou qu'une réponse rend un 500
 * sans message nommé. C'est le filet qui empêche une fonctionnalité future de devenir publique par
 * oubli : la sonde HTTP ne peut couvrir que les routes déjà connues.
 */
final class EnumerationRoutesTest extends TestCase
{
    /** @var list<array{method:string,pattern:string}>|null */
    private static ?array $routes = null;

    /** @var array<string,string>|null */
    private static ?array $declarees = null;

    /** @return list<array{method:string,pattern:string}> */
    private static function routes(): array
    {
        if (self::$routes !== null) {
            return self::$routes;
        }
        $app = Kernel::creer(dirname(__DIR__, 3));
        $routes = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $methode) {
                $routes[] = ['method' => strtoupper($methode), 'pattern' => $route->getPattern()];
            }
        }
        usort($routes, static fn (array $a, array $b): int => [$a['method'], $a['pattern']] <=> [$b['method'], $b['pattern']]);

        return self::$routes = $routes;
    }

    /** @return array<string,string> */
    private static function declarees(): array
    {
        if (self::$declarees !== null) {
            return self::$declarees;
        }
        $declarees = [];
        foreach (DroitsRoutes::declarees() as $definition => $permission) {
            $declarees[self::normaliser($definition)] = $permission;
        }

        return self::$declarees = $declarees;
    }

    /**
     * Slim expose le motif d'une route sans sa contrainte de caractères (`{type}` au lieu de
     * `{type:[a-z]+}`) ; la comparaison porte donc sur le motif normalisé des deux côtés.
     */
    private static function normaliser(string $definition): string
    {
        return (string) preg_replace('/\{([A-Za-z0-9_]+):[^}]*\}/', '{$1}', $definition);
    }

    /** Remplace chaque paramètre par une valeur concrète, sans jamais viser une donnée réelle. */
    private static function concretiser(string $pattern): string
    {
        $remplacements = [
            '/\{id:\[0-9\]\+\}/' => '999999999',
            '/\{numero:\[0-9\]\+\}/' => '1',
            '/\{conflit:\[a-f0-9\]\+\}/' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            '/\{jeton:\[A-Za-z0-9_-\]\+\}/' => 'jeton_sonde_0000000000000000',
            '/\{id:\[A-Za-z0-9_-\]\+\}/' => 'sonde',
            '/\{type:\[a-z\]\+\}/' => 'inconnu',
            '/\{widget:\[a-z-\]\+\}/' => 'etat-fonds',
            '/\{section:\[a-z-\]\+\}/' => 'reglages-generaux',
            '/\{nom\}/' => 'sonde_inconnue',
        ];
        $chemin = (string) preg_replace(array_keys($remplacements), array_values($remplacements), $pattern);
        // Tout paramètre restant (nouvelle route, motif non listé) reçoit une valeur neutre : le test
        // signale alors l'adresse réellement exercée, jamais une route silencieusement ignorée.
        return (string) preg_replace('/\{[^}]+\}/', 'sonde', $chemin);
    }

    public function testChaqueRouteEnregistreeEstDeclaree(): void
    {
        $declarees = self::declarees();
        foreach (self::routes() as $route) {
            $definition = self::normaliser($route['method'] . ' ' . $route['pattern']);
            self::assertArrayHasKey($definition, $declarees,
                "Route enregistrée sans permission déclarée : $definition");
            self::assertNotSame('', $declarees[$definition], "Permission vide pour $definition");
        }
    }

    public function testChaquePermissionDeclareeCorrespondAUneRoute(): void
    {
        $routes = array_map(
            static fn (array $route): string => self::normaliser($route['method'] . ' ' . $route['pattern']),
            self::routes(),
        );
        foreach (array_keys(self::declarees()) as $definition) {
            self::assertContains($definition, $routes,
                "Permission déclarée pour une route qui n'existe pas : $definition");
        }
    }

    /**
     * Une route concrète doit résoudre EXACTEMENT la permission de son motif. Un motif plus large
     * (par exemple `/reglages/{section}`) ne doit pas masquer la permission propre d'un écran, et
     * l'ordre des règles du résolveur ne doit pas changer la décision.
     */
    public function testChaqueRouteConcreteResoutSaPermissionDeclaree(): void
    {
        foreach (self::routes() as $route) {
            $definition = self::normaliser($route['method'] . ' ' . $route['pattern']);
            $attendu = self::declarees()[$definition];
            self::assertSame($attendu, DroitsRoutes::permissionPour($route['method'], self::concretiser($route['pattern'])),
                "Permission résolue différente pour $definition");
        }
    }

    public function testTouteMutationEstProtegeeOuSousPorteJeton(): void
    {
        foreach (self::routes() as $route) {
            if (in_array($route['method'], ['GET', 'HEAD', 'OPTIONS'], true)) {
                continue;
            }
            $permission = DroitsRoutes::permissionPour($route['method'], $route['pattern']);
            self::assertNotNull($permission,
                "Mutation sans permission : {$route['method']} {$route['pattern']}");
            if (!DroitsRoutes::estPublique($permission)) {
                // Toute mutation de session passe par le CSRF central de GardeCentrale, vérifié par
                // l'énumération puis par la sonde (jeton absent, consommé, rejoué).
                self::assertNotSame('', $permission);
                continue;
            }
            // Seules la connexion (jeton CSRF anonyme dédié) et l'API sous jeton (Bearer vérifié par
            // le secteur) peuvent être publiques au sens de la session. Toute autre mutation publique
            // serait une porte ouverte : l'oracle refuse la route.
            $chemin = $route['pattern'];
            self::assertTrue(
                // L'assistant d'installation web est la SEULE autre exception : il porte son propre
                // jeton CSRF (cookie à usage unique) et se ferme dès qu'une installation existe.
                $chemin === '/connexion' || $chemin === '/installation' || str_starts_with($chemin, '/api/v1/'),
                "Mutation publique hors porte jeton : {$route['method']} $chemin",
            );
        }
    }

    public function testAucuneRouteNeRendUn500SansMessageNomme(): void
    {
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $declarees = self::declarees();
        foreach (self::routes() as $route) {
            $chemin = self::concretiser($route['pattern']);
            $requete = $factory->createServerRequest($route['method'], $chemin)
                // Force la garde réelle : hors ce drapeau, les oracles CLI la court-circuitent.
                ->withHeader('X-GED-Teste-Garde', '1');
            if (!in_array($route['method'], ['GET', 'HEAD', 'OPTIONS'], true)) {
                $requete = $requete->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                    ->withParsedBody([]);
            }
            $reponse = $app->handle($requete);
            $code = $reponse->getStatusCode();
            $definition = self::normaliser($route['method'] . ' ' . $route['pattern']);
            $publique = DroitsRoutes::estPublique($declarees[$definition]);
            if (!$publique) {
                // Sans session, une route sensible est refusée AVANT le métier : elle ne peut donc
                // jamais produire de 500, ni révéler quoi que ce soit de son traitement.
                if (str_starts_with($chemin, '/api/')) {
                    // Une API garde un refus machine : jamais une page de connexion dans un client.
                    self::assertContains($code, [401, 403],
                        "API sensible non refusée sans session : $definition ($code)");
                    self::assertSame('', $reponse->getHeaderLine('Location'),
                        "Une API ne redirige jamais vers une page : $definition");
                    continue;
                }
                // Point 13 : une PAGE anonyme est redirigée vers /connexion EN NOMMANT la page
                // demandée ; la redirection ne rend aucun contenu protégé (corps vide).
                self::assertSame(303, $code, "Route sensible non refusée sans session : $definition");
                self::assertSame('/connexion?next=' . rawurlencode($chemin), $reponse->getHeaderLine('Location'),
                    "Redirection anonyme qui ne ramène pas à la page demandée : $definition");
                self::assertSame('', trim((string) $reponse->getBody()),
                    "Une redirection anonyme ne rend aucun contenu protégé : $definition");

                continue;
            }
            if ($code < 400) {
                continue;
            }
            if ($code < 500) {
                // Un refus nommé (403 jeton, 401 API, 404 partage) est la réponse attendue.
                self::assertNotSame('', trim((string) $reponse->getBody()),
                    "Refus muet $code pour $definition");
                continue;
            }
            self::assertTrue(
                self::messageNomme((string) $reponse->getBody()),
                "500 sans message nommé pour $definition : " . substr((string) $reponse->getBody(), 0, 200),
            );
        }
    }

    private static function messageNomme(string $corps): bool
    {
        // Page d'erreur HTML : la référence est toujours rendue et non vide.
        if (preg_match('/data-testid="erreur-reference">([^<]+)</', $corps, $trouve) === 1) {
            return trim($trouve[1]) !== '';
        }
        // Réponse JSON de l'API : une cause est nommée sous `erreur`, `error` ou `message`.
        $json = json_decode($corps, true);
        if (is_array($json)) {
            foreach (['erreur', 'error', 'message', 'detail'] as $cle) {
                if (isset($json[$cle]) && trim((string) $json[$cle]) !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return App<\Psr\Container\ContainerInterface> */
    private function application(): App
    {
        return Kernel::creer(dirname(__DIR__, 3));
    }
}
