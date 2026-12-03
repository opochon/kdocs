<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle HTTP du partage INTERNE : le refus de saisie est un 422 rendu par `erreur.twig`, nommant
 * le champ et la cause. Le partage externe a son propre oracle (`PartageExterne`) ; ceci prouve que
 * le second verbe de la famille passe bien par le formulaire avant toute écriture.
 */
final class ValidationPartageInterneEcranTest extends TestCase
{
    use SupportCorpus;

    protected function setUp(): void
    {
        $this->setUpCorpus();
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    public function testUnPartageInterneAvecUnTypeDeDestinataireInconnuEstRefuse(): void
    {
        $reponse = $this->poster('/documents/1/partages', [
            'action' => 'interne', 'cible_type' => 'équipe', 'cible' => '1',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('type de destinataire', (string) $reponse->getBody());
        self::assertStringContainsString('valeurs autorisées', (string) $reponse->getBody());
    }

    public function testUnPartageInterneSansDestinataireEstRefuse(): void
    {
        $reponse = $this->poster('/documents/1/partages', [
            'action' => 'interne', 'cible_type' => 'compte', 'cible' => '0',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('destinataire', (string) $reponse->getBody());
    }

    /** @param array<string, string> $corps */
    private function poster(string $chemin, array $corps): ResponseInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest('POST', $chemin)->withParsedBody($corps);

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }
}
