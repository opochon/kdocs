<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Kernel;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * L'écran complet réel d'/instantanes garde la page « bientôt » remplacée : cadre commun,
 * pastilles, trois onglets, testids. Lot v5-brancher-reste : la bascule maquette est le défaut
 * de l'adresse, l'écran complet reste servi à la même adresse par `?classique=1` ; ses repères
 * et ses parcours sont donc toujours vérifiés ici, sans affaiblir une assertion.
 */
final class EcranInstantanesTest extends TestCase
{
    use SupportInstantanes;

    protected function setUp(): void
    {
        $this->setUpInstantanes();
    }

    protected function tearDown(): void
    {
        $this->tearDownInstantanes();
    }

    /** @return array{int,string} */
    private function get(string $chemin): array
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $reponse = $app->handle((new ServerRequestFactory())->createServerRequest('GET', $chemin));

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    public function testLEcranPorteLeCadreEtLaCompositionInstantanes(): void
    {
        [$code, $html] = $this->get('/instantanes?classique=1');

        self::assertSame(200, $code, $html);
        foreach (['ecran-instantanes', 'instantanes-pastilles', 'instantanes-onglets', 'instantanes-prendre',
            'instantanes-filtres', 'instantanes-liste', 'instantanes-details', 'instantanes-audit'] as $testid) {
            self::assertStringContainsString('data-testid="' . $testid . '"', $html);
        }
        self::assertStringContainsString('data-testid="menu"', $html);
        self::assertStringContainsString('Qui a fait quoi', $html);
        self::assertStringContainsString('Revenir à un instant', $html);
        self::assertStringContainsString('Instantanés', $html);
        self::assertStringNotContainsString('Bientôt disponible', $html);
    }

    public function testLeFiltreTexteEstRenduEtConserveLesAutresFiltres(): void
    {
        [$code, $html] = $this->get('/instantanes?classique=1&onglet=activite&texte=plan&action=Supprim%C3%A9');

        self::assertSame(200, $code, $html);
        self::assertStringContainsString('data-testid="instantanes-recherche"', $html);
        self::assertStringContainsString('name="texte"', $html);
        self::assertStringContainsString('value="plan"', $html);
        self::assertStringContainsString('name="action[]" value="Supprimé"', $html);
    }

    public function testLOngletRevenirAUneInstantSeRendSansErreur(): void
    {
        [$code, $html] = $this->get('/instantanes?classique=1&onglet=restaurer');

        self::assertSame(200, $code, $html);
        self::assertStringContainsString('data-testid="instantanes-restaurer"', $html);
        self::assertStringContainsString('Parcourir', $html);
    }

    public function testLOngletListeDesInstantanesMontreLaRetentionReglable(): void
    {
        [$code, $html] = $this->get('/instantanes?classique=1&onglet=instantanes');

        self::assertSame(200, $code, $html);
        self::assertStringContainsString('data-testid="instantanes-liste-instantanes"', $html);
        self::assertStringContainsString('data-testid="instantanes-retention"', $html);
        self::assertStringContainsString('data-testid="instantanes-planification"', $html);
    }
}
