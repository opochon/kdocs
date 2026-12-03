<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion\Ocr;

require_once __DIR__ . '/SupportOcr.php';

use Ged\Base;
use Ged\Config;
use Ged\Ingestion\Amelioration;
use Ged\Ingestion\Executant;
use Ged\Ingestion\Ocr\Chaine;
use Ged\Ingestion\Ocr\Disponibilite;
use Ged\Ingestion\Ocr\VisionCompatibleOpenAi;
use Ged\Ingestion\Schema;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Point 2 : le document est ingéré avec le texte du niveau 0, puis un tour de tâche améliore au plus
 * N pages (défaut 4), page par page, sans jamais dépasser le budget. Le texte remplacé est versionné
 * dans le `.meta.json` et le reclassement n'écrase pas une validation humaine.
 */
final class AmeliorationTest extends TestCase
{
    private PDO $pdo;
    private Config $config;
    private string $tmp;
    private string $url;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 4));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'les tests ne touchent que gedv2_test');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        $this->pdo->exec('DROP TABLE IF EXISTS ingestion_ocr_amelioration');
        Schema::installer($this->pdo);
        $this->tmp = sys_get_temp_dir() . '/gedv2-amel-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/travail', 0775, true);
        file_put_contents($this->tmp . '/doc-1.png', 'image synthetique');
        $this->url = 'http://127.0.0.1:9' . random_int(1000, 9999) . '/v1';
        putenv('OCR_VISION_URL=' . $this->url);
        putenv('OCR_VISION_MODELE=modele-vision-test');
        putenv('INGESTION_TRAVAIL=' . $this->tmp . '/travail');
        Disponibilite::oublier('vision:' . $this->url);
    }

    public function testUnTourTraiteUneSeulePagePuisReprendAuTourSuivant(): void
    {
        $depot = $this->depotAvecDocument(1);
        $transport = new TransportVariable(['Paye le 26.01.26', 'Total 945.00']);
        $amelioration = $this->amelioration($depot, $transport);

        self::assertSame(2, $amelioration->mettreEnFile(1, 'doc-1.png', 2));

        $premier = $amelioration->traiter(1, 10);
        self::assertSame(1, $premier['pages'], 'OCR_VISION_PAGES_PAR_TOUR borne le tour');
        self::assertSame(0, $premier['documents'], 'rien à remplacer tant que toutes les pages ne sont pas lues');
        self::assertSame(1, $premier['restant']);

        $second = $amelioration->traiter(1, 10);
        self::assertSame(1, $second['pages']);
        self::assertSame(1, $second['documents']);
        self::assertSame(0, $second['restant']);

        $meta = $depot->metas[1];
        self::assertStringContainsString('Paye le 26.01.26', (string) $meta['texte']);
        self::assertStringContainsString('Total 945.00', (string) $meta['texte']);
        self::assertCount(1, $meta['ocr_ameliorations']);
        self::assertSame('moteur local', $meta['ocr_ameliorations'][0]['moteur']);
        self::assertSame('modele-vision-test', $meta['ocr_ameliorations'][0]['modele']);
        self::assertSame('Facture', $meta['type'], 'le texte amélioré est reclassé');
        self::assertSame('valide', $meta['statut']);
        self::assertNotNull(Executant::depuisConfig($this->config)->dernierOcr());
    }

    public function testUnClassementValideParUnHumainNEstJamaisEcrase(): void
    {
        $depot = $this->depotAvecDocument(1, [
            'type' => 'Contrat',
            'statut' => 'valide',
            'classement' => ['source' => 'humain', 'confiance' => 1.0, 'preuve' => 'validation humaine'],
        ]);
        $amelioration = $this->amelioration($depot, new TransportVariable(['Texte ameliore']));

        $amelioration->mettreEnFile(1, 'doc-1.png', 1);
        $bilan = $amelioration->traiter(1, 10);

        self::assertSame(1, $bilan['documents']);
        $meta = $depot->metas[1];
        self::assertSame('Contrat', $meta['type'], 'un humain a tranché : le type ne bouge pas');
        self::assertSame('valide', $meta['statut']);
        self::assertSame('Facture', $meta['proposition_reclassement']['type'], 'la proposition reste visible');
    }

    public function testUnMoteurLentNEtFaitPasAttendrePlusQueLeBudgetDuTour(): void
    {
        $depot = $this->depotAvecDocument(1);
        $transport = new TransportVariable(['page']);
        $transport->latence = 0.45;
        $amelioration = $this->amelioration($depot, $transport);

        $amelioration->mettreEnFile(1, 'doc-1.png', 6);
        $debut = microtime(true);
        $bilan = $amelioration->traiter(6, 1);
        $duree = microtime(true) - $debut;

        self::assertLessThan(1.8, $duree, 'un tour ne dure pas plus que son budget, moteur lent compris');
        self::assertLessThan(6, $bilan['pages'], 'toutes les pages ne sont pas lues dans un budget d’une seconde');
        self::assertGreaterThan(0, $bilan['restant'], 'les pages restantes sont reprises plus tard');
    }

    public function testUnMoteurEnPanneSauteLeTourSansPerdreLaFile(): void
    {
        $depot = $this->depotAvecDocument(1);
        $transport = new TransportVariable(['page']);
        $transport->panne = true;
        $amelioration = $this->amelioration($depot, $transport);
        $amelioration->mettreEnFile(1, 'doc-1.png', 1);

        $bilan = $amelioration->traiter(4, 10);

        self::assertSame(0, $bilan['pages']);
        self::assertSame('moteur de vision sans réponse', $bilan['arrete']);
        self::assertSame(1, $bilan['restant'], 'la page attend le prochain tour');

        $transport->panne = false;
        $reprise = $amelioration->traiter(4, 10);
        self::assertSame(1, $reprise['documents']);
        self::assertSame(0, $reprise['restant']);
    }

    private function amelioration(DepotFiche $depot, TransportVariable $transport): Amelioration
    {
        $vision = new VisionCompatibleOpenAi($this->config, $transport);
        $chaine = new Chaine(new MoteurFige('texte du PDF', ['']), null, null, $vision);
        $classeur = new ClasseurFige([
            'titre' => 'Facture test', 'type' => 'Facture', 'emetteur' => 'Atelier Fictif SA',
            'date' => '2026-01-26', 'montant' => 945.0, 'etiquettes' => [], 'confiance' => 0.95,
            'source' => 'ia', 'preuve' => 'ia + facture', 'valide' => true, 'raison' => null,
        ]);

        return new Amelioration($this->config, $this->pdo, $depot, $chaine, $classeur);
    }

    /** @param array<string, mixed> $surcharge */
    private function depotAvecDocument(int $id, array $surcharge = []): DepotFiche
    {
        $depot = new DepotFiche($this->tmp);
        $depot->poser($id, array_merge([
            'titre' => 'Scan fictif',
            'texte' => 'texte Tesseract approximatif',
            'statut' => 'a_controler',
            'ocr' => ['moteur' => 'Tesseract', 'pages' => 1],
            'classement' => ['source' => 'regle', 'confiance' => 0.4, 'preuve' => 'facture'],
        ], $surcharge), 'doc-1.png');

        return $depot;
    }

    protected function tearDown(): void
    {
        putenv('OCR_VISION_URL');
        putenv('OCR_VISION_MODELE');
        putenv('INGESTION_TRAVAIL');
    }
}
