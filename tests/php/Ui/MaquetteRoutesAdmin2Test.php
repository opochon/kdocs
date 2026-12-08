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

    /**
     * Les filtres de l'écran Instantanés agissent sur la route : le texte et la période partent
     * en GET vers `/instantanes`, avec les noms que `EcranInstantanes::donnees()` relit.
     * Sans ce test, la barre peut redevenir un décor sans effet.
     */
    public function testInstantanesRendUnFiltreEtUnePeriodeQuiAgissentSurLaRoute(): void
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $reponse = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/instantanes'));
        $html = (string) $reponse->getBody();
        self::assertSame(200, $reponse->getStatusCode(), $html);

        self::assertStringContainsString('action="/instantanes"', $html);
        self::assertMatchesRegularExpression('/<form[^>]*data-testid="formulaire-filtre-audit"[^>]*>/', $html);
        self::assertMatchesRegularExpression('/<input[^>]*name="texte"/', $html);
        self::assertStringContainsString('data-testid="instantanes-filtrer"', $html);
        self::assertMatchesRegularExpression('/<form[^>]*data-testid="formulaire-periode"[^>]*>/', $html);
        self::assertMatchesRegularExpression('/name="debut"/', $html);
        self::assertMatchesRegularExpression('/name="fin"/', $html);
        self::assertStringContainsString('data-testid="instantanes-appliquer-periode"', $html);
        self::assertStringNotContainsString('classique=1', $html);
    }
}
