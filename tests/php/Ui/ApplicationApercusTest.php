<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Apercu\RattrapageApercus;
use Ged\Kernel;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Ingestion\OfficeFictif;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Écran Application : le rattrapage des aperçus Office est une TÂCHE avec son bouton « Lancer »
 * (lot v5-apercu-office). L'écran est rendu par la route réelle ; l'oracle assène sur le HTML vu par
 * l'administrateur, pas sur le seul état du service.
 */
final class ApplicationApercusTest extends TestCase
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

    private function ecran(): string
    {
        $reponse = Kernel::creer(dirname(__DIR__, 3))->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/application?classique=1'));

        self::assertSame(200, $reponse->getStatusCode());

        return (string) $reponse->getBody();
    }

    public function testLEcranApplicationPorteLeLancementDuRattrapageDesApercus(): void
    {
        $html = $this->ecran();

        self::assertStringContainsString('Aperçus des documents Office', $html);
        self::assertStringContainsString('data-testid="apercus-rattrapage"', $html);
        self::assertStringContainsString('data-testid="apercus-lancer"', $html);
        self::assertStringContainsString('Lancer', $html);
    }

    public function testLeRattrapageTermineSAfficheSurLEcranApplication(): void
    {
        $depot = new DepotFichiers($this->config);
        $source = $this->pieceADeposer('note.docx', '');
        OfficeFictif::docx($source, '<w:p><w:r><w:t>Note fictive</w:t></w:r></w:p>');
        $depot->deposer($source, ['titre' => 'Note fictive', 'type' => 'Autre', 'statut' => 'a_controler', 'source' => 'test']);

        $service = new RattrapageApercus($this->config);
        $etat = $service->lancer('test');
        $service->avancer((int) $etat['id'], 10);

        $html = $this->ecran();

        self::assertStringContainsString('data-testid="apercus-etat"', $html);
        self::assertMatchesRegularExpression('/data-testid="apercus-etat"[^>]*>\s*(terminé|terminée|Terminé|Terminée)/u', $html);
    }
}
