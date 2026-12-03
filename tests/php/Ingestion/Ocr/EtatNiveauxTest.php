<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion\Ocr;

use Ged\Base;
use Ged\Classement\Schema as SchemaClassement;
use Ged\Config;
use Ged\Ingestion\EtatNiveaux;
use Ged\Ingestion\MarqueurNiveaux;
use Ged\Ingestion\Ocr\Disponibilite;
use Ged\Ingestion\Ocr\Transport;
use Ged\Ingestion\Ocr\VisionCompatibleOpenAi;
use Ged\Ingestion\Schema;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Point 6 : l'écran de suivi montre, pour chaque niveau, configuré / disponible / dernier appel /
 * file en attente, en vocabulaire utilisateur (aucune commande technique).
 */
final class EtatNiveauxTest extends TestCase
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
        $this->pdo->exec('DROP TABLE IF EXISTS ingestion_ocr_amelioration, classement_expertise, classement_choix');
        Schema::installer($this->pdo);
        SchemaClassement::installer($this->pdo);
        $this->tmp = sys_get_temp_dir() . '/gedv2-etat-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0775, true);
        putenv('INGESTION_TRAVAIL=' . $this->tmp);
        putenv('OCR_VISION_URL');
        putenv('OCR_VISION_MODELE');
        putenv('IA_NUAGE=0');
        putenv('CMD4_RACINE=/chemin/inexistant');
        putenv('CMD4_PRODUIT=/chemin/inexistant');
    }

    public function testLesQuatreNiveauxSontVisiblesEnVocabulaireUtilisateur(): void
    {
        $lignes = (new EtatNiveaux($this->config, $this->pdo))->tous();

        self::assertCount(4, $lignes);
        self::assertSame(['niveau_0', 'niveau_1', 'niveau_2', 'decoupe_cmd4'], array_column($lignes, 'niveau'));
        foreach ($lignes as $ligne) {
            foreach (['libelle', 'configure', 'disponible', 'etat', 'dernier_appel', 'dernier_appel_lisible', 'file', 'message'] as $cle) {
                self::assertArrayHasKey($cle, $ligne);
            }
            self::assertStringNotContainsString('curl', strtolower((string) $ligne['message']));
            self::assertStringNotContainsString('OCR_VISION', (string) $ligne['message']);
            self::assertStringNotContainsString('IA_NUAGE', (string) $ligne['message']);
        }
        self::assertTrue($lignes[0]['disponible'], 'le niveau 0 est toujours actif');
        self::assertFalse($lignes[1]['configure'], 'le moteur local est facultatif');
        self::assertFalse($lignes[2]['configure'], 'le nuage est coupé par défaut');
        self::assertFalse($lignes[3]['configure'], 'CMD v4 est facultatif');
        self::assertSame('jamais', $lignes[1]['dernier_appel_lisible']);
    }

    public function testDernierAppelEtFileEnAttenteSontAffiches(): void
    {
        MarqueurNiveaux::depuisConfig($this->config)->noter('vision', 'ok', ['pages' => 2]);
        $this->pdo->prepare("INSERT INTO ingestion_ocr_amelioration (document_id, chemin_relatif, page) VALUES (7, 'doc.pdf', 1)")
            ->execute();

        $lignes = (new EtatNiveaux($this->config, $this->pdo))->tous();
        $niveau1 = $lignes[1];

        self::assertSame(1, $niveau1['file']);
        self::assertNotSame('jamais', $niveau1['dernier_appel_lisible']);
        self::assertNotSame('jamais', $niveau1['dernier_appel']);
    }

    public function testUnMoteurLocalConnuDisponibleEstAfficheSansSondeSurLEcran(): void
    {
        $url = 'http://127.0.0.1:9' . random_int(1000, 9999) . '/v1';
        putenv('OCR_VISION_URL=' . $url);
        putenv('OCR_VISION_MODELE=modele-vision-test');
        $transport = new class implements Transport {
            public int $sondes = 0;

            public function appeler(string $methode, string $url, array $entetes, string $corps, int $delai): array
            {
                $this->sondes++;

                return ['code' => 200, 'corps' => '{}', 'expire' => false];
            }
        };
        $vision = new VisionCompatibleOpenAi($this->config, $transport);
        Disponibilite::oublier($vision->cleDisponibilite());
        self::assertTrue($vision->disponible(), 'le moteur est sondé par un traitement');
        $apresSonde = $transport->sondes;

        $lignes = (new EtatNiveaux($this->config, $this->pdo))->tous();

        self::assertTrue($lignes[1]['disponible'], 'l’état connu est affiché');
        self::assertSame($apresSonde, $transport->sondes, 'un écran ne lance aucune sonde réseau');
    }

    protected function tearDown(): void
    {
        foreach (['INGESTION_TRAVAIL', 'OCR_VISION_URL', 'OCR_VISION_MODELE', 'IA_NUAGE', 'CMD4_RACINE', 'CMD4_PRODUIT'] as $cle) {
            putenv($cle);
        }
    }
}
