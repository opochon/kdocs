<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion\Ocr;

use Ged\Config;
use Ged\Ingestion\Ocr\Tesseract;
use PHPUnit\Framework\TestCase;

/**
 * Constat 9 de la recette : une photo déposée depuis le téléphone était lue (Tesseract) puis
 * SUPPRIMÉE par la lecture elle-même — `RenduPage::png()` rend une image en rendant son propre
 * chemin, et l'appelant l'effaçait comme un PNG temporaire. Le lot était découpé mais le rangement
 * ne trouvait plus `pieces/<id>/piece-1.jpg`.
 *
 * L'oracle vérifie l'invariant utile à l'utilisateur : après lecture d'une image, la pièce est
 * toujours là. Il est sauté si Tesseract n'est pas installé (le produit sait alors ingérer sans OCR).
 */
final class TesseractImageTest extends TestCase
{
    private Config $config;
    private string $tmp;
    private string|false $languesAvant;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 4));
        $this->tmp = sys_get_temp_dir() . '/gedv2-tessimage-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0775, true);
        $this->languesAvant = getenv('TESSERACT_LANGUES');
        // Le poste de test peut n'avoir que l'anglais : une langue absente ferait échouer Tesseract
        // pour une raison qui n'a rien à voir avec l'invariant vérifié.
        putenv('TESSERACT_LANGUES=eng');
    }

    protected function tearDown(): void
    {
        $this->languesAvant === false ? putenv('TESSERACT_LANGUES') : putenv('TESSERACT_LANGUES=' . $this->languesAvant);
        foreach (glob($this->tmp . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->tmp);
    }

    public function testLaLectureDUneImageNeSupprimePasLaPiece(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('GD absent : image de test impossible');
        }
        $image = imagecreatetruecolor(600, 800);
        if ($image === false) {
            self::markTestSkipped('GD indisponible');
        }
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagestring($image, 5, 40, 60, 'FACTURE PHOTO 2026', imagecolorallocate($image, 16, 24, 64));
        $fichier = $this->tmp . '/photo.jpg';
        imagejpeg($image, $fichier, 85);
        imagedestroy($image);

        $tesseract = new Tesseract($this->config);
        if (!$tesseract->disponible()) {
            self::markTestSkipped('Tesseract absent : le produit ingère sans OCR');
        }

        $texte = $tesseract->lirePage($fichier, 1);

        self::assertFileExists($fichier, 'la pièce photographiée survit à sa lecture OCR');
        self::assertStringContainsString('FACTURE', mb_strtoupper((string) $texte),
            'le texte de la photo a bien été lu');
    }
}
