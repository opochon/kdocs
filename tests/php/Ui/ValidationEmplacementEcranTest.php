<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle HTTP des emplacements de l'écran Application : une saisie vide ou un état inconnu est
 * refusé 422 nommé, avant toute écriture.
 */
final class ValidationEmplacementEcranTest extends TestCase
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

    public function testUnEmplacementSansNomEstRefuse(): void
    {
        $reponse = $this->poster('/application/emplacement', [
            'action' => 'ajouter', 'nom' => '', 'chemin' => 'Clients',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('Le champ nom est obligatoire.', (string) $reponse->getBody());
    }

    public function testUnEtatDEmplacementInconnuEstRefuse(): void
    {
        $reponse = $this->poster('/application/emplacement', [
            'action' => 'actif', 'id' => '1', 'valeur' => 'peut-être',
        ]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('valeurs autorisées', (string) $reponse->getBody());
    }

    /** @param array<string, string> $corps */
    private function poster(string $chemin, array $corps): ResponseInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest('POST', $chemin)->withParsedBody($corps);

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }
}
