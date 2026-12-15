<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion\Ocr;

require_once __DIR__ . '/SupportOcr.php';

use Ged\Config;
use Ged\Ingestion\Ocr\Chaine;
use Ged\Ingestion\Ocr\Cmd4;
use Ged\Ingestion\Ocr\Disponibilite;
use Ged\Ingestion\Ocr\Transport;
use Ged\Ingestion\Ocr\VisionCompatibleOpenAi;
use PHPUnit\Framework\TestCase;

/**
 * Point 1 : le contrat des moteurs de lecture et la chaîne de choix.
 * Niveau 0 : texte natif, puis Tesseract. Niveau 1 : vision compatible OpenAI, une page par appel.
 * Aucun binaire ni réseau réel n'est requis : les moteurs et le transport sont injectés.
 */
final class ChaineOcrTest extends TestCase
{
    private Config $config;
    private string $tmp;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 4));
        $this->tmp = sys_get_temp_dir() . '/gedv2-chaine-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0775, true);
    }

    public function testLeTexteNatifPrimeEtTesseractNEstPasAppele(): void
    {
        $fichier = $this->tmp . '/natif.pdf';
        file_put_contents($fichier, '%PDF-1.4 texte');
        $natif = new MoteurFige('texte du PDF', ['Facture native']);
        $tesseract = new MoteurFige('Tesseract', ['bruit OCR']);
        $chaine = new Chaine($natif, $tesseract);

        $lecture = $chaine->niveau0($fichier);

        self::assertSame('Facture native', $lecture['texte']);
        self::assertSame('texte du PDF', $lecture['moteur']);
        self::assertSame(0, $tesseract->appels, 'Tesseract ne sert que si le texte natif est vide');
    }

    public function testTesseractPrendLeRelaisQuandLeTexteNatifEstVide(): void
    {
        $fichier = $this->tmp . '/scan.pdf';
        file_put_contents($fichier, '%PDF-1.4 image');
        $tesseract = new MoteurFige('Tesseract', ['Montant 9.45', 'Suite']);
        $chaine = new Chaine(new MoteurFige('texte du PDF', ['']), $tesseract);

        $lecture = $chaine->niveau0($fichier);

        self::assertSame("Montant 9.45\nSuite", $lecture['texte']);
        self::assertSame('Tesseract', $lecture['moteur']);
        self::assertSame(1, $tesseract->appels);
    }

    public function testLaVisionEnvoieUnePagePngEnBase64AvecLeDelaiDeCentVingtSecondes(): void
    {
        $config = $this->configAvecVision();
        $transport = new TransportFige('Paye le 26.01.26');
        Disponibilite::oublier('vision:' . $config->get('OCR_VISION_URL'));
        $vision = new VisionCompatibleOpenAi($config, $transport);
        $pdf = $this->pdfUnePage($this->tmp . '/scan.pdf');

        self::assertTrue($vision->disponible());
        $texte = $vision->lirePage($pdf, 1);

        self::assertSame('Paye le 26.01.26', $texte);
        $post = $transport->dernierPost();
        self::assertNotNull($post);
        self::assertSame(120, $post['delai']);
        $corps = json_decode($post['corps'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('modele-vision-test', $corps['model']);
        self::assertSame(2048, $corps['max_tokens']);
        self::assertSame(['enable_thinking' => false], $corps['chat_template_kwargs'] ?? null,
            'un OCR transcrit sans raisonnement : LightOnOCR renvoie sinon tout dans reasoning_content');
        $url = $corps['messages'][0]['content'][1]['image_url']['url'];
        self::assertStringStartsWith('data:image/png;base64,', $url);
        self::assertGreaterThan(1000, strlen($url), 'l’image rendue est bien transmise en base64');
    }

    public function testLaVisionRelitLeTexteDansReasoningContentQuandContentEstVide(): void
    {
        $config = $this->configAvecVision();
        $transport = new TransportFige('', 'Transcription dans le raisonnement');
        Disponibilite::oublier('vision:' . $config->get('OCR_VISION_URL'));
        $vision = new VisionCompatibleOpenAi($config, $transport);
        $pdf = $this->pdfUnePage($this->tmp . '/scan-raisonnement.pdf');

        self::assertSame('Transcription dans le raisonnement', $vision->lirePage($pdf, 1));
    }

    public function testLaVisionRespecteLeReglageDuRaisonnementEtDesJetons(): void
    {
        $config = $this->configAvecVision();
        putenv('OCR_VISION_RAISONNEMENT=on');
        putenv('OCR_VISION_MAX_TOKENS=4096');
        $transport = new TransportFige('Texte OCR');
        Disponibilite::oublier('vision:' . $config->get('OCR_VISION_URL'));
        $vision = new VisionCompatibleOpenAi($config, $transport);
        $pdf = $this->pdfUnePage($this->tmp . '/scan-options.pdf');

        self::assertSame('Texte OCR', $vision->lirePage($pdf, 1));
        $post = $transport->dernierPost();
        self::assertNotNull($post);
        $corps = json_decode($post['corps'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['enable_thinking' => true], $corps['chat_template_kwargs'] ?? null);
        self::assertSame(4096, $corps['max_tokens']);
    }

    public function testLaDisponibiliteDeLaVisionEstMiseEnCacheSoixanteSecondes(): void
    {
        $config = $this->configAvecVision();
        $transport = new TransportFige('peu importe');
        Disponibilite::oublier('vision:' . $config->get('OCR_VISION_URL'));
        $vision = new VisionCompatibleOpenAi($config, $transport);

        self::assertTrue($vision->disponible());
        self::assertTrue($vision->disponible());
        self::assertSame(1, $transport->nombreGets(), 'la sonde /health n’est pas rejouée dans la minute');
    }

    public function testCmd4AbsentNeCasseRien(): void
    {
        putenv('CMD4_RACINE=/chemin/inexistant');
        putenv('CMD4_PRODUIT=/chemin/inexistant');
        try {
            $cmd4 = new Cmd4($this->config);
            self::assertFalse($cmd4->disponible());
            self::assertNull($cmd4->lireFichier($this->tmp . '/scan.pdf'));
        } finally {
            putenv('CMD4_RACINE');
            putenv('CMD4_PRODUIT');
        }
    }

    private function configAvecVision(): Config
    {
        $url = 'http://127.0.0.1:9' . random_int(1000, 9999) . '/v1';
        putenv('OCR_VISION_URL=' . $url);
        putenv('OCR_VISION_MODELE=modele-vision-test');
        putenv('OCR_VISION_CLE=');

        return new Config(dirname(__DIR__, 4));
    }

    protected function tearDown(): void
    {
        putenv('OCR_VISION_URL');
        putenv('OCR_VISION_MODELE');
        putenv('OCR_VISION_CLE');
        putenv('OCR_VISION_RAISONNEMENT');
        putenv('OCR_VISION_MAX_TOKENS');
    }

    private function pdfUnePage(string $fichier): string
    {
        $flux = "BT /F1 12 Tf 20 100 Td (Page scannee fictive) Tj ET\n";
        $objets = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 200] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
            4 => "<< /Length " . strlen($flux) . " >>\nstream\n$flux\nendstream",
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        foreach ($objets as $numero => $objet) {
            $pdf .= "$numero 0 obj\n$objet\nendobj\n";
        }
        $pdf .= "trailer\n<< /Root 1 0 R >>\n%%EOF";
        file_put_contents($fichier, $pdf);

        return $fichier;
    }
}

/** Transport simulé : sonde GET et réponse de vision POST, sans réseau. */
final class TransportFige implements Transport
{
    /** @var list<array{methode:string, url:string, corps:string, delai:int}> */
    public array $appels = [];

    public function __construct(private readonly string $contenu, private readonly ?string $raisonnement = null)
    {
    }

    public function appeler(string $methode, string $url, array $entetes, string $corps, int $delai): array
    {
        $this->appels[] = ['methode' => $methode, 'url' => $url, 'corps' => $corps, 'delai' => $delai];
        if ($methode === 'GET') {
            return ['code' => 200, 'corps' => '{}', 'expire' => false];
        }

        $message = ['content' => $this->contenu];
        if ($this->raisonnement !== null) {
            $message['reasoning_content'] = $this->raisonnement;
        }

        return ['code' => 200, 'corps' => (string) json_encode([
            'choices' => [['message' => $message]],
        ], JSON_UNESCAPED_UNICODE), 'expire' => false];
    }

    /** @return array{methode:string, url:string, corps:string, delai:int}|null */
    public function dernierPost(): ?array
    {
        foreach (array_reverse($this->appels) as $appel) {
            if ($appel['methode'] === 'POST') {
                return $appel;
            }
        }

        return null;
    }

    public function nombreGets(): int
    {
        return count(array_filter($this->appels, static fn (array $a): bool => $a['methode'] === 'GET'));
    }
}
