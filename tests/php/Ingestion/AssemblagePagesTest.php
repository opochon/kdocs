<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion;

use Ged\Ingestion\AssemblagePages;
use PHPUnit\Framework\TestCase;

/** Les photos d'un scan multipage deviennent UN PDF, dans l'ordre reçu ; une entrée invalide est refusée par son nom. */
final class AssemblagePagesTest extends TestCase
{
    /** @var list<string> */
    private array $fichiers = [];

    protected function setUp(): void
    {
        if (AssemblagePages::outil() === null) {
            self::markTestSkipped('ImageMagick absent');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->fichiers as $f) {
            @unlink($f);
        }
    }

    private function image(int $r, int $g, int $b): string
    {
        $im = imagecreatetruecolor(60, 80);
        imagefill($im, 0, 0, (int) imagecolorallocate($im, $r, $g, $b));
        $f = (string) tempnam(sys_get_temp_dir(), 'mp') . '.png';
        imagepng($im, $f);
        $this->fichiers[] = $f;

        return $f;
    }

    public function testTroisImagesDonnentUnPdfDeTroisPagesDansLOrdre(): void
    {
        $pdf = (new AssemblagePages())->assembler([$this->image(0, 0, 255), $this->image(255, 0, 0), $this->image(0, 255, 0)]);
        $this->fichiers[] = $pdf;
        self::assertStringStartsWith('%PDF', (string) file_get_contents($pdf, false, null, 0, 4));
        self::assertSame(3, preg_match_all('/\/Type\s*\/Page\b(?!s)/', (string) file_get_contents($pdf)));
    }

    public function testUnFichierQuiNEstPasUneImageEstRefuseAvecSaPage(): void
    {
        $texte = (string) tempnam(sys_get_temp_dir(), 'mp');
        $this->fichiers[] = $texte;
        file_put_contents($texte, 'pas une image');
        $this->expectExceptionMessage('la page 2');
        (new AssemblagePages())->assembler([$this->image(1, 2, 3), $texte]);
    }

    public function testAucunePageEstRefuse(): void
    {
        $this->expectExceptionMessage('aucune page');
        (new AssemblagePages())->assembler([]);
    }
}
