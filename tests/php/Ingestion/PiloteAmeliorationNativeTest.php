<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion;

use Ged\Base;
use Ged\Config;
use Ged\Contrats\Depot;
use Ged\Ingestion\Amelioration;
use Ged\Ingestion\Decoupeur;
use Ged\Ingestion\Entree;
use Ged\Ingestion\Ocr\Chaine as ChaineOcr;
use Ged\Ingestion\Ocr\MoteurOcr;
use Ged\Ingestion\Ocr\Transport;
use Ged\Ingestion\Ocr\VisionCompatibleOpenAi;
use Ged\Ingestion\Pilote;
use Ged\Ingestion\Schema;
use Ged\Ingestion\Source;
use Ged\Ingestion\Travaux;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Régression RC locale : un PDF dont le texte a été lu nativement ne doit pas être remis dans la
 * file d'amélioration OCR par vision. Cette file est réservée aux scans sans texte ou lus par
 * Tesseract ; y mettre tout le fonds doublait les appels au modèle et remplaçait un texte fiable
 * par une transcription vision.
 */
final class PiloteAmeliorationNativeTest extends TestCase
{
    private PDO $pdo;
    private Config $config;
    private string $tmp;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'les tests ne touchent que gedv2_test');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        $this->pdo->exec('DROP TABLE IF EXISTS ingestion_ocr_amelioration, ingestion_travaux, ingestion_messages');
        Schema::installer($this->pdo);
        $this->tmp = sys_get_temp_dir() . '/gedv2-pilote-ocr-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/travail', 0775, true);
        putenv('OCR_VISION_URL=http://127.0.0.1:9/v1');
        putenv('OCR_VISION_MODELE=modele-vision-test');
        putenv('INGESTION_TRAVAIL=' . $this->tmp . '/travail');
    }

    public function testUnPdfTexteNatifNEntrePasDansLaFileVision(): void
    {
        $this->executerPilote(new DecoupeurTexteFige("FACTURE N° F-2026-01\nTotal TTC CHF 120.00"));

        self::assertSame(0, $this->nombreEnFile(), 'un texte natif ne part pas en vision');
    }

    public function testUnScanSansTexteEntreDansLaFileVision(): void
    {
        $this->executerPilote(new DecoupeurTexteFige(''));

        self::assertSame(1, $this->nombreEnFile(), 'un scan sans texte reste confié au moteur de vision');
    }

    private function executerPilote(Decoupeur $decoupeur): void
    {
        $fichier = $this->tmp . '/lot.pdf';
        file_put_contents($fichier, '%PDF-1.4 synthétique');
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

        $config = new Config(dirname(__DIR__, 3));
        $vision = new VisionCompatibleOpenAi($config, new TransportNul());
        $chaine = new ChaineOcr(new MoteurFigePilote(), new MoteurFigePilote(), null, $vision);
        $amelioration = new Amelioration($config, $this->pdo, new DepotRelatif(), $chaine, null);
        $pilote = new Pilote(new Travaux($this->pdo), [$source], $decoupeur, new DepotRelatif(), null,
            $this->tmp . '/travail', null, $chaine, $amelioration);
        $pilote->tic(5);
        $pilote->tic(5);
    }

    private function nombreEnFile(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ingestion_ocr_amelioration')->fetchColumn();
    }

    protected function tearDown(): void
    {
        putenv('OCR_VISION_URL');
        putenv('OCR_VISION_MODELE');
        putenv('INGESTION_TRAVAIL');
    }
}

/** Découpeur qui rend une pièce avec un texte imposé et aucune lecture OCR déclarée. */
final class DecoupeurTexteFige implements Decoupeur
{
    public function __construct(private readonly string $texte)
    {
    }

    public function decouper(string $fichier, string $dossierSortie): array
    {
        @mkdir($dossierSortie, 0775, true);
        $cible = $dossierSortie . '/piece.pdf';
        copy($fichier, $cible);

        return [['fichier' => $cible, 'pages' => [1], 'texte' => $this->texte, 'analyse' => []]];
    }
}

/** Dépôt minimal : identifiant 1 et chemin relatif lisible par la mise en file OCR. */
final class DepotRelatif implements Depot
{
    public function deposer(string $cheminFichier, array $metadonnees): int
    {
        return 1;
    }

    public function mettreAJour(int $idDocument, array $metadonnees, string $auteur, ?int $compte = null, bool $administrateur = false): void
    {
    }

    public function fiche(int $idDocument): ?array
    {
        return ['id' => 1, 'chemin_relatif' => '2026/Facture/Fictif SA/facture.pdf'];
    }

    public function lister(): array
    {
        return [];
    }

    public function cheminAbsolu(string $cheminRelatif): string
    {
        return $cheminRelatif;
    }
}

/** Moteur OCR figé local au test (aucun binaire). */
final class MoteurFigePilote implements MoteurOcr
{
    public function nom(): string
    {
        return 'figé';
    }

    public function disponible(): bool
    {
        return true;
    }

    public function lireFichier(string $fichier): ?array
    {
        return [''];
    }

    public function lirePage(string $fichier, int $page): ?string
    {
        return '';
    }

    public function pages(string $fichier): ?int
    {
        return 1;
    }
}

/** Transport HTTP nul : ce test n'appelle jamais le moteur de vision. */
final class TransportNul implements Transport
{
    public function appeler(string $methode, string $url, array $entetes, string $corps, int $delai): array
    {
        return ['code' => 503, 'corps' => '', 'expire' => false];
    }
}
