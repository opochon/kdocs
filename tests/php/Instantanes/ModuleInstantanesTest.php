<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Instantanes\DepotInstantanes;
use Ged\Kernel;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Les routes de l'écran : prendre, relever, rétention, restaurer, aperçu et export, sans 500 muet. */
final class ModuleInstantanesTest extends TestCase
{
    use SupportInstantanes;

    private string|false $securiteAvant;

    protected function setUp(): void
    {
        $this->setUpInstantanes();
        $this->securiteAvant = getenv('SECURITE_DOSSIER');
        putenv('SECURITE_DOSSIER=' . $this->bac . '/securite');
        mkdir($this->bac . '/securite', 0775, true);
        file_put_contents($this->bac . '/securite/audit.ndjson',
            json_encode(['horodatage' => '2026-12-05T08:05:00+00:00', 'action' => 'depot_document',
                'utilisateur' => 'scanner', 'contexte' => ['chemin' => '2026/scan.pdf', 'source' => 'scanner']],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    }

    protected function tearDown(): void
    {
        $this->securiteAvant === false ? putenv('SECURITE_DOSSIER') : putenv('SECURITE_DOSSIER=' . $this->securiteAvant);
        $this->tearDownInstantanes();
    }

    /** @param array<string,mixed> $corps */
    private function poster(string $chemin, array $corps = []): \Psr\Http\Message\ResponseInterface
    {
        $app = Kernel::creer(dirname(__DIR__, 3));

        return $app->handle((new ServerRequestFactory())->createServerRequest('POST', $chemin)->withParsedBody($corps));
    }

    private function lire(string $chemin): \Psr\Http\Message\ResponseInterface
    {
        return Kernel::creer(dirname(__DIR__, 3))->handle((new ServerRequestFactory())->createServerRequest('GET', $chemin));
    }

    public function testPrendreReleverEtReglerLaRetentionParPost(): void
    {
        $reponse = $this->poster('/instantanes/prendre');
        self::assertSame(303, $reponse->getStatusCode());
        self::assertStringContainsString('instantane=', $reponse->getHeaderLine('Location'));
        $registre = (new DepotInstantanes($this->config(), new ExecuteurFactice('Linux'), new HorlogeFigee()))->registre();
        self::assertCount(1, $registre);

        $relever = $this->poster('/instantanes/relever');
        self::assertSame(303, $relever->getStatusCode());
        self::assertFileExists($this->depotRoot() . '/etat-courant.json');

        $retention = $this->poster('/instantanes/retention', ['nombre_max' => 5, 'jours' => 10, 'planification' => 'quotidienne']);
        self::assertSame(303, $retention->getStatusCode());
        $config = json_decode((string) file_get_contents($this->depotRoot() . '/config.json'), true);
        self::assertSame(5, $config['nombre_max'] ?? null);
    }

    public function testRestaurerParPostEtRelireLApercu(): void
    {
        $this->ecrire('2026/Facture/a.txt', 'version un');
        $depot = new DepotInstantanes($this->config(), new ExecuteurFactice('Linux'), new HorlogeFigee());
        $entree = $depot->creer('olivia', 'applicatif');
        $this->ecrire('2026/Facture/a.txt', 'version deux');

        $reponse = $this->poster('/instantanes/restaurer', [
            'origine' => 'instantane',
            'instantane' => (string) $entree['id'],
            'chemins' => ['2026/Facture/a.txt'],
        ]);
        self::assertSame(303, $reponse->getStatusCode());
        self::assertStringContainsString('succes=', $reponse->getHeaderLine('Location'));
        self::assertSame('version un', (string) file_get_contents($this->racine() . '/2026/Facture/a.txt'));

        $apercu = $this->lire('/instantanes/fichier?instantane=' . rawurlencode((string) $entree['id']) . '&chemin=' . rawurlencode('2026/Facture/a.txt'));
        self::assertSame(200, $apercu->getStatusCode());
        self::assertSame('version un', (string) $apercu->getBody());
    }

    public function testExportCsvEtPageRepondent(): void
    {
        $csv = $this->lire('/instantanes/rapport.csv');
        self::assertSame(200, $csv->getStatusCode());
        self::assertStringContainsString('text/csv', $csv->getHeaderLine('Content-Type'));
        self::assertStringContainsString('Quand;Quoi;Dossier;Action;Qui;Par', (string) $csv->getBody());
        self::assertStringContainsString('2026/scan.pdf', (string) $csv->getBody());

        $page = $this->lire('/instantanes');
        self::assertSame(200, $page->getStatusCode());
    }

    public function testVerifierLAuditEtApercuSansSelectionRepondentParUnRetourNomme(): void
    {
        $verifier = $this->poster('/instantanes/audit/verifier');
        self::assertSame(303, $verifier->getStatusCode());
        self::assertStringContainsString('/instantanes?onglet=activite', $verifier->getHeaderLine('Location'));
        self::assertMatchesRegularExpression('/(succes|erreur)=/', $verifier->getHeaderLine('Location'));

        $apercu = $this->lire('/instantanes/apercu');
        self::assertSame(303, $apercu->getStatusCode());
        $location = urldecode($apercu->getHeaderLine('Location'));
        self::assertStringContainsString('erreur=', $location);
        self::assertStringContainsString('aucun changement', $location);
    }
}
