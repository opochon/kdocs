<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle HTTP des RÉGLAGES d'une vue enregistrée (`POST /vues/{id}`) : un champ affiché, un mode ou
 * une taille de page hors liste est refusé 422 avant l'écriture. La création d'une vue a son oracle
 * dans `ValidationEcransTest`.
 */
final class ValidationVuesReglagesEcranTest extends TestCase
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

    public function testUnModeDAffichageInconnuEstRefuseALaModificationDUneVue(): void
    {
        $reponse = $this->poster('/vues/1', ['display_mode' => 'mosaïque']);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('mode d’affichage', (string) $reponse->getBody());
        self::assertStringContainsString('valeurs autorisées', (string) $reponse->getBody());
    }

    public function testUneTailleDePageNonNumeriqueEstRefuseeALaModificationDUneVue(): void
    {
        $reponse = $this->poster('/vues/1', ['page_size' => 'cinquante']);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('taille de page', (string) $reponse->getBody());
        self::assertStringContainsString('nombre', (string) $reponse->getBody());
    }

    public function testUnChampAfficheInconnuEstRefuseALaModificationDUneVue(): void
    {
        $reponse = $this->poster('/vues/1', ['display_fields' => ['prix_imaginaire']]);

        self::assertSame(422, $reponse->getStatusCode());
        self::assertStringContainsString('prix_imaginaire', (string) $reponse->getBody());
    }

    /** @param array<string, mixed> $corps */
    private function poster(string $chemin, array $corps): ResponseInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest('POST', $chemin)->withParsedBody($corps);

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }
}
