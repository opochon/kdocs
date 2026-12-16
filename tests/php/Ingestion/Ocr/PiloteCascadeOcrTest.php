<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion\Ocr;

require_once __DIR__ . '/SupportOcr.php';

use Ged\Base;
use Ged\Config;
use Ged\Contrats\Depot;
use Ged\Ingestion\Amelioration;
use Ged\Ingestion\Entree;
use Ged\Ingestion\Ocr\Chaine as ChaineOcr;
use Ged\Ingestion\Ocr\Disponibilite;
use Ged\Ingestion\Ocr\QualiteTexte;
use Ged\Ingestion\Ocr\VisionCompatibleOpenAi;
use Ged\Ingestion\Pilote;
use Ged\Ingestion\Schema;
use Ged\Ingestion\Source;
use Ged\Ingestion\Travaux;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Bout en bout de la cascade dans le pilote d'ingestion : un scan dont Tesseract suffit ne part
 * jamais en vision ni en file différée ; une page insuffisante est relue par LightOnOCR-2 pendant
 * la cascade ; si LightOnOCR-2 ne répond pas, le texte Tesseract est conservé et la pièce entre
 * dans la file de reprise (aucune perte).
 */
final class PiloteCascadeOcrTest extends TestCase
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
        $this->pdo->exec('DROP TABLE IF EXISTS ingestion_ocr_amelioration, ingestion_travaux, ingestion_messages');
        Schema::installer($this->pdo);
        $this->tmp = sys_get_temp_dir() . '/gedv2-cascade-pilote-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/travail', 0775, true);
        putenv('INGESTION_TRAVAIL=' . $this->tmp . '/travail');
    }

    public function testScanAvecTesseractSuffisantNePartNiEnVisionNiEnFile(): void
    {
        $transport = new TransportVariable(['vision inutile']);
        $depot = $this->executer(
            new MoteurCascade('texte du PDF', ['']),
            new MoteurCascade('Tesseract',
                ["FOURNISSEUR FICTIF SA\nFACTURE N° F-2026-01\nDate : 05.01.2026\nTotal TTC CHF 120.00"]),
            $transport,
        );

        self::assertSame(0, $transport->posts, 'aucun appel LightOnOCR-2 pour une page suffisante');
        $meta = $depot->meta;
        self::assertSame('Tesseract', $meta['ocr']['moteur'] ?? null);
        self::assertSame(0, $meta['ocr']['pages_vision'] ?? null);
        self::assertSame([], $meta['ocr']['pages_insuffisantes'] ?? null);
        self::assertSame(0, $this->nombreEnFile());
    }

    public function testScanInsuffisantEstReluParLightOnPendantLaCascade(): void
    {
        $repete = str_repeat("Article 1 : le client s engage a fournir les pieces necessaires.\n", 8);
        $transport = new TransportVariable(
            ["FOURNISSEUR FICTIF SA\nFACTURE N° F-2026-01\nDate : 05.01.2026\nTotal TTC CHF 120.00"]);
        $depot = $this->executer(
            new MoteurCascade('texte du PDF', ['']),
            new MoteurCascade('Tesseract', [$repete]),
            $transport,
        );

        self::assertSame(1, $transport->posts);
        $meta = $depot->meta;
        self::assertSame('moteur local', $meta['ocr']['moteur'] ?? null);
        self::assertSame('modele-vision-test', $meta['ocr']['modele_vision'] ?? null);
        self::assertSame(1, $meta['ocr']['pages_vision'] ?? null);
        self::assertStringContainsString('Total TTC CHF 120.00', (string) ($meta['texte'] ?? ''));
        self::assertSame(0, $this->nombreEnFile(), 'LightOnOCR-2 a répondu : rien à reprendre plus tard');
    }

    public function testLightOnSansReponseConserveLeTexteEtMetEnFilePourReprise(): void
    {
        $repete = str_repeat("Article 1 : le client s engage a fournir les pieces necessaires.\n", 8);
        $transport = new TransportVariable(['jamais']);
        $transport->panne = true;
        $depot = $this->executer(
            new MoteurCascade('texte du PDF', ['']),
            new MoteurCascade('Tesseract', [$repete]),
            $transport,
        );

        $meta = $depot->meta;
        self::assertSame('Tesseract', $meta['ocr']['moteur'] ?? null);
        self::assertStringContainsString('Article 1', (string) ($meta['texte'] ?? ''), 'aucune perte de texte');
        self::assertSame([1], $meta['ocr']['pages_insuffisantes'] ?? null);
        self::assertSame(1, $this->nombreEnFile(), 'la page insuffisante reste reprise plus tard');
    }

    private function executer(MoteurCascade $natif, MoteurCascade $tesseract, TransportVariable $transport): DepotCascade
    {
        $fichier = $this->tmp . '/lot.pdf';
        copy(dirname(__DIR__, 3) . '/corpus/classement-eval/pdf/003.pdf', $fichier);
        $url = 'http://127.0.0.1:9' . random_int(1000, 9999) . '/v1';
        putenv('OCR_VISION_URL=' . $url);
        putenv('OCR_VISION_MODELE=modele-vision-test');
        putenv('OCR_VISION_RAISONNEMENT=off');
        Disponibilite::oublier('vision:' . $url);
        $config = new Config(dirname(__DIR__, 4));
        $vision = new VisionCompatibleOpenAi($config, $transport);
        $chaine = new ChaineOcr($natif, $tesseract, null, $vision, new QualiteTexte());
        $depot = new DepotCascade();
        $amelioration = new Amelioration($config, $this->pdo, $depot, $chaine, null);
        $source = new class ($fichier) implements Source {
            private bool $servi = false;

            public function __construct(private readonly string $fichier)
            {
            }

            /** @return list<Entree> */
            public function relever(): array
            {
                if ($this->servi) {
                    return [];
                }
                $this->servi = true;

                return [new Entree($this->fichier, 'dossier', 'lot.pdf')];
            }
        };
        $pilote = new Pilote(new Travaux($this->pdo), [$source], new DecoupeurFige(''), $depot, null,
            $this->tmp . '/travail', null, $chaine, $amelioration);
        $pilote->tic(5);
        $pilote->tic(5);
        $pilote->tic(5);

        return $depot;
    }

    private function nombreEnFile(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ingestion_ocr_amelioration')->fetchColumn();
    }

    protected function tearDown(): void
    {
        putenv('OCR_VISION_URL');
        putenv('OCR_VISION_MODELE');
        putenv('OCR_VISION_RAISONNEMENT');
        putenv('INGESTION_TRAVAIL');
    }
}

/** Dépôt minimal qui garde les métadonnées déposées et un chemin relatif lisible. */
final class DepotCascade implements Depot
{
    /** @var array<string, mixed> */
    public array $meta = [];
    /** @var array<string, mixed> */
    private array $fiche = [];

    public function deposer(string $cheminFichier, array $metadonnees): int
    {
        $this->meta = $metadonnees;
        $this->fiche = ['id' => 1, 'chemin_relatif' => '2026/Facture/Fictif SA/facture.pdf',
            'nom' => 'facture.pdf', 'meta' => $metadonnees];

        return 1;
    }

    public function mettreAJour(int $idDocument, array $metadonnees, string $auteur, ?int $compte = null, bool $administrateur = false): void
    {
    }

    public function fiche(int $idDocument): ?array
    {
        return $this->fiche === [] ? null : $this->fiche;
    }

    public function lister(): array
    {
        return [];
    }

    public function cheminAbsolu(string $cheminRelatif): string
    {
        return sys_get_temp_dir() . '/' . $cheminRelatif;
    }
}
