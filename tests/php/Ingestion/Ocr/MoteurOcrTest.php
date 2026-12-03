<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion\Ocr;

require_once __DIR__ . '/SupportOcr.php';

use Ged\Base;
use Ged\Classement\Schema as SchemaClassement;
use Ged\Config;
use Ged\Ingestion\Ocr\Chaine;
use Ged\Ingestion\Pilote;
use Ged\Ingestion\Schema;
use Ged\Ingestion\SourceDossier;
use Ged\Ingestion\Travaux;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Oracle d'intégration du point 1 : CMD v4 absent et aucun moteur IA ne transforment jamais un PDF
 * image en erreur. La pièce est ingérée et rangée « à contrôler ».
 */
final class MoteurOcrTest extends TestCase
{
    private PDO $pdo;
    private Config $config;
    private string $tmp;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 4));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'les tests ne touchent que gedv2_test');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        $this->pdo->exec('DROP TABLE IF EXISTS ingestion_travaux, ingestion_messages');
        Schema::installer($this->pdo);
        SchemaClassement::installer($this->pdo);
        $this->tmp = sys_get_temp_dir() . '/gedv2-ocr-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/entree', 0775, true);
    }

    public function testAucunMoteurNiCmd4NeMetUnPdfImageEnErreur(): void
    {
        file_put_contents($this->tmp . '/entree/scan.pdf', '%PDF-1.4 image');
        $depot = new DepotMemoire();
        $chaine = new Chaine(new MoteurFige('texte du PDF', ['']));
        $pilote = new Pilote(new Travaux($this->pdo),
            [new SourceDossier($this->tmp . '/entree', $this->tmp . '/travail/recus', $this->tmp . '/etat.json')],
            new DecoupeurFige(''), $depot, null, $this->tmp . '/travail', null, $chaine);

        $pilote->tic(5);
        $bilan = $pilote->tic(5);
        $pilote->tic(5);

        self::assertSame(0, $bilan['erreurs'], 'un PDF image sans moteur n’est jamais une erreur');
        self::assertCount(1, $depot->deposes);
        self::assertSame('a_controler', $depot->deposes[0]['meta']['statut']);
        self::assertSame('aucun', $depot->deposes[0]['meta']['ocr']['moteur'] ?? null);
    }
}
