<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Porte d'acceptation : exige la bascule HTTP réelle, pas seulement un fournisseur disponible. */
final class MaquetteRoutesAdmin2Test extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function routes(): iterable
    {
        foreach (['Instantanes' => '/instantanes', 'Archives' => '/archives',
            'Application' => '/application', 'Reglages' => '/reglages'] as $ecran => $route) {
            yield $ecran => [$route];
        }
    }

    #[DataProvider('routes')]
    public function testLaRouteRendLeGabaritTransposeEtSesValeurs(string $route): void
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $route);
        $reponse = $app->handle($requete);
        self::assertSame(200, $reponse->getStatusCode(), (string) $reponse->getBody());
        self::assertTrue(str_contains((string) $reponse->getBody(), 'id="ged-maquette-valeurs"'),
            $route . ' doit passer par Maquette\\Ecran::repondre et son fournisseur.');
    }
}
